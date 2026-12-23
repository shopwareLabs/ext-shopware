//! The classes that programs use.
//!
//! [`environment`] and [`values`] declare theirs with the macros of ext-php-rs.
//! The others are tables for [`crate::php::native`].

pub mod callables;
pub mod environment;
pub mod errors;
pub mod extension_set;
pub mod extensions;
pub mod loaders;
pub mod sandbox;
pub mod values;
