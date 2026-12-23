//! The native engine: from the syntax tree of a template to its text.
//!
//! - [`compile`] resolves names and escaping into [`ir`]. [`host`] answers its
//!   questions about the environment.
//! - [`render`] runs a template. All state belongs to one render, so a PHP
//!   function may render again.
//! - [`cache`] keeps compiled templates for later requests.
//! - [`sandbox`] checks what a template may use.

pub mod builtins;
pub mod cache;
pub mod compile;
pub mod error;
pub mod escape;
pub mod filters;
pub mod functions;
pub mod host;
pub mod ir;
pub mod nodes;
pub mod ops;
pub mod render;
pub mod sandbox;
