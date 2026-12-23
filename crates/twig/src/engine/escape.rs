//! Output escaping, equal to Twig's `EscaperRuntime`.

use std::ops::Range;

use syntax::ast::Strategy;

use crate::engine::error::{R, fail};

pub fn escape(strategy: Strategy, text: &[u8], out: &mut Vec<u8>) -> R<()> {
    match strategy {
        Strategy::Html => html(text, out),
        Strategy::Js => js(utf8(text)?, out),
        Strategy::Css => css(utf8(text)?, out),
        Strategy::Url => url(text, out),
        Strategy::HtmlAttr => html_attr(utf8(text)?, &ATTR, out),
        Strategy::HtmlAttrRelaxed => html_attr(utf8(text)?, &ATTR_RELAXED, out),
        Strategy::Custom(name) => return fail(format!("Invalid escaping strategy \"{name}\"")),
    }
    Ok(())
}

fn utf8(text: &[u8]) -> R<&str> {
    match str::from_utf8(text) {
        Ok(text) => Ok(text),
        Err(_) => fail("The string to escape is not a valid UTF-8 string"),
    }
}

/// `htmlspecialchars` with `ENT_QUOTES | ENT_SUBSTITUTE`.
fn html(text: &[u8], out: &mut Vec<u8>) {
    if text.is_ascii() || str::from_utf8(text).is_ok() {
        return html_valid(text, out);
    }
    let mut rest = text;
    while let Err(error) = str::from_utf8(rest) {
        let (valid, invalid) = rest.split_at(error.valid_up_to());
        html_valid(valid, out);
        out.extend_from_slice("\u{FFFD}".as_bytes());
        rest = &invalid[invalid_len(invalid)..];
    }
    html_valid(rest, out);
}

/// How many bytes PHP replaces by one character, where `text` starts with
/// something that is not UTF-8. It does not swallow what may start a character.
fn invalid_len(text: &[u8]) -> usize {
    let length = match text[0] {
        0xC2..=0xDF => 2,
        0xE0..=0xEF => 3,
        0xF0..=0xF4 => 4,
        _ => return 1,
    };
    let may_start = |c: &u8| matches!(c, 0..=0x7F | 0xC2..=0xF4);
    let has_all = text.len() >= length;
    if has_all && text[1..length].iter().all(|c| matches!(c, 0x80..=0xBF)) {
        return length;
    }
    let found = text[1..].iter().take(length - 1).position(may_start);
    found.map_or(length.min(text.len()), |at| at + 1)
}

const BLOCK: usize = 32;

/// Whether HTML has to escape something in the block. Without a branch, so
/// that it compiles to SIMD.
fn has_special(block: &[u8; BLOCK]) -> bool {
    let found = block.iter().fold(0u8, |found, &c| {
        found
            | u8::from(c == b'&')
            | u8::from(c == b'<')
            | u8::from(c == b'>')
            | u8::from(c == b'"')
            | u8::from(c == b'\'')
    });
    found != 0
}

fn html_valid(text: &[u8], out: &mut Vec<u8>) {
    out.reserve(text.len());
    let (blocks, rest) = text.as_chunks::<BLOCK>();
    // The start of what is not copied yet.
    let mut from = 0;
    for (n, block) in blocks.iter().enumerate() {
        if has_special(block) {
            html_bytes(text, &mut from, n * BLOCK..(n + 1) * BLOCK, out);
        }
    }
    html_bytes(text, &mut from, text.len() - rest.len()..text.len(), out);
    out.extend_from_slice(&text[from..]);
}

/// Escapes the special characters in this range. Copies what is before each.
fn html_bytes(text: &[u8], from: &mut usize, range: Range<usize>, out: &mut Vec<u8>) {
    const SPECIAL: Set = set(b"&<>\"'", false);
    for at in range {
        let c = text[at];
        if SPECIAL[c as usize] {
            out.extend_from_slice(&text[*from..at]);
            out.extend_from_slice(match c {
                b'&' => b"&amp;",
                b'<' => b"&lt;",
                b'>' => b"&gt;",
                b'"' => b"&quot;",
                _ => b"&#039;",
            });
            *from = at + 1;
        }
    }
}

/// For every byte whether it belongs to a set.
type Set = [bool; 256];

const fn set(chars: &[u8], with_alphanumeric: bool) -> Set {
    let mut set = [false; 256];
    let mut c = 0;
    while c < 128 {
        set[c] = with_alphanumeric && (c as u8).is_ascii_alphanumeric();
        c += 1;
    }
    let mut n = 0;
    while n < chars.len() {
        set[chars[n] as usize] = true;
        n += 1;
    }
    set
}

/// Copies the characters of a set of ASCII, and lets `write` replace others.
fn replace(text: &str, plain: &Set, out: &mut Vec<u8>, write: impl Fn(char, &mut Vec<u8>)) {
    out.reserve(text.len());
    let mut rest = text;
    while let Some(at) = rest.bytes().position(|c| !plain[c as usize]) {
        // All before it is ASCII, so a character starts here.
        let (before, after) = rest.split_at(at);
        out.extend_from_slice(before.as_bytes());
        let mut chars = after.chars();
        if let Some(c) = chars.next() {
            write(c, out);
        }
        rest = chars.as_str();
    }
    out.extend_from_slice(rest.as_bytes());
}

/// Writes an upper-case hexadecimal number of at least so many digits.
fn hex(number: u32, digits: usize, out: &mut Vec<u8>) {
    let used = (32 - number.leading_zeros()).div_ceil(4) as usize;
    for at in (0..digits.max(used)).rev() {
        out.push(b"0123456789ABCDEF"[(number >> (4 * at)) as usize & 15]);
    }
}

fn js(text: &str, out: &mut Vec<u8>) {
    const PLAIN: Set = set(b",._", true);
    replace(text, &PLAIN, out, |c, out| {
        out.extend_from_slice(match c {
            '\\' => b"\\\\",
            '/' => b"\\/",
            '\x08' => b"\\b",
            '\x0C' => b"\\f",
            '\n' => b"\\n",
            '\r' => b"\\r",
            '\t' => b"\\t",
            c => {
                for unit in c.encode_utf16(&mut [0; 2]) {
                    out.extend_from_slice(b"\\u");
                    hex(u32::from(*unit), 4, out);
                }
                return;
            }
        });
    });
}

fn css(text: &str, out: &mut Vec<u8>) {
    const PLAIN: Set = set(b"", true);
    replace(text, &PLAIN, out, |c, out| {
        out.push(b'\\');
        hex(u32::from(c), 1, out);
        out.push(b' ');
    });
}

const ATTR: Set = set(b",.-_", true);
const ATTR_RELAXED: Set = set(b",.-_:@[]", true);

fn html_attr(text: &str, plain: &Set, out: &mut Vec<u8>) {
    replace(text, plain, out, |c, out| {
        out.extend_from_slice(match c {
            '"' => b"&quot;",
            '&' => b"&amp;",
            '<' => b"&lt;",
            '>' => b"&gt;",
            // Like Twig, not those from U+0080 on.
            '\0'..='\x08' | '\x0B' | '\x0C' | '\x0E'..='\x1F' | '\x7F' => b"&#xFFFD;",
            c => {
                out.extend_from_slice(b"&#x");
                hex(u32::from(c), if c.is_ascii() { 2 } else { 4 }, out);
                out.push(b';');
                return;
            }
        });
    });
}

/// `rawurlencode`
pub fn url(text: &[u8], out: &mut Vec<u8>) {
    const PLAIN: Set = set(b"-._~", true);
    out.reserve(text.len());
    let mut rest = text;
    while let Some(at) = rest.iter().position(|&c| !PLAIN[c as usize]) {
        out.extend_from_slice(&rest[..at]);
        out.push(b'%');
        hex(u32::from(rest[at]), 2, out);
        rest = &rest[at + 1..];
    }
    out.extend_from_slice(rest);
}

#[cfg(test)]
mod tests {
    use super::*;

    // Not through `escape`, whose errors need PHP.
    fn escaped(with: impl Fn(&mut Vec<u8>)) -> String {
        let mut out = Vec::new();
        with(&mut out);
        String::from_utf8(out).unwrap()
    }

    #[test]
    fn html_at_every_place() {
        for length in 0..100 {
            for at in 0..length {
                for c in 0..128u8 {
                    let mut text = vec![b'x'; length];
                    text[at] = c;
                    let expected: String = text
                        .iter()
                        .map(|&c| match c {
                            b'&' => "&amp;".into(),
                            b'<' => "&lt;".into(),
                            b'>' => "&gt;".into(),
                            b'"' => "&quot;".into(),
                            b'\'' => "&#039;".into(),
                            c => char::from(c).to_string(),
                        })
                        .collect();
                    assert_eq!(escaped(|out| html(&text, out)), expected);
                }
            }
        }
    }

    #[test]
    fn html_replaces_like_php() {
        for (text, expected) in [
            (&b"\xED\xA0\x80<"[..], "?&lt;"),
            (b"\xF4\x90\x80\x80<", "?&lt;"),
            (b"\xC3<", "?&lt;"),
            (b"\xE2\x82<", "?&lt;"),
            (b"\xF0\x9F<b", "?&lt;b"),
            (b"\xC3\xFF<", "?&lt;"),
            (b"\x80\xFF\xC0<", "???&lt;"),
            (b"\xE2\x82", "?"),
            (b"a\xC3", "a?"),
        ] {
            let found = escaped(|out| html(text, out));
            assert_eq!(found.replace('\u{FFFD}', "?"), expected, "{text:?}");
        }
    }

    #[test]
    fn other_strategies() {
        let text = "a<\n\0é€😀-:";
        assert_eq!(
            escaped(|out| js(text, out)),
            r"a\u003C\n\u0000\u00E9\u20AC\uD83D\uDE00\u002D\u003A"
        );
        assert_eq!(
            escaped(|out| css(text, out)),
            r"a\3C \A \0 \E9 \20AC \1F600 \2D \3A "
        );
        assert_eq!(
            escaped(|out| url(text.as_bytes(), out)),
            "a%3C%0A%00%C3%A9%E2%82%AC%F0%9F%98%80-%3A"
        );
        assert_eq!(
            escaped(|out| html_attr(text, &ATTR, out)),
            "a&lt;&#x0A;&#xFFFD;&#x00E9;&#x20AC;&#x1F600;-&#x3A;"
        );
        assert!(escaped(|out| html_attr(text, &ATTR_RELAXED, out)).ends_with("-:"));
    }
}
