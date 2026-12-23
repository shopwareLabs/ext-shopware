//! Turns the syntax tree into [`crate::engine::ir`].
//!
//! Output escaping is decided here with the rules of Twig's `SafeAnalysis`, so
//! nothing has to track at run time whether a string is safe.

use std::cell::{Cell, RefCell};
use std::rc::Rc;

use ext_php_rs::types::Zval;
use syntax::ast::{self, BinaryOp, Bytes, Element, MapItem, StmtKind, Strategy, UnaryOp};
use syntax::delimiters::Delimiters;
use syntax::{Callable, CallableKind, Callables, Deprecation, Options, show};

use crate::engine::builtins::{Filter, Function, Safe, Test};
use crate::engine::error::{Class, Fail, R, fail};
use crate::engine::functions;
use crate::engine::ir::*;
use crate::engine::sandbox::{Kind, Used};
use crate::php::{self, Strings};

/// How a callable from PHP was registered.
#[derive(Debug, Clone)]
pub struct Registration {
    pub kind: CallableKind,
    pub name: Bytes,
    pub target: Target,
    pub slot: usize,
    pub needs: Needs,
    pub safe: Safe,
    /// `is_safe_callback`: a function of PHP looks at the arguments.
    pub asks_for_safety: bool,
    pub preserves_safety: Safe,
    pub pre_escape: Option<Strategy>,
    /// Its last parameter takes the arguments that have no parameter.
    pub is_variadic: bool,
    /// What the parser asks for.
    pub syntax: Callable,
    /// A sandbox does not ask its policy.
    pub always_allowed: bool,
    /// The PHP file that decided about `target`.
    pub file: Option<Bytes>,
}

/// What the environment knows about the name of a filter, function or test.
#[derive(Debug, Clone)]
pub enum Lookup {
    /// It has none, or the one that is built in.
    Own,
    /// A callable, and what the `*` of its name matched.
    User(Rc<Registration>, Vec<Bytes>),
    /// One that this engine cannot call, for the given reason.
    Unsupported(&'static str),
}

/// A parameter that a template can give a value for.
#[derive(Debug, Clone)]
pub struct Parameter {
    /// As it is written in PHP.
    pub name: Bytes,
    /// Whether the call may leave it out.
    pub is_optional: bool,
    /// Whether PHP fills it if a later one is given.
    pub has_default: bool,
    /// Whether its type rules out that PHP converts an object to a string.
    pub is_typed: bool,
}

/// What takes the arguments that have no parameter.
#[derive(Debug, Clone, Default)]
pub enum Rest {
    #[default]
    None,
    /// An array, which is the last parameter.
    Array(Bytes),
    /// `...$name`
    Php,
}

#[derive(Debug, Clone, Default)]
pub struct Signature {
    /// [`Parameter::is_typed`] for the value that a filter or test gets.
    pub is_input_typed: bool,
    pub parameters: Vec<Parameter>,
    pub rest: Rest,
}

/// What the compiler reads from the environment.
pub trait Host {
    fn find(&self, kind: CallableKind, name: &[u8]) -> R<Lookup>;
    /// The names that were added, in their order.
    fn names(&self, kind: CallableKind) -> R<Vec<Bytes>>;
    fn scopes(&self) -> &[Bytes];
    fn delimiters(&self) -> &Delimiters;
    /// The parameters that follow what the callable needs.
    fn signature(&self, call: &Registration, captures: usize) -> R<Signature>;
    /// What the `is_safe_callback` of a callable says.
    fn safety(&self, kind: CallableKind, name: &[u8], args: &[ast::Arg], line: u32) -> R<Safe>;
}

/// The host as the parser sees it. The parser knows nothing about PHP, so an
/// exception has to wait.
struct Known<'a> {
    host: &'a dyn Host,
    thrown: Cell<Option<Fail>>,
}

impl Callables for Known<'_> {
    fn find(&self, kind: CallableKind, name: &[u8]) -> Option<Callable> {
        let is_builtin = match kind {
            CallableKind::Filter => Filter::find(name).is_some(),
            CallableKind::Function => Function::find(name).is_some(),
            CallableKind::Test => Test::find(name).is_some(),
        };
        match self.host.find(kind, name) {
            Ok(Lookup::Own) => is_builtin.then(|| Callable {
                one_mandatory_argument: matches!(name, b"divisible by" | b"same as"),
                is_deprecated: name == b"spaceless",
            }),
            Ok(Lookup::User(found, _)) => Some(found.syntax),
            Ok(Lookup::Unsupported(_)) => Some(Callable::default()),
            Err(error) => {
                self.thrown.set(Some(error));
                None
            }
        }
    }

    fn exists(&self, kind: CallableKind, name: &[u8]) -> bool {
        let is_known = self.find(kind, name).is_some();
        match self.thrown.take() {
            Some(error) if !error.take_if(Class::Syntax) => self.thrown.set(Some(error)),
            _ => {}
        }
        is_known
    }

    fn names(&self, kind: CallableKind) -> Vec<Bytes> {
        let builtin = match kind {
            CallableKind::Filter => Filter::NAMES,
            CallableKind::Function => Function::NAMES,
            CallableKind::Test => Test::NAMES,
        };
        let mut names: Vec<Bytes> = builtin.iter().map(|n| n.as_bytes().to_vec()).collect();
        match self.host.names(kind) {
            Ok(added) => names.extend(
                added
                    .into_iter()
                    .filter(|n| !builtin.iter().any(|b| b.as_bytes() == *n)),
            ),
            Err(error) => self.thrown.set(Some(error)),
        }
        names
    }

    fn check_pattern(&self, pattern: &ast::Expr) -> Result<(), String> {
        let pattern = match pattern {
            ast::Expr::Null => php::null(),
            ast::Expr::Bool(value) => php::bool(*value),
            ast::Expr::Int(value) => php::int(*value),
            ast::Expr::Float(value) => php::float(*value),
            ast::Expr::Str(value) => php::string(value),
            _ => return Ok(()),
        };
        match crate::engine::ops::check_pattern(&pattern) {
            Err(Fail::Raise(raise)) => Err(raise.message),
            Err(error) => {
                self.thrown.set(Some(error));
                Ok(())
            }
            Ok(()) => Ok(()),
        }
    }
}

/// The text of a template and where it is from.
pub struct Input<'a> {
    pub name: &'a [u8],
    pub code: &'a [u8],
    pub path: &'a [u8],
}

/// Compiles a template. Adds the deprecations to report, also if it fails.
pub fn compile(
    host: &dyn Host,
    input: &Input<'_>,
    strategy: Option<Strategy>,
    mut strings: Strings,
    deprecations: &mut Vec<Deprecation>,
) -> R<Template> {
    let (code, path) = (strings.get(input.code), strings.get(input.path));
    let known = Known {
        host,
        thrown: Cell::new(None),
    };
    let options = Options {
        name: input.name,
        scopes: host.scopes(),
        callables: &known,
        delimiters: host.delimiters(),
    };
    let tree = syntax::parse(input.code, &options, deprecations);
    if let Some(error) = known.thrown.take() {
        return Err(error);
    }
    let (mut line, mut column) = (1, None);
    let result = tree
        .map_err(|error| {
            (line, column) = (error.line, error.column);
            Fail::syntax(error.message)
        })
        .and_then(|tree| {
            let mut compiler = Compiler {
                host,
                input,
                code: &code,
                path: &path,
                strategy,
                line: 1,
                loops: Vec::new(),
                assigned: Vec::new(),
                escapes: 0,
                reads_internals: false,
                used: Vec::new(),
                strings,
                references: Vec::new(),
                reported: Vec::new(),
                asked: RefCell::default(),
                deprecations,
                domain: None,
            };
            let result = compiler.template(tree);
            line = compiler.line;
            result
        });
    result.map_err(|error| match error {
        // An unknown filter is an error of the template, not of the render.
        Fail::Raise(mut raise) => {
            raise.class = Class::Syntax;
            raise.column = column;
            let (code, path) = (php::string(input.code), php::string(input.path));
            Fail::Raise(raise).placed(&code, input.name, &path, line)
        }
        thrown => thrown,
    })
}

/// A loop around the code that is compiled.
#[derive(Clone, Copy)]
struct LoopUse {
    is_used: bool,
    /// It needs `loop` as a variable.
    in_context: bool,
    /// `loop` is that of this loop, and not a variable of `with`.
    is_own: bool,
}

pub struct Compiler<'a> {
    pub host: &'a dyn Host,
    input: &'a Input<'a>,
    code: &'a Zval,
    path: &'a Zval,
    strategy: Option<Strategy>,
    line: u32,
    /// Enclosing loops of this body.
    loops: Vec<LoopUse>,
    /// Names assigned so far. Loops look at the part added by their body.
    assigned: Vec<Bytes>,
    /// Counts what lets the whole context out of the running template.
    escapes: u32,
    /// Something reads what `for` keeps in the context for itself.
    reads_internals: bool,
    used: Vec<Used>,
    references: Vec<Bytes>,
    strings: Strings,
    /// The lines and names of macros that are called without parentheses.
    reported: Vec<(u32, Option<Bytes>)>,
    /// What `is_safe_callback` said, so that it is asked only once.
    asked: RefCell<Vec<Asked>>,
    deprecations: &'a mut Vec<Deprecation>,
    /// Of `trans_default_domain`, for what comes after it in the same scope.
    domain: Option<ast::Expr>,
}

fn has_fixed_parent(body: &[Stmt]) -> bool {
    body.iter().all(|stmt| match &stmt.op {
        Op::Group(body) => has_fixed_parent(body),
        Op::Extends { parent, .. } => matches!(parent, Expr::Const(_)),
        _ => true,
    })
}

fn argument(value: ast::Expr, line: u32) -> ast::Arg {
    ast::Arg {
        name: None,
        value,
        spread: false,
        line,
    }
}

/// The names in `%name%`, without those after a `%%`. Like the pattern
/// `(?<!%)%([^%]+)%` of Symfony.
fn placeholders(message: &[u8]) -> Vec<&[u8]> {
    let mut names = Vec::new();
    let mut at = 0;
    while let Some(start) = message[at..].iter().position(|&c| c == b'%') {
        let start = at + start;
        let rest = &message[start + 1..];
        let end = rest.iter().position(|&c| c == b'%');
        match end {
            Some(end) if end > 0 && (start == 0 || message[start - 1] != b'%') => {
                names.push(&rest[..end]);
                at = start + end + 2;
            }
            _ => at = start + 1,
        }
    }
    names
}

/// `%%` stands for `%`.
fn unescaped_percent(message: &[u8]) -> Bytes {
    let mut out = Vec::with_capacity(message.len());
    let mut rest = message;
    while let Some((&first, tail)) = rest.split_first() {
        out.push(first);
        rest = match first {
            b'%' => tail.strip_prefix(b"%").unwrap_or(tail),
            _ => tail,
        };
    }
    out
}

struct Asked {
    kind: CallableKind,
    name: Bytes,
    args: Vec<ast::Arg>,
    safe: Safe,
}

impl Compiler<'_> {
    pub fn text(&mut self, text: &[u8]) -> Zval {
        self.strings.get(text)
    }

    fn template(&mut self, tree: ast::Template) -> R<Template> {
        let body = self.body(&tree.body)?;
        let blocks = tree
            .blocks
            .iter()
            .map(|b| self.block(b))
            .collect::<R<Vec<_>>>()?;
        let macros = tree
            .macros
            .iter()
            .map(|m| self.macro_(m))
            .collect::<R<_>>()?;
        for (name, line) in tree.tags {
            self.line = line;
            self.uses(Kind::Tag, &name);
        }
        self.used.sort_by_key(|used| used.kind);
        self.references
            .extend(tree.uses.iter().map(|item| item.name.clone()));
        Ok(Template {
            name: self.input.name.to_vec(),
            source: self.code.shallow_clone(),
            path: self.path.shallow_clone(),
            has_fixed_parent: has_fixed_parent(&body),
            body,
            blocks: Rc::new(blocks),
            macros,
            uses: tree.uses,
            extends: tree.extends,
            strategy: self.strategy,
            used: std::mem::take(&mut self.used),
            references: std::mem::take(&mut self.references),
            index: tree.index,
            by_php: php::null(),
            strings: std::mem::take(&mut self.strings),
        })
    }

    /// Compiles an embedded template. It belongs to the same source.
    fn embedded(&mut self, mut tree: ast::Template, include: &ast::Include) -> R<Template> {
        let kind = StmtKind::Extends {
            parent: include.template.clone(),
            hierarchy: include.hierarchy,
        };
        let domain = self.domain.take();
        let line = self.line;
        tree.body.insert(0, ast::Stmt { line, kind });
        let used = std::mem::take(&mut self.used);
        let fresh = self.strings.fresh();
        let strings = std::mem::replace(&mut self.strings, fresh);
        // The embedded template can outlive this one.
        let (code, path) = (self.text(self.input.code), self.text(self.input.path));
        let template = self.scoped(tree.autoescape, |c| c.template(tree));
        self.used = used;
        self.strings = strings;
        self.domain = domain;
        let mut template = template?;
        self.references.append(&mut template.references);

        (template.source, template.path) = (code, path);
        self.line = line;
        Ok(template)
    }

    /// Compiles something that is written on a line of its own.
    fn on_line<T>(&mut self, line: u32, inner: impl FnOnce(&mut Self) -> R<T>) -> R<T> {
        let outer = std::mem::replace(&mut self.line, line);
        let result = inner(self)?;
        // After an error, this line is the place of it.
        self.line = outer;
        Ok(result)
    }

    /// Remembers the names in the expression for another template.
    fn refers(&mut self, template: Expr) -> Expr {
        self.references_in(&template);
        template
    }

    fn references_in(&mut self, template: &Expr) {
        match template {
            Expr::Const(name) => self.references.extend(php::bytes(name).map(<[u8]>::to_vec)),
            Expr::List(items) => {
                for item in items {
                    if let Item::Value(name) = item {
                        self.references_in(name);
                    }
                }
            }
            Expr::Cond(parts) => {
                self.references_in(&parts.1);
                self.references_in(&parts.2);
            }
            Expr::Coalesce(parts) | Expr::Elvis(parts) => {
                self.references_in(&parts.0);
                self.references_in(&parts.1);
            }
            _ => {}
        }
    }

    fn uses(&mut self, kind: Kind, name: &[u8]) {
        if self.used.iter().any(|u| u.kind == kind && u.name == name) {
            return;
        }
        let callable = match kind {
            Kind::Tag => None,
            Kind::Filter => Some(CallableKind::Filter),
            Kind::Function => Some(CallableKind::Function),
            Kind::Test => Some(CallableKind::Test),
        };
        let is_free = match callable.map(|kind| self.host.find(kind, name)) {
            Some(Ok(Lookup::User(found, _))) => found.always_allowed,
            Some(Ok(Lookup::Own)) => kind == Kind::Test && name != b"constant",
            _ => false,
        };
        if !is_free {
            self.used.push(Used {
                kind,
                name: name.to_vec(),
                line: self.line,
            });
        }
    }

    /// Escaping counts as a use of the filter `escape`, as in Twig.
    fn uses_escape(&mut self, strategy: Option<Strategy>) -> Option<Strategy> {
        if strategy.is_some() {
            self.uses(Kind::Filter, b"escape");
        }
        strategy
    }

    /// Compiles a block or macro, which runs in its own scope. The strategy is
    /// that of the `autoescape` tag around it, or else that of the template.
    fn scoped<T>(
        &mut self,
        autoescape: Option<Option<Strategy>>,
        inner: impl FnOnce(&mut Self) -> R<T>,
    ) -> R<T> {
        let loops = std::mem::take(&mut self.loops);
        let assigned = std::mem::take(&mut self.assigned);
        let domain = self.domain.clone();
        let strategy = self.strategy;
        self.strategy = autoescape.unwrap_or(strategy);
        let result = inner(self);
        self.strategy = strategy;
        self.domain = domain;
        self.loops = loops;
        self.assigned = assigned;
        result
    }

    fn block(&mut self, block: &ast::Block) -> R<Block> {
        let body = self.scoped(block.autoescape, |c| c.body(&block.body))?;
        Ok(Block {
            name: block.name.clone(),
            body,
        })
    }

    fn macro_(&mut self, item: &ast::Macro) -> R<Macro> {
        self.scoped(item.autoescape, |c| {
            let params = item
                .params
                .iter()
                .map(|(param, default)| {
                    let default = default.as_ref().map(|value| c.expr(value));
                    Ok((c.text(param), default.transpose()?))
                })
                .collect::<R<_>>()?;
            Ok(Macro {
                name: item.name.clone(),
                line: item.line,
                params,
                variadic: item.variadic.as_ref().map(|name| c.text(name)),
                body: c.body(&item.body)?,
            })
        })
    }

    fn body(&mut self, body: &[ast::Stmt]) -> R<Vec<Stmt>> {
        body.iter()
            .map(|stmt| {
                self.line = stmt.line;
                Ok(Stmt {
                    line: stmt.line,
                    op: self.stmt(&stmt.kind)?,
                })
            })
            .collect()
    }

    fn assign(&mut self, target: &[u8]) -> Zval {
        self.assigned.push(target.to_vec());
        self.text(target)
    }

    /// The context leaves this body, so an outer `loop` must be in it.
    fn context_escapes(&mut self) {
        for item in &mut self.loops {
            item.in_context = true;
        }
        self.reads_internals = true;
        self.escapes += 1;
    }

    /// Something reads `loop` or `_parent` as a variable.
    fn reads_loop(&mut self) {
        let reads_internals = self.reads_internals;
        self.context_escapes();
        self.reads_internals = reads_internals;
    }

    fn stmt(&mut self, kind: &StmtKind) -> R<Op> {
        Ok(match kind {
            StmtKind::Text(text) => Op::Text(text.as_slice().into()),
            StmtKind::Print(value) => match self.strategy {
                None => Op::Print(without_raw(self.expr(value)?), None),
                Some(strategy) => {
                    let (value, escape) = self.escaped(value, strategy)?;
                    let value = if escape.is_none() {
                        without_raw(value)
                    } else {
                        value
                    };
                    Op::Print(value, self.uses_escape(escape))
                }
            },
            StmtKind::If { arms, otherwise } => {
                let arms = arms
                    .iter()
                    .map(|(cond, body)| Ok((self.expr(cond)?, self.body(body)?)))
                    .collect::<R<_>>()?;
                Op::If(arms, self.body(otherwise)?)
            }
            StmtKind::For(item) => Op::For(Box::new(self.for_(item)?)),
            StmtKind::Set { names, values } => {
                let assigned = self.assigned.len();
                let mut values = values.iter().map(|v| self.expr(v)).collect::<R<Vec<_>>>()?;
                if let ([target], [Expr::Concat(parts)]) = (names.as_slice(), &mut values[..])
                    && let Some(Expr::Name(first, line)) = parts.first()
                    && php::bytes(first) == Some(target.as_slice())
                    // The other parts must not change the variable.
                    && self.assigned.len() == assigned
                {
                    let line = *line;
                    let rest = parts.split_off(1);
                    return Ok(Op::Append(self.assign(target), rest, line));
                }
                Op::Set(names.iter().map(|n| self.assign(n)).zip(values).collect())
            }
            StmtKind::SetCapture { name, body } => {
                let body = self.body(body)?;
                Op::SetCapture(self.assign(name), body)
            }
            StmtKind::Do(value) => Op::Do(self.expr(value)?),
            StmtKind::Apply { filters, body } => self.apply(filters, body)?,
            StmtKind::With {
                vars,
                vars_line,
                only,
                body,
            } => {
                let vars = vars.as_ref().map(|v| self.expr(v)).transpose()?;
                Op::With {
                    vars,
                    vars_line: *vars_line,
                    only: *only,
                    body: self.with_body(body, *only)?,
                }
            }
            StmtKind::Include(include) => Op::Include(Box::new(self.include(include, None)?)),
            StmtKind::Embed { include, template } => {
                let embedded = self.embedded(template.as_ref().clone(), include)?;
                Op::Include(Box::new(self.include(include, Some(Rc::new(embedded)))?))
            }
            StmtKind::Sandbox(body) => Op::Sandbox(self.body(body)?),
            StmtKind::Block(name) => {
                self.context_escapes();
                Op::Block(name.clone())
            }
            StmtKind::Import {
                template,
                variable,
                is_global,
                hierarchy,
            } => Op::Import {
                template: {
                    let template = self.expr(template)?;
                    self.refers(template)
                },
                variable: variable.clone(),
                is_global: *is_global,
                hierarchy: *hierarchy,
            },
            StmtKind::Config(_) => Op::Group(Vec::new()),
            StmtKind::Extends { parent, hierarchy } => {
                let parent = self.expr(parent)?;
                Op::Extends {
                    parent: self.refers(parent),
                    hierarchy: *hierarchy,
                }
            }
            StmtKind::HierarchyExtends { template, .. } => Op::HierarchyExtends(template.clone()),
            StmtKind::Deprecated {
                message,
                package,
                version,
            } => Op::Deprecated {
                message: self.expr(message)?,
                package: package.as_ref().map(|v| self.expr(v)).transpose()?,
                version: version.as_ref().map(|v| self.expr(v)).transpose()?,
            },
            StmtKind::Flush => Op::Flush,
            StmtKind::Return(value) => {
                Op::Return(value.as_ref().map(|v| self.expr(v)).transpose()?)
            }
            StmtKind::Break(count) => Op::Break(*count),
            StmtKind::Continue => Op::Continue,
            StmtKind::FeatureCall { flag, body } => {
                Op::FeatureCall(self.text(flag), Rc::new(self.body(body)?))
            }
            StmtKind::Trans(trans) => self.trans(trans)?,
            StmtKind::TransDomain(domain) => self.trans_domain(domain)?,
            StmtKind::AutoEscape { strategy, body } => {
                let outer = std::mem::replace(&mut self.strategy, *strategy);
                let body = self.body(body);
                self.strategy = outer;
                Op::Group(body?)
            }
            StmtKind::Group(body) => Op::Group(self.body(body)?),
        })
    }

    /// A body that sees the variables of `with` first, or only these.
    fn with_body(&mut self, body: &[ast::Stmt], only: bool) -> R<Vec<Stmt>> {
        if only {
            let (loops, escapes) = (std::mem::take(&mut self.loops), self.escapes);
            let internals = self.reads_internals;
            let body = self.body(body);
            self.loops = loops;
            self.escapes = escapes;
            self.reads_internals = internals;
            return body;
        }
        let set_own = |c: &mut Self, value| {
            let last = c.loops.last_mut();
            last.is_some_and(|last| std::mem::replace(&mut last.is_own, value))
        };
        let was_own = set_own(self, false);
        let body = self.body(body);
        set_own(self, was_own);
        body
    }

    fn for_(&mut self, item: &ast::For) -> R<For> {
        let escapes = self.escapes;
        let reads_internals = std::mem::take(&mut self.reads_internals);
        let sequence = self.expr(&item.sequence)?;
        let start = self.assigned.len();
        let key = item.key.as_ref().map(|k| self.assign(k));
        let value = self.assign(&item.value);
        self.loops.push(LoopUse {
            is_used: false,
            in_context: false,
            is_own: true,
        });
        let body = self.body(&item.body);
        // Twig shows `loop` in the `else` part as well.
        let otherwise = self.body(&item.otherwise);
        let used = self.loops.pop();
        let loop_in_context = used.is_none_or(|item| item.in_context);
        let needs_length = used.is_none_or(|item| item.is_used || item.in_context);
        let (body, otherwise) = (body?, otherwise?);
        let parent_in_context = self.escapes != escapes;
        let has_internals = self.reads_internals;
        self.reads_internals |= reads_internals;
        let mut names: Vec<_> = self.assigned[start..].to_vec();
        names.sort_unstable();
        names.dedup();
        Ok(For {
            key,
            value,
            sequence,
            body,
            otherwise,
            has_else: item.has_else,
            loop_in_context,
            parent_in_context,
            has_internals,
            needs_length,
            assigned: names.iter().map(|n| self.text(n)).collect(),
        })
    }

    fn include(&mut self, include: &ast::Include, embedded: Option<Rc<Template>>) -> R<Include> {
        if !include.only {
            self.context_escapes();
        }
        Ok(Include {
            // The embedded template extends it instead.
            template: match embedded {
                Some(_) => Expr::Const(php::null()),
                None => {
                    let template = self.expr(&include.template)?;
                    self.refers(template)
                }
            },
            vars: include.vars.as_ref().map(|v| self.expr(v)).transpose()?,
            only: include.only,
            ignore_missing: include.ignore_missing,
            hierarchy: include.hierarchy,
            embedded,
        })
    }

    fn apply(&mut self, filters: &[(Bytes, Vec<ast::Arg>)], body: &[ast::Stmt]) -> R<Op> {
        let body = self.body(body)?;
        // A name no template can write stands for the captured body.
        let mut value = Expr::Captured;
        let mut safe = Safe::ALL;
        for (filter, args) in filters {
            (value, safe) = self.filter(value, safe, filter, args)?;
        }
        let escape = self.strategy.filter(|&s| !safe.has(s));
        Ok(Op::Apply(body, value, self.uses_escape(escape)))
    }

    // Translations.

    /// Prints what the filter `trans` makes of the text, without escaping it.
    fn trans(&mut self, trans: &ast::Trans) -> R<Op> {
        let line = self.line;
        let text = |text: &[u8]| ast::Expr::Str(text.to_vec());
        let own = match &trans.vars {
            Some(ast::Expr::Map(items)) => Some(items.clone()),
            None => Some(Vec::new()),
            _ => None,
        };
        let is_own = own.is_some();
        let mut vars = own.unwrap_or_default();
        for name in placeholders(&trans.message) {
            let key = text(&[b"%", name, b"%"].concat());
            if vars
                .iter()
                .any(|item| matches!(item, ast::MapItem::Pair(known, _) if *known == key))
            {
                continue;
            }
            let value = match &trans.count {
                Some(count) if name == b"count" => count.clone(),
                _ => {
                    let value = ast::Expr::Name(name.to_vec(), line);
                    // The given variables may have what is missing here.
                    match is_own {
                        true => value,
                        false => ast::Expr::Coalesce(Box::new((value, ast::Expr::Null))),
                    }
                }
            };
            vars.push(ast::MapItem::Pair(key, value));
        }
        if let (false, Some(given)) = (is_own, &trans.vars) {
            vars.push(ast::MapItem::Spread(given.clone()));
        }
        let domain = trans.domain.clone().or_else(|| self.domain.clone());
        let mut args = vec![
            ast::Expr::Map(vars),
            domain.unwrap_or_else(|| text(b"messages")),
        ];
        if trans.locale.is_some() || trans.count.is_some() {
            args.push(trans.locale.clone().unwrap_or(ast::Expr::Null));
        }
        args.extend(trans.count.clone());
        let args: Vec<_> = args
            .into_iter()
            .map(|value| argument(value, line))
            .collect();
        let message = unescaped_percent(trans.message.trim_ascii());
        let message = Expr::Const(self.text(&message));
        let (value, _) = self.filter(message, Safe::ALL, b"trans", &args)?;
        Ok(Op::Print(value, None))
    }

    fn trans_domain(&mut self, domain: &ast::Expr) -> R<Op> {
        if matches!(domain, ast::Expr::Str(_)) {
            self.domain = Some(domain.clone());
            return Ok(Op::Group(Vec::new()));
        }
        // Computed once, where the tag is.
        let name = [b"__internal_trans_default_domain", self.input.name].concat();
        let value = self.expr(domain)?;
        self.domain = Some(ast::Expr::Name(name.clone(), self.line));
        Ok(Op::Set(vec![(self.assign(&name), value)]))
    }

    /// The arguments of `trans`, with the default domain if they have none.
    fn with_domain(&self, args: &[ast::Arg]) -> Option<Vec<ast::Arg>> {
        let domain = argument(self.domain.clone()?, self.line);
        let mut args = args.to_vec();
        let is_named = args.iter().any(|arg| arg.name.is_some());
        let has_domain = args
            .iter()
            .enumerate()
            .any(|(at, arg)| match arg.name.as_deref() {
                Some(name) => name == b"domain",
                None => at == 1 || arg.spread,
            });
        if has_domain {
            return None;
        }
        if is_named {
            args.push(ast::Arg {
                name: Some(b"domain".to_vec()),
                ..domain
            });
        } else {
            if args.is_empty() {
                args.push(argument(ast::Expr::Map(Vec::new()), self.line));
            }
            args.push(domain);
        }
        Some(args)
    }

    // Escaping.

    /// Compiles a printed value and tells whether it still must be escaped.
    fn escaped(&mut self, value: &ast::Expr, strategy: Strategy) -> R<(Expr, Option<Strategy>)> {
        // Each branch of a conditional is escaped on its own.
        let branches = |c: &mut Self, l: &ast::Expr, r: &ast::Expr| -> R<_> {
            Ok((
                c.escaped_branch(l, strategy)?,
                c.escaped_branch(r, strategy)?,
            ))
        };
        let safe = self.safety(value)?;
        if safe.has(strategy) {
            return Ok((self.expr(value)?, None));
        }
        Ok(match value {
            ast::Expr::Cond(parts) if self.any_safe(&[&parts.1, &parts.2], strategy)? => {
                let condition = self.expr(&parts.0)?;
                let (then, otherwise) = branches(self, &parts.1, &parts.2)?;
                (Expr::Cond(Box::new((condition, then, otherwise))), None)
            }
            ast::Expr::Coalesce(parts) if self.any_safe(&[&parts.0, &parts.1], strategy)? => {
                let (left, right) = branches(self, &parts.0, &parts.1)?;
                (Expr::Coalesce(Box::new((left, right))), None)
            }
            ast::Expr::Elvis(parts) if self.any_safe(&[&parts.0, &parts.1], strategy)? => {
                let (left, right) = branches(self, &parts.0, &parts.1)?;
                (Expr::Elvis(Box::new((left, right))), None)
            }
            _ => (self.expr(value)?, Some(strategy)),
        })
    }

    fn escaped_branch(&mut self, value: &ast::Expr, strategy: Strategy) -> R<Expr> {
        Ok(match self.escaped(value, strategy)? {
            (value, Some(strategy)) => {
                self.uses_escape(Some(strategy));
                Expr::Escape(strategy, Box::new(value))
            }
            (value, None) => value,
        })
    }

    fn any_safe(&self, values: &[&ast::Expr], strategy: Strategy) -> R<bool> {
        for value in values {
            let is_safe = match value {
                ast::Expr::Cond(p) => self.any_safe(&[&p.1, &p.2], strategy),
                ast::Expr::Coalesce(p) | ast::Expr::Elvis(p) => {
                    self.any_safe(&[&p.0, &p.1], strategy)
                }
                value => Ok(self.safety(value)?.has(strategy)),
            };
            if is_safe? {
                return Ok(true);
            }
        }
        Ok(false)
    }

    fn safety(&self, value: &ast::Expr) -> R<Safe> {
        Ok(match value {
            ast::Expr::Null
            | ast::Expr::Bool(_)
            | ast::Expr::Int(_)
            | ast::Expr::Float(_)
            | ast::Expr::Str(_)
            | ast::Expr::Test { .. } => Safe::ALL,
            ast::Expr::Cond(p) => self.safety(&p.1)?.and(self.safety(&p.2)?),
            ast::Expr::Coalesce(p) | ast::Expr::Elvis(p) => {
                self.safety(&p.0)?.and(self.safety(&p.1)?)
            }
            ast::Expr::Filter {
                value, name, args, ..
            } => self.filter_safety(name, args, || self.safety(value))?,
            ast::Expr::Macro(_) => Safe::ALL,
            ast::Expr::Call { name, args, line } => {
                match (
                    self.host.find(CallableKind::Function, name)?,
                    Function::find(name),
                ) {
                    (Lookup::User(found, _), _) if is_sandbox_bridge(&found) => {
                        match output_strategy(args).map(|at| &args[at].value) {
                            Some(ast::Expr::Str(name))
                                if !matches!(name.as_slice(), b"" | b"all") =>
                            {
                                Safe::from_name(name)
                            }
                            _ => Safe::NONE,
                        }
                    }
                    (Lookup::User(found, _), _) if found.asks_for_safety => {
                        self.ask_for_safety(CallableKind::Function, name, args, *line)?
                    }
                    (Lookup::User(found, _), _) => found.safe,
                    (
                        Lookup::Own,
                        Some(
                            Function::Block
                            | Function::Parent
                            | Function::Include
                            | Function::IncludeOnly
                            | Function::Source
                            | Function::SwBlock
                            | Function::SwInclude,
                        ),
                    ) => Safe::ALL,
                    _ => Safe::NONE,
                }
            }
            _ => Safe::NONE,
        })
    }

    fn ask_for_safety(
        &self,
        kind: CallableKind,
        name: &[u8],
        args: &[ast::Arg],
        line: u32,
    ) -> R<Safe> {
        let is_it = |a: &&Asked| a.kind == kind && a.name == name && a.args == args;
        if let Some(asked) = self.asked.borrow().iter().find(is_it) {
            return Ok(asked.safe);
        }
        let safe = self.host.safety(kind, name, args, line)?;
        self.asked.borrow_mut().push(Asked {
            kind,
            name: name.to_vec(),
            args: args.to_vec(),
            safe,
        });
        Ok(safe)
    }

    fn filter_safety(
        &self,
        name: &[u8],
        args: &[ast::Arg],
        value: impl Fn() -> R<Safe>,
    ) -> R<Safe> {
        if let Lookup::User(found, _) = self.host.find(CallableKind::Filter, name)? {
            let safe = match found.asks_for_safety {
                true => self.ask_for_safety(CallableKind::Filter, name, args, self.line)?,
                false => found.safe,
            };
            return Ok(match safe.is_none() {
                true => value()?.and(found.preserves_safety),
                false => safe,
            });
        }
        Ok(match Filter::find(name) {
            Some(Filter::Raw) => Safe::ALL,
            Some(Filter::Nl2br) => Safe::of(Strategy::Html),
            Some(Filter::Spaceless) => Safe::of(Strategy::Html),
            Some(Filter::E | Filter::Escape) => match args.first().map(|a| &a.value) {
                None => Safe::of(Strategy::Html),
                Some(ast::Expr::Str(strategy)) => Safe::from_name(strategy),
                Some(_) => Safe::NONE,
            },
            _ => Safe::NONE,
        })
    }

    // Expressions.

    fn boxed(&mut self, value: &ast::Expr) -> R<Box<Expr>> {
        self.expr(value).map(Box::new)
    }

    fn pair(&mut self, pair: &(ast::Expr, ast::Expr)) -> R<Box<(Expr, Expr)>> {
        Ok(Box::new((self.expr(&pair.0)?, self.expr(&pair.1)?)))
    }

    pub fn expr(&mut self, value: &ast::Expr) -> R<Expr> {
        Ok(match value {
            ast::Expr::Null => Expr::Const(php::null()),
            ast::Expr::Bool(value) => Expr::Const(php::bool(*value)),
            ast::Expr::Int(value) => Expr::Const(php::int(*value)),
            ast::Expr::Float(value) => Expr::Const(php::float(*value)),
            ast::Expr::Str(value) => Expr::Const(self.text(value)),
            ast::Expr::Name(variable, line) => match variable.as_slice() {
                b"_context" => {
                    self.reads_internals = true;
                    self.context_escapes();
                    Expr::Context
                }
                b"_self" => Expr::SelfName,
                b"_charset" => Expr::Charset,
                variable => {
                    match variable {
                        b"loop" | b"_parent" => self.reads_loop(),
                        b"_key" | b"_seq" | b"_iterated" => self.reads_internals = true,
                        _ => {}
                    }
                    Expr::Name(self.text(variable), *line)
                }
            },
            ast::Expr::List(items) => Expr::List(
                items
                    .iter()
                    .map(|item| match item {
                        Element::Value(value) => Ok(Item::Value(self.expr(value)?)),
                        Element::Spread(value) => Ok(Item::Spread(self.expr(value)?)),
                        Element::Hole(line) => {
                            self.line = *line;
                            fail("Empty array elements are only allowed in destructuring assignments.")
                        }
                    })
                    .collect::<R<_>>()?,
            ),
            ast::Expr::Map(items) => Expr::Map(
                items
                    .iter()
                    .map(|item| match item {
                        MapItem::Pair(k, v) => Ok(Item::Pair(self.expr(k)?, self.expr(v)?)),
                        MapItem::Spread(value) => Ok(Item::Spread(self.expr(value)?)),
                    })
                    .collect::<R<_>>()?,
            ),
            ast::Expr::Unary(op, value) => {
                let value = self.boxed(value)?;
                match op {
                    UnaryOp::Not => Expr::Not(value),
                    UnaryOp::Neg => Expr::Neg(value),
                    UnaryOp::Pos => Expr::Pos(value),
                }
            }
            ast::Expr::Binary(BinaryOp::Range, sides, _) => {
                self.uses(Kind::Function, b"range");
                let sides = self.pair(sides)?;
                let positional = vec![Some(sides.0), Some(sides.1)];
                Expr::Function(
                    Function::Range,
                    Args {
                        positional,
                        ..Args::default()
                    },
                )
            }
            ast::Expr::Binary(op, sides, _) => Expr::Binary(*op, self.pair(sides)?),
            ast::Expr::Concat(parts) => {
                Expr::Concat(parts.iter().map(|p| self.expr(p)).collect::<R<_>>()?)
            }
            ast::Expr::Cond(parts) => Expr::Cond(Box::new((
                self.expr(&parts.0)?,
                self.expr(&parts.1)?,
                self.expr(&parts.2)?,
            ))),
            ast::Expr::Coalesce(sides) => Expr::Coalesce(self.pair(sides)?),
            ast::Expr::Elvis(sides) => Expr::Elvis(self.pair(sides)?),
            ast::Expr::Attr(attr) => self.attr(attr)?,
            ast::Expr::Slice(parts) => {
                self.uses(Kind::Filter, b"slice");
                Expr::Slice(Box::new((
                    self.expr(&parts.0)?,
                    self.expr(&parts.1)?,
                    parts.2.as_ref().map(|l| self.expr(l)).transpose()?,
                )))
            }
            ast::Expr::Filter {
                value,
                name,
                args,
                line,
            } => {
                let safe = self.safety(value)?;
                let value = self.expr(value)?;
                self.on_line(*line, |c| c.filter(value, safe, name, args))?.0
            }
            ast::Expr::Call { name, args, line } => {
                self.on_line(*line, |c| c.call(name, args, *line))?
            }
            ast::Expr::Macro(call) => {
                if !call.has_parentheses {
                    self.warn_parentheses(call);
                }
                self.macro_call(call)?
            }
            ast::Expr::Test {
                value,
                name,
                args,
                negated,
                line,
            } => {
                let test = self.on_line(*line, |c| c.test(value, name, args))?;
                if *negated {
                    Expr::Not(Box::new(test))
                } else {
                    test
                }
            }
            ast::Expr::Arrow { params, body } => Expr::Arrow(Rc::new(Arrow {
                params: params.iter().map(|p| self.text(p)).collect(),
                body: self.expr(body)?,
            })),
            ast::Expr::Assign {
                target,
                value,
                line,
            } => {
                let value = self.boxed(value)?;
                Expr::Assign(self.target(target), value, *line)
            }
        })
    }

    fn target(&mut self, target: &ast::Target) -> Pattern {
        match target {
            ast::Target::Name(variable) => Pattern::Name(self.assign(variable)),
            ast::Target::List(items) => Pattern::List(
                items
                    .iter()
                    .map(|name| name.as_ref().map(|name| self.assign(name)))
                    .collect(),
            ),
            ast::Target::Map(items) => Pattern::Map(
                items
                    .iter()
                    .map(|(key, name)| {
                        let key = self.constant(key).unwrap_or_default();
                        (key, self.assign(name))
                    })
                    .collect(),
            ),
        }
    }

    fn constant(&mut self, value: &ast::Expr) -> Option<Zval> {
        Some(match value {
            ast::Expr::Null => php::null(),
            ast::Expr::Bool(value) => php::bool(*value),
            ast::Expr::Int(value) => php::int(*value),
            ast::Expr::Float(value) => php::float(*value),
            ast::Expr::Str(value) => self.text(value),
            _ => return None,
        })
    }

    fn warn_parentheses(&mut self, call: &ast::MacroCall) {
        let macro_name = match &call.name {
            ast::Expr::Str(name) => Some(name.clone()),
            _ => None,
        };
        let site = (call.line, macro_name);
        if self.reported.contains(&site) {
            return;
        }
        let what = match &site.1 {
            Some(name) => format!("the macro \"{}\"", show(name)),
            None => "a macro".to_owned(),
        };
        self.deprecations.push(Deprecation::Message(format!(
            "Since twig/twig 3.29: Omitting parentheses when calling {what} is deprecated and will throw a SyntaxError in Twig 4.0; add parentheses after the macro name in \"{}\" at line {}.",
            show(self.input.name),
            call.line
        )));
        self.reported.push(site);
    }

    fn macro_call(&mut self, call: &ast::MacroCall) -> R<Expr> {
        let args = call
            .args
            .iter()
            .map(|arg| {
                let value = self.expr(&arg.value)?;
                Ok(match &arg.name {
                    _ if arg.spread => Item::Spread(value),
                    Some(name) => Item::Pair(Expr::Const(self.text(name)), value),
                    None => Item::Value(value),
                })
            })
            .collect::<R<_>>()?;
        Ok(Expr::Macro(Box::new(MacroCall {
            from: call.from.clone(),
            from_line: call.from_line,
            name: self.expr(&call.name)?,
            args,
            line: call.line,
        })))
    }

    fn attr(&mut self, attr: &ast::Attr) -> R<Expr> {
        if let (ast::Expr::Name(object, _), ast::Expr::Str(key), None) =
            (&attr.object, &attr.key, &attr.args)
            && object == b"loop"
            && self.loops.last().is_some_and(|item| item.is_own)
        {
            let field = match key.as_slice() {
                b"index" => Some(LoopField::Index),
                b"index0" => Some(LoopField::Index0),
                b"revindex" => Some(LoopField::RevIndex),
                b"revindex0" => Some(LoopField::RevIndex0),
                b"first" => Some(LoopField::First),
                b"last" => Some(LoopField::Last),
                b"length" => Some(LoopField::Length),
                _ => None,
            };
            if let Some(field) = field {
                if let Some(item) = self.loops.last_mut() {
                    item.is_used = true;
                }
                return Ok(Expr::Loop(field, attr.line));
            }
        }
        let methods = match &attr.key {
            ast::Expr::Str(key) if !attr.subscript => {
                let plain = key.to_ascii_lowercase();
                let mut with = |prefix: &[u8]| self.text(&[prefix, &plain].concat());
                Some(MethodNames {
                    get: with(b"get"),
                    is: with(b"is"),
                    has: with(b"has"),
                    plain: with(b""),
                })
            }
            _ => None,
        };
        Ok(Expr::Attr(Box::new(Attr {
            object: self.expr(&attr.object)?,
            key: self.expr(&attr.key)?,
            methods,
            args: attr.args.as_ref().map(|a| self.php_args(a)).transpose()?,
            subscript: attr.subscript,
            null_safe: attr.null_safe,
            line: attr.line,
        })))
    }

    // Calls.

    /// Arguments of a method, whose parameters are only known when it is called.
    fn php_args(&mut self, args: &[ast::Arg]) -> R<Args> {
        let mut out = Args::default();
        for arg in args {
            let value = self.expr(&arg.value)?;
            if arg.spread {
                out.spread.push(value);
            } else if let Some(param) = &arg.name {
                out.named.push((self.text(param), value));
            } else if out.named.is_empty() && out.spread.is_empty() {
                out.positional.push(Some(value));
            } else {
                return fail("Positional arguments cannot be used after named arguments.");
            }
        }
        Ok(out)
    }

    /// Finds the parameter for each argument, as Twig does. Gives the values by
    /// parameter, and what is left for a variadic callable.
    fn match_args<'b>(
        &mut self,
        what: &str,
        signature: &Signature,
        args: &'b [ast::Arg],
    ) -> R<(Vec<Option<&'b ast::Arg>>, Vec<&'b ast::Arg>)> {
        let params = &signature.parameters;
        let mut named: Vec<(Bytes, &ast::Arg)> = Vec::new();
        let mut positional: Vec<&ast::Arg> = Vec::new();
        for arg in args {
            match &arg.name {
                Some(name) => {
                    let name = plain_name(name);
                    match named.iter_mut().find(|(other, _)| *other == name) {
                        Some(same) => same.1 = arg,
                        None => named.push((name, arg)),
                    }
                }
                None if named.is_empty() => positional.push(arg),
                None => {
                    return fail(format!(
                        "Positional arguments cannot be used after named arguments for {what}."
                    ));
                }
            }
        }
        let required = |name: &[u8]| {
            fail(format!(
                "Value for argument \"{}\" is required for {what}.",
                show(&snake_case(name))
            ))
        };
        let is_variadic = !matches!(signature.rest, Rest::None);
        if named.is_empty() && !is_variadic {
            let count = params.iter().filter(|p| !p.is_optional).count();
            if positional.len() < count {
                return required(&params[positional.len()].name);
            }
            return Ok((positional.into_iter().map(Some).collect(), Vec::new()));
        }
        let mut slots = Vec::new();
        let mut given = positional.iter();
        let mut missing: Vec<String> = Vec::new();
        let mut seen: Vec<String> = Vec::new();
        for param in params {
            seen.push(show(&snake_case(&param.name)).into_owned());
            let at = named
                .iter()
                .position(|(n, _)| *n == plain_name(&param.name));
            if let Some(at) = at {
                let name = show(&param.name);
                if given.len() > 0 {
                    return fail(format!("Argument \"{name}\" is defined twice for {what}."));
                }
                if !missing.is_empty() {
                    let (what, _) = what.rsplit_once('"').unwrap_or((what, ""));
                    return fail(format!(
                        "Argument \"{name}\" could not be assigned for {what}({})\" because it is mapped to an internal PHP function which cannot determine default value for optional argument{} \"{}\".",
                        seen.join(", "),
                        if missing.len() > 1 { "s" } else { "" },
                        missing.join("\", \"")
                    ));
                }
                slots.push(Some(named.remove(at).1));
            } else if let Some(arg) = given.next() {
                slots.push(Some(*arg));
            } else if param.has_default {
                slots.push(None);
            } else if param.is_optional {
                if named.is_empty() {
                    break;
                }
                missing.push(show(&param.name).into_owned());
                slots.push(None);
            } else {
                return required(&param.name);
            }
        }
        while slots.last().is_some_and(Option::is_none) {
            slots.pop();
        }
        let first = positional.len() - given.len();
        if is_variadic {
            let named = named.into_iter().map(|(_, arg)| arg);
            return Ok((slots, given.copied().chain(named).collect()));
        }
        let unknown = given.clone().next().copied().or(named.first().map(|n| n.1));
        let Some(unknown) = unknown else {
            return Ok((slots, Vec::new()));
        };
        let mut names: Vec<String> = (first..positional.len()).map(|n| n.to_string()).collect();
        names.extend(named.iter().map(|(name, _)| show(name).into_owned()));
        let (what, _) = what.rsplit_once('"').unwrap_or((what, ""));
        self.line = unknown.line;
        fail(format!(
            "Unknown argument{} \"{}\" for {what}({})\".",
            if names.len() > 1 { "s" } else { "" },
            names.join("\", \""),
            seen.join(", ")
        ))
    }

    /// Arguments for a builtin, moved to the position of their parameter.
    fn builtin_args(&mut self, what: &str, params: &[&str], args: &[ast::Arg]) -> R<Args> {
        let mut out = Args::default();
        let mut parameters: Vec<_> = params
            .iter()
            .map(|param| {
                let name = param.trim_start_matches('?');
                Parameter {
                    name: name.trim_end_matches("...").into(),
                    is_optional: name != *param || name.ends_with("..."),
                    has_default: name != *param,
                    is_typed: false,
                }
            })
            .collect();
        let takes_any = params.last().is_some_and(|param| param.ends_with("..."));
        // PHP does not name what `...` takes from the piped value on.
        parameters.retain(|param| !param.name.is_empty());
        let signature = Signature {
            parameters,
            ..Signature::default()
        };
        let (slots, _) = self.match_args(what, &signature, args)?;
        for (at, arg) in slots.into_iter().enumerate() {
            match arg {
                Some(arg) if arg.spread => out.spread.push(self.expr(&arg.value)?),
                Some(arg) => {
                    let value = self.expr(&arg.value)?;
                    // PHP ignores what a function does not expect.
                    if takes_any || at < params.len() {
                        out.positional.push(Some(value));
                    }
                }
                None => out.positional.push(None),
            }
        }
        Ok(out)
    }

    /// Compiles a call of a PHP callable, unless the name is built in.
    fn user_call(
        &mut self,
        kind: CallableKind,
        callable: &[u8],
        args: &[ast::Arg],
    ) -> R<Option<(Box<UserCall>, Rc<Registration>)>> {
        let (found, captures) = match self.host.find(kind, callable)? {
            Lookup::Own => return Ok(None),
            Lookup::User(found, captures) => (found, captures),
            Lookup::Unsupported(reason) => {
                let callable = show(callable);
                return fail(format!("\"{callable}\" is not supported here: {reason}."));
            }
        };
        if found.needs.context {
            self.context_escapes();
        }
        let signature = self.host.signature(&found, captures.len())?;
        let what = format!("{} \"{}\"", kind.name(), show(callable));
        let (slots, rest) = self.match_args(&what, &signature, args)?;
        let mut out = Args::default();
        let mut typed: Vec<_> = signature.parameters.iter().map(|p| p.is_typed).collect();
        if kind != CallableKind::Function {
            typed.insert(0, signature.is_input_typed);
        }
        // PHP fills a gap itself if the values after it have a name.
        let mut has_gap = false;
        for (at, arg) in slots.into_iter().enumerate() {
            let Some(arg) = arg else {
                has_gap = true;
                continue;
            };
            let value = self.expr(&arg.value)?;
            if arg.spread {
                out.spread.push(value);
            } else if has_gap || !out.spread.is_empty() {
                let name = signature.parameters.get(at).map(|p| p.name.as_slice());
                out.named.push((self.text(name.unwrap_or_default()), value));
            } else {
                out.positional.push(Some(value));
            }
        }
        if !rest.is_empty() {
            let rest = self.rest_args(&rest)?;
            match &signature.rest {
                Rest::Array(name)
                    if has_gap || out.positional.len() < signature.parameters.len() =>
                {
                    out.named.push((self.text(name), rest));
                }
                Rest::Array(_) => out.positional.push(Some(rest)),
                Rest::Php | Rest::None => out.spread.push(rest),
            }
        }
        let call = UserCall {
            kind,
            name: found.name.clone(),
            target: found.target.clone(),
            slot: found.slot,
            needs: found.needs,
            captures: captures.iter().map(|c| self.text(c)).collect(),
            typed,
            args: out,
        };
        Ok(Some((Box::new(call), found)))
    }

    /// The arguments without a parameter, as an array.
    fn rest_args(&mut self, rest: &[&ast::Arg]) -> R<Expr> {
        let mut items = Vec::new();
        for arg in rest {
            let value = self.expr(&arg.value)?;
            items.push(match &arg.name {
                _ if arg.spread => Item::Spread(value),
                None => Item::Value(value),
                Some(name) => {
                    let snake = snake_case(name);
                    if snake != *name {
                        self.deprecations.push(Deprecation::Message(format!(
                            "Since twig/twig 3.15: Using \"snake_case\" for variadic arguments is required for a smooth upgrade with Twig 4.0; rename \"{}\" to \"{}\" in \"{}\" at line {}.",
                            show(name),
                            show(&snake),
                            show(self.input.name),
                            self.line
                        )));
                    }
                    Item::Pair(Expr::Const(self.text(&snake)), value)
                }
            });
        }
        Ok(Expr::Map(items))
    }

    fn filter(
        &mut self,
        value: Expr,
        value_safe: Safe,
        filter: &[u8],
        args: &[ast::Arg],
    ) -> R<(Expr, Safe)> {
        let with_domain = match filter {
            b"trans" => self.with_domain(args),
            _ => None,
        };
        let args = with_domain.as_deref().unwrap_or(args);
        self.uses(Kind::Filter, filter);
        let safe = self.filter_safety(filter, args, || Ok(value_safe))?;
        let pre_escape = |c: &mut Self, value, strategy: Option<Strategy>| match strategy {
            Some(strategy) if !value_safe.has(strategy) => {
                c.uses_escape(Some(strategy));
                Expr::Escape(strategy, Box::new(value))
            }
            _ => value,
        };
        if let Some((call, found)) = self.user_call(CallableKind::Filter, filter, args)? {
            let value = pre_escape(self, value, found.pre_escape);
            return Ok((Expr::UserFilter(call, Box::new(value)), safe));
        }
        let Some(builtin) = Filter::find(filter) else {
            return unknown("filter", filter);
        };
        let value = match builtin {
            Filter::Nl2br | Filter::Spaceless => pre_escape(self, value, Some(Strategy::Html)),
            _ => value,
        };
        let what = format!("filter \"{}\"", builtin.name());
        let args = self.builtin_args(&what, builtin.params(), args)?;
        Ok((Expr::Filter(builtin, Box::new(value), args), safe))
    }

    fn call(&mut self, function: &Bytes, args: &[ast::Arg], line: u32) -> R<Expr> {
        self.uses(Kind::Function, function);
        let mut stripped;
        let mut args = args;
        if let Lookup::User(found, _) = self.host.find(CallableKind::Function, function)?
            && is_sandbox_bridge(&found)
        {
            let Some(at) = output_strategy(args) else {
                return fail(
                    "Value for argument \"output_strategy\" is required for function \"render_sandboxed\".",
                );
            };
            stripped = args.to_vec();
            let strategy = stripped.remove(at);
            args = &stripped;
            if !matches!(&strategy.value, ast::Expr::Str(name) if !matches!(name.as_slice(), b"" | b"all"))
            {
                self.line = strategy.line;
                return fail(
                    "The \"output_strategy\" argument of the \"render_sandboxed\" function must be a non-empty literal string other than \"all\".",
                );
            }
        }
        if let Some((call, _)) = self.user_call(CallableKind::Function, function, args)? {
            return Ok(Expr::UserFunction(call));
        }
        let Some(builtin) = Function::find(function) else {
            return unknown("function", function);
        };
        if matches!(
            builtin,
            Function::Block
                | Function::Parent
                | Function::Include
                | Function::SwInclude
                | Function::SwBlock
        ) {
            self.context_escapes();
        }
        if builtin == Function::Parent {
            // Twig does not look at the arguments.
            return Ok(Expr::Function(builtin, Args::default()));
        }
        let what = format!("function \"{}\"", builtin.name());
        let args = self.builtin_args(&what, builtin.params(), args)?;
        if matches!(builtin, Function::Enum | Function::EnumCases)
            && let ([Some(Expr::Const(name))], []) =
                (args.positional.as_slice(), args.spread.as_slice())
        {
            functions::check_enum(name, builtin == Function::Enum)?;
        }
        let at = match builtin {
            Function::Include | Function::IncludeOnly => Some(0),
            Function::Block => Some(1),
            _ => None,
        };
        if let Some(Some(template)) = at.and_then(|at| args.positional.get(at)) {
            self.references_in(template);
        }
        if builtin == Function::Attribute {
            return Ok(Expr::Attribute(Box::new(args), line));
        }
        Ok(Expr::Function(builtin, args))
    }

    fn test(&mut self, value: &ast::Expr, test: &[u8], args: &[ast::Arg]) -> R<Expr> {
        self.uses(Kind::Test, test);
        if test == b"defined" && matches!(self.host.find(CallableKind::Test, test)?, Lookup::Own) {
            return self.defined(value);
        }
        let value = self.expr(value)?;
        if let Some((call, _)) = self.user_call(CallableKind::Test, test, args)? {
            return Ok(Expr::UserTest(call, Box::new(value)));
        }
        let Some(builtin) = Test::find(test) else {
            return unknown("test", test);
        };
        let what = format!("test \"{}\"", builtin.name());
        let args = self.builtin_args(&what, builtin.params(), args)?;
        Ok(Expr::Test(builtin, Box::new(value), args))
    }

    fn defined(&mut self, value: &ast::Expr) -> R<Expr> {
        let value = match value {
            // Only asks for it, so nothing has to be there.
            ast::Expr::Name(name, line) => {
                if name == b"_context" {
                    return Ok(Expr::Const(php::bool(true)));
                }
                if matches!(name.as_slice(), b"loop" | b"_parent") {
                    self.context_escapes();
                }
                self.reads_internals |= matches!(name.as_slice(), b"_key" | b"_seq" | b"_iterated");
                match name.as_slice() {
                    b"_self" | b"_charset" => return Ok(Expr::Const(php::bool(true))),
                    _ => Expr::Name(self.text(name), *line),
                }
            }
            ast::Expr::Macro(call) => self.macro_call(call)?,
            ast::Expr::Attr(_) => self.expr(value)?,
            ast::Expr::Call { name, .. } => {
                let call = self.expr(value)?;
                // Of other functions, Twig takes what they return.
                if !matches!(
                    name.as_slice(),
                    b"block" | b"attribute" | b"constant" | b"sw_block"
                ) {
                    return Ok(call);
                }
                call
            }
            _ => return Ok(Expr::Const(php::bool(true))),
        };
        Ok(Expr::Defined(Box::new(value)))
    }
}

/// Printing without escaping does the same with and without the filter `raw`.
fn without_raw(mut value: Expr) -> Expr {
    while let Expr::Filter(Filter::Raw, inner, args) = &mut value
        && args.positional.is_empty()
        && args.spread.is_empty()
    {
        value = std::mem::replace(inner, Expr::Captured);
    }
    value
}

/// Whether this is the function `render_sandboxed`. The strategy that its output
/// is safe for is an argument, which the PHP method does not get.
fn is_sandbox_bridge(call: &Registration) -> bool {
    const CLASS: &str = "Shopware\\PHPExtension\\Twig\\Runtime\\SandboxBridgeRuntime";
    matches!(&call.target, Target::Runtime(class, _) if class == CLASS.as_bytes())
}

fn output_strategy(args: &[ast::Arg]) -> Option<usize> {
    args.iter()
        .enumerate()
        .position(|(at, arg)| match &arg.name {
            Some(name) => plain_name(name) == b"outputstrategy",
            None => at == 2,
        })
}

/// `someName` as `some_name`.
fn snake_case(name: &[u8]) -> Bytes {
    let mut out = Bytes::new();
    for (i, &c) in name.iter().enumerate() {
        let before = i.checked_sub(1).map(|i| name[i]);
        let after = name.get(i + 1);
        let is_start = c.is_ascii_uppercase()
            && before.is_some_and(|before| {
                before.is_ascii_lowercase()
                    || before.is_ascii_digit()
                    || before.is_ascii_uppercase() && after.is_some_and(u8::is_ascii_lowercase)
            });
        if is_start {
            out.push(b'_');
        }
        out.push(c.to_ascii_lowercase());
    }
    out
}

/// A parameter name without the differences that Twig ignores.
fn plain_name(name: &[u8]) -> Vec<u8> {
    name.iter()
        .filter(|&&c| c != b'_')
        .map(u8::to_ascii_lowercase)
        .collect()
}

fn unknown<T>(kind: &str, name: &[u8]) -> R<T> {
    fail(format!("Unknown \"{}\" {kind}.", show(name)))
}
