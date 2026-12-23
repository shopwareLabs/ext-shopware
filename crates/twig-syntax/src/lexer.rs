//! Splits a template into tokens and applies whitespace control.

use std::borrow::Cow;

use crate::delimiters::{Delimiters, Opener, Trim};

#[derive(Debug, Clone, Copy, PartialEq, Eq)]
pub enum Kind {
    Text,
    Name,
    Str,
    Number,
    /// An operator, also `(`, `[`, `.` and `|`.
    Op,
    /// `{`, `}`, `]`, `)`, `:` and `,`.
    Punct,
    Eof,
    VarBegin,
    VarEnd,
    BlockBegin,
    BlockEnd,
    InterpBegin,
    InterpEnd,
}

impl Kind {
    /// The name in an error message.
    pub fn name(self) -> &'static str {
        match self {
            Self::Text => "text",
            Self::Name => "name",
            Self::Str => "string",
            Self::Number => "number",
            Self::Op => "operator",
            Self::Punct => "punctuation",
            Self::Eof => "end of template",
            Self::VarBegin => "begin of print statement",
            Self::VarEnd => "end of print statement",
            Self::BlockBegin => "begin of statement block",
            Self::BlockEnd => "end of statement block",
            Self::InterpBegin => "begin of string interpolation",
            Self::InterpEnd => "end of string interpolation",
        }
    }
}

#[derive(Debug, Clone, PartialEq, Eq)]
pub struct Token<'a> {
    pub kind: Kind,
    pub text: Cow<'a, [u8]>,
    pub line: u32,
    /// Where it starts in the source, in bytes.
    pub offset: usize,
}

/// Why no token could be read.
#[derive(Debug, Clone, PartialEq, Eq)]
pub struct LexError {
    pub message: String,
    pub line: u32,
    pub offset: Option<usize>,
}

/// A character that need not be escaped in a string.
#[derive(Debug, Clone, PartialEq, Eq)]
pub struct Escaped {
    pub character: u8,
    pub position: usize,
    pub line: u32,
}

type Result<T> = std::result::Result<T, LexError>;

/// Adds the needless escapes to `escaped`, also if there is an error.
pub fn tokenize<'a>(
    src: &'a [u8],
    delimiters: &'a Delimiters,
    escaped: &mut Vec<Escaped>,
) -> Result<Vec<Token<'a>>> {
    let mut lexer = Lexer {
        src,
        delimiters,
        searched: 0,
        at: 0,
        line: 1,
        out: Vec::with_capacity(src.len() / 8 + 8),
        brackets: Vec::new(),
        state: State::Data,
        states: Vec::new(),
        tag_line: 1,
        escaped: Vec::new(),
    };
    let result = lexer.run();
    escaped.append(&mut lexer.escaped);
    result.map(|()| lexer.out)
}

#[derive(Clone, Copy, PartialEq, Eq)]
enum State {
    Data,
    Block,
    Variable,
    Str,
    Interp,
}

const WORD_OPS: [&str; 16] = [
    "starts with",
    "ends with",
    "has every",
    "has some",
    "not in",
    "is not",
    "b-xor",
    "b-and",
    "b-or",
    "matches",
    "and",
    "xor",
    "not",
    "or",
    "in",
    "is",
];

/// Longer operators come before their prefixes.
const SYMBOL_OPS: [&str; 31] = [
    "...", "<=>", "===", "!==", "||", "&&", "??", "?:", "**", "//", "..", "=>", ">=", "<=", "==",
    "!=", "?.", ".", "|", "+", "-", "~", "*", "/", "%", ">", "<", "=", "?", "(", "[",
];

/// Marks `#{` among the open brackets.
const INTERPOLATION: u8 = b'#';

struct Lexer<'a> {
    src: &'a [u8],
    delimiters: &'a Delimiters,
    /// Up to where the search for tags has come.
    searched: usize,
    at: usize,
    line: u32,
    out: Vec<Token<'a>>,
    /// What is open, and on which line.
    brackets: Vec<(u8, u32)>,
    state: State,
    states: Vec<State>,
    /// The line of the tag or print statement that is open.
    tag_line: u32,
    escaped: Vec<Escaped>,
}

impl<'a> Lexer<'a> {
    fn run(&mut self) -> Result<()> {
        while self.at < self.src.len() {
            match self.state {
                State::Data => self.data()?,
                State::Block | State::Variable => self.delimited()?,
                State::Str => self.string_part()?,
                State::Interp => self.interpolation()?,
            }
        }
        // The parser reports a tag that is not closed.
        if let Some(open) = self.brackets.pop() {
            return fail_unclosed(open);
        }
        self.push(Kind::Eof, &b""[..], self.line);
        Ok(())
    }

    fn fail<T>(&self, message: impl Into<String>, line: u32) -> Result<T> {
        Err(LexError {
            message: message.into(),
            line,
            offset: None,
        })
    }

    fn fail_here<T>(&self, message: String) -> Result<T> {
        Err(LexError {
            message,
            line: self.line,
            offset: Some(self.at),
        })
    }

    fn fail_character<T>(&self) -> Result<T> {
        let character = self.src.get(self.at..=self.at).unwrap_or_default();
        self.fail_here(format!(
            "Unexpected character \"{}\".",
            super::show(character)
        ))
    }

    fn rest(&self) -> &'a [u8] {
        &self.src[self.at..]
    }

    fn peek(&self) -> Option<u8> {
        self.src.get(self.at).copied()
    }

    /// Adds a token that starts here.
    fn push(&mut self, kind: Kind, text: impl Into<Cow<'a, [u8]>>, line: u32) {
        self.push_from(self.at, kind, text, line);
    }

    fn push_from(&mut self, offset: usize, kind: Kind, text: impl Into<Cow<'a, [u8]>>, line: u32) {
        self.out.push(Token {
            kind,
            text: text.into(),
            line,
            offset,
        });
    }

    fn push_text(&mut self, text: &'a [u8], line: u32) {
        if !text.is_empty() {
            self.push(Kind::Text, text, line);
        }
    }

    fn move_to(&mut self, end: usize) {
        self.line += newlines(&self.src[self.at..end]);
        self.at = end;
    }

    /// The text of a string without its escapes.
    fn unescaped(&mut self, raw: &'a [u8], quote: u8) -> Cow<'a, [u8]> {
        let line = self.line;
        let escaped = &mut self.escaped;
        unescape(raw, quote, &mut |character, position| {
            escaped.push(Escaped {
                character,
                position,
                line,
            });
        })
    }

    fn skip_while(&mut self, test: fn(u8) -> bool) {
        let n = self.rest().iter().take_while(|&&c| test(c)).count();
        self.move_to(self.at + n);
    }

    fn enter(&mut self, state: State) {
        self.states.push(self.state);
        self.state = state;
    }

    fn leave(&mut self) {
        self.state = self.states.pop().unwrap_or(State::Data);
    }

    fn data(&mut self) -> Result<()> {
        let start = self.at;
        // Twig finds the starts of all tags first, also those within a tag.
        let open = loop {
            let open = self.delimiters.open(self.src, self.searched);
            self.searched = open.as_ref().map_or(self.src.len(), |open| open.end);
            if open.as_ref().is_none_or(|open| open.at >= start) {
                break open;
            }
        };
        let Some(open) = open else {
            self.push_text(&self.src[start..], self.line);
            self.move_to(self.src.len());
            return Ok(());
        };
        self.push_text(trim_end(&self.src[start..open.at], open.trim), self.line);
        self.move_to(open.at);
        if open.opener == Opener::Block {
            if let Some((trim, end)) = self.verbatim_tag(open.end, b"verbatim") {
                self.move_to(end);
                return self.verbatim(trim);
            }
            if let Some((end, line)) = self.line_tag(open.end) {
                self.move_to(end);
                self.line = line;
                return Ok(());
            }
        }
        let (kind, state) = match open.opener {
            Opener::Variable => (Kind::VarBegin, State::Variable),
            Opener::Block => (Kind::BlockBegin, State::Block),
            Opener::Comment | Opener::Documentation => {
                self.move_to(open.end);
                return self.comment(open.opener == Opener::Documentation);
            }
        };
        self.push(kind, &b""[..], self.line);
        self.move_to(open.end);
        self.enter(state);
        self.tag_line = self.line;
        Ok(())
    }

    /// Matches `line 5 %}` after a tag opener. Gives the end and the number.
    fn line_tag(&self, at: usize) -> Option<(usize, u32)> {
        let at = skip_space(self.src, at);
        let rest = self.src[at..].strip_prefix(b"line")?;
        let digits = skip_space(rest, 0);
        let count = rest[digits..]
            .iter()
            .take_while(|c| c.is_ascii_digit())
            .count();
        if digits == 0 || count == 0 {
            return None;
        }
        let number = str::from_utf8(&rest[digits..digits + count]).ok()?;
        let end = skip_space(rest, digits + count);
        let close = &self.delimiters.block[1];
        rest[end..].starts_with(close).then_some(())?;
        Some((at + 4 + end + close.len(), number.parse().ok()?))
    }

    /// Matches `verbatim %}` or `endverbatim -%}` after a tag opener.
    /// Gives the trim marker and the end of the tag.
    fn verbatim_tag(&self, at: usize, word: &[u8]) -> Option<(Trim, usize)> {
        let at = skip_space(self.src, at);
        self.src[at..].strip_prefix(word)?;
        let at = skip_space(self.src, at + word.len());
        self.delimiters
            .close(self.src, at, &self.delimiters.block[1])
    }

    fn verbatim(&mut self, trim: Trim) -> Result<()> {
        self.trim_right(trim, false);
        let start = self.at;
        for open in start..self.src.len() {
            let tag = &self.delimiters.block[0];
            if !self.src[open..].starts_with(tag) {
                continue;
            }
            let (left, after) = self.delimiters.mark(self.src, open + tag.len());
            if let Some((right, end)) = self.verbatim_tag(after, b"endverbatim") {
                let text = trim_end(&self.src[start..open], left);
                self.move_to(end);
                if !text.is_empty() {
                    self.push_from(start, Kind::Text, text, self.line);
                }
                self.trim_right(right, false);
                return Ok(());
            }
        }
        self.fail(
            "Unexpected end of file: Unclosed \"verbatim\" block.",
            self.line,
        )
    }

    fn comment(&mut self, is_documentation: bool) -> Result<()> {
        let end = self
            .delimiters
            .end_of_comment(self.src, self.at, is_documentation);
        let Some((trim, end)) = end else {
            return self.fail("Unclosed comment.", self.line);
        };
        self.move_to(end);
        self.trim_right(trim, true);
        Ok(())
    }

    fn delimited(&mut self) -> Result<()> {
        let start = self.at;
        self.skip_while(is_space);
        let block = self.state == State::Block;
        if self.at == self.src.len() && self.at > start {
            let what = if block { "block" } else { "variable" };
            return self.fail(format!("Unclosed \"{what}\"."), self.tag_line);
        }
        if self.brackets.is_empty() {
            let close = match block {
                true => &self.delimiters.block[1],
                false => &self.delimiters.variable[1],
            };
            if let Some((trim, end)) = self.delimiters.close(self.src, self.at, close) {
                let kind = if block { Kind::BlockEnd } else { Kind::VarEnd };
                self.push(kind, &b""[..], self.line);
                self.move_to(end);
                self.leave();
                self.trim_right(trim, block);
                return Ok(());
            }
        }
        self.expression()
    }

    fn trim_right(&mut self, trim: Trim, eat_newline: bool) {
        match trim {
            Trim::All => self.skip_while(is_space),
            Trim::Line => {
                let chars = &self.delimiters.line_chars;
                let n = self.rest().iter().take_while(|c| chars.contains(c)).count();
                self.move_to(self.at + n);
            }
            Trim::None if eat_newline => {
                let n = match self.rest() {
                    [b'\r', b'\n', ..] => 2,
                    [b'\r' | b'\n', ..] => 1,
                    _ => 0,
                };
                self.move_to(self.at + n);
            }
            Trim::None => {}
        }
    }

    fn interpolation(&mut self) -> Result<()> {
        let start = self.at;
        self.skip_while(is_space);
        let is_open = self.brackets.last().is_some_and(|b| b.0 == INTERPOLATION);
        // A mapping inside the interpolation closes its own brace first.
        let close = &self.delimiters.interpolation[1];
        if is_open && self.rest().starts_with(close) {
            self.brackets.pop();
            self.push(Kind::InterpEnd, &b""[..], self.line);
            self.move_to(self.at + close.len());
            self.leave();
            return Ok(());
        }
        if self.at == self.src.len() && self.at > start {
            return self.fail("Unclosed \"variable\".", self.tag_line);
        }
        self.expression()
    }

    fn string_part(&mut self) -> Result<()> {
        let opener = &self.delimiters.interpolation[0];
        if self.rest().starts_with(opener) {
            self.brackets.push((INTERPOLATION, self.line));
            self.push(Kind::InterpBegin, &b""[..], self.line);
            self.move_to(self.at + opener.len());
            self.skip_while(is_space);
            self.enter(State::Interp);
            return Ok(());
        }
        let start = self.at;
        let mut at = start;
        while at < self.src.len() && self.src[at] != b'"' && !self.src[at..].starts_with(b"#{") {
            at += match self.src[at] {
                b'\\' if at + 1 < self.src.len() => 2,
                b'\\' => break,
                _ => 1,
            };
        }
        if at > start {
            let text = self.unescaped(&self.src[start..at], b'"');
            self.push(Kind::Str, text, self.line);
            self.move_to(at);
            return Ok(());
        }
        if self.peek() == Some(b'"') {
            self.brackets.pop();
            self.move_to(self.at + 1);
            self.leave();
            return Ok(());
        }
        self.fail_character()
    }

    fn expression(&mut self) -> Result<()> {
        let Some(c) = self.peek() else {
            return Ok(());
        };
        if c == b'#' {
            self.skip_while(|c| c != b'\n' && c != b'\r');
            return Ok(());
        }
        if self.word_op()
            || self.symbol_op()
            || self.name()
            || self.number()
            || self.punctuation()?
            || self.quoted()
        {
            return Ok(());
        }
        self.fail_character()
    }

    fn word_op(&mut self) -> bool {
        // After `.` or `|` it is the name of an attribute or filter.
        let (before, last) = match &self.src[..self.at] {
            [.., before, last] => (*before, *last),
            _ => return false,
        };
        if matches!(before, b'.' | b'|') && is_space(last)
            || matches!(last, b'.' | b'|') && before != b'\n'
        {
            return false;
        }
        for word in WORD_OPS {
            if let Some(end) = self.match_word(word.as_bytes()) {
                self.push(Kind::Op, word.as_bytes(), self.line);
                self.move_to(end);
                return true;
            }
        }
        false
    }

    fn match_word(&self, word: &[u8]) -> Option<usize> {
        let mut at = self.at;
        for &w in word {
            if w == b' ' {
                let next = skip_space(self.src, at);
                if next == at {
                    return None;
                }
                at = next;
            } else if self.src.get(at) == Some(&w) {
                at += 1;
            } else {
                return None;
            }
        }
        let after = self.src.get(at).copied()?;
        (is_space(after) || matches!(after, b'(' | b')' | b'[' | b'{')).then_some(at)
    }

    fn symbol_op(&mut self) -> bool {
        let rest = self.rest();
        // `?:` may have space in it.
        if let Some(after) = rest.strip_prefix(b"?") {
            let colon = skip_space(after, 0);
            if colon > 0 && after.get(colon) == Some(&b':') {
                self.push(Kind::Op, &b"?:"[..], self.line);
                self.move_to(self.at + colon + 2);
                return true;
            }
        }
        let Some(op) = SYMBOL_OPS.iter().find(|op| rest.starts_with(op.as_bytes())) else {
            return false;
        };
        let op = op.as_bytes();
        if matches!(op, b"(" | b"[") {
            self.brackets.push((op[0], self.line));
        }
        self.push(Kind::Op, op, self.line);
        self.at += op.len();
        true
    }

    fn punctuation(&mut self) -> Result<bool> {
        let Some(c @ (b'{' | b'}' | b')' | b']' | b':' | b',')) = self.peek() else {
            return Ok(false);
        };
        if c == b'{' {
            self.brackets.push((c, self.line));
        }
        if matches!(c, b'}' | b')' | b']') {
            let Some(open) = self.brackets.pop() else {
                return self.fail_here(format!("Unexpected \"{}\".", char::from(c)));
            };
            let is_pair = matches!((open.0, c), (b'{', b'}') | (b'(', b')') | (b'[', b']'));
            if !is_pair {
                return fail_unclosed(open);
            }
        }
        self.push(Kind::Punct, &self.src[self.at..=self.at], self.line);
        self.at += 1;
        Ok(true)
    }

    fn name(&mut self) -> bool {
        if !self.peek().is_some_and(is_ident_start) {
            return false;
        }
        let rest = self.rest();
        let n = rest.iter().take_while(|&&c| is_ident(c)).count();
        self.push(Kind::Name, &rest[..n], self.line);
        self.at += n;
        true
    }

    fn number(&mut self) -> bool {
        let digit_at = |at: usize| self.src.get(at).is_some_and(u8::is_ascii_digit);
        // An underscore must be between two digits.
        let digits = |mut at: usize| {
            while digit_at(at) || self.src.get(at) == Some(&b'_') && digit_at(at + 1) {
                at += 1;
            }
            at
        };
        if !digit_at(self.at) {
            return false;
        }
        let mut end = digits(self.at);
        if self.src.get(end) == Some(&b'.') && digit_at(end + 1) {
            end = digits(end + 1);
        }
        if matches!(self.src.get(end), Some(b'e' | b'E')) {
            let mut exp = end + 1;
            if matches!(self.src.get(exp), Some(b'+' | b'-')) {
                exp += 1;
            }
            if digit_at(exp) {
                end = digits(exp);
            }
        }
        let raw = &self.src[self.at..end];
        let text: Cow<'a, [u8]> = if raw.contains(&b'_') {
            raw.iter()
                .copied()
                .filter(|&c| c != b'_')
                .collect::<Vec<_>>()
                .into()
        } else {
            raw.into()
        };
        self.push(Kind::Number, text, self.line);
        self.at = end;
        true
    }

    fn quoted(&mut self) -> bool {
        match self.peek() {
            Some(b'"') => {
                // Only a string with a `#` can have an interpolation.
                let start = self.at + 1;
                let mut at = start;
                while at < self.src.len() && !matches!(self.src[at], b'"' | b'#') {
                    at += if self.src[at] == b'\\' { 2 } else { 1 };
                }
                if self.src.get(at) == Some(&b'"') {
                    let text = self.unescaped(&self.src[start..at], b'"');
                    self.push(Kind::Str, text, self.line);
                    self.move_to(at + 1);
                    return true;
                }
                self.brackets.push((b'"', self.line));
                self.at += 1;
                self.enter(State::Str);
                true
            }
            Some(b'\'') => {
                let start = self.at + 1;
                let mut at = start;
                while at < self.src.len() && self.src[at] != b'\'' {
                    at += if self.src[at] == b'\\' { 2 } else { 1 };
                }
                if at >= self.src.len() {
                    return false;
                }
                let text = self.unescaped(&self.src[start..at], b'\'');
                self.push(Kind::Str, text, self.line);
                self.move_to(at + 1);
                true
            }
            _ => false,
        }
    }
}

fn fail_unclosed<T>((bracket, line): (u8, u32)) -> Result<T> {
    let bracket = match bracket {
        INTERPOLATION => "#{".to_owned(),
        bracket => char::from(bracket).to_string(),
    };
    Err(LexError {
        message: format!("Unclosed \"{bracket}\"."),
        line,
        offset: None,
    })
}

/// Counts `\r\n` and `\r` as one line end, too.
fn newlines(text: &[u8]) -> u32 {
    let ends = text.iter().enumerate();
    let count = ends
        .filter(|&(i, &c)| c == b'\n' && (i == 0 || text[i - 1] != b'\r') || c == b'\r')
        .count();
    u32::try_from(count).unwrap_or(u32::MAX)
}

/// `\r\n` and `\r` become `\n`.
pub fn normalize_newlines(text: Cow<'_, [u8]>) -> Cow<'_, [u8]> {
    if !text.contains(&b'\r') {
        return text;
    }
    let mut out = Vec::with_capacity(text.len());
    for (i, &c) in text.iter().enumerate() {
        match c {
            b'\r' => out.push(b'\n'),
            b'\n' if i > 0 && text[i - 1] == b'\r' => {}
            c => out.push(c),
        }
    }
    out.into()
}

/// The column of a position, counted from 1 as Twig does.
pub fn column(src: &[u8], offset: usize) -> u32 {
    let before = normalize_newlines(src[..offset.min(src.len())].into());
    let line = before.rsplit(|&c| c == b'\n').next().unwrap_or_default();
    u32::try_from(line.len() + 1).unwrap_or(u32::MAX)
}

fn trim_end(text: &[u8], trim: Trim) -> &[u8] {
    let test = match trim {
        Trim::All => is_ws,
        Trim::Line => is_blank,
        Trim::None => return text,
    };
    let keep = text.iter().rposition(|&c| !test(c)).map_or(0, |n| n + 1);
    &text[..keep]
}

fn skip_space(src: &[u8], at: usize) -> usize {
    at + src[at..].iter().take_while(|&&c| is_space(c)).count()
}

/// `\s` in a regular expression.
fn is_space(c: u8) -> bool {
    matches!(c, b' ' | b'\t'..=b'\r')
}

/// What `rtrim` removes.
fn is_ws(c: u8) -> bool {
    is_blank(c) || matches!(c, b'\n' | b'\r')
}

fn is_blank(c: u8) -> bool {
    matches!(c, b' ' | b'\t' | 0 | 0x0B)
}

fn is_ident_start(c: u8) -> bool {
    c.is_ascii_alphabetic() || c == b'_' || c >= 0x7F
}

fn is_ident(c: u8) -> bool {
    is_ident_start(c) || c.is_ascii_digit()
}

/// PHP's `stripcslashes`, plus `\#{` for a literal interpolation opener. Tells
/// `needless` about characters that need no escape, and their positions.
fn unescape<'a>(raw: &'a [u8], quote: u8, needless: &mut dyn FnMut(u8, usize)) -> Cow<'a, [u8]> {
    let raw = normalize_newlines(raw.into());
    if !raw.contains(&b'\\') {
        return raw;
    }
    let mut out = Vec::with_capacity(raw.len());
    let mut at = 0;
    while at < raw.len() {
        let c = raw[at];
        at += 1;
        if c != b'\\' {
            out.push(c);
            continue;
        }
        let Some(&c) = raw.get(at) else {
            out.push(b'\\');
            break;
        };
        at += 1;
        let digits = |radix: u32, max: usize, from: usize| {
            raw[from..]
                .iter()
                .take(max)
                .map_while(|&c| char::from(c).to_digit(radix))
                .fold((0u32, 0usize), |(v, n), d| (v * radix + d, n + 1))
        };
        match c {
            b'n' => out.push(b'\n'),
            b'r' => out.push(b'\r'),
            b't' => out.push(b'\t'),
            b'f' => out.push(0x0C),
            b'v' => out.push(0x0B),
            b'\\' => out.push(c),
            b'#' if raw.get(at) == Some(&b'{') => {
                out.extend_from_slice(b"#{");
                at += 1;
            }
            b'x' if raw.get(at).is_some_and(u8::is_ascii_hexdigit) => {
                let (value, n) = digits(16, 2, at);
                out.push(value as u8);
                at += n;
            }
            b'0'..=b'7' => {
                let (value, n) = digits(8, 3, at - 1);
                out.push(value as u8);
                at += n - 1;
            }
            c => {
                if c != quote {
                    needless(c, at);
                }
                out.push(c);
            }
        }
    }
    out.into()
}

#[cfg(test)]
mod tests {
    use super::*;

    fn delimiters() -> &'static Delimiters {
        static DEFAULT: std::sync::OnceLock<Delimiters> = std::sync::OnceLock::new();
        DEFAULT.get_or_init(Delimiters::default)
    }

    fn dump(src: &str) -> Vec<(Kind, String)> {
        tokenize(src.as_bytes(), delimiters(), &mut Vec::new())
            .expect("valid template")
            .into_iter()
            .map(|t| (t.kind, String::from_utf8_lossy(&t.text).into_owned()))
            .collect()
    }

    #[test]
    fn trims_around_tags() {
        let texts = |src| -> Vec<String> {
            dump(src)
                .into_iter()
                .filter(|t| t.0 == Kind::Text)
                .map(|t| t.1)
                .collect()
        };
        assert_eq!(texts("a \n{{- b -}}\n c"), ["a", "c"]);
        assert_eq!(texts("a \n {{~ b ~}} \n c"), ["a \n", "\n c"]);
        assert_eq!(texts("a{% if b %}\nc"), ["a", "c"]);
        assert_eq!(texts("a{{ b }}\nc"), ["a", "\nc"]);
        assert_eq!(texts("a{# x #}\nc"), ["a", "c"]);
    }

    #[test]
    fn verbatim_keeps_delimiters() {
        assert_eq!(
            dump("{% verbatim %}{{ a }}{% b %}{% endverbatim %}")[0],
            (Kind::Text, "{{ a }}{% b %}".into())
        );
    }

    #[test]
    fn interpolation_may_hold_a_mapping() {
        let kinds: Vec<_> = dump(r##"{{ "a#{ {b: 1}.b }c" }}"##)
            .into_iter()
            .map(|t| t.0)
            .collect();
        assert_eq!(kinds.iter().filter(|&&k| k == Kind::InterpEnd).count(), 1);
        assert_eq!(kinds[kinds.len() - 3], Kind::Str);
    }

    #[test]
    fn operators_need_word_boundaries() {
        assert_eq!(dump("{{ inner }}")[1], (Kind::Name, "inner".into()));
        assert_eq!(dump("{{ a.in }}")[3], (Kind::Name, "in".into()));
        assert_eq!(dump("{{ a not   in b }}")[2], (Kind::Op, "not in".into()));
    }

    #[test]
    fn unescapes_like_stripcslashes() {
        let mut needless = Vec::new();
        let text = unescape(br"a\n\x41\101\q\#{", b'"', &mut |c, at| {
            needless.push((c, at))
        });
        assert_eq!(&*text, b"a\nAAq#{");
        assert_eq!(needless, [(b'q', 13)]);
    }

    #[test]
    fn reports_the_line_of_an_unclosed_tag() {
        let error = |src: &[u8]| {
            let error = tokenize(src, delimiters(), &mut Vec::new()).expect_err("an error");
            (error.message, error.line, error.offset)
        };
        assert_eq!(
            error(b"a\n{{ b "),
            ("Unclosed \"variable\".".into(), 2, None)
        );
        assert_eq!(
            error(b"{{ 'a"),
            ("Unexpected character \"'\".".into(), 1, Some(3))
        );
        assert_eq!(error(b"{{ (\na] }}"), ("Unclosed \"(\".".into(), 1, None));
    }

    #[test]
    fn underscores_are_between_digits() {
        assert_eq!(dump("{{ 1_2 }}")[1], (Kind::Number, "12".into()));
        assert_eq!(dump("{{ 1__2 }}")[2], (Kind::Name, "__2".into()));
    }

    #[test]
    fn a_tag_can_set_the_line() {
        let tokens =
            tokenize(b"{% line 7 %}\n{{ a }}", delimiters(), &mut Vec::new()).expect("valid");
        assert_eq!(tokens[2].line, 8);
    }
}
