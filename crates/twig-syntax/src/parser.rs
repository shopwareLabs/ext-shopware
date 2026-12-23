//! Builds the syntax tree from tokens, with the messages of Twig.

use std::borrow::Cow;
use std::collections::HashMap;

use crate::ast::*;
use crate::check::check;
use crate::delimiters::Delimiters;
use crate::lexer::{Kind, Token, column, normalize_newlines, tokenize};
use crate::{Deprecation, SyntaxError, show, suggestions};

#[derive(Debug, Clone, Copy, PartialEq, Eq)]
pub enum CallableKind {
    Filter,
    Function,
    Test,
}

impl CallableKind {
    pub fn name(self) -> &'static str {
        match self {
            Self::Filter => "filter",
            Self::Function => "function",
            Self::Test => "test",
        }
    }
}

/// What the parser needs to know about a filter, function or test.
#[derive(Debug, Clone, Copy, Default)]
pub struct Callable {
    /// Of a test, which then needs no parentheses.
    pub one_mandatory_argument: bool,
    pub is_deprecated: bool,
}

pub trait Callables {
    fn find(&self, kind: CallableKind, name: &[u8]) -> Option<Callable>;
    /// What `guard` asks. A callback that finds nothing may fail.
    fn exists(&self, kind: CallableKind, name: &[u8]) -> bool {
        self.find(kind, name).is_some()
    }
    /// All names, to suggest one that is close to an unknown name.
    fn names(&self, kind: CallableKind) -> Vec<Bytes>;
    /// What is wrong with a pattern for `matches` that the template contains.
    fn check_pattern(&self, _pattern: &Expr) -> std::result::Result<(), String> {
        Ok(())
    }
}

/// What the parser needs to know about its host.
pub struct Options<'a> {
    pub name: &'a [u8],
    /// Active scopes for `sw_extends`.
    pub scopes: &'a [Bytes],
    pub callables: &'a dyn Callables,
    pub delimiters: &'a Delimiters,
}

/// Expressions and tags may nest this deep. Rendering recurses over the tree,
/// so an unbounded depth would overflow the native stack.
const MAX_DEPTH: u32 = 256;

/// In the order in which Twig looks for one that is close to an unknown tag.
const TAGS: [&str; 36] = [
    "apply",
    "for",
    "if",
    "extends",
    "include",
    "block",
    "use",
    "macro",
    "import",
    "from",
    "set",
    "types",
    "flush",
    "do",
    "embed",
    "with",
    "deprecated",
    "guard",
    "autoescape",
    "sandbox",
    "return",
    "break",
    "sw_extends",
    "sw_include",
    "sw_icon",
    "sw_thumbnails",
    "sw_use",
    "sw_embed",
    "sw_import",
    "sw_from",
    "sw_macro_function",
    "sw_silent_feature_call",
    "foreach",
    "continue",
    "trans",
    "trans_default_domain",
];

type Result<T> = std::result::Result<T, SyntaxError>;

/// Adds to `deprecations` also if there is an error.
pub fn parse(
    source: &[u8],
    options: &Options<'_>,
    deprecations: &mut Vec<Deprecation>,
) -> Result<Template> {
    let mut escaped = Vec::new();
    let tokens = tokenize(source, options.delimiters, &mut escaped);
    for needless in escaped {
        deprecations.push(Deprecation::Message(format!(
            "Since twig/twig 3.12: Character \"{}\" should not be escaped; the \"\\\" character is ignored in Twig 3 but will not be in Twig 4. Please remove the extra \"\\\" character at position {} in \"{}\" at line {}.",
            show(&[needless.character]),
            needless.position,
            show(options.name),
            needless.line,
        )));
    }
    let tokens = tokens.map_err(|error| SyntaxError {
        message: error.message,
        template: show(options.name).into_owned(),
        line: error.line,
        column: error.offset.map(|offset| column(source, offset)),
    })?;
    let mut parser = Parser {
        source,
        tokens,
        at: 0,
        options,
        depth: 0,
        unit: Unit::default(),
        autoescape: Vec::new(),
        embeds: 0,
        ignore_unknown: false,
        sign_takes_power: false,
        imports: 0,
        deprecations,
    };
    let body = parser.subparse(None, false)?;
    parser.finish(body, false)
}

/// The template or embedded template that is being read.
#[derive(Default)]
struct Unit {
    template: Template,
    block_lines: HashMap<Bytes, u32>,
    macro_lines: HashMap<Bytes, u32>,
    /// The names of the open blocks.
    open_blocks: Vec<Bytes>,
    main: Imports,
    /// Of the open blocks and macros, the innermost last.
    local: Vec<Imports>,
    /// How many loops `break` can leave.
    loops: u32,
}

/// What `import` and `from` made known.
#[derive(Default, Clone)]
struct Imports {
    aliases: Vec<Bytes>,
    /// The variable, the name of the macro and the line, by the name to call.
    functions: HashMap<Bytes, (Bytes, Bytes, u32)>,
}

struct Parser<'a> {
    source: &'a [u8],
    tokens: Vec<Token<'a>>,
    at: usize,
    options: &'a Options<'a>,
    depth: u32,
    unit: Unit,
    /// The strategies of the `autoescape` tags that are open.
    autoescape: Vec<Option<Strategy>>,
    /// How many embedded templates have ended.
    embeds: u32,
    /// Set in the branch of `guard` that does not apply.
    ignore_unknown: bool,
    /// Whether a sign that follows another sign may take a `**`.
    sign_takes_power: bool,
    /// Counts the `from` tags, whose variables have no name.
    imports: usize,
    deprecations: &'a mut Vec<Deprecation>,
}

/// What made an expression. Some operators will get another precedence, and
/// then an expression without parentheses can change its meaning.
#[derive(Debug, Clone, Copy, PartialEq, Eq)]
enum By {
    Coalesce,
    Concat,
    Filter,
    /// `*`, `/`, `//` and `%`.
    Mul,
    Not,
    /// `is not`
    IsNot,
    /// Parameters in parentheses, before `=>`.
    Params,
    Other,
}

struct Parsed {
    expr: Expr,
    line: u32,
    by: By,
}

impl Parsed {
    fn new(expr: Expr, line: u32) -> Self {
        Self {
            expr,
            line,
            by: By::Other,
        }
    }
}

#[derive(Clone, Copy)]
enum Infix {
    Binary(BinaryOp),
    Concat,
    Ternary,
    Elvis,
    Coalesce,
    Arrow,
    Assign,
    Filter,
    Dot { null_safe: bool },
    Subscript,
    Call,
    Test { negated: bool },
}

/// Operator, precedence and whether it groups to the right.
fn infix(op: &[u8]) -> Option<(Infix, u32, bool)> {
    use BinaryOp as B;
    let left = |kind, precedence| Some((kind, precedence, false));
    let right = |kind, precedence| Some((kind, precedence, true));
    let binary = |op, precedence| Some((Infix::Binary(op), precedence, false));
    match op {
        b"|" => left(Infix::Filter, 512),
        b"." => left(Infix::Dot { null_safe: false }, 512),
        b"?." => left(Infix::Dot { null_safe: true }, 512),
        b"[" => left(Infix::Subscript, 512),
        b"(" => left(Infix::Call, 512),
        b"??" => right(Infix::Coalesce, 300),
        b"=>" => left(Infix::Arrow, 250),
        b"**" => right(Infix::Binary(B::Pow), 200),
        b"is" => left(Infix::Test { negated: false }, 100),
        b"is not" => left(Infix::Test { negated: true }, 100),
        b"*" => binary(B::Mul, 60),
        b"/" => binary(B::Div, 60),
        b"//" => binary(B::FloorDiv, 60),
        b"%" => binary(B::Mod, 60),
        b"~" => left(Infix::Concat, 40),
        b"+" => binary(B::Add, 30),
        b"-" => binary(B::Sub, 30),
        b".." => binary(B::Range, 25),
        b"==" => binary(B::Eq, 20),
        b"!=" => binary(B::Ne, 20),
        b"<" => binary(B::Lt, 20),
        b">" => binary(B::Gt, 20),
        b"<=" => binary(B::Le, 20),
        b">=" => binary(B::Ge, 20),
        b"<=>" => binary(B::Spaceship, 20),
        b"===" => binary(B::Same, 20),
        b"!==" => binary(B::NotSame, 20),
        b"in" => binary(B::In, 20),
        b"not in" => binary(B::NotIn, 20),
        b"matches" => binary(B::Matches, 20),
        b"starts with" => binary(B::StartsWith, 20),
        b"ends with" => binary(B::EndsWith, 20),
        b"has some" => binary(B::HasSome, 20),
        b"has every" => binary(B::HasEvery, 20),
        b"b-and" => binary(B::BitAnd, 18),
        b"b-xor" => binary(B::BitXor, 17),
        b"b-or" => binary(B::BitOr, 16),
        b"and" | b"&&" => binary(B::And, 15),
        b"xor" => binary(B::Xor, 12),
        b"or" | b"||" => binary(B::Or, 10),
        b"?:" => right(Infix::Elvis, 5),
        b"?" => left(Infix::Ternary, 0),
        b"=" => right(Infix::Assign, 0),
        _ => None,
    }
}

// Tokens.
impl<'a> Parser<'a> {
    /// The lexer always ends with `Eof`, and nothing reads past it.
    fn token(&self) -> &Token<'a> {
        &self.tokens[self.at.min(self.tokens.len() - 1)]
    }

    fn kind(&self) -> Kind {
        self.token().kind
    }

    fn line(&self) -> u32 {
        self.token().line
    }

    fn next(&mut self) -> Result<Cow<'a, [u8]>> {
        if self.kind() == Kind::Eof {
            return self.fail("Unexpected end of template.");
        }
        self.at += 1;
        Ok(std::mem::take(&mut self.tokens[self.at - 1].text))
    }

    fn is(&self, kind: Kind, text: &[u8]) -> bool {
        self.kind() == kind && *self.token().text == *text
    }

    fn is_op(&self, text: &[u8]) -> bool {
        self.is(Kind::Op, text)
    }

    fn is_punct(&self, text: &[u8]) -> bool {
        self.is(Kind::Punct, text)
    }

    fn eat(&mut self, kind: Kind, text: &[u8]) -> bool {
        let found = self.is(kind, text);
        self.at += usize::from(found);
        found
    }

    fn eat_op(&mut self, text: &[u8]) -> bool {
        self.eat(Kind::Op, text)
    }

    fn eat_punct(&mut self, text: &[u8]) -> bool {
        self.eat(Kind::Punct, text)
    }

    fn eat_word(&mut self, text: &[u8]) -> bool {
        self.eat(Kind::Name, text)
    }

    fn expect(&mut self, kind: Kind) -> Result<Bytes> {
        self.expect_token(kind, "", "")
    }

    fn expect_token(&mut self, kind: Kind, text: &str, message: &str) -> Result<Bytes> {
        let token = self.token();
        if token.kind == kind && (text.is_empty() || *token.text == *text.as_bytes()) {
            return Ok(self.next()?.into_owned());
        }
        let mut out = String::new();
        if !message.is_empty() {
            out = format!("{message}. ");
        }
        out += &format!("Unexpected token \"{}\"", token.kind.name());
        if !matches!(token.text.as_ref(), b"" | b"0") {
            out += &format!(" of value \"{}\"", show(&token.text));
        }
        out += &format!(" (\"{}\" expected", kind.name());
        if !text.is_empty() {
            out += &format!(" with value \"{text}\"");
        }
        Err(SyntaxError {
            message: out + ").",
            template: show(self.options.name).into_owned(),
            line: token.line,
            column: Some(column(self.source, token.offset)),
        })
    }

    fn expect_op(&mut self, op: &str) -> Result<()> {
        self.expect_token(Kind::Op, op, "").map(drop)
    }

    fn expect_punct(&mut self, text: &str, message: &str) -> Result<()> {
        self.expect_token(Kind::Punct, text, message).map(drop)
    }

    fn end_tag(&mut self) -> Result<()> {
        self.expect(Kind::BlockEnd).map(drop)
    }

    /// Whether an operator like `in` or `starts with` is next. It is a name
    /// where no operator can stand.
    fn at_word_op(&self) -> bool {
        let token = self.token();
        token.kind == Kind::Op && token.text.first().is_some_and(u8::is_ascii_alphabetic)
    }

    /// A variable to assign.
    fn assigned(&mut self) -> Result<Bytes> {
        let line = self.line();
        let name = if self.at_word_op() {
            self.next()?.into_owned()
        } else {
            self.expect_token(Kind::Name, "", "Only variables can be assigned to")?
        };
        self.check_assigned(&name, line)?;
        Ok(name)
    }

    fn check_assigned(&self, name: &[u8], line: u32) -> Result<()> {
        if matches!(
            name.to_ascii_lowercase().as_slice(),
            b"true" | b"false" | b"none" | b"null"
        ) {
            let message = format!("You cannot assign a value to \"{}\".", show(name));
            return self.fail_at(line, message);
        }
        Ok(())
    }

    fn fail<T>(&self, message: impl Into<String>) -> Result<T> {
        self.fail_at(self.line(), message)
    }

    fn fail_at<T>(&self, line: u32, message: impl Into<String>) -> Result<T> {
        Err(SyntaxError {
            message: message.into(),
            template: show(self.options.name).into_owned(),
            line,
            column: None,
        })
    }

    fn deprecate(&mut self, message: String) {
        self.deprecations.push(Deprecation::Message(message));
    }

    fn descend<T>(&mut self, inner: impl FnOnce(&mut Self) -> Result<T>) -> Result<T> {
        if self.depth >= MAX_DEPTH {
            return self.fail("The template is nested too deeply.");
        }
        self.depth += 1;
        let result = inner(self);
        self.depth -= 1;
        result
    }

    /// Finds a filter, function or test, or fails if this code has to run.
    fn callable(&mut self, kind: CallableKind, name: &[u8], line: u32) -> Result<Callable> {
        let callables = self.options.callables;
        if self.ignore_unknown && !callables.exists(kind, name) {
            return Ok(Callable::default());
        }
        match callables.find(kind, name) {
            Some(found) => {
                if found.is_deprecated {
                    // The line after the name for a test, as in Twig.
                    let is_test = kind == CallableKind::Test;
                    let line = if is_test { self.line() } else { line };
                    self.deprecations.push(Deprecation::Callable {
                        kind,
                        name: name.to_vec(),
                        line,
                    });
                }
                Ok(found)
            }
            None => {
                let known = self.options.callables.names(kind);
                let message = format!(
                    "Unknown \"{}\" {}.{}",
                    show(name),
                    kind.name(),
                    suggestions(name, &known)
                );
                self.fail_at(line, message)
            }
        }
    }

    // What was imported is known in the scope of the import, and what the
    // template imports outside of blocks and macros is known everywhere.

    fn scope(&mut self) -> &mut Imports {
        self.unit.local.last_mut().unwrap_or(&mut self.unit.main)
    }

    fn has_alias(&self, name: &[u8]) -> bool {
        let scopes = [self.unit.local.last(), Some(&self.unit.main)];
        name == b"_self"
            || scopes
                .into_iter()
                .flatten()
                .any(|scope| scope.aliases.iter().any(|alias| alias == name))
    }

    fn imported(&self, name: &[u8]) -> Option<(Bytes, Bytes, u32)> {
        let local = self.unit.local.last().and_then(|s| s.functions.get(name));
        local
            .or_else(|| self.unit.main.functions.get(name))
            .cloned()
    }
}

/// Which tags end a body, and the tag they belong to.
type Until = Option<(&'static [&'static str], &'static str)>;

// Statements.
impl Parser<'_> {
    /// Reads up to a tag that ends the body or to the end of the template. The
    /// name of the tag stays unread, unless `drop` is set.
    fn subparse(&mut self, until: Until, drop: bool) -> Result<Vec<Stmt>> {
        let first_line = self.line();
        let mut out = Vec::new();
        while self.kind() != Kind::Eof {
            let line = self.line();
            let kind = self.kind();
            let text = self.next()?;
            let stmt = match kind {
                Kind::Text => Stmt {
                    line,
                    kind: StmtKind::Text(normalize_newlines(text).into_owned()),
                },
                Kind::VarBegin => {
                    let value = self.expression()?;
                    self.expect(Kind::VarEnd)?;
                    Stmt {
                        line,
                        kind: StmtKind::Print(value),
                    }
                }
                _ => {
                    let line = self.line();
                    if self.kind() != Kind::Name {
                        return self.fail("A block must start with a tag name.");
                    }
                    let name = self.token().text.to_vec();
                    if until.is_some_and(|(ends, _)| ends.iter().any(|e| *e.as_bytes() == *name)) {
                        self.at += usize::from(drop);
                        return Ok(out);
                    }
                    let Some(name) = TAGS.iter().find(|tag| *tag.as_bytes() == *name) else {
                        return self.fail(unexpected_tag(&name, until, first_line));
                    };
                    self.at += 1;
                    let kind = self.descend(|p| p.tag(name, line))?;
                    let Some(kind) = kind else { continue };
                    Stmt { line, kind }
                }
            };
            out.push(stmt);
        }
        Ok(out)
    }

    /// Reads a body and its closing tag.
    fn body(&mut self, tag: &'static str, end: &'static [&'static str]) -> Result<Vec<Stmt>> {
        let body = self.subparse(Some((end, tag)), true)?;
        self.end_tag()?;
        Ok(body)
    }

    /// Checks a template once all of it is read.
    fn finish(&mut self, body: Vec<Stmt>, is_embedded: bool) -> Result<Template> {
        let mut template = std::mem::take(&mut self.unit.template);
        template.body = body;
        check(
            &mut template,
            self.options.name,
            is_embedded,
            self.deprecations,
        )
        .or_else(|(message, line)| self.fail_at(line, message))?;
        Ok(template)
    }

    fn tag(&mut self, name: &'static str, line: u32) -> Result<Option<StmtKind>> {
        let tag = (name.into(), line);
        self.unit.template.tags.push(tag);
        Ok(Some(match name {
            "if" => self.tag_if()?,
            "for" => self.tag_for()?,
            "foreach" => self.tag_foreach()?,
            "set" => self.tag_set()?,
            "apply" => self.tag_apply()?,
            "with" => self.tag_with()?,
            "include" => StmtKind::Include(Box::new(self.include(false)?)),
            "sw_include" => StmtKind::Include(Box::new(self.include(true)?)),
            "sw_icon" => self.tag_sw_icon()?,
            "sw_thumbnails" => self.tag_sw_thumbnails()?,
            "sw_extends" => self.tag_sw_extends()?,
            "embed" => self.tag_embed("embed", &["endembed"], false)?,
            "sw_embed" => self.tag_embed("sw_embed", &["end_sw_embed"], true)?,
            "block" => self.tag_block(line)?,
            "macro" => self.tag_macro("macro", &["endmacro"], line)?,
            "sw_macro_function" => self.tag_macro(name, &["end_sw_macro_function"], line)?,
            "use" | "sw_use" => self.tag_use(name, line)?,
            "import" | "sw_import" => {
                let template = self.expression()?;
                let hierarchy = name == "sw_import" && matches!(template, Expr::Str(_));
                self.expect_token(Kind::Name, "as", "")?;
                let variable = self.expect(Kind::Name)?;
                self.check_assigned(&variable, line)?;
                self.end_tag()?;
                self.scope().aliases.push(variable.clone());
                StmtKind::Import {
                    template,
                    variable,
                    is_global: self.unit.local.is_empty(),
                    hierarchy,
                }
            }
            "from" | "sw_from" => self.tag_from(name == "sw_from", line)?,
            "extends" => {
                let parent = self.expression()?;
                self.unit.template.extends = true;
                self.end_tag()?;
                StmtKind::Extends {
                    parent,
                    hierarchy: false,
                }
            }
            "guard" => self.tag_guard()?,
            "autoescape" => self.tag_autoescape()?,
            "sandbox" => self.tag_sandbox(line)?,
            "do" => {
                let value = self.expression()?;
                self.end_tag()?;
                StmtKind::Do(value)
            }
            "deprecated" => self.tag_deprecated()?,
            "return" => {
                let value = if self.kind() == Kind::BlockEnd {
                    None
                } else {
                    Some(self.expression()?)
                };
                self.end_tag()?;
                StmtKind::Return(value)
            }
            "break" => StmtKind::Break(self.loop_exit("Break")?),
            "continue" => {
                self.loop_exit("Continue")?;
                StmtKind::Continue
            }
            "sw_silent_feature_call" => {
                let flag = self.expect(Kind::Str)?;
                self.end_tag()?;
                let body = self.body("sw_silent_feature_call", &["endsw_silent_feature_call"])?;
                StmtKind::FeatureCall { flag, body }
            }
            "trans" => self.tag_trans()?,
            "trans_default_domain" => {
                let domain = self.expression()?;
                self.end_tag()?;
                StmtKind::TransDomain(domain)
            }
            "flush" => {
                self.end_tag()?;
                StmtKind::Flush
            }
            _ => {
                self.tag_types()?;
                return Ok(None);
            }
        }))
    }

    fn tag_if(&mut self) -> Result<StmtKind> {
        let mut arms = Vec::new();
        loop {
            let condition = self.expression()?;
            self.end_tag()?;
            let body = self.subparse(Some((&["elseif", "else", "endif"], "if")), false)?;
            arms.push((condition, body));
            if !self.eat_word(b"elseif") {
                break;
            }
        }
        let mut otherwise = Vec::new();
        if *self.next()? == *b"else" {
            self.end_tag()?;
            otherwise = self.subparse(Some((&["endif"], "if")), false)?;
            self.next()?;
        }
        self.end_tag()?;
        Ok(StmtKind::If { arms, otherwise })
    }

    fn tag_for(&mut self) -> Result<StmtKind> {
        let mut names = vec![self.assigned()?];
        while self.eat_punct(b",") {
            names.push(self.assigned()?);
        }
        self.expect_op("in")?;
        let sequence = self.expression()?;
        self.end_tag()?;
        self.loop_over(names, sequence, "for", &["else", "endfor"])
    }

    fn tag_foreach(&mut self) -> Result<StmtKind> {
        let sequence = self.expression()?;
        self.expect_token(Kind::Name, "as", "")?;
        let mut names = vec![self.assigned()?];
        while self.eat_op(b"=>") {
            names.push(self.assigned()?);
        }
        self.end_tag()?;
        self.loop_over(names, sequence, "foreach", &["else", "endforeach"])
    }

    /// Reads the rest of a loop. The last of the ends is that of the tag.
    fn loop_over(
        &mut self,
        mut names: Vec<Bytes>,
        sequence: Expr,
        tag: &'static str,
        ends: &'static [&'static str; 2],
    ) -> Result<StmtKind> {
        self.unit.loops += 1;
        let body = self.subparse(Some((ends, tag)), false)?;
        // An `else` belongs to the loops around this one.
        self.unit.loops -= 1;
        let mut has_else = false;
        let mut otherwise = Vec::new();
        if *self.next()? == *b"else" {
            self.end_tag()?;
            has_else = true;
            otherwise = self.subparse(Some((&ends[1..], tag)), true)?;
        }
        self.end_tag()?;
        // More than two names are allowed but do nothing.
        names.truncate(2);
        let value = names.pop().unwrap_or_default();
        Ok(StmtKind::For(Box::new(For {
            key: names.pop(),
            value,
            sequence,
            body,
            otherwise,
            has_else,
        })))
    }

    /// Reads the rest of `break` or `continue` and gives the number of loops.
    fn loop_exit(&mut self, tag: &str) -> Result<u32> {
        let mut count = 1;
        if self.kind() == Kind::Number {
            let number = self.next()?;
            count = str::from_utf8(&number)
                .ok()
                .and_then(|number| number.parse().ok())
                .filter(|&count| count > 0)
                .map_or_else(
                    || self.fail(format!("{tag} tag needs a positive integer.")),
                    Ok,
                )?;
        }
        if count > 1 && tag == "Continue" {
            return self.fail("Continue tag cannot be used with a number higher than 1.");
        }
        self.end_tag()?;
        match self.unit.loops {
            0 => self.fail(format!(
                "{tag} tag is only allowed in 'for' or 'foreach' loops."
            )),
            loops if loops < count => self.fail(format!(
                "{tag} tag uses a loop number higher than the actual loops in this context - you are using the number {count} but in the given context the maximum number is {loops}."
            )),
            _ => Ok(count),
        }
    }

    fn tag_trans(&mut self) -> Result<StmtKind> {
        let option = |p: &mut Self, word: &[u8]| -> Result<Option<Expr>> {
            p.eat_word(word).then(|| p.expression()).transpose()
        };
        let count = option(self, b"count")?;
        let vars = option(self, b"with")?;
        let domain = option(self, b"from")?;
        let locale = option(self, b"into")?;
        if locale.is_none() && self.kind() != Kind::BlockEnd {
            return self.fail(
                "Unexpected token. Twig was looking for the \"with\", \"from\", or \"into\" keyword.",
            );
        }
        self.end_tag()?;
        let line = self.line();
        let mut body = self.subparse(Some((&["endtrans"], "trans")), true)?;
        let (Some(StmtKind::Text(message)), true) =
            (body.pop().map(|stmt| stmt.kind), body.is_empty())
        else {
            return self.fail_at(line, "A message inside a trans tag must be a simple text.");
        };
        self.end_tag()?;
        Ok(StmtKind::Trans(Box::new(Trans {
            message,
            count,
            vars,
            domain,
            locale,
        })))
    }

    fn tag_set(&mut self) -> Result<StmtKind> {
        let mut names = vec![self.assigned()?];
        while self.eat_punct(b",") {
            names.push(self.assigned()?);
        }
        if self.eat_op(b"=") {
            let mut values = vec![self.expression()?];
            while self.eat_punct(b",") {
                values.push(self.expression()?);
            }
            self.end_tag()?;
            if names.len() != values.len() {
                return self.fail(
                    "When using set, you must have the same number of variables and assignments.",
                );
            }
            return Ok(StmtKind::Set { names, values });
        }
        let (Some(name), true) = (names.pop(), names.is_empty()) else {
            return self.fail("When using set with a block, you cannot have a multi-target.");
        };
        self.end_tag()?;
        let body = self.body("set", &["endset"])?;
        Ok(StmtKind::SetCapture { name, body })
    }

    fn tag_apply(&mut self) -> Result<StmtKind> {
        let mut filters = Vec::new();
        loop {
            let (name, args, _) = self.filter()?;
            filters.push((name, args));
            if !self.eat_op(b"|") {
                break;
            }
        }
        self.end_tag()?;
        let body = self.body("apply", &["endapply"])?;
        Ok(StmtKind::Apply { filters, body })
    }

    fn tag_with(&mut self) -> Result<StmtKind> {
        let (mut vars, mut only) = (None, false);
        let mut vars_line = self.line();
        if self.kind() != Kind::BlockEnd {
            let parsed = self.parsed(0)?;
            vars_line = parsed.line;
            vars = Some(parsed.expr);
            only = self.eat_word(b"only");
        }
        self.end_tag()?;
        let body = self.body("with", &["endwith"])?;
        Ok(StmtKind::With {
            vars,
            vars_line,
            only,
            body,
        })
    }

    fn include(&mut self, hierarchy: bool) -> Result<Include> {
        let template = self.expression()?;
        let ignore_missing = self.eat_word(b"ignore");
        if ignore_missing {
            self.expect_token(Kind::Name, "missing", "")?;
        }
        let vars = if self.eat_word(b"with") {
            Some(self.expression()?)
        } else {
            None
        };
        let only = self.eat_word(b"only");
        self.end_tag()?;
        Ok(Include {
            template,
            vars,
            only,
            ignore_missing,
            hierarchy,
        })
    }

    fn tag_sw_icon(&mut self) -> Result<StmtKind> {
        let icon = self.expression()?;
        let style = if self.eat_word(b"style") {
            Some(self.expression()?)
        } else {
            None
        };
        self.end_tag()?;
        Ok(fixed_include("icon", icon, style))
    }

    fn tag_sw_thumbnails(&mut self) -> Result<StmtKind> {
        let name = self.expression()?;
        let extra = if self.eat_word(b"with") {
            Some(self.expression()?)
        } else {
            None
        };
        self.end_tag()?;
        Ok(fixed_include("thumbnail", name, extra))
    }

    fn tag_sw_extends(&mut self) -> Result<StmtKind> {
        let (template, scopes) = self.sw_extends_options()?;
        self.end_tag()?;
        self.unit.template.extends = true;
        let active = self.options.name.starts_with(b"@Storefront")
            || scopes.iter().any(|s| self.options.scopes.contains(s));
        if !active {
            // The rest of the file is not read.
            self.at = self.tokens.len() - 1;
        }
        Ok(StmtKind::HierarchyExtends { template, active })
    }

    fn sw_extends_options(&mut self) -> Result<(Bytes, Vec<Bytes>)> {
        let default = || vec![b"default".to_vec()];
        let items = match self.expression()? {
            Expr::Str(template) => return Ok((template, default())),
            Expr::Map(items) => items,
            _ => return self.fail("sw_extends expects a string or a constant mapping"),
        };
        let mut template = None;
        let mut scopes = None;
        for item in items {
            match item {
                MapItem::Pair(Expr::Str(key), value) if key == b"template" => match value {
                    Expr::Str(name) => template = Some(name),
                    _ => return self.fail("sw_extends template must be a string"),
                },
                MapItem::Pair(Expr::Str(key), value) if key == b"scopes" => {
                    let list = match value {
                        Expr::Str(one) => Some(vec![one]),
                        Expr::List(items) => items
                            .into_iter()
                            .map(|item| match item {
                                Element::Value(Expr::Str(scope)) => Some(scope),
                                _ => None,
                            })
                            .collect(),
                        _ => None,
                    };
                    let Some(list) = list else {
                        return self.fail("sw_extends scopes must be strings");
                    };
                    scopes = Some(list);
                }
                MapItem::Pair(Expr::Str(_), _) => {}
                _ => return self.fail("sw_extends options must be constant"),
            }
        }
        match template {
            Some(template) => Ok((template, scopes.unwrap_or_else(default))),
            None => self.fail("sw_extends requires a template"),
        }
    }

    fn tag_embed(
        &mut self,
        tag: &'static str,
        ends: &'static [&'static str],
        hierarchy: bool,
    ) -> Result<StmtKind> {
        let include = Box::new(self.include(hierarchy)?);
        let mut unit = Unit::default();
        unit.template.extends = true;
        unit.template.autoescape = self.autoescape.last().copied();
        let outer = std::mem::replace(&mut self.unit, unit);
        let body = self.subparse(Some((ends, tag)), true)?;
        let mut template = Box::new(self.finish(body, true)?);
        self.embeds += 1;
        template.index = self.embeds;
        self.unit = outer;
        self.end_tag()?;
        Ok(StmtKind::Embed { include, template })
    }

    fn tag_block(&mut self, line: u32) -> Result<StmtKind> {
        let name = self.expect(Kind::Name)?;
        if let Some(line) = self.unit.block_lines.insert(name.clone(), line) {
            return self.fail(format!(
                "The block '{}' has already been defined line {line}.",
                show(&name)
            ));
        }
        self.unit.local.push(Imports::default());
        self.unit.open_blocks.push(name.clone());
        let loops = std::mem::take(&mut self.unit.loops);
        let body = if self.kind() == Kind::BlockEnd {
            self.end_tag()?;
            let body = self.subparse(Some((&["endblock"], "block")), true)?;
            self.end_name("block", &name)?;
            body
        } else {
            let kind = StmtKind::Print(self.expression()?);
            vec![Stmt { line, kind }]
        };
        self.end_tag()?;
        self.unit.loops = loops;
        self.unit.open_blocks.pop();
        self.unit.local.pop();
        self.unit.template.blocks.push(Block {
            name: name.clone(),
            line,
            autoescape: self.autoescape.last().copied(),
            body,
        });
        Ok(StmtKind::Block(name))
    }

    /// The name after `endblock` or `endmacro`, if there is one.
    fn end_name(&mut self, tag: &str, name: &[u8]) -> Result<()> {
        if self.kind() != Kind::Name {
            return Ok(());
        }
        let given = self.next()?;
        if *given == *name {
            return Ok(());
        }
        self.fail(format!(
            "Expected end{tag} for {tag} \"{}\" (but \"{}\" given).",
            show(name),
            show(&given)
        ))
    }

    fn tag_macro(
        &mut self,
        tag: &'static str,
        ends: &'static [&'static str],
        line: u32,
    ) -> Result<StmtKind> {
        let name = self.expect(Kind::Name)?;
        let (params, variadic) = self.params(&name)?;
        self.end_tag()?;
        self.unit.local.push(Imports::default());
        let loops = std::mem::take(&mut self.unit.loops);
        let body = self.subparse(Some((ends, tag)), true)?;
        self.unit.loops = loops;
        self.end_name("macro", &name)?;
        self.unit.local.pop();
        self.end_tag()?;
        let params = self.check_params(&name, params, variadic.as_deref())?;
        if let Some(previous) = self.unit.macro_lines.insert(name.clone(), line) {
            self.deprecate(format!(
                "Since twig/twig 3.29: Defining the macro \"{}\" more than once in \"{}\" is deprecated and will throw a SyntaxError in Twig 4.0 (previous definition at line {previous}, new definition at line {line}). The last definition is used in Twig 3.",
                show(&name),
                show(self.options.name)
            ));
            self.unit.template.macros.retain(|m| m.name != name);
        }
        self.unit.template.macros.push(Macro {
            name,
            line,
            autoescape: self.autoescape.last().copied(),
            params,
            variadic,
            body,
        });
        Ok(StmtKind::Config(tag))
    }

    fn params(&mut self, macro_name: &[u8]) -> Result<(Vec<Param>, Option<Bytes>)> {
        let message = "A list of arguments must begin with an opening parenthesis";
        self.expect_token(Kind::Op, "(", message)?;
        let mut params: Vec<Param> = Vec::new();
        let mut variadic = None;
        while !self.is_punct(b")") {
            if !params.is_empty() {
                self.expect_punct(",", "Arguments must be separated by a comma")?;
                if self.is_punct(b")") {
                    break;
                }
            }
            let is_variadic = self.eat_op(b"...");
            let line = self.line();
            if is_variadic {
                let message = "A variadic argument must be a name";
                let name = self.expect_token(Kind::Name, "", message)?;
                self.check_assigned(&name, line)?;
                let problem = if self.is_op(b"=") {
                    Some("cannot have a default value")
                } else if self.eat_punct(b",") && !self.is_punct(b")") {
                    Some("must be the last one")
                } else {
                    None
                };
                if let Some(problem) = problem {
                    let message = format!(
                        "The variadic argument \"{}\" in macro \"{}\" {problem}.",
                        show(&name),
                        show(macro_name)
                    );
                    return self.fail_at(line, message);
                }
                variadic = Some(name);
                break;
            }
            let name = self.expect_token(Kind::Name, "", "An argument must be a name")?;
            self.check_assigned(&name, line)?;
            let default_line = self.line();
            let default = if self.eat_op(b"=") {
                let default = self.parsed(0)?;
                if !is_constant(&default.expr) {
                    return self.fail_at(default_line, "A default value for an argument must be a constant (a boolean, a string, a number, a sequence, or a mapping).");
                }
                Some(default)
            } else {
                None
            };
            params.push(Param {
                name,
                line: default.as_ref().map_or(default_line, |d| d.line),
                default: default.map(|d| d.expr),
            });
        }
        let message = "A list of arguments must be closed by a parenthesis";
        self.expect_punct(")", message)?;
        Ok((params, variadic))
    }

    fn check_params(
        &self,
        macro_name: &[u8],
        params: Vec<Param>,
        variadic: Option<&[u8]>,
    ) -> Result<Vec<(Bytes, Option<Expr>)>> {
        let macro_name = show(macro_name);
        let mut out: Vec<(Bytes, Option<Expr>)> = Vec::new();
        for param in params {
            let name = show(&param.name);
            let message = if *name == *"varargs" {
                format!(
                    "The argument \"varargs\" in macro \"{macro_name}\" cannot be defined because the variable \"varargs\" is reserved for arbitrary arguments."
                )
            } else if variadic == Some(param.name.as_slice()) {
                format!(
                    "The variadic argument \"{name}\" in macro \"{macro_name}\" cannot have the same name as another argument."
                )
            } else if out.iter().any(|(other, _)| *other == param.name) {
                format!("Argument \"{name}\" is defined twice for macro \"{macro_name}\".")
            } else {
                out.push((param.name, param.default));
                continue;
            };
            return self.fail_at(param.line, message);
        }
        Ok(out)
    }

    fn tag_from(&mut self, hierarchy: bool, line: u32) -> Result<StmtKind> {
        let template = self.expression()?;
        let hierarchy = hierarchy && matches!(template, Expr::Str(_));
        self.expect_token(Kind::Name, "import", "")?;
        let names = self.renames()?;
        self.end_tag()?;
        self.imports += 1;
        // No template can write this name.
        let variable = format!("\0{}", self.imports).into_bytes();
        for (_, alias) in &names {
            self.check_assigned(alias, line)?;
        }
        for (name, alias) in names {
            let target = (variable.clone(), name, line);
            self.scope().functions.insert(alias, target);
        }
        Ok(StmtKind::Import {
            template,
            variable,
            is_global: self.unit.local.is_empty(),
            hierarchy,
        })
    }

    /// `a as b, c`. Only the last new name of each is used.
    fn renames(&mut self) -> Result<Vec<(Bytes, Bytes)>> {
        let mut out: Vec<(Bytes, Bytes)> = Vec::new();
        loop {
            let name = self.expect(Kind::Name)?;
            let alias = if self.eat_word(b"as") {
                self.expect(Kind::Name)?
            } else {
                name.clone()
            };
            match out.iter_mut().find(|(other, _)| *other == name) {
                Some(entry) => entry.1 = alias,
                None => out.push((name, alias)),
            }
            if !self.eat_punct(b",") {
                return Ok(out);
            }
        }
    }

    fn tag_use(&mut self, tag: &'static str, line: u32) -> Result<StmtKind> {
        let Expr::Str(name) = self.expression()? else {
            return self.fail("The template references in a \"use\" statement must be a string.");
        };
        let renames = if self.eat_word(b"with") {
            self.renames()?
        } else {
            Vec::new()
        };
        self.end_tag()?;
        self.unit.template.uses.push(Use {
            line,
            name,
            hierarchy: tag == "sw_use",
            renames,
        });
        Ok(StmtKind::Config(tag))
    }

    fn tag_deprecated(&mut self) -> Result<StmtKind> {
        let message = self.expression()?;
        let (mut package, mut version) = (None, None);
        while self.kind() == Kind::Name {
            let option = self.next()?;
            self.expect_op("=")?;
            let target = match option.as_ref() {
                b"package" => &mut package,
                b"version" => &mut version,
                _ => return self.fail(format!("Unknown \"{}\" option.", show(&option))),
            };
            *target = Some(self.expression()?);
        }
        self.end_tag()?;
        Ok(StmtKind::Deprecated {
            message,
            package,
            version,
        })
    }

    /// Checks the syntax of `types`, which is only for static analysis.
    fn tag_types(&mut self) -> Result<()> {
        let enclosed = self.eat_punct(b"{");
        let at_end = |p: &Self| p.is_punct(b"}") || p.kind() == Kind::BlockEnd;
        let mut first = true;
        while !at_end(self) {
            if !std::mem::replace(&mut first, false) {
                self.expect_punct(",", "A type string must be followed by a comma")?;
                if at_end(self) {
                    break;
                }
            }
            self.expect(Kind::Name)?;
            if !self.eat_op(b"?:") {
                self.eat_op(b"?");
                self.expect_punct(":", "A type name must be followed by a colon (:)")?;
            }
            self.expect(Kind::Str)?;
        }
        if enclosed {
            self.expect_punct("}", "An opened mapping is not properly closed")?;
        }
        self.end_tag()
    }

    fn tag_guard(&mut self) -> Result<StmtKind> {
        let line = self.line();
        let kind = self.expect(Kind::Name)?;
        let kind = match kind.as_slice() {
            b"function" => CallableKind::Function,
            b"filter" => CallableKind::Filter,
            b"test" => CallableKind::Test,
            _ => {
                let message = format!(
                    "Supported guard types are function, filter and test, \"{}\" given.",
                    show(&kind)
                );
                return self.fail_at(line, message);
            }
        };
        let mut name = self.expect(Kind::Name)?;
        if kind == CallableKind::Test && self.kind() == Kind::Name {
            name.push(b' ');
            name.extend_from_slice(&self.next()?);
        }
        let exists = self.options.callables.exists(kind, &name);
        self.end_tag()?;
        let mut body = self.guarded(&["else", "endguard"], false, exists)?;
        if *self.next()? == *b"else" {
            self.end_tag()?;
            body.extend(self.guarded(&["endguard"], true, !exists)?);
        }
        self.end_tag()?;
        Ok(StmtKind::Group(body))
    }

    /// Parses a branch of `guard` and forgets everything about it if it does
    /// not apply, also the blocks and macros it defines.
    fn guarded(
        &mut self,
        ends: &'static [&'static str],
        drop: bool,
        applies: bool,
    ) -> Result<Vec<Stmt>> {
        let until = Some((ends, "guard"));
        if applies {
            return self.subparse(until, drop);
        }
        let unit = &self.unit;
        let t = &unit.template;
        let (tags, blocks, uses) = (t.tags.len(), t.blocks.len(), t.uses.len());
        let (extends, macros) = (t.extends, t.macros.clone());
        let lines = (unit.block_lines.clone(), unit.macro_lines.clone());
        let imports = (unit.main.clone(), unit.local.clone());
        let ignored = std::mem::replace(&mut self.ignore_unknown, true);
        self.subparse(until, drop)?;
        self.ignore_unknown = ignored;
        let unit = &mut self.unit;
        unit.template.tags.truncate(tags);
        unit.template.blocks.truncate(blocks);
        unit.template.uses.truncate(uses);
        unit.template.macros = macros;
        unit.template.extends = extends;
        (unit.block_lines, unit.macro_lines) = lines;
        (unit.main, unit.local) = imports;
        Ok(Vec::new())
    }

    fn tag_autoescape(&mut self) -> Result<StmtKind> {
        let mut strategy = Some(Strategy::Html);
        if self.kind() != Kind::BlockEnd {
            strategy = match self.expression()? {
                Expr::Bool(false) => None,
                Expr::Bool(true) => strategy,
                Expr::Str(name) => Some(Strategy::named(&name)),
                _ => return self.fail("An escaping strategy must be a string or false."),
            };
        }
        self.end_tag()?;
        self.autoescape.push(strategy);
        let body = self.subparse(Some((&["endautoescape"], "autoescape")), true)?;
        self.autoescape.pop();
        self.end_tag()?;
        Ok(StmtKind::AutoEscape { strategy, body })
    }

    fn tag_sandbox(&mut self, line: u32) -> Result<StmtKind> {
        self.deprecate(format!(
            "Since twig/twig 3.15: The \"sandbox\" tag is deprecated in \"{}\" at line {line}.",
            show(self.options.name)
        ));
        self.end_tag()?;
        let body = self.body("sandbox", &["endsandbox"])?;
        for stmt in &body {
            match &stmt.kind {
                StmtKind::Include(_) | StmtKind::Embed { .. } => {}
                // Twig does not notice other text if there is nothing else.
                StmtKind::Text(text) if body.len() == 1 || text.trim_ascii().is_empty() => {}
                _ => {
                    return self.fail_at(
                        stmt.line,
                        "Only \"include\" tags are allowed within a \"sandbox\" section.",
                    );
                }
            }
        }
        Ok(StmtKind::Sandbox(body))
    }
}

/// A parameter of a macro, and the line of its default.
struct Param {
    name: Bytes,
    line: u32,
    default: Option<Expr>,
}

/// Whether `is defined` and `??` can look for the value without reading it.
fn can_be_defined(expr: &Expr) -> bool {
    match expr {
        Expr::Call { name, .. } => name != b"parent",
        Expr::Name(..)
        | Expr::Null
        | Expr::Bool(_)
        | Expr::Int(_)
        | Expr::Float(_)
        | Expr::Str(_)
        | Expr::List(_)
        | Expr::Map(_)
        | Expr::Attr(_)
        | Expr::Macro(_) => true,
        _ => false,
    }
}

fn is_constant(expr: &Expr) -> bool {
    match expr {
        Expr::Null | Expr::Bool(_) | Expr::Int(_) | Expr::Float(_) | Expr::Str(_) => true,
        Expr::Unary(UnaryOp::Neg | UnaryOp::Pos, inner) => is_constant(inner),
        Expr::List(items) => items
            .iter()
            .all(|item| matches!(item, Element::Value(value) if is_constant(value))),
        Expr::Map(items) => items
            .iter()
            .all(|item| matches!(item, MapItem::Pair(k, v) if is_constant(k) && is_constant(v))),
        _ => false,
    }
}

fn unexpected_tag(name: &[u8], until: Until, first_line: u32) -> String {
    let name_text = show(name);
    match until {
        Some((_, tag)) => format!(
            "Unexpected \"{name_text}\" tag (expecting closing tag for the \"{tag}\" tag defined near line {first_line})."
        ),
        None => {
            let tags: Vec<_> = TAGS.iter().map(|tag| tag.as_bytes().to_vec()).collect();
            format!("Unknown \"{name_text}\" tag.{}", suggestions(name, &tags))
        }
    }
}

fn fixed_include(file: &str, name: Expr, extra: Option<Expr>) -> StmtKind {
    let template = format!("@Storefront/storefront/utilities/{file}.html.twig");
    let mut items: Vec<_> = extra.map(MapItem::Spread).into_iter().collect();
    items.push(MapItem::Pair(Expr::Str(b"name".to_vec()), name));
    StmtKind::Include(Box::new(Include {
        template: Expr::Str(template.into_bytes()),
        vars: Some(Expr::Map(items)),
        only: false,
        ignore_missing: false,
        hierarchy: true,
    }))
}

// Expressions.
impl Parser<'_> {
    fn expression(&mut self) -> Result<Expr> {
        Ok(self.parsed(0)?.expr)
    }

    fn parsed(&mut self, min: u32) -> Result<Parsed> {
        self.descend(|p| {
            let mut left = p.prefix(min)?;
            // Every operator wraps `left`, so a long chain nests as well.
            let outer = p.depth;
            while p.kind() == Kind::Op {
                let Some((op, precedence, right)) = infix(&p.token().text) else {
                    break;
                };
                if precedence < min {
                    break;
                }
                let line = p.line();
                p.at += 1;
                if !matches!(op, Infix::Concat) {
                    p.depth += 1;
                    if p.depth >= MAX_DEPTH {
                        return p.fail("The expression is nested too deeply.");
                    }
                }
                let depth = std::mem::replace(&mut p.depth, outer);
                left = p.infix(left, op, precedence, right, line)?;
                p.depth = depth;
            }
            p.depth = outer;
            Ok(left)
        })
    }

    fn prefix(&mut self, min: u32) -> Result<Parsed> {
        let line = self.line();
        if self.kind() == Kind::Op {
            match self.token().text.as_ref() {
                b"(" => return self.group(),
                b"..." => {
                    return self.fail("The spread operator can only be used on sequence elements, mapping elements, and call arguments.");
                }
                b"-" => return self.unary(UnaryOp::Neg, 500, min),
                b"+" => return self.unary(UnaryOp::Pos, 500, min),
                b"not" => return self.unary(UnaryOp::Not, 50, min),
                b"[" => return self.list(),
                _ => {}
            }
        }
        let expr = match self.kind() {
            Kind::Name => {
                let name = self.next()?;
                match name.as_ref() {
                    b"true" | b"TRUE" => Expr::Bool(true),
                    b"false" | b"FALSE" => Expr::Bool(false),
                    b"null" | b"NULL" | b"none" | b"NONE" => Expr::Null,
                    _ => Expr::Name(name.into_owned(), line),
                }
            }
            Kind::Number => number(&self.next()?),
            Kind::Str | Kind::InterpBegin => return self.string(),
            Kind::Punct if self.is_punct(b"{") => return self.map(),
            _ if self.at_word_op() && !self.token().text.contains(&b' ') => {
                Expr::Name(self.next()?.into_owned(), line)
            }
            kind => {
                return self.fail(format!(
                    "Unexpected token \"{}\" of value \"{}\".",
                    kind.name(),
                    show(&self.token().text)
                ));
            }
        };
        Ok(Parsed::new(expr, line))
    }

    fn unary(&mut self, op: UnaryOp, precedence: u32, min: u32) -> Result<Parsed> {
        let line = self.line();
        self.at += 1;
        let takes_power = min <= 200 || (min == 500 && self.sign_takes_power);
        self.sign_takes_power = takes_power;
        let operand = self.parsed(precedence)?;
        if op == UnaryOp::Not {
            if operand.by == By::Mul {
                self.warn_precedence("3.15", "not", "prefix", operand.line);
            }
        } else {
            self.warn_operand(By::Filter, &operand);
        }
        // Twig compiles this to PHP, where `-a ** b` is `-(a ** b)`. A sign
        // before this one, or `??`, leaves the `**` to what comes before it.
        let mut operand = operand;
        let is_sign = op != UnaryOp::Not;
        if is_sign && takes_power && self.kind() == Kind::Op && *self.token().text == *b"**" {
            let line = self.line();
            self.at += 1;
            operand = self.infix(operand, Infix::Binary(BinaryOp::Pow), 200, true, line)?;
        }
        let expr = Expr::Unary(op, Box::new(operand.expr));
        let by = if op == UnaryOp::Not {
            By::Not
        } else {
            By::Other
        };
        Ok(Parsed { expr, line, by })
    }

    /// Warns if `operand` was made by `by`, whose precedence will change.
    fn warn_operand(&mut self, by: By, operand: &Parsed) {
        if operand.by != by {
            return;
        }
        let (version, op) = match by {
            By::Coalesce => ("3.15", "??"),
            By::Concat => ("3.15", "~"),
            By::Filter => ("3.21", "|"),
            By::Not => ("3.15", "not"),
            _ => return,
        };
        let kind = if by == By::Not { "prefix" } else { "infix" };
        self.warn_precedence(version, op, kind, operand.line);
    }

    fn warn_precedence(&mut self, version: &str, op: &str, kind: &str, line: u32) {
        self.deprecate(format!(
            "Since twig/twig {version}: As the \"{op}\" {kind} operator will change its precedence in the next major version, add explicit parentheses to avoid behavior change in \"{}\" at line {line}.",
            show(self.options.name)
        ));
    }

    fn infix(
        &mut self,
        mut left: Parsed,
        op: Infix,
        precedence: u32,
        right: bool,
        line: u32,
    ) -> Result<Parsed> {
        let min = precedence + u32::from(!right);
        let mut by = By::Other;
        let expr = match op {
            Infix::Binary(op) => {
                let right = self.parsed(min)?;
                if op == BinaryOp::Matches
                    && let Err(message) = self.options.callables.check_pattern(&right.expr)
                {
                    return self.fail_at(line, message);
                }
                // Between the old and the new precedence of an operator. Twig
                // does not see the operands of the logical ones.
                let is_logical = matches!(op, BinaryOp::And | BinaryOp::Or | BinaryOp::Xor);
                for (by, is_between) in [
                    (By::Not, precedence == 60),
                    (By::Coalesce, !is_logical),
                    (By::Concat, precedence == 30),
                ] {
                    for side in [&left, &right].into_iter().filter(|_| is_between) {
                        self.warn_operand(by, side);
                    }
                }
                if precedence == 60 {
                    by = By::Mul;
                }
                // In PHP, `!a ** b` is `!(a ** b)`.
                let is_negated = match &mut left.expr {
                    _ if op != BinaryOp::Pow => false,
                    Expr::Test { negated, .. } if left.by == By::IsNot => {
                        std::mem::replace(negated, false)
                    }
                    Expr::Binary(op @ BinaryOp::NotIn, ..) => {
                        *op = BinaryOp::In;
                        true
                    }
                    _ => false,
                };
                let expr = Expr::Binary(op, Box::new((left.expr, right.expr)), line);
                match is_negated {
                    true => Expr::Unary(UnaryOp::Not, Box::new(expr)),
                    false => expr,
                }
            }
            Infix::Concat => {
                let right = self.parsed(min)?;
                for side in [&left, &right] {
                    self.warn_operand(By::Coalesce, side);
                }
                by = By::Concat;
                let mut parts = match left.expr {
                    Expr::Concat(parts) => parts,
                    other => vec![other],
                };
                parts.push(right.expr);
                Expr::Concat(parts)
            }
            Infix::Ternary => {
                let then = self.expression()?;
                let otherwise = if self.eat_punct(b":") {
                    self.expression()?
                } else {
                    Expr::Str(Vec::new())
                };
                Expr::Cond(Box::new((left.expr, then, otherwise)))
            }
            Infix::Elvis => Expr::Elvis(Box::new((left.expr, self.parsed(min)?.expr))),
            Infix::Coalesce => {
                by = By::Coalesce;
                let right = self.parsed(min)?;
                if !can_be_defined(&left.expr) {
                    return self.not_definable(left.line);
                }
                Expr::Coalesce(Box::new((left.expr, right.expr)))
            }
            Infix::Arrow => self.arrow(left)?,
            Infix::Assign => self.assign(left, min, line)?,
            Infix::Filter => {
                let (name, args, line) = self.filter()?;
                let expr = Expr::Filter {
                    value: Box::new(left.expr),
                    name,
                    args,
                    line,
                };
                let by = By::Filter;
                return Ok(Parsed { expr, line, by });
            }
            Infix::Dot { null_safe } => return self.dot(left, null_safe),
            Infix::Subscript => self.subscript(left)?,
            Infix::Call => self.call(left.expr, line)?,
            Infix::Test { negated } => {
                let mut result = self.test(left, negated, line)?;
                if negated {
                    result.by = By::IsNot;
                }
                return Ok(result);
            }
        };
        Ok(Parsed { expr, line, by })
    }

    fn arrow(&mut self, left: Parsed) -> Result<Expr> {
        let body = self.parsed(0)?;
        self.warn_operand(By::Coalesce, &body);
        let mut params = Vec::new();
        match left.expr {
            Expr::Name(name, line) => {
                self.check_assigned(&name, line)?;
                params.push(name);
            }
            Expr::List(items) if left.by == By::Params => {
                for item in items {
                    if let Element::Value(Expr::Name(name, _)) = item {
                        params.push(name);
                    }
                }
            }
            _ => {
                return self.fail_at(
                    left.line,
                    "The arrow function argument must be a list of variables or a single variable.",
                );
            }
        }
        Ok(Expr::Arrow {
            params,
            body: Box::new(body.expr),
        })
    }

    /// The name, arguments and line of a filter after `|`.
    fn filter(&mut self) -> Result<(Bytes, Vec<Arg>, u32)> {
        let line = self.line();
        let name = self.expect(Kind::Name)?;
        let args = if self.eat_op(b"(") {
            self.args()?
        } else {
            Vec::new()
        };
        self.callable(CallableKind::Filter, &name, line)?;
        Ok((name, args, line))
    }

    fn call(&mut self, callee: Expr, line: u32) -> Result<Expr> {
        let Expr::Name(name, _) = callee else {
            return self.fail_at(line, "Function name must be an identifier.");
        };
        let args = self.args()?;
        if let Some((from, name, from_line)) = self.imported(&name) {
            return Ok(Expr::Macro(Box::new(MacroCall {
                from,
                from_line,
                name: Expr::Str(name),
                args,
                line,
                has_parentheses: true,
            })));
        }
        self.callable(CallableKind::Function, &name, line)?;
        if name == b"parent" {
            let problem = if self.unit.open_blocks.is_empty() {
                Some("outside of a block")
            } else if !self.unit.template.extends && self.unit.template.uses.is_empty() {
                Some("on a template that does not call \"extends\" or \"use\"")
            } else {
                None
            };
            if let Some(problem) = problem {
                let message = format!("Calling the \"parent\" function {problem} is forbidden.");
                return self.fail_at(line, message);
            }
        }
        Ok(Expr::Call { name, args, line })
    }

    /// A parenthesized expression, or the parameters of an arrow function.
    fn group(&mut self) -> Result<Parsed> {
        let line = self.line();
        self.at += 1;
        if self.is_punct(b")")
            && self
                .tokens
                .get(self.at + 1)
                .is_some_and(|t| t.kind == Kind::Op && *t.text == *b"=>")
        {
            // Not in Twig: a function without parameters.
            self.at += 1;
            let by = By::Params;
            let expr = Expr::List(Vec::new());
            return Ok(Parsed { expr, line, by });
        }
        let first = self.parsed(0)?;
        if self.eat_punct(b")") {
            if !self.is_op(b"=>") {
                let by = By::Other;
                return Ok(Parsed { by, ..first });
            }
            return self.param_list(vec![first], line);
        }
        if !self.is_punct(b",") {
            self.expect_punct(")", "An opened parenthesis is not properly closed")?;
        }
        let mut names = vec![first];
        let mut last_line = line;
        while !self.eat_punct(b")") {
            self.expect_punct(",", "")?;
            last_line = self.line();
            let name = self.expect(Kind::Name)?;
            names.push(Parsed::new(Expr::Name(name, last_line), last_line));
        }
        if !self.is_op(b"=>") {
            return self.fail("A list of variables must be followed by an arrow.");
        }
        self.param_list(names, last_line)
    }

    fn param_list(&self, names: Vec<Parsed>, line: u32) -> Result<Parsed> {
        for item in &names {
            let Expr::Name(name, _) = &item.expr else {
                return self.fail_at(item.line, "A list must only contain variables.");
            };
            self.check_assigned(name, item.line)?;
        }
        let items = names.into_iter().map(|item| Element::Value(item.expr));
        Ok(Parsed {
            expr: Expr::List(items.collect()),
            line,
            by: By::Params,
        })
    }

    fn list(&mut self) -> Result<Parsed> {
        self.at += 1;
        let line = self.line();
        let mut items = Vec::new();
        while !self.is_punct(b"]") {
            if !items.is_empty() {
                self.expect_punct(",", "A sequence element must be followed by a comma")?;
                if self.is_punct(b"]") {
                    break;
                }
            }
            items.push(if self.is_punct(b",") {
                Element::Hole(self.line())
            } else if self.eat_op(b"...") {
                Element::Spread(self.expression()?)
            } else {
                Element::Value(self.expression()?)
            });
        }
        self.expect_punct("]", "An opened sequence is not properly closed")?;
        Ok(Parsed::new(Expr::List(items), line))
    }

    fn map(&mut self) -> Result<Parsed> {
        self.at += 1;
        let line = self.line();
        let mut items = Vec::new();
        while !self.is_punct(b"}") {
            if !items.is_empty() {
                self.expect_punct(",", "A mapping value must be followed by a comma")?;
                if self.is_punct(b"}") {
                    break;
                }
            }
            items.push(self.map_item()?);
        }
        self.expect_punct("}", "An opened mapping is not properly closed")?;
        Ok(Parsed::new(Expr::Map(items), line))
    }

    fn map_item(&mut self) -> Result<MapItem> {
        if self.eat_op(b"...") {
            return Ok(MapItem::Spread(self.expression()?));
        }
        let line = self.line();
        let key = match self.kind() {
            Kind::Str => Expr::Str(self.next()?.into_owned()),
            Kind::Number => number(&self.next()?),
            Kind::Name => {
                let name = self.next()?.into_owned();
                if self.is_punct(b",") || self.is_punct(b"}") {
                    let value = Expr::Name(name.clone(), line);
                    return Ok(MapItem::Pair(Expr::Str(name), value));
                }
                Expr::Str(name)
            }
            _ if self.is_op(b"(") => self.expression()?,
            kind => {
                return self.fail(format!(
                    "A mapping key must be a quoted string, a number, a name, or an expression enclosed in parentheses (unexpected token \"{}\" of value \"{}\".",
                    kind.name(),
                    show(&self.token().text)
                ));
            }
        };
        self.expect_punct(":", "A mapping key must be followed by a colon (:)")?;
        Ok(MapItem::Pair(key, self.expression()?))
    }

    fn string(&mut self) -> Result<Parsed> {
        let line = self.line();
        let mut parts = Vec::new();
        let mut after_text = false;
        loop {
            match self.kind() {
                // Only what is between them makes two strings one.
                Kind::Str if !std::mem::replace(&mut after_text, true) => {
                    let line = self.line();
                    let text = self.next()?.into_owned();
                    parts.push(Parsed::new(Expr::Str(text), line));
                }
                Kind::InterpBegin => {
                    after_text = false;
                    self.at += 1;
                    parts.push(self.parsed(0)?);
                    self.expect(Kind::InterpEnd)?;
                }
                _ => break,
            }
        }
        if parts.len() == 1 {
            return Ok(Parsed {
                by: By::Other,
                ..parts.remove(0)
            });
        }
        let parts = parts.into_iter().map(|part| part.expr).collect();
        Ok(Parsed::new(Expr::Concat(parts), line))
    }

    fn dot(&mut self, object: Parsed, null_safe: bool) -> Result<Parsed> {
        let line = self.line();
        let key = if self.eat_op(b"(") {
            let key = self.expression()?;
            self.expect_punct(")", "")?;
            key
        } else {
            let (kind, is_word) = (self.kind(), self.at_word_op());
            let text = self.next()?;
            match kind {
                Kind::Number => number(&text),
                Kind::Name => Expr::Str(text.into_owned()),
                _ if is_word => Expr::Str(text.into_owned()),
                _ => {
                    let message = format!(
                        "Expected name or number, got value \"{}\" of type \"{}\".",
                        show(&text),
                        kind.name()
                    );
                    return self.fail_at(line, message);
                }
            }
        };
        let args = if self.eat_op(b"(") {
            Some(self.args()?)
        } else {
            None
        };
        if let Expr::Name(alias, line) = &object.expr
            && self.has_alias(alias)
        {
            let line = *line;
            let call = MacroCall {
                from: alias.clone(),
                from_line: line,
                name: key,
                has_parentheses: args.is_some(),
                args: args.unwrap_or_default(),
                line,
            };
            return Ok(Parsed::new(Expr::Macro(Box::new(call)), line));
        }
        let attr = Attr {
            object: object.expr,
            key,
            null_safe,
            args,
            subscript: false,
            line: object.line,
        };
        Ok(Parsed::new(Expr::Attr(Box::new(attr)), line))
    }

    fn subscript(&mut self, object: Parsed) -> Result<Expr> {
        let start = if self.is_punct(b":") {
            Expr::Int(0)
        } else {
            self.expression()?
        };
        if self.eat_punct(b":") {
            let length = if self.is_punct(b"]") {
                None
            } else {
                Some(self.expression()?)
            };
            self.expect_punct("]", "")?;
            return Ok(Expr::Slice(Box::new((object.expr, start, length))));
        }
        self.expect_punct("]", "")?;
        let attr = Attr {
            object: object.expr,
            key: start,
            null_safe: false,
            args: None,
            subscript: true,
            line: object.line,
        };
        Ok(Expr::Attr(Box::new(attr)))
    }

    /// Arguments after the opening parenthesis.
    fn args(&mut self) -> Result<Vec<Arg>> {
        let mut out: Vec<Arg> = Vec::new();
        let mut has_spread = false;
        while !self.is_punct(b")") {
            if !out.is_empty() {
                self.expect_punct(",", "Arguments must be separated by a comma")?;
                if self.is_punct(b")") {
                    break;
                }
            }
            let line = self.line();
            if self.eat_op(b"...") {
                has_spread = true;
                out.push(Arg {
                    name: None,
                    value: self.expression()?,
                    spread: true,
                    line,
                });
                continue;
            }
            let mut value = self.parsed(0)?;
            if has_spread {
                return self.fail("Normal arguments must be placed before argument unpacking.");
            }
            let mut name = None;
            let colon = self.line();
            if let Expr::Assign {
                target: Target::Name(target),
                value: inner,
                line,
            } = value.expr
            {
                name = Some(target);
                value = Parsed::new(*inner, line);
            } else if self.eat_punct(b":") {
                let Expr::Name(target, _) = value.expr else {
                    let message = format!(
                        "A parameter name must be a string, \"{}\" given.",
                        class_of(&value.expr)
                    );
                    return self.fail_at(colon, message);
                };
                name = Some(target);
                value = self.parsed(0)?;
            }
            let arg = Arg {
                name,
                value: value.expr,
                spread: false,
                line: value.line,
            };
            // The last value of a name counts, at the first place.
            let same = |other: &&mut Arg| arg.name.is_some() && other.name == arg.name;
            match out.iter_mut().find(same) {
                Some(other) => *other = arg,
                None => out.push(arg),
            }
        }
        let message = "A list of arguments must be closed by a parenthesis";
        self.expect_punct(")", message)?;
        Ok(out)
    }

    fn test(&mut self, mut left: Parsed, negated: bool, line: u32) -> Result<Parsed> {
        let mut name = self.expect(Kind::Name)?;
        if self.kind() == Kind::Name {
            name.push(b' ');
            name.extend_from_slice(&self.next()?);
        }
        let found = self.callable(CallableKind::Test, &name, line)?;
        let mut args = Vec::new();
        if self.eat_op(b"(") {
            args = self.args()?;
        } else if found.one_mandatory_argument {
            let value = self.parsed(100)?;
            args.push(Arg {
                name: None,
                value: value.expr,
                spread: false,
                line: value.line,
            });
        }
        let test_line = self.line();
        if name == b"defined" {
            left.expr = self.defined(left.expr, test_line)?;
        }
        if !negated {
            self.warn_operand(By::Coalesce, &left);
        }
        let value = left.expr;
        let expr = Expr::Test {
            value: Box::new(value),
            name,
            args,
            negated,
            line: test_line,
        };
        let line = if negated { line } else { test_line };
        Ok(Parsed::new(expr, line))
    }

    /// What `is defined` tests.
    fn defined(&mut self, value: Expr, test_line: u32) -> Result<Expr> {
        if let Expr::Name(name, line) = &value
            && let Some((from, name, from_line)) = self.imported(name)
        {
            return Ok(Expr::Macro(Box::new(MacroCall {
                from,
                from_line,
                name: Expr::Str(name),
                args: Vec::new(),
                line: *line,
                has_parentheses: false,
            })));
        }
        if let Expr::Macro(call) = &value
            && call.has_parentheses
        {
            let line = call.line;
            self.deprecate(format!(
                    "Since twig/twig 3.29: Using parentheses when testing a macro with the \"defined\" test is deprecated and will throw a SyntaxError in Twig 4.0; remove the parentheses after the macro name in \"{}\" at line {line}.",
                    show(self.options.name)
                ));
        }
        if can_be_defined(&value) {
            return Ok(value);
        }
        self.not_definable(test_line)
    }

    fn not_definable<T>(&self, line: u32) -> Result<T> {
        self.fail_at(
            line,
            "The \"defined\" test only works with simple variables.",
        )
    }

    fn assign(&mut self, left: Parsed, min: u32, line: u32) -> Result<Expr> {
        if !matches!(left.expr, Expr::Name(..) | Expr::List(_) | Expr::Map(_)) {
            let message = format!(
                "Cannot assign to \"{}\", only variables can be assigned.",
                class_of(&left.expr)
            );
            return self.fail_at(line, message);
        }
        let value = self.parsed(min)?;
        let target = match left.expr {
            Expr::Name(name, name_line) => {
                self.check_assigned(&name, name_line)?;
                Target::Name(name)
            }
            Expr::List(items) => self.sequence_target(items, line)?,
            Expr::Map(items) => {
                let is_sequence = items.iter().enumerate().all(|(i, item)| {
                    matches!(item, MapItem::Pair(Expr::Int(key), _) if usize::try_from(*key) == Ok(i))
                });
                if is_sequence {
                    let values = items.into_iter().filter_map(|item| match item {
                        MapItem::Pair(_, value) => Some(Element::Value(value)),
                        MapItem::Spread(_) => None,
                    });
                    self.sequence_target(values.collect(), line)?
                } else {
                    self.mapping_target(items, line)?
                }
            }
            // Checked above.
            _ => Target::List(Vec::new()),
        };
        Ok(Expr::Assign {
            target,
            line: value.line,
            value: Box::new(value.expr),
        })
    }

    fn sequence_target(&self, items: Vec<Element>, line: u32) -> Result<Target> {
        if items.iter().all(|item| matches!(item, Element::Hole(_))) {
            return self.fail_at(line, "Cannot destructure to an empty list of variables.");
        }
        let mut names = Vec::new();
        for item in items {
            let class = match item {
                Element::Hole(_) => {
                    names.push(None);
                    continue;
                }
                Element::Value(Expr::Name(name, name_line)) => {
                    self.check_assigned(&name, name_line)?;
                    names.push(Some(name));
                    continue;
                }
                Element::Value(other) => class_of(&other),
                Element::Spread(_) => SPREAD_CLASS,
            };
            let message = format!(
                "Cannot assign to \"{class}\", only variables can be assigned in sequence destructuring."
            );
            return self.fail_at(line, message);
        }
        Ok(Target::List(names))
    }

    fn mapping_target(&self, items: Vec<MapItem>, line: u32) -> Result<Target> {
        let mut pairs = Vec::new();
        for item in items {
            let class = match item {
                MapItem::Pair(key, Expr::Name(name, name_line)) if is_constant(&key) => {
                    self.check_assigned(&name, name_line)?;
                    pairs.push((key, name));
                    continue;
                }
                MapItem::Pair(_, other) => class_of(&other),
                MapItem::Spread(_) => SPREAD_CLASS,
            };
            let message = format!(
                "Cannot assign to \"{class}\", only variables can be assigned in object/mapping destructuring."
            );
            return self.fail_at(line, message);
        }
        Ok(Target::Map(pairs))
    }
}

fn number(text: &[u8]) -> Expr {
    let text = str::from_utf8(text).unwrap_or_default();
    // Integers that do not fit become floats, as in PHP.
    text.parse()
        .map_or_else(|_| Expr::Float(text.parse().unwrap_or_default()), Expr::Int)
}

const SPREAD_CLASS: &str = "Twig\\Node\\Expression\\Unary\\SpreadUnary";

/// How Twig calls such an expression in its messages.
fn class_of(expr: &Expr) -> &'static str {
    use BinaryOp as B;
    match expr {
        Expr::Null | Expr::Bool(_) | Expr::Int(_) | Expr::Float(_) | Expr::Str(_) => {
            "Twig\\Node\\Expression\\ConstantExpression"
        }
        Expr::Name(..) => "Twig\\Node\\Expression\\Variable\\ContextVariable",
        Expr::List(_) | Expr::Map(_) => "Twig\\Node\\Expression\\ArrayExpression",
        Expr::Unary(UnaryOp::Not, _) => "Twig\\Node\\Expression\\Unary\\NotUnary",
        Expr::Unary(UnaryOp::Neg, _) => "Twig\\Node\\Expression\\Unary\\NegUnary",
        Expr::Unary(UnaryOp::Pos, _) => "Twig\\Node\\Expression\\Unary\\PosUnary",
        Expr::Binary(op, ..) => match op {
            B::Add => "Twig\\Node\\Expression\\Binary\\AddBinary",
            B::Sub => "Twig\\Node\\Expression\\Binary\\SubBinary",
            B::Mul => "Twig\\Node\\Expression\\Binary\\MulBinary",
            B::Div => "Twig\\Node\\Expression\\Binary\\DivBinary",
            B::FloorDiv => "Twig\\Node\\Expression\\Binary\\FloorDivBinary",
            B::Mod => "Twig\\Node\\Expression\\Binary\\ModBinary",
            B::Pow => "Twig\\Node\\Expression\\Binary\\PowerBinary",
            B::Eq => "Twig\\Node\\Expression\\Binary\\EqualBinary",
            B::Ne => "Twig\\Node\\Expression\\Binary\\NotEqualBinary",
            B::Lt => "Twig\\Node\\Expression\\Binary\\LessBinary",
            B::Gt => "Twig\\Node\\Expression\\Binary\\GreaterBinary",
            B::Le => "Twig\\Node\\Expression\\Binary\\LessEqualBinary",
            B::Ge => "Twig\\Node\\Expression\\Binary\\GreaterEqualBinary",
            B::Spaceship => "Twig\\Node\\Expression\\Binary\\SpaceshipBinary",
            B::Same => "Twig\\Node\\Expression\\Binary\\SameAsBinary",
            B::NotSame => "Twig\\Node\\Expression\\Binary\\NotSameAsBinary",
            B::And => "Twig\\Node\\Expression\\Binary\\AndBinary",
            B::Or => "Twig\\Node\\Expression\\Binary\\OrBinary",
            B::Xor => "Twig\\Node\\Expression\\Binary\\XorBinary",
            B::BitAnd => "Twig\\Node\\Expression\\Binary\\BitwiseAndBinary",
            B::BitXor => "Twig\\Node\\Expression\\Binary\\BitwiseXorBinary",
            B::BitOr => "Twig\\Node\\Expression\\Binary\\BitwiseOrBinary",
            B::In => "Twig\\Node\\Expression\\Binary\\InBinary",
            B::NotIn => "Twig\\Node\\Expression\\Binary\\NotInBinary",
            B::StartsWith => "Twig\\Node\\Expression\\Binary\\StartsWithBinary",
            B::EndsWith => "Twig\\Node\\Expression\\Binary\\EndsWithBinary",
            B::Matches => "Twig\\Node\\Expression\\Binary\\MatchesBinary",
            B::HasSome => "Twig\\Node\\Expression\\Binary\\HasSomeBinary",
            B::HasEvery => "Twig\\Node\\Expression\\Binary\\HasEveryBinary",
            B::Range => "Twig\\Node\\Expression\\Binary\\RangeBinary",
        },
        Expr::Concat(_) => "Twig\\Node\\Expression\\Binary\\ConcatBinary",
        Expr::Cond(_) => "Twig\\Node\\Expression\\Ternary\\ConditionalTernary",
        Expr::Coalesce(_) => "Twig\\Node\\Expression\\Binary\\NullCoalesceBinary",
        Expr::Elvis(_) => "Twig\\Node\\Expression\\Binary\\ElvisBinary",
        Expr::Attr(_) => "Twig\\Node\\Expression\\GetAttrExpression",
        Expr::Filter { name, .. } if name == b"default" => {
            "Twig\\Node\\Expression\\Filter\\DefaultFilter"
        }
        Expr::Filter { name, .. } if name == b"raw" => "Twig\\Node\\Expression\\Filter\\RawFilter",
        Expr::Filter { name, .. } if name == b"escape" || name == b"e" => {
            "Twig\\Node\\Expression\\Filter\\EscapeFilter"
        }
        Expr::Slice(_) | Expr::Filter { .. } => "Twig\\Node\\Expression\\FilterExpression",
        Expr::Call { .. } => "Twig\\Node\\Expression\\FunctionExpression",
        Expr::Macro(_) => "Twig\\Node\\Expression\\MacroReferenceExpression",
        Expr::Test { negated: true, .. } => "Twig\\Node\\Expression\\Unary\\NotUnary",
        Expr::Test { name, .. } => match name.as_slice() {
            b"even" => "Twig\\Node\\Expression\\Test\\EvenTest",
            b"odd" => "Twig\\Node\\Expression\\Test\\OddTest",
            b"defined" => "Twig\\Node\\Expression\\Test\\DefinedTest",
            b"same as" => "Twig\\Node\\Expression\\Test\\SameasTest",
            b"none" | b"null" => "Twig\\Node\\Expression\\Test\\NullTest",
            b"divisible by" => "Twig\\Node\\Expression\\Test\\DivisiblebyTest",
            b"constant" => "Twig\\Node\\Expression\\Test\\ConstantTest",
            b"iterable" | b"sequence" | b"mapping" => {
                "Twig\\Node\\Expression\\Test\\NonStringCoercingInputTest"
            }
            b"true" => "Twig\\Node\\Expression\\Test\\SameAsTrueTest",
            b"false" => "Twig\\Node\\Expression\\Test\\SameAsFalseTest",
            _ => "Twig\\Node\\Expression\\TestExpression",
        },
        Expr::Arrow { .. } => "Twig\\Node\\Expression\\ArrowFunctionExpression",
        Expr::Assign { .. } => "Twig\\Node\\Expression\\Binary\\SetBinary",
    }
}

#[cfg(test)]
mod tests {
    use super::*;

    struct Known;

    impl Callables for Known {
        fn find(&self, kind: CallableKind, name: &[u8]) -> Option<Callable> {
            let known = name != b"other" && name != b"nope";
            known.then(|| Callable {
                one_mandatory_argument: kind == CallableKind::Test && name == b"same as",
                is_deprecated: false,
            })
        }

        fn names(&self, _: CallableKind) -> Vec<Bytes> {
            vec![b"rope".to_vec()]
        }
    }

    fn parse_str(src: &str) -> Result<Template> {
        let scopes = [b"default".to_vec()];
        parse(
            src.as_bytes(),
            &Options {
                delimiters: &Delimiters::default(),
                name: b"t",
                scopes: &scopes,
                callables: &Known,
            },
            &mut Vec::new(),
        )
    }

    fn expr(src: &str) -> Expr {
        let mut template = parse_str(&format!("{{{{ {src} }}}}")).expect("valid expression");
        match template.body.remove(0).kind {
            StmtKind::Print(value) => value,
            other => panic!("not an expression: {other:?}"),
        }
    }

    fn message(src: &str) -> String {
        parse_str(src).expect_err("a syntax error").to_string()
    }

    #[test]
    fn guard_forgets_the_other_branch() {
        let branch = "{% block NAME %}{% endblock %}{% macro NAME() %}{% endmacro %}{% flush %}";
        let (yes, no) = (branch.replace("NAME", "yes"), branch.replace("NAME", "no"));
        for source in [
            format!("{{% guard function known %}}{yes}{{% else %}}{no}{{% endguard %}}"),
            format!("{{% guard function other %}}{no}{{% else %}}{yes}{{% endguard %}}"),
        ] {
            let template = parse_str(&source).expect("valid template");
            let blocks: Vec<_> = template.blocks.iter().map(|b| b.name.as_slice()).collect();
            let macros: Vec<_> = template.macros.iter().map(|m| m.name.as_slice()).collect();
            let flushes = template
                .tags
                .iter()
                .filter(|(tag, _)| tag == b"flush")
                .count();
            assert_eq!(
                (blocks, macros, flushes),
                (vec![&b"yes"[..]], vec![&b"yes"[..]], 1)
            );
        }
    }

    #[test]
    fn values_need_an_operator() {
        assert!(message("{{ 'a' 'b' }}").contains("Unexpected token"));
        assert!(parse_str("{{ \"#{'a'}b#{'c'}\" }}").is_ok());
        assert!(message("{% nope %}a{% endnope %}").contains("Unknown \"nope\" tag"));
    }

    #[test]
    fn precedence() {
        assert_eq!(expr("1 + 2 * 3"), expr("1 + (2 * 3)"));
        assert_eq!(expr("2 ** 3 ** 2"), expr("2 ** (3 ** 2)"));
        assert_eq!(expr("a - b - c"), expr("(a - b) - c"));
        assert_eq!(expr("a or b and c"), expr("a or (b and c)"));
        assert_eq!(expr("a || b && c"), expr("a or (b and c)"));
        assert_eq!(expr("not a is empty"), expr("not (a is empty)"));
        assert_eq!(expr("a ?: b ? c : d"), expr("(a ?: b) ? c : d"));
        assert_eq!(expr("-a.b"), expr("-(a.b)"));
        assert_eq!(expr("-a ** 2"), expr("-(a ** 2)"));
        assert_eq!(
            expr("a ~ b ~ c"),
            Expr::Concat(vec![expr("a"), expr("b"), expr("c")])
        );
    }

    #[test]
    fn arrows_and_groups() {
        assert!(
            matches!(expr("a|map((k, v) => k)"), Expr::Filter { args, .. }
            if matches!(&args[0].value, Expr::Arrow { params, .. } if params.len() == 2))
        );
        assert!(matches!(expr("() => 1"), Expr::Arrow { params, .. } if params.is_empty()));
        assert_eq!(expr("(a)"), expr("a"));
    }

    #[test]
    fn child_templates_may_not_print() {
        assert!(message("{% extends 'a' %}\nx").contains("cannot include content outside"));
        assert!(parse_str("{% extends 'a' %}\n {% block b %}x{% endblock %}").is_ok());
        assert!(
            message("{% extends 'a' %}{% if a %}{% block b %}{% endblock %}{% endif %}")
                .contains("cannot be under a \"if\" tag")
        );
    }

    #[test]
    fn break_and_continue_need_a_loop() {
        let looped = |tag: &str| format!("{{% foreach a as k => v %}}{tag}{{% endforeach %}}");
        assert!(parse_str(&looped("{% break %}{% continue 1 %}")).is_ok());
        assert!(parse_str(&looped(&looped("{% break 2 %}"))).is_ok());
        assert!(message("{% break %}").contains("only allowed in"));
        assert!(message(&looped("{% break 2 %}")).contains("the maximum number is 1"));
        assert!(message(&looped("{% break 0 %}")).contains("positive integer"));
        assert!(message(&looped("{% continue 2 %}")).contains("higher than 1"));
        // A block is code of its own, and so is what follows an empty loop.
        let block = "{% block b %}{% break %}{% endblock %}";
        assert!(message(&looped(block)).contains("only allowed in"));
        assert!(message(&looped("{% else %}{% break %}")).contains("only allowed in"));
    }

    #[test]
    fn trans_takes_only_text() {
        assert!(parse_str("{% trans count 2 with a from 'd' into 'l' %}x{% endtrans %}").is_ok());
        assert!(message("{% trans %}{{ a }}{% endtrans %}").contains("simple text"));
        assert!(message("{% trans %}{% endtrans %}").contains("simple text"));
        assert!(message("{% trans a %}x{% endtrans %}").contains("Unexpected token"));
    }

    #[test]
    fn sw_extends_stops_when_no_scope_is_active() {
        let src = "{% sw_extends { template: 'p', scopes: ['other'] } %}{% unknown %}";
        let template = parse_str(src).expect("the rest is not read");
        assert!(matches!(
            template.body[0].kind,
            StmtKind::HierarchyExtends { active: false, .. }
        ));
    }

    #[test]
    fn imports_are_known_in_their_scope() {
        let call = "{{ m.a() }}{{ b() }}";
        let import = "{% import 'x' as m %}{% from 'x' import b %}";
        let is_macro = |stmt: &Stmt| matches!(stmt.kind, StmtKind::Print(Expr::Macro(_)));
        let template = parse_str(&format!(
            "{import}{{% block one %}}{call}{{% endblock %}}{call}"
        ))
        .expect("valid");
        assert_eq!(
            template.blocks[0]
                .body
                .iter()
                .filter(|s| is_macro(s))
                .count(),
            2
        );
        let template =
            parse_str(&format!("{{% block one %}}{import}{{% endblock %}}{call}")).expect("valid");
        assert!(!template.body.iter().any(is_macro));
    }

    #[test]
    fn guard_keeps_one_branch() {
        let src = "{% guard filter nope %}a{% else %}b{% endguard %}";
        let template = parse_str(src).expect("valid");
        assert!(matches!(&template.body[0].kind, StmtKind::Group(body)
            if body[0].kind == StmtKind::Text(b"b".to_vec())));
    }

    #[test]
    fn errors_name_template_and_line() {
        assert_eq!(
            message("{{ name"),
            "Unexpected token \"end of template\" (\"end of print statement\" expected). in \"t\" at line 1"
        );
        assert_eq!(
            message("\n{% block %}"),
            "Unexpected token \"end of statement block\" (\"name\" expected). in \"t\" at line 2"
        );
        assert!(message("\n{% nope %}").contains("Unknown \"nope\" tag. in \"t\" at line 2"));
        assert!(message("{{ nope() }}").contains("function. Did you mean \"rope\"?"));
        assert!(message("{% if a %}{% endfor %}").contains(
            "Unexpected \"endfor\" tag (expecting closing tag for the \"if\" tag defined near line 1)"
        ));
    }

    #[test]
    fn deep_nesting_is_an_error_not_a_crash() {
        // PHP renders on the main thread, whose stack is normally 8 MB.
        std::thread::Builder::new()
            .stack_size(8 << 20)
            .spawn(check_deep_nesting)
            .expect("a thread")
            .join()
            .expect("no panic");
    }

    fn check_deep_nesting() {
        for src in [
            format!("{{{{ {}1{} }}}}", "(".repeat(100_000), ")".repeat(100_000)),
            format!("{{{{ a{} }}}}", ".b".repeat(100_000)),
            format!("{{{{ {}1 }}}}", "-".repeat(100_000)),
            "{% if a %}".repeat(100_000),
        ] {
            assert!(message(&src).contains("nested too deeply"));
        }
        assert!(parse_str(&format!("{{{{ a{} }}}}", " ~ a".repeat(100_000))).is_ok());
    }
}
