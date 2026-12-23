//! The loaders for files and for several loaders, and the escaper runtime.

use ext_php_rs::types::Zval;

use crate::classes::values::{Markup, class_object};
use crate::engine::error::{Class as ErrorClass, R, fail, fail_as, source_object};
use crate::engine::escape;
use crate::engine::filters::method;
use crate::engine::render::show;
use crate::php;
use crate::php::native::{Call, Class, Const, EMPTY, Kind, property};
use syntax::ast::Strategy;

const ARRAY: &str = "Loader\\ArrayLoader";
const MAIN: &str = "__main__";
const LIST: Const = Const::List(&[]);

pub const CLASSES: &[Class] = &[
    Class {
        kind: Kind::Interface,
        name: "Loader\\LoaderInterface",
        methods: &[
            ("public getSourceContext(string $name): Source", None),
            ("public getCacheKey(string $name): string", None),
            ("public isFresh(string $name, int $time): bool", None),
            ("public exists(string $name)", None),
        ],
        ..EMPTY
    },
    Class {
        kind: Kind::Final,
        name: ARRAY,
        interfaces: &["Loader\\LoaderInterface"],
        properties: &[("private templates", LIST)],
        methods: &[
            (
                "public __construct(array $templates = [])",
                Some(|c| {
                    c.set("templates", c.copy(0));
                    Ok(php::null())
                }),
            ),
            (
                "public setTemplate($name, $template): void",
                Some(|c| {
                    let template = php::to_string(c.arg(1))?;
                    c.change("templates", |all| php::set(all, c.arg(0), template))?;
                    Ok(php::null())
                }),
            ),
            (
                "public getSourceContext(string $name): Source",
                Some(|c| {
                    let code = template(&c.this, c.arg(0))?;
                    source_object(&code, c.text(0), &php::string(""))
                }),
            ),
            (
                "public getCacheKey(string $name): string",
                Some(|c| {
                    let code = template(&c.this, c.arg(0))?;
                    let code = php::bytes(&code).unwrap_or_default();
                    Ok(php::string([c.text(0), b":", code].concat()))
                }),
            ),
            (
                "public isFresh(string $name, int $time): bool",
                Some(|c| template(&c.this, c.arg(0)).map(|_| php::bool(true))),
            ),
            (
                "public exists(string $name): bool",
                Some(|c| {
                    let all = c.get("templates");
                    let found = all.array().and_then(|all| php::get(all, c.arg(0)));
                    let is_there = found.is_some_and(|t| !t.dereference().is_null());
                    Ok(php::bool(is_there))
                }),
            ),
        ],
        ..EMPTY
    },
    Class {
        name: "Loader\\FilesystemLoader",
        interfaces: &["Loader\\LoaderInterface"],
        constants: &[("MAIN_NAMESPACE", Const::Str(MAIN))],
        properties: &[
            ("protected paths", LIST),
            ("protected cache", LIST),
            ("protected errorCache", LIST),
            ("private keys", LIST),
            ("private rootPath", Const::Str("")),
        ],
        methods: &[
            (
                "public __construct($paths = [], ?string $rootPath = null)",
                Some(|c| {
                    let mut root = match c.arg(1).is_null() {
                        true => php::bool(false),
                        false => php::call("realpath", &[c.copy(1)])?,
                    };
                    if root.is_false() {
                        root = match c.arg(1).is_null() {
                            true => php::call("getcwd", &[])?,
                            false => c.copy(1),
                        };
                    }
                    let mut root = php::to_bytes(&root)?;
                    root.push(b'/');
                    c.set("rootPath", php::string(root));
                    if php::truthy(c.arg(0)) {
                        c.call("setpaths", &[c.copy(0)])?;
                    }
                    Ok(php::null())
                }),
            ),
            (
                "public getPaths(string $namespace = '__main__'): array",
                Some(|c| {
                    let paths = paths_of(c, c.arg(0));
                    Ok(if paths.is_null() {
                        php::list([])
                    } else {
                        paths
                    })
                }),
            ),
            (
                "public getNamespaces(): array",
                Some(|c| {
                    let paths = c.get("paths");
                    let names = paths.array().into_iter().flat_map(php::pairs);
                    Ok(php::list(names.map(|(name, _)| name)))
                }),
            ),
            (
                "public setPaths($paths, string $namespace = '__main__'): void",
                Some(|c| {
                    c.change("paths", |all| php::set(all, c.arg(1), php::list([])))?;
                    let given = c.arg(0);
                    let paths: Vec<_> = match given.array() {
                        Some(paths) => php::pairs(paths).map(|(_, v)| php::copy(v)).collect(),
                        None if given.is_null() => Vec::new(),
                        None => vec![php::copy(given)],
                    };
                    for path in paths {
                        c.call("addpath", &[path, c.copy(1)])?;
                    }
                    Ok(php::null())
                }),
            ),
            (
                "public addPath(string $path, string $namespace = '__main__', bool $check = true): void",
                Some(|c| {
                    let path = checked_path(c)?;
                    let mut paths = paths_or_new(c);
                    if let Some(paths) = php::array_mut(&mut paths) {
                        php::push(paths, path);
                    }
                    c.change("paths", |all| php::set(all, c.arg(1), paths))?;
                    Ok(php::null())
                }),
            ),
            (
                "public prependPath(string $path, string $namespace = '__main__', bool $check = true): void",
                Some(|c| {
                    let path = checked_path(c)?;
                    let old = paths_or_new(c);
                    let old = old.array().into_iter().flat_map(php::pairs);
                    let old = old.map(|(_, path)| php::copy(path));
                    let paths = php::list(std::iter::once(path).chain(old));
                    c.change("paths", |all| php::set(all, c.arg(1), paths))?;
                    Ok(php::null())
                }),
            ),
            (
                "public getSourceContext(string $name): Source",
                Some(|c| {
                    let path = c.call("findtemplate", &[c.copy(0)])?;
                    let file = [path.shallow_clone()];
                    let code = php::silenced(|| php::call("file_get_contents", &file))?;
                    if code.is_false() {
                        return fail_as(
                            ErrorClass::Loader,
                            format!(
                                "Unable to read template \"{}\" ({}).",
                                show(c.arg(0)),
                                show(&path)
                            ),
                        );
                    }
                    source_object(&code, &normalize(c.text(0)), &path)
                }),
            ),
            ("public getCacheKey(string $name): string", Some(cache_key)),
            (
                "public exists(string $name)",
                Some(|c| {
                    let found = c.call("findtemplate", &[c.copy(0), php::bool(false)])?;
                    Ok(php::bool(!found.is_null()))
                }),
            ),
            (
                "public isFresh(string $name, int $time): bool",
                Some(|c| {
                    let path = c.call("findtemplate", &[c.copy(0)])?;
                    let changed = php::call("filemtime", &[path])?.long().unwrap_or(0);
                    Ok(php::bool(changed < c.arg(1).long().unwrap_or(0)))
                }),
            ),
            (
                "protected findTemplate(string $name, bool $throw = true)",
                Some(find_template),
            ),
        ],
        ..EMPTY
    },
    Class {
        kind: Kind::Final,
        name: "Loader\\ChainLoader",
        interfaces: &["Loader\\LoaderInterface"],
        properties: &[("private loaders", LIST)],
        methods: &[
            // An iterator is only read when a template is needed.
            (
                "public __construct(iterable $loaders = [])",
                Some(|c| {
                    c.set("loaders", c.copy(0));
                    Ok(php::null())
                }),
            ),
            (
                "public addLoader(Loader\\LoaderInterface $loader): void",
                Some(|c| {
                    let old = c.get("loaders");
                    if old.is_array() {
                        c.change("loaders", |all| php::push(all, c.copy(0)));
                        return Ok(php::null());
                    }
                    let operations = "Shopware\\PHPExtension\\Twig\\Internal\\Operations";
                    let all = php::call_static(operations, "chain", &[old, c.copy(0)])?;
                    c.set("loaders", all);
                    Ok(php::null())
                }),
            ),
            ("public getLoaders(): array", Some(loaders)),
            (
                "public getSourceContext(string $name): Source",
                Some(|c| ask(c, "getsourcecontext")),
            ),
            (
                "public exists(string $name): bool",
                Some(|c| {
                    let loaders = loaders(c)?;
                    for (_, loader) in loaders.array().into_iter().flat_map(php::pairs) {
                        if php::truthy(&method(loader, "exists", &[c.copy(0)])?) {
                            return Ok(php::bool(true));
                        }
                    }
                    Ok(php::bool(false))
                }),
            ),
            (
                "public getCacheKey(string $name): string",
                Some(|c| ask(c, "getcachekey")),
            ),
            (
                "public isFresh(string $name, int $time): bool",
                Some(|c| ask(c, "isfresh")),
            ),
        ],
        ..EMPTY
    },
    Class {
        kind: Kind::Final,
        name: "Runtime\\EscaperRuntime",
        interfaces: &["Extension\\RuntimeExtensionInterface"],
        constants: &[(
            "IMPLIED_STRATEGIES",
            Const::Map(&[
                (
                    "html_attr",
                    Const::List(&[Const::Str("html_attr_relaxed"), Const::Str("html")]),
                ),
                ("html_attr_relaxed", Const::List(&[Const::Str("html")])),
            ]),
        )],
        properties: &[
            ("private escapers", LIST),
            ("public safeClasses", LIST),
            ("public safeLookup", LIST),
            ("private charset", Const::Str("UTF-8")),
        ],
        methods: &[
            (
                "public __construct($charset = 'UTF-8')",
                Some(|c| {
                    c.set("charset", c.copy(0));
                    Ok(php::null())
                }),
            ),
            (
                "public setEscaper($strategy, callable $callable): void",
                Some(|c| {
                    c.change("escapers", |all| php::set(all, c.arg(0), c.copy(1)))?;
                    Ok(php::null())
                }),
            ),
            ("public getEscapers()", Some(|c| Ok(c.get("escapers")))),
            (
                "public setSafeClasses(array $safeClasses = []): void",
                Some(|c| {
                    c.set("safeClasses", php::list([]));
                    c.set("safeLookup", php::list([]));
                    let classes = c.copy(0);
                    for (class, strategies) in classes.array().into_iter().flat_map(php::pairs) {
                        c.call("addsafeclass", &[class, php::copy(strategies)])?;
                    }
                    Ok(php::null())
                }),
            ),
            (
                "public addSafeClass(string $class, array $strategies): void",
                Some(|c| {
                    let class = c.text(0);
                    let start = class.iter().take_while(|c| **c == b'\\').count();
                    let class = php::string(&class[start..]);
                    add_safe(c, &class, &names(c.arg(1)))?;
                    Ok(php::null())
                }),
            ),
            (
                "public escape($string, string $strategy = 'html', ?string $charset = null, bool $autoescape = false)",
                Some(escape),
            ),
        ],
        ..EMPTY
    },
];

// Arrays.

/// Whether it is an `ArrayLoader`. A subclass may answer in another way.
pub fn is_array_loader(loader: &Zval) -> bool {
    let class = php::object(loader).map(php::Object::class_name);
    class.and_then(|c| c.strip_prefix("Shopware\\PHPExtension\\Twig\\")) == Some(ARRAY)
}

/// A template of an `ArrayLoader`.
pub fn template(loader: &Zval, name: &Zval) -> R<Zval> {
    let all = property(loader, ARRAY, "templates");
    let found = all.array().and_then(|all| php::get(all, name));
    match found.map(Zval::dereference).filter(|t| !t.is_null()) {
        Some(code) => php::to_string(code),
        None => fail_as(
            ErrorClass::Loader,
            format!("Template \"{}\" is not defined.", show(name)),
        ),
    }
}

// Files.

fn paths_of(call: &Call, namespace: &Zval) -> Zval {
    let paths = call.get("paths");
    let paths = paths.array().and_then(|all| php::get(all, namespace));
    paths.map(php::copy).unwrap_or_default()
}

fn paths_or_new(call: &Call) -> Zval {
    let paths = paths_of(call, call.arg(1));
    if paths.is_array() {
        paths
    } else {
        php::list([])
    }
}

fn cache_key(call: &Call) -> R<Zval> {
    let name = call.arg(0);
    let keys = call.get("keys");
    if let Some(key) = keys.array().and_then(|keys| php::get(keys, name)) {
        return Ok(php::copy(key));
    }
    let count = keys.array().map_or(0, |keys| keys.len());
    drop(keys);
    let path = call.call("findtemplate", &[php::copy(name)])?;
    if path.is_null() {
        return Ok(php::string(""));
    }
    let root = call.get("rootPath");
    let root = php::bytes(&root).unwrap_or_default();
    let key = match php::to_bytes(&path)?.strip_prefix(root) {
        Some(relative) => php::string(relative),
        None => path,
    };
    if count < 10_000 {
        call.change("keys", |keys| php::set(keys, name, key.shallow_clone()))?;
    }
    Ok(key)
}

/// The value of an array in a property, unless it is `null`.
fn cached(call: &Call, property: &str, name: &Zval) -> Option<Zval> {
    let all = call.get(property);
    let found = php::get(all.array()?, name)?;
    Some(php::copy(found)).filter(|found| !found.is_null())
}

fn find_template(call: &Call) -> R<Zval> {
    let name = call.arg(0);
    if let Some(path) = cached(call, "cache", name) {
        return Ok(path);
    }
    let error = match cached(call, "errorCache", name) {
        Some(error) => error,
        None => match look(call, call.text(0))? {
            Ok(path) => {
                call.change("cache", |all| php::set(all, name, path.shallow_clone()))?;
                return Ok(path);
            }
            Err(error) => {
                let error = php::string(error);
                call.change("errorCache", |all| {
                    php::set(all, name, error.shallow_clone())
                })?;
                error
            }
        },
    };
    if php::truthy(call.arg(1)) {
        return fail_as(ErrorClass::Loader, show(&error));
    }
    Ok(php::null())
}

/// The file of a template, or why there is none.
fn look(call: &Call, given: &[u8]) -> R<Result<Zval, Vec<u8>>> {
    let mut name = normalize(given);
    let mut namespace = MAIN.as_bytes().to_vec();
    let error = |parts: &[&[u8]]| Ok(Err(parts.concat()));
    if name.starts_with(b"@") {
        let Some(slash) = name.iter().position(|c| *c == b'/') else {
            return error(&[
                b"Malformed namespaced template name \"",
                &name,
                b"\" (expecting \"@namespace/template_name\").",
            ]);
        };
        namespace = name[1..slash].to_vec();
        name.drain(..=slash);
    }
    if name.contains(&0) {
        return error(&[b"A template name cannot contain NUL bytes."]);
    }
    let start = name.iter().take_while(|c| **c == b'/').count();
    let mut level = 0;
    for part in name[start..].split(|c| *c == b'/') {
        level += match part {
            b".." => -1,
            b"." => 0,
            _ => 1,
        };
        if level < 0 {
            return error(&[
                b"Looks like you try to load a template outside configured directories (",
                given,
                b").",
            ]);
        }
    }
    let paths = paths_of(call, &php::string(&namespace));
    let Some(paths) = paths.array() else {
        return error(&[
            b"There are no registered paths for namespace \"",
            &namespace,
            b"\".",
        ]);
    };
    let paths: Vec<_> = php::pairs(paths)
        .map(|(_, path)| php::to_bytes(path))
        .collect::<R<_>>()?;
    for path in &paths {
        let file = php::string([&absolute(call, path)?[..], b"/", &name].concat());
        if php::truthy(&php::call("is_file", &[file.shallow_clone()])?) {
            // A file inside of a phar has no real path.
            let real = php::call("realpath", &[file.shallow_clone()])?;
            return Ok(Ok(if php::truthy(&real) { real } else { file }));
        }
    }
    let paths = paths.join(&b", "[..]);
    error(&[
        b"Unable to find template \"",
        given,
        b"\" (looked into: ",
        &paths,
        b").",
    ])
}

fn normalize(name: &[u8]) -> Vec<u8> {
    const MAIN_PREFIX: &[u8] = b"@__main__/";
    let mut name = name.to_vec();
    for c in &mut name {
        if *c == b'\\' {
            *c = b'/';
        }
    }
    let is_start = |at: usize| at == 0 || name[at - 1] == b'/';
    let is_odd = |(at, c): (usize, &u8)| matches!(c, b'/' | b'.') && is_start(at);
    if !name.starts_with(MAIN_PREFIX) && !name.iter().enumerate().any(is_odd) {
        return name;
    }
    let slash = name.iter().position(|c| *c == b'/');
    let start = match slash {
        Some(slash) if name.starts_with(b"@") => slash + 1,
        _ => 0,
    };
    let (prefix, rest) = name.split_at(start);
    let mut parts: Vec<&[u8]> = Vec::new();
    for part in rest.split(|c| *c == b'/') {
        match part {
            b".." if parts.last().is_some_and(|last| *last != b"..") => drop(parts.pop()),
            b"" | b"." => {}
            part => parts.push(part),
        }
    }
    let rest = parts.join(&b"/"[..]);
    if prefix.is_empty() || prefix == MAIN_PREFIX {
        // Without it, the rest could look like another namespace.
        return match rest.starts_with(b"@") {
            true => [MAIN_PREFIX, &rest].concat(),
            false => rest,
        };
    }
    [prefix, &rest].concat()
}

fn checked_path(call: &Call) -> R<Zval> {
    for cache in ["cache", "errorCache", "keys"] {
        call.set(cache, php::list([]));
    }
    let path = call.text(0);
    if php::truthy(call.arg(2)) {
        let full = absolute(call, path)?;
        if !php::truthy(&php::call("is_dir", &[php::string(&full)])?) {
            return fail_as(
                ErrorClass::Loader,
                format!(
                    "The \"{}\" directory does not exist (\"{}\").",
                    show(call.arg(0)),
                    show(&php::string(full))
                ),
            );
        }
    }
    let end = path.iter().rposition(|c| !matches!(c, b'/' | b'\\'));
    Ok(php::string(&path[..end.map_or(0, |end| end + 1)]))
}

fn absolute(call: &Call, path: &[u8]) -> R<Vec<u8>> {
    const PHP_URL_SCHEME: i64 = 0;
    let is_slash = |c: Option<&u8>| matches!(c, Some(b'/' | b'\\'));
    let is_drive = || {
        path.len() > 3 && path[0].is_ascii_alphabetic() && path[1] == b':' && is_slash(path.get(2))
    };
    let mut is_absolute = path.is_empty() || is_slash(path.first()) || is_drive();
    if !is_absolute && path.contains(&b':') {
        let args = [php::string(path), php::int(PHP_URL_SCHEME)];
        is_absolute = !php::call("parse_url", &args)?.is_null();
    }
    if is_absolute {
        return Ok(path.to_vec());
    }
    let root = call.get("rootPath");
    Ok([php::bytes(&root).unwrap_or_default(), path].concat())
}

// Chains.

fn loaders(call: &Call) -> R<Zval> {
    let mut loaders = call.get("loaders");
    if !loaders.is_array() {
        loaders = php::call("iterator_to_array", &[loaders, php::bool(false)])?;
        call.set("loaders", loaders.shallow_clone());
    }
    Ok(loaders)
}

fn ask(call: &Call, question: &str) -> R<Zval> {
    let mut errors = Vec::new();
    let loaders = loaders(call)?;
    let args: Vec<_> = call.args.iter().map(Zval::shallow_clone).collect();
    for (_, loader) in loaders.array().into_iter().flat_map(php::pairs) {
        if !php::truthy(&method(loader, "exists", &[call.copy(0)])?) {
            continue;
        }
        match method(loader, question, &args) {
            Ok(answer) => return Ok(answer),
            Err(error) => {
                // Leaves an exception in any case, so that it has a message.
                error.throw();
                let Some(exception) = php::take_exception() else {
                    return Err(crate::engine::error::Fail::Thrown);
                };
                let class = php::string(ErrorClass::Loader.name());
                if !php::object(&exception).is_some_and(|e| e.is_a_named(&class)) {
                    return Err(php::throw(exception));
                }
                let name = php::object(loader).map(php::Object::class_name);
                let message = method(&exception, "getmessage", &[])?;
                errors.push(format!("{}: {}", name.unwrap_or_default(), show(&message)));
            }
        }
    }
    let errors = match errors.is_empty() {
        true => String::new(),
        false => format!(" ({})", errors.join(", ")),
    };
    fail_as(
        ErrorClass::Loader,
        format!("Template \"{}\" is not defined{errors}.", show(call.arg(0))),
    )
}

// Escaping.

const BUILTIN: [&str; 6] = ["html", "js", "url", "css", "html_attr", "html_attr_relaxed"];

/// Those that `htmlspecialchars` knows.
const HTML_CHARSETS: [&str; 30] = [
    "ISO-8859-1",
    "ISO8859-1",
    "ISO-8859-15",
    "ISO8859-15",
    "UTF-8",
    "CP866",
    "IBM866",
    "866",
    "CP1251",
    "WINDOWS-1251",
    "WIN-1251",
    "1251",
    "CP1252",
    "WINDOWS-1252",
    "1252",
    "KOI8-R",
    "KOI8-RU",
    "KOI8R",
    "BIG5",
    "950",
    "GB2312",
    "936",
    "BIG5-HKSCS",
    "SHIFT_JIS",
    "SJIS",
    "932",
    "EUC-JP",
    "EUCJP",
    "ISO8859-5",
    "ISO-8859-5",
];

fn names(list: &Zval) -> Vec<Zval> {
    let list = list.array().into_iter().flat_map(php::pairs);
    list.map(|(_, name)| php::copy(name)).collect()
}

/// Whether an array in an array has a key.
fn has(all: &Zval, strategy: &Zval, class: &Zval) -> bool {
    let classes = all.array().and_then(|all| php::get(all, strategy));
    let classes = classes.map(Zval::dereference).and_then(Zval::array);
    classes.is_some_and(|classes| php::get(classes, class).is_some())
}

/// Marks a class as safe. The strategies of more than one call add up.
fn add_safe(call: &Call, class: &Zval, strategies: &[Zval]) -> R<()> {
    call.change("safeClasses", |all| {
        let known = php::get(all, class).map(php::copy).unwrap_or_default();
        let known = names(&known);
        let more = strategies.iter().map(Zval::shallow_clone);
        php::set(all, class, php::list(known.into_iter().chain(more)))
    })?;
    add_lookup(call, class, strategies)
}

fn add_lookup(call: &Call, class: &Zval, strategies: &[Zval]) -> R<()> {
    call.change("safeLookup", |all| {
        for strategy in strategies {
            let implied: &[&str] = match php::bytes(strategy) {
                Some(b"html_attr") => &["html_attr_relaxed", "html"],
                Some(b"html_attr_relaxed") => &["html"],
                _ => &[],
            };
            let implied = implied.iter().map(php::string);
            for safe in std::iter::once(strategy.shallow_clone()).chain(implied) {
                let mut classes = php::get(all, &safe).map(php::copy).unwrap_or_default();
                if !classes.is_array() {
                    classes = php::list([]);
                }
                if let Some(classes) = php::array_mut(&mut classes) {
                    php::set(classes, class, php::bool(true))?;
                }
                php::set(all, &safe, classes)?;
            }
        }
        Ok(())
    })
}

fn is_safe(call: &Call, value: &Zval, strategy: &Zval) -> R<bool> {
    let Some(object) = php::object(value) else {
        return Ok(false);
    };
    let class = php::string(object.class_name());
    let known = |class: &Zval| {
        let all = call.get("safeClasses");
        let found = all.array().and_then(|all| php::get(all, class));
        found.map(names)
    };
    if known(&class).is_none() {
        call.change("safeClasses", |all| php::set(all, &class, php::list([])))?;
        let mut strategies = Vec::new();
        for of in ["class_parents", "class_implements"] {
            for parent in names(&php::call(of, &[php::copy(value)])?) {
                let Some(more) = known(&parent) else { continue };
                add_lookup(call, &class, &more)?;
                strategies.extend(more);
            }
        }
        let strategies = php::call("array_unique", &[php::list(strategies)])?;
        call.change("safeClasses", |all| php::set(all, &class, strategies))?;
    }
    let all = call.get("safeLookup");
    Ok(has(&all, strategy, &class) || has(&all, &php::string("all"), &class))
}

fn escape(call: &Call) -> R<Zval> {
    let (mut text, strategy) = (call.copy(0), call.arg(1));
    let name = call.text(1);
    let mut is_automatic = php::truthy(call.arg(3));
    let markup = class_object::<Markup>(&text).filter(|_| is_automatic);
    let is_safe_markup = markup.map(|m| m.try_borrow().is_ok_and(|m| m.is_safe(name)));
    if let Some(is_safe) = is_safe_markup {
        if is_safe {
            return Ok(text);
        }
        text = php::to_string(&text)?;
        is_automatic = false;
    }
    let builtin = Strategy::from_name(name);
    if php::object(&text).is_some_and(|o| o.is_a(ext_php_rs::zend::ce::stringable())) {
        if is_automatic && is_safe(call, &text, strategy)? {
            return php::to_string(&text);
        }
        text = php::to_string(&text)?;
    } else if !text.is_string() && builtin.is_some() {
        return Ok(text);
    }
    if php::bytes(&text) == Some(&b""[..]) {
        return Ok(php::string(""));
    }
    let charset = match php::truthy(call.arg(2)) {
        true => call.copy(2),
        false => call.get("charset"),
    };
    let Some(builtin) = builtin else {
        let escapers = call.get("escapers");
        let found = escapers.array().and_then(|all| php::get(all, strategy));
        if let Some(escaper) = found.map(php::copy) {
            return php::call_value(&escaper, &[text, charset], None);
        }
        let mut names: Vec<_> = BUILTIN.iter().map(ToString::to_string).collect();
        let own = escapers.array().into_iter().flat_map(php::pairs);
        names.extend(own.map(|(name, _)| show(&name)));
        return fail(format!(
            "Invalid escaping strategy \"{}\" (valid ones: \"{}\").",
            show(strategy),
            names.join("\", \"")
        ));
    };
    let escaped = |text: &Zval| {
        let mut out = Vec::new();
        let text = php::to_bytes(text)?;
        escape::escape(builtin, &text, &mut out)?;
        Ok(php::string(out))
    };
    if name == b"url" || php::bytes(&charset) == Some(&b"UTF-8"[..]) {
        return escaped(&text);
    }
    let upper = php::to_bytes(&charset)?.to_ascii_uppercase();
    let is_known = upper == b"MACROMAN" || HTML_CHARSETS.iter().any(|c| c.as_bytes() == upper);
    if name == b"html" && is_known {
        const QUOTES_AND_SUBSTITUTE: i64 = 3 | 8;
        return php::call(
            "htmlspecialchars",
            &[text, php::int(QUOTES_AND_SUBSTITUTE), charset],
        );
    }
    let utf8 = || php::string("UTF-8");
    let text = php::call("iconv", &[charset.shallow_clone(), utf8(), text])?;
    php::call("iconv", &[utf8(), charset, escaped(&text)?])
}
