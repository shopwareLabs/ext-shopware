//! The PHP extension. Every feature is a crate in `crates/`, which adds its
//! classes here.
#![cfg_attr(windows, feature(abi_vectorcall))]

use ext_php_rs::prelude::*;

#[php_module]
pub fn get_module(module: ModuleBuilder) -> ModuleBuilder {
    let module = shopware_lightningcss::register(module);
    let module = shopware_html_sanitizer::register(module);
    shopware_sasso::register(module)
}
