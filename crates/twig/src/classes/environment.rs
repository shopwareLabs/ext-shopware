//! The PHP classes `Environment` and `TemplateWrapper`.
//!
//! No method holds a borrow of the environment while PHP code runs, because
//! that code may use the same object.

use std::cell::Cell;
use std::collections::{HashMap, HashSet};
use std::rc::Rc;

use ext_php_rs::convert::{FromZval, StubLiteral};
use ext_php_rs::flags::DataType;
use ext_php_rs::prelude::*;
use ext_php_rs::types::{ClassRef, ZendClassObject, ZendHashTable, Zval};
use syntax::Deprecation;
use syntax::ast::{Bytes, Strategy};
use syntax::delimiters::Delimiters;

use crate::classes::extension_set;
use crate::classes::loaders::{is_array_loader, template};
use crate::classes::values::{
    self, Charset, Source, Text, class_object, exception, object_value, type_error,
};
use crate::engine::cache::{self, Key};
use crate::engine::compile::{Host, Input, Lookup, compile};
use crate::engine::error::{Class, Fail, R, fail, fail_as};
use crate::engine::filters::method;
use crate::engine::host::{self, CORE_EXTENSION, ESCAPER_EXTENSION, View};
use crate::engine::ir::Template;
use crate::engine::render;
use crate::engine::sandbox::{self, Depth};
use crate::php::{self, Strings};

const YIELD_EXTENSION: &str = "Shopware\\PHPExtension\\Twig\\Extension\\YieldNotReadyExtension";
const OPTIMIZER_EXTENSION: &str = "Shopware\\PHPExtension\\Twig\\Extension\\OptimizerExtension";
const SANDBOX_EXTENSION: &str = "Shopware\\PHPExtension\\Twig\\Extension\\SandboxExtension";
const LEXER: &str = "Shopware\\PHPExtension\\Twig\\Lexer";
const PHP_ENGINE: &str = "Shopware\\PHPExtension\\Twig\\Internal\\Php\\Engine";

thread_local! {
    /// How many templates were removed from a cache.
    static REMOVED: Cell<usize> = const { Cell::new(0) };
}

/// A template this environment has loaded.
struct Known {
    template: Rc<Template>,
    /// The key of the loader. For `ArrayLoader` the text itself.
    key: Zval,
    strategy: Option<Strategy>,
}

#[php_class]
#[php(name = "Shopware\\PHPExtension\\Twig\\Environment")]
pub struct Environment {
    pub loader: Zval,
    /// The PHP class `ExtensionSet`.
    pub extensions: Zval,
    escaper: Zval,
    globals: Zval,
    /// The globals including those of extensions, once a template was loaded.
    all_globals: Zval,
    runtime_loaders: Vec<Zval>,
    runtimes: Zval,

    pub strict: bool,
    pub charset: Charset,
    /// Extensions that are told when a template, block or macro runs.
    pub profilers: Vec<Zval>,
    cache: Zval,
    auto_reload: bool,
    /// The number of the last removal of a template from the cache.
    removed: HashMap<Bytes, usize>,
    debug: bool,
    /// The policy of the sandbox, or `null`.
    pub policy: Zval,
    pub sandbox_depth: Depth,
    pub use_yield: bool,
    optimizations: i64,
    hierarchy: Vec<Bytes>,
    /// Runs the body of `sw_silent_feature_call`, or `null`.
    pub feature_call: Zval,
    pub scopes: Vec<Bytes>,
    pub delimiters: Rc<Delimiters>,

    /// PHP callables by the slot of [`crate::engine::ir::UserCall`]. Not in a map,
    /// because the cycle collector must find them.
    pub callables: Vec<Zval>,
    pub known: HashMap<(u8, Bytes), Lookup>,
    /// What was added directly, for the signature.
    added: Bytes,
    pub engine: Option<usize>,
    templates: HashMap<Bytes, Known>,
    is_started: bool,
    /// The wrappers of loaded templates by their names.
    wrappers: Zval,
    /// Whether templates are compiled to PHP, once that is known.
    by_php: Option<bool>,
    /// Whether a callable that needs this was found while compiling.
    pub wants_php: bool,
    /// Whether callbacks can give such a callable for an unknown name.
    pub has_callbacks: bool,
    /// The templates whose references are known to need no PHP.
    checked: HashSet<Bytes>,
    /// Templates that only a compilation to PHP can do, while others run.
    only_by_php: HashSet<Bytes>,
    /// The PHP class `Internal\\Php\\Engine`, or `null`.
    php_engine: Zval,
}

/// The extensions and the loader stay the same objects, as in Twig.
impl Clone for Environment {
    fn clone(&self) -> Self {
        let all = |values: &[Zval]| values.iter().map(php::copy).collect();
        Self {
            loader: self.loader.shallow_clone(),
            extensions: self.extensions.shallow_clone(),
            escaper: self.escaper.shallow_clone(),
            globals: self.globals.shallow_clone(),
            all_globals: self.all_globals.shallow_clone(),
            runtime_loaders: all(&self.runtime_loaders),
            runtimes: self.runtimes.shallow_clone(),
            strict: self.strict,
            charset: self.charset.clone(),
            profilers: all(&self.profilers),
            cache: self.cache.shallow_clone(),
            auto_reload: self.auto_reload,
            removed: self.removed.clone(),
            debug: self.debug,
            policy: self.policy.shallow_clone(),
            sandbox_depth: self.sandbox_depth.clone(),
            use_yield: self.use_yield,
            optimizations: self.optimizations,
            hierarchy: self.hierarchy.clone(),
            feature_call: self.feature_call.shallow_clone(),
            scopes: self.scopes.clone(),
            delimiters: self.delimiters.clone(),
            callables: Vec::new(),
            known: HashMap::new(),
            added: self.added.clone(),
            engine: None,
            templates: HashMap::new(),
            is_started: self.is_started,
            wrappers: Self::array(),
            by_php: None,
            wants_php: false,
            has_callbacks: self.has_callbacks,
            checked: HashSet::new(),
            only_by_php: HashSet::new(),
            php_engine: php::null(),
        }
    }
}

impl Environment {
    pub fn from(value: &Zval) -> R<ClassRef<'_, Self>> {
        match class_object::<Self>(value).map(ZendClassObject::try_borrow) {
            Some(Ok(environment)) => Ok(environment),
            Some(Err(_)) => fail("The Twig environment is in use"),
            None => fail("The value is not a Twig environment"),
        }
    }

    /// Changes the environment. `change` must not run PHP code. What it returns
    /// is dropped only after the borrow has ended.
    pub fn change<T>(value: &Zval, change: impl FnOnce(&mut Self) -> T) -> R<T> {
        match class_object::<Self>(value).map(ZendClassObject::try_borrow_mut) {
            Some(Ok(mut environment)) => Ok(change(&mut environment)),
            _ => fail("The Twig environment is in use"),
        }
    }

    /// What was added besides the extensions.
    pub fn signature(&self) -> Bytes {
        let mut out = self.added.len().to_le_bytes().to_vec();
        out.extend_from_slice(&self.added);
        if *self.delimiters != Delimiters::default() {
            out.extend(format!("{:?}", self.delimiters).into_bytes());
        }
        out
    }

    /// Forgets what depends on the extensions. Gives back what was freed.
    #[must_use]
    fn forget(&mut self) -> impl Sized + use<> {
        self.engine = None;
        self.by_php = None;
        self.checked.clear();
        self.only_by_php.clear();
        (
            std::mem::take(&mut self.callables),
            std::mem::take(&mut self.known),
            std::mem::take(&mut self.templates),
            std::mem::replace(&mut self.wrappers, Self::array()),
        )
    }

    pub fn array() -> Zval {
        php::array(ZendHashTable::new())
    }
}

// Loading.

fn loader(env: &Zval) -> R<Zval> {
    Ok(Environment::from(env)?.loader.shallow_clone())
}

/// The source text of a template.
pub fn source(env: &Zval, name: &[u8]) -> R<Zval> {
    let loader = loader(env)?;
    if is_array_loader(&loader) {
        return template(&loader, &php::string(name));
    }
    let source = method(&loader, "getsourcecontext", &[php::string(name)])?;
    php::to_string(&method(&source, "getcode", &[])?)
}

/// What the escaper extension answers for a template.
fn default_strategy(env: &Zval, name: &[u8]) -> R<Zval> {
    let escaper = Environment::from(env)?.escaper.shallow_clone();
    let Some(object) = php::object(&escaper) else {
        return Ok(php::bool(false));
    };
    // Twig resolves a name to itself, so the method is needed only for others.
    let found = php::own_property(object, "defaultStrategy");
    if found.is_string() || found.is_false() {
        return Ok(found);
    }
    method(&escaper, "getdefaultstrategy", &[php::string(name)])
}

/// The escaping strategy of a template.
fn strategy(env: &Zval, name: &[u8]) -> R<Option<Strategy>> {
    let found = default_strategy(env, name)?;
    if !php::truthy(&found) {
        return Ok(None);
    }
    match php::bytes(&found).map(Strategy::named) {
        Some(strategy) => Ok(Some(strategy)),
        None => {
            let name = render::show(&found);
            fail_as(
                Class::Runtime,
                format!("Unknown autoescape strategy \"{name}\"."),
            )
        }
    }
}

/// Loads a template by its name.
pub fn load(env: &Zval, name: &[u8]) -> R<Rc<Template>> {
    let loader = loader(env)?;
    let (key, code) = match is_array_loader(&loader) {
        true => {
            let code = template(&loader, &php::string(name))?;
            (code.shallow_clone(), Some(code))
        }
        false => (method(&loader, "getcachekey", &[php::string(name)])?, None),
    };
    let strategy = strategy(env, name)?;
    let known = {
        let environment = Environment::from(env)?;
        let found = environment.templates.get(name).filter(|known| {
            // Compares the pointers first, so an unchanged source is cheap.
            strategy == known.strategy && php::identical(&known.key, &key)
        });
        found.map(|known| known.template.clone())
    };
    match known {
        Some(template) => Ok(template),
        None => {
            start(env)?;
            find_or_compile(env, name, key, code, strategy)
        }
    }
}

/// Loads a template that only gives text. If it needs a callable that the
/// native engine cannot use, it is compiled to PHP.
pub fn load_any(env: &Zval, name: &[u8]) -> R<Rc<Template>> {
    if !Environment::from(env)?.only_by_php.contains(name) {
        let error = match load(env, name) {
            Err(error) if wants_php(env, &error)? => error,
            loaded => return loaded,
        };
        drop(error);
        Environment::change(env, |e| e.only_by_php.insert(name.to_vec()))?;
    }
    let object = compiled_by_php(env, "load", &[php::string(name)])?;
    Ok(Rc::new(Template::of_php(name, object)))
}

/// Compiles a template to PHP that the native engine knows already.
pub fn load_again(env: &Zval, template: &Template) -> R<Template> {
    let name = php::string(&template.name);
    let object = match php::truthy(&method(&loader(env)?, "exists", &[name.shallow_clone()])?) {
        true => compiled_by_php(env, "load", &[name.shallow_clone()])?,
        // It is from `createTemplate`.
        false => {
            let source = template.source.shallow_clone();
            compiled_by_php(env, "fromstring", &[name.shallow_clone(), source])?
        }
    };
    let object = match (template.index, php::object(&object)) {
        (1.., Some(main)) => {
            let class = php::string(main.class_name());
            let index = php::int(template.index.into());
            compiled_by_php(env, "loadtemplate", &[class, name, index])?
        }
        _ => object,
    };
    Ok(Template::of_php(&template.name, object))
}

/// Whether a compilation failed only because of the native engine.
fn wants_php(env: &Zval, error: &Fail) -> R<bool> {
    let wants = Environment::change(env, |e| std::mem::take(&mut e.wants_php))?;
    Ok(wants && matches!(error, Fail::Raise(_)))
}

/// Whether a template that this one names has to be compiled to PHP. A callback
/// for unknown names can cause that, and once a template runs it is too late to
/// compile them all in the same way.
fn leads_to_php(env: &Zval, template: &Rc<Template>) -> R<bool> {
    {
        let e = Environment::from(env)?;
        if !e.has_callbacks || e.checked.contains(&template.name) {
            return Ok(false);
        }
    }
    let mut seen = HashSet::from([template.name.clone()]);
    let mut open = vec![template.clone()];
    while let Some(template) = open.pop() {
        for name in &template.references {
            if !seen.insert(name.clone()) {
                continue;
            }
            match load(env, name) {
                Ok(template) => open.push(template),
                Err(error) if wants_php(env, &error)? => return Ok(true),
                // It is reported if the template is used.
                Err(Fail::Raise(_)) => {}
                Err(error) => {
                    if php::take_exception().is_none() {
                        return Err(error);
                    }
                }
            }
        }
    }
    Environment::change(env, |e| e.checked.extend(seen))?;
    Ok(false)
}

/// The class of the loader for a message.
pub fn loader_class(env: &Zval) -> R<String> {
    let loader = loader(env)?;
    Ok(php::object(&loader).map_or_else(String::new, |o| o.class_name().to_owned()))
}

/// The extension that templates compiled to PHP ask about the sandbox, or `null`.
pub fn sandbox_extension(env: &Zval) -> R<Zval> {
    let set = host::extensions(env)?;
    let name = [php::string(SANDBOX_EXTENSION)];
    match php::truthy(&method(&set, "hasextension", &name)?) {
        true => method(&set, "getextension", &name),
        false => Ok(php::null()),
    }
}

/// Tells the extensions that the first template is about to run.
fn start(env: &Zval) -> R<()> {
    if !Environment::change(env, |e| std::mem::replace(&mut e.is_started, true))? {
        method(&host::extensions(env)?, "initruntime", &[])?;
    }
    Ok(())
}

fn find_or_compile(
    env: &Zval,
    name: &[u8],
    key: Zval,
    code: Option<Zval>,
    strategy: Option<Strategy>,
) -> R<Rc<Template>> {
    let engine = host::engine(env)?;
    let file = if code.is_none() {
        source_file(&loader(env)?, name)?
    } else {
        None
    };
    // Taken before the text is read, so a change in between is found next time.
    let source = file
        .as_ref()
        .and_then(php::bytes)
        .and_then(cache::source_stamp);
    let known = if let (Some(file), Some(source)) = (&file, source) {
        let key = Key::new(engine, strategy, &Environment::from(env)?.scopes, name);
        cache::find_file(&key, php::bytes(file).unwrap_or_default(), source)
    } else {
        None
    };
    let compiled = match known {
        Some(known) => known,
        None => read_and_compile(env, engine, name, code, source, strategy)?,
    };
    let known = Known {
        template: compiled.clone(),
        key,
        strategy,
    };
    let old = Environment::change(env, |e| e.templates.insert(name.to_vec(), known))?;
    drop(old);
    Ok(compiled)
}

fn read_and_compile(
    env: &Zval,
    engine: usize,
    name: &[u8],
    code: Option<Zval>,
    source: Option<cache::SourceStamp>,
    strategy: Option<Strategy>,
) -> R<Rc<Template>> {
    // The loader may know the template by a shorter name.
    let (full, code, path) = match code {
        Some(code) => (php::string(name), code, php::string("")),
        None => {
            let source = method(&loader(env)?, "getsourcecontext", &[php::string(name)])?;
            let get = |name| php::to_string(&method(&source, name, &[])?);
            (get("getname")?, get("getcode")?, get("getpath")?)
        }
    };
    let input = Input {
        name: php::bytes(&full).unwrap_or(name),
        code: php::bytes(&code).unwrap_or_default(),
        path: php::bytes(&path).unwrap_or_default(),
    };
    compiled(env, engine, &input, source, strategy)
}

/// The file that the loader reads for a template, right after it was asked for
/// the cache key. `None` if the loader may do something else than to read it.
fn source_file(loader: &Zval, name: &[u8]) -> R<Option<Zval>> {
    // The loader has other names in its list. Such a name is rare.
    let is_normal = !name.starts_with(b"/")
        && !name.starts_with(b".")
        && !name.starts_with(b"@__main__/")
        && !name.contains(&b'\\')
        && !name.windows(2).any(|pair| pair == b"//" || pair == b"/.");
    if !is_normal {
        return Ok(None);
    }
    Ok(match find_file(loader, &php::string(name))? {
        SourceFile::Found(path) => Some(path),
        _ => None,
    })
}

enum SourceFile {
    Found(Zval),
    Missing,
    Unknown,
}

fn find_file(loader: &Zval, name: &Zval) -> R<SourceFile> {
    let Some(object) = php::object(loader) else {
        return Ok(SourceFile::Unknown);
    };
    match object.class_name() {
        "Shopware\\PHPExtension\\Twig\\Loader\\FilesystemLoader" => {
            let files = php::own_property(object, "cache");
            let file = files.array().and_then(|files| php::get(files, name));
            Ok(match file.filter(|file| file.is_string()) {
                Some(file) => SourceFile::Found(php::copy(file)),
                None => SourceFile::Missing,
            })
        }
        "Shopware\\PHPExtension\\Twig\\Loader\\ChainLoader" => {
            let loaders = method(loader, "getloaders", &[])?;
            for (_, loader) in loaders.array().into_iter().flat_map(php::pairs) {
                match find_file(loader, name)? {
                    SourceFile::Missing => {}
                    SourceFile::Unknown => {
                        let args = [name.shallow_clone()];
                        if php::truthy(&method(loader, "exists", &args)?) {
                            return Ok(SourceFile::Unknown);
                        }
                    }
                    found => return Ok(found),
                }
            }
            Ok(SourceFile::Missing)
        }
        _ => Ok(SourceFile::Unknown),
    }
}

/// Takes a template from the cache, or compiles it.
fn compiled(
    env: &Zval,
    engine: usize,
    input: &Input<'_>,
    source: Option<cache::SourceStamp>,
    strategy: Option<Strategy>,
) -> R<Rc<Template>> {
    let view = View::new(env)?;
    let key = Key::new(engine, strategy, Host::scopes(&view), input.name);
    if let Some(found) = cache::find(&key, input.code, input.path, source) {
        return Ok(found);
    }
    let has_room = cache::has_room();
    let strings = if has_room {
        Strings::persistent()
    } else {
        Strings::default()
    };
    let template = Rc::new(fresh(env, &view, input, strategy, strings)?);
    if has_room {
        cache::add(
            key,
            input.code,
            input.path,
            source,
            view.into_files(),
            template.clone(),
        );
    }
    Ok(template)
}

fn fresh(
    env: &Zval,
    view: &View<'_>,
    input: &Input<'_>,
    strategy: Option<Strategy>,
    strings: Strings,
) -> R<Template> {
    let mut deprecations = Vec::new();
    let result = compile(view, input, strategy, strings, &mut deprecations);
    for deprecation in deprecations {
        report(env, input, deprecation)?;
    }
    result.map_err(|error| error.while_compiling(input.code, input.name, input.path))
}

/// Triggers a deprecation that was found while a template was compiled.
fn report(env: &Zval, input: &Input<'_>, deprecation: Deprecation) -> R<()> {
    let (kind, name, line) = match deprecation {
        Deprecation::Message(message) => return php::deprecate(&message),
        Deprecation::Callable { kind, name, line } => (kind, name, line),
    };
    let place = match input.path {
        b"" => input.name,
        path => path,
    };
    let callable = host::registered(env, kind, &name)?;
    if callable.is_object() {
        let args = [php::string(place), php::int(line.into())];
        return method(&callable, "triggerdeprecation", &args).map(drop);
    }
    php::deprecate(&format!(
        "Since twig/twig 3.12: Twig Filter \"{}\" is deprecated in {} at line {line}.",
        syntax::show(&name),
        syntax::show(place)
    ))
}

/// Compiles a template that has no loader.
fn load_string(env: &Zval, name: &[u8], code: &Zval) -> R<Rc<Template>> {
    start(env)?;
    let engine = host::engine(env)?;
    let input = Input {
        name,
        code: php::bytes(code).unwrap_or_default(),
        path: b"",
    };
    compiled(env, engine, &input, None, strategy(env, name)?)
}

fn exists(env: &Zval, name: &[u8]) -> R<bool> {
    Ok(php::truthy(&method(
        &loader(env)?,
        "exists",
        &[php::string(name)],
    )?))
}

fn split_namespace(name: &[u8]) -> (Option<&[u8]>, &[u8]) {
    if let Some(rest) = name.strip_prefix(b"@")
        && let Some(slash) = rest.iter().position(|&c| c == b'/')
    {
        return (Some(&rest[..slash]), &rest[slash + 1..]);
    }
    (None, name)
}

/// Finds the template that overrides `name` in the template hierarchy.
///
/// `child` is the name of the template that extends it. A template that extends
/// its own path continues with the namespaces before its own, then with the
/// later ones, and never gets itself.
pub fn resolve_hierarchy(env: &Zval, name: &[u8], child: Option<&[u8]>) -> R<Option<Bytes>> {
    let hierarchy = Environment::from(env)?.hierarchy.clone();
    if hierarchy.is_empty() {
        return Ok(Some(name.to_vec()));
    }
    let path = split_namespace(name).1;
    let own = child
        .map(split_namespace)
        .filter(|c| c.1 == path)
        .and_then(|c| c.0);
    let mut order: Vec<&Bytes> = hierarchy.iter().rev().collect();
    if let Some(own) = own {
        if let Some(at) = hierarchy.iter().position(|n| n == own) {
            order = hierarchy[..at]
                .iter()
                .rev()
                .chain(hierarchy[at + 1..].iter().rev())
                .collect();
        }
        order.retain(|n| *n != own);
    }
    for namespace in order {
        let candidate = [b"@", namespace.as_slice(), b"/", path].concat();
        // An include uses the requested name only when nothing overrides it.
        if (child.is_some() || candidate != name) && exists(env, &candidate)? {
            return Ok(Some(candidate));
        }
    }
    if child.is_none() && exists(env, name)? {
        return Ok(Some(name.to_vec()));
    }
    Ok(None)
}

/// The globals of the environment and its extensions.
pub fn globals(env: &Zval) -> R<Zval> {
    let (all, own, set) = {
        let e = Environment::from(env)?;
        (
            e.all_globals.shallow_clone(),
            e.globals.shallow_clone(),
            e.extensions.shallow_clone(),
        )
    };
    if all.is_array() {
        return Ok(all);
    }
    let theirs = method(&set, "getglobals", &[])?;
    let all = php::call("array_merge", &[theirs, own])?;
    let is_final = php::truthy(&method(&set, "isinitialized", &[])?);
    Environment::change(env, |e| {
        if is_final {
            e.all_globals = all.shallow_clone();
        }
    })?;
    Ok(all)
}

// Arguments.

/// An array argument, shared with PHP instead of copied. `None` is an empty
/// one: PHP cannot create arrays yet when the default value is described.
#[derive(Debug)]
pub struct Context(Option<Zval>);

impl FromZval<'_> for Context {
    const TYPE: DataType = DataType::Array;

    fn from_zval(value: &Zval) -> Option<Self> {
        value.is_array().then(|| Self(Some(php::copy(value))))
    }
}

impl StubLiteral for Context {
    fn stub_literal(&self) -> String {
        "[]".to_owned()
    }
}

impl Context {
    const EMPTY: Self = Self(None);

    fn array(self) -> Zval {
        self.0.unwrap_or_else(Environment::array)
    }
}

macro_rules! object_arguments {
    ($($rust:ident = $class:literal;)*) => {
        $(
            /// An object of a PHP class. Subclasses of the environment can
            /// override a method only if it declares the same type.
            #[derive(Debug)]
            pub struct $rust(pub Zval);

            impl FromZval<'_> for $rust {
                const TYPE: DataType = DataType::object($class);

                fn from_zval(value: &Zval) -> Option<Self> {
                    let is_a = php::object(value)?.is_a_named(&php::string($class));
                    is_a.then(|| Self(php::copy(value)))
                }
            }
        )*
    };
}

object_arguments! {
    LoaderArg = "Shopware\\PHPExtension\\Twig\\Loader\\LoaderInterface";
    ExtensionArg = "Shopware\\PHPExtension\\Twig\\Extension\\ExtensionInterface";
    RuntimeLoaderArg = "Shopware\\PHPExtension\\Twig\\RuntimeLoader\\RuntimeLoaderInterface";
    FilterArg = "Shopware\\PHPExtension\\Twig\\TwigFilter";
    LexerArg = "Shopware\\PHPExtension\\Twig\\Lexer";
    FunctionArg = "Shopware\\PHPExtension\\Twig\\TwigFunction";
    TestArg = "Shopware\\PHPExtension\\Twig\\TwigTest";
    SourceArg = "Shopware\\PHPExtension\\Twig\\Source";
    StreamArg = "Shopware\\PHPExtension\\Twig\\TokenStream";
    NodeArg = "Shopware\\PHPExtension\\Twig\\Node\\Node";
    ParserArg = "Shopware\\PHPExtension\\Twig\\Parser";
    CompilerArg = "Shopware\\PHPExtension\\Twig\\Compiler";
    TemplateArg = "Shopware\\PHPExtension\\Twig\\Template";
    TokenParserArg = "Shopware\\PHPExtension\\Twig\\TokenParser\\TokenParserInterface";
    NodeVisitorArg = "Shopware\\PHPExtension\\Twig\\NodeVisitor\\NodeVisitorInterface";
    EnvironmentArg = "Shopware\\PHPExtension\\Twig\\Environment";
}

type This<'a> = ZendClassObject<Environment>;

/// `$this`. Takes the object without a borrow, which a `&self` would keep while
/// PHP code runs, and then that code could not use the environment.
fn this(_: &This<'_>) -> Zval {
    php::this()
}

/// Whether it is an object of the class `Template`.
fn is_template(value: &Zval) -> bool {
    const TEMPLATE: &str = "Shopware\\PHPExtension\\Twig\\Template";
    php::object(value).is_some_and(|o| o.is_a_named(&php::string(TEMPLATE)))
}

fn load_named(env: &Zval, name: &Zval) -> R<Rc<Template>> {
    if let Some(loaded) = TemplateWrapper::loaded(env, name)? {
        return Ok(loaded);
    }
    match php::bytes(name) {
        Some(name) => load(env, name),
        None => Err(type_error(
            "Template name must be a string or Shopware\\PHPExtension\\Twig\\TemplateWrapper",
        )),
    }
}

/// Adds something to the extension set. It also changes the signature.
fn add(env: &Zval, to: &str, object: Zval) -> R<()> {
    method(&host::extensions(env)?, to, &[object])?;
    let freed = Environment::change(env, Environment::forget)?;
    drop(freed);
    Ok(())
}

fn add_callback(env: &Zval, to: &str, args: &[Zval]) -> R<()> {
    method(&host::extensions(env)?, to, args)?;
    let freed = Environment::change(env, |e| {
        e.added.extend_from_slice(to.as_bytes());
        e.has_callbacks = true;
        e.forget()
    })?;
    drop(freed);
    Ok(())
}

/// Calls the part that compiles templates to PHP.
fn compiled_by_php(env: &Zval, name: &str, args: &[Zval]) -> R<Zval> {
    let known = Environment::from(env)?.php_engine.shallow_clone();
    let engine = if known.is_null() {
        add_sandbox(env)?;
        let engine = php::new_object(PHP_ENGINE, &[env.shallow_clone()])?;
        Environment::change(env, |e| e.php_engine = engine.shallow_clone())?;
        engine
    } else {
        known
    };
    method(&engine, name, args)
}

/// Takes an own parser or compiler, which only templates compiled to PHP use.
fn set_part(env: &Zval, to: &str, part: Zval) -> R<()> {
    compiled_by_php(env, to, &[part])?;
    require_php(env)
}

/// All filters, functions or tests, those of Twig included.
fn every(env: &Zval, kind: &str) -> R<Zval> {
    method(&host::extensions(env)?, "every", &[php::string(kind)])
}

fn any(env: &Zval, kind: &str, name: Zval) -> R<Zval> {
    method(&host::extensions(env)?, "any", &[php::string(kind), name])
}

/// The tags, node visitors and operators.
fn syntax(env: &Zval, name: &str, args: &[Zval]) -> R<Zval> {
    let syntax = method(&host::extensions(env)?, "syntax", &[])?;
    method(&syntax, name, args)
}

/// Templates that are compiled to PHP know only the sandbox of an extension,
/// so the `sandbox` option becomes one.
fn add_sandbox(env: &Zval) -> R<()> {
    let (policy, depth) = {
        let e = Environment::from(env)?;
        (e.policy.shallow_clone(), e.sandbox_depth.clone())
    };
    let set = host::extensions(env)?;
    if policy.is_null()
        || php::truthy(&method(
            &set,
            "hasextension",
            &[php::string(SANDBOX_EXTENSION)],
        )?)
    {
        return Ok(());
    }
    let extension = match sandbox::of_extension(&policy) {
        Some((extension, _)) => extension,
        None => {
            let is_always = php::bool(depth.is_always());
            let extension = php::new_object(SANDBOX_EXTENSION, &[policy, is_always])?;
            method(&extension, "share", &[sandbox::state_object(depth)?])?;
            extension
        }
    };
    method(&set, "addsandbox", &[extension])?;
    Ok(())
}

/// Whether the environment has something that the native engine cannot do.
fn is_by_php(env: &Zval) -> R<bool> {
    if let Some(known) = Environment::from(env)?.by_php {
        return Ok(known);
    }
    let set = host::extensions(env)?;
    // Like Twig, this does not ask the extensions again in each request. The
    // engine stands for them, but not for changes to the syntax.
    let engine = match extension_set::has_own_syntax(&set) {
        true => None,
        false => Some(host::engine(env)?),
    };
    let is_known = engine.is_some_and(cache::is_native);
    let needs = !is_known && php::truthy(&method(&set, "needsphp", &[])?);
    if needs {
        add_sandbox(env)?;
    } else if let Some(engine) = engine {
        cache::set_native(engine);
    }
    Environment::change(env, |e| e.by_php = Some(needs))?;
    Ok(needs)
}

/// Whether to compile a template to PHP after all, because the native engine
/// found a callable that it cannot use. Nothing has run yet.
fn switches_to_php(env: &Zval, error: &Fail) -> R<bool> {
    let wants = wants_php(env, error)?;
    if wants {
        require_php(env)?;
    }
    Ok(wants)
}

fn require_php(env: &Zval) -> R<()> {
    method(&host::extensions(env)?, "requirephp", &[])?;
    let freed = Environment::change(env, Environment::forget)?;
    drop(freed);
    Ok(())
}

/// The same before a template is loaded. As in Twig, the extensions are not
/// asked if there is no such template.
fn loads_by_php(env: &Zval, name: &Zval) -> R<bool> {
    if !name.is_string() {
        return Ok(false);
    }
    if Environment::from(env)?.by_php.is_none() {
        method(&loader(env)?, "getcachekey", &[php::copy(name)])?;
    }
    is_by_php(env)
}

/// The native engine keeps templates in memory. Only templates that are
/// compiled to PHP are written to the cache.
fn cache_option(cache: &Zval) -> R<Zval> {
    const INTERFACE: &str = "Shopware\\PHPExtension\\Twig\\Cache\\CacheInterface";
    let is_object = php::object(cache).is_some_and(|o| o.is_a_named(&php::string(INTERFACE)));
    if cache.is_string() || cache.is_false() || is_object {
        return Ok(php::copy(cache));
    }
    Err(exception(
        "LogicException",
        "Cache can only be a string, false, or a \\Shopware\\PHPExtension\\Twig\\Cache\\CacheInterface implementation.",
    ))
}

fn add_extension(env: &Zval, extension: &Zval) -> R<()> {
    if let Some((policy, depth)) = sandbox::of_extension(extension) {
        let old = Environment::change(env, |e| {
            e.sandbox_depth = depth;
            std::mem::replace(&mut e.policy, policy)
        })?;
        drop(old);
    }
    method(
        &host::extensions(env)?,
        "addextension",
        &[php::copy(extension)],
    )?;
    let is_profiler = host::is_profiler(extension)?;
    let freed = Environment::change(env, |e| {
        if is_profiler {
            e.profilers.push(php::copy(extension));
        }
        e.forget()
    })?;
    drop(freed);
    Ok(())
}

fn names(options: Option<&ZendHashTable>, key: &str) -> Vec<Bytes> {
    let list = options.and_then(|o| o.get(key)).and_then(Zval::array);
    list.map(|l| {
        php::pairs(l)
            .filter_map(|(_, v)| php::bytes(v).map(<[u8]>::to_vec))
            .collect()
    })
    .unwrap_or_default()
}

#[php_impl]
impl Environment {
    /// The version of Twig that the engine follows.
    pub const VERSION: &'static str = "3.32.1";
    pub const VERSION_ID: i64 = 33201;
    pub const MAJOR_VERSION: i64 = 3;
    pub const MINOR_VERSION: i64 = 32;
    pub const RELEASE_VERSION: i64 = 1;
    pub const EXTRA_VERSION: &'static str = "";

    pub fn __construct(loader: LoaderArg, options: Option<&ZendHashTable>) -> PhpResult<Self> {
        let get = |name: &str| options.and_then(|o| o.get(name)).map(Zval::dereference);
        let flag = |name: &str| get(name).is_some_and(php::truthy);
        let autoescape = match get("autoescape") {
            None => php::string("html"),
            Some(value) if value.is_true() => php::string("html"),
            Some(value) if value.is_null() => php::bool(false),
            Some(value) => php::copy(value),
        };
        let charset = get("charset").map(php::to_bytes).transpose()?;
        let mut scopes = names(options, "template_scopes");
        if scopes.is_empty() {
            scopes.push(b"default".to_vec());
        }
        let extensions = php::new_object("Shopware\\PHPExtension\\Twig\\ExtensionSet", &[])?;
        let core = php::new_object(CORE_EXTENSION, &[])?;
        let escaper = php::new_object(ESCAPER_EXTENSION, &[autoescape.shallow_clone()])?;
        method(&extensions, "addextension", &[core])?;
        method(&extensions, "addextension", &[escaper.shallow_clone()])?;
        let optimizations = get("optimizations").and_then(Zval::long).unwrap_or(-1);
        for (class, option) in [
            (YIELD_EXTENSION, php::bool(flag("use_yield"))),
            (OPTIMIZER_EXTENSION, php::int(optimizations)),
        ] {
            let extension = php::new_object(class, &[option])?;
            method(&extensions, "addextension", &[extension])?;
        }
        let mut environment = Self {
            loader: loader.0,
            extensions,
            escaper,
            globals: Self::array(),
            all_globals: php::null(),
            runtime_loaders: Vec::new(),
            runtimes: Self::array(),
            strict: flag("strict_variables"),
            charset: charset.and_then(|name| values::charset(&name)),
            profilers: Vec::new(),
            cache: get("cache").map_or_else(|| Ok(php::bool(false)), cache_option)?,
            auto_reload: match get("auto_reload") {
                Some(value) if !value.is_null() => php::truthy(value),
                _ => flag("debug"),
            },
            removed: HashMap::new(),
            debug: flag("debug"),
            use_yield: flag("use_yield"),
            optimizations,
            policy: php::null(),
            sandbox_depth: Depth::new(false),
            hierarchy: names(options, "template_hierarchy"),
            feature_call: get("silent_feature_call").map_or_else(php::null, php::copy),
            scopes,
            delimiters: Rc::default(),
            callables: Vec::new(),
            known: HashMap::new(),
            added: Vec::new(),
            engine: None,
            templates: HashMap::new(),
            is_started: false,
            wrappers: Self::array(),
            by_php: None,
            wants_php: false,
            has_callbacks: false,
            checked: HashSet::new(),
            only_by_php: HashSet::new(),
            php_engine: php::null(),
        };
        if get("native").is_some_and(|native| !php::truthy(native)) {
            method(&environment.extensions, "requirephp", &[])?;
        }
        if let Some(option) = get("sandbox") {
            (environment.policy, environment.sandbox_depth) = sandbox::from_option(option)?;
        }
        Ok(environment)
    }

    // Templates.

    #[php(name = "render")]
    #[php(defaults(context = Context::EMPTY))]
    pub fn render_template(self_: &This<'_>, name: &Zval, context: Context) -> PhpResult<Text> {
        let env = this(self_);
        if loads_by_php(&env, name)? {
            let template = method(&env, "load", &[php::copy(name)])?;
            return Ok(Text(method(&template, "render", &[context.array()])?));
        }
        let template = match load_named(&env, name) {
            Err(error) if switches_to_php(&env, &error)? => {
                return Self::render_template(self_, name, context);
            }
            template => template?,
        };
        if leads_to_php(&env, &template)? {
            require_php(&env)?;
            return Self::render_template(self_, name, context);
        }
        let text = render::render(&env, &template, context.array(), None)?;
        Ok(Text(php::string(text)))
    }

    #[php(defaults(context = Context::EMPTY))]
    pub fn display(self_: &This<'_>, name: &Zval, context: Context) -> PhpResult<()> {
        let env = this(self_);
        if loads_by_php(&env, name)? {
            let template = method(&env, "load", &[php::copy(name)])?;
            method(&template, "display", &[context.array()])?;
            return Ok(());
        }
        let template = match load_named(&env, name) {
            Err(error) if switches_to_php(&env, &error)? => {
                return Self::display(self_, name, context);
            }
            template => template?,
        };
        if leads_to_php(&env, &template)? {
            require_php(&env)?;
            return Self::display(self_, name, context);
        }
        Ok(render::display(&env, &template, context.array(), None)?)
    }

    #[php(name = "load")]
    pub fn load_wrapper(self_: &This<'_>, name: &Zval) -> PhpResult<Zval> {
        let env = this(self_);
        if TemplateWrapper::owned(&env, name)? {
            return Ok(php::copy(name));
        }
        if is_template(name) {
            php::deprecate(
                "Since twig/twig 3.9: Passing a \"Shopware\\PHPExtension\\Twig\\Environment\" instance to \"Shopware\\PHPExtension\\Twig\\Environment::load\" is deprecated.",
            )?;
            return Ok(php::copy(name));
        }
        if loads_by_php(&env, name)? {
            let template = compiled_by_php(&env, "load", &[php::copy(name)])?;
            return Ok(TemplateWrapper::shared(&env, name, None, template)?);
        }
        let template = match load_named(&env, name) {
            Err(error) if switches_to_php(&env, &error)? => return Self::load_wrapper(self_, name),
            template => template?,
        };
        if leads_to_php(&env, &template)? {
            require_php(&env)?;
            return Self::load_wrapper(self_, name);
        }
        render::check_uses(&env, &template)?;
        Ok(TemplateWrapper::shared(
            &env,
            name,
            Some(template),
            php::null(),
        )?)
    }

    pub fn create_template(
        self_: &This<'_>,
        template: Text,
        name: Option<Text>,
    ) -> PhpResult<Zval> {
        let env = this(self_);
        let hash = php::call("hash", &[php::string("xxh128"), template.0.shallow_clone()])?;
        let hash = php::to_bytes(&hash)?;
        let name = match name {
            None => [b"__string_template__".as_slice(), &hash].concat(),
            Some(name) => [
                php::to_bytes(&name.0)?.as_slice(),
                b" (string template ",
                &hash,
                b")",
            ]
            .concat(),
        };
        if is_by_php(&env)? {
            let args = [php::string(&name), template.0];
            let template = compiled_by_php(&env, "fromstring", &args)?;
            return Ok(TemplateWrapper::of_php(&env, template)?);
        }
        let loaded = match load_string(&env, &name, &template.0) {
            Err(error) if switches_to_php(&env, &error)? => None,
            loaded => Some(loaded?),
        };
        if let Some(loaded) = loaded {
            if !leads_to_php(&env, &loaded)? {
                return Ok(TemplateWrapper::create(&env, loaded)?);
            }
            require_php(&env)?;
        }
        let args = [php::string(&name), template.0];
        let template = compiled_by_php(&env, "fromstring", &args)?;
        Ok(TemplateWrapper::of_php(&env, template)?)
    }

    pub fn resolve_template(self_: &This<'_>, names: &Zval) -> PhpResult<Zval> {
        let env = this(self_);
        let Some(list) = names.array() else {
            return Ok(method(&env, "load", &[php::copy(names)])?);
        };
        let loader = loader(&env)?;
        for (_, name) in php::pairs(list) {
            let name = php::copy(name);
            if is_template(&name) {
                php::deprecate(
                    "Since twig/twig 3.9: Passing a \"Shopware\\PHPExtension\\Twig\\Template\" instance to \"Shopware\\PHPExtension\\Twig\\Environment::resolveTemplate\" is deprecated.",
                )?;
                if !php::truthy(&method(&name, "isownedby", &[php::copy(&env)])?) {
                    return Ok(fail(
                        "A \"Shopware\\PHPExtension\\Twig\\Template\" can only be used with the \"Shopware\\PHPExtension\\Twig\\Environment\" that created it.",
                    )?);
                }
                return Ok(TemplateWrapper::of_php(&env, name)?);
            }
            if list.len() == 1
                || !name.is_string()
                || php::truthy(&method(&loader, "exists", &[name.shallow_clone()])?)
            {
                return Ok(method(&env, "load", &[name])?);
            }
        }
        let names: Vec<_> = php::pairs(list)
            .map(|(_, name)| render::show(name))
            .collect();
        let message = format!(
            "Unable to find one of the following templates: \"{}\".",
            names.join("\", \"")
        );
        Ok(fail_as(Class::Loader, message)?)
    }

    // Options.

    pub fn enable_strict_variables(&mut self) {
        self.strict = true;
    }

    pub fn disable_strict_variables(&mut self) {
        self.strict = false;
    }

    pub fn is_strict_variables(&self) -> bool {
        self.strict
    }

    /// For the function `dump` of the `DebugExtension`.
    pub fn enable_debug(&mut self) {
        self.debug = true;
    }

    pub fn disable_debug(&mut self) {
        self.debug = false;
    }

    pub fn enable_auto_reload(&mut self) {
        self.auto_reload = true;
    }

    pub fn disable_auto_reload(&mut self) {
        self.auto_reload = false;
    }

    pub fn is_auto_reload(&self) -> bool {
        self.auto_reload
    }

    #[php(defaults(original = true))]
    pub fn get_cache(self_: &This<'_>, original: bool) -> PhpResult<Zval> {
        let _ = self_;
        let env = php::this();
        if !original {
            return Ok(compiled_by_php(&env, "getcache", &[])?);
        }
        Ok(Environment::from(&env)?.cache.shallow_clone())
    }

    pub fn set_cache(self_: &This<'_>, cache: &Zval) -> PhpResult<()> {
        let cache = cache_option(cache)?;
        let old = Environment::change(&this(self_), |e| std::mem::replace(&mut e.cache, cache))?;
        drop(old);
        Ok(())
    }

    /// Compiles a template again the next time it is loaded.
    pub fn remove_cache(self_: &This<'_>, name: Text) -> PhpResult<()> {
        let env = this(self_);
        let name = php::to_bytes(&name.0)?;
        // Fails if there is no such template.
        method(&loader(&env)?, "getcachekey", &[php::string(&name)])?;
        cache::remove(&name);
        // Files are there only if some process compiled the template to PHP.
        let has_cache = !Environment::from(&env)?.cache.is_false();
        let class = match has_cache {
            true => method(&env, "gettemplateclass", &[php::string(&name)])?,
            false => php::null(),
        };
        // A PHP class stays, so the next one needs a name that is not in use.
        let next = REMOVED.with(|count| count.replace(count.get() + 1) + 1);
        let old = Environment::change(&env, |e| {
            e.removed.insert(name.clone(), next);
            let wrappers = std::mem::replace(&mut e.wrappers, Self::array());
            (e.templates.remove(&name), wrappers)
        })?;
        drop(old);
        if has_cache {
            compiled_by_php(&env, "removecache", &[php::string(&name), class])?;
        }
        Ok(())
    }

    // The parts of the compiler to PHP.

    pub fn get_expression_parsers(self_: &This<'_>) -> PhpResult<Zval> {
        Ok(syntax(&this(self_), "getexpressionparsers", &[])?)
    }

    pub fn get_token_parsers(self_: &This<'_>) -> PhpResult<Zval> {
        Ok(syntax(&this(self_), "gettokenparsers", &[])?)
    }

    pub fn get_token_parser(self_: &This<'_>, name: Text) -> PhpResult<Zval> {
        Ok(syntax(&this(self_), "gettokenparser", &[name.0])?)
    }

    pub fn get_node_visitors(self_: &This<'_>) -> PhpResult<Zval> {
        Ok(syntax(&this(self_), "getnodevisitors", &[])?)
    }

    pub fn tokenize(self_: &This<'_>, source: SourceArg) -> PhpResult<Zval> {
        Ok(compiled_by_php(&this(self_), "tokenize", &[source.0])?)
    }

    pub fn parse(self_: &This<'_>, stream: StreamArg) -> PhpResult<Zval> {
        Ok(compiled_by_php(&this(self_), "parse", &[stream.0])?)
    }

    pub fn compile(self_: &This<'_>, node: NodeArg) -> PhpResult<Zval> {
        Ok(compiled_by_php(&this(self_), "compile", &[node.0])?)
    }

    pub fn compile_source(self_: &This<'_>, source: SourceArg) -> PhpResult<Zval> {
        Ok(compiled_by_php(&this(self_), "compilesource", &[source.0])?)
    }

    pub fn set_parser(self_: &This<'_>, parser: ParserArg) -> PhpResult<()> {
        Ok(set_part(&this(self_), "setparser", parser.0)?)
    }

    pub fn set_compiler(self_: &This<'_>, compiler: CompilerArg) -> PhpResult<()> {
        Ok(set_part(&this(self_), "setcompiler", compiler.0)?)
    }

    pub fn load_template(
        self_: &This<'_>,
        cls: Text,
        name: Text,
        index: Option<i64>,
    ) -> PhpResult<Zval> {
        let env = this(self_);
        let args = [cls.0, name.0, index.map_or_else(php::null, php::int)];
        let template = compiled_by_php(&env, "loadtemplate", &args)?;
        start(&env)?;
        Ok(template)
    }

    pub fn add_token_parser(self_: &This<'_>, parser: TokenParserArg) -> PhpResult<()> {
        Ok(add(&this(self_), "addtokenparser", parser.0)?)
    }

    pub fn add_node_visitor(self_: &This<'_>, visitor: NodeVisitorArg) -> PhpResult<()> {
        Ok(add(&this(self_), "addnodevisitor", visitor.0)?)
    }

    pub fn register_undefined_token_parser_callback(
        self_: &This<'_>,
        callable: &Zval,
    ) -> PhpResult<()> {
        let args = [php::copy(callable)];
        let to = "registerundefinedtokenparsercallback";
        Ok(add_callback(&this(self_), to, &args)?)
    }

    /// Whether neither a template nor an extension changed since a time.
    pub fn is_template_fresh(self_: &This<'_>, name: Text, time: i64) -> PhpResult<bool> {
        let env = this(self_);
        let changed = method(&host::extensions(&env)?, "getlastmodified", &[])?;
        if changed.long().is_some_and(|changed| changed > time) {
            return Ok(false);
        }
        let args = [name.0, php::int(time)];
        Ok(php::truthy(&method(&loader(&env)?, "isfresh", &args)?))
    }

    /// The class of a template. It exists only if the template is compiled to PHP.
    pub fn get_template_class(self_: &This<'_>, name: Text, index: Option<i64>) -> PhpResult<Text> {
        let env = this(self_);
        let name = php::to_bytes(&name.0)?;
        let key = method(&loader(&env)?, "getcachekey", &[php::string(&name)])?;
        let mut key = php::to_bytes(&key)?;
        // Compiled files must not be used by another version of the compiler.
        key.extend(php::library_id());
        key.extend(host::signature(&env)?);
        // One that is not valid fails only when the template is compiled.
        let strategy = default_strategy(&env, &name)?;
        let strategy = match php::bytes(&strategy) {
            Some(name) => format!("string:{}", String::from_utf8_lossy(name)),
            None if strategy.is_false() => "false".to_owned(),
            None => format!("invalid:{}", php::truthy(&strategy)),
        };
        {
            let e = Environment::from(&env)?;
            let options = (
                e.debug,
                e.strict,
                e.use_yield,
                e.optimizations,
                e.removed.get(&name),
                strategy,
            );
            key.extend(format!("{options:?}").into_bytes());
        }
        let has_sandbox = !Environment::from(&env)?.policy.is_null();
        if has_sandbox && is_by_php(&env)? {
            key.extend(php::to_bytes(&syntax(&env, "getsandboxsignature", &[])?)?);
        }
        let hash = php::call("hash", &[php::string("xxh128"), php::string(key)])?;
        let mut class = b"__TwigTemplate_".to_vec();
        class.extend(php::to_bytes(&hash)?);
        if let Some(index) = index {
            class.extend(format!("___{index}").into_bytes());
        }
        Ok(Text(php::string(class)))
    }

    #[php(name = "__clone")]
    pub fn cloned(self_: &This<'_>) -> PhpResult<()> {
        let _ = self_;
        Ok(php::deprecate(
            "Since twig/twig 3.30: Cloning a \"Shopware\\PHPExtension\\Twig\\Environment\" instance is deprecated and will throw in Twig 4.0; build a new environment instead.",
        )?)
    }

    pub fn use_yield(&self) -> bool {
        self.use_yield
    }

    pub fn is_debug(&self) -> bool {
        self.debug
    }

    /// Always UTF-8. For PHP code that is written for `twig/twig`.
    pub fn get_charset(&self) -> Text {
        Text(values::charset_name(&self.charset))
    }

    pub fn set_charset(&mut self, charset: Text) {
        self.charset = php::bytes(&charset.0).and_then(values::charset);
    }

    pub fn set_lexer(self_: &This<'_>, lexer: LexerArg) -> PhpResult<()> {
        let env = this(self_);
        let options = method(&lexer.0, "getoptions", &[])?;
        let text = |value: Option<&Zval>| value.map(php::to_bytes).transpose();
        let one = |name: &str| text(options.array().and_then(|o| o.get(name)));
        let pair = |name: &str| -> R<_> {
            let pair = options.array().and_then(|o| o.get(name)).map(php::copy);
            let part = |at: i64| text(pair.as_ref().and_then(Zval::array).and_then(|p| p.get(at)));
            Ok([part(0)?.unwrap_or_default(), part(1)?.unwrap_or_default()])
        };
        let delimiters = Delimiters {
            variable: pair("tag_variable")?,
            block: pair("tag_block")?,
            comment: pair("tag_comment")?,
            interpolation: pair("interpolation")?,
            trim: one("whitespace_trim")?.unwrap_or_default(),
            line_trim: one("whitespace_line_trim")?.unwrap_or_default(),
            line_chars: one("whitespace_line_chars")?.unwrap_or_default(),
        };
        let freed = Environment::change(&env, |e| {
            e.delimiters = Rc::new(delimiters);
            e.forget()
        })?;
        drop(freed);
        // An own lexer may do anything, and only PHP code can call it.
        let is_own = php::object(&lexer.0).is_some_and(|o| o.class_name() != LEXER);
        if is_own {
            set_part(&env, "setlexer", lexer.0)?;
        } else {
            compiled_by_php(&env, "setlexer", &[lexer.0])?;
        }
        Ok(())
    }

    pub fn set_loader(self_: &This<'_>, loader: LoaderArg) -> PhpResult<()> {
        let old =
            Environment::change(&this(self_), |e| std::mem::replace(&mut e.loader, loader.0))?;
        drop(old);
        Ok(())
    }

    pub fn get_loader(&self) -> Zval {
        self.loader.shallow_clone()
    }

    // Globals.

    pub fn add_global(self_: &This<'_>, name: Text, value: &Zval) -> PhpResult<()> {
        let env = this(self_);
        let set = host::extensions(&env)?;
        if php::truthy(&method(&set, "isinitialized", &[])?) {
            let globals = method(&env, "getglobals", &[])?;
            if globals
                .array()
                .is_some_and(|g| php::get(g, &name.0).is_none())
            {
                let message = format!(
                    "Unable to add global \"{}\" as the runtime or the extensions have already been initialized.",
                    render::show(&name.0)
                );
                return Err(exception("LogicException", &message).into());
            }
        }
        let mut one = ZendHashTable::new();
        php::set(&mut one, &name.0, php::copy(value))?;
        if php::pairs(&one).any(|(key, _)| !key.is_string()) {
            php::deprecate(&format!(
                "Since twig/twig 3.32: Using the integer name \"{}\" for a global is deprecated as Twig might reindex it; Twig 4.0 will preserve it. Use a non-integer name instead.",
                render::show(&name.0)
            ))?;
        }
        Environment::change(&env, |e| {
            let globals = match e.all_globals.is_array() {
                true => &mut e.all_globals,
                false => &mut e.globals,
            };
            match php::array_mut(globals) {
                Some(globals) => php::set(globals, &name.0, php::copy(value)),
                None => Ok(()),
            }
        })??;
        Ok(())
    }

    pub fn get_globals(self_: &This<'_>) -> PhpResult<Zval> {
        Ok(globals(&this(self_))?)
    }

    #[php(name = "mergeGlobals")]
    pub fn merge_globals(self_: &This<'_>, context: Context) -> PhpResult<Zval> {
        php::deprecate(
            "Since twig/twig 3.14: The \"Shopware\\PHPExtension\\Twig\\Environment::mergeGlobals\" method is deprecated.",
        )?;
        let globals = globals(&this(self_))?;
        Ok(render::with_globals(&globals, context.array()))
    }

    pub fn reset_globals(self_: &This<'_>) -> PhpResult<()> {
        let env = this(self_);
        method(&host::extensions(&env)?, "resetglobals", &[])?;
        let old =
            Environment::change(&env, |e| std::mem::replace(&mut e.all_globals, php::null()))?;
        drop(old);
        Ok(())
    }

    // Extensions.

    pub fn has_extension(self_: &This<'_>, class: Text) -> PhpResult<bool> {
        let set = host::extensions(&this(self_))?;
        Ok(php::truthy(&method(&set, "hasextension", &[class.0])?))
    }

    pub fn get_extension(self_: &This<'_>, class: Text) -> PhpResult<Zval> {
        let env = this(self_);
        let args = [class.0, env.shallow_clone()];
        Ok(method(&host::extensions(&env)?, "extensionfor", &args)?)
    }

    pub fn add_extension(self_: &This<'_>, extension: ExtensionArg) -> PhpResult<()> {
        Ok(add_extension(&this(self_), &extension.0)?)
    }

    pub fn set_extensions(self_: &This<'_>, extensions: &ZendHashTable) -> PhpResult<()> {
        let env = this(self_);
        for (_, extension) in php::pairs(extensions) {
            add_extension(&env, extension)?;
        }
        Ok(())
    }

    pub fn get_extensions(self_: &This<'_>) -> PhpResult<Zval> {
        Ok(method(
            &host::extensions(&this(self_))?,
            "getextensions",
            &[],
        )?)
    }

    pub fn add_runtime_loader(self_: &This<'_>, loader: RuntimeLoaderArg) -> PhpResult<()> {
        Environment::change(&this(self_), |e| e.runtime_loaders.push(loader.0))?;
        Ok(())
    }

    pub fn get_runtime(self_: &This<'_>, class: Text) -> PhpResult<Zval> {
        Ok(runtime(&this(self_), &class.0)?)
    }

    pub fn add_filter(self_: &This<'_>, filter: FilterArg) -> PhpResult<()> {
        Ok(add(&this(self_), "addfilter", filter.0)?)
    }

    pub fn get_filter(self_: &This<'_>, name: Text) -> PhpResult<Zval> {
        Ok(any(&this(self_), "filter", name.0)?)
    }

    pub fn get_filters(self_: &This<'_>) -> PhpResult<Zval> {
        Ok(every(&this(self_), "filter")?)
    }

    pub fn register_undefined_filter_callback(self_: &This<'_>, callable: &Zval) -> PhpResult<()> {
        let args = [php::copy(callable)];
        Ok(add_callback(
            &this(self_),
            "registerundefinedfiltercallback",
            &args,
        )?)
    }

    pub fn add_function(self_: &This<'_>, function: FunctionArg) -> PhpResult<()> {
        Ok(add(&this(self_), "addfunction", function.0)?)
    }

    pub fn get_function(self_: &This<'_>, name: Text) -> PhpResult<Zval> {
        Ok(any(&this(self_), "function", name.0)?)
    }

    pub fn get_functions(self_: &This<'_>) -> PhpResult<Zval> {
        Ok(every(&this(self_), "function")?)
    }

    pub fn register_undefined_function_callback(
        self_: &This<'_>,
        callable: &Zval,
    ) -> PhpResult<()> {
        let args = [php::copy(callable)];
        Ok(add_callback(
            &this(self_),
            "registerundefinedfunctioncallback",
            &args,
        )?)
    }

    pub fn add_test(self_: &This<'_>, test: TestArg) -> PhpResult<()> {
        Ok(add(&this(self_), "addtest", test.0)?)
    }

    pub fn get_test(self_: &This<'_>, name: Text) -> PhpResult<Zval> {
        Ok(any(&this(self_), "test", name.0)?)
    }

    pub fn get_tests(self_: &This<'_>) -> PhpResult<Zval> {
        Ok(every(&this(self_), "test")?)
    }

    pub fn register_undefined_test_callback(self_: &This<'_>, callable: &Zval) -> PhpResult<()> {
        let args = [php::copy(callable)];
        Ok(add_callback(
            &this(self_),
            "registerundefinedtestcallback",
            &args,
        )?)
    }
}

/// The `EscaperRuntime`, if something has asked for it. Only then can it have
/// other settings than at the start.
pub fn escaper_runtime(env: &Zval) -> R<Option<Zval>> {
    let environment = Environment::from(env)?;
    let runtimes = environment.runtimes.array();
    Ok(runtimes
        .and_then(|r| r.get(host::ESCAPER_RUNTIME))
        .map(php::copy))
}

pub fn runtime(env: &Zval, class: &Zval) -> R<Zval> {
    let (loaders, set) = {
        let e = Environment::from(env)?;
        if let Some(found) = e.runtimes.array().and_then(|r| php::get(r, class)) {
            return Ok(php::copy(found));
        }
        let loaders: Vec<_> = e.runtime_loaders.iter().map(php::copy).collect();
        (loaders, e.extensions.shallow_clone())
    };
    let args = [class.shallow_clone()];
    let mut found = php::null();
    for loader in loaders {
        found = method(&loader, "load", &args)?;
        if !found.is_null() {
            break;
        }
    }
    if found.is_null() {
        found = method(&set, "asruntime", &args)?;
    }
    if found.is_null() && php::bytes(class) == Some(host::ESCAPER_RUNTIME.as_bytes()) {
        found = {
            let charset = values::charset_name(&Environment::from(env)?.charset);
            php::new_object(host::ESCAPER_RUNTIME, &[charset])?
        };
    }
    if found.is_null() {
        let message = format!("Unable to load the \"{}\" runtime.", render::show(class));
        return fail(message);
    }
    Environment::change(env, |e| match php::array_mut(&mut e.runtimes) {
        Some(runtimes) => php::set(runtimes, class, php::copy(&found)),
        None => Ok(()),
    })??;
    Ok(found)
}

// Loaded templates.

#[php_class]
#[php(name = "Shopware\\PHPExtension\\Twig\\TemplateWrapper")]
#[php(flags = ext_php_rs::flags::ClassFlags::Final)]
#[derive(Default)]
pub struct TemplateWrapper {
    env: Zval,
    template: Option<Rc<Template>>,
    /// The object of the class `Template` if it was compiled to PHP.
    php: Zval,
}

impl Clone for TemplateWrapper {
    fn clone(&self) -> Self {
        Self {
            env: self.env.shallow_clone(),
            template: self.template.clone(),
            php: self.php.shallow_clone(),
        }
    }
}

impl TemplateWrapper {
    /// The template if the value is a wrapper. Another environment can have
    /// other extensions or no sandbox, so its templates are refused.
    pub fn loaded(env: &Zval, value: &Zval) -> R<Option<Rc<Template>>> {
        let Some(wrapper) = class_object::<Self>(value) else {
            return Ok(None);
        };
        let owner = match wrapper.try_borrow() {
            Ok(wrapper) => wrapper.env.shallow_clone(),
            Err(_) => return fail("The template wrapper is in use"),
        };
        if !php::identical(&owner, env) {
            return fail(
                "A \"Shopware\\PHPExtension\\Twig\\TemplateWrapper\" can only be used with the \"Shopware\\PHPExtension\\Twig\\Environment\" that created it.",
            );
        }
        Ok(Some(Self::parts(wrapper)?.1))
    }

    fn create(env: &Zval, template: Rc<Template>) -> R<Zval> {
        object_value(Self {
            env: env.shallow_clone(),
            template: Some(template),
            php: php::null(),
        })
    }

    /// The wrapper of a loaded template, which stays the same object.
    fn shared(env: &Zval, name: &Zval, template: Option<Rc<Template>>, php: Zval) -> R<Zval> {
        let known = {
            let e = Environment::from(env)?;
            e.wrappers
                .array()
                .and_then(|w| php::get(w, name))
                .map(php::copy)
        };
        if let Some(known) = known
            && let Some(wrapper) = class_object::<Self>(&known)
            && let Ok(wrapper) = wrapper.try_borrow()
        {
            let is_same = match (&wrapper.template, &template) {
                (Some(old), Some(new)) => Rc::ptr_eq(old, new),
                (None, None) => php::identical(&wrapper.php, &php),
                _ => false,
            };
            if is_same {
                return Ok(php::copy(&known));
            }
        }
        let wrapper = object_value(Self {
            env: env.shallow_clone(),
            template,
            php,
        })?;
        let shared = wrapper.shallow_clone();
        let old = Environment::change(env, |e| {
            let old = e
                .wrappers
                .array()
                .and_then(|w| php::get(w, name))
                .map(php::copy);
            if let Some(wrappers) = php::array_mut(&mut e.wrappers) {
                php::set(wrappers, name, shared)?;
            }
            Ok::<_, Fail>(old)
        })??;
        drop(old);
        Ok(wrapper)
    }

    fn of_php(env: &Zval, template: Zval) -> R<Zval> {
        object_value(Self {
            env: env.shallow_clone(),
            template: None,
            php: template,
        })
    }

    /// Whether it is a wrapper. Refuses that of another environment.
    pub fn owned(env: &Zval, value: &Zval) -> R<bool> {
        let Some(wrapper) = class_object::<Self>(value) else {
            return Ok(false);
        };
        if Self::by_php(wrapper)?.is_some_and(|(owner, _)| php::identical(&owner, env)) {
            return Ok(true);
        }
        Ok(Self::loaded(env, value)?.is_some())
    }

    /// The environment and the template, if it was compiled to PHP.
    fn by_php(self_: &ZendClassObject<Self>) -> R<Option<(Zval, Zval)>> {
        let Ok(this) = self_.try_borrow() else {
            return fail("The template wrapper is in use");
        };
        let found = (this.env.shallow_clone(), this.php.shallow_clone());
        Ok(this.php.is_object().then_some(found))
    }

    /// The context with the globals.
    fn with_globals(env: &Zval, context: Context) -> R<Zval> {
        let globals = method(env, "getglobals", &[])?;
        php::call("array_replace", &[globals, context.array()])
    }

    fn parts(self_: &ZendClassObject<Self>) -> R<(Zval, Rc<Template>)> {
        let this = self_.try_borrow().ok();
        match this
            .as_ref()
            .and_then(|this| Some((this, this.template.clone()?)))
        {
            Some((this, template)) => Ok((this.env.shallow_clone(), template)),
            None => fail("The template wrapper has no template"),
        }
    }

    /// A generator that renders while it is read.
    fn parts_of_text(args: &[Zval]) -> PhpResult<Zval> {
        const STREAM: &str = "Shopware\\PHPExtension\\Twig\\Internal\\Stream";
        Ok(php::call_static(STREAM, "of", args)?)
    }

    fn show(self_: &ZendClassObject<Self>, context: Context, block: Option<&Zval>) -> R<()> {
        let (env, template) = Self::parts(self_)?;
        let block = block.map(php::to_bytes).transpose()?;
        render::display(&env, &template, context.array(), block.as_deref())
    }

    fn text(self_: &ZendClassObject<Self>, context: Context, block: Option<&Zval>) -> R<Vec<u8>> {
        let (env, template) = Self::parts(self_)?;
        let block = block.map(php::to_bytes).transpose()?;
        render::render(&env, &template, context.array(), block.as_deref())
    }
}

#[php_impl]
impl TemplateWrapper {
    pub fn __construct(env: EnvironmentArg, template: TemplateArg) -> Self {
        Self {
            env: env.0,
            template: None,
            php: template.0,
        }
    }

    #[php(defaults(context = Context::EMPTY))]
    pub fn render(self_: &ZendClassObject<Self>, context: Context) -> PhpResult<Text> {
        if let Some((_, php)) = Self::by_php(self_)? {
            return Ok(Text(method(&php, "render", &[context.array()])?));
        }
        Ok(Text(php::string(Self::text(self_, context, None)?)))
    }

    #[php(defaults(context = Context::EMPTY))]
    pub fn display(self_: &ZendClassObject<Self>, context: Context) -> PhpResult<()> {
        if let Some((_, php)) = Self::by_php(self_)? {
            method(&php, "display", &[context.array()])?;
            return Ok(());
        }
        Ok(Self::show(self_, context, None)?)
    }

    #[php(defaults(context = Context::EMPTY))]
    pub fn stream(self_: &ZendClassObject<Self>, context: Context) -> PhpResult<Zval> {
        if let Some((_, php)) = Self::by_php(self_)? {
            return Ok(php::call_static(
                PHP_ENGINE,
                "stream",
                &[php, context.array()],
            )?);
        }
        Self::parts_of_text(&[php::this(), context.array()])
    }

    #[php(defaults(context = Context::EMPTY))]
    pub fn stream_block(
        self_: &ZendClassObject<Self>,
        name: Text,
        context: Context,
    ) -> PhpResult<Zval> {
        if let Some((env, php)) = Self::by_php(self_)? {
            let args = [php, Self::with_globals(&env, context)?, name.0];
            return Ok(php::call_static(PHP_ENGINE, "streamblock", &args)?);
        }
        Self::parts_of_text(&[php::this(), context.array(), name.0])
    }

    #[php(defaults(context = Context::EMPTY))]
    pub fn render_block(
        self_: &ZendClassObject<Self>,
        name: Text,
        context: Context,
    ) -> PhpResult<Text> {
        if let Some((env, php)) = Self::by_php(self_)? {
            let args = [name.0, Self::with_globals(&env, context)?];
            return Ok(Text(method(&php, "renderblock", &args)?));
        }
        Ok(Text(php::string(Self::text(
            self_,
            context,
            Some(&name.0),
        )?)))
    }

    #[php(defaults(context = Context::EMPTY))]
    pub fn display_block(
        self_: &ZendClassObject<Self>,
        name: Text,
        context: Context,
    ) -> PhpResult<()> {
        if let Some((env, php)) = Self::by_php(self_)? {
            let args = [php, Self::with_globals(&env, context)?, name.0];
            php::call_static(PHP_ENGINE, "displayblock", &args)?;
            return Ok(());
        }
        Ok(Self::show(self_, context, Some(&name.0))?)
    }

    #[php(defaults(context = Context::EMPTY))]
    pub fn has_block(
        self_: &ZendClassObject<Self>,
        name: Text,
        context: Context,
    ) -> PhpResult<bool> {
        if let Some((env, php)) = Self::by_php(self_)? {
            let args = [name.0, Self::with_globals(&env, context)?];
            return Ok(php::truthy(&method(&php, "hasblock", &args)?));
        }
        let names = Self::get_block_names(self_, context)?;
        let mut names = names.array().into_iter().flat_map(php::pairs);
        Ok(names.any(|(_, found)| php::identical(found, &name.0)))
    }

    #[php(defaults(context = Context::EMPTY))]
    pub fn get_block_names(self_: &ZendClassObject<Self>, context: Context) -> PhpResult<Zval> {
        if let Some((env, php)) = Self::by_php(self_)? {
            return Ok(method(
                &php,
                "getblocknames",
                &[Self::with_globals(&env, context)?],
            )?);
        }
        let (env, template) = Self::parts(self_)?;
        let names = render::block_names(&env, &template, &context.array())?;
        let mut out = php::Array::new();
        for (key, name) in names {
            php::set(&mut out, &php::int(key), php::string(name))?;
        }
        Ok(php::array(out))
    }

    pub fn get_template_name(self_: &ZendClassObject<Self>) -> PhpResult<Text> {
        if let Some((_, php)) = Self::by_php(self_)? {
            return Ok(Text(method(&php, "gettemplatename", &[])?));
        }
        Ok(Text(php::string(&Self::parts(self_)?.1.name)))
    }

    pub fn get_source_context(self_: &ZendClassObject<Self>) -> PhpResult<Zval> {
        if let Some((_, php)) = Self::by_php(self_)? {
            return Ok(method(&php, "getsourcecontext", &[])?);
        }
        let template = Self::parts(self_)?.1;
        Ok(object_value(Source {
            code: php::string(php::bytes(&template.source).unwrap_or_default()),
            name: php::string(&template.name),
            path: php::string(php::bytes(&template.path).unwrap_or_default()),
        })?)
    }

    /// The strategy outside of `autoescape` tags. `false` if there is none.
    pub fn get_default_escape_strategy(self_: &ZendClassObject<Self>) -> PhpResult<Zval> {
        if let Some((_, php)) = Self::by_php(self_)? {
            return Ok(method(&php, "getdefaultescapestrategy", &[])?);
        }
        let strategy = Self::parts(self_)?.1.strategy;
        Ok(strategy.map_or_else(|| php::bool(false), |s| php::string(s.name())))
    }

    pub fn is_owned_by(self_: &ZendClassObject<Self>, env: EnvironmentArg) -> PhpResult<bool> {
        if let Some((owner, php)) = Self::by_php(self_)? {
            let is_owned = php::truthy(&method(&php, "isownedby", &[php::copy(&env.0)])?);
            return Ok(is_owned && php::identical(&owner, &env.0));
        }
        Ok(php::identical(&Self::parts(self_)?.0, &env.0))
    }

    /// The template as an object of the class `Template`. A template of the
    /// native engine is compiled to PHP for that.
    pub fn unwrap(self_: &ZendClassObject<Self>, env: Option<EnvironmentArg>) -> PhpResult<Zval> {
        match &env {
            None => php::deprecate(
                "Since twig/twig 3.30: Calling \"Shopware\\PHPExtension\\Twig\\TemplateWrapper::unwrap()\" without arguments is deprecated, pass the Twig environment instead.",
            )?,
            Some(env) => {
                Self::owned(&env.0, &php::this())?;
            }
        }
        if let Some((_, php)) = Self::by_php(self_)? {
            return Ok(php);
        }
        let (env, template) = Self::parts(self_)?;
        let name = php::string(&template.name);
        if exists(&env, &template.name)? {
            return Ok(compiled_by_php(&env, "load", &[name])?);
        }
        let code = php::string(php::bytes(&template.source).unwrap_or_default());
        Ok(compiled_by_php(&env, "fromstring", &[name, code])?)
    }
}

/// Runs the render of a stream, which pauses in between.
#[php_class]
#[php(name = "Shopware\\PHPExtension\\Twig\\Internal\\TemplateRunner")]
#[php(flags = ext_php_rs::flags::ClassFlags::Final)]
#[php(no_constructor)]
#[derive(Default)]
pub struct TemplateRunner;

#[php_impl]
impl TemplateRunner {
    pub fn run(template: &Zval, context: Context, block: &Zval, stream: &Zval) -> PhpResult<()> {
        let Some(wrapper) = class_object::<TemplateWrapper>(template) else {
            return Ok(());
        };
        let (env, template) = TemplateWrapper::parts(wrapper)?;
        let block = match block.is_null() {
            true => None,
            false => Some(php::to_bytes(block)?),
        };
        let stream = php::copy(stream);
        let result = render::stream(&env, &template, context.array(), block.as_deref(), stream);
        match result {
            // Nobody wants the rest of the text.
            Err(Fail::Thrown | Fail::Placed) if !php::has_exception() => Ok(()),
            result => Ok(result?),
        }
    }

    /// When the file of this extension was changed.
    pub fn library_time() -> i64 {
        php::library_time()
    }

    /// Compiles a template without the cache, for what PHP is told about it.
    pub fn check(env: &Zval, name: Text, code: Text) -> PhpResult<()> {
        let (name, code) = (php::to_bytes(&name.0)?, php::to_bytes(&code.0)?);
        let input = Input {
            name: &name,
            code: &code,
            path: b"",
        };
        let view = View::new(env)?;
        let strings = Strings::default();
        fresh(env, &view, &input, strategy(env, &name)?, strings)?;
        Ok(())
    }
}
