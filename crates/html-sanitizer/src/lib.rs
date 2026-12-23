#![cfg_attr(windows, feature(abi_vectorcall))]
use std::borrow::Cow;
use std::cell::RefCell;
use std::collections::{BTreeMap, HashMap, HashSet};

use ammonia::{Builder, UrlRelative};
use ext_php_rs::binary_slice::BinarySlice;
use ext_php_rs::flags::ClassFlags;
use ext_php_rs::prelude::*;
use ext_php_rs::zend::{ClassEntry, ce};

mod rules;

/// Parsing time grows with the length of the HTML times its depth
const MAX_DEPTH: usize = 256;

thread_local! {
    /// The ids seen in the current HTML. The attribute filter of Ammonia has to be `Send`, so it
    /// cannot own them.
    static IDS: RefCell<HashSet<String>> = RefCell::default();
}

/// HtmlSanitizer - Removes unsafe HTML
///
/// Rules can only allow elements, attributes, schemes and CSS properties that are known to be safe, so
/// no configuration lets a script through.
///
/// Example usage:
/// ```php
/// $sanitizer = new HtmlSanitizer();
/// $sanitizer->sanitize('<p onclick="x()">Hi <script>y</script></p>'); // <p>Hi </p>
/// ```
#[php_class]
#[php(name = "Shopware\\PHPExtension\\HtmlSanitizer\\HtmlSanitizer")]
#[php(flags = ClassFlags::Final)]
pub struct HtmlSanitizer {
    builder: Builder<'static>,
    rel: Option<String>,
    length: usize,
}

#[php_impl]
impl HtmlSanitizer {
    /// Create a new sanitizer. It can be reused for any number of texts.
    ///
    /// - `tags`: allowed tags. The text of other tags stays, except for scripts and styles.
    /// - `attributes`: allowed attributes by tag, with `*` for all tags
    /// - `schemes`: allowed schemes of URLs
    /// - `styles`: allowed CSS properties, needs the attribute `style` to be allowed too
    /// - `relative`: allow URLs without scheme or host
    /// - `rel`: the `rel` of all links, instead of their own
    /// - `length`: maximum length of the HTML in bytes
    ///
    /// Throws a ValueError for rules that are unknown or unsafe
    #[allow(clippy::too_many_arguments)]
    #[php(defaults(relative = true, length = 1_000_000))]
    pub fn __construct(
        tags: Option<Vec<String>>,
        attributes: Option<BTreeMap<String, Vec<String>>>,
        schemes: Option<Vec<String>>,
        styles: Option<Vec<String>>,
        relative: bool,
        rel: Option<String>,
        length: i64,
    ) -> PhpResult<Self> {
        let invalid = |message: String| PhpException::new(message, 0, ce::value_error());

        let length = usize::try_from(length).map_err(|_| invalid("The length must not be negative".to_owned()))?;
        if let Some(rel) = &rel
            && !rel.bytes().all(|c| c.is_ascii_lowercase() || matches!(c, b'-' | b' '))
        {
            return Err(invalid(format!("\"{rel}\" is not a list of link relations")));
        }

        let builder = build(tags, attributes, schemes, &styles.unwrap_or_default(), relative).map_err(invalid)?;

        Ok(Self { builder, rel, length })
    }

    /// Returns the safe part of the HTML. Bytes that are not valid UTF-8 are replaced.
    ///
    /// The result is safe between tags, but not inside of an attribute or a script.
    ///
    /// Throws a LengthException when the HTML is too long or nested too deep
    pub fn sanitize(&self, html: BinarySlice<u8>) -> PhpResult<String> {
        if html.len() > self.length {
            return Err(exception("LengthException", format!("The HTML is longer than {} bytes", self.length)));
        }

        let html = String::from_utf8_lossy(&html);
        if depth(&html) > MAX_DEPTH {
            return Err(exception(
                "LengthException",
                format!("The HTML has more than {MAX_DEPTH} elements inside of each other"),
            ));
        }

        IDS.take();
        let clean = self.builder.clean(&html).to_string();
        IDS.take();

        complete_links(&clean, self.rel.as_deref())
            .ok_or_else(|| exception("RuntimeException", "The HTML could not be sanitized".to_owned()))
    }
}

/// An exception of a class that is part of the SPL
fn exception(class: &str, message: String) -> PhpException {
    PhpException::new(message, 0, ClassEntry::try_find(class).unwrap_or_else(ce::exception))
}

/// Checks the rules and configures Ammonia with them. `None` stands for the defaults.
fn build(
    tags: Option<Vec<String>>,
    attributes: Option<BTreeMap<String, Vec<String>>>,
    schemes: Option<Vec<String>>,
    styles: &[String],
    relative: bool,
) -> Result<Builder<'static>, String> {
    let owned = |list: &[&str]| list.iter().map(|&s| s.to_owned()).collect::<Vec<_>>();

    let mut allowed: HashMap<&'static str, HashSet<String>> = HashMap::new();
    for tag in tags.unwrap_or_else(|| owned(rules::DEFAULT_TAGS)) {
        let tag = rules::element(&tag).ok_or_else(|| format!("The tag \"{tag}\" cannot be allowed"))?;
        allowed.insert(tag, HashSet::new());
    }

    let has_own_attributes = attributes.is_some();
    let attributes = attributes.unwrap_or_else(|| {
        rules::DEFAULT_ATTRIBUTES.iter().map(|&(tag, names)| (tag.to_owned(), owned(names))).collect()
    });
    for (tag, names) in &attributes {
        if tag != "*" && !allowed.contains_key(tag.as_str()) {
            // The default attributes also cover tags that own rules leave out
            if !has_own_attributes {
                continue;
            }
            return Err(format!("The tag \"{tag}\" has attributes but is not allowed"));
        }

        for name in names {
            if name == "style" && styles.is_empty() {
                return Err("The attribute \"style\" needs a list of allowed styles".to_owned());
            }

            let mut is_known = tag == "*" && rules::is_common(name);
            for (element, names) in &mut allowed {
                if (tag == "*" || tag == element) && rules::has_attribute(element, name) {
                    names.insert(name.clone());
                    is_known = true;
                }
            }
            if !is_known {
                return Err(format!("The attribute \"{name}\" cannot be allowed for \"{tag}\""));
            }
        }
    }

    let schemes = known(&schemes.unwrap_or_else(|| owned(rules::DEFAULT_SCHEMES)), rules::SCHEMES)
        .map_err(|name| format!("The scheme \"{name}\" cannot be allowed"))?;
    let styles =
        known(styles, rules::PROPERTIES).map_err(|name| format!("The style \"{name}\" cannot be allowed"))?;

    // Ammonia wants static names, so it gets the known ones here. The attribute filter decides about
    // names with a prefix.
    let tag_attributes = allowed
        .iter()
        .map(|(tag, names)| {
            let known = rules::COMMON.iter().chain(rules::attributes_of(tag));
            (*tag, known.copied().filter(|name| names.contains(*name)).collect())
        })
        .collect();

    let mut builder = Builder::empty();
    builder
        .tags(allowed.keys().copied().collect())
        .tag_attributes(tag_attributes)
        .generic_attributes(HashSet::from(["role"]))
        .generic_attribute_prefixes(HashSet::from(["aria-", "data-"]))
        .url_schemes(schemes)
        .url_relative(if relative { UrlRelative::PassThrough } else { UrlRelative::Deny })
        .filter_style_properties(styles)
        .link_rel(None)
        .attribute_filter(move |tag, name, value| {
            let is_allowed = allowed.get(tag).is_some_and(|names| names.contains(name))
                && match name {
                    "target" => rules::TARGETS.contains(&value),
                    // A second element with the same name could shadow the first
                    "id" | "name" => is_id(value) && IDS.with_borrow_mut(|ids| ids.insert(value.to_owned())),
                    _ => true,
                };

            is_allowed.then_some(Cow::Borrowed(value))
        });

    Ok(builder)
}

/// The static names of a list, or the first name that is not known
fn known(names: &[String], all: &[&'static str]) -> Result<HashSet<&'static str>, String> {
    names
        .iter()
        .map(|name| all.iter().copied().find(|known| known == name).ok_or_else(|| name.clone()))
        .collect()
}

fn is_id(value: &str) -> bool {
    value.starts_with(|c: char| c.is_ascii_alphabetic())
        && value.bytes().all(|c| c.is_ascii_alphanumeric() || b"-_:.".contains(&c))
}

/// Estimates how deep the elements are nested, without the elements that end by themselves
fn depth(html: &str) -> usize {
    const FLAT: &[&str] = &[
        "area", "br", "col", "dd", "dt", "embed", "hr", "img", "input", "li", "link", "meta", "option", "p",
        "source", "td", "th", "tr", "track", "wbr",
    ];

    let mut open: HashMap<String, usize> = HashMap::new();
    let (mut depth, mut deepest) = (0_usize, 0);
    for part in html.split('<').skip(1) {
        let (is_end, name) = part.strip_prefix('/').map_or((false, part), |name| (true, name));
        if !name.starts_with(|c: char| c.is_ascii_alphabetic()) {
            continue;
        }
        let end = name.find(|c: char| c.is_ascii_whitespace() || matches!(c, '/' | '>'));
        let name = name[..end.unwrap_or(name.len())].to_ascii_lowercase();
        if FLAT.contains(&name.as_str()) {
            continue;
        }
        let count = open.entry(name).or_default();
        if !is_end {
            *count += 1;
            depth += 1;
            deepest = deepest.max(depth);
        } else if *count > 0 {
            *count -= 1;
            depth -= 1;
        }
    }

    deepest
}

/// Sets the `rel` of links. Links with a target always get the relations that keep the opened page
/// from controlling this one.
///
/// `html` is the output of Ammonia: `<` always starts a tag, and values are always inside of `"` and do
/// not contain one. Returns `None` if that is not the case.
fn complete_links(html: &str, rel: Option<&str>) -> Option<String> {
    let mut out = String::with_capacity(html.len() + 64);
    let mut rest = html;

    while let Some(start) = rest.find("<a ") {
        out.push_str(&rest[..start]);
        out.push_str("<a");
        rest = &rest[start + "<a".len()..];

        let mut own_rel = "";
        let mut has_target = false;
        while let Some(attribute) = rest.strip_prefix(' ') {
            let (name, more) = attribute.split_once("=\"")?;
            let (value, more) = more.split_once('"')?;
            rest = more;
            if name == "rel" {
                own_rel = value;
                continue;
            }
            has_target |= name == "target";
            out.extend([" ", name, "=\"", value, "\""]);
        }
        rest = rest.strip_prefix('>')?;

        let mut relations: Vec<_> = rel.unwrap_or(own_rel).split_ascii_whitespace().collect();
        if has_target {
            relations.retain(|relation| !matches!(*relation, "noreferrer" | "noopener"));
            relations.extend(["noreferrer", "noopener"]);
        }
        if !relations.is_empty() {
            out.extend([" rel=\"", &relations.join(" "), "\""]);
        }
        out.push('>');
    }

    out.push_str(rest);
    Some(out)
}

/// Adds the classes to the extension.
pub fn register(module: ModuleBuilder) -> ModuleBuilder {
    module
        .class::<HtmlSanitizer>()
}
