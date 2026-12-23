//! The classes around the sandbox. [`crate::engine::sandbox`] has the checks.

use ext_php_rs::types::Zval;

use crate::classes::errors::SECURITY;
use crate::classes::values::exception;
use crate::engine::error::{Fail, R};
use crate::engine::filters::method;
use crate::php;
use crate::php::native::{Call, Class, Const, EMPTY, Kind, is_a};

const NONE: Const = Const::Null;
const SANDBOX: &str = "Shopware\\PHPExtension\\Twig\\Sandbox\\Sandbox";
const EXTENSION: &str = "Shopware\\PHPExtension\\Twig\\Extension\\SandboxExtension";
const OPERATIONS: &str = "Shopware\\PHPExtension\\Twig\\Internal\\Operations";

pub const CLASSES: &[Class] = &[
    // Deprecated since Twig 3.27, without a replacement.
    Class {
        kind: Kind::Interface,
        name: "Sandbox\\SourcePolicyInterface",
        methods: &[("public enableSandbox(Source $source): bool", None)],
        ..EMPTY
    },
    Class {
        kind: Kind::Interface,
        name: "Sandbox\\SandboxInterface",
        methods: &[
            (
                "public render(string $name, array $context = []): string",
                None,
            ),
            (
                "public display(string $name, array $context = []): void",
                None,
            ),
            (
                "public stream(string $name, array $context = []): iterable",
                None,
            ),
            (
                "public renderBlock(string $name, string $block, array $context = []): string",
                None,
            ),
            (
                "public displayBlock(string $name, string $block, array $context = []): void",
                None,
            ),
            (
                "public streamBlock(string $name, string $block, array $context = []): iterable",
                None,
            ),
            (
                "public createTemplate(string $template, ?string $name = null): TemplateWrapper",
                None,
            ),
        ],
        ..EMPTY
    },
    // Renders templates that are not trusted.
    Class {
        kind: Kind::Final,
        name: "Sandbox\\Sandbox",
        interfaces: &["Sandbox\\SandboxInterface"],
        properties: &[("private env", NONE)],
        methods: &[
            (
                "public __construct(Environment $env, Sandbox\\SecurityPolicyInterface $policy)",
                Some(new_sandbox),
            ),
            (
                "public render(string $name, array $context = []): string",
                Some(|c| method(&c.get("env"), "render", &c.args)),
            ),
            (
                "public display(string $name, array $context = []): void",
                Some(|c| method(&c.get("env"), "display", &c.args)),
            ),
            (
                "public stream(string $name, array $context = []): iterable",
                Some(|c| {
                    let args = [c.get("env"), c.copy(0), php::string("stream"), c.copy(1)];
                    php::call_static(OPERATIONS, "stream", &args)
                }),
            ),
            (
                "public renderBlock(string $name, string $block, array $context = []): string",
                Some(|c| method(&load(c)?, "renderblock", &c.args[1..])),
            ),
            (
                "public displayBlock(string $name, string $block, array $context = []): void",
                Some(|c| method(&load(c)?, "displayblock", &c.args[1..])),
            ),
            (
                "public streamBlock(string $name, string $block, array $context = []): iterable",
                Some(|c| {
                    let name = php::string("streamBlock");
                    let args = [c.get("env"), c.copy(0), name, c.copy(1), c.copy(2)];
                    php::call_static(OPERATIONS, "stream", &args)
                }),
            ),
            (
                "public createTemplate(string $template, ?string $name = null): TemplateWrapper",
                Some(|c| method(&c.get("env"), "createtemplate", &c.args)),
            ),
        ],
        ..EMPTY
    },
    Class {
        kind: Kind::Final,
        name: "Extension\\SandboxExtension",
        parent: Some("Extension\\AbstractExtension"),
        properties: &[
            ("private policy", NONE),
            ("private sandboxed", NONE),
            ("private sourcePolicy", NONE),
            ("private state", NONE),
            ("private isEnabled", Const::Bool(false)),
            ("private checker", NONE),
        ],
        methods: &[
            (
                "public __construct(Sandbox\\SecurityPolicyInterface $policy, $sandboxed = false, ?Sandbox\\SourcePolicyInterface $sourcePolicy = null)",
                Some(new_extension),
            ),
            ("public enableSandbox(): void", Some(|c| enable(c, true))),
            ("public disableSandbox(): void", Some(|c| enable(c, false))),
            (
                "public isSandboxed(?Source $source = null): bool",
                Some(|c| Ok(php::bool(is_sandboxed(c, c.arg(0))?))),
            ),
            (
                "public isSandboxedGlobally(): bool",
                Some(|c| {
                    deprecate(c)?;
                    Ok(php::bool(php::truthy(&c.get("sandboxed"))))
                }),
            ),
            (
                "public checkSecurity($tags, $filters, $functions, $tests = [], $source = null): void",
                Some(check_security),
            ),
            (
                "public checkMethodAllowed($obj, $method, int $lineno = -1, ?Source $source = null): void",
                Some(|c| {
                    let check = || method(&c.get("policy"), "checkmethodallowed", &c.args[..2]);
                    checked(c, Some(c.arg(2)), c.arg(3), check)?;
                    Ok(php::null())
                }),
            ),
            (
                "public checkPropertyAllowed($obj, $property, int $lineno = -1, ?Source $source = null): void",
                Some(|c| {
                    let check = || method(&c.get("policy"), "checkpropertyallowed", &c.args[..2]);
                    checked(c, Some(c.arg(2)), c.arg(3), check)?;
                    Ok(php::null())
                }),
            ),
            // Gives the value back, or what replaces an iterator that had to be
            // read.
            (
                "public ensureToStringAllowed($obj, int $lineno = -1, ?Source $source = null)",
                Some(|c| allow_text(c, c.copy(0))),
            ),
            (
                "public ensureSpreadAllowed(iterable $obj, int $lineno = -1, ?Source $source = null): array",
                Some(|c| {
                    let mut all = php::list([]);
                    php::unpack(c.arg(0), "", |key, value| {
                        if let Some(all) = php::array_mut(&mut all) {
                            match key.is_string() {
                                true => php::set(all, &key, value)?,
                                false if key.is_long() => php::push(all, value),
                                false => {
                                    return Err(exception(
                                        "Error",
                                        "Keys must be of type int|string during array unpacking",
                                    ));
                                }
                            }
                        }
                        Ok(true)
                    })?;
                    allow_text(c, all)
                }),
            ),
            (
                "public getSecurityPolicy(): Sandbox\\SecurityPolicyInterface",
                Some(|c| Ok(c.get("policy"))),
            ),
            (
                "public setSecurityPolicy(Sandbox\\SecurityPolicyInterface $policy): void",
                Some(|c| {
                    c.set("policy", c.copy(0));
                    tell_checker(c, "setsecuritypolicy", c.copy(0))
                }),
            ),
            // What templates compiled to PHP use.
            (
                "public getChecker(): Sandbox\\SecurityChecker",
                Some(checker),
            ),
            // Takes the state of an environment with the `sandbox` option.
            (
                "public share(Internal\\SandboxState $state): void",
                Some(|c| {
                    c.set("state", c.copy(0));
                    tell_checker(c, "share", c.copy(0))
                }),
            ),
            (
                "public getTokenParsers(): array",
                Some(|_| one("TokenParser\\SandboxTokenParser")),
            ),
            (
                "public getNodeVisitors(): array",
                Some(|_| one("NodeVisitor\\SandboxNodeVisitor")),
            ),
        ],
        ..EMPTY
    },
    // The function `render_sandboxed`.
    Class {
        kind: Kind::Final,
        name: "Extension\\SandboxBridgeExtension",
        parent: Some("Extension\\AbstractExtension"),
        methods: &[(
            "public getFunctions(): array",
            Some(|_| {
                const NODE: &str = "Shopware\\PHPExtension\\Twig\\Node\\Expression\\FunctionNode\\RenderSandboxedFunction";
                const RUNTIME: &str = "Shopware\\PHPExtension\\Twig\\Runtime\\SandboxBridgeRuntime";
                let pair = |class, name| php::list([php::string(class), php::string(name)]);
                let mut options = php::list([]);
                if let Some(options) = php::array_mut(&mut options) {
                    let safe = php::string("is_safe_callback");
                    php::set_name(options, &safe, pair(NODE, "getSafe"));
                    php::set_name(options, &php::string("node_class"), php::string(NODE));
                }
                let args = [
                    php::string("render_sandboxed"),
                    pair(RUNTIME, "render"),
                    options,
                ];
                let function =
                    php::new_object("Shopware\\PHPExtension\\Twig\\TwigFunction", &args)?;
                Ok(php::list([function]))
            }),
        )],
        ..EMPTY
    },
    Class {
        kind: Kind::Final,
        name: "Runtime\\SandboxBridgeRuntime",
        interfaces: &["Extension\\RuntimeExtensionInterface"],
        properties: &[("private sandbox", NONE)],
        methods: &[
            (
                "public __construct(Sandbox\\SandboxInterface $sandbox)",
                Some(|c| {
                    c.set("sandbox", c.copy(0));
                    Ok(php::null())
                }),
            ),
            (
                "public render(string $name, array $context): string",
                Some(|c| method(&c.get("sandbox"), "render", &c.args)),
            ),
        ],
        ..EMPTY
    },
];

fn one(class: &str) -> R<Zval> {
    let class = format!("Shopware\\PHPExtension\\Twig\\{class}");
    Ok(php::list([php::new_object(&class, &[])?]))
}

// The sandbox.

fn load(call: &Call) -> R<Zval> {
    method(&call.get("env"), "load", &[call.copy(0)])
}

fn new_sandbox(call: &Call) -> R<Zval> {
    const POLICY: &str = "Shopware\\PHPExtension\\Twig\\Sandbox\\SecurityPolicy";
    let (env, policy) = (call.arg(0), call.arg(1));
    call.set("env", php::copy(env));
    if php::object(policy).is_some_and(|p| p.descends_from(POLICY))
        && !php::truthy(&method(policy, "isstrict", &[])?)
    {
        return Err(exception(
            "LogicException",
            "The sandbox requires a strict security policy, call \"setStrict(true)\" on a dedicated policy for this sandbox.",
        ));
    }
    let extension = php::new_object(EXTENSION, &[php::copy(policy), php::bool(true)]);
    let added = extension.and_then(|extension| method(env, "addextension", &[extension]));
    let Err(error) = added else {
        return Ok(php::null());
    };
    let Some(thrown) = php::take_exception() else {
        return Err(error);
    };
    if !php::object(&thrown).is_some_and(|e| e.is_a_named(&php::string("LogicException"))) {
        return Err(php::throw(thrown));
    }
    let message = format!(
        "The environment passed to \"{SANDBOX}\" must be dedicated to it: pass a freshly built environment that has no \"{EXTENSION}\" registered and has not been used yet."
    );
    let args = [php::string(message), php::int(0), thrown];
    Err(php::throw(php::new_object("LogicException", &args)?))
}

// The extension.

fn new_extension(call: &Call) -> R<Zval> {
    for (index, name) in ["policy", "sandboxed", "sourcePolicy"].iter().enumerate() {
        call.set(name, call.copy(index));
    }
    if !call.arg(2).is_null() {
        php::deprecate(&format!(
            "Since twig/twig 3.27.0: The \"Shopware\\PHPExtension\\Twig\\Sandbox\\SourcePolicyInterface\" interface is deprecated with no replacement, do not pass an instance to \"{EXTENSION}\"."
        ))?;
    }
    let args = [php::bool(php::truthy(call.arg(1))), call.copy(2)];
    let state = php::new_object(
        "Shopware\\PHPExtension\\Twig\\Internal\\SandboxState",
        &args,
    )?;
    call.set("state", state);
    Ok(php::null())
}

fn deprecate(call: &Call) -> R<()> {
    php::deprecate(&format!(
        "Since twig/twig 3.29: The \"{}()\" method is deprecated, use \"{SANDBOX}\" to render untrusted templates instead.",
        call.method_name()
    ))
}

fn enable(call: &Call, on: bool) -> R<Zval> {
    deprecate(call)?;
    call.set("isEnabled", php::bool(on));
    method(&call.get("state"), "enable", &[php::bool(on)])?;
    tell_checker(call, "setsandboxed", php::bool(on))
}

fn tell_checker(call: &Call, name: &str, value: Zval) -> R<Zval> {
    let checker = call.get("checker");
    if !checker.is_null() {
        method(&checker, name, &[value])?;
    }
    Ok(php::null())
}

fn is_sandboxed(call: &Call, source: &Zval) -> R<bool> {
    if php::truthy(&method(&call.get("state"), "ison", &[])?) {
        return Ok(true);
    }
    let checker = call.get("checker");
    if !checker.is_null() && php::truthy(&method(&checker, "issandboxed", &[])?) {
        return Ok(true);
    }
    let policy = call.get("sourcePolicy");
    if source.is_null() || policy.is_null() {
        return Ok(false);
    }
    let answer = method(&policy, "enablesandbox", &[php::copy(source)])?;
    Ok(php::truthy(&answer))
}

/// Runs a check in a sandbox. An error of the policy gets to know the place.
fn checked(
    call: &Call,
    line: Option<&Zval>,
    source: &Zval,
    check: impl FnOnce() -> R<Zval>,
) -> R<Zval> {
    if !is_sandboxed(call, source)? {
        return Ok(php::null());
    }
    let error = match check() {
        Err(Fail::Thrown) => Fail::Thrown,
        result => return result,
    };
    let Some(thrown) = php::take_exception() else {
        return Err(error);
    };
    if is_a(&thrown, SECURITY) {
        method(&thrown, "setsourcecontext", &[php::copy(source)])?;
        if let Some(line) = line {
            method(&thrown, "settemplateline", &[php::copy(line)])?;
        }
    }
    Err(php::throw(thrown))
}

fn allow_text(call: &Call, value: Zval) -> R<Zval> {
    let allowed = checked(call, Some(call.arg(1)), call.arg(2), || {
        let args = [call.get("policy"), value.shallow_clone()];
        method(&call.get("state"), "allowtext", &args)
    })?;
    Ok(if allowed.is_null() { value } else { allowed })
}

fn check_security(call: &Call) -> R<Zval> {
    let (mut tests, mut source) = (call.copy(3), call.copy(4));
    if is_source(&tests) || tests.is_null() && call.given < 5 {
        php::deprecate(&format!(
            "Since twig/twig 3.28: Passing a \"Shopware\\PHPExtension\\Twig\\Source\" as the 4th argument of \"{}()\" is deprecated; pass an array of tests instead.",
            call.method_name()
        ))?;
        source = tests;
        tests = php::list([]);
    }
    if !source.is_null() && !is_source(&source) {
        return Err(php::wrong_type(
            &source,
            &format!("{}(): Argument #5 ($source)", call.method_name()),
            "?Shopware\\PHPExtension\\Twig\\Source",
        ));
    }
    checked(call, None, &source, || {
        let args = [call.copy(0), call.copy(1), call.copy(2), tests];
        method(&call.get("policy"), "checksecurity", &args)
    })?;
    Ok(php::null())
}

fn is_source(value: &Zval) -> bool {
    php::object(value).is_some_and(|o| o.descends_from("Shopware\\PHPExtension\\Twig\\Source"))
}

fn checker(call: &Call) -> R<Zval> {
    let known = call.get("checker");
    if !known.is_null() {
        return Ok(known);
    }
    let args = [
        call.get("policy"),
        php::bool(php::truthy(&call.get("sandboxed"))),
        call.get("sourcePolicy"),
    ];
    let class = "Shopware\\PHPExtension\\Twig\\Sandbox\\SecurityChecker";
    let checker = php::new_object(class, &args)?;
    call.set("checker", checker.shallow_clone());
    method(&checker, "setsandboxed", &[call.get("isEnabled")])?;
    method(&checker, "share", &[call.get("state")])?;
    Ok(checker)
}
