#![cfg_attr(windows, feature(abi_vectorcall))]

use ext_php_rs::prelude::*;

mod lightningcss;
mod sasso;

pub use lightningcss::LightningCSS;
pub use sasso::{CompileResult, OutputStyle, Sasso, SassoException, Syntax};

#[php_module]
pub fn get_module(module: ModuleBuilder) -> ModuleBuilder {
    module
        .class::<LightningCSS>()
        .enumeration::<OutputStyle>()
        .enumeration::<Syntax>()
        .class::<CompileResult>()
        .class::<SassoException>()
        .class::<Sasso>()
}
