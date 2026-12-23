#![cfg_attr(windows, feature(abi_vectorcall))]
//! A Twig 3 engine. It compiles templates to a tree and interprets them on the
//! values of PHP itself.
//!
//! - [`syntax`] is a crate of its own, because it knows nothing about PHP.
//! - [`engine`] compiles and renders templates.
//! - [`classes`] has the classes that programs use.
//! - [`php`] has the `unsafe` code. Its head explains the rule for pointers.
//!   [`php::native`] makes classes from tables.
//! - [`library`] has the classes that are written in PHP. PHP compiles them in
//!   each request that uses them, so they are only for what few requests need,
//!   or what only PHP code can do exactly like PHP code.
//!
//! The engine is independent of `twig/twig`: the classes have the same names,
//! but in a namespace of their own.

mod classes;
mod engine;
mod library;
mod php;

use std::sync::Once;

use ext_php_rs::flags::IniEntryPermission;
use ext_php_rs::prelude::*;
use ext_php_rs::zend::{IniEntryDef, IniEntryDefs};

use classes::values::Text;
use classes::{
    callables, environment, errors, extension_set, extensions, loaders, sandbox, values,
};
use engine::{cache, render};
use php::native;

const AUTOLOADER: &str = "Shopware\\PHPExtension\\Twig\\autoload";
const CACHE_SIZE: &str = "shopware.twig_cache_size";

/// Adds everything but the classes of [`startup`], which has to run as well.
pub fn register(module: ModuleBuilder) -> ModuleBuilder {
    module
        .request_startup_function(request_start)
        .function(wrap_function!(autoload))
        .interface::<engine::sandbox::PhpInterfaceSecurityPolicyInterface>()
        .class::<engine::sandbox::SecurityPolicy>()
        .class::<engine::sandbox::State>()
        .class::<engine::sandbox::Replay>()
        .class::<values::Markup>()
        .class::<values::Escaper>()
        .class::<values::Source>()
        .class::<values::ArrowFunction>()
        .class::<environment::TemplateWrapper>()
        .class::<environment::TemplateRunner>()
        .class::<environment::Environment>()
}

/// Defines a class that is written in PHP, if it is one of this engine. Every
/// request registers it as an autoloader.
#[php_function]
#[php(name = "Shopware\\PHPExtension\\Twig\\autoload")]
pub fn autoload(class: Text) -> PhpResult<()> {
    let name = php::to_bytes(&class.0)?;
    if let Some(code) = library::code(&name) {
        php::execute(code.as_bytes())?;
    }
    Ok(())
}

extern "C" fn request_start(_type: i32, _module: i32) -> i32 {
    static CLASSES: Once = Once::new();
    CLASSES.call_once(|| {
        php::allow_serialization("Shopware\\PHPExtension\\Twig\\Markup");
        php::allow_serialization("Shopware\\PHPExtension\\Twig\\Source");
        // Twig declares no type for these, so neither do programs.
        let untyped = "enableDebug disableDebug isDebug enableAutoReload disableAutoReload isAutoReload getCache setCache setCharset enableStrictVariables disableStrictVariables isStrictVariables setLoader addRuntimeLoader getRuntime addExtension setExtensions addFilter addTest addFunction addGlobal";
        php::untype("Shopware\\PHPExtension\\Twig\\Environment", untyped);
    });
    render::reset_depth();
    let limit = php::call("ini_get", &[php::string(CACHE_SIZE)]).ok();
    let limit = limit
        .as_ref()
        .and_then(php::bytes)
        .and_then(|l| str::from_utf8(l).ok());
    cache::start_request(limit.and_then(parse_size));
    i32::from(php::call("spl_autoload_register", &[php::string(AUTOLOADER)]).is_err())
}

/// A size like those in `php.ini`: `32M`.
fn parse_size(text: &str) -> Option<usize> {
    let text = text.trim();
    let digits = text.trim_end_matches(|c: char| c.is_ascii_alphabetic());
    let unit = match text[digits.len()..].to_ascii_uppercase().as_str() {
        "" => 1,
        "K" => 1 << 10,
        "M" => 1 << 20,
        "G" => 1 << 30,
        _ => return None,
    };
    digits.parse::<usize>().ok()?.checked_mul(unit)
}

static INI: IniEntryDefs<2> = IniEntryDefs::new([
    IniEntryDef::new(
        c"shopware.twig_cache_size",
        c"64M",
        IniEntryPermission::System,
    ),
    IniEntryDef::end(),
]);

/// Registers the settings and the classes of [`php::native`], when PHP starts.
pub fn startup(_type: i32, module: i32) -> i32 {
    IniEntryDef::register(INI.as_slice(), module);
    let classes = &[
        errors::CLASSES,
        extensions::CLASSES,
        callables::CLASSES,
        loaders::CLASSES,
        extension_set::CLASSES,
        sandbox::CLASSES,
    ];
    match native::register(classes) {
        Ok(()) => 0,
        Err(error) => {
            eprintln!("ext-shopware: {error}");
            -1
        }
    }
}
