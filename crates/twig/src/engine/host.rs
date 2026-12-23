//! What a template can use in an environment: the filters, functions and tests
//! that were added from PHP.

use std::cell::RefCell;
use std::rc::Rc;
use std::time::UNIX_EPOCH;

use ext_php_rs::types::Zval;

use crate::classes::environment::Environment;
use crate::engine::builtins::Safe;
use crate::engine::cache;
use crate::engine::compile::{Host, Lookup, Parameter, Registration, Rest, Signature};
use crate::engine::error::{Fail, R};
use crate::engine::filters::method;
use crate::engine::ir::{Needs, Target, UserCall};
use crate::engine::nodes;
use crate::php;
use syntax::ast::{Arg, Bytes, Strategy};
use syntax::delimiters::Delimiters;
use syntax::{Callable, CallableKind};

const PARAMETER: &str = "Shopware\\PHPExtension\\Twig\\Internal\\Parameter";
pub const ESCAPER_RUNTIME: &str = "Shopware\\PHPExtension\\Twig\\Runtime\\EscaperRuntime";
pub const CORE_EXTENSION: &str = "Shopware\\PHPExtension\\Twig\\Extension\\CoreExtension";
pub const ESCAPER_EXTENSION: &str = "Shopware\\PHPExtension\\Twig\\Extension\\EscaperExtension";
pub const PROFILER_EXTENSION: &str = "Shopware\\PHPExtension\\Twig\\Extension\\ProfilerExtension";
pub const SANDBOX_EXTENSION: &str = "Shopware\\PHPExtension\\Twig\\Extension\\SandboxExtension";

/// The extension set of an environment.
pub fn extensions(env: &Zval) -> R<Zval> {
    Ok(Environment::from(env)?.extensions.shallow_clone())
}

/// An extension, if the environment has it.
pub fn extension(env: &Zval, class: &str) -> R<Option<Zval>> {
    let set = extensions(env)?;
    let class = [php::string(class)];
    if !php::truthy(&method(&set, "hasextension", &class)?) {
        return Ok(None);
    }
    method(&set, "getextension", &class).map(Some)
}

/// Whether an extension wants to know what a render does.
pub fn is_profiler(extension: &Zval) -> R<bool> {
    let args = [php::copy(extension), php::string(PROFILER_EXTENSION)];
    Ok(php::truthy(&php::call("is_a", &args)?))
}

// Callables.

/// The `TwigFilter`, `TwigFunction` or `TwigTest` of a name, or `null`.
pub fn registered(env: &Zval, kind: CallableKind, name: &[u8]) -> R<Zval> {
    let getter = match kind {
        CallableKind::Filter => "getfilter",
        CallableKind::Function => "getfunction",
        CallableKind::Test => "gettest",
    };
    method(&extensions(env)?, getter, &[php::string(name)])
}

/// Finds a filter, function or test by its name.
pub fn lookup(env: &Zval, kind: CallableKind, name: &[u8]) -> R<Lookup> {
    let key = (kind as u8, name.to_vec());
    if let Some(known) = Environment::from(env)?.known.get(&key) {
        return Ok(known.clone());
    }
    let callable = registered(env, kind, name)?;
    let found = if php::object(&callable).is_some() {
        read_callable(env, kind, name, &callable)?
    } else {
        Lookup::Own
    };
    if !matches!(found, Lookup::Unsupported(_)) {
        Environment::change(env, |e| e.known.insert(key, found.clone()))?;
    }
    Ok(found)
}

fn option<'a>(options: &'a Zval, name: &str) -> Option<&'a Zval> {
    options
        .array()?
        .get(name)
        .map(Zval::dereference)
        .filter(|value| !value.is_null())
}

fn safe_option(options: &Zval, name: &str) -> Safe {
    option(options, name).map_or(Safe::NONE, safe_from)
}

fn safe_from(value: &Zval) -> Safe {
    let one = |v: &Zval| php::bytes(v).map_or(Safe::NONE, Safe::from_name);
    match value.array() {
        Some(list) => php::pairs(list).fold(Safe::NONE, |safe, (_, v)| safe.or(one(v))),
        None => one(value),
    }
}

/// The class and the method of a callable that is an array.
fn class_and_method(callable: &Zval) -> Option<(String, Bytes)> {
    let array = callable.array().filter(|a| a.len() == 2)?;
    let owner = array.get(0i64)?.dereference();
    let class = match php::object(owner) {
        Some(object) => object.class_name().to_owned(),
        None => String::from_utf8_lossy(php::bytes(owner)?)
            .trim_start_matches('\\')
            .to_owned(),
    };
    Some((class, php::bytes(array.get(1i64)?.dereference())?.to_vec()))
}

/// Why the native engine cannot call it.
fn unsupported(env: &Zval, callable: &Zval, object: &Zval) -> R<Option<&'static str>> {
    if php::truthy(&method(object, "needsphp", &[])?) {
        // Only a callback for unknown names can give one this late.
        Environment::change(env, |e| e.wants_php = true)?;
        return Ok(Some(
            "it has its own node class or parser, and the template that needs it is already running",
        ));
    }
    Ok(callable.is_null().then_some("it has no callable"))
}

fn read_callable(env: &Zval, kind: CallableKind, name: &[u8], object: &Zval) -> R<Lookup> {
    let callable = method(object, "getcallable", &[])?;
    let options = php::object(object)
        .map(|o| php::own_property(o, "options"))
        .unwrap_or_default();
    if let Some(reason) = unsupported(env, &callable, object)? {
        return Ok(Lookup::Unsupported(reason));
    }
    let captures = method(object, "getarguments", &[])?;
    let captures = match captures.array() {
        Some(list) => php::pairs(list)
            .map(|(_, v)| php::to_bytes(v))
            .collect::<R<_>>()?,
        None => Vec::new(),
    };
    let is_test = kind == CallableKind::Test;
    let is_true = |name| option(&options, name).is_some_and(php::truthy);
    let target = target(env, &callable)?;
    let file = match &target {
        Target::Static(class, _) | Target::Runtime(class, _) => {
            php::class_file(&String::from_utf8_lossy(class))
        }
        _ => None,
    };
    let registration = Registration {
        kind,
        name: name.to_vec(),
        target,
        file,
        slot: cache::slot(kind as u8, name),
        needs: Needs {
            // As in Twig, a test gets none of these.
            charset: !is_test && is_true("needs_charset"),
            environment: !is_test && is_true("needs_environment"),
            context: !is_test && is_true("needs_context"),
            is_sandboxed: is_true("needs_is_sandboxed"),
        },
        is_variadic: is_true("is_variadic"),
        syntax: Callable {
            one_mandatory_argument: is_true("one_mandatory_argument"),
            is_deprecated: is_true("deprecation_info"),
        },
        always_allowed: is_true("always_allowed_in_sandbox"),
        safe: safe_option(&options, "is_safe"),
        asks_for_safety: option(&options, "is_safe").is_none()
            && option(&options, "is_safe_callback").is_some(),
        preserves_safety: safe_option(&options, "preserves_safety"),
        pre_escape: option(&options, "pre_escape")
            .and_then(php::bytes)
            .map(Strategy::named),
    };
    Ok(Lookup::User(Rc::new(registration), captures))
}

/// Twig calls a method of a class on the runtime or extension of that class,
/// unless it is static.
fn target(env: &Zval, callable: &Zval) -> R<Target> {
    if let Some(function) = php::bytes(callable) {
        let Some(at) = function.windows(2).position(|pair| pair == b"::") else {
            return Ok(Target::Function(function.to_vec()));
        };
        return method_target(function[..at].to_vec(), function[at + 2..].to_vec());
    }
    let Some((class, method)) = class_and_method(callable) else {
        return Ok(Target::Registered);
    };
    let owner = callable
        .array()
        .and_then(|a| a.get(0i64))
        .map(php::copy)
        .unwrap_or_default();
    if !owner.is_object() {
        return method_target(class.into_bytes(), method);
    }
    let same = extension(env, &class)?.is_some_and(|e| php::identical(&e, &owner));
    Ok(if same {
        Target::Extension(class.into_bytes(), method)
    } else {
        Target::Registered
    })
}

fn method_target(class: Bytes, name: Bytes) -> R<Target> {
    let lower = php::string(name.to_ascii_lowercase());
    Ok(match php::is_static_method(&php::string(&class), &lower)? {
        Some(false) => Target::Runtime(class, name),
        // Also what `__callStatic` answers.
        _ => Target::Static(class, name),
    })
}

/// The PHP callable of a call in a template.
pub fn callable(env: &Zval, call: &UserCall) -> R<Zval> {
    if let Some(found) = Environment::from(env)?.callables.get(call.slot)
        && !found.is_null()
    {
        return Ok(php::copy(found));
    }
    let callable = match &call.target {
        Target::Function(name) => php::string(name),
        Target::Static(class, name) => php::list([php::string(class), php::string(name)]),
        Target::Runtime(class, name) => {
            let runtime = method(env, "getruntime", &[php::string(class)])?;
            php::list([runtime, php::string(name)])
        }
        Target::Extension(class, name) => {
            let owner = method(&extensions(env)?, "getextension", &[php::string(class)])?;
            php::list([owner, php::string(name)])
        }
        Target::Registered => method(&registered(env, call.kind, &call.name)?, "getcallable", &[])?,
    };
    Environment::change(env, |e| {
        if e.callables.len() <= call.slot {
            e.callables.resize_with(call.slot + 1, php::null);
        }
        e.callables[call.slot] = php::copy(&callable);
    })?;
    Ok(callable)
}

/// The parameters a template can give, and the file they are written in.
fn signature_of(env: &Zval, call: &Registration, captures: usize) -> R<(Signature, Option<Bytes>)> {
    let reflection = match &call.target {
        Target::Runtime(class, name)
        | Target::Extension(class, name)
        | Target::Static(class, name) => {
            php::new_object("ReflectionMethod", &[php::string(class), php::string(name)])
        }
        Target::Function(name) => php::new_object("ReflectionFunction", &[php::string(name)]),
        Target::Registered => {
            let callable = method(&registered(env, call.kind, &call.name)?, "getcallable", &[])?;
            php::call_static("Closure", "fromcallable", &[callable])
                .and_then(|closure| php::new_object("ReflectionFunction", &[closure]))
        }
    };
    let reflection = match reflection {
        Ok(reflection) => reflection,
        // A method that only `__call` knows has no parameters to name.
        Err(Fail::Thrown) if php::take_exception().is_some() => {
            let rest = Rest::Php;
            let parameters = Vec::new();
            return Ok((
                Signature {
                    parameters,
                    rest,
                    ..Signature::default()
                },
                None,
            ));
        }
        Err(error) => return Err(error),
    };
    let Needs {
        charset,
        environment,
        context,
        is_sandboxed,
    } = call.needs;
    let skip = [charset, environment, context, is_sandboxed]
        .iter()
        .filter(|n| **n)
        .count()
        + captures
        + usize::from(call.kind != CallableKind::Function);
    let ask = |param: &Zval, name| Ok::<_, Fail>(php::truthy(&method(param, name, &[])?));
    let list = method(&reflection, "getparameters", &[])?;
    let is_typed = |param: &Zval| {
        let args = [php::copy(param)];
        php::call_static(PARAMETER, "istyped", &args).map(|is_it| php::truthy(&is_it))
    };
    let mut is_input_typed = false;
    if call.kind != CallableKind::Function
        && let Some((_, input)) = list.array().and_then(|l| php::pairs(l).nth(skip - 1))
    {
        is_input_typed = is_typed(input)?;
    }
    let is_range = matches!(&call.target, Target::Function(name) if name == b"range");
    let mut parameters = Vec::new();
    for (_, param) in list.array().into_iter().flat_map(php::pairs).skip(skip) {
        parameters.push(Parameter {
            name: match php::to_bytes(&method(param, "getname", &[])?)?.as_slice() {
                // As in Twig, these keep the names they had before PHP 8.
                b"start" if is_range => b"low".to_vec(),
                b"end" if is_range => b"high".to_vec(),
                name => name.to_vec(),
            },
            is_optional: ask(param, "isoptional")?,
            has_default: ask(param, "isdefaultvalueavailable")?,
            is_typed: is_typed(param)?,
        });
    }
    let mut rest = Rest::None;
    if call.is_variadic {
        let last = list.array().and_then(|l| php::pairs(l).last());
        let last = last.map(|(_, param)| php::copy(param)).unwrap_or_default();
        rest = if last.is_object() && ask(&last, "isvariadic")? {
            parameters.pop();
            Rest::Php
        } else if last.is_object() && is_empty_array(&last)? {
            Rest::Array(parameters.pop().map(|p| p.name).unwrap_or_default())
        } else {
            let name = syntax::show(&call.name);
            let kind = call.kind.name();
            let callable = php::call_static(PARAMETER, "callablename", &[php::copy(&reflection)])?;
            let callable = crate::engine::render::show(&callable);
            return Err(Fail::syntax(format!(
                "The last parameter of \"{callable}\" for {kind} \"{name}\" must be an array with default value, eg. \"array $arg = []\""
            )));
        };
    }
    let file = method(&reflection, "getfilename", &[])?;
    let file = php::bytes(&file).map(<[u8]>::to_vec);
    let signature = Signature {
        is_input_typed,
        parameters,
        rest,
    };
    Ok((signature, file))
}

/// Whether a parameter is declared as `array $name = []`.
fn is_empty_array(param: &Zval) -> R<bool> {
    let declared = method(param, "gettype", &[])?;
    if !declared.is_object()
        || php::bytes(&php::to_string(&declared)?) != Some(&b"array"[..])
        || !php::truthy(&method(param, "isdefaultvalueavailable", &[])?)
    {
        return Ok(false);
    }
    let default = method(param, "getdefaultvalue", &[])?;
    Ok(default.array().is_some_and(|a| a.is_empty()))
}

// Engines.

/// Stands for the extensions of the environment in the keys of the cache.
pub fn engine(env: &Zval) -> R<usize> {
    if let Some(engine) = Environment::from(env)?.engine {
        return Ok(engine);
    }
    let engine = cache::engine(signature(env)?);
    Environment::change(env, |e| e.engine = Some(engine))?;
    Ok(engine)
}

fn class_name(value: &Zval) -> &str {
    php::object(value)
        .map(php::Object::class_name)
        .unwrap_or_default()
}

/// Two environments with the same signature compile templates to the same.
/// Like Twig, this takes the class of an extension for what it contains. The
/// files are part of it as well, because a process may run several programs, and
/// a program may change.
pub fn signature(env: &Zval) -> R<Bytes> {
    let (set, mut out) = {
        let environment = Environment::from(env)?;
        (
            environment.extensions.shallow_clone(),
            environment.signature(),
        )
    };
    let mut add = |part: &[u8]| {
        out.extend_from_slice(&part.len().to_le_bytes());
        out.extend_from_slice(part);
    };
    add(class_name(env).as_bytes());
    add(&php::to_bytes(&method(&set, "getstagedsignature", &[])?)?);
    let list = method(&set, "getextensions", &[])?;
    for (class, extension) in list.array().into_iter().flat_map(php::pairs) {
        let name = php::bytes(&class).unwrap_or_default();
        add(name);
        add(class_name(extension).as_bytes());
        if let Some(file) = php::class_file(&String::from_utf8_lossy(name)) {
            if let Some((time, size)) = cache::stamp(&file) {
                let time = time.duration_since(UNIX_EPOCH).unwrap_or_default();
                add(&time.as_nanos().to_le_bytes());
                add(&size.to_le_bytes());
            }
            add(&file);
        }
    }
    Ok(out)
}

/// The environment as the compiler sees it. Nothing stays borrowed, because
/// the extensions are PHP code that may use the environment.
pub struct View<'a> {
    env: &'a Zval,
    scopes: Vec<Bytes>,
    delimiters: Rc<Delimiters>,
    files: RefCell<Vec<Bytes>>,
}

impl<'a> View<'a> {
    pub fn new(env: &'a Zval) -> R<Self> {
        let (scopes, delimiters) = {
            let environment = Environment::from(env)?;
            (environment.scopes.clone(), environment.delimiters.clone())
        };
        Ok(Self {
            env,
            scopes,
            delimiters,
            files: RefCell::default(),
        })
    }

    fn read(&self, file: Option<Bytes>) {
        let mut files = self.files.borrow_mut();
        if let Some(file) = file.filter(|file| !files.contains(file)) {
            files.push(file);
        }
    }

    /// The PHP files that decided how the template was compiled.
    pub fn into_files(self) -> Vec<Bytes> {
        self.files.into_inner()
    }
}

impl Host for View<'_> {
    fn find(&self, kind: CallableKind, name: &[u8]) -> R<Lookup> {
        let found = lookup(self.env, kind, name)?;
        if let Lookup::User(call, _) = &found {
            self.read(call.file.clone());
        }
        Ok(found)
    }

    fn scopes(&self) -> &[Bytes] {
        &self.scopes
    }

    fn delimiters(&self) -> &Delimiters {
        &self.delimiters
    }

    fn names(&self, kind: CallableKind) -> R<Vec<Bytes>> {
        let getter = match kind {
            CallableKind::Filter => "getfilters",
            CallableKind::Function => "getfunctions",
            CallableKind::Test => "gettests",
        };
        let all = method(&extensions(self.env)?, getter, &[])?;
        let all = all.array().into_iter().flat_map(php::pairs);
        all.map(|(name, _)| php::to_bytes(&name)).collect()
    }

    fn signature(&self, call: &Registration, captures: usize) -> R<Signature> {
        let (signature, file) = signature_of(self.env, call, captures)?;
        self.read(file);
        Ok(signature)
    }

    fn safety(&self, kind: CallableKind, name: &[u8], args: &[Arg], line: u32) -> R<Safe> {
        let callable = registered(self.env, kind, name)?;
        let args = match kind {
            CallableKind::Function => nodes::arguments(args, line)?,
            _ => nodes::optional_arguments(args, line)?,
        };
        let safe = method(&callable, "getsafe", &[args])?;
        if safe.is_null() {
            php::deprecate(&format!(
                "Since twig/twig 3.16: The \"{}::getSafe()\" method should not return \"null\" anymore, return \"[]\" instead.",
                class_name(&callable)
            ))?;
        }
        Ok(safe_from(&safe))
    }
}
