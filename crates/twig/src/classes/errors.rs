//! The classes of the errors. [`crate::engine::error`] makes objects of them.

use ext_php_rs::types::Zval;

use crate::engine::error::R;
use crate::engine::filters::method;
use crate::php;
use crate::php::native::{Call, Class, Const, EMPTY, Kind, property, set_property};

pub const ERROR: &str = "Error\\Error";
const NONE: Const = Const::Null;

pub const CLASSES: &[Class] = &[
    Class {
        name: ERROR,
        parent: Some("\\Exception"),
        properties: &[
            ("private templateLine", Const::Int(-1)),
            ("private source", NONE),
            ("private rawMessage", Const::Str("")),
            // Where the error was made, which `file` and `line` do not show.
            ("private phpFile", Const::Str("")),
            ("private phpLine", Const::Int(0)),
            ("private columnno", NONE),
        ],
        methods: &[
            (
                "public __construct(string $message, int $lineno = -1, ?Source $source = null, ?\\Throwable $previous = null, ?int $columnno = null)",
                Some(|c| {
                    let set = |name, value: Zval| set_property(&c.this, ERROR, name, &value);
                    set("templateLine", c.copy(1));
                    set("source", c.copy(2));
                    set("columnno", c.copy(4));
                    start(&c.this, c.arg(0), c.arg(3))
                }),
            ),
            (
                "public getRawMessage(): string",
                Some(|c| Ok(c.get("rawMessage"))),
            ),
            (
                "public getTemplateLine(): int",
                Some(|c| Ok(c.get("templateLine"))),
            ),
            (
                "public setTemplateLine(int $lineno): void",
                Some(|c| change(c, "templateLine")),
            ),
            (
                "public getTemplateColumn(): ?int",
                Some(|c| Ok(c.get("columnno"))),
            ),
            (
                "public setTemplateColumn(?int $columnno): void",
                Some(|c| change(c, "columnno")),
            ),
            (
                "public getSourceContext(): ?Source",
                Some(|c| Ok(c.get("source"))),
            ),
            (
                "public setSourceContext(?Source $source = null): void",
                Some(|c| change(c, "source")),
            ),
            // Finds the line of a template that was compiled to PHP. The native
            // engine always knows it.
            (
                "public guess(): void",
                Some(|c| {
                    if c.get("templateLine").long().unwrap_or(-1) > -1 {
                        return Ok(php::null());
                    }
                    let line = find_line(&c.this)?;
                    c.set("templateLine", php::int(line.unwrap_or(0)));
                    update(&c.this)
                }),
            ),
            (
                "public appendMessage($rawMessage): void",
                Some(|c| {
                    let mut text = php::to_bytes(&c.get("rawMessage"))?;
                    text.extend(php::to_bytes(c.arg(0))?);
                    c.set("rawMessage", php::string(text));
                    update(&c.this)
                }),
            ),
        ],
        ..EMPTY
    },
    Class {
        name: "Error\\SyntaxError",
        parent: Some(ERROR),
        methods: &[(
            "public addSuggestions(string $name, array $items): void",
            Some(add_suggestions),
        )],
        ..EMPTY
    },
    Class {
        name: "Error\\RuntimeError",
        parent: Some(ERROR),
        ..EMPTY
    },
    Class {
        name: "Error\\LoaderError",
        parent: Some(ERROR),
        ..EMPTY
    },
    Class {
        name: SECURITY,
        parent: Some(ERROR),
        ..EMPTY
    },
    Class {
        kind: Kind::Final,
        name: "Sandbox\\SecurityNotAllowedTagError",
        parent: Some(SECURITY),
        properties: &[("private tagName", NONE)],
        methods: &[
            (
                "public __construct(string $message, string $tagName)",
                Some(|c| refuse(c, &["tagName"])),
            ),
            (
                "public getTagName(): string",
                Some(|c| Ok(c.get("tagName"))),
            ),
        ],
        ..EMPTY
    },
    Class {
        kind: Kind::Final,
        name: "Sandbox\\SecurityNotAllowedFilterError",
        parent: Some(SECURITY),
        properties: &[("private filterName", NONE)],
        methods: &[
            (
                "public __construct(string $message, string $functionName)",
                Some(|c| refuse(c, &["filterName"])),
            ),
            (
                "public getFilterName(): string",
                Some(|c| Ok(c.get("filterName"))),
            ),
        ],
        ..EMPTY
    },
    Class {
        kind: Kind::Final,
        name: "Sandbox\\SecurityNotAllowedFunctionError",
        parent: Some(SECURITY),
        properties: &[("private functionName", NONE)],
        methods: &[
            (
                "public __construct(string $message, string $functionName)",
                Some(|c| refuse(c, &["functionName"])),
            ),
            (
                "public getFunctionName(): string",
                Some(|c| Ok(c.get("functionName"))),
            ),
        ],
        ..EMPTY
    },
    Class {
        kind: Kind::Final,
        name: "Sandbox\\SecurityNotAllowedTestError",
        parent: Some(SECURITY),
        properties: &[("private testName", NONE)],
        methods: &[
            (
                "public __construct(string $message, string $testName)",
                Some(|c| refuse(c, &["testName"])),
            ),
            (
                "public getTestName(): string",
                Some(|c| Ok(c.get("testName"))),
            ),
        ],
        ..EMPTY
    },
    Class {
        kind: Kind::Final,
        name: "Sandbox\\SecurityNotAllowedMethodError",
        parent: Some(SECURITY),
        properties: &[("private className", NONE), ("private methodName", NONE)],
        methods: &[
            (
                "public __construct(string $message, string $className, string $methodName)",
                Some(|c| refuse(c, &["className", "methodName"])),
            ),
            (
                "public getClassName(): string",
                Some(|c| Ok(c.get("className"))),
            ),
            (
                "public getMethodName(): string",
                Some(|c| Ok(c.get("methodName"))),
            ),
        ],
        ..EMPTY
    },
    Class {
        kind: Kind::Final,
        name: "Sandbox\\SecurityNotAllowedPropertyError",
        parent: Some(SECURITY),
        properties: &[("private className", NONE), ("private propertyName", NONE)],
        methods: &[
            (
                "public __construct(string $message, string $className, string $propertyName)",
                Some(|c| refuse(c, &["className", "propertyName"])),
            ),
            (
                "public getClassName(): string",
                Some(|c| Ok(c.get("className"))),
            ),
            (
                "public getPropertyName(): string",
                Some(|c| Ok(c.get("propertyName"))),
            ),
        ],
        ..EMPTY
    },
];

pub const SECURITY: &str = "Sandbox\\SecurityError";

/// What the constructors have in common.
fn start(error: &Zval, message: &Zval, previous: &Zval) -> R<Zval> {
    if !previous.is_null() {
        php::set_exception_property(error, "previous", previous);
    }
    let set = |name, value: Zval| set_property(error, ERROR, name, &value);
    set("phpFile", method(error, "getfile", &[])?);
    set("phpLine", method(error, "getline", &[])?);
    set("rawMessage", php::copy(message));
    update(error)
}

fn refuse(call: &Call, names: &[&str]) -> R<Zval> {
    for (index, name) in names.iter().enumerate() {
        call.set(name, call.copy(index + 1));
    }
    start(&call.this, call.arg(0), &php::null())
}

fn change(call: &Call, name: &str) -> R<Zval> {
    call.set(name, call.copy(0));
    update(&call.this)
}

/// Puts the name and the line of the template into the message.
fn update(error: &Zval) -> R<Zval> {
    let get = |name| property(error, ERROR, name);
    let source = get("source");
    let line = get("templateLine").long().unwrap_or(-1);
    let mut name = Vec::new();
    if source.is_object() {
        let path = method(&source, "getpath", &[])?;
        if php::bytes(&path).is_some_and(|path| !path.is_empty()) {
            php::set_exception_property(error, "file", &path);
            let line = php::int(if line > 0 { line } else { -1 });
            php::set_exception_property(error, "line", &line);
        }
        name = php::to_bytes(&method(&source, "getname", &[])?)?;
    }
    let mut message = php::to_bytes(&get("rawMessage"))?;
    let end = message.pop_if(|end| matches!(end, b'.' | b'?'));
    if !name.is_empty() {
        message.extend_from_slice(b" in \"");
        message.extend(name);
        message.push(b'"');
    }
    if line > 0 {
        message.extend(format!(" at line {line}").into_bytes());
        if let Some(column) = get("columnno").long() {
            message.extend(format!(" column {column}").into_bytes());
        }
    }
    message.extend(end);
    php::set_exception_property(error, "message", &php::string(message));
    Ok(php::null())
}

fn add_suggestions(call: &Call) -> R<Zval> {
    let name = call.text(0);
    let mut found = php::list([]);
    for (_, item) in call.arg(1).array().into_iter().flat_map(php::pairs) {
        let item = php::to_string(item)?;
        let distance = php::call("levenshtein", &[call.copy(0), item.shallow_clone()])?;
        let is_close = distance.long().unwrap_or(0) * 3 <= name.len() as i64;
        let text = php::bytes(&item).unwrap_or_default();
        let contains = name.is_empty() || text.windows(name.len()).any(|part| part == name);
        if (is_close || contains)
            && let Some(found) = php::array_mut(&mut found)
        {
            php::set(found, &item, distance)?;
        }
    }
    let mut found: Vec<_> = (found.array().into_iter().flat_map(php::pairs))
        .map(|(name, distance)| Ok((distance.long().unwrap_or(0), php::to_bytes(&name)?)))
        .collect::<R<_>>()?;
    if found.is_empty() {
        return Ok(php::null());
    }
    found.sort_by_key(|(distance, _)| *distance);
    let names: Vec<_> = found.into_iter().map(|(_, name)| name).collect();
    let text = [b" Did you mean \"", &*names.join(&b"\", \""[..]), b"\"?"].concat();
    call.call("appendmessage", &[php::string(text)])
}

/// The line in the template for the place in its PHP code where this error or
/// one before it comes from.
fn find_line(error: &Zval) -> R<Option<i64>> {
    const TEMPLATE: &str = "Shopware\\PHPExtension\\Twig\\Template";
    const PROVIDE_OBJECT_IGNORE_ARGS: i64 = 3;
    let trace = php::call("debug_backtrace", &[php::int(PROVIDE_OBJECT_IGNORE_ARGS)])?;
    let mut template = None;
    for (_, frame) in trace.array().into_iter().flat_map(php::pairs) {
        let object = frame.array().and_then(|frame| frame.get("object"));
        let Some(object) =
            object.filter(|o| php::object(o).is_some_and(|object| object.descends_from(TEMPLATE)))
        else {
            continue;
        };
        let source = property(error, ERROR, "source");
        let name = method(&source, "getname", &[])?;
        if php::identical(&name, &method(object, "gettemplatename", &[])?) {
            template = Some(php::copy(object));
            break;
        }
    }
    let Some(template) = template else {
        return Ok(None);
    };
    let class = php::object(&template).map(php::Object::class_name);
    let file = class.and_then(php::class_file);
    let mut errors = vec![php::copy(error)];
    while let Some(last) = errors.last() {
        let previous = method(last, "getprevious", &[])?;
        if previous.is_null() {
            break;
        }
        errors.push(previous);
    }
    let line_of = |frame_file: Option<&Zval>, line: Option<&Zval>| {
        let is_here = frame_file.and_then(php::bytes) == file.as_deref();
        match line.filter(|line| is_here && !line.is_null()) {
            Some(line) => {
                let line = method(&template, "gettemplatelineforcodeline", &[php::copy(line)])?;
                Ok(line.long())
            }
            None => Ok(None),
        }
    };
    for error in errors.iter().rev() {
        let (first, line) = match crate::php::native::is_a(error, ERROR) {
            true => (
                property(error, ERROR, "phpFile"),
                property(error, ERROR, "phpLine"),
            ),
            false => (
                method(error, "getfile", &[])?,
                method(error, "getline", &[])?,
            ),
        };
        if let Some(line) = line_of(Some(&first), Some(&line))? {
            return Ok(Some(line));
        }
        let trace = method(error, "gettrace", &[])?;
        for (_, frame) in trace.array().into_iter().flat_map(php::pairs) {
            let get = |name| frame.array().and_then(|frame| frame.get(name));
            if let Some(line) = line_of(get("file"), get("line"))? {
                return Ok(Some(line));
            }
        }
    }
    Ok(None)
}
