//! The compiled form of a template.
//!
//! Names and constants are ready-made PHP strings whose hashes are cached, and
//! every macro and escaping decision is resolved. A template holds no user
//! values, so it can be kept in an `Rc` without hiding cycles from PHP, and it
//! belongs to no environment, so later requests can use it as well.

use std::rc::Rc;

use ext_php_rs::types::Zval;
use syntax::CallableKind;
use syntax::ast::{BinaryOp, Bytes, Strategy, Use};

use crate::engine::builtins::{Filter, Function, Test};
use crate::engine::sandbox::Used;
use crate::php::Strings;

pub struct Template {
    pub name: Bytes,
    pub source: Zval,
    /// The file, or an empty string.
    pub path: Zval,
    pub body: Vec<Stmt>,
    pub blocks: Rc<Vec<Block>>,
    pub macros: Vec<Macro>,
    pub uses: Vec<Use>,
    pub extends: bool,
    /// The parent does not depend on variables.
    pub has_fixed_parent: bool,
    /// Before any `autoescape` tag.
    pub strategy: Option<Strategy>,
    /// For the policy of a sandbox. Each name once.
    pub used: Vec<Used>,
    /// The names of other templates that are written in it.
    pub references: Vec<Bytes>,
    /// The number of an embedded template in the one with this name, or 0.
    pub index: u32,
    /// The object of a template that was compiled to PHP, which has nothing of
    /// the rest. Otherwise `null`.
    pub by_php: Zval,
    /// Holds the strings that the other fields point to.
    pub strings: Strings,
}

impl Template {
    pub fn of_php(name: &[u8], object: Zval) -> Self {
        Self {
            name: name.to_vec(),
            source: Zval::new(),
            path: Zval::new(),
            body: Vec::new(),
            blocks: Rc::default(),
            macros: Vec::new(),
            uses: Vec::new(),
            extends: false,
            has_fixed_parent: true,
            strategy: None,
            used: Vec::new(),
            references: Vec::new(),
            index: 0,
            by_php: object,
            strings: Strings::default(),
        }
    }

    pub fn block(&self, name: &[u8]) -> Option<usize> {
        self.blocks.iter().position(|b| b.name == name)
    }

    pub fn macro_(&self, name: &[u8]) -> Option<&Macro> {
        self.macros.iter().find(|m| m.name == name)
    }
}

pub struct Block {
    pub name: Bytes,
    pub body: Vec<Stmt>,
}

pub struct Macro {
    pub name: Bytes,
    pub line: u32,
    /// Those without a default will be required in Twig 4.
    pub params: Vec<(Zval, Option<Expr>)>,
    /// Takes what is left. Without it `varargs` does.
    pub variadic: Option<Zval>,
    pub body: Vec<Stmt>,
}

pub struct Stmt {
    pub line: u32,
    pub op: Op,
}

pub struct Include {
    pub template: Expr,
    pub vars: Option<Expr>,
    pub only: bool,
    pub ignore_missing: bool,
    pub hierarchy: bool,
    /// The body of `embed`, which is shown instead of `template`.
    pub embedded: Option<Rc<Template>>,
}

pub struct For {
    pub key: Option<Zval>,
    pub value: Zval,
    pub sequence: Expr,
    pub body: Vec<Stmt>,
    pub otherwise: Vec<Stmt>,
    pub has_else: bool,
    /// The `loop` variable must exist in the context, not only as [`Expr::Loop`].
    pub loop_in_context: bool,
    /// Something can read the outer variables as `_parent`.
    pub parent_in_context: bool,
    /// Something needs to know how many items there are.
    pub needs_length: bool,
    /// Something can read `_key` and `_seq`.
    pub has_internals: bool,
    /// Every name the body can assign. They are restored after the loop.
    pub assigned: Vec<Zval>,
}

pub enum Op {
    Text(Box<[u8]>),
    Print(Expr, Option<Strategy>),
    If(Vec<(Expr, Vec<Stmt>)>, Vec<Stmt>),
    For(Box<For>),
    Set(Vec<(Zval, Expr)>),
    /// `set name = name ~ ...`, which need not copy the text it extends.
    Append(Zval, Vec<Expr>, u32),
    SetCapture(Zval, Vec<Stmt>),
    Do(Expr),
    /// Prints a filtered body. The body is the [`Expr::Captured`] in the filters.
    Apply(Vec<Stmt>, Expr, Option<Strategy>),
    With {
        vars: Option<Expr>,
        vars_line: u32,
        only: bool,
        body: Vec<Stmt>,
    },
    Include(Box<Include>),
    Block(Bytes),
    Import {
        template: Expr,
        variable: Bytes,
        is_global: bool,
        hierarchy: bool,
    },
    Extends {
        parent: Expr,
        hierarchy: bool,
    },
    HierarchyExtends(Bytes),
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
    /// Shared with the closure that the program gets.
    FeatureCall(Zval, Rc<Vec<Stmt>>),
    Sandbox(Vec<Stmt>),
    Group(Vec<Stmt>),
}

#[derive(Clone, Copy, PartialEq, Eq)]
pub enum LoopField {
    Index,
    Index0,
    RevIndex,
    RevIndex0,
    First,
    Last,
    Length,
}

impl LoopField {
    pub fn name(self) -> &'static str {
        match self {
            Self::Index => "index",
            Self::Index0 => "index0",
            Self::RevIndex => "revindex",
            Self::RevIndex0 => "revindex0",
            Self::First => "first",
            Self::Last => "last",
            Self::Length => "length",
        }
    }
}

pub enum Item {
    Value(Expr),
    Spread(Expr),
    Pair(Expr, Expr),
}

/// The lower-case method names a property access may resolve to.
pub struct MethodNames {
    pub plain: Zval,
    pub get: Zval,
    pub is: Zval,
    pub has: Zval,
}

pub struct Attr {
    pub object: Expr,
    pub key: Expr,
    /// Present when the key is a constant name.
    pub methods: Option<MethodNames>,
    pub args: Option<Args>,
    pub subscript: bool,
    pub null_safe: bool,
    pub line: u32,
}

#[derive(Default)]
pub struct Args {
    /// For builtins the index is the parameter, and gaps are `None`.
    pub positional: Vec<Option<Expr>>,
    /// Only for PHP callables.
    pub named: Vec<(Zval, Expr)>,
    pub spread: Vec<Expr>,
}

impl Args {
    pub fn is_empty(&self) -> bool {
        self.positional.is_empty() && self.named.is_empty() && self.spread.is_empty()
    }
}

pub struct Arrow {
    pub params: Vec<Zval>,
    pub body: Expr,
}

/// What a callable gets before its own arguments.
#[derive(Debug, Clone, Copy, Default, PartialEq, Eq)]
pub struct Needs {
    pub charset: bool,
    pub environment: bool,
    pub context: bool,
    pub is_sandboxed: bool,
}

/// How an environment finds the PHP callable of a [`UserCall`].
#[derive(Debug, Clone, PartialEq, Eq)]
pub enum Target {
    /// The extension set has to be asked for it.
    Registered,
    Function(Bytes),
    Static(Bytes, Bytes),
    /// A method of a runtime.
    Runtime(Bytes, Bytes),
    /// A method of an extension.
    Extension(Bytes, Bytes),
}

/// A filter, function or test registered from PHP.
pub struct UserCall {
    pub kind: CallableKind,
    /// The name it was registered with.
    pub name: Bytes,
    pub target: Target,
    /// Index into the callables of every environment.
    pub slot: usize,
    pub needs: Needs,
    /// What the `*` of a dynamic name matched.
    pub captures: Vec<Zval>,
    /// Which arguments PHP cannot convert to a string, starting with the value
    /// that a filter or test gets.
    pub typed: Vec<bool>,
    pub args: Args,
}

pub enum Pattern {
    Name(Zval),
    /// Names by position. `None` skips a value.
    List(Vec<Option<Zval>>),
    /// Pairs of key and name.
    Map(Vec<(Zval, Zval)>),
}

/// `from.name(args)`
pub struct MacroCall {
    /// The variable of the import. `_self` is the running template.
    pub from: Bytes,
    pub from_line: u32,
    pub name: Expr,
    pub args: Vec<Item>,
    pub line: u32,
}

pub enum Expr {
    Const(Zval),
    /// A variable and its line.
    Name(Zval, u32),
    Context,
    /// The name of the running template, `_self`.
    SelfName,
    /// `_charset`
    Charset,
    Loop(LoopField, u32),
    /// The output of the body of `apply`.
    Captured,
    List(Vec<Item>),
    Map(Vec<Item>),
    Not(Box<Expr>),
    Neg(Box<Expr>),
    Pos(Box<Expr>),
    Binary(BinaryOp, Box<(Expr, Expr)>),
    Concat(Vec<Expr>),
    Cond(Box<(Expr, Expr, Expr)>),
    Coalesce(Box<(Expr, Expr)>),
    Elvis(Box<(Expr, Expr)>),
    Attr(Box<Attr>),
    Slice(Box<(Expr, Expr, Option<Expr>)>),
    /// Shared with the `Twig\Arrow` objects made from it.
    Arrow(Rc<Arrow>),
    /// The line is that of the value.
    Assign(Pattern, Box<Expr>, u32),
    /// Escapes for output. Leaves `Twig\Markup` alone.
    Escape(Strategy, Box<Expr>),
    Filter(Filter, Box<Expr>, Args),
    Function(Function, Args),
    Test(Test, Box<Expr>, Args),
    UserFilter(Box<UserCall>, Box<Expr>),
    UserFunction(Box<UserCall>),
    UserTest(Box<UserCall>, Box<Expr>),
    /// The function `attribute` and its line.
    Attribute(Box<Args>, u32),
    Macro(Box<MacroCall>),
    Defined(Box<Expr>),
}
