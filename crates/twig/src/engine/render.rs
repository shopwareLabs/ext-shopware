//! Runs compiled templates.
//!
//! All state of a render lives in its own [`Renderer`]. A PHP function that a
//! template calls may start another render, which gets another `Renderer`.

use std::cell::{Cell, OnceCell, RefCell};
use std::collections::{HashMap, HashSet};
use std::rc::Rc;

use ext_php_rs::types::Zval;
use ext_php_rs::zend::ce;
use syntax::ast::{Bytes, Strategy, Use};

use crate::classes::environment::{self, Environment, TemplateWrapper};
use crate::classes::values::{self, Charset};
use crate::engine::error::{Class, Fail, R, fail, fail_as};
use crate::engine::escape::escape;
use crate::engine::filters::method;
use crate::engine::host;
use crate::engine::ir::*;
use crate::engine::sandbox::{self, Sandbox};
use crate::php::{self, Array};

/// Templates, blocks and macros may nest this deep before the render fails.
/// PHP has no such limit for itself, but here it would exhaust the stack.
const MAX_DEPTH: u32 = 500;

/// Bytes of native stack that nested renders may use. How much one level needs
/// depends on what is in between, like PHP functions that render again. The main
/// thread of PHP usually has 8 MiB.
const MAX_STACK: usize = 4 << 20;

/// Classes of PHP whose elements a sandbox treats like those of an array.
const ARRAY_LIKE: [&str; 11] = [
    "ArrayIterator",
    "ArrayObject",
    "CachingIterator",
    "RecursiveArrayIterator",
    "RecursiveCachingIterator",
    "SplDoublyLinkedList",
    "SplFixedArray",
    "SplObjectStorage",
    "SplQueue",
    "SplStack",
    "WeakMap",
];

/// The renders on one stack.
#[derive(Clone, Copy, Default)]
struct Stack {
    /// The fiber that the stack belongs to, or 0.
    fiber: usize,
    depth: u32,
    /// Where the stack was at the outermost render.
    start: usize,
    /// How much of it renders may use.
    size: usize,
}

thread_local! {
    static STACK: Cell<Stack> = const { Cell::new(Stack { fiber: 0, depth: 0, start: 0, size: 0 }) };
    /// Those of other fibers, which are in the middle of a render.
    static PAUSED: RefCell<Vec<Stack>> = const { RefCell::new(Vec::new()) };
    static STREAMS: RefCell<Vec<usize>> = const { RefCell::new(Vec::new()) };
}

impl Stack {
    fn current() -> Self {
        let last = STACK.get();
        let (fiber, size) = php::fiber();
        if last.fiber == fiber {
            return last;
        }
        PAUSED.with_borrow_mut(|paused| {
            if last.depth > 0 {
                paused.push(last);
            }
            let found = paused.iter().position(|stack| stack.fiber == fiber);
            found.map_or_else(
                || Self {
                    fiber,
                    size: match fiber {
                        0 => MAX_STACK,
                        _ => MAX_STACK.min(size / 8 * 5),
                    },
                    ..Self::default()
                },
                |at| paused.swap_remove(at),
            )
        })
    }
}

struct DepthGuard;

impl DepthGuard {
    fn enter() -> R<Self> {
        let marker = 0u8;
        let here = (&raw const marker).addr();
        let mut stack = Stack::current();
        if stack.depth == 0 {
            stack.start = here;
        }
        if stack.fiber == 0 {
            stack.size = MAX_STACK;
        }
        STACK.set(stack);
        if stack.start.abs_diff(here) > stack.size {
            return fail("Templates are nested too deeply for the stack");
        }
        if stack.depth >= MAX_DEPTH {
            return fail(format!(
                "Templates are nested more than {MAX_DEPTH} levels deep"
            ));
        }
        stack.depth += 1;
        STACK.set(stack);
        Ok(Self)
    }
}

impl Drop for DepthGuard {
    fn drop(&mut self) {
        let mut stack = Stack::current();
        stack.depth = stack.depth.saturating_sub(1);
        STACK.set(stack);
    }
}

/// The fiber of a stream. Only its reader can pause it.
struct StreamFiber;

impl StreamFiber {
    fn enter() -> Self {
        STREAMS.with_borrow_mut(|streams| streams.push(php::fiber().0));
        Self
    }
}

impl Drop for StreamFiber {
    fn drop(&mut self) {
        let fiber = php::fiber().0;
        STREAMS.with_borrow_mut(|streams| streams.retain(|stream| *stream != fiber));
    }
}

/// Whether no other render can run before the current one goes on.
fn is_own_fiber() -> bool {
    let fiber = php::fiber().0;
    fiber == 0 || STREAMS.with_borrow(|streams| streams.contains(&fiber))
}

/// Forgets the depth of renders that PHP aborted with a fatal error.
pub fn reset_depth() {
    STACK.set(Stack::default());
    PAUSED.with_borrow_mut(Vec::clear);
    STREAMS.with_borrow_mut(Vec::clear);
}

#[derive(Debug, Clone, Copy, PartialEq, Eq)]
#[must_use]
pub enum Flow {
    Next,
    /// Leaves this many loops.
    Break(u32),
    Continue,
    Return,
}

/// The imported templates by variable. Imports of the template body are visible
/// in its blocks and macros. Others are only visible where they are.
#[derive(Clone, Default)]
struct Imports {
    shared: Rc<RefCell<HashMap<Bytes, Rc<Template>>>>,
    /// Whether this is a block or a macro. The body itself does not see what it
    /// imports in a captured part of it, as in Twig.
    sees_shared: bool,
    local: HashMap<Bytes, Rc<Template>>,
}

impl Imports {
    fn find(&self, variable: &[u8]) -> Option<Rc<Template>> {
        let local = self.local.get(variable).cloned();
        local.or_else(|| {
            let shared = self.sees_shared.then(|| self.shared.borrow());
            shared?.get(variable).cloned()
        })
    }

    fn for_block(&self) -> Self {
        Self {
            shared: self.shared.clone(),
            sees_shared: true,
            local: HashMap::new(),
        }
    }
}

/// A template and what its blocks need. As in Twig, a block looks for its
/// parent when it needs it, because that can depend on variables.
struct Own {
    template: Rc<Template>,
    imports: Imports,
    /// The blocks from `use`, by the names they have here.
    traits: HashMap<Bytes, BlockRef>,
    /// The parents that were found so far.
    parents: RefCell<Vec<Rc<Own>>>,
}

/// A block of a template, by its position.
type BlockRef = (Rc<Own>, usize);

/// The blocks that `block()` shows, whatever template it is in.
type Shown = HashMap<Bytes, BlockRef>;

impl Own {
    fn find(self: &Rc<Self>, name: &[u8]) -> Option<BlockRef> {
        match self.template.block(name) {
            Some(index) => Some((self.clone(), index)),
            None => self.traits.get(name).cloned(),
        }
    }

    /// Adds the blocks that no other template has replaced.
    fn show(self: &Rc<Self>, shown: Option<Rc<Shown>>) -> Option<Rc<Shown>> {
        if shown.is_none() && !self.template.extends && self.traits.is_empty() {
            return None;
        }
        let mut shown = shown.unwrap_or_default();
        let names = self.template.blocks.iter().map(|block| &block.name);
        for name in names.chain(self.traits.keys()) {
            if !shown.contains_key(name)
                && let Some(block) = self.find(name)
            {
                Rc::make_mut(&mut shown).insert(name.clone(), block);
            }
        }
        Some(shown)
    }
}

#[derive(Clone, Copy)]
struct Loop {
    index0: i64,
    length: Option<i64>,
}

pub struct Frame {
    pub template: Rc<Template>,
    /// Always an array. Shared with the caller until the first write.
    pub context: Zval,
    /// `None` until something needs it.
    own: Option<Rc<Own>>,
    /// `None` when only the blocks of `template` exist.
    shown: Option<Rc<Shown>>,
    /// The position of the running block, for `parent()`.
    current: Option<usize>,
    imports: Imports,
    loops: Vec<Loop>,
    captured: Option<Zval>,
    captures: u32,
    parent: Option<Rc<Template>>,
    /// The running line, for errors of arrow functions that PHP calls.
    line: u32,
}

impl Frame {
    fn new(template: &Rc<Template>, context: Zval) -> Self {
        Self {
            template: template.clone(),
            context,
            own: None,
            shown: None,
            current: None,
            imports: Imports::default(),
            loops: Vec::new(),
            captured: None,
            captures: 0,
            parent: None,
            line: 1,
        }
    }

    /// The same place in the template, without the values of variables.
    pub fn place(&self) -> Self {
        Self {
            own: self.own.clone(),
            shown: self.shown.clone(),
            current: self.current,
            imports: self.imports.clone(),
            loops: self.loops.clone(),
            line: self.line,
            ..Self::new(&self.template, php::null())
        }
    }

    pub fn get(&self, name: &Zval) -> Option<Zval> {
        php::get_name(self.context.array()?, name).map(php::copy)
    }

    pub fn set(&mut self, name: &Zval, value: Zval) {
        if let Some(context) = php::array_mut(&mut self.context) {
            php::set_name(context, name, value);
        }
    }

    fn remove(&mut self, name: &Zval) {
        if let Some(context) = php::array_mut(&mut self.context) {
            php::remove_name(context, name);
        }
    }

    fn restore(&mut self, name: &Zval, value: Option<Zval>) {
        match value {
            Some(value) => self.set(name, value),
            None => self.remove(name),
        }
    }

    /// Gives names their old values. As in Twig, they move to the end of the
    /// context, in the order of the outer one.
    fn restore_all(&mut self, mut names: Vec<(&Zval, Option<Zval>)>, order: &Zval) {
        for (name, _) in &names {
            self.remove(name);
        }
        names.retain(|(_, old)| old.is_some());
        if names.len() > 1
            && let Some(outer) = order.array()
        {
            names.sort_by_cached_key(|(name, _)| {
                php::pairs(outer).position(|(key, _)| php::identical(&key, name))
            });
        }
        for (name, old) in names {
            self.set(name, old.unwrap_or_default());
        }
    }
}

struct Names {
    loop_: Zval,
    /// What `for` keeps in the context for itself.
    seq: Zval,
    key: Zval,
    iterated: Zval,
    varargs: Zval,
    parent: Zval,
}

/// A larger buffer is freed after its use.
const MAX_BUFFER: usize = 64 * 1024;

const PROFILE: &str = "Shopware\\PHPExtension\\Twig\\Profiler\\Profile";

pub struct Renderer<'a> {
    /// The `Twig\Environment` object.
    pub env: &'a Zval,
    pub strict: bool,
    pub charset: Charset,
    out: Vec<u8>,
    target: Target,
    /// How many parts around the current one are kept instead of shown.
    captures: u32,
    /// Whether the template that is being loaded may be one compiled to PHP.
    takes_php: bool,
    /// Whether a template can turn out to extend one compiled to PHP.
    can_restart: bool,
    restart: Restart,
    /// Whether `out` gets what PHP functions print. Then an output buffer of
    /// this render is open, and `output_level` is its number.
    is_buffered: bool,
    output_level: i32,
    /// Whether to open output buffers at all.
    can_buffer: bool,
    /// Reused to put strings together.
    buffer: Vec<u8>,
    names: Names,
    /// Every loaded template has the globals already, except the first.
    globals: Zval,
    /// What `return` gave in the running macro.
    returned: Option<Zval>,
    pub sandbox: Sandbox,
    profilers: Vec<Zval>,
    /// The `CoreExtension`, once it is needed. A set that is in use keeps it.
    pub core: OnceCell<Option<Zval>>,
}

/// A template that extends one compiled to PHP has to be compiled to PHP too.
/// That shows when it runs, but before it has printed anything.
#[derive(PartialEq, Eq)]
enum Restart {
    No,
    /// The `extends` of this template needs it.
    Asked(*const Template),
    /// Only templates that extend each other are in between.
    Now,
}

/// Where a render puts its text.
enum Target {
    /// It stays in `out`.
    Text,
    /// The output of PHP, right away.
    Output,
    /// The object that gives the parts of a stream to who reads it.
    Stream(Zval),
}

pub fn render(
    env: &Zval,
    template: &Rc<Template>,
    context: Zval,
    block: Option<&[u8]>,
) -> R<Vec<u8>> {
    let mut renderer = Renderer::new(env)?;
    let ((), text) = renderer.buffered(|r| r.show(template, context, block))?;
    Ok(text)
}

/// Prints a template or one of its blocks.
pub fn display(env: &Zval, template: &Rc<Template>, context: Zval, block: Option<&[u8]>) -> R<()> {
    let mut renderer = Renderer::new(env)?;
    renderer.target = Target::Output;
    renderer.show(template, context, block)
}

/// Gives each part of the text to a stream, which may never come back for more.
pub fn stream(
    env: &Zval,
    template: &Rc<Template>,
    context: Zval,
    block: Option<&[u8]>,
    stream: Zval,
) -> R<()> {
    let mut renderer = Renderer::new(env)?;
    let _fiber = StreamFiber::enter();
    renderer.can_buffer = !Environment::from(env)?.use_yield;
    renderer.target = Target::Stream(stream);
    renderer.show(template, context, block)
}

enum Search {
    Found(BlockRef, Option<Rc<Shown>>),
    /// The template that was searched last.
    Missing(Rc<Own>),
}

impl Renderer<'_> {
    fn show(&mut self, template: &Rc<Template>, context: Zval, block: Option<&[u8]>) -> R<()> {
        if matches!(self.target, Target::Text) {
            self.out
                .reserve(template.source.zend_str().map_or(0, |s| s.len()) * 2);
        }
        let context = self.with_globals(context);
        match block {
            None => self.display(template, context, None, None),
            Some(name) => {
                let mut frame = self.block_frame(template, context)?;
                self.block(&mut frame, name)
                    .map_err(|e| e.raised_at(template, 0))
            }
        }
    }
}

/// The names of all blocks of a template and its parents.
/// Loads what a template uses. As in Twig, a template cannot be loaded if a
/// block that it uses is missing.
pub fn check_uses(env: &Zval, template: &Rc<Template>) -> R<()> {
    if !template.uses.is_empty() {
        let mut renderer = Renderer::new(env)?;
        let imports = Frame::new(template, Environment::array()).imports;
        renderer.own(template, &imports)?;
    }
    Ok(())
}

pub fn block_names(env: &Zval, template: &Rc<Template>, context: &Zval) -> R<Vec<(i64, Bytes)>> {
    let mut renderer = Renderer::new(env)?;
    let context = renderer.with_globals(context.shallow_clone());
    // In the order of Twig: from a template to its parent, and within each what
    // it uses first.
    let mut names = Vec::new();
    let mut size = 0;
    let mut own = renderer.block_frame(template, context.shallow_clone())?.own;
    let mut depth = Vec::new();
    while let Some(at) = own {
        depth.push(DepthGuard::enter()?);
        renderer.declared_blocks(&at.template, &mut names)?;
        if size == 0 {
            size = names.len();
        }
        own = renderer.own_parent(&at, &context)?;
    }
    // The keys have gaps where a template replaces a block of its parent.
    let inherited = names.split_off(size);
    let mut seen = HashSet::new();
    let inherited = inherited
        .into_iter()
        .filter(|name| seen.insert(name.clone()));
    let mut out: Vec<_> = (0..).zip(names.iter().cloned().chain(inherited)).collect();
    let mut seen = HashSet::new();
    out.retain(|(_, name)| seen.insert(name.clone()));
    Ok(out)
}

/// Runs an arrow function that was passed around as a value.
pub fn call_arrow(
    env: &Zval,
    arrow: &Arrow,
    frame: &mut Frame,
    args: &[Zval],
    sandboxed: bool,
) -> R<Zval> {
    let _depth = DepthGuard::enter()?;
    let mut renderer = Renderer::new(env)?;
    let _section = sandboxed.then(|| renderer.sandbox.depth.enter());
    let template = frame.template.clone();
    renderer
        .within(&template, |r| r.run_arrow(frame, arrow, args))
        .map_err(|e| e.at(&frame.template, frame.line))
}

/// The body of a tag that the program runs through a closure.
pub struct Section {
    body: Rc<Vec<Stmt>>,
    /// `None` while the body runs and once its tag has ended.
    state: RefCell<Option<SectionState>>,
}

struct SectionState {
    frame: Frame,
    text: Vec<u8>,
    flow: Flow,
    returned: Option<Zval>,
}

/// Runs the body of a tag for the program.
pub fn call_section(env: &Zval, section: &Section) -> R<()> {
    let Some(mut state) = section.state.take() else {
        return fail("The body of a tag can only run while the program handles the tag.");
    };
    let result = DepthGuard::enter().and_then(|_depth| {
        let mut renderer = Renderer::new(env)?;
        let template = state.frame.template.clone();
        let frame = &mut state.frame;
        let (text, flow) =
            renderer.capture(|r| r.within(&template, |r| r.exec(frame, &section.body)))?;
        state.text.extend(text);
        state.flow = flow;
        state.returned = renderer.returned.take();
        Ok(())
    });
    section.state.replace(Some(state));
    result
}

impl<'a> Renderer<'a> {
    fn new(env: &'a Zval) -> R<Self> {
        let globals = environment::globals(env)?;
        let environment = Environment::from(env)?;
        Ok(Self {
            core: OnceCell::new(),
            env,
            strict: environment.strict,
            charset: environment.charset.clone(),
            profilers: environment.profilers.iter().map(php::copy).collect(),
            out: Vec::new(),
            target: Target::Text,
            captures: 0,
            takes_php: false,
            can_restart: environment.has_callbacks,
            restart: Restart::No,
            is_buffered: false,
            output_level: 0,
            // The buffers of all fibers are on one stack, so those of renders
            // that take turns would get mixed up.
            can_buffer: !environment.use_yield && is_own_fiber(),
            buffer: Vec::new(),
            names: Names {
                loop_: php::string("loop"),
                seq: php::string("_seq"),
                key: php::string("_key"),
                iterated: php::string("_iterated"),
                varargs: php::string("varargs"),
                parent: php::string("_parent"),
            },
            globals,
            returned: None,
            sandbox: Sandbox::new(
                sandbox::policy(&environment.policy),
                environment.sandbox_depth.clone(),
            ),
        })
    }
}

// Templates and blocks.
impl Renderer<'_> {
    /// Adds the globals the context does not define itself.
    fn with_globals(&self, context: Zval) -> Zval {
        with_globals(&self.globals, context)
    }

    /// Runs something with an output buffer of its own.
    fn buffered<T>(&mut self, inner: impl FnOnce(&mut Self) -> R<T>) -> R<(T, Vec<u8>)> {
        let outer = std::mem::take(&mut self.out);
        let state = (self.is_buffered, self.output_level);
        let buffer = self.can_buffer.then(php::Buffer::start);
        (self.is_buffered, self.output_level) = (buffer.is_some(), php::output_level());
        let result = inner(self);
        (self.is_buffered, self.output_level) = state;
        let mut text = std::mem::replace(&mut self.out, outer);
        let result = result?;
        if let Some(buffer) = buffer {
            buffer.finish(&mut text);
        }
        Ok((result, text))
    }

    /// Whether a PHP function left an output buffer open. It has to get what
    /// follows, until another function closes it.
    fn is_diverted(&self) -> bool {
        self.is_buffered && php::output_level() > self.output_level
    }

    /// Takes over what PHP functions have printed since the last part.
    fn sync(&mut self) {
        if self.is_buffered && !self.is_diverted() {
            php::take_output(&mut self.out);
        }
    }

    /// Adds a part to the text.
    fn write(&mut self, add: impl FnOnce(&mut Self) -> R<()>) -> R<()> {
        self.sync();
        let start = self.out.len();
        add(self)?;
        if self.is_diverted() {
            php::echo(&self.out.split_off(start));
        }
        if self.captures > 0 {
            return Ok(());
        }
        match &self.target {
            Target::Text => {}
            Target::Output => {
                php::echo(&self.out);
                self.out.clear();
            }
            Target::Stream(stream) => {
                let part = php::string(&self.out);
                self.out.clear();
                let more = match php::object(stream) {
                    Some(stream) => php::call_method(stream, "part", &[part])?,
                    None => None,
                };
                if !more.is_some_and(|more| php::truthy(&more)) {
                    // Ends the render without an exception, like `exit`.
                    return Err(Fail::Thrown);
                }
            }
        }
        Ok(())
    }

    /// Gives what was printed instead of showing it.
    pub fn capture<T>(&mut self, inner: impl FnOnce(&mut Self) -> R<T>) -> R<(Vec<u8>, T)> {
        self.captures += 1;
        let result = if self.is_buffered && !self.is_diverted() {
            self.sync();
            let outer = std::mem::take(&mut self.out);
            let result = inner(self);
            self.sync();
            let text = std::mem::replace(&mut self.out, outer);
            result.map(|result| (text, result))
        } else {
            self.buffered(inner).map(|(result, text)| (text, result))
        };
        self.captures -= 1;
        result
    }

    /// Like [`Self::capture`], but leaves what PHP functions print where it is.
    fn suppress<T>(&mut self, inner: impl FnOnce(&mut Self) -> R<T>) -> R<(Vec<u8>, T)> {
        self.captures += 1;
        let is_buffered = std::mem::replace(&mut self.is_buffered, false);
        let outer = std::mem::take(&mut self.out);
        let result = inner(self);
        let text = std::mem::replace(&mut self.out, outer);
        self.is_buffered = is_buffered;
        self.captures -= 1;
        Ok((text, result?))
    }

    fn display(
        &mut self,
        template: &Rc<Template>,
        context: Zval,
        shown: Option<Rc<Shown>>,
        child: Option<Rc<Own>>,
    ) -> R<()> {
        let _depth = DepthGuard::enter()?;
        if !template.by_php.is_null() {
            let text = self.run_by_php(&template.by_php, "render", &[context])?;
            return self.write(|r| {
                r.out
                    .extend_from_slice(php::bytes(&text).unwrap_or_default());
                Ok(())
            });
        }
        let is_first = child.is_none() && shown.is_none();
        if !(self.can_restart && is_first && template.extends) {
            return self.within(template, |r| {
                r.display_template(template, context, shown, child)
            });
        }
        let start = context.shallow_clone();
        self.restart = Restart::No;
        let result = self.within(template, |r| {
            r.display_template(template, context, shown, child)
        });
        if result.is_ok() || self.restart != Restart::Now {
            return result;
        }
        self.restart = Restart::No;
        if matches!(result, Err(Fail::Thrown | Fail::Placed)) {
            drop(php::take_exception());
        }
        let template = Rc::new(environment::load_again(self.env, template)?);
        self.display(&template, start, None, None)
    }

    /// Runs code of a template, which may only be in a sandbox because of a
    /// `SourcePolicyInterface`.
    fn within<T>(
        &mut self,
        template: &Rc<Template>,
        inner: impl FnOnce(&mut Self) -> R<T>,
    ) -> R<T> {
        if !self.sandbox.has_source_policy() {
            return inner(self);
        }
        let is_on = self.sandbox.is_source_sandboxed(template)?;
        let outer = self.sandbox.by_source.replace(is_on);
        let result = inner(self);
        self.sandbox.by_source.set(outer);
        result
    }

    fn display_template(
        &mut self,
        template: &Rc<Template>,
        context: Zval,
        shown: Option<Rc<Shown>>,
        child: Option<Rc<Own>>,
    ) -> R<()> {
        self.check_template(template)?;
        let profiles = self.enter(template, "template", &template.name)?;
        let mut frame = Frame::new(template, context);
        if child.is_some() || template.extends || !template.uses.is_empty() {
            let own = self.own(template, &frame.imports)?;
            if let Some(child) = child {
                child.parents.borrow_mut().insert(0, own.clone());
            }
            frame.shown = own.show(shown);
            frame.own = Some(own);
        }
        if !template.extends {
            // `return` ends only this template.
            let _ = self.exec(&mut frame, &template.body)?;
            return self.leave(profiles, true);
        }
        let run = self.suppress(|r| r.exec(&mut frame, &template.body));
        if run.is_err() && self.restart == Restart::Asked(Rc::as_ptr(template)) {
            self.restart = Restart::Now;
            self.leave(profiles, true)?;
            return run.map(|_| ());
        }
        let (printed, _) = run?;
        match frame.parent.take() {
            Some(parent) => {
                let Frame {
                    context,
                    shown,
                    own,
                    ..
                } = frame;
                self.display(&parent, context, shown, own)?;
            }
            // A conditional `extends` that did not apply.
            None => self.write(|r| {
                r.out.extend_from_slice(&printed);
                Ok(())
            })?,
        }
        self.leave(profiles, true)
    }

    /// Tells the profilers that something starts. Empty without a profiler.
    fn enter(&self, template: &Template, kind: &str, name: &[u8]) -> R<Vec<(Zval, Zval)>> {
        let mut profiles = Vec::new();
        for profiler in self.profilers.iter().rev() {
            let args = [
                php::string(&template.name),
                php::string(kind),
                php::string(name),
            ];
            let profile = php::new_object(PROFILE, &args)?;
            method(profiler, "enter", &[profile.shallow_clone()])?;
            profiles.push((php::copy(profiler), profile));
        }
        Ok(profiles)
    }

    /// In the order of Twig, whose code for templates does not nest.
    fn leave(&self, mut profiles: Vec<(Zval, Zval)>, is_template: bool) -> R<()> {
        if !is_template {
            profiles.reverse();
        }
        for (profiler, profile) in profiles {
            method(&profiler, "leave", &[profile])?;
        }
        Ok(())
    }

    fn own(&mut self, template: &Rc<Template>, imports: &Imports) -> R<Rc<Own>> {
        let mut traits = HashMap::new();
        for item in &template.uses {
            let _depth = DepthGuard::enter()?;
            // Of several templates with the same block, the last one wins.
            traits.extend(
                self.used_blocks(item)
                    .map_err(|e| e.at(template, item.line))?,
            );
        }
        Ok(Rc::new(Own {
            template: template.clone(),
            imports: imports.for_block(),
            traits,
            parents: RefCell::default(),
        }))
    }

    fn load_used(&mut self, item: &Use) -> R<Rc<Template>> {
        if !item.hierarchy {
            return self.load(&item.name);
        }
        match environment::resolve_hierarchy(self.env, &item.name, None)? {
            Some(name) => self.load(&name),
            None => not_defined(&item.name),
        }
    }

    fn used_blocks(&mut self, item: &Use) -> R<Shown> {
        let used = self.load_used(item)?;
        self.check_use(&used)?;
        // Twig ignores text and `flush`.
        let is_empty = |op: &Op| {
            matches!(op, Op::Text(_) | Op::Block(_) | Op::Flush)
                || matches!(op, Op::Group(b) if b.is_empty())
        };
        if used.extends
            || !used.macros.is_empty()
            || !used.body.iter().all(|stmt| is_empty(&stmt.op))
        {
            return fail(format!(
                "Template \"{}\" cannot be used as a trait",
                syntax::show(&item.name)
            ));
        }
        let own = self.own(&used, &Imports::default())?;
        let mut blocks = own.traits.clone();
        for block in used.blocks.iter() {
            blocks.extend(
                own.find(&block.name)
                    .map(|found| (block.name.clone(), found)),
            );
        }
        // One after the other, as in Twig: a block that gets the name of
        // another one replaces it, and its own name removes it.
        for (name, alias) in &item.renames {
            let Some(block) = blocks.get(name).cloned() else {
                return fail(format!(
                    "Block \"{}\" is not defined in trait \"{}\"",
                    syntax::show(name),
                    syntax::show(&item.name)
                ));
            };
            blocks.insert(alias.clone(), block);
            blocks.remove(name);
        }
        Ok(blocks)
    }

    /// The names of the blocks that a template uses, then those of its own.
    fn declared_blocks(&mut self, template: &Template, names: &mut Vec<Bytes>) -> R<()> {
        for item in &template.uses {
            let _depth = DepthGuard::enter()?;
            let used = self.load_used(item)?;
            let mut theirs = Vec::new();
            self.declared_blocks(&used, &mut theirs)?;
            for (name, alias) in &item.renames {
                if let Some(at) = theirs.iter().position(|n| n == name) {
                    match theirs.contains(alias) {
                        true => drop(theirs.remove(at)),
                        false => {
                            theirs.remove(at);
                            theirs.push(alias.clone());
                        }
                    }
                }
            }
            names.append(&mut theirs);
        }
        names.extend(template.blocks.iter().map(|b| b.name.clone()));
        Ok(())
    }

    /// A frame that can only show blocks.
    fn block_frame(&mut self, template: &Rc<Template>, context: Zval) -> R<Frame> {
        self.check_template(template)?;
        let mut frame = Frame::new(template, context);
        frame.own = Some(self.own(template, &frame.imports)?);
        Ok(frame)
    }

    /// The parent of a template for these variables.
    fn parent_of(
        &mut self,
        template: &Rc<Template>,
        imports: &Imports,
        context: &Zval,
    ) -> R<Option<Rc<Template>>> {
        if !template.extends {
            return Ok(None);
        }
        self.check_template(template)?;
        let mut child = Frame::new(template, context.shallow_clone());
        child.imports = imports.clone();
        self.prepare(&mut child, &template.body)?;
        Ok(child.parent.take())
    }

    fn own_parent(&mut self, own: &Own, context: &Zval) -> R<Option<Rc<Own>>> {
        if own.template.has_fixed_parent
            && let Some(parent) = own.parents.borrow().first()
        {
            return Ok(Some(parent.clone()));
        }
        let Some(parent) = self.parent_of(&own.template, &own.imports, context)? else {
            return Ok(None);
        };
        let is_it = |known: &&Rc<Own>| Rc::ptr_eq(&known.template, &parent);
        if let Some(known) = own.parents.borrow().iter().find(is_it) {
            return Ok(Some(known.clone()));
        }
        let parent = self.own(&parent, &Imports::default())?;
        own.parents.borrow_mut().push(parent.clone());
        Ok(Some(parent))
    }

    /// Runs only what decides about the parent.
    fn prepare(&mut self, frame: &mut Frame, body: &[Stmt]) -> R<()> {
        for stmt in body {
            match &stmt.op {
                Op::Group(body) => self.prepare(frame, body)?,
                Op::Extends { .. } | Op::HierarchyExtends(_) => {
                    let _ = self
                        .stmt(frame, &stmt.op, stmt.line)
                        .map_err(|e| e.at(&frame.template, stmt.line))?;
                }
                _ => {}
            }
        }
        Ok(())
    }

    fn own_of(&mut self, frame: &mut Frame) -> R<Rc<Own>> {
        if let Some(own) = &frame.own {
            return Ok(own.clone());
        }
        let own = self.own(&frame.template, &frame.imports)?;
        frame.own = Some(own.clone());
        Ok(own)
    }

    /// Finds a block in a template or its parents, and what it can show then.
    fn find_block(
        &mut self,
        mut own: Rc<Own>,
        mut shown: Option<Rc<Shown>>,
        name: &[u8],
        context: &Zval,
    ) -> R<Search> {
        let mut depth = Vec::new();
        loop {
            shown = own.show(shown);
            if let Some(block) = own.find(name) {
                return Ok(Search::Found(block, shown));
            }
            depth.push(DepthGuard::enter()?);
            match self.own_parent(&own, context)? {
                Some(parent) => own = parent,
                None => return Ok(Search::Missing(own)),
            }
        }
    }

    fn search(&mut self, frame: &mut Frame, name: &[u8]) -> R<Search> {
        let shown = frame.shown.clone();
        if let Some(block) = shown.as_ref().and_then(|shown| shown.get(name)) {
            return Ok(Search::Found(block.clone(), shown));
        }
        let own = self.own_of(frame)?;
        self.find_block(own, shown, name, &frame.context)
    }

    /// Prints a block.
    pub fn block(&mut self, frame: &mut Frame, name: &[u8]) -> R<()> {
        match self.search(frame, name)? {
            Search::Found(block, shown) => self.run_block(frame, block, shown),
            Search::Missing(last) => fail(format!(
                "Block \"{}\" on template \"{}\" does not exist",
                syntax::show(name),
                syntax::show(&last.template.name)
            )),
        }
    }

    /// Prints the block that the running one replaces.
    pub fn parent_block(&mut self, frame: &mut Frame) -> R<()> {
        let Some(index) = frame.current else {
            return fail("Calling the \"parent\" function outside of a block is forbidden");
        };
        let template = frame.template.clone();
        let name = &template.blocks[index].name;
        let own = self.own_of(frame)?;
        let shown = frame.shown.clone();
        if let Some((used, index)) = own.traits.get(name) {
            let shown = used.show(shown);
            return self.run_block(frame, (used.clone(), *index), shown);
        }
        let Some(parent) = self.own_parent(&own, &frame.context)? else {
            return fail(format!(
                "The template has no parent and no traits defining the \"{}\" block",
                syntax::show(name)
            ));
        };
        match self.find_block(parent, shown, name, &frame.context)? {
            Search::Found(block, shown) => self.run_block(frame, block, shown),
            Search::Missing(last) => {
                let first = frame.shown.as_ref().and_then(|shown| shown.get(name));
                let first = first.map_or(&template, |(own, _)| &own.template);
                fail(format!(
                    "Block \"{}\" should not call parent() in \"{}\" as the block does not exist in the parent template \"{}\"",
                    syntax::show(name),
                    syntax::show(&first.name),
                    syntax::show(&last.template.name)
                ))
            }
        }
    }

    fn run_block(
        &mut self,
        frame: &Frame,
        (own, index): BlockRef,
        shown: Option<Rc<Shown>>,
    ) -> R<()> {
        let _depth = DepthGuard::enter()?;
        let template = own.template.clone();
        self.within(&template, |r| {
            r.check_template(&template)?;
            let mut inner = Frame::new(&template, frame.context.shallow_clone());
            inner.shown = shown;
            inner.imports = own.imports.clone();
            inner.own = Some(own);
            inner.current = Some(index);
            let block = &template.blocks[index];
            let profiles = r.enter(&template, "block", &block.name)?;
            let _ = r.exec(&mut inner, &block.body)?;
            r.leave(profiles, false)
        })
    }

    pub fn has_block(&mut self, frame: &mut Frame, name: &[u8]) -> R<bool> {
        Ok(matches!(self.search(frame, name)?, Search::Found(..)))
    }

    pub fn block_of(&mut self, template: &Rc<Template>, frame: &Frame) -> R<Frame> {
        self.block_frame(template, frame.context.shallow_clone())
    }

    pub fn parent_block_text(&mut self, frame: &mut Frame) -> R<Zval> {
        let (text, ()) = self.capture(|r| r.parent_block(frame))?;
        Ok(php::string(text))
    }

    // Loading.

    /// Loads a template that shares its blocks with the running one.
    fn load(&mut self, name: &[u8]) -> R<Rc<Template>> {
        environment::load(self.env, name)
    }

    /// Runs a template that was compiled to PHP.
    fn run_by_php(&mut self, object: &Zval, method: &str, args: &[Zval]) -> R<Zval> {
        let extension = environment::sandbox_extension(self.env)?;
        // It looks at its own source for a `SourcePolicyInterface`.
        let is_on = self.sandbox.depth.is_on();
        let _section = match sandbox::of_extension(&extension) {
            Some((_, depth)) if is_on => Some(depth.enter()),
            None if is_on => {
                return fail_as(Class::Security, "Sandbox has no security policy.");
            }
            _ => None,
        };
        crate::engine::filters::method(object, method, args)
    }

    fn source_of(&self, template: &Template) -> R<Zval> {
        crate::engine::error::source_object(&template.source, &template.name, &template.path)
    }

    /// A block of a template that was compiled to PHP.
    pub fn block_by_php(&mut self, frame: &Frame, template: &Template, name: &[u8]) -> R<()> {
        let args = [php::string(name), frame.context.shallow_clone()];
        let text = self.run_by_php(&template.by_php, "renderblock", &args)?;
        self.write(|r| {
            r.out
                .extend_from_slice(php::bytes(&text).unwrap_or_default());
            Ok(())
        })
    }

    pub fn has_block_by_php(&mut self, frame: &Frame, template: &Template, name: &[u8]) -> R<bool> {
        let args = [php::string(name), frame.context.shallow_clone()];
        Ok(php::truthy(&self.run_by_php(
            &template.by_php,
            "hasblock",
            &args,
        )?))
    }

    /// Like [`Self::resolve`], for a template that only gives text. That can be
    /// one that has to be compiled to PHP.
    pub fn resolve_any(
        &mut self,
        value: &Zval,
        hierarchy: bool,
        ignore_missing: bool,
    ) -> R<Option<Rc<Template>>> {
        let outer = std::mem::replace(&mut self.takes_php, true);
        let result = self.resolve(value, hierarchy, ignore_missing);
        self.takes_php = outer;
        result
    }

    /// Resolves the name, wrapper or list of names given to `include`.
    pub fn resolve(
        &mut self,
        value: &Zval,
        hierarchy: bool,
        ignore_missing: bool,
    ) -> R<Option<Rc<Template>>> {
        if let Some(names) = value.array() {
            let names: Vec<_> = php::pairs(names).map(|(_, v)| php::copy(v)).collect();
            if let [name] = names.as_slice() {
                if name.is_array() {
                    php::text_parameter(name, TEMPLATE_NAME)?;
                }
                return self.resolve(name, hierarchy, ignore_missing);
            }
            let class = environment::loader_class(self.env)?;
            let exists = format!("{class}::exists(): Argument #1 ($name)");
            for name in &names {
                if !TemplateWrapper::owned(self.env, name)? {
                    php::text_parameter(name, &exists)?;
                }
                if let Some(found) = self.resolve(name, hierarchy, true)? {
                    return Ok(Some(found));
                }
            }
            if ignore_missing {
                return Ok(None);
            }
            let names = names
                .iter()
                .map(php::to_bytes)
                .collect::<R<Vec<_>>>()?
                .join(&b"\", \""[..]);
            return fail_as(
                Class::Loader,
                format!(
                    "Unable to find one of the following templates: \"{}\".",
                    syntax::show(&names)
                ),
            );
        }
        if let Some(template) = TemplateWrapper::loaded(self.env, value)? {
            return Ok(Some(template));
        }
        let mut name = php::to_bytes(&php::text_parameter(value, TEMPLATE_NAME)?)?;
        if hierarchy {
            match environment::resolve_hierarchy(self.env, &name, None)? {
                Some(found) => name = found,
                None if ignore_missing => return Ok(None),
                None => return not_defined(&name),
            }
        }
        let loaded = match self.takes_php {
            true => environment::load_any(self.env, &name),
            false => environment::load(self.env, &name),
        };
        match loaded {
            Err(e) if ignore_missing && e.is_missing_template() => Ok(None),
            result => result.map(Some),
        }
    }

    /// Renders a template that shares nothing with the running one.
    pub fn template_text(&mut self, template: &Rc<Template>, context: Zval) -> R<Vec<u8>> {
        let context = self.with_globals(context);
        Ok(self
            .capture(|r| r.display(template, context, None, None))?
            .0)
    }

    /// The context of a template that `include` shows.
    fn include_context(&mut self, frame: &Frame, vars: Option<&Zval>, only: bool) -> R<Zval> {
        if only {
            let vars = match vars {
                Some(vars) if vars.is_array() => vars.shallow_clone(),
                Some(vars) if crate::engine::filters::is_iterable(vars) => {
                    crate::engine::filters::to_array(vars)?
                }
                Some(vars) => {
                    return Err(values::type_error(&format!(
                        "The variables of an included template must be of type array, {} given",
                        kind(vars)
                    )));
                }
                None => php::array(Array::new()),
            };
            return Ok(self.with_globals(vars));
        }
        let context = frame.context.shallow_clone();
        match vars {
            Some(vars) if vars.is_array() => php::call("array_merge", &[context, php::copy(vars)]),
            Some(vars) if crate::engine::filters::is_iterable(vars) => {
                let mut out = context;
                crate::engine::filters::merge_traversable(&mut out, vars, "merge")?;
                Ok(out)
            }
            Some(vars) => fail(format!(
                "The \"merge\" filter expects a sequence or a mapping, got \"{}\" for argument 2",
                kind(vars)
            )),
            None => Ok(context),
        }
    }

    fn include(&mut self, frame: &mut Frame, include: &Include) -> R<()> {
        if let Some(template) = &include.embedded {
            if include.ignore_missing {
                let mut child = Frame::new(template, frame.context.shallow_clone());
                match self.prepare(&mut child, &template.body) {
                    Err(e) if e.is_missing_template() => return Ok(()),
                    // It is there, and `display` finds out the same.
                    Err(_) if matches!(self.restart, Restart::Asked(_)) => {}
                    result => result?,
                }
            }
            let vars = self.include_vars(frame, include)?;
            let context = self.include_context(frame, vars.as_ref(), include.only)?;
            return self.display(template, context, None, None);
        }
        let template = self.eval_text(frame, &include.template)?;
        let Some(template) =
            self.resolve_any(&template, include.hierarchy, include.ignore_missing)?
        else {
            return Ok(());
        };
        let vars = self.include_vars(frame, include)?;
        let context = self.include_context(frame, vars.as_ref(), include.only)?;
        self.display(&template, context, None, None)
    }

    fn include_vars(&mut self, frame: &mut Frame, include: &Include) -> R<Option<Zval>> {
        let vars = include.vars.as_ref();
        vars.map(|vars| self.eval(frame, vars)).transpose()
    }

    // Macros.

    fn call_macro(&mut self, frame: &mut Frame, call: &MacroCall) -> R<Zval> {
        let name = self.eval_text(frame, &call.name)?;
        let name = php::to_bytes(&name)?;
        let given = self.array(frame, &call.args)?;
        let start = self.macro_source(frame, call)?;
        if !start.by_php.is_null() {
            let macros = method(&start.by_php, "getmacronamespace", &[])?;
            let args = [
                php::string(&name),
                given,
                frame.context.shallow_clone(),
                php::int(call.line.into()),
                self.source_of(&frame.template)?,
            ];
            return self.run_by_php(&macros, "call", &args);
        }
        let mut found = self.find_macro(frame, &start, &name, true)?;
        if found.is_none()
            && let Some(bare) = name.strip_prefix(b"macro_")
        {
            found = self.find_macro(frame, &start, bare, true)?;
            if found.is_some() {
                let (bare, name) = (syntax::show(bare), syntax::show(&name));
                php::deprecate(&format!(
                    "Since twig/twig 3.29: Calling the macro \"{bare}\" via the \"macro_\"-prefixed name \"{name}\" is deprecated; pass the bare macro name to \"{MACRO_REFERENCE}\" instead."
                ))?;
            }
        }
        let Some((template, index)) = found else {
            return fail(format!(
                "Macro \"{}\" is not defined in template \"{}\"",
                syntax::show(&name),
                syntax::show(&start.name)
            ));
        };
        let _depth = DepthGuard::enter()?;
        self.within(&template, |r| {
            r.run_macro(frame, &template, index, &given, call.line)
        })
    }

    fn run_macro(
        &mut self,
        frame: &Frame,
        template: &Rc<Template>,
        index: usize,
        given: &Zval,
        line: u32,
    ) -> R<Zval> {
        self.check_template(template)?;
        let item = &template.macros[index];
        let given = given.array().into_iter().flat_map(php::pairs);
        let given: Vec<_> = given.map(|(key, value)| (key, php::copy(value))).collect();
        self.check_macro_args(frame, item, &given, line)?;

        let mut inner = Frame::new(template, php::array(Array::new()));
        // A macro sees the imports of its own template only.
        if Rc::ptr_eq(template, &frame.template) {
            inner.imports = frame.imports.for_block();
        }
        let (named, positional): (Vec<_>, Vec<_>) =
            given.into_iter().partition(|(key, _)| key.is_string());
        let mut positional = positional.into_iter().map(|(_, value)| value);
        let mut named: Vec<_> = named.into_iter().map(Some).collect();
        for (param, default) in &item.params {
            let mut take_named = || {
                let is_it = |n: &&mut Option<(Zval, Zval)>| {
                    n.as_ref()
                        .is_some_and(|(key, _)| php::identical(key, param))
                };
                let found = named.iter_mut().find(is_it)?;
                found.take().map(|(_, value)| value)
            };
            let value = match (positional.next().or_else(&mut take_named), default) {
                (Some(value), _) => value,
                (None, Some(default)) => self
                    .eval(&mut inner, default)
                    .map_err(|e| e.at(template, item.line))?,
                (None, None) => php::null(),
            };
            inner.set(param, value);
        }
        let mut rest = Array::new();
        positional.for_each(|value| php::push(&mut rest, value));
        for (key, value) in named.into_iter().flatten() {
            php::set_name(&mut rest, &key, value);
        }
        let bucket = item.variadic.as_ref().unwrap_or(&self.names.varargs);
        inner.set(bucket, php::array(rest));
        inner.context = self.with_globals(inner.context);
        let outer = self.returned.take();
        let result = self.capture(|r| {
            let profiles = r.enter(template, "macro", &item.name)?;
            let _ = r.exec(&mut inner, &item.body)?;
            r.leave(profiles, false)
        });
        let returned = std::mem::replace(&mut self.returned, outer);
        let (text, _) = result.map_err(|e| e.at(template, item.line))?;
        match returned {
            Some(value) => Ok(value),
            None => self.captured_text(text),
        }
    }

    /// Complains about arguments that do not fit a macro.
    fn check_macro_args(
        &self,
        frame: &Frame,
        item: &Macro,
        given: &[(Zval, Zval)],
        line: u32,
    ) -> R<()> {
        let count = given.iter().filter(|(key, _)| !key.is_string()).count();
        let position = |key: &Zval| item.params.iter().position(|p| php::identical(&p.0, key));
        let is_given = |param: &Zval| given.iter().any(|(key, _)| php::identical(key, param));
        let name = syntax::show(&item.name);
        let first_named = given.iter().position(|(key, _)| key.is_string());
        if first_named.is_some_and(|at| at < count) {
            return fail(format!(
                "Positional arguments cannot be used after named arguments for macro \"{name}\""
            ));
        }
        for (key, _) in given.iter().filter(|(key, _)| key.is_string()) {
            if position(key).is_some_and(|at| at < count) {
                return fail(format!(
                    "Argument \"{}\" is defined twice for macro \"{name}\"",
                    show(key)
                ));
            }
        }
        let template = syntax::show(&frame.template.name);
        let place = format!("(in \"{template}\" at line {line})");
        for (param, default) in item.params.iter().skip(count) {
            if default.is_none() && !is_given(param) {
                php::deprecate(&format!(
                    "Since twig/twig 3.29: Not passing a value for the \"{}\" argument of macro \"{name}\" is deprecated and the argument will be required in Twig 4.0; give it a default value in the macro definition or pass a value when calling it {place}.",
                    show(param)
                ))?;
            }
        }
        if item.variadic.is_some() {
            return Ok(());
        }
        let advice = "is deprecated and will throw in Twig 4.0; declare a variadic argument (\"...name\") in the macro definition to accept";
        if count > item.params.len() {
            php::deprecate(&format!(
                "Since twig/twig 3.29: Passing more arguments than the macro \"{name}\" accepts {advice} extra arguments {place}."
            ))?;
        }
        for (key, _) in given.iter().filter(|(key, _)| key.is_string()) {
            if position(key).is_none() {
                php::deprecate(&format!(
                    "Since twig/twig 3.29: Passing the unknown named argument \"{}\" to the macro \"{name}\" {advice} it {place}.",
                    show(key)
                ))?;
            }
        }
        Ok(())
    }

    fn has_macro(&mut self, frame: &mut Frame, call: &MacroCall) -> R<bool> {
        let name = self.eval_text(frame, &call.name)?;
        let name = php::to_bytes(&name)?;
        let start = self.macro_source(frame, call)?;
        let shown = syntax::show(&name);
        if !start.by_php.is_null() {
            let macros = method(&start.by_php, "getmacronamespace", &[])?;
            let args = [php::string(&name), frame.context.shallow_clone()];
            return Ok(php::truthy(&self.run_by_php(&macros, "has", &args)?));
        }
        if let Some((template, index)) = self.find_macro(frame, &start, &name, false)? {
            let declared = &template.macros[index].name;
            if *declared != name {
                php::deprecate(&format!(
                    "Since twig/twig 3.29: Testing whether the macro \"{}\" (defined in template \"{}\") is defined as \"{shown}\" is deprecated; macro names will be case-sensitive in Twig 4.0 and this test will return false.",
                    syntax::show(declared),
                    syntax::show(&template.name)
                ))?;
            }
            return Ok(true);
        }
        let Some(bare) = name.strip_prefix(b"macro_") else {
            return Ok(false);
        };
        if self.find_macro(frame, &start, bare, false)?.is_none() {
            return Ok(false);
        }
        php::deprecate(&format!(
            "Since twig/twig 3.29: Testing whether the macro \"{}\" is defined via the \"macro_\"-prefixed name \"{shown}\" is deprecated; pass the bare macro name to \"{MACRO_REFERENCE}\" instead.",
            syntax::show(bare)
        ))?;
        Ok(true)
    }

    /// The template that a macro is called from.
    fn macro_source(&self, frame: &Frame, call: &MacroCall) -> R<Rc<Template>> {
        if call.from == b"_self" {
            return Ok(frame.template.clone());
        }
        match frame.imports.find(&call.from) {
            Some(template) => Ok(template),
            None => fail(format!(
                "Macros imported in the body of template \"{}\" are not available because the body was not rendered; move the \"import\" or \"from\" tag inside the block or the macro that uses it",
                syntax::show(&frame.template.name)
            ))
            .map_err(|e| e.at(&frame.template, call.from_line)),
        }
    }

    /// Finds a macro in a template or in one of its parents.
    fn find_macro(
        &mut self,
        frame: &Frame,
        start: &Rc<Template>,
        name: &[u8],
        is_call: bool,
    ) -> R<Option<(Rc<Template>, usize)>> {
        let mut template = start.clone();
        let mut depth = Vec::new();
        loop {
            let macros = &template.macros;
            if let Some(index) = macros.iter().position(|m| m.name == name) {
                return Ok(Some((template, index)));
            }
            let same = |m: &Macro| m.name.eq_ignore_ascii_case(name);
            if let Some(index) = macros.iter().position(same) {
                if is_call {
                    php::deprecate(&format!(
                        "Since twig/twig 3.29: Calling the macro \"{}\" (defined in template \"{}\") as \"{}\" is deprecated; macro names will be case-sensitive in Twig 4.0.",
                        syntax::show(&macros[index].name),
                        syntax::show(&template.name),
                        syntax::show(name)
                    ))?;
                }
                return Ok(Some((template, index)));
            }
            if !template.extends {
                return Ok(None);
            }
            depth.push(DepthGuard::enter()?);
            match self.parent_of(&template, &Imports::default(), &frame.context)? {
                Some(parent) => template = parent,
                None => return Ok(None),
            }
        }
    }

    fn import(&mut self, frame: &mut Frame, template: &Expr, hierarchy: bool) -> R<Rc<Template>> {
        if matches!(template, Expr::SelfName) {
            return Ok(frame.template.clone());
        }
        let value = self.eval_text(frame, template)?;
        match self.resolve_any(&value, hierarchy, false)? {
            Some(template) => Ok(template),
            None => fail("The template to import does not exist"),
        }
    }
}

/// What gets the name of a template in Twig, for messages.
const TEMPLATE_NAME: &str =
    "Shopware\\PHPExtension\\Twig\\Environment::getTemplateClass(): Argument #1 ($name)";

/// A class of Twig that has no counterpart here, for messages.
const MACRO_REFERENCE: &str = "Twig\\Node\\Expression\\MacroReferenceExpression";

pub fn not_defined<T>(name: &[u8]) -> R<T> {
    let name = syntax::show(name);
    fail_as(
        Class::Loader,
        format!("Template \"{name}\" is not defined."),
    )
}

pub fn with_globals(globals: &Zval, mut context: Zval) -> Zval {
    for (name, value) in globals.array().into_iter().flat_map(php::pairs) {
        let missing = context
            .array()
            .is_some_and(|c| php::get(c, &name).is_none());
        if missing && let Some(array) = php::array_mut(&mut context) {
            // A key of an array is always a valid key.
            let _ = php::set(array, &name, php::copy(value));
        }
    }
    context
}

// Statements.
impl Renderer<'_> {
    fn exec(&mut self, frame: &mut Frame, body: &[Stmt]) -> R<Flow> {
        for stmt in body {
            frame.line = stmt.line;
            match self.stmt(frame, &stmt.op, stmt.line) {
                Ok(Flow::Next) => {}
                Ok(flow) => return Ok(flow),
                Err(e) => return Err(e.at(&frame.template, stmt.line)),
            }
        }
        Ok(Flow::Next)
    }

    fn stmt(&mut self, frame: &mut Frame, op: &Op, line: u32) -> R<Flow> {
        match op {
            Op::Text(text) => self.write(|r| {
                r.out.extend_from_slice(text);
                Ok(())
            })?,
            Op::Print(value, None) if self.print_block(frame, value)? => {}
            Op::Print(value, escape) => {
                let value = self.eval_text(frame, value)?;
                self.write(|r| r.print(&value, *escape))?;
            }
            Op::If(arms, otherwise) => {
                for (index, (condition, body)) in arms.iter().enumerate() {
                    let is_true = self.truth(frame, condition).map_err(|e| {
                        // Twig knows no line for `elseif`, and takes the last
                        // one before it.
                        let mut before = arms[..index].iter().rev();
                        let found = before.find_map(|(_, body)| last_line(body));
                        e.at(&frame.template, found.unwrap_or(line))
                    })?;
                    if is_true {
                        return self.exec(frame, body);
                    }
                }
                return self.exec(frame, otherwise);
            }
            Op::For(item) => return self.for_(frame, item),
            Op::Set(pairs) => {
                // All values are computed before the first name changes.
                if let [(name, value)] = pairs.as_slice() {
                    let value = self.eval(frame, value)?;
                    frame.set(name, value);
                } else {
                    let values = pairs
                        .iter()
                        .map(|(_, value)| self.eval(frame, value))
                        .collect::<R<Vec<_>>>()?;
                    for ((name, _), value) in pairs.iter().zip(values) {
                        frame.set(name, value);
                    }
                }
            }
            Op::Append(name, parts, line) => {
                let Some(old) = frame.get(name) else {
                    if self.strict {
                        return self.undefined(frame, name, *line);
                    }
                    let value = self.concat(frame, parts)?;
                    frame.set(name, value);
                    return Ok(Flow::Next);
                };
                // Checks the variable first, as if it was evaluated here.
                let mut text = php::to_string(&self.allow_text(old)?)?;
                let more = self.concat(frame, parts)?;
                // Now only `text` refers to the string.
                frame.set(name, php::null());
                php::append(&mut text, &more)?;
                frame.set(name, text);
            }
            Op::SetCapture(name, body) => {
                let (text, flow) = self.captured(frame, body)?;
                if flow != Flow::Next {
                    return Ok(flow);
                }
                frame.set(name, self.captured_text(text)?);
            }
            Op::Apply(body, value, escape) => {
                let (text, flow) = self.captured(frame, body)?;
                if flow != Flow::Next {
                    return Ok(flow);
                }
                let outer = frame.captured.replace(self.captured_text(text)?);
                let value = self.eval_text(frame, value);
                frame.captured = outer;
                self.print(&value?, *escape)?;
            }
            Op::Do(value) => drop(self.eval(frame, value)?),
            Op::Return(value) => {
                if let Some(value) = value {
                    self.returned = Some(self.eval(frame, value)?);
                }
                return Ok(Flow::Return);
            }
            Op::Break(loops) => return Ok(Flow::Break(*loops)),
            Op::Continue => return Ok(Flow::Continue),
            Op::FeatureCall(flag, body) => return self.feature_call(frame, flag, body),
            Op::With {
                vars,
                vars_line,
                only,
                body,
            } => {
                let Some(vars) = vars else {
                    let outer = frame.context.shallow_clone();
                    let flow = self.exec(frame, body);
                    frame.context = outer;
                    return flow;
                };
                let vars = self.eval(frame, vars)?;
                if !crate::engine::filters::is_iterable(&vars) {
                    let error = fail("Variables passed to the \"with\" tag must be a mapping");
                    return error.map_err(|e: Fail| e.at(&frame.template, *vars_line));
                }
                let vars = crate::engine::filters::to_array(&vars)?;
                let context = match only {
                    true => vars,
                    false => with_globals(&frame.context, vars),
                };
                let context = self.with_globals(context);
                let outer = std::mem::replace(&mut frame.context, context);
                let flow = self.exec(frame, body);
                frame.context = outer;
                return flow;
            }
            Op::Include(include) => self.include(frame, include)?,
            Op::Block(name) => {
                // The parent shows the block, unless its text is captured here.
                if frame.parent.is_none() || frame.captures > 0 {
                    self.block(frame, name)?;
                }
            }
            Op::Import {
                template,
                variable,
                is_global,
                hierarchy,
            } => {
                let template = self.import(frame, template, *hierarchy)?;
                let imports = &mut frame.imports;
                if *is_global {
                    let mut shared = imports.shared.borrow_mut();
                    shared.insert(variable.clone(), template.clone());
                }
                imports.local.insert(variable.clone(), template);
            }
            Op::Extends { parent, hierarchy } => {
                let parent = self.eval_text(frame, parent)?;
                if self.can_restart {
                    frame.parent = self.resolve_any(&parent, *hierarchy, false)?;
                    if frame.parent.as_ref().is_some_and(|p| !p.by_php.is_null()) {
                        self.restart = Restart::Asked(Rc::as_ptr(&frame.template));
                        return fail(
                            "The parent has something that only templates compiled to PHP can have; set the option \"native\" to \"false\"",
                        );
                    }
                } else {
                    frame.parent = self.resolve(&parent, *hierarchy, false)?;
                }
            }
            Op::HierarchyExtends(name) => {
                let source = frame.template.name.clone();
                match environment::resolve_hierarchy(self.env, name, Some(&source))? {
                    Some(name) => frame.parent = Some(self.load(&name)?),
                    None => return not_defined(name),
                }
            }
            Op::Deprecated {
                message,
                package,
                version,
            } => {
                let mut text = |value: Option<&Expr>| match value {
                    Some(value) => php::to_bytes(&self.eval_text(frame, value)?),
                    None => Ok(Vec::new()),
                };
                let package = text(package.as_ref())?;
                let version = text(version.as_ref())?;
                let message = text(Some(message))?;
                let mut out = String::new();
                if !package.is_empty() || !version.is_empty() {
                    out = format!(
                        "Since {} {}: ",
                        syntax::show(&package),
                        syntax::show(&version)
                    );
                }
                php::deprecate(&format!(
                    "{out}{} in \"{}\" at line {line}.",
                    syntax::show(&message),
                    syntax::show(&frame.template.name)
                ))?;
            }
            Op::Flush => drop(php::call("flush", &[])?),
            Op::Sandbox(body) => {
                if !self.sandbox.has_policy() {
                    return fail_as(
                        Class::Security,
                        "The \"sandbox\" tag needs a security policy.",
                    );
                }
                let _section = self.sandbox.depth.enter();
                return self.exec(frame, body);
            }
            Op::Group(body) => return self.exec(frame, body),
        }
        Ok(Flow::Next)
    }

    /// Lets the program decide whether and how to run the body.
    fn feature_call(&mut self, frame: &mut Frame, flag: &Zval, body: &Rc<Vec<Stmt>>) -> R<Flow> {
        let callback = Environment::from(self.env)?.feature_call.shallow_clone();
        if callback.is_null() {
            return fail(
                "The \"sw_silent_feature_call\" tag needs the option \"silent_feature_call\", a callable that gets the name of the flag and a closure with the body.",
            );
        }
        let nothing = Frame::new(&frame.template, php::null());
        let section = Rc::new(Section {
            body: body.clone(),
            state: RefCell::new(Some(SectionState {
                frame: std::mem::replace(frame, nothing),
                text: Vec::new(),
                flow: Flow::Next,
                returned: None,
            })),
        });
        let result = values::section(self.env, section.clone())
            .and_then(|run| php::call_value(&callback, &[flag.shallow_clone(), run], None));
        // From now on the closure does nothing, if the program has kept it.
        let state = section.state.take();
        let Some(state) = state else {
            return fail("The body of \"sw_silent_feature_call\" is still running.");
        };
        *frame = state.frame;
        result?;
        self.returned = state.returned.or(self.returned.take());
        self.write(|r| {
            r.out.extend_from_slice(&state.text);
            Ok(())
        })?;
        Ok(state.flow)
    }

    fn captured(&mut self, frame: &mut Frame, body: &[Stmt]) -> R<(Vec<u8>, Flow)> {
        frame.captures += 1;
        let imports = frame.imports.local.clone();
        let result = self.capture(|r| r.exec(frame, body));
        frame.imports.local = imports;
        frame.captures -= 1;
        result
    }

    fn print(&mut self, value: &Zval, strategy: Option<Strategy>) -> R<()> {
        if let Some(strategy) = strategy
            && let Some(value) = self.escaped_by_php(strategy, value)?
        {
            return self.print(&value, None);
        }
        if let Some((text, is_safe)) = values::markup_for(value, strategy) {
            if !is_safe {
                return self.print(&text, strategy);
            }
            self.out
                .extend_from_slice(php::bytes(&text).unwrap_or_default());
            return Ok(());
        }
        match strategy.filter(|_| needs_escape(value)) {
            None => {
                let out = &mut self.out;
                php::with_str(value, |text| out.extend_from_slice(text))
            }
            Some(strategy) => {
                let out = &mut self.out;
                php::with_str(value, |text| escape(strategy, text, out))?
            }
        }
    }

    /// Leaves it to the `EscaperRuntime` if a program added the strategy to it,
    /// or if the program may have told it that objects of a class are safe.
    fn escaped_by_php(&self, strategy: Strategy, value: &Zval) -> R<Option<Zval>> {
        let runtime = match strategy {
            Strategy::Custom(_) => {
                let class = php::string(host::ESCAPER_RUNTIME);
                environment::runtime(self.env, &class)?
            }
            // It converts the text from and to the charset.
            _ if self.charset.is_some() => {
                environment::runtime(self.env, &php::string(host::ESCAPER_RUNTIME))?
            }
            _ if !value.is_object() => return Ok(None),
            _ => match environment::escaper_runtime(self.env)? {
                Some(runtime) => runtime,
                None => return Ok(None),
            },
        };
        let name = php::string(strategy.name());
        let args = [php::copy(value), name, php::null(), php::bool(true)];
        crate::engine::filters::method(&runtime, "escape", &args).map(Some)
    }

    /// Values without text stay as they are. So does `null`, so that a surrounding `??` still sees it.
    fn escaped(&self, strategy: Strategy, value: Zval) -> R<Zval> {
        if let Some(value) = self.escaped_by_php(strategy, &value)? {
            return Ok(value);
        }
        let is_text = |o: php::Object<'_>| o.is_a(ce::stringable());
        if !needs_escape(&value) || php::object(&value).is_some_and(|o| !is_text(o)) {
            return Ok(value);
        }
        if let Some((text, is_safe)) = values::markup_for(&value, Some(strategy)) {
            return if is_safe {
                Ok(value)
            } else {
                self.escaped(strategy, text)
            };
        }
        let mut out = Vec::new();
        php::with_str(&value, |text| escape(strategy, text, &mut out))??;
        Ok(php::string(out))
    }

    fn for_(&mut self, frame: &mut Frame, item: &For) -> R<Flow> {
        // An outer loop keeps its variables in the context. Like all others that
        // the loop hides, they move to the end of it.
        let is_nested = frame.get(&self.names.seq).is_some();
        // Only `loop.parent` and `_parent` can still see the outer context.
        let parent = item
            .parent_in_context
            .then(|| frame.context.shallow_clone());
        let outer_parent = (is_nested || parent.is_some()).then(|| frame.get(&self.names.parent));
        if let Some(parent) = &parent {
            frame.set(&self.names.parent, parent.shallow_clone());
        }
        let mut sequence = self.eval(frame, &item.sequence)?;
        if !crate::engine::filters::is_iterable(&sequence) {
            sequence = php::list([]);
        }
        let internals = (is_nested || item.has_internals).then(|| {
            let names = [&self.names.seq, &self.names.key, &self.names.iterated];
            names.map(|name| frame.get(name))
        });
        if item.has_internals {
            frame.set(&self.names.seq, sequence.shallow_clone());
            if item.has_else {
                frame.set(&self.names.iterated, php::bool(false));
            }
        }
        let mut iter = php::Iter::new(&sequence)?;
        drop(sequence);
        let length = match item.needs_length {
            true => iter.len()?,
            false => None,
        };
        let saved: Vec<_> = item.assigned.iter().map(|name| frame.get(name)).collect();
        let outer_loop = (is_nested && item.needs_length || item.loop_in_context)
            .then(|| frame.get(&self.names.loop_));
        let order = match is_nested || saved.iter().flatten().count() > 1 {
            true => frame.context.shallow_clone(),
            false => php::null(),
        };

        let state = Loop { index0: 0, length };
        frame.loops.push(state);
        let mut ran = false;
        let mut flow = Flow::Next;
        while let Some((key, value)) = iter.next()? {
            if ran && let Some(state) = frame.loops.last_mut() {
                state.index0 += 1;
            }
            ran = true;
            if item.loop_in_context
                && let Some(parent) = &parent
                && let Some(state) = frame.loops.last().copied()
            {
                frame.set(&self.names.loop_, loop_variable(state, parent)?);
            }
            frame.set(&item.value, value);
            if let Some(name) = &item.key {
                frame.set(name, key);
            } else if item.has_internals {
                frame.set(&self.names.key, key);
            }
            if item.has_internals && item.has_else {
                frame.set(&self.names.iterated, php::bool(true));
            }
            flow = match self.exec(frame, &item.body)? {
                Flow::Next | Flow::Continue => continue,
                Flow::Break(1) => Flow::Next,
                Flow::Break(loops) => Flow::Break(loops - 1),
                Flow::Return => Flow::Return,
            };
            break;
        }
        if !ran && !item.otherwise.is_empty() {
            if item.loop_in_context
                && let Some(parent) = &parent
            {
                frame.set(&self.names.loop_, loop_variable(state, parent)?);
            }
            flow = self.exec(frame, &item.otherwise)?;
        }
        frame.loops.pop();

        let mut restored = Vec::new();
        for (name, old) in item.assigned.iter().zip(saved) {
            // A variable that was only assigned in the body keeps its new
            // value if it existed before the loop.
            let is_target = php::identical(name, &item.value)
                || item.key.as_ref().is_some_and(|k| php::identical(name, k));
            if is_target || old.is_none() {
                restored.push((name, old));
            }
        }
        if let Some(outer) = outer_loop {
            restored.push((&self.names.loop_, outer));
        }
        if let Some([seq, key, iterated]) = internals {
            restored.push((&self.names.seq, seq));
            if item.key.is_none() {
                restored.push((&self.names.key, key));
            }
            if item.has_else {
                restored.push((&self.names.iterated, iterated));
            }
        }
        if let Some(outer) = outer_parent {
            restored.push((&self.names.parent, outer));
        }
        frame.restore_all(restored, &order);
        Ok(flow)
    }
}

/// The line that Twig gives to an error after the code of a template.
pub fn last_code_line(template: &Template) -> u32 {
    let in_macro = |m: &Macro| last_line(&m.body).unwrap_or(m.line);
    let in_macros = template.macros.last().map(in_macro);
    in_macros
        .or_else(|| {
            template
                .blocks
                .iter()
                .rev()
                .find_map(|b| last_line(&b.body))
        })
        .or_else(|| last_line(&template.body))
        .unwrap_or(1)
}

/// The line that the last statement in a body has.
fn last_line(body: &[Stmt]) -> Option<u32> {
    // Such a statement has no code.
    let is_empty = |stmt: &&Stmt| matches!(&stmt.op, Op::Group(body) if body.is_empty());
    let last = body.iter().rev().find(|stmt| !is_empty(stmt))?;
    let inner = match &last.op {
        Op::If(arms, otherwise) => {
            let bodies = arms.iter().map(|(_, body)| body).chain([otherwise]);
            bodies.rev().find_map(|body| last_line(body))
        }
        Op::For(item) => last_line(&item.otherwise).or_else(|| last_line(&item.body)),
        Op::SetCapture(_, body) | Op::Apply(body, ..) | Op::Sandbox(body) | Op::Group(body) => {
            last_line(body)
        }
        Op::With { body, .. } => last_line(body),
        _ => None,
    };
    Some(inner.unwrap_or(last.line))
}

fn loop_field(state: Loop, field: LoopField) -> Option<Zval> {
    Some(match field {
        LoopField::Index => php::int(state.index0 + 1),
        LoopField::Index0 => php::int(state.index0),
        LoopField::First => php::bool(state.index0 == 0),
        LoopField::Last => php::bool(state.index0 + 1 == state.length?),
        LoopField::Length => php::int(state.length?),
        LoopField::RevIndex => php::int(state.length? - state.index0),
        LoopField::RevIndex0 => php::int(state.length? - state.index0 - 1),
    })
}

fn loop_variable(state: Loop, parent: &Zval) -> R<Zval> {
    let mut out = Array::with_capacity(8);
    let mut add = |name: &str, value| php::set(&mut out, &php::string(name), value);
    add("parent", parent.shallow_clone())?;
    for (name, field) in [
        ("index0", LoopField::Index0),
        ("index", LoopField::Index),
        ("first", LoopField::First),
        ("revindex0", LoopField::RevIndex0),
        ("revindex", LoopField::RevIndex),
        ("length", LoopField::Length),
        ("last", LoopField::Last),
    ] {
        if let Some(value) = loop_field(state, field) {
            add(name, value)?;
        }
    }
    Ok(php::array(out))
}

/// The arguments of a method call.
#[derive(Clone, Copy, Default)]
pub struct Call<'a> {
    pub args: &'a [Zval],
    pub named: Option<&'a Array>,
}

/// How an attribute is written.
#[derive(Debug, Clone, Copy, PartialEq, Eq)]
pub enum Access {
    /// `a.b`
    Any,
    /// `a.b()`
    Method,
    /// `a[b]`
    Array,
}

/// The value of an attribute.
enum Found {
    Value(Zval),
    Missing,
    /// `?.` ended the chain that it is part of.
    Ended,
}

/// What a missing attribute means.
#[derive(Debug, Clone, Copy, PartialEq, Eq)]
pub enum Missing {
    /// An error in strict mode.
    Fail,
    Ignore,
    /// Only existence matters, so methods are found but not called.
    Probe,
}

/// What a template printed, as the value that Twig makes of it.
impl Renderer<'_> {
    pub fn captured_text(&self, text: Vec<u8>) -> R<Zval> {
        if text.is_empty() {
            Ok(php::string(""))
        } else {
            values::markup(text, self.charset.clone())
        }
    }
}

/// A function given to a filter.
pub enum Func<'a> {
    Arrow(&'a Rc<Arrow>),
    Php(Zval),
    /// No callable. This is an error only when something calls it.
    Wrong(Zval),
}

// Expressions.
impl Renderer<'_> {
    pub fn truth(&mut self, frame: &mut Frame, value: &Expr) -> R<bool> {
        Ok(match value {
            Expr::Not(value) => !self.truth(frame, value)?,
            value => truthy(&self.eval(frame, value)?),
        })
    }

    pub fn eval(&mut self, frame: &mut Frame, value: &Expr) -> R<Zval> {
        Ok(match value {
            Expr::Const(value) => value.shallow_clone(),
            Expr::Name(name, line) => match frame.get(name) {
                Some(value) => value,
                None if !self.strict => php::null(),
                None => return self.undefined(frame, name, *line),
            },
            Expr::Loop(field, line) => {
                let state = frame.loops.last().copied();
                match state.and_then(|state| loop_field(state, *field)) {
                    Some(value) => value,
                    None if !self.strict => php::null(),
                    None => {
                        let error = fail(format!(
                            "Key \"{}\" for sequence/mapping with keys \"parent, index0, index, first\" does not exist",
                            field.name()
                        ));
                        return error.map_err(|e: Fail| e.at(&frame.template, *line));
                    }
                }
            }
            Expr::Context => frame.context.shallow_clone(),
            Expr::Charset => values::charset_name(&self.charset),
            Expr::SelfName => php::string(&frame.template.name),
            Expr::Captured => frame.captured.as_ref().map(php::copy).unwrap_or_default(),
            Expr::List(items) | Expr::Map(items) => self.array(frame, items)?,
            Expr::Not(value) => php::bool(!self.truth(frame, value)?),
            Expr::Neg(value) => {
                let value = self.eval(frame, value)?;
                php::arith(php::Arith::Mul, &value, &php::int(-1))?
            }
            Expr::Pos(value) => {
                let value = self.eval(frame, value)?;
                php::arith(php::Arith::Mul, &value, &php::int(1))?
            }
            Expr::Binary(op, sides) => self.binary(frame, *op, &sides.0, &sides.1)?,
            Expr::Concat(parts) => self.concat(frame, parts)?,
            Expr::Cond(parts) => {
                let branch = if self.truth(frame, &parts.0)? {
                    &parts.1
                } else {
                    &parts.2
                };
                self.eval(frame, branch)?
            }
            Expr::Coalesce(sides) => match self.eval_defined(frame, &sides.0)? {
                Some(value) if !value.is_null() => value,
                _ => self.eval(frame, &sides.1)?,
            },
            Expr::Elvis(sides) => {
                let value = self.eval(frame, &sides.0)?;
                match truthy(&value) {
                    true => value,
                    false => self.eval(frame, &sides.1)?,
                }
            }
            Expr::Attr(attr) => match self.attr(frame, attr, Missing::Fail)? {
                Found::Value(value) => value,
                Found::Missing | Found::Ended => php::null(),
            },
            Expr::Attribute(args, line) => {
                let found = self.attribute_function(frame, args, Missing::Fail);
                let found = found.map_err(|e| e.raised_at(&frame.template, *line))?;
                found.unwrap_or_default()
            }
            Expr::Slice(parts) => {
                let value = self.eval_text(frame, &parts.0)?;
                let start = self.eval_text(frame, &parts.1)?;
                let length = parts
                    .2
                    .as_ref()
                    .map(|l| self.eval_text(frame, l))
                    .transpose()?;
                self.slice(&value, &start, length.as_ref(), false)?
            }
            Expr::Arrow(arrow) => self.arrow_object(frame, arrow)?,
            Expr::Assign(target, value, line) => {
                let value = self.eval(frame, value)?;
                let result = self.assign(frame, target, &value);
                result
                    .map_err(|e| e.raised_at(&frame.template, *line))?
                    .unwrap_or(value)
            }
            Expr::Escape(strategy, value) => {
                let value = self.eval_text(frame, value)?;
                self.escaped(*strategy, value)?
            }
            Expr::Filter(filter, value, args) => self.filter(frame, *filter, value, args)?,
            Expr::Function(function, args) => self.function(frame, *function, args)?,
            Expr::Test(test, value, args) => php::bool(self.test(frame, *test, value, args)?),
            Expr::UserFilter(call, value) => {
                let value = self.eval(frame, value)?;
                self.user_call(frame, call, Some(value))?
            }
            Expr::UserFunction(call) => self.user_call(frame, call, None)?,
            Expr::UserTest(call, value) => {
                let value = self.eval(frame, value)?;
                self.user_call(frame, call, Some(value))?
            }
            Expr::Macro(call) => self
                .call_macro(frame, call)
                .map_err(|e| e.raised_at(&frame.template, call.line))?,
            Expr::Defined(value) => {
                if let Expr::Attr(attr) = &**value {
                    // `?.` ends the test as well.
                    match self.attr(frame, attr, Missing::Probe)? {
                        Found::Value(_) => php::bool(true),
                        Found::Missing => php::bool(false),
                        Found::Ended => php::null(),
                    }
                } else {
                    php::bool(self.is_defined(frame, value)?)
                }
            }
        })
    }

    /// Like [`Self::eval`], for a value that may become a string.
    pub fn eval_text(&mut self, frame: &mut Frame, value: &Expr) -> R<Zval> {
        let value = self.eval(frame, value)?;
        self.allow_text(value)
    }

    /// Like [`Self::eval`], but a missing variable or attribute is `None`.
    pub fn eval_defined(&mut self, frame: &mut Frame, value: &Expr) -> R<Option<Zval>> {
        match value {
            Expr::Name(name, _) => Ok(frame.get(name)),
            Expr::Loop(field, _) => Ok(frame
                .loops
                .last()
                .and_then(|state| loop_field(*state, *field))),
            Expr::Attr(attr) => Ok(match self.attr(frame, attr, Missing::Ignore)? {
                Found::Value(value) => Some(value),
                Found::Missing | Found::Ended => None,
            }),
            Expr::Attribute(args, _) => self.attribute_function(frame, args, Missing::Ignore),
            Expr::Macro(_) => match self.is_defined(frame, value)? {
                true => self.eval(frame, value).map(Some),
                false => Ok(None),
            },
            Expr::Escape(strategy, value) => {
                let value = self.eval_defined(frame, value)?;
                value
                    .map(|value| self.escaped(*strategy, self.allow_text(value)?))
                    .transpose()
            }
            value => self.eval(frame, value).map(Some),
        }
    }

    fn concat(&mut self, frame: &mut Frame, parts: &[Expr]) -> R<Zval> {
        // A part can concatenate too. It then finds an empty buffer here.
        let mut text = std::mem::take(&mut self.buffer);
        text.clear();
        for part in parts {
            let value = self.eval_text(frame, part)?;
            php::with_str(&value, |part| text.extend_from_slice(part))?;
        }
        let value = php::string(&text);
        if text.capacity() <= MAX_BUFFER {
            self.buffer = text;
        }
        Ok(value)
    }

    fn undefined<T>(&self, frame: &Frame, name: &Zval, line: u32) -> R<T> {
        let error = fail(format!("Variable \"{}\" does not exist", show(name)));
        error.map_err(|e: Fail| e.at(&frame.template, line))
    }

    fn is_defined(&mut self, frame: &mut Frame, value: &Expr) -> R<bool> {
        match value {
            Expr::Macro(call) => self
                .has_macro(frame, call)
                .map_err(|e| e.raised_at(&frame.template, call.line)),
            Expr::Attr(attr) => {
                let found = self.attr(frame, attr, Missing::Probe)?;
                Ok(matches!(found, Found::Value(_)))
            }
            Expr::Attribute(args, line) => {
                let found = self.attribute_function(frame, args, Missing::Probe);
                let found = found.map_err(|e| e.raised_at(&frame.template, *line))?;
                Ok(found.is_some())
            }
            Expr::Function(function, args) => self.function_defined(frame, *function, args),
            value => Ok(self.eval_defined(frame, value)?.is_some()),
        }
    }

    fn array(&mut self, frame: &mut Frame, items: &[Item]) -> R<Zval> {
        let mut out = Array::with_capacity(items.len() as u32);
        for item in items {
            match item {
                Item::Value(value) => php::push(&mut out, self.eval(frame, value)?),
                Item::Pair(Expr::Const(key), value) if key.is_bool() || key.is_double() => {
                    // Twig writes these into the PHP code, and PHP makes them integers.
                    let key = php::int(php::cast_int(php::to_float(key))?);
                    let value = self.eval(frame, value)?;
                    php::set(&mut out, &key, value)?;
                }
                Item::Pair(key, value) => {
                    let key = self.eval_text(frame, key)?;
                    let key = match key.is_long() {
                        true => key,
                        false => php::to_string(&key)?,
                    };
                    let value = self.eval(frame, value)?;
                    php::set(&mut out, &key, value)?;
                }
                Item::Spread(value) => {
                    let value = self.eval_text(frame, value)?;
                    php::unpack(&value, "Error", |key, value| {
                        if key.is_string() {
                            php::set(&mut out, &key, value)?;
                        } else {
                            php::push(&mut out, value);
                        }
                        Ok(true)
                    })?;
                }
            }
        }
        Ok(php::array(out))
    }

    /// `None` means that the assignment has the value that was assigned.
    fn assign(&mut self, frame: &mut Frame, target: &Pattern, value: &Zval) -> R<Option<Zval>> {
        let mut values = Vec::new();
        match target {
            Pattern::Name(name) => {
                frame.set(name, php::copy(value));
                Ok(None)
            }
            Pattern::List(names) => {
                let is_array = value.is_array();
                if let Some(array) = value.array() {
                    // Takes the keys 0, 1, ... like PHP does.
                    for index in 0..names.len() {
                        let found = php::get(array, &php::int(index as i64));
                        values.push(found.map(php::copy).unwrap_or_default());
                    }
                } else if !crate::engine::filters::is_iterable(value) {
                    return Err(values::type_error(&format!(
                        "array_pad(): Argument #1 ($array) must be of type array, {} given",
                        php::given(value)
                    )));
                } else if !names.is_empty() {
                    php::each(value, |_, value| {
                        values.push(value);
                        Ok(values.len() < names.len())
                    })?;
                }
                values.resize_with(names.len(), php::null);
                for (name, value) in names.iter().zip(values) {
                    if let Some(name) = name {
                        frame.set(name, value);
                    }
                }
                if !is_array {
                    return Ok(None);
                }
                let length = php::int(names.len() as i64);
                php::call("array_pad", &[php::copy(value), length, php::null()]).map(Some)
            }
            Pattern::Map(items) => {
                for (key, _) in items {
                    let call = Call::default();
                    let found =
                        self.attribute(value, key, None, call, Access::Any, Missing::Fail)?;
                    values.push(found.unwrap_or_default());
                }
                for ((_, name), value) in items.iter().zip(&values) {
                    frame.set(name, php::copy(value));
                }
                Ok(Some(php::list(values)))
            }
        }
    }

    // Attributes.

    fn attr(&mut self, frame: &mut Frame, attr: &Attr, mode: Missing) -> R<Found> {
        let object = match &attr.object {
            Expr::Attr(inner) => {
                let mode = match mode {
                    Missing::Fail => Missing::Fail,
                    _ => Missing::Ignore,
                };
                match self.attr(frame, inner, mode)? {
                    Found::Value(object) => object,
                    Found::Missing if mode == Missing::Fail || attr.null_safe => php::null(),
                    ended => return Ok(ended),
                }
            }
            object if mode == Missing::Fail => self.eval(frame, object)?,
            object => match self.eval_defined(frame, object)? {
                Some(object) => object,
                None if attr.null_safe => php::null(),
                None => return Ok(Found::Missing),
            },
        };
        if attr.null_safe && object.is_null() {
            return Ok(Found::Ended);
        }
        let args = match &attr.args {
            Some(args) => {
                let (mut args, mut named) = self.php_args(frame, args, Vec::new())?;
                self.allow_args(&mut args, named.as_deref_mut())?;
                Some((args, named))
            }
            None => None,
        };
        let computed;
        let key = match &attr.key {
            Expr::Const(key) => key,
            key => {
                computed = self.eval_text(frame, key)?;
                &computed
            }
        };
        let access = match args {
            Some(_) => Access::Method,
            None if attr.subscript => Access::Array,
            None => Access::Any,
        };
        let call = args.as_ref().map(|(args, named)| Call {
            args,
            named: named.as_deref(),
        });
        let call = call.unwrap_or_default();
        let found = self
            .attribute(&object, key, attr.methods.as_ref(), call, access, mode)
            .map_err(|e| e.raised_at(&frame.template, attr.line))?;
        Ok(found.map_or(Found::Missing, Found::Value))
    }

    /// Twig's `getAttribute`. `None` stands for a missing attribute.
    pub fn attribute(
        &self,
        value: &Zval,
        key: &Zval,
        methods: Option<&MethodNames>,
        call: Call<'_>,
        access: Access,
        mode: Missing,
    ) -> R<Option<Zval>> {
        let subscript = access == Access::Array;
        let is_property = access != Access::Method;
        let quiet = mode != Missing::Fail || !self.strict;
        // Twig has faster code for this, which does not touch the key.
        if subscript
            && quiet
            && mode != Missing::Probe
            && !value.is_array()
            && !php::object(value).is_some_and(|o| o.is_a(ce::arrayaccess()))
            && !self.is_sandboxed()
        {
            if value.is_double() && php::to_float(value).is_nan() {
                // PHP may have a warning for it.
                php::call("boolval", &[php::copy(value)])?;
            }
            return Ok(None);
        }
        let as_int;
        let given = key;
        let key = if is_property && (key.is_bool() || key.is_double()) {
            as_int = match key.is_double() {
                true => php::int(php::cast_int(php::to_float(key))?),
                false => php::int(key.is_true().into()),
            };
            &as_int
        } else {
            key
        };
        // PHP takes no objects as keys of these.
        let as_string;
        let is_list = |o: php::Object<'_>| {
            let names = ["ArrayObject", "ArrayIterator"];
            names.iter().any(|name| o.is_a_named(&php::string(name)))
        };
        let is_text = php::object(key).is_some_and(|o| o.is_a(ce::stringable()));
        let key = if is_property && is_text && php::object(value).is_some_and(is_list) {
            as_string = php::to_string(key)?;
            &as_string
        } else {
            key
        };
        if subscript
            && quiet
            && mode != Missing::Probe
            && value.is_array()
            && (key.is_array() || php::object(key).is_some_and(|o| !o.is_a(ce::stringable())))
        {
            return Err(values::type_error(&match php::NAMES_VALUES {
                true => format!("Cannot access offset of type {} on array", kind(key)),
                false => "Illegal offset type".to_string(),
            }));
        }
        let sandboxed = self.is_sandboxed();
        let mut is_denied = false;
        if sandboxed
            && is_property
            && let Some(object) = php::object(value)
            && !(object.is_a(ce::arrayaccess()) && ARRAY_LIKE.contains(&object.class_name()))
        {
            is_denied = !self.sandbox.allows_property(object, key)?;
        }
        if is_property {
            if let Some(array) = value.array() {
                let as_string;
                let key = if key.is_object() || key.is_array() {
                    as_string = php::to_string(key)?;
                    &as_string
                } else {
                    key
                };
                if let Some(found) = php::get(array, key) {
                    return Ok(Some(php::copy(found)));
                }
            } else if let Some(object) = php::object(value)
                && object.is_a(ce::arrayaccess())
                && !is_denied
            {
                let key = [php::copy(key)];
                let exists = php::call_method(object, "offsetexists", &key)?;
                if exists.is_some_and(|e| php::truthy(&e)) {
                    if mode == Missing::Probe {
                        return Ok(Some(php::null()));
                    }
                    return php::call_method(object, "offsetget", &key);
                }
            }
            if subscript
                && is_denied
                && mode == Missing::Fail
                && let Some(object) = php::object(value).filter(|o| o.is_a(ce::arrayaccess()))
            {
                return self.sandbox.denied_property(object, key);
            }
            if subscript || !value.is_object() {
                return if quiet {
                    Ok(None)
                } else {
                    missing_key(value, key, given, subscript)
                };
            }
        }
        let Some(object) = php::object(value) else {
            if quiet {
                return Ok(None);
            }
            let key = show(key);
            return match kind(value) {
                "null" => fail(format!(
                    "Impossible to invoke a method (\"{key}\") on a null variable"
                )),
                "array" => fail(format!(
                    "Impossible to invoke a method (\"{key}\") on a sequence/mapping"
                )),
                kind => fail(format!(
                    "Impossible to invoke a method (\"{key}\") on a {kind} variable (\"{}\")",
                    show(value)
                )),
            };
        };
        let key = php::to_string(key)?;
        if sandboxed && is_property {
            // The classes that are like arrays pass above, but only as arrays.
            is_denied = !self.sandbox.allows_property(object, &key)?;
        }
        if is_property && !is_denied {
            let name = php::bytes(&key).unwrap_or_default();
            let probe = mode == Missing::Probe;
            if let Some(found) = php::property(object, &key, probe)? {
                return Ok(Some(found));
            }
            // These have no properties until they are converted.
            if matches!(name, b"date" | b"timezone" | b"timezone_type")
                && object.is_a_named(&php::string("DateTimeInterface"))
                && let Some(found) = php::cast_property(value, &key)?
            {
                return Ok(Some(found));
            }
            if php::has_constant(object, name) {
                let class = object.class_name();
                let constant = php::string([class.as_bytes(), b"::", name].concat());
                if php::truthy(&php::call("defined", &[constant.shallow_clone()])?) {
                    return php::call("constant", &[constant]).map(Some);
                }
            }
        }
        let Call { args, named } = call;
        let method = match methods {
            Some(names) => [&names.plain, &names.get, &names.is, &names.has]
                .into_iter()
                .find_map(|name| php::Method::find(object, name)),
            None => {
                let name = php::bytes(&key).unwrap_or_default().to_ascii_lowercase();
                [&b""[..], b"get", b"is", b"has"]
                    .into_iter()
                    .find_map(|prefix| {
                        php::Method::find(object, &php::string([prefix, &name].concat()))
                    })
            }
        };
        // PHP does not list this method of a closure.
        let is_invoke = values::is_closure(value)
            && php::bytes(&key).is_some_and(|k| k.eq_ignore_ascii_case(b"__invoke"));
        let is_magic = method.is_none() && object.has_magic_call();
        if sandboxed && (method.is_some() || is_invoke || is_magic) {
            let name = method
                .as_ref()
                .map_or_else(|| key.shallow_clone(), php::Method::name);
            let name = php::bytes(&name).unwrap_or_default().to_ascii_lowercase();
            if !self.sandbox.allows_method(object, &name)? {
                return match mode {
                    Missing::Fail if is_denied => self.sandbox.denied_property(object, &key),
                    Missing::Fail => self.sandbox.denied_method(object, &php::string(name)),
                    _ => Ok(None),
                };
            }
        }
        if let Some(method) = method {
            if mode == Missing::Probe {
                return Ok(Some(php::null()));
            }
            return method.call(args, named).map(Some);
        }
        if is_invoke {
            return match mode {
                Missing::Probe => Ok(Some(php::null())),
                _ => php::call_value(value, args, named).map(Some),
            };
        }
        if is_magic {
            if mode == Missing::Probe {
                return Ok(Some(php::null()));
            }
            let mut all = Array::new();
            args.iter()
                .for_each(|arg| php::push(&mut all, php::copy(arg)));
            for (name, value) in named.into_iter().flat_map(php::pairs) {
                php::set(&mut all, &name, php::copy(value))?;
            }
            return match php::call_method(object, "__call", &[key, php::array(all)]) {
                Err(Fail::Thrown) if quiet => {
                    let Some(exception) = php::take_exception() else {
                        return Err(Fail::Thrown);
                    };
                    let class = php::string("BadMethodCallException");
                    if php::object(&exception).is_some_and(|e| e.is_a_named(&class)) {
                        return Ok(None);
                    }
                    Err(php::throw(exception))
                }
                result => result,
            };
        }
        if is_denied && mode == Missing::Fail {
            return self.sandbox.denied_property(object, &key);
        }
        if quiet {
            return Ok(None);
        }
        let key = show(&key);
        fail(format!(
            "Neither the property \"{key}\" nor one of the methods \"{key}()\", \"get{key}()\", \"is{key}()\", \"has{key}()\" or \"__call()\" exist and have public access in class \"{}\"",
            object.class_name()
        ))
    }

    // Calls into PHP.

    /// Evaluates arguments. String keys of a spread value are named arguments.
    fn php_args(
        &mut self,
        frame: &mut Frame,
        args: &Args,
        mut positional: Vec<Zval>,
    ) -> R<(Vec<Zval>, Option<ext_php_rs::boxed::ZBox<Array>>)> {
        for value in args.positional.iter().flatten() {
            positional.push(self.eval(frame, value)?);
        }
        let mut named = None;
        for value in &args.spread {
            let value = self.eval(frame, value)?;
            // PHP looks only at each value on its own.
            let mut has_names = false;
            php::unpack(&value, "TypeError", |key, value| {
                if key.is_string() {
                    has_names = true;
                    php::set_name(named.get_or_insert_with(Array::new), &key, value);
                } else if has_names {
                    return Err(php::positional_after_named());
                } else {
                    positional.push(value);
                }
                Ok(true)
            })?;
        }
        for (name, value) in &args.named {
            let value = self.eval(frame, value)?;
            php::set_name(named.get_or_insert_with(Array::new), name, value);
        }
        Ok((positional, named))
    }

    fn allow_args(&self, args: &mut [Zval], named: Option<&mut Array>) -> R<()> {
        self.allow_texts(args)?;
        if self.is_sandboxed()
            && let Some(named) = named
        {
            let values: Vec<_> = php::pairs(named).map(|(k, v)| (k, php::copy(v))).collect();
            for (name, value) in values {
                php::set(named, &name, self.allow_text(value)?)?;
            }
        }
        Ok(())
    }

    fn user_call(&mut self, frame: &mut Frame, call: &UserCall, value: Option<Zval>) -> R<Zval> {
        let callable = host::callable(self.env, call)?;
        let Needs {
            charset,
            environment,
            context,
            is_sandboxed,
        } = call.needs;
        let mut args = Vec::with_capacity(5 + call.args.positional.len());
        if charset {
            args.push(values::charset_name(&self.charset));
        }
        if environment {
            args.push(self.env.shallow_clone());
        }
        if context {
            args.push(frame.context.shallow_clone());
        }
        if is_sandboxed {
            args.push(php::bool(self.is_sandboxed()));
        }
        args.extend(call.captures.iter().map(php::copy));
        // PHP gets the context as it is, but not what the template passes on.
        let own = args.len();
        args.extend(value);
        let (mut args, mut named) = self.php_args(frame, &call.args, args)?;
        if self.is_sandboxed() {
            // A parameter like `int $value` never makes a string of an object.
            let mut typed = call.typed.iter();
            for arg in &mut args[own..] {
                if !typed.next().is_some_and(|is_typed| *is_typed) {
                    *arg = self.allow_text(std::mem::take(arg))?;
                }
            }
            self.allow_args(&mut [], named.as_deref_mut())?;
        }
        php::call_value(&callable, &args, named.as_deref())
    }

    /// The function given to a filter or operator, which `what` describes.
    pub fn func<'e>(&mut self, frame: &mut Frame, value: &'e Expr, what: &str) -> R<Func<'e>> {
        if let Expr::Arrow(arrow) = value {
            return Ok(Func::Arrow(arrow));
        }
        let value = self.eval(frame, value)?;
        self.allow_callable(&value, what)?;
        if !php::is_callable(&value) {
            return Ok(Func::Wrong(value));
        }
        Ok(Func::Php(value))
    }

    /// In a sandbox, a template must not choose a PHP function by its name.
    fn allow_callable(&self, value: &Zval, what: &str) -> R<()> {
        if values::is_closure(value) {
            return Ok(());
        }
        if self.is_sandboxed() {
            return fail(format!(
                "The callable passed to the {what} must be a Closure in sandbox mode"
            ));
        }
        php::deprecate(&format!(
            "Since twig/twig 3.15: Passing a callable that is not a PHP \\Closure as an argument to the {what} is deprecated."
        ))
    }

    pub fn call_func(&mut self, frame: &mut Frame, func: &Func<'_>, args: &[Zval]) -> R<Zval> {
        let arrow = match func {
            Func::Arrow(arrow) => arrow,
            Func::Php(callable) => return php::call_value(callable, args, None),
            Func::Wrong(value) => {
                let what = match (kind(value), value.is_object()) {
                    ("string", _) => format!("Call to undefined function {}()", show(value)),
                    ("array", _) if value.array().is_some_and(|a| a.len() != 2) => {
                        "Array callback must have exactly two elements".to_owned()
                    }
                    (class, true) => format!("Object of type {class} is not callable"),
                    (kind, false) => format!("Value of type {kind} is not callable"),
                };
                return Err(values::exception("Error", &what));
            }
        };
        self.run_arrow(frame, arrow, args)
    }

    /// Makes a value of an arrow function. Like in PHP, it keeps the variables
    /// it was created with.
    pub fn arrow_object(&self, frame: &Frame, arrow: &Rc<Arrow>) -> R<Zval> {
        let context = frame.context.shallow_clone();
        values::arrow(
            self.env,
            context,
            arrow.clone(),
            frame.place(),
            self.is_sandboxed(),
        )
    }

    fn run_arrow(&mut self, frame: &mut Frame, arrow: &Arrow, args: &[Zval]) -> R<Zval> {
        // Parameters shadow variables only while the body runs.
        let outer: Vec<_> = arrow.params.iter().map(|name| frame.get(name)).collect();
        for (name, value) in arrow.params.iter().zip(args) {
            frame.set(name, php::copy(value));
        }
        let result = self.eval(frame, &arrow.body);
        for (name, value) in arrow.params.iter().zip(outer) {
            frame.restore(name, value);
        }
        result
    }
}

/// Twig prints numbers and booleans as they are: `-1` in a script is no text.
fn needs_escape(value: &Zval) -> bool {
    let value = value.dereference();
    value.is_string() || value.is_object()
}

/// Truth in a template. An empty `Twig\Markup` is false, unlike other objects.
pub fn truthy(value: &Zval) -> bool {
    match php::object(value).and_then(|_| values::markup_text(value)) {
        Some(text) => php::truthy(&text),
        None => php::truthy(value),
    }
}

pub fn kind(value: &Zval) -> &str {
    let value = value.dereference();
    if let Some(object) = php::object(value) {
        return object.class_name();
    }
    if value.is_null() {
        "null"
    } else if value.is_array() {
        "array"
    } else if value.is_string() {
        "string"
    } else if value.is_long() {
        "int"
    } else if value.is_double() {
        "float"
    } else {
        "bool"
    }
}

/// A value for an error message.
pub fn show(value: &Zval) -> String {
    if value.is_array() || value.is_object() {
        return kind(value).to_owned();
    }
    php::with_str(value, |text| syntax::show(text).into_owned()).unwrap_or_default()
}

/// `given` is the key before it became an integer.
fn missing_key<T>(value: &Zval, key: &Zval, given: &Zval, subscript: bool) -> R<T> {
    let text = |key: &Zval| php::with_str(key, |text| syntax::show(text).into_owned());
    if let Some(array) = value.array() {
        let key = text(key)?;
        if array.is_empty() {
            return fail(format!(
                "Key \"{key}\" does not exist as the sequence/mapping is empty"
            ));
        }
        let keys: Vec<_> = php::pairs(array).map(|(key, _)| show(&key)).collect();
        return fail(format!(
            "Key \"{key}\" for sequence/mapping with keys \"{}\" does not exist",
            keys.join(", ")
        ));
    }
    if let Some(object) = php::object(value) {
        let class = object.class_name();
        if !object.is_a(ce::arrayaccess()) {
            let given = text(given)?;
            return fail(format!(
                "Impossible to access a key \"{given}\" on an object of class \"{class}\" that does not implement ArrayAccess interface"
            ));
        }
        let key = match key.is_array() || key.is_object() {
            true => format!("Key of type \"{}\"", kind(key)),
            false => format!("Key \"{}\"", text(key)?),
        };
        return fail(format!(
            "{key} does not exist in ArrayAccess-able object of class \"{class}\""
        ));
    }
    let given = text(given)?;
    let what = if subscript { "a key" } else { "an attribute" };
    match kind(value) {
        "null" => fail(format!(
            "Impossible to access {what} (\"{given}\") on a null variable"
        )),
        kind => fail(format!(
            "Impossible to access {what} (\"{given}\") on a {kind} variable (\"{}\")",
            show(value)
        )),
    }
}
