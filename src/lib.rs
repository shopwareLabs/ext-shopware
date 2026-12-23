#![cfg_attr(windows, feature(abi_vectorcall))]

use ext_php_rs::prelude::*;

mod html_sanitizer;
mod lightningcss;
mod sasso;

pub use html_sanitizer::HtmlSanitizer;
pub use lightningcss::LightningCSS;
pub use sasso::{CompileResult, OutputStyle, Sasso, SassoException, Syntax};

#[php_module]
pub fn get_module(module: ModuleBuilder) -> ModuleBuilder {
    module
        .class::<LightningCSS>()
        .class::<HtmlSanitizer>()
        .enumeration::<OutputStyle>()
        .enumeration::<Syntax>()
        .class::<CompileResult>()
        .class::<SassoException>()
        .class::<Sasso>()
}
