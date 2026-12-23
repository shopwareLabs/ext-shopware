//! Twig 3 lexer, syntax tree and parser.
//!
//! This module knows nothing about PHP. Template sources and names are bytes,
//! because PHP strings need not be UTF-8.
#![forbid(unsafe_code)]

pub mod ast;
mod check;
pub mod delimiters;
pub mod lexer;
pub mod parser;

pub use parser::{Callable, CallableKind, Callables, Options, parse};

use ast::Bytes;

/// A syntax error. Displayed, it names the template and the line.
#[derive(Debug, Clone, PartialEq, Eq)]
pub struct SyntaxError {
    /// What is wrong, without the place.
    pub message: String,
    pub template: String,
    pub line: u32,
    pub column: Option<u32>,
}

impl std::fmt::Display for SyntaxError {
    fn fmt(&self, f: &mut std::fmt::Formatter<'_>) -> std::fmt::Result {
        write!(
            f,
            "{} in \"{}\" at line {}",
            self.message, self.template, self.line
        )
    }
}

impl std::error::Error for SyntaxError {}

/// What a template should no longer do.
#[derive(Debug, Clone, PartialEq, Eq)]
pub enum Deprecation {
    Message(String),
    /// It uses a filter, function or test that says itself what is wrong.
    Callable {
        kind: CallableKind,
        name: Bytes,
        line: u32,
    },
}

/// The last characters of Unicode, which mean nothing. In messages they stand
/// for bytes that are no UTF-8.
const BYTES: u32 = 0x10_FF00;

/// Bytes as text for a message. [`message`] gives them back.
pub fn show(text: &[u8]) -> std::borrow::Cow<'_, str> {
    let is_byte = |c: char| u32::from(c) >= BYTES;
    if let Ok(text) = str::from_utf8(text)
        && !text.contains(is_byte)
    {
        return text.into();
    }
    let mut out = String::with_capacity(text.len());
    let add = |out: &mut String, bytes: &[u8]| {
        out.extend(
            bytes
                .iter()
                .filter_map(|&b| char::from_u32(BYTES + u32::from(b))),
        );
    };
    for chunk in text.utf8_chunks() {
        for c in chunk.valid().chars() {
            match is_byte(c) {
                true => add(&mut out, c.encode_utf8(&mut [0; 4]).as_bytes()),
                false => out.push(c),
            }
        }
        add(&mut out, chunk.invalid());
    }
    out.into()
}

/// The bytes of a message with the texts that [`show`] gave.
pub fn message(text: &str) -> Vec<u8> {
    let mut out = Vec::with_capacity(text.len());
    for c in text.chars() {
        match u32::from(c).checked_sub(BYTES) {
            Some(byte) => out.push(byte as u8),
            None => out.extend_from_slice(c.encode_utf8(&mut [0; 4]).as_bytes()),
        }
    }
    out
}

/// ` Did you mean "a", "b"?` with the names that are close, or nothing.
pub fn suggestions(name: &[u8], known: &[Bytes]) -> String {
    let contains = |item: &[u8]| name.is_empty() || item.windows(name.len()).any(|w| w == name);
    let mut close: Vec<_> = known
        .iter()
        .map(|item| (levenshtein(name, item), item))
        .filter(|(distance, item)| distance * 3 <= name.len() || contains(item))
        .collect();
    close.sort_by_key(|(distance, _)| *distance);
    if close.is_empty() {
        return String::new();
    }
    let names: Vec<_> = close.iter().map(|(_, item)| show(item)).collect();
    format!(" Did you mean \"{}\"?", names.join("\", \""))
}

fn levenshtein(a: &[u8], b: &[u8]) -> usize {
    let mut row: Vec<usize> = (0..=b.len()).collect();
    for (i, x) in a.iter().enumerate() {
        let mut diagonal = std::mem::replace(&mut row[0], i + 1);
        for (j, y) in b.iter().enumerate() {
            let replaced = diagonal + usize::from(x != y);
            diagonal = row[j + 1];
            row[j + 1] = replaced.min(row[j] + 1).min(diagonal + 1);
        }
    }
    row[b.len()]
}
