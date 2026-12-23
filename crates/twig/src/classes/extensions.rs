//! The extensions that every environment has, and what own ones build on.

use ext_php_rs::types::Zval;

use crate::classes::values::exception;
use crate::engine::error::R;
use crate::engine::filters::method;
use crate::php;
use crate::php::native::{Call, Class, Const, EMPTY, Kind, Table, property, set_property};

const ESCAPER_RUNTIME: &str = "Shopware\\PHPExtension\\Twig\\Runtime\\EscaperRuntime";
const PHP_CORE: &str = "Shopware\\PHPExtension\\Twig\\Internal\\Php\\CoreExtension";

pub const CLASSES: &[Class] = &[
    Class {
        kind: Kind::Interface,
        name: "Extension\\ExtensionInterface",
        methods: &[
            ("public getTokenParsers()", None),
            ("public getNodeVisitors()", None),
            ("public getOperators()", None),
            ("public getFilters()", None),
            ("public getTests()", None),
            ("public getFunctions()", None),
        ],
        ..EMPTY
    },
    Class {
        kind: Kind::Interface,
        name: "Extension\\LastModifiedExtensionInterface",
        interfaces: &["Extension\\ExtensionInterface"],
        methods: &[("public getLastModified(): int", None)],
        ..EMPTY
    },
    Class {
        kind: Kind::Interface,
        name: "Extension\\GlobalsInterface",
        methods: &[("public getGlobals(): array", None)],
        ..EMPTY
    },
    Class {
        kind: Kind::Interface,
        name: "Extension\\RuntimeExtensionInterface",
        ..EMPTY
    },
    Class {
        kind: Kind::Interface,
        name: "RuntimeLoader\\RuntimeLoaderInterface",
        methods: &[("public load(string $class)", None)],
        ..EMPTY
    },
    Class {
        kind: Kind::Abstract,
        name: "Extension\\AbstractExtension",
        interfaces: &["Extension\\LastModifiedExtensionInterface"],
        methods: &[
            ("public getTokenParsers()", Some(nothing)),
            ("public getNodeVisitors()", Some(nothing)),
            (
                "public getOperators()",
                Some(|_| Ok(php::list([php::list([]), php::list([])]))),
            ),
            ("public getExpressionParsers(): array", Some(nothing)),
            ("public getFilters()", Some(nothing)),
            ("public getTests()", Some(nothing)),
            ("public getFunctions()", Some(nothing)),
            ("public getLastModified(): int", Some(last_modified)),
        ],
        ..EMPTY
    },
    Class {
        kind: Kind::Final,
        name: "Extension\\CoreExtension",
        parent: Some("Extension\\AbstractExtension"),
        constants: &[(
            "ARRAY_LIKE_CLASSES",
            Const::List(&[
                Const::Str("ArrayIterator"),
                Const::Str("ArrayObject"),
                Const::Str("CachingIterator"),
                Const::Str("RecursiveArrayIterator"),
                Const::Str("RecursiveCachingIterator"),
                Const::Str("SplDoublyLinkedList"),
                Const::Str("SplFixedArray"),
                Const::Str("SplObjectStorage"),
                Const::Str("SplQueue"),
                Const::Str("SplStack"),
                Const::Str("WeakMap"),
            ]),
        )],
        properties: &[
            (
                "private dateFormats",
                Const::List(&[Const::Str("F j, Y H:i"), Const::Str("%d days")]),
            ),
            (
                "private numberFormat",
                Const::List(&[Const::Int(0), Const::Str("."), Const::Str(",")]),
            ),
            ("private timezone", Const::Null),
            ("private php", Const::Null),
        ],
        methods: &[
            // The functions of Twig for PHP code. The native engine has its own.
            ("public php(): Internal\\Php\\CoreExtension", Some(core)),
            (
                "public static __callStatic(string $name, array $arguments): mixed",
                Some(call_core),
            ),
            (
                "public __call(string $name, array $arguments): mixed",
                Some(call_core),
            ),
            (
                "public getTokenParsers(): array",
                Some(|c| method(&core(c)?, "gettokenparsers", &[])),
            ),
            (
                "public getFilters(): array",
                Some(|c| method(&core(c)?, "getfilters", &[])),
            ),
            (
                "public getFunctions(): array",
                Some(|c| method(&core(c)?, "getfunctions", &[])),
            ),
            (
                "public getTests(): array",
                Some(|c| method(&core(c)?, "gettests", &[])),
            ),
            (
                "public getNodeVisitors(): array",
                Some(|c| method(&core(c)?, "getnodevisitors", &[])),
            ),
            (
                "public getExpressionParsers(): array",
                Some(|c| method(&core(c)?, "getexpressionparsers", &[])),
            ),
            (
                "public setDateFormat(?string $format = null, ?string $dateIntervalFormat = null): void",
                Some(|c| {
                    c.change("dateFormats", |formats| {
                        for index in 0..2 {
                            if !c.arg(index).is_null() {
                                let _ = formats.insert(index as i64, c.copy(index));
                            }
                        }
                    });
                    tell_core(c, "setdateformat", &[c.copy(0), c.copy(1)])
                }),
            ),
            (
                "public getDateFormat(): array",
                Some(|c| Ok(c.get("dateFormats"))),
            ),
            (
                "public setTimezone(\\DateTimeZone|string $timezone): void",
                Some(|c| {
                    let zone = to_zone(c.arg(0))?;
                    c.set("timezone", zone.shallow_clone());
                    tell_core(c, "settimezone", &[zone])
                }),
            ),
            ("public getTimezone(): \\DateTimeZone", Some(timezone)),
            (
                "public setNumberFormat(int $decimal, string $decimalPoint, string $thousandSep): void",
                Some(|c| {
                    let format = [c.copy(0), c.copy(1), c.copy(2)];
                    tell_core(c, "setnumberformat", &format)?;
                    c.set("numberFormat", php::list(format));
                    Ok(php::null())
                }),
            ),
            (
                "public getNumberFormat(): array",
                Some(|c| Ok(c.get("numberFormat"))),
            ),
            (
                "public formatDate($date, $format = null, $timezone = null): string",
                Some(|c| {
                    let is_interval = php::object(c.arg(0))
                        .is_some_and(|o| o.is_a_named(&php::string("DateInterval")));
                    let format = match c.arg(1).is_null() {
                        true => item(&c.get("dateFormats"), i64::from(is_interval)),
                        false => c.copy(1),
                    };
                    let date = match is_interval {
                        true => c.copy(0),
                        false => convert_date(c, c.arg(0), c.arg(2))?,
                    };
                    method(&date, "format", &[format])
                }),
            ),
            (
                "public convertDate($date = null, $timezone = null)",
                Some(|c| convert_date(c, c.arg(0), c.arg(1))),
            ),
            (
                "public formatNumber($number, $decimal = null, $decimalPoint = null, $thousandSep = null): string",
                Some(|c| {
                    let defaults = c.get("numberFormat");
                    let mut args = vec![php::float(php::to_float(c.arg(0)))];
                    for index in 1..4 {
                        args.push(match c.arg(index).is_null() {
                            true => item(&defaults, index as i64 - 1),
                            false => c.copy(index),
                        });
                    }
                    php::call("number_format", &args)
                }),
            ),
        ],
        ..EMPTY
    },
    Class {
        name: "FileExtensionEscapingStrategy",
        methods: &[(
            "public static guess(string $name)",
            Some(|c| {
                let name = c.text(0);
                if name.ends_with(b"/") || name.ends_with(b"\\") {
                    return Ok(php::string("html"));
                }
                let name = name.strip_suffix(b".twig").unwrap_or(name);
                let file = name.rsplit(|c| *c == b'/').next().unwrap_or(name);
                let end = file.iter().rposition(|c| *c == b'.');
                let end = end.map_or(&b""[..], |at| &file[at + 1..]);
                Ok(match end {
                    b"js" | b"json" => php::string("js"),
                    b"css" => php::string("css"),
                    b"txt" => php::bool(false),
                    _ => php::string("html"),
                })
            }),
        )],
        ..EMPTY
    },
    Class {
        kind: Kind::Final,
        name: "Extension\\EscaperExtension",
        parent: Some("Extension\\AbstractExtension"),
        properties: &[
            ("private defaultStrategy", Const::Null),
            // What a callable gave for the templates that were used last.
            ("private resolved", Const::List(&[])),
            ("private environment", Const::Null),
            ("private escaper", Const::Null),
            ("private escapers", Const::List(&[])),
        ],
        methods: &[
            (
                "public __construct($defaultStrategy = 'html')",
                Some(|c| c.call("setdefaultstrategy", &[c.copy(0)])),
            ),
            (
                "public setDefaultStrategy($defaultStrategy): void",
                Some(|c| {
                    c.set("resolved", php::list([]));
                    let strategy = match php::bytes(c.arg(0)) {
                        Some(b"name") => php::list([
                            php::string(
                                "Shopware\\PHPExtension\\Twig\\FileExtensionEscapingStrategy",
                            ),
                            php::string("guess"),
                        ]),
                        _ => c.copy(0),
                    };
                    c.set("defaultStrategy", strategy);
                    Ok(php::null())
                }),
            ),
            (
                "public getDefaultStrategy(string $name)",
                Some(default_strategy),
            ),
            (
                "public getTokenParsers(): array",
                Some(|_| one("TokenParser\\AutoEscapeTokenParser", &[])),
            ),
            (
                "public getNodeVisitors(): array",
                Some(|_| one("NodeVisitor\\EscaperNodeVisitor", &[])),
            ),
            ("public getFilters(): array", Some(escaper_filters)),
            (
                "public static escapeFilterIsSafe(Node\\Node $filterArgs)",
                Some(|c| {
                    let mut safe = php::list([php::string("html")]);
                    php::each(c.arg(0), |_, arg| {
                        let constant = php::string(
                            "Shopware\\PHPExtension\\Twig\\Node\\Expression\\ConstantExpression",
                        );
                        let is_constant =
                            php::object(&arg).is_some_and(|arg| arg.is_a_named(&constant));
                        safe = match is_constant {
                            true => {
                                php::list([method(&arg, "getattribute", &[php::string("value")])?])
                            }
                            false => php::list([]),
                        };
                        Ok(false)
                    })?;
                    Ok(safe)
                }),
            ),
            // Deprecated in favour of the methods of `EscaperRuntime`.
            (
                "public setEnvironment(Environment $environment): void",
                Some(|c| {
                    is_old(c, "setEnvironment", UNNEEDED)?;
                    use_environment(&c.this, c.arg(0));
                    Ok(php::null())
                }),
            ),
            (
                "public setEscaperRuntime(Runtime\\EscaperRuntime $escaper): void",
                Some(|c| {
                    is_old(c, "setEscaperRuntime", UNNEEDED)?;
                    c.set("escaper", c.copy(0));
                    Ok(php::null())
                }),
            ),
            (
                "public setEscaper($strategy, callable $callable): void",
                Some(|c| {
                    is_old(
                        c,
                        "setEscaper",
                        &use_instead(
                            "setEscaper",
                            " (be warned that Environment is not passed anymore to the callable)",
                        ),
                    )?;
                    let set = c.change("escapers", |all| php::set(all, c.arg(0), c.copy(1)));
                    set?;
                    let escaper = escaper(c, "setEscaper")?;
                    let args = [c.copy(1), c.get("environment")];
                    let with_environment = php::call_static(
                        "Shopware\\PHPExtension\\Twig\\Internal\\Operations",
                        "escaper",
                        &args,
                    )?;
                    method(&escaper, "setescaper", &[c.copy(0), with_environment])
                }),
            ),
            (
                "public getEscapers()",
                Some(|c| {
                    is_old(c, "getEscapers", &use_instead("getEscaper", ""))?;
                    Ok(c.get("escapers"))
                }),
            ),
            (
                "public setSafeClasses(array $safeClasses = []): void",
                Some(|c| {
                    is_old(c, "setSafeClasses", &use_instead("setSafeClasses", ""))?;
                    let escaper = escaper(c, "setSafeClasses")?;
                    method(&escaper, "setsafeclasses", &[c.copy(0)])
                }),
            ),
            (
                "public addSafeClass(string $class, array $strategies): void",
                Some(|c| {
                    is_old(c, "addSafeClass", &use_instead("addSafeClass", ""))?;
                    let escaper = escaper(c, "addSafeClass")?;
                    method(&escaper, "addsafeclass", &[c.copy(0), c.copy(1)])
                }),
            ),
        ],
        ..EMPTY
    },
    Class {
        kind: Kind::Final,
        name: "Extension\\YieldNotReadyExtension",
        parent: Some("Extension\\AbstractExtension"),
        properties: &[("private useYield", Const::Null)],
        methods: &[
            (
                "public __construct(bool $useYield)",
                Some(|c| {
                    c.set("useYield", c.copy(0));
                    Ok(php::null())
                }),
            ),
            (
                "public getNodeVisitors(): array",
                Some(|c| {
                    one(
                        "NodeVisitor\\YieldNotReadyNodeVisitor",
                        &[c.get("useYield")],
                    )
                }),
            ),
        ],
        ..EMPTY
    },
    // For templates that are compiled to PHP. The native engine always optimizes.
    Class {
        kind: Kind::Final,
        name: "Extension\\OptimizerExtension",
        parent: Some("Extension\\AbstractExtension"),
        properties: &[("private optimizers", Const::Null)],
        methods: &[
            (
                "public __construct(int $optimizers = -1)",
                Some(|c| {
                    c.set("optimizers", c.copy(0));
                    Ok(php::null())
                }),
            ),
            (
                "public getNodeVisitors(): array",
                Some(|c| one("NodeVisitor\\OptimizerNodeVisitor", &[c.get("optimizers")])),
            ),
        ],
        ..EMPTY
    },
    Class {
        kind: Kind::Final,
        name: "Extension\\DebugExtension",
        parent: Some("Extension\\AbstractExtension"),
        methods: &[
            ("public getFunctions(): array", Some(debug_functions)),
            (
                "public static dump(Environment $env, $context, ...$vars)",
                Some(dump),
            ),
        ],
        ..EMPTY
    },
    // Measures how long templates, blocks and macros take.
    Class {
        name: "Extension\\ProfilerExtension",
        parent: Some("Extension\\AbstractExtension"),
        properties: &[("private actives", Const::List(&[]))],
        methods: &[
            (
                "public __construct(Profiler\\Profile $profile)",
                Some(|c| {
                    c.change("actives", |all| php::push(all, c.copy(0)));
                    Ok(php::null())
                }),
            ),
            (
                "public enter(Profiler\\Profile $profile)",
                Some(|c| {
                    let all = c.get("actives");
                    if let Some(first) = all.array().and_then(|all| all.get(0i64)) {
                        method(first, "addprofile", &[c.copy(0)])?;
                    }
                    let rest = all.array().into_iter().flat_map(php::pairs);
                    let rest = rest.map(|(_, value)| php::copy(value));
                    c.set("actives", php::list(std::iter::once(c.copy(0)).chain(rest)));
                    Ok(php::null())
                }),
            ),
            (
                "public leave(Profiler\\Profile $profile)",
                Some(|c| {
                    method(c.arg(0), "leave", &[])?;
                    let all = c.get("actives");
                    let rest = all.array().into_iter().flat_map(php::pairs).skip(1);
                    let rest: Vec<_> = rest.map(|(_, value)| php::copy(value)).collect();
                    let last = rest.first().filter(|_| rest.len() == 1).map(php::copy);
                    c.set("actives", php::list(rest));
                    if let Some(last) = last {
                        method(&last, "leave", &[])?;
                    }
                    Ok(php::null())
                }),
            ),
            (
                "public getNodeVisitors(): array",
                Some(|c| {
                    let class =
                        "Shopware\\PHPExtension\\Twig\\Profiler\\NodeVisitor\\ProfilerNodeVisitor";
                    let visitor = php::new_object(class, &[php::string(c.class_name())])?;
                    Ok(php::list([visitor]))
                }),
            ),
        ],
        ..EMPTY
    },
    Class {
        kind: Kind::Final,
        name: "Extension\\StringLoaderExtension",
        parent: Some("Extension\\AbstractExtension"),
        methods: &[
            (
                "public getFunctions(): array",
                Some(|c| {
                    static OPTIONS: Table =
                        Table::new(Const::Map(&[("needs_environment", Const::Bool(true))]));
                    let callable = php::list([
                        php::string(c.class_name()),
                        php::string("templateFromString"),
                    ]);
                    let name = php::string("template_from_string");
                    one("TwigFunction", &[name, callable, OPTIONS.get()])
                }),
            ),
            (
                "public static templateFromString(Environment $env, string|\\Stringable $template, ?string $name = null): TemplateWrapper",
                Some(|c| {
                    let template = php::to_string(c.arg(1))?;
                    method(c.arg(0), "createtemplate", &[template, c.copy(2)])
                }),
            ),
        ],
        ..EMPTY
    },
    Class {
        name: "RuntimeLoader\\FactoryRuntimeLoader",
        interfaces: &["RuntimeLoader\\RuntimeLoaderInterface"],
        properties: &[("private map", Const::List(&[]))],
        methods: &[
            (
                "public __construct(array $map = [])",
                Some(|c| {
                    c.set("map", c.copy(0));
                    Ok(php::null())
                }),
            ),
            (
                "public load(string $class)",
                Some(|c| {
                    let map = c.get("map");
                    let factory = map.array().and_then(|map| php::get(map, c.arg(0)));
                    match factory.filter(|factory| !factory.dereference().is_null()) {
                        Some(factory) => php::call_value(&php::copy(factory), &[], None),
                        None => Ok(php::null()),
                    }
                }),
            ),
        ],
        ..EMPTY
    },
    Class {
        name: "RuntimeLoader\\ContainerRuntimeLoader",
        interfaces: &["RuntimeLoader\\RuntimeLoaderInterface"],
        properties: &[("private container", Const::Null)],
        methods: &[
            (
                "public __construct(\\Psr\\Container\\ContainerInterface $container)",
                Some(|c| {
                    c.set("container", c.copy(0));
                    Ok(php::null())
                }),
            ),
            (
                "public load(string $class)",
                Some(|c| {
                    let container = c.get("container");
                    match php::truthy(&method(&container, "has", &[c.copy(0)])?) {
                        true => method(&container, "get", &[c.copy(0)]),
                        false => Ok(php::null()),
                    }
                }),
            ),
        ],
        ..EMPTY
    },
];

fn nothing(_: &Call) -> R<Zval> {
    Ok(php::list([]))
}

/// A list with one new object. The class is relative to the namespace of Twig.
fn one(class: &str, args: &[Zval]) -> R<Zval> {
    let class = format!("Shopware\\PHPExtension\\Twig\\{class}");
    Ok(php::list([php::new_object(&class, args)?]))
}

fn item(list: &Zval, index: i64) -> Zval {
    let value = list.array().and_then(|list| list.get(index));
    value.map(php::copy).unwrap_or_default()
}

/// When the file of an extension changed, or the one of its runtime.
fn last_modified(call: &Call) -> R<Zval> {
    let Some(file) = php::class_file(call.class_name()).filter(|file| !php::is_own_code(file))
    else {
        return Ok(php::int(php::library_time()));
    };
    let mut time = 0;
    let runtime = file
        .strip_suffix(b"Extension.php")
        .map(|start| [start, b"Runtime.php"].concat());
    for file in std::iter::once(file).chain(runtime) {
        let file = php::string(file);
        if php::truthy(&php::call("is_file", &[file.shallow_clone()])?) {
            let changed = php::call("filemtime", &[file])?.long();
            time = time.max(changed.unwrap_or(0));
        }
    }
    Ok(php::int(time))
}

// The core.

fn core(call: &Call) -> R<Zval> {
    let known = call.get("php");
    if !known.is_null() {
        return Ok(known);
    }
    let core = php::new_object(PHP_CORE, &[])?;
    let dates = call.get("dateFormats");
    method(&core, "setdateformat", &[item(&dates, 0), item(&dates, 1)])?;
    let numbers = call.get("numberFormat");
    let numbers = [item(&numbers, 0), item(&numbers, 1), item(&numbers, 2)];
    method(&core, "setnumberformat", &numbers)?;
    let zone = call.get("timezone");
    if !zone.is_null() {
        method(&core, "settimezone", &[zone])?;
    }
    call.set("php", core.shallow_clone());
    Ok(core)
}

/// Templates that are compiled to PHP use the same settings.
fn tell_core(call: &Call, name: &str, args: &[Zval]) -> R<Zval> {
    let core = call.get("php");
    if !core.is_null() {
        method(&core, name, args)?;
    }
    Ok(php::null())
}

fn call_core(call: &Call) -> R<Zval> {
    let callable = php::list([php::string(PHP_CORE), call.copy(0)]);
    if !php::is_callable(&callable) {
        php::check()?;
        return Err(exception(
            "Error",
            &format!(
                "Call to undefined method Shopware\\PHPExtension\\Twig\\Extension\\CoreExtension::{}()",
                crate::engine::render::show(call.arg(0))
            ),
        ));
    }
    php::call("call_user_func_array", &[callable, call.copy(1)])
}

fn is_a(value: &Zval, class: &str) -> bool {
    php::object(value).is_some_and(|object| object.is_a_named(&php::string(class)))
}

fn to_zone(zone: &Zval) -> R<Zval> {
    if is_a(zone, "DateTimeZone") {
        return Ok(php::copy(zone));
    }
    php::new_object("DateTimeZone", &[php::copy(zone)])
}

fn timezone(call: &Call) -> R<Zval> {
    let known = call.get("timezone");
    if !known.is_null() {
        return Ok(known);
    }
    let zone = to_zone(&php::call("date_default_timezone_get", &[])?)?;
    call.set("timezone", zone.shallow_clone());
    tell_core(call, "settimezone", &[zone.shallow_clone()])?;
    Ok(zone)
}

/// The time zone `false` keeps that of the date.
fn convert_date(call: &Call, date: &Zval, zone: &Zval) -> R<Zval> {
    let keeps_zone = zone.is_false();
    let zone = match keeps_zone || zone.is_null() {
        true => call.call("gettimezone", &[])?,
        false => to_zone(zone)?,
    };
    let new = |args: &[Zval]| php::new_object("DateTime", args);
    if date.is_null() || php::bytes(date) == Some(&b"now"[..]) {
        return new(&[php::string("now"), zone]);
    }
    let date = if let Some(object) = php::object(date).filter(|_| is_a(date, "DateTimeInterface")) {
        php::clone_object(object)?
    } else if let Some(time) = date.double().filter(|time| time.is_finite()) {
        let args = [
            php::float(time),
            php::int(6),
            php::string("."),
            php::string(""),
        ];
        let time = php::to_bytes(&php::call("number_format", &args)?)?;
        new(&[php::string([b"@", &time[..]].concat())])?
    } else {
        let text = php::to_bytes(date)?;
        let digits = text.strip_prefix(b"-").unwrap_or(&text);
        match !digits.is_empty() && digits.iter().all(u8::is_ascii_digit) {
            true => new(&[php::string([b"@", &text[..]].concat())])?,
            false => new(&[php::copy(date)])?,
        }
    };
    if keeps_zone {
        return Ok(date);
    }
    method(&date, "settimezone", &[zone])
}

// The escaper.

const UNNEEDED: &str = " and not needed if you are using methods from \"Shopware\\PHPExtension\\Twig\\Runtime\\EscaperRuntime\"";

fn use_instead(method: &str, more: &str) -> String {
    format!(", use the \"{ESCAPER_RUNTIME}::{method}()\" method instead{more}")
}

fn is_old(call: &Call, method: &str, advice: &str) -> R<()> {
    let class = call.class_name();
    php::deprecate(&format!(
        "Since twig/twig 3.10: The \"{class}::{method}()\" method is deprecated{advice}."
    ))
}

fn default_strategy(call: &Call) -> R<Zval> {
    let strategy = call.get("defaultStrategy");
    if strategy.is_string() || strategy.is_false() {
        return Ok(strategy);
    }
    let resolved = call.get("resolved");
    if let Some(known) = resolved.array().and_then(|all| php::get(all, call.arg(0))) {
        return Ok(php::copy(known));
    }
    let count = resolved.array().map_or(0, |all| all.len());
    drop(resolved);
    let found = php::call_value(&strategy, &[call.copy(0)], None)?;
    let set = call.change("resolved", |all| {
        let first = php::pairs(all).next().map(|(first, _)| first);
        if let Some(first) = first.filter(|_| count >= 1000) {
            php::remove(all, &first);
        }
        php::set(all, call.arg(0), found.shallow_clone())
    });
    set?;
    Ok(found)
}

fn escaper_filters(call: &Call) -> R<Zval> {
    let new = |name: &str, callable: Zval, options: Zval| {
        let class = "Shopware\\PHPExtension\\Twig\\TwigFilter";
        php::new_object(class, &[php::string(name), callable, options])
    };
    let escape = || php::list([php::string(ESCAPER_RUNTIME), php::string("escape")]);
    let safe = php::list([
        php::string(call.class_name()),
        php::string("escapeFilterIsSafe"),
    ]);
    let options = |items: [(&str, Zval); 2]| {
        let mut options = ext_php_rs::types::ZendHashTable::new();
        for (name, value) in items {
            php::set_name(&mut options, &php::string(name), value);
        }
        php::array(options)
    };
    let node = |name: &str| {
        php::string(format!(
            "Shopware\\PHPExtension\\Twig\\Node\\Expression\\Filter\\{name}"
        ))
    };
    let escaped = options([
        ("is_safe_callback", safe),
        ("node_class", node("EscapeFilter")),
    ]);
    let raw = options([
        ("is_safe", php::list([php::string("all")])),
        ("node_class", node("RawFilter")),
    ]);
    Ok(php::list([
        new("escape", escape(), escaped.shallow_clone())?,
        new("e", escape(), escaped)?,
        new("raw", php::null(), raw)?,
    ]))
}

/// The environment that the deprecated methods of the extension use.
pub fn use_environment(extension: &Zval, environment: &Zval) {
    const CLASS: &str = "Extension\\EscaperExtension";
    if !php::identical(&property(extension, CLASS, "environment"), environment) {
        set_property(extension, CLASS, "environment", environment);
        set_property(extension, CLASS, "escaper", &php::null());
    }
}

fn escaper(call: &Call, name: &str) -> R<Zval> {
    let known = call.get("escaper");
    if !known.is_null() {
        return Ok(known);
    }
    let environment = call.get("environment");
    if environment.is_null() {
        let class = call.class_name();
        return Err(exception(
            "LogicException",
            &format!("You must call \"setEnvironment()\" before calling \"{class}::{name}()\"."),
        ));
    }
    let escaper = method(&environment, "getruntime", &[php::string(ESCAPER_RUNTIME)])?;
    call.set("escaper", escaper.shallow_clone());
    Ok(escaper)
}

// Debugging.

fn debug_functions(_: &Call) -> R<Zval> {
    const CLASS: &str = "Shopware\\PHPExtension\\Twig\\Extension\\DebugExtension";
    let ini = |name| php::call("ini_get", &[php::string(name)]);
    // Xdebug can replace `var_dump` by a function that prints HTML.
    let is_safe = php::bytes(&php::call("php_sapi_name", &[])?) == Some(&b"cli"[..])
        || php::truthy(&php::call("extension_loaded", &[php::string("xdebug")])?)
            && php::to_bytes(&ini("xdebug.mode")?)?
                .windows(7)
                .any(|part| part == b"develop")
            && {
                let html = ini("html_errors")?;
                html.is_false() || php::truthy(&html)
            };
    let mut options = php::list([]);
    if let Some(options) = php::array_mut(&mut options) {
        let mut add = |name, value| php::set_name(options, &php::string(name), value);
        add("is_safe", php::list(is_safe.then(|| php::string("html"))));
        add("needs_context", php::bool(true));
        add("needs_environment", php::bool(true));
        add("is_variadic", php::bool(true));
    }
    let args = [
        php::string("dump"),
        php::list([php::string(CLASS), php::string("dump")]),
        options,
    ];
    let function = php::new_object("Shopware\\PHPExtension\\Twig\\TwigFunction", &args)?;
    Ok(php::list([function]))
}

fn dump(call: &Call) -> R<Zval> {
    const WRAPPER: &str = "Shopware\\PHPExtension\\Twig\\TemplateWrapper";
    if !php::truthy(&method(call.arg(0), "isdebug", &[])?) {
        return Ok(php::null());
    }
    let var_dump = php::string("var_dump");
    php::call("ob_start", &[])?;
    if let Some(vars) = call.arg(2).array().filter(|vars| !vars.is_empty()) {
        let (named, listed): (Vec<_>, Vec<_>) =
            php::pairs(vars).partition(|(name, _)| name.is_string());
        let listed: Vec<_> = listed.iter().map(|(_, value)| php::copy(value)).collect();
        let mut names = php::list([]);
        if let Some(names) = php::array_mut(&mut names) {
            for (name, value) in named {
                php::set_name(names, &name, php::copy(value));
            }
        }
        let names = names.array().filter(|names| !names.is_empty());
        php::call_value(&var_dump, &listed, names)?;
    } else {
        let mut shown = php::list([]);
        if let Some(shown) = php::array_mut(&mut shown) {
            for (name, value) in call.arg(1).array().into_iter().flat_map(php::pairs) {
                if !php::object(value).is_some_and(|o| o.descends_from(WRAPPER)) {
                    php::set(shown, &name, php::copy(value))?;
                }
            }
        }
        php::call_value(&var_dump, &[shown], None)?;
    }
    php::call("ob_get_clean", &[])
}
