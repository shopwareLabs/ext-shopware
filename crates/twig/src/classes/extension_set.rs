//! The extensions of an environment, and what was added to it directly.

use ext_php_rs::types::Zval;

use crate::classes::callables::needs_php;
use crate::classes::extensions;
use crate::classes::values::exception;
use crate::engine::error::{R, fail};
use crate::engine::filters::{is_iterable, method};
use crate::engine::host::{
    CORE_EXTENSION, ESCAPER_EXTENSION, PROFILER_EXTENSION, SANDBOX_EXTENSION,
};
use crate::engine::render::show;
use crate::php;
use crate::php::native::{Call, Class, Const, EMPTY, Kind, is_a, property};

const LIST: Const = Const::List(&[]);
const NONE: Const = Const::Null;
const ATTRIBUTES: &str = "Shopware\\PHPExtension\\Twig\\Extension\\AttributeExtension";
const PHP_CORE: &[u8] = b"Shopware\\PHPExtension\\Twig\\Internal\\Php\\CoreExtension";
const SYNTAX: &str = "Shopware\\PHPExtension\\Twig\\Internal\\Php\\Syntax";
const KINDS: [&str; 3] = ["filter", "function", "test"];

pub const CLASSES: &[Class] = &[Class {
    kind: Kind::Final,
    name: "ExtensionSet",
    properties: &[
        ("private extensions", LIST),
        // Callables by name, for each kind.
        ("private addedFilter", LIST),
        ("private addedFunction", LIST),
        ("private addedTest", LIST),
        // Those of the extensions as well, once anything asks for them.
        ("private allFilter", NONE),
        ("private allFunction", NONE),
        ("private allTest", NONE),
        ("private lateFilter", LIST),
        ("private lateFunction", LIST),
        ("private lateTest", LIST),
        ("private callbacksFilter", LIST),
        ("private callbacksFunction", LIST),
        ("private callbacksTest", LIST),
        ("private globals", NONE),
        ("private isStarted", Const::Bool(false)),
        ("private tokenParsers", LIST),
        ("private nodeVisitors", LIST),
        ("private parserCallbacks", LIST),
        ("private needsPhp", NONE),
        ("private isCustom", Const::Bool(false)),
        ("private syntax", NONE),
    ],
    methods: &[
        (
            "public initRuntime(): void",
            Some(|c| {
                c.set("isStarted", php::bool(true));
                Ok(php::null())
            }),
        ),
        (
            "public isInitialized(): bool",
            Some(|c| Ok(c.get("isStarted"))),
        ),
        (
            "public hasExtension(string $class): bool",
            Some(|c| Ok(php::bool(!extension(c, c.text(0)).is_null()))),
        ),
        (
            "public getExtension(string $class): Extension\\ExtensionInterface",
            Some(|c| get_extension(c, c.text(0))),
        ),
        // What `Environment::getExtension()` gives.
        (
            "public extensionFor(string $class, Environment $env): Extension\\ExtensionInterface",
            Some(extension_for),
        ),
        // An extension can be the runtime of its own functions.
        (
            "public asRuntime(string $class): ?Extension\\ExtensionInterface",
            Some(|c| {
                let found = extension(c, c.text(0));
                Ok(match class_name(&found) == ATTRIBUTES {
                    true => php::null(),
                    false => found,
                })
            }),
        ),
        (
            "public getExtensions(): array",
            Some(|c| Ok(c.get("extensions"))),
        ),
        (
            "public addExtension(Extension\\ExtensionInterface $extension): void",
            Some(add_extension),
        ),
        ("public getLastModified(): int", Some(last_modified)),
        (
            "public resetGlobals(): void",
            Some(|c| {
                c.set("globals", php::null());
                Ok(php::null())
            }),
        ),
        ("public getGlobals(): array", Some(globals)),
        (
            "public addFilter(TwigFilter $filter): void",
            Some(|c| add(c, 0)),
        ),
        (
            "public addFunction(TwigFunction $function): void",
            Some(|c| add(c, 1)),
        ),
        ("public addTest(TwigTest $test): void", Some(|c| add(c, 2))),
        ("public getFilters(): array", Some(|c| all(c, 0))),
        ("public getFunctions(): array", Some(|c| all(c, 1))),
        ("public getTests(): array", Some(|c| all(c, 2))),
        (
            "public getFilter(string $name): ?TwigFilter",
            Some(|c| find(c, 0, c.arg(0))),
        ),
        (
            "public getFunction(string $name): ?TwigFunction",
            Some(|c| find(c, 1, c.arg(0))),
        ),
        (
            "public getTest(string $name): ?TwigTest",
            Some(|c| find(c, 2, c.arg(0))),
        ),
        // Tags, node visitors and operators, those of Twig included.
        ("public syntax(): Internal\\Php\\Syntax", Some(syntax)),
        // Whether something was added that only templates compiled to PHP can have.
        ("public needsPhp(): bool", Some(asks_for_php)),
        // The native engine has all of these extensions itself.
        (
            "public static isNative(Extension\\ExtensionInterface $extension): bool",
            Some(|c| Ok(php::bool(is_native(c.arg(0))))),
        ),
        // The sandbox of the `sandbox` option, for templates that are compiled to PHP.
        (
            "public addSandbox(Extension\\SandboxExtension $extension): void",
            Some(|c| {
                let class = php::string(class_name(c.arg(0)));
                c.change("extensions", |all| php::set(all, &class, c.copy(0)))?;
                c.set("syntax", php::null());
                Ok(php::null())
            }),
        ),
        // What was added directly and changes the compiled code.
        ("public getStagedSignature(): string", Some(signature)),
        // For an own lexer, parser or compiler.
        (
            "public requirePhp(): void",
            Some(|c| {
                c.set("isCustom", php::bool(true));
                c.set("needsPhp", php::bool(true));
                Ok(php::null())
            }),
        ),
        // A callable of an extension, or one that Twig brings along.
        (
            "public any(string $kind, string $name): ?AbstractTwigCallable",
            Some(|c| {
                let kind = kind(c.text(0))?;
                let known = all(c, kind)?;
                if let Some(found) = known.array().and_then(|all| php::get(all, c.arg(1))) {
                    return Ok(php::copy(found));
                }
                let builtins = builtins(c, kind)?;
                if let Some(found) = builtins.array().and_then(|all| php::get(all, c.arg(1))) {
                    return Ok(php::copy(found));
                }
                find(c, kind, c.arg(1))
            }),
        ),
        (
            "public every(string $kind): array",
            Some(|c| {
                let kind = kind(c.text(0))?;
                php::call("array_merge", &[builtins(c, kind)?, all(c, kind)?])
            }),
        ),
        (
            "public addTokenParser(TokenParser\\TokenParserInterface $parser): void",
            Some(|c| {
                not_started(c, "a token parser")?;
                let tag = method(c.arg(0), "gettag", &[])?;
                c.change("tokenParsers", |all| php::set(all, &tag, c.copy(0)))?;
                forget_syntax(c)
            }),
        ),
        (
            "public addNodeVisitor(NodeVisitor\\NodeVisitorInterface $visitor): void",
            Some(|c| {
                not_started(c, "a node visitor")?;
                c.change("nodeVisitors", |all| php::push(all, c.copy(0)));
                forget_syntax(c)
            }),
        ),
        (
            "public registerUndefinedTokenParserCallback(callable $callable): void",
            Some(|c| {
                c.change("parserCallbacks", |all| php::push(all, c.copy(0)));
                forget_syntax(c)
            }),
        ),
        (
            "public registerUndefinedFilterCallback(callable $callable): void",
            Some(|c| add_callback(c, 0)),
        ),
        (
            "public registerUndefinedFunctionCallback(callable $callable): void",
            Some(|c| add_callback(c, 1)),
        ),
        (
            "public registerUndefinedTestCallback(callable $callable): void",
            Some(|c| add_callback(c, 2)),
        ),
    ],
    ..EMPTY
}];

fn class_name(value: &Zval) -> &str {
    php::object(value)
        .map(php::Object::class_name)
        .unwrap_or_default()
}

// The names of the properties for each kind of callables.
const ADDED: [&str; 3] = ["addedFilter", "addedFunction", "addedTest"];
const ALL: [&str; 3] = ["allFilter", "allFunction", "allTest"];
const LATE: [&str; 3] = ["lateFilter", "lateFunction", "lateTest"];
const CALLBACKS: [&str; 3] = ["callbacksFilter", "callbacksFunction", "callbacksTest"];

fn kind(name: &[u8]) -> R<usize> {
    match KINDS.iter().position(|kind| kind.as_bytes() == name) {
        Some(kind) => Ok(kind),
        None => fail("There is no such kind of callables"),
    }
}

fn values(list: &Zval) -> impl Iterator<Item = &Zval> {
    let pairs = list.array().into_iter().flat_map(php::pairs);
    pairs.map(|(_, value)| value.dereference())
}

fn not_started(call: &Call, what: &str) -> R<()> {
    if !php::truthy(&call.get("isStarted")) {
        return Ok(());
    }
    Err(exception(
        "LogicException",
        &format!("Unable to add {what} as extensions have already been initialized."),
    ))
}

fn forget_syntax(call: &Call) -> R<Zval> {
    call.set("needsPhp", php::null());
    call.set("syntax", php::null());
    Ok(php::null())
}

fn forget(call: &Call) -> R<Zval> {
    for all in ALL {
        call.set(all, php::null());
    }
    forget_syntax(call)
}

// Extensions.

fn extension(call: &Call, class: &[u8]) -> Zval {
    let start = class.iter().take_while(|c| **c == b'\\').count();
    let all = call.get("extensions");
    let found = all.array().and_then(|all| {
        let class = php::string(&class[start..]);
        php::get_name(all, &class)
    });
    found.map(php::copy).unwrap_or_default()
}

fn get_extension(call: &Call, class: &[u8]) -> R<Zval> {
    if class == PHP_CORE {
        return method(&extension(call, CORE_EXTENSION.as_bytes()), "php", &[]);
    }
    let found = extension(call, class);
    if !found.is_null() {
        return Ok(found);
    }
    fail(format!(
        "The \"{}\" extension is not enabled.",
        syntax::show(class)
    ))
}

fn extension_for(call: &Call) -> R<Zval> {
    let found = get_extension(call, call.text(0))?;
    if class_name(&found) == ESCAPER_EXTENSION {
        extensions::use_environment(&found, call.arg(1));
    }
    // The extension itself may be made by a runtime loader.
    if class_name(&found) == ATTRIBUTES {
        let class = method(&found, "getclass", &[])?;
        let interface = "Shopware\\PHPExtension\\Twig\\Extension\\ExtensionInterface";
        let args = [
            class.shallow_clone(),
            php::string(interface),
            php::bool(true),
        ];
        if php::truthy(&php::call("is_a", &args)?) {
            return method(call.arg(1), "getruntime", &[class]);
        }
    }
    Ok(found)
}

fn add_extension(call: &Call) -> R<Zval> {
    let extension = call.arg(0);
    let class = match php::object(extension).is_some_and(|o| o.descends_from(ATTRIBUTES)) {
        true => method(extension, "getclass", &[])?,
        false => php::string(class_name(extension)),
    };
    let failed = |why: &str| {
        let class = show(&class);
        Err(exception(
            "LogicException",
            &format!("Unable to register extension \"{class}\" as {why}."),
        ))
    };
    if php::truthy(&call.get("isStarted")) {
        return failed("extensions have already been initialized");
    }
    let known = call.get("extensions");
    if known
        .array()
        .is_some_and(|all| php::get(all, &class).is_some())
    {
        return failed("it is already registered");
    }
    drop(known);
    call.change("extensions", |all| php::set(all, &class, call.copy(0)))?;
    forget(call)
}

fn last_modified(call: &Call) -> R<Zval> {
    let mut last = 0;
    let all = call.get("extensions");
    for extension in values(&all) {
        let time = if is_a(extension, "Extension\\LastModifiedExtensionInterface") {
            method(extension, "getlastmodified", &[])?
        } else if let Some(file) = php::class_file(class_name(extension)) {
            let file = php::string(file);
            match php::truthy(&php::call("is_file", &[file.shallow_clone()])?) {
                true => php::call("filemtime", &[file])?,
                false => php::null(),
            }
        } else {
            php::null()
        };
        last = last.max(time.long().unwrap_or(0));
    }
    Ok(php::int(last))
}

fn globals(call: &Call) -> R<Zval> {
    let known = call.get("globals");
    if !known.is_null() {
        return Ok(known);
    }
    let mut globals = php::list([]);
    let all = call.get("extensions");
    for extension in values(&all) {
        if !is_a(extension, "Extension\\GlobalsInterface") {
            continue;
        }
        let added = method(extension, "getglobals", &[])?;
        for (name, _) in added.array().into_iter().flat_map(php::pairs) {
            if let Some(name) = name.long() {
                let class = php::call("get_debug_type", &[php::copy(extension)])?;
                php::deprecate(&format!(
                    "Since twig/twig 3.32: Using the integer name \"{name}\" for a global in extension \"{}\" is deprecated as Twig might reindex it; Twig 4.0 will preserve it. Use a non-integer name instead.",
                    show(&class)
                ))?;
            }
        }
        globals = php::call("array_merge", &[globals, added])?;
    }
    if php::truthy(&call.get("isStarted")) {
        call.set("globals", globals.shallow_clone());
    }
    Ok(globals)
}

fn is_native(extension: &Zval) -> bool {
    const NATIVE: [&str; 5] = [
        CORE_EXTENSION,
        ESCAPER_EXTENSION,
        SANDBOX_EXTENSION,
        "Shopware\\PHPExtension\\Twig\\Extension\\OptimizerExtension",
        "Shopware\\PHPExtension\\Twig\\Extension\\YieldNotReadyExtension",
    ];
    // All of them are final.
    NATIVE.contains(&class_name(extension))
}

// Filters, functions and tests.

fn add(call: &Call, kind: usize) -> R<Zval> {
    let name = method(call.arg(0), "getname", &[])?;
    not_started(call, &format!("{} \"{}\"", KINDS[kind], show(&name)))?;
    call.change(ADDED[kind], |all| php::set(all, &name, call.copy(0)))?;
    forget(call)
}

fn add_callback(call: &Call, kind: usize) -> R<Zval> {
    call.change(CALLBACKS[kind], |all| {
        php::push(all, call.copy(0));
    });
    Ok(php::null())
}

fn all(call: &Call, kind: usize) -> R<Zval> {
    let known = call.get(ALL[kind]);
    if known.is_array() {
        return Ok(known);
    }
    call.set("isStarted", php::bool(true));
    let mut found = [php::list([]), php::list([]), php::list([])];
    let extensions = call.get("extensions");
    for extension in values(&extensions).filter(|e| !is_native(e)) {
        for (getter, found) in ["getfilters", "getfunctions", "gettests"]
            .into_iter()
            .zip(&mut found)
        {
            let list = method(extension, getter, &[])?;
            php::each(&list, |_, callable| {
                let name = method(&callable, "getname", &[])?;
                if let Some(found) = php::array_mut(found) {
                    php::set(found, &name, callable)?;
                }
                Ok(true)
            })?;
        }
    }
    for (index, mut found) in found.into_iter().enumerate() {
        let added = call.get(ADDED[index]);
        if added.array().is_some_and(|added| !added.is_empty()) {
            found = php::call("array_merge", &[found, added])?;
        }
        call.set(ALL[index], found);
    }
    Ok(call.get(ALL[kind]))
}

/// What the stars of a pattern stand for, if a name matches it. As with
/// `(.*?)`, each one takes as little as it can.
fn captures<'a>(pattern: &[u8], name: &'a [u8]) -> Option<Vec<&'a [u8]>> {
    let mut parts = pattern.split(|c| *c == b'*');
    let mut rest = name.strip_prefix(parts.next()?)?;
    let mut parts: Vec<_> = parts.collect();
    let last = parts.pop()?;
    let mut found = Vec::new();
    for part in parts {
        let at = match part.is_empty() {
            true => 0,
            false => rest.windows(part.len()).position(|window| window == part)?,
        };
        found.push(&rest[..at]);
        rest = &rest[at + part.len()..];
    }
    found.push(rest.strip_suffix(last)?);
    let is_line = |text: &&[u8]| !text.contains(&b'\n');
    found.iter().all(is_line).then_some(found)
}

fn find(call: &Call, kind: usize, name: &Zval) -> R<Zval> {
    let all = all(call, kind)?;
    if let Some(found) = all.array().and_then(|all| php::get(all, name)) {
        return Ok(php::copy(found));
    }
    let late = LATE[kind];
    let known = call.get(late);
    if let Some(found) = known.array().and_then(|late| php::get(late, name)) {
        return Ok(php::copy(found));
    }
    drop(known);
    let text = php::to_bytes(name)?;
    for (pattern, callable) in all.array().into_iter().flat_map(php::pairs) {
        let Some(stars) = php::bytes(&pattern)
            .filter(|pattern| pattern.contains(&b'*'))
            .and_then(|pattern| captures(pattern, &text))
        else {
            continue;
        };
        let stars = php::list(stars.into_iter().map(php::string));
        return method(
            callable,
            "withdynamicarguments",
            &[php::copy(name), pattern, stars],
        );
    }
    let callbacks = call.get(CALLBACKS[kind]);
    for callback in values(&callbacks) {
        let callable = php::call_value(callback, &[php::copy(name)], None)?;
        if callable.is_false() {
            continue;
        }
        if is_a(&callable, crate::classes::callables::BASE) && needs_php(&callable) {
            // The template is compiled again, and the callback may answer only once.
            call.change(late, |late| php::set(late, name, callable.shallow_clone()))?;
        }
        return Ok(callable);
    }
    Ok(php::null())
}

fn signature(call: &Call) -> R<Zval> {
    let get = |kind| call.get(ADDED[kind]);
    let args = [
        get(0),
        get(1),
        get(2),
        call.get("tokenParsers"),
        call.get("nodeVisitors"),
    ];
    let is_empty = |list: &Zval| list.array().is_none_or(|list| list.is_empty());
    if args.iter().all(is_empty) {
        return Ok(php::string(""));
    }
    php::call_static(
        "Shopware\\PHPExtension\\Twig\\Internal\\Signature",
        "of",
        &args,
    )
}

// Syntax.

fn syntax(call: &Call) -> R<Zval> {
    all(call, 0)?;
    let known = call.get("syntax");
    if !known.is_null() {
        return Ok(known);
    }
    let args = [
        call.this.shallow_clone(),
        call.get("tokenParsers"),
        call.get("nodeVisitors"),
        call.get("parserCallbacks"),
    ];
    let syntax = php::new_object(SYNTAX, &args)?;
    call.set("syntax", syntax.shallow_clone());
    Ok(syntax)
}

fn builtins(call: &Call, kind: usize) -> R<Zval> {
    let all = method(&syntax(call)?, "builtins", &[])?;
    let found = all.array().and_then(|all| all.get(KINDS[kind]));
    Ok(found.map(php::copy).unwrap_or_default())
}

fn asks_for_php(call: &Call) -> R<Zval> {
    let known = call.get("needsPhp");
    if !known.is_null() {
        return Ok(known);
    }
    let needs = find_need(call)?;
    call.set("needsPhp", php::bool(needs));
    Ok(php::bool(needs))
}

/// Whether an environment was given its own lexer, tags or the like directly.
pub fn has_own_syntax(set: &Zval) -> bool {
    let parts = [
        "isCustom",
        "tokenParsers",
        "nodeVisitors",
        "parserCallbacks",
    ];
    let get = |part| property(set, "ExtensionSet", part);
    parts.iter().any(|part| php::truthy(&get(part)))
}

fn find_need(call: &Call) -> R<bool> {
    if has_own_syntax(&call.this) {
        return Ok(true);
    }
    let extensions = call.get("extensions");
    for extension in values(&extensions).filter(|e| !is_native(e)) {
        if changes_syntax(extension)? {
            return Ok(true);
        }
    }
    for kind in 0..KINDS.len() {
        let all = all(call, kind)?;
        if values(&all).any(|c| is_a(c, crate::classes::callables::BASE) && needs_php(c)) {
            return Ok(true);
        }
    }
    Ok(false)
}

/// What a method of an extension gives, as an array.
fn list(extension: &Zval, name: &str) -> R<Zval> {
    let Some(object) = php::object(extension) else {
        return Ok(php::list([]));
    };
    let list = php::call_method(object, name, &[])?.unwrap_or_else(|| php::list([]));
    if list.is_array() || !is_iterable(&list) {
        return Ok(list);
    }
    php::call("iterator_to_array", &[list, php::bool(false)])
}

/// Whether an extension has tags, node visitors or operators.
fn changes_syntax(extension: &Zval) -> R<bool> {
    const PARSER: &str = "Shopware\\PHPExtension\\Twig\\TokenParser\\TokenParserInterface";
    let parsers = list(extension, "gettokenparsers")?;
    for parser in values(&parsers) {
        if !php::object(parser).is_some_and(|p| p.is_a_named(&php::string(PARSER))) {
            return Err(exception(
                "LogicException",
                &format!("getTokenParsers() must return an array of \\{PARSER}."),
            ));
        }
    }
    if php::truthy(&parsers) {
        return Ok(true);
    }
    // The native engine tells a profiler itself.
    let object = php::object(extension);
    let is_profiler = object.is_some_and(|o| {
        o.descends_from(PROFILER_EXTENSION)
            && o.declares("getnodevisitors") == Some(PROFILER_EXTENSION)
    });
    if !is_profiler && php::truthy(&list(extension, "getnodevisitors")?) {
        return Ok(true);
    }
    if php::truthy(&list(extension, "getexpressionparsers")?) {
        return Ok(true);
    }
    let operators = method(extension, "getoperators", &[])?;
    let class = class_name(extension);
    let wrong = |what: String| {
        Err(exception(
            "InvalidArgumentException",
            &format!("\"{class}::getOperators()\" must return an array {what}."),
        ))
    };
    let Some(list) = operators.array() else {
        let kind = php::call("get_debug_type", &[php::copy(&operators)])?;
        let mut kind = show(&kind);
        if !operators.is_resource() {
            kind += "#";
            kind += &show(&php::to_string(&operators)?);
        }
        return wrong(format!("with operators, got \"{kind}\""));
    };
    if list.len() != 2 {
        return wrong(format!("of 2 elements, got {}", list.len()));
    }
    Ok(values(&operators).any(php::truthy))
}

#[cfg(test)]
mod tests {
    use super::captures;

    #[test]
    fn stars_take_as_little_as_possible() {
        let captures = |pattern: &str, name: &'static str| {
            let found = captures(pattern.as_bytes(), name.as_bytes())?;
            let found = found.into_iter().map(|t| str::from_utf8(t).unwrap());
            Some(found.collect::<Vec<_>>())
        };
        assert_eq!(captures("*_path", "a_b_path"), Some(vec!["a_b"]));
        assert_eq!(captures("a_*_b_*", "a_1_b_2_b_3"), Some(vec!["1", "2_b_3"]));
        assert_eq!(captures("**", "ab"), Some(vec!["", "ab"]));
        assert_eq!(captures("a*a", "a"), None);
        assert_eq!(captures("x*", "ax"), None);
    }
}
