//! `TwigFilter`, `TwigFunction` and `TwigTest`.

use ext_php_rs::types::Zval;

use crate::classes::values::exception;
use crate::engine::error::R;
use crate::engine::filters::method;
use crate::php;
use crate::php::native::{Call, Class, Const, EMPTY, Kind, Table, is_a, property, set_property};

pub const BASE: &str = "AbstractTwigCallable";
const INFO: &str = "DeprecatedCallableInfo";
const FALSE: Const = Const::Bool(false);

const DEFAULTS: Const = Const::Map(&[
    ("needs_environment", FALSE),
    ("needs_context", FALSE),
    ("needs_charset", FALSE),
    ("needs_is_sandboxed", FALSE),
    ("is_variadic", FALSE),
    ("always_allowed_in_sandbox", FALSE),
    ("deprecation_info", Const::Null),
    ("deprecated", FALSE),
    ("deprecating_package", Const::Str("")),
    ("alternative", Const::Null),
]);

/// The node classes that the native engine has itself.
const NATIVE_NODES: [&str; 4] = [
    "Shopware\\PHPExtension\\Twig\\Node\\Expression\\FilterExpression",
    "Shopware\\PHPExtension\\Twig\\Node\\Expression\\FunctionExpression",
    "Shopware\\PHPExtension\\Twig\\Node\\Expression\\TestExpression",
    "Shopware\\PHPExtension\\Twig\\Node\\Expression\\FunctionNode\\RenderSandboxedFunction",
];

const CONSTRUCTOR: &str = "public __construct(string $name, $callable = null, array $options = [])";

pub const CLASSES: &[Class] = &[
    Class {
        kind: Kind::Interface,
        name: "TwigCallableInterface",
        interfaces: &["\\Stringable"],
        methods: &[
            ("public getName(): string", None),
            ("public getType(): string", None),
            ("public getDynamicName(): string", None),
            ("public getCallable()", None),
            ("public needsCharset(): bool", None),
            ("public needsEnvironment(): bool", None),
            ("public needsContext(): bool", None),
            (
                "public withDynamicArguments(string $name, string $dynamicName, array $arguments): self",
                None,
            ),
            ("public getArguments(): array", None),
            ("public isVariadic(): bool", None),
            ("public isDeprecated(): bool", None),
            ("public getDeprecatingPackage(): string", None),
            ("public getDeprecatedVersion(): string", None),
            ("public getAlternative(): ?string", None),
            ("public getMinimalNumberOfRequiredArguments(): int", None),
            ("public getNodeClass(): string", None),
        ],
        ..EMPTY
    },
    Class {
        kind: Kind::Final,
        name: INFO,
        properties: &[
            ("private type", Const::Null),
            ("private name", Const::Null),
            ("private package", Const::Null),
            ("private version", Const::Null),
            ("private altName", Const::Null),
            ("private altPackage", Const::Null),
            ("private altVersion", Const::Null),
        ],
        methods: &[
            (
                "public __construct(string $package, string $version, ?string $altName = null, ?string $altPackage = null, ?string $altVersion = null)",
                Some(|c| {
                    let names = ["package", "version", "altName", "altPackage", "altVersion"];
                    for (index, name) in names.into_iter().enumerate() {
                        c.set(name, c.copy(index));
                    }
                    Ok(php::null())
                }),
            ),
            (
                "public setType(string $type): void",
                Some(|c| {
                    c.set("type", c.copy(0));
                    Ok(php::null())
                }),
            ),
            (
                "public setName(string $name): void",
                Some(|c| {
                    c.set("name", c.copy(0));
                    Ok(php::null())
                }),
            ),
            (
                "public triggerDeprecation(?string $file = null, ?int $line = null): void",
                Some(trigger_deprecation),
            ),
        ],
        ..EMPTY
    },
    Class {
        kind: Kind::Abstract,
        name: BASE,
        interfaces: &["TwigCallableInterface"],
        properties: &[
            ("protected options", Const::Null),
            ("private name", Const::Null),
            ("private dynamicName", Const::Null),
            ("private callable", Const::Null),
            ("private arguments", Const::List(&[])),
        ],
        methods: &[
            (CONSTRUCTOR, Some(construct)),
            ("abstract public getType(): string", None),
            (
                "public __toString(): string",
                Some(|c| {
                    let name = c.get("name");
                    let name = php::bytes(&name).unwrap_or_default();
                    let class = c.class_name().as_bytes();
                    Ok(php::string([class, b"(", name, b")"].concat()))
                }),
            ),
            ("public getName(): string", Some(|c| Ok(c.get("name")))),
            ("public getOptions(): array", Some(|c| Ok(c.get("options")))),
            (
                "public needsPhp(): bool",
                Some(|c| Ok(php::bool(needs_php(&c.this)))),
            ),
            (
                "public getDynamicName(): string",
                Some(|c| Ok(c.get("dynamicName"))),
            ),
            ("public getCallable()", Some(|c| Ok(c.get("callable")))),
            (
                "public needsCharset(): bool",
                Some(|c| flag(c, "needs_charset")),
            ),
            (
                "public needsEnvironment(): bool",
                Some(|c| flag(c, "needs_environment")),
            ),
            (
                "public needsContext(): bool",
                Some(|c| flag(c, "needs_context")),
            ),
            (
                "public needsIsSandboxed(): bool",
                Some(|c| flag(c, "needs_is_sandboxed")),
            ),
            (
                "public isAlwaysAllowedInSandbox(): bool",
                Some(|c| flag(c, "always_allowed_in_sandbox")),
            ),
            (
                "public isVariadic(): bool",
                Some(|c| flag(c, "is_variadic")),
            ),
            (
                "public isDeprecated(): bool",
                Some(|c| flag(c, "deprecation_info")),
            ),
            (
                "public triggerDeprecation(?string $file = null, ?int $line = null): void",
                Some(|c| {
                    let info = option(&c.this, "deprecation_info");
                    method(&info, "triggerdeprecation", &[c.copy(0), c.copy(1)])
                }),
            ),
            (
                "public getArguments(): array",
                Some(|c| Ok(c.get("arguments"))),
            ),
            (
                "public setArguments(array $arguments): void",
                Some(|c| {
                    let class = c.class_name();
                    php::deprecate(&format!(
                        "Since twig/twig 3.12: The \"{class}::setArguments()\" method is deprecated, use \"{class}::withDynamicArguments()\" instead."
                    ))?;
                    c.set("arguments", c.copy(0));
                    Ok(php::null())
                }),
            ),
            (
                "public getDeprecatingPackage(): string",
                Some(|c| {
                    is_old(c, "getDeprecatingPackage")?;
                    Ok(option(&c.this, "deprecating_package"))
                }),
            ),
            (
                "public getDeprecatedVersion(): string",
                Some(|c| {
                    is_old(c, "getDeprecatedVersion")?;
                    let version = option(&c.this, "deprecated");
                    if version.is_bool() {
                        return Ok(php::string(""));
                    }
                    php::to_string(&version)
                }),
            ),
            (
                "public getAlternative(): ?string",
                Some(|c| {
                    is_old(c, "getAlternative")?;
                    Ok(option(&c.this, "alternative"))
                }),
            ),
            (
                "public withDynamicArguments(string $name, string $dynamicName, array $arguments): self",
                Some(with_dynamic_arguments),
            ),
            (
                "public getMinimalNumberOfRequiredArguments(): int",
                Some(|c| {
                    let options = c.get("options");
                    let needs = [
                        "needs_charset",
                        "needs_environment",
                        "needs_context",
                        "needs_is_sandboxed",
                    ];
                    let needs = needs.iter().filter(|need| {
                        options
                            .array()
                            .and_then(|o| o.get(**need))
                            .is_some_and(php::truthy)
                    });
                    let arguments = c.get("arguments");
                    let arguments = arguments.array().map_or(0, |a| a.len());
                    let input = usize::from(!is_a(&c.this, "TwigFunction"));
                    Ok(php::int((needs.count() + arguments + input) as i64))
                }),
            ),
        ],
        ..EMPTY
    },
    Class {
        kind: Kind::Final,
        name: "TwigFilter",
        parent: Some(BASE),
        methods: &[
            (CONSTRUCTOR, Some(construct)),
            (
                "public getNodeClass(): string",
                Some(|c| node_class(c, NATIVE_NODES[0])),
            ),
            (
                "public getType(): string",
                Some(|_| Ok(php::string("filter"))),
            ),
            ("public getSafe(Node\\Node $filterArgs): ?array", Some(safe)),
            (
                "public getPreservesSafety(): array",
                Some(|c| {
                    let kept = option(&c.this, "preserves_safety");
                    Ok(if kept.is_null() { php::list([]) } else { kept })
                }),
            ),
            (
                "public getPreEscape(): ?string",
                Some(|c| Ok(option(&c.this, "pre_escape"))),
            ),
        ],
        ..EMPTY
    },
    Class {
        kind: Kind::Final,
        name: "TwigFunction",
        parent: Some(BASE),
        methods: &[
            (CONSTRUCTOR, Some(construct)),
            (
                "public getNodeClass(): string",
                Some(|c| node_class(c, NATIVE_NODES[1])),
            ),
            (
                "public getType(): string",
                Some(|_| Ok(php::string("function"))),
            ),
            (
                "public getParserCallable(): ?callable",
                Some(|c| Ok(option(&c.this, "parser_callable"))),
            ),
            (
                "public getSafe(Node\\Node $functionArgs): ?array",
                Some(safe),
            ),
        ],
        ..EMPTY
    },
    Class {
        kind: Kind::Final,
        name: "TwigTest",
        parent: Some(BASE),
        methods: &[
            (CONSTRUCTOR, Some(construct)),
            (
                "public getNodeClass(): string",
                Some(|c| node_class(c, NATIVE_NODES[2])),
            ),
            (
                "public getType(): string",
                Some(|_| Ok(php::string("test"))),
            ),
            (
                "public needsCharset(): bool",
                Some(|_| Ok(php::bool(false))),
            ),
            (
                "public needsEnvironment(): bool",
                Some(|_| Ok(php::bool(false))),
            ),
            (
                "public needsContext(): bool",
                Some(|_| Ok(php::bool(false))),
            ),
            (
                "public hasOneMandatoryArgument(): bool",
                Some(|c| flag(c, "one_mandatory_argument")),
            ),
        ],
        ..EMPTY
    },
];

fn option(callable: &Zval, name: &str) -> Zval {
    let options = property(callable, BASE, "options");
    let value = options.array().and_then(|options| options.get(name));
    value.map(php::copy).unwrap_or_default()
}

fn flag(call: &Call, name: &str) -> R<Zval> {
    Ok(php::bool(php::truthy(&option(&call.this, name))))
}

fn node_class(call: &Call, default: &str) -> R<Zval> {
    let class = option(&call.this, "node_class");
    Ok(if class.is_null() {
        php::string(default)
    } else {
        class
    })
}

fn safe(call: &Call) -> R<Zval> {
    let safe = option(&call.this, "is_safe");
    if !safe.is_null() {
        return Ok(safe);
    }
    let callback = option(&call.this, "is_safe_callback");
    if callback.is_null() {
        return Ok(php::list([]));
    }
    php::call_value(&callback, &[call.copy(0)], None)
}

/// Whether only a template that is compiled to PHP can use it.
pub fn needs_php(callable: &Zval) -> bool {
    if !option(callable, "parser_callable").is_null() {
        return true;
    }
    let class = option(callable, "node_class");
    let Some(class) = php::bytes(&class) else {
        return false;
    };
    let class = class.strip_prefix(b"\\").unwrap_or(class);
    !NATIVE_NODES.iter().any(|node| node.as_bytes() == class)
}

fn construct(call: &Call) -> R<Zval> {
    static OPTIONS: Table = Table::new(DEFAULTS);
    let given = call.copy(2);
    let mut options = match given.array().is_some_and(|given| !given.is_empty()) {
        true => php::call("array_merge", &[OPTIONS.get(), given])?,
        false => OPTIONS.get(),
    };
    set_property(&call.this, BASE, "name", &call.copy(0));
    set_property(&call.this, BASE, "dynamicName", &call.copy(0));
    set_property(&call.this, BASE, "callable", &call.copy(1));
    let get = |options: &Zval, name| {
        let value = options.array().and_then(|options| options.get(name));
        value.map(php::copy).unwrap_or_default()
    };
    let mut info = get(&options, "deprecation_info");
    if php::truthy(&info) && !is_a(&info, INFO) {
        return Err(exception(
            "LogicException",
            "The \"deprecation_info\" option must be an instance of \"Shopware\\PHPExtension\\Twig\\DeprecatedCallableInfo\".",
        ));
    }
    let version = get(&options, "deprecated");
    if php::truthy(&version) {
        if php::truthy(&info) {
            return Err(exception(
                "LogicException",
                "When setting the \"deprecation_info\" option, you need to remove the obsolete deprecated options.",
            ));
        }
        php::deprecate(
            "Since twig/twig 3.15: Using the \"deprecated\", \"deprecating_package\", and \"alternative\" options is deprecated, pass a \"deprecation_info\" one instead.",
        )?;
        let args = [
            get(&options, "deprecating_package"),
            php::to_string(&version)?,
            php::null(),
            get(&options, "alternative"),
        ];
        info = php::new_object(
            "Shopware\\PHPExtension\\Twig\\DeprecatedCallableInfo",
            &args,
        )?;
        if let Some(options) = php::array_mut(&mut options) {
            let key = php::string("deprecation_info");
            php::set_name(options, &key, info.shallow_clone());
        }
    }
    set_property(&call.this, BASE, "options", &options);
    if info.is_object() {
        method(&info, "setname", &[call.copy(0)])?;
        method(&info, "settype", &[call.call("gettype", &[])?])?;
    }
    Ok(php::null())
}

fn is_old(call: &Call, name: &str) -> R<()> {
    let class = call.class_name();
    php::deprecate(&format!(
        "Since twig/twig 3.15: The \"Shopware\\PHPExtension\\Twig\\{BASE}::{name}\" method is deprecated, use \"{class}::triggerDeprecation()\" instead."
    ))
}

fn with_dynamic_arguments(call: &Call) -> R<Zval> {
    let dynamic = call.text(1);
    let expected = dynamic.iter().filter(|c| **c == b'*').count();
    let got = call.arg(2).array().map_or(0, |a| a.len());
    if expected != got {
        let kind = call.call("gettype", &[])?;
        php::deprecate(&format!(
            "Since twig/twig 3.32: Passing a dynamic argument count that does not match the wildcard count for {} \"{}\" is deprecated: expected {expected}, got {got}.",
            crate::engine::render::show(&kind),
            crate::engine::render::show(call.arg(1))
        ))?;
    }
    let Some(object) = php::object(&call.this) else {
        return Ok(php::null());
    };
    let new = php::clone_object(object)?;
    for (index, name) in ["name", "dynamicName", "arguments"].into_iter().enumerate() {
        set_property(&new, BASE, name, call.arg(index));
    }
    Ok(new)
}

fn trigger_deprecation(call: &Call) -> R<Zval> {
    let get = |name| {
        let value = call.get(name);
        String::from_utf8_lossy(php::bytes(&value).unwrap_or_default()).into_owned()
    };
    // As in PHP, "0" counts as no text.
    let is_set = |text: &str| !text.is_empty() && text != "0";
    let (package, version, kind) = (get("package"), get("version"), get("type"));
    let mut message = String::new();
    if !package.is_empty() || !version.is_empty() {
        message = format!("Since {package} {version}: ");
    }
    let (first, rest) = kind.split_at(kind.len().min(1));
    message += &format!(
        "Twig {}{rest} \"{}\" is deprecated",
        first.to_ascii_uppercase(),
        get("name")
    );
    let other = get("altName");
    if is_set(&other) {
        message += &format!("; use \"{other}\"");
        let (package, version) = (get("altPackage"), get("altVersion"));
        if is_set(&package) {
            message += &format!(" from the \"{package}\" package");
        }
        if is_set(&version) {
            message += &format!(" (available since version {version})");
        }
        message += " instead";
    }
    let file = String::from_utf8_lossy(call.text(0)).into_owned();
    if is_set(&file) {
        message += &format!(" in {file}");
        if let Some(line) = call.arg(1).long().filter(|line| *line != 0) {
            message += &format!(" at line {line}");
        }
    }
    php::deprecate(&(message + "."))?;
    Ok(php::null())
}
