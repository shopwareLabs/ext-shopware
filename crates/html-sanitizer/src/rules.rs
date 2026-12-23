//! The lists that rules from PHP code are checked against.
//!
//! Nothing in here can run a script. Think twice before adding to it.

/// Attributes that every element can have, besides `role`, `aria-*` and `data-*`.
pub const COMMON: &[&str] = &["class", "dir", "id", "lang", "style", "title"];

/// Elements that can be allowed, and their other attributes.
pub const ELEMENTS: &[(&str, &[&str])] = &[
    ("a", &["href", "name", "rel", "rev", "target"]),
    ("abbr", &[]),
    ("acronym", &[]),
    ("address", &[]),
    ("article", &[]),
    ("aside", &[]),
    ("audio", &["autoplay", "controls", "loop", "muted", "preload", "src"]),
    ("b", &[]),
    ("bdi", &[]),
    ("bdo", &[]),
    ("big", &[]),
    ("blockquote", &["cite"]),
    ("br", &["clear"]),
    ("caption", &["align"]),
    ("center", &[]),
    ("cite", &[]),
    ("code", &[]),
    ("col", &["align", "span", "valign", "width"]),
    ("colgroup", &["align", "span", "valign", "width"]),
    ("dd", &[]),
    ("del", &["cite", "datetime"]),
    ("details", &["open"]),
    ("dfn", &[]),
    ("dir", &[]),
    ("div", &["align"]),
    ("dl", &[]),
    ("dt", &[]),
    ("em", &[]),
    ("figcaption", &[]),
    ("figure", &[]),
    ("font", &["color", "face", "size"]),
    ("footer", &[]),
    ("h1", &["align"]),
    ("h2", &["align"]),
    ("h3", &["align"]),
    ("h4", &["align"]),
    ("h5", &["align"]),
    ("h6", &["align"]),
    ("header", &[]),
    ("hr", &["align", "noshade", "size", "width"]),
    ("i", &[]),
    ("img", &["align", "alt", "border", "decoding", "height", "loading", "name", "src", "width"]),
    ("ins", &["cite", "datetime"]),
    ("kbd", &[]),
    ("li", &["type", "value"]),
    ("main", &[]),
    ("mark", &[]),
    ("menu", &[]),
    ("nav", &[]),
    ("ol", &["reversed", "start", "type"]),
    ("p", &["align"]),
    ("pre", &["width"]),
    ("q", &["cite"]),
    ("rp", &[]),
    ("rt", &[]),
    ("ruby", &[]),
    ("s", &[]),
    ("samp", &[]),
    ("section", &[]),
    ("small", &[]),
    ("source", &["media", "src", "type"]),
    ("span", &[]),
    ("strike", &[]),
    ("strong", &[]),
    ("sub", &[]),
    ("summary", &[]),
    ("sup", &[]),
    ("table", &["align", "bgcolor", "border", "cellpadding", "cellspacing", "frame", "summary", "width"]),
    ("tbody", &["align", "valign"]),
    ("td", &["align", "bgcolor", "colspan", "height", "nowrap", "rowspan", "scope", "valign", "width"]),
    ("tfoot", &["align", "valign"]),
    ("th", &["align", "bgcolor", "colspan", "height", "nowrap", "rowspan", "scope", "valign", "width"]),
    ("thead", &["align", "valign"]),
    ("time", &["datetime"]),
    ("tr", &["align", "bgcolor", "valign"]),
    ("track", &["default", "kind", "label", "src", "srclang"]),
    ("tt", &[]),
    ("u", &[]),
    ("ul", &["type"]),
    ("var", &[]),
    ("video", &["autoplay", "controls", "height", "loop", "muted", "playsinline", "poster", "preload", "src", "width"]),
    ("wbr", &[]),
];

/// CSS properties that can be allowed. None of them can move an element out of its place.
pub const PROPERTIES: &[&str] = &[
    "aspect-ratio",
    "background",
    "background-attachment",
    "background-color",
    "background-image",
    "background-position",
    "background-repeat",
    "background-size",
    "border",
    "border-bottom",
    "border-bottom-color",
    "border-bottom-style",
    "border-bottom-width",
    "border-collapse",
    "border-color",
    "border-left",
    "border-left-color",
    "border-left-style",
    "border-left-width",
    "border-right",
    "border-right-color",
    "border-right-style",
    "border-right-width",
    "border-spacing",
    "border-style",
    "border-top",
    "border-top-color",
    "border-top-style",
    "border-top-width",
    "border-width",
    "caption-side",
    "clear",
    "color",
    "direction",
    "float",
    "font",
    "font-family",
    "font-size",
    "font-style",
    "font-variant",
    "font-weight",
    "height",
    "letter-spacing",
    "line-height",
    "list-style",
    "list-style-image",
    "list-style-position",
    "list-style-type",
    "margin",
    "margin-bottom",
    "margin-left",
    "margin-right",
    "margin-top",
    "max-height",
    "max-width",
    "min-height",
    "min-width",
    "padding",
    "padding-bottom",
    "padding-left",
    "padding-right",
    "padding-top",
    "table-layout",
    "text-align",
    "text-decoration",
    "text-decoration-color",
    "text-decoration-line",
    "text-decoration-style",
    "text-decoration-thickness",
    "text-indent",
    "text-transform",
    "vertical-align",
    "white-space",
    "width",
    "word-spacing",
];

/// URL schemes that can be allowed. None of them runs code or shows a document made up by the link.
pub const SCHEMES: &[&str] = &[
    "ftp", "geo", "http", "https", "irc", "ircs", "mailto", "matrix", "sftp", "sms", "tel", "xmpp",
];

/// Frames of other names could belong to another page.
pub const TARGETS: &[&str] = &["_blank", "_parent", "_self", "_top"];

/// Elements allowed by default.
pub const DEFAULT_TAGS: &[&str] = &[
    "a",
    "abbr",
    "b",
    "blockquote",
    "br",
    "caption",
    "cite",
    "code",
    "dd",
    "del",
    "div",
    "dl",
    "dt",
    "em",
    "figcaption",
    "figure",
    "h1",
    "h2",
    "h3",
    "h4",
    "h5",
    "h6",
    "hr",
    "i",
    "img",
    "ins",
    "kbd",
    "li",
    "mark",
    "ol",
    "p",
    "pre",
    "q",
    "s",
    "samp",
    "small",
    "span",
    "strong",
    "sub",
    "sup",
    "table",
    "tbody",
    "td",
    "tfoot",
    "th",
    "thead",
    "tr",
    "u",
    "ul",
    "var",
];

/// Attributes allowed by default.
pub const DEFAULT_ATTRIBUTES: &[(&str, &[&str])] = &[
    ("*", &["dir", "lang", "title"]),
    ("a", &["href", "rel", "target"]),
    ("img", &["alt", "height", "src", "width"]),
    ("ol", &["start"]),
    ("td", &["colspan", "rowspan"]),
    ("th", &["colspan", "rowspan", "scope"]),
];

/// Schemes allowed by default.
pub const DEFAULT_SCHEMES: &[&str] = &["http", "https", "mailto", "tel"];

pub fn element(name: &str) -> Option<&'static str> {
    ELEMENTS.iter().map(|(known, _)| *known).find(|known| *known == name)
}

pub fn attributes_of(element: &str) -> &'static [&'static str] {
    ELEMENTS.iter().find(|(known, _)| *known == element).map_or(&[], |(_, names)| *names)
}

/// Whether every element can have an attribute
pub fn is_common(name: &str) -> bool {
    let is_prefixed = ["aria-", "data-"].iter().any(|prefix| {
        name.strip_prefix(prefix).is_some_and(|rest| {
            !rest.is_empty()
                && rest.bytes().all(|c| c.is_ascii_lowercase() || c.is_ascii_digit() || matches!(c, b'-' | b'_'))
        })
    });

    is_prefixed || name == "role" || COMMON.contains(&name)
}

pub fn has_attribute(element: &str, name: &str) -> bool {
    is_common(name) || attributes_of(element).contains(&name)
}
