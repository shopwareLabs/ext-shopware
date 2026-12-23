//! What separates tags from text. Programs can change it with the `Lexer`.

use crate::ast::Bytes;

#[derive(Debug, Clone, PartialEq, Eq)]
pub struct Delimiters {
    pub variable: [Bytes; 2],
    pub block: [Bytes; 2],
    pub comment: [Bytes; 2],
    pub interpolation: [Bytes; 2],
    /// Next to a delimiter, removes all space there.
    pub trim: Bytes,
    /// Next to a delimiter, removes space there, but no line breaks.
    pub line_trim: Bytes,
    /// What `line_trim` removes after a tag.
    pub line_chars: Bytes,
}

impl Default for Delimiters {
    fn default() -> Self {
        let pair = |open: &[u8], close: &[u8]| [open.to_vec(), close.to_vec()];
        Self {
            variable: pair(b"{{", b"}}"),
            block: pair(b"{%", b"%}"),
            comment: pair(b"{#", b"#}"),
            interpolation: pair(b"#{", b"}"),
            trim: b"-".to_vec(),
            line_trim: b"~".to_vec(),
            line_chars: b" \t\0\x0B".to_vec(),
        }
    }
}

#[derive(Debug, Clone, Copy, PartialEq, Eq)]
pub enum Trim {
    None,
    /// Only what is on the same line.
    Line,
    All,
}

#[derive(Debug, Clone, Copy, PartialEq, Eq)]
pub enum Opener {
    Variable,
    Block,
    Comment,
    Documentation,
}

/// The start of a tag.
pub struct Open {
    pub at: usize,
    pub opener: Opener,
    pub trim: Trim,
    /// Where the content starts.
    pub end: usize,
}

impl Delimiters {
    /// Finds the next tag.
    pub fn open(&self, src: &[u8], from: usize) -> Option<Open> {
        let firsts = [
            self.variable[0].first(),
            self.block[0].first(),
            self.comment[0].first(),
        ];
        let mut at = from;
        loop {
            at += src
                .get(at..)?
                .iter()
                .position(|c| firsts.contains(&Some(c)))?;
            if let Some((opener, size)) = self.opener(&src[at..]) {
                let (trim, end) = self.mark(src, at + size);
                return Some(Open {
                    at,
                    opener,
                    trim,
                    end,
                });
            }
            at += 1;
        }
    }

    fn opener(&self, rest: &[u8]) -> Option<(Opener, usize)> {
        if rest.starts_with(&self.variable[0]) {
            return Some((Opener::Variable, self.variable[0].len()));
        }
        if rest.starts_with(&self.block[0]) {
            return Some((Opener::Block, self.block[0].len()));
        }
        let content = rest.strip_prefix(self.comment[0].as_slice())?;
        let size = self.comment[0].len();
        // `{##}` is an empty comment and not the start of a documentation.
        let is_empty =
            || self.comment[1].starts_with(b"#") && content.starts_with(&self.comment[1]);
        Some(match content.first() {
            Some(b'#') if !is_empty() => (Opener::Documentation, size + 1),
            _ => (Opener::Comment, size),
        })
    }

    /// The trim marker at a position, and what is after it.
    pub fn mark(&self, src: &[u8], at: usize) -> (Trim, usize) {
        let rest = &src[at..];
        if rest.starts_with(&self.trim) {
            (Trim::All, at + self.trim.len())
        } else if rest.starts_with(&self.line_trim) {
            (Trim::Line, at + self.line_trim.len())
        } else {
            (Trim::None, at)
        }
    }

    /// Matches a closing delimiter with or without a marker, and gives its end.
    pub fn close(&self, src: &[u8], at: usize, close: &[u8]) -> Option<(Trim, usize)> {
        let (trim, after) = self.mark(src, at);
        [(trim, after), (Trim::None, at)]
            .into_iter()
            .find(|(_, at)| src[*at..].starts_with(close))
            .map(|(trim, at)| (trim, at + close.len()))
    }

    /// Finds the end of a comment.
    pub fn end_of_comment(
        &self,
        src: &[u8],
        from: usize,
        is_documentation: bool,
    ) -> Option<(Trim, usize)> {
        let close = &self.comment[1];
        let symmetric = [b"#", close.as_slice()].concat();
        (from..src.len()).find_map(|at| {
            let (trim, after) = self.mark(src, at);
            if is_documentation && trim != Trim::None && src[after..].starts_with(&symmetric) {
                return Some((trim, after + symmetric.len()));
            }
            self.close(src, at, close)
        })
    }
}
