//! The syntax tree the parser produces.

use std::sync::{Mutex, PoisonError};

pub type Bytes = Vec<u8>;

#[derive(Debug, Clone, Copy, PartialEq, Eq)]
pub enum UnaryOp {
    Not,
    Neg,
    Pos,
}

#[derive(Debug, Clone, Copy, PartialEq, Eq)]
pub enum BinaryOp {
    Add,
    Sub,
    Mul,
    Div,
    FloorDiv,
    Mod,
    Pow,
    Eq,
    Ne,
    Lt,
    Gt,
    Le,
    Ge,
    Spaceship,
    Same,
    NotSame,
    And,
    Or,
    Xor,
    BitAnd,
    BitXor,
    BitOr,
    In,
    NotIn,
    StartsWith,
    EndsWith,
    Matches,
    HasSome,
    HasEvery,
    Range,
}

#[derive(Debug, Clone, PartialEq)]
pub struct Arg {
    pub name: Option<Bytes>,
    pub value: Expr,
    pub spread: bool,
    pub line: u32,
}

#[derive(Debug, Clone, PartialEq)]
pub enum Element {
    Value(Expr),
    Spread(Expr),
    /// `[a, , b]` and its line. Only useful as an assignment target.
    Hole(u32),
}

#[derive(Debug, Clone, PartialEq)]
pub enum MapItem {
    Pair(Expr, Expr),
    Spread(Expr),
}

#[derive(Debug, Clone, PartialEq)]
pub struct Attr {
    pub object: Expr,
    pub key: Expr,
    pub null_safe: bool,
    /// `Some` when written as a call, `a.b()`.
    pub args: Option<Vec<Arg>>,
    /// Written with brackets, `a[b]`.
    pub subscript: bool,
    pub line: u32,
}

#[derive(Debug, Clone, PartialEq)]
pub enum Expr {
    Null,
    Bool(bool),
    Int(i64),
    Float(f64),
    Str(Bytes),
    Name(Bytes, u32),
    List(Vec<Element>),
    Map(Vec<MapItem>),
    Unary(UnaryOp, Box<Expr>),
    Binary(BinaryOp, Box<(Expr, Expr)>, u32),
    /// `a ~ b ~ c`. Kept flat so that long chains do not nest.
    Concat(Vec<Expr>),
    Cond(Box<(Expr, Expr, Expr)>),
    Coalesce(Box<(Expr, Expr)>),
    Elvis(Box<(Expr, Expr)>),
    Attr(Box<Attr>),
    Slice(Box<(Expr, Expr, Option<Expr>)>),
    Filter {
        value: Box<Expr>,
        name: Bytes,
        args: Vec<Arg>,
        line: u32,
    },
    Call {
        name: Bytes,
        args: Vec<Arg>,
        line: u32,
    },
    Macro(Box<MacroCall>),
    Test {
        value: Box<Expr>,
        name: Bytes,
        args: Vec<Arg>,
        negated: bool,
        line: u32,
    },
    Arrow {
        params: Vec<Bytes>,
        body: Box<Expr>,
    },
    Assign {
        target: Target,
        value: Box<Expr>,
        line: u32,
    },
}

/// `alias.name(args)`, or `name(args)` after `from ... import name`.
#[derive(Debug, Clone, PartialEq)]
pub struct MacroCall {
    /// The variable of the import that holds the macros, or `_self`.
    pub from: Bytes,
    /// Where the variable is written. For `from` that is the tag.
    pub from_line: u32,
    pub name: Expr,
    pub args: Vec<Arg>,
    pub line: u32,
    pub has_parentheses: bool,
}

#[derive(Debug, Clone, PartialEq)]
pub enum Target {
    Name(Bytes),
    /// Names by position. `None` skips a value.
    List(Vec<Option<Bytes>>),
    /// Pairs of key and variable name.
    Map(Vec<(Expr, Bytes)>),
}

#[derive(Debug, Clone, Copy, PartialEq, Eq, Hash)]
pub enum Strategy {
    Html,
    Js,
    Css,
    Url,
    HtmlAttr,
    HtmlAttrRelaxed,
    /// One that a program added to the `EscaperRuntime`.
    Custom(&'static str),
}

impl Strategy {
    /// Also gives strategies that are not built in. Only for names that are
    /// written in a template or in an option, because each is kept forever.
    pub fn named(name: &[u8]) -> Self {
        static NAMES: Mutex<Vec<&'static str>> = Mutex::new(Vec::new());
        if let Some(known) = Self::from_name(name) {
            return known;
        }
        let name = String::from_utf8_lossy(name);
        let mut names = NAMES.lock().unwrap_or_else(PoisonError::into_inner);
        if let Some(known) = names.iter().find(|known| **known == name) {
            return Self::Custom(known);
        }
        let name = Box::leak(name.into_owned().into_boxed_str());
        names.push(name);
        Self::Custom(name)
    }

    pub fn from_name(name: &[u8]) -> Option<Self> {
        Some(match name {
            b"html" => Self::Html,
            b"js" => Self::Js,
            b"css" => Self::Css,
            b"url" => Self::Url,
            b"html_attr" => Self::HtmlAttr,
            b"html_attr_relaxed" => Self::HtmlAttrRelaxed,
            _ => return None,
        })
    }

    pub fn name(self) -> &'static str {
        match self {
            Self::Html => "html",
            Self::Js => "js",
            Self::Css => "css",
            Self::Url => "url",
            Self::HtmlAttr => "html_attr",
            Self::HtmlAttrRelaxed => "html_attr_relaxed",
            Self::Custom(name) => name,
        }
    }
}

#[derive(Debug, Clone, PartialEq)]
pub struct Stmt {
    pub line: u32,
    pub kind: StmtKind,
}

#[derive(Debug, Clone, PartialEq)]
pub struct Include {
    pub template: Expr,
    pub vars: Option<Expr>,
    pub only: bool,
    pub ignore_missing: bool,
    /// Resolved through the template hierarchy (`sw_include` and friends).
    pub hierarchy: bool,
}

#[derive(Debug, Clone, PartialEq)]
pub struct Block {
    pub name: Bytes,
    pub line: u32,
    /// Of the `autoescape` tag around it, if there is one.
    pub autoescape: Option<Option<Strategy>>,
    pub body: Vec<Stmt>,
}

#[derive(Debug, Clone, PartialEq)]
pub struct Macro {
    pub name: Bytes,
    pub line: u32,
    /// Of the `autoescape` tag around it, if there is one.
    pub autoescape: Option<Option<Strategy>>,
    pub params: Vec<(Bytes, Option<Expr>)>,
    /// `...name`, which takes what is left.
    pub variadic: Option<Bytes>,
    pub body: Vec<Stmt>,
}

#[derive(Debug, Clone, PartialEq)]
pub struct For {
    pub key: Option<Bytes>,
    pub value: Bytes,
    pub sequence: Expr,
    pub body: Vec<Stmt>,
    pub otherwise: Vec<Stmt>,
    /// There is an `else` part, even if nothing is in it.
    pub has_else: bool,
}

#[derive(Debug, Clone, PartialEq)]
pub enum StmtKind {
    Text(Bytes),
    Print(Expr),
    If {
        arms: Vec<(Expr, Vec<Stmt>)>,
        otherwise: Vec<Stmt>,
    },
    For(Box<For>),
    Set {
        names: Vec<Bytes>,
        values: Vec<Expr>,
    },
    SetCapture {
        name: Bytes,
        body: Vec<Stmt>,
    },
    Do(Expr),
    Apply {
        filters: Vec<(Bytes, Vec<Arg>)>,
        body: Vec<Stmt>,
    },
    With {
        vars: Option<Expr>,
        vars_line: u32,
        only: bool,
        body: Vec<Stmt>,
    },
    Include(Box<Include>),
    /// The template of the include is the parent of the embedded one.
    Embed {
        include: Box<Include>,
        template: Box<Template>,
    },
    Sandbox(Vec<Stmt>),
    /// A block rendered where it is written. Its body is in [`Template::blocks`].
    Block(Bytes),
    /// `import` and `from`. Calls find the macros by the variable.
    Import {
        template: Expr,
        variable: Bytes,
        /// Also blocks and macros can use it.
        is_global: bool,
        /// Resolved through the template hierarchy.
        hierarchy: bool,
    },
    Extends {
        parent: Expr,
        /// Resolved through the template hierarchy, for `sw_embed`.
        hierarchy: bool,
    },
    /// `sw_extends`. When `active` is false nothing after the tag was parsed.
    HierarchyExtends {
        template: Bytes,
        active: bool,
    },
    /// Tags like `use` or `macro`, which do nothing where they are written.
    Config(&'static str),
    Deprecated {
        message: Expr,
        package: Option<Expr>,
        version: Option<Expr>,
    },
    Flush,
    Return(Option<Expr>),
    /// Leaves this many loops.
    Break(u32),
    Continue,
    /// `sw_silent_feature_call`: a body that the program runs if it wants to.
    FeatureCall {
        flag: Bytes,
        body: Vec<Stmt>,
    },
    Trans(Box<Trans>),
    /// `trans_default_domain`.
    TransDomain(Expr),
    AutoEscape {
        strategy: Option<Strategy>,
        body: Vec<Stmt>,
    },
    /// Statements that share the scope of their parent (`guard`).
    Group(Vec<Stmt>),
}

#[derive(Debug, Clone, PartialEq)]
pub struct Trans {
    pub message: Bytes,
    pub count: Option<Expr>,
    pub vars: Option<Expr>,
    pub domain: Option<Expr>,
    pub locale: Option<Expr>,
}

#[derive(Debug, Clone, PartialEq)]
pub struct Use {
    pub line: u32,
    pub name: Bytes,
    /// Resolved through the template hierarchy.
    pub hierarchy: bool,
    /// Pairs of original and new name.
    pub renames: Vec<(Bytes, Bytes)>,
}

#[derive(Debug, Clone, PartialEq, Default)]
pub struct Template {
    pub body: Vec<Stmt>,
    pub blocks: Vec<Block>,
    pub macros: Vec<Macro>,
    pub uses: Vec<Use>,
    pub extends: bool,
    /// Of the `autoescape` tag around an embedded template.
    pub autoescape: Option<Option<Strategy>>,
    /// The number of an embedded template, or 0. Twig counts where they end.
    pub index: u32,
    /// Every tag and its line, for the policy of a sandbox.
    pub tags: Vec<(Bytes, u32)>,
}
