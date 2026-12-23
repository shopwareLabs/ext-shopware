//! The PHP extension. Every feature is a crate in `crates/`, which adds its
//! classes here.
#![cfg_attr(windows, feature(abi_vectorcall))]

use ext_php_rs::prelude::*;

#[php_module]
#[php(startup = startup)]
pub fn get_module(module: ModuleBuilder) -> ModuleBuilder {
    let module = shopware_lightningcss::register(module);
    let module = shopware_html_sanitizer::register(module);
    let module = shopware_sasso::register(module);
    #[cfg(feature = "twig")]
    let module = shopware_twig::register(module);
    module
}

#[cfg(feature = "twig")]
use shopware_twig::startup;

/// Nothing else needs to run when PHP starts.
#[cfg(not(feature = "twig"))]
fn startup(_type: i32, _module: i32) -> i32 {
    0
}
