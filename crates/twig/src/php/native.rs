//! Classes that are described by a table: the signatures of their methods as
//! PHP writes them, and a Rust function for each.
//!
//! Their objects are plain PHP objects with plain properties. So a subclass in
//! PHP can use protected properties, leave out the parent constructor, be
//! cloned and be dumped, as with a class that is written in PHP. In contrast to
//! such a class, PHP does not have to compile it in every request.
//!
//! PHP does not check the arguments of internal functions. [`check`] does, with
//! the rules and the messages for functions that are written in PHP.
//!
//! This module has `unsafe` code of its own. Everything it takes from a frame is
//! copied before any other code runs.

use std::collections::{HashMap, VecDeque};
use std::ptr;
use std::sync::{Mutex, OnceLock};

use ext_php_rs::args::Arg;
use ext_php_rs::builders::{ClassBuilder, ClassProperty, FunctionBuilder};
use ext_php_rs::convert::IntoZval;
use ext_php_rs::error::Result as PhpRsResult;
use ext_php_rs::ffi::{ZEND_ACC_STRICT_TYPES, zend_function};
use ext_php_rs::flags::{ClassFlags, ConstantFlags, DataType, MethodFlags, PropertyFlags};
use ext_php_rs::types::{ZendHashTable, ZendStr, Zval};
use ext_php_rs::zend::{ClassEntry, ExecuteData, ce};

use crate::classes::values::exception;
use crate::engine::error::R;
use crate::php;

const NAMESPACE: &str = "Shopware\\PHPExtension\\Twig\\";

pub type Handler = fn(&Call) -> R<Zval>;

/// A value that is known before PHP runs.
#[derive(Clone, Copy)]
pub enum Const {
    Null,
    Bool(bool),
    Int(i64),
    Str(&'static str),
    List(&'static [Const]),
    Map(&'static [(&'static str, Const)]),
}

pub enum Kind {
    Class,
    Final,
    Abstract,
    Interface,
}

/// Class names are relative to the namespace of Twig, unless they start with a
/// backslash.
pub struct Class {
    pub kind: Kind,
    pub name: &'static str,
    pub parent: Option<&'static str>,
    pub interfaces: &'static [&'static str],
    pub constants: &'static [(&'static str, Const)],
    /// Such as `private name`.
    pub properties: &'static [(&'static str, Const)],
    /// Such as `public static name(string $a, $b = null): bool`. A method
    /// without a function is abstract.
    pub methods: &'static [(&'static str, Option<Handler>)],
}

pub const EMPTY: Class = Class {
    kind: Kind::Class,
    name: "",
    parent: None,
    interfaces: &[],
    constants: &[],
    properties: &[],
    methods: &[],
};

// Signatures.

#[derive(Default, Clone)]
struct Type {
    /// Bits as in [`bit`].
    mask: u32,
    classes: Vec<&'static str>,
}

const NULL: u32 = 1 << 1;
const BOOL: u32 = 1 << 2 | 1 << 3;
const INT: u32 = 1 << 4;
const FLOAT: u32 = 1 << 5;
const STRING: u32 = 1 << 6;
const ARRAY: u32 = 1 << 7;
const OBJECT: u32 = 1 << 8;
// These are no types of values, so the bits are free to choose.
const CALLABLE: u32 = 1 << 20;
const ITERABLE: u32 = 1 << 21;
const SCALAR: u32 = BOOL | INT | FLOAT | STRING;

struct Parameter {
    name: &'static str,
    /// As PHP shows it.
    text: String,
    ty: Option<Type>,
    default: Option<&'static str>,
    /// Takes all further arguments as an array.
    is_variadic: bool,
}

struct Method {
    class: String,
    name: &'static str,
    parameters: Vec<Parameter>,
    required: usize,
    handler: Handler,
    /// Where the properties of the class are.
    scope: Scope,
}

/// The class of a method, whose properties lie one after another in each
/// object, also in one of a subclass.
#[derive(Clone, Copy, Default)]
struct Scope {
    /// The address of the class entry.
    class: usize,
    /// How many properties the parent class has.
    first: usize,
    properties: &'static [(&'static str, Const)],
}

impl Scope {
    fn slot(self, name: &str) -> Option<usize> {
        // The name is what comes after the last space.
        let is_it = |text: &str| {
            let start = text.len().checked_sub(name.len() + 1);
            start.is_some_and(|at| text.as_bytes()[at] == b' ' && text.ends_with(name))
        };
        let mut names = self.properties.iter();
        Some(self.first + names.position(|(text, _)| is_it(text))?)
    }
}

fn full(name: &str) -> String {
    match name.strip_prefix('\\') {
        Some(name) => name.to_owned(),
        None => format!("{NAMESPACE}{name}"),
    }
}

/// Lives as long as the process. Classes are only registered once.
fn leak(text: String) -> &'static str {
    Box::leak(text.into_boxed_str())
}

impl Type {
    fn parse(text: &'static str) -> Self {
        let mut ty = Self::default();
        let rest = text.strip_prefix('?');
        if rest.is_some() {
            ty.mask |= NULL;
        }
        for name in rest.unwrap_or(text).split('|') {
            ty.mask |= match name {
                "null" => NULL,
                "bool" => BOOL,
                "int" => INT,
                "float" => FLOAT,
                "string" => STRING,
                "array" => ARRAY,
                "object" => OBJECT,
                "callable" => CALLABLE,
                "iterable" => ITERABLE,
                "self" => {
                    ty.classes.push("self");
                    0
                }
                class => {
                    ty.classes.push(leak(full(class)));
                    0
                }
            };
        }
        ty
    }

    /// The type for reflection. `None` if ext-php-rs cannot declare it.
    fn declared(&self) -> Option<DataType> {
        match (self.mask & !NULL, self.classes.as_slice()) {
            (0, [class]) => Some(DataType::Object((*class).into())),
            (BOOL, []) => Some(DataType::Bool),
            (INT, []) => Some(DataType::Long),
            (FLOAT, []) => Some(DataType::Double),
            (STRING, []) => Some(DataType::String),
            (ARRAY, []) => Some(DataType::Array),
            (OBJECT, []) => Some(DataType::Object("".into())),
            (CALLABLE, []) => Some(DataType::Callable),
            (ITERABLE, []) => Some(DataType::Iterable),
            _ => None,
        }
    }

    fn accepts(&self, value: &Zval) -> bool {
        let is = |bits| self.mask & bits != 0;
        match value.get_type() {
            DataType::Null => is(NULL),
            DataType::Bool | DataType::True | DataType::False => is(BOOL),
            DataType::Long => is(INT),
            DataType::Double => is(FLOAT),
            DataType::String => is(STRING) || is(CALLABLE) && php::is_callable(value),
            DataType::Array => is(ARRAY | ITERABLE) || is(CALLABLE) && php::is_callable(value),
            DataType::Object(_) => {
                is(OBJECT)
                    || php::object(value).is_some_and(|object| {
                        is(ITERABLE) && object.is_traversable()
                            || (self.classes.iter())
                                .any(|class| object.is_a_named(&php::string(class)))
                    })
                    || is(CALLABLE) && php::is_callable(value)
            }
            _ => false,
        }
    }
}

struct Signature {
    flags: MethodFlags,
    name: &'static str,
    parameters: Vec<Parameter>,
    returns: Option<&'static str>,
}

impl Signature {
    fn parse(text: &'static str) -> Self {
        let (head, rest) = text.split_once('(').unwrap_or((text, ")"));
        let (list, returns) = rest.rsplit_once(')').unwrap_or((rest, ""));
        let mut flags = MethodFlags::empty();
        let mut name = head;
        for word in head.split(' ') {
            match word {
                "public" => flags |= MethodFlags::Public,
                "protected" => flags |= MethodFlags::Protected,
                "private" => flags |= MethodFlags::Private,
                "static" => flags |= MethodFlags::Static,
                "abstract" => flags |= MethodFlags::Abstract,
                _ => name = word,
            }
        }
        let parameters = list
            .split(", ")
            .filter(|parameter| !parameter.is_empty())
            .map(|parameter| {
                let (declared, default) = match parameter.split_once(" = ") {
                    Some((declared, default)) => (declared, Some(default)),
                    None => (parameter, None),
                };
                let (ty, name) = declared.split_once('$').unwrap_or(("", declared));
                let is_variadic = ty.ends_with("...");
                let ty = ty.trim_end_matches("...").trim_end();
                Parameter {
                    name,
                    text: shown_type(ty),
                    ty: (!ty.is_empty()).then(|| Type::parse(ty)),
                    default,
                    is_variadic,
                }
            })
            .collect();
        Self {
            flags,
            name,
            parameters,
            returns: returns.strip_prefix(": "),
        }
    }

    fn required(&self) -> usize {
        let optional = self.parameters.iter().rev();
        self.parameters.len()
            - optional
                .take_while(|p| p.default.is_some() || p.is_variadic)
                .count()
    }

    fn builder(&self, is_abstract: bool) -> FunctionBuilder<'static> {
        let mut function = match is_abstract {
            true => FunctionBuilder::new_abstract(self.name),
            false => FunctionBuilder::new(self.name, run),
        };
        for parameter in &self.parameters {
            let declared = parameter.ty.as_ref().map(|ty| (ty.declared(), ty.mask));
            let mut arg = match declared {
                Some((Some(ty), mask)) => {
                    let arg = Arg::new(parameter.name, ty);
                    if mask & NULL == 0 {
                        arg
                    } else {
                        arg.allow_null()
                    }
                }
                _ => Arg::untyped(parameter.name),
            };
            if let Some(default) = parameter.default {
                arg = arg.default(default);
            }
            if parameter.is_variadic {
                arg = arg.is_variadic();
            }
            function = function.arg(arg);
        }
        function = function.required_args(self.required());
        match self.returns {
            None => function,
            Some("void") => function.returns(DataType::Void, false, false),
            Some("mixed") => function.returns(DataType::Mixed, false, false),
            Some(text) => {
                let ty = Type::parse(text);
                match ty.declared() {
                    Some(declared) => function.returns(declared, false, ty.mask & NULL != 0),
                    None => function,
                }
            }
        }
    }
}

/// The type as PHP names it in messages.
fn shown_type(ty: &str) -> String {
    let (prefix, names) = match ty.strip_prefix('?') {
        Some(names) => ("?", names),
        None => ("", ty),
    };
    let is_class = |name: &str| name.starts_with(|c: char| c == '\\' || c.is_ascii_uppercase());
    let mut names: Vec<_> = names.split('|').collect();
    // PHP names classes first.
    names.sort_by_key(|name| !is_class(name));
    let names = names.into_iter().map(|name| {
        if is_class(name) {
            full(name)
        } else {
            // PHP 8.2 made it an alias.
            name.replace("iterable", "Traversable|array")
        }
    });
    let names: Vec<_> = names.collect();
    format!("{prefix}{}", names.join("|"))
}

// Constant values.

/// An array that belongs to no request. PHP never writes to it.
struct Shared(Zval);

// SAFETY: nothing changes the array, not even its number of references.
unsafe impl Send for Shared {}
// SAFETY: as above.
unsafe impl Sync for Shared {}

impl Const {
    /// A value that may outlive a request. Only call this while PHP starts.
    pub fn persistent(self) -> Zval {
        match self {
            Const::Null => php::null(),
            Const::Bool(value) => php::bool(value),
            Const::Int(value) => php::int(value),
            Const::Str(text) => {
                let mut value = Zval::new();
                let _ = value.set_interned_string(text, true);
                value
            }
            Const::List(items) => {
                let items = items.iter().enumerate();
                immutable(items.map(|(index, item)| (Err(index), item.persistent())))
            }
            Const::Map(items) => immutable(
                items
                    .iter()
                    .map(|(key, item)| (Ok(*key), item.persistent())),
            ),
        }
    }
}

type Item = (Result<&'static str, usize>, Zval);

fn immutable(items: impl ExactSizeIterator<Item = Item>) -> Zval {
    unsafe extern "C" {
        fn _zend_hash_init(
            table: *mut ZendHashTable,
            size: u32,
            destructor: *const std::ffi::c_void,
            is_persistent: bool,
        );
        fn zend_hash_index_add_new(
            table: *mut ZendHashTable,
            index: u64,
            value: *mut Zval,
        ) -> *mut Zval;
        fn zend_hash_add_new(
            table: *mut ZendHashTable,
            key: *mut ZendStr,
            value: *mut Zval,
        ) -> *mut Zval;
    }
    /// `IS_ARRAY` without the flag for counted references.
    const PLAIN_ARRAY: u32 = 7;
    /// `GC_IMMUTABLE`, and that no cycle can go through it.
    const IMMUTABLE: u32 = 1 << 6 | 1 << 4;

    let table = Box::into_raw(Box::new(std::mem::MaybeUninit::<ZendHashTable>::zeroed()));
    let table = table.cast::<ZendHashTable>();
    // SAFETY: PHP fills in the table before anything reads it. The keys and
    // strings are interned for the whole process, and nothing frees the table.
    unsafe {
        _zend_hash_init(table, items.len() as u32, ptr::null(), true);
        for (key, value) in items {
            let mut value = std::mem::ManuallyDrop::new(value);
            match key {
                Ok(name) => {
                    let name = ZendStr::new_interned(name, true).into_raw();
                    zend_hash_add_new(table, name, &raw mut *value);
                }
                Err(index) => {
                    zend_hash_index_add_new(table, index as u64, &raw mut *value);
                }
            }
        }
        // As PHP does it for arrays that it shares between processes.
        (*table).gc.refcount = 2;
        (*table).gc.u.type_info |= IMMUTABLE;
        let mut value = Zval::new();
        value.value.arr = table;
        value.u1.type_info = PLAIN_ARRAY;
        value
    }
}

/// Makes a constant array once, for code that needs it often.
pub struct Table {
    value: OnceLock<Shared>,
    of: Const,
}

impl Table {
    pub const fn new(of: Const) -> Self {
        Self {
            value: OnceLock::new(),
            of,
        }
    }

    pub fn get(&self) -> Zval {
        let shared = self.value.get_or_init(|| Shared(self.of.persistent()));
        shared.0.shallow_clone()
    }
}

struct Raw(Zval);

impl IntoZval for Raw {
    const TYPE: DataType = DataType::Mixed;
    const NULLABLE: bool = true;

    fn set_zval(self, target: &mut Zval, _: bool) -> PhpRsResult<()> {
        *target = self.0;
        Ok(())
    }
}

// Registration.

static METHODS: OnceLock<HashMap<usize, Method>> = OnceLock::new();
static CLASSES: OnceLock<Scopes> = OnceLock::new();
/// The classes that a registration asks for, in this order, because it takes
/// functions without data. PHP registers classes one by one.
static NEEDED: Mutex<VecDeque<usize>> = Mutex::new(VecDeque::new());
static REGISTERED: Mutex<usize> = Mutex::new(0);

fn needed() -> &'static ClassEntry {
    let class = NEEDED.lock().ok().and_then(|mut list| list.pop_front());
    // SAFETY: `declare` puts in only classes that PHP keeps for the process.
    unsafe { &*(class.expect("a class for each question") as *const ClassEntry) }
}

type Scopes = HashMap<&'static str, Scope>;

/// A class that is registered already. PHP cannot look it up this early.
fn known(name: &str, scopes: &Scopes) -> Option<usize> {
    match name {
        "\\Stringable" => Some(ptr::from_ref(ce::stringable()) as usize),
        "\\Exception" => Some(ptr::from_ref(ce::exception()) as usize),
        name => scopes.get(name).map(|scope| scope.class),
    }
}

fn declare(
    class: &Class,
    methods: &mut HashMap<usize, Method>,
    scopes: &Scopes,
) -> Result<Scope, String> {
    let name = full(class.name);
    let failed = |error: ext_php_rs::error::Error| format!("{name}: {error}");
    let is_interface = matches!(class.kind, Kind::Interface);
    let mut builder = ClassBuilder::new(name.clone()).flags(match class.kind {
        Kind::Class => ClassFlags::empty(),
        Kind::Final => ClassFlags::Final,
        Kind::Abstract => ClassFlags::Abstract,
        Kind::Interface => ClassFlags::Interface,
    });
    let find = |name: &str| known(name, scopes).ok_or(format!("There is no class {name}"));
    let mut order = VecDeque::new();
    if let Some(parent) = class.parent {
        order.push_back(find(parent)?);
        builder = builder.extends((needed, ""));
    }
    for interface in class.interfaces {
        order.push_back(find(interface)?);
        builder = builder.implements((needed, ""));
    }
    for (name, value) in class.constants {
        builder = builder
            .constant(*name, Raw(value.persistent()), &[], ConstantFlags::Public)
            .map_err(failed)?;
    }
    for (text, value) in class.properties {
        let (flags, name) = text.split_once(' ').unwrap_or(("public", text));
        let value = *value;
        builder = builder.property(ClassProperty {
            name: name.to_owned(),
            flags: match flags {
                "private" => PropertyFlags::Private,
                "protected" => PropertyFlags::Protected,
                _ => PropertyFlags::Public,
            },
            default: Some(Box::new(move || Ok(value.persistent()))),
            docs: &[],
            ty: None,
            nullable: true,
            readonly: false,
            default_stub: None,
        });
    }
    let mut found = HashMap::new();
    for (text, handler) in class.methods {
        let signature = Signature::parse(text);
        let mut flags = signature.flags;
        if is_interface {
            flags |= MethodFlags::Abstract;
        }
        builder = builder.method(signature.builder(handler.is_none()), flags);
        if let Some(handler) = handler {
            let method = Method {
                class: name.clone(),
                name: signature.name,
                required: signature.required(),
                parameters: signature.parameters,
                handler: *handler,
                scope: Scope::default(),
            };
            found.insert(signature.name.to_ascii_lowercase(), method);
        }
    }
    if let Ok(mut needed) = NEEDED.lock() {
        *needed = order;
    }
    builder
        .registration(|class, arguments| {
            // PHP keeps pointers into these.
            std::mem::forget(arguments);
            if let Ok(mut registered) = REGISTERED.lock() {
                *registered = ptr::from_mut(class) as usize;
            }
        })
        .register()
        .map_err(failed)?;
    let address = REGISTERED.lock().map(|class| *class).unwrap_or_default();
    // SAFETY: just registered.
    let entry = unsafe { &*(address as *const ClassEntry) };
    let count = entry.default_properties_count as usize;
    let scope = Scope {
        class: address,
        first: count - class.properties.len(),
        properties: class.properties,
    };
    for (name, mut method) in found {
        method.scope = scope;
        let function = entry.function_table.get(name.as_str());
        // SAFETY: a function table holds only pointers to functions.
        let function = function.and_then(|f| unsafe { f.ptr::<zend_function>() });
        let function = function.ok_or(format!("{}::{name} is missing", method.class))?;
        // SAFETY: as above.
        methods.insert(unsafe { key(function) }, method);
    }
    Ok(scope)
}

/// Tells the methods apart. PHP copies a function to subclasses, but not the
/// description of its parameters, which every function has for itself.
unsafe fn key(function: *const zend_function) -> usize {
    // SAFETY: the caller gives a function. `common` comes first in each variant.
    unsafe { (*function).common.arg_info as usize }
}

/// Registers the classes. A class comes after those that it needs.
pub fn register(classes: &'static [&'static [Class]]) -> Result<(), String> {
    let mut methods = HashMap::new();
    let mut scopes = HashMap::new();
    for class in classes.iter().copied().flatten() {
        let scope = declare(class, &mut methods, &scopes)?;
        scopes.insert(class.name, scope);
    }
    let _ = METHODS.set(methods);
    let _ = CLASSES.set(scopes);
    Ok(())
}

// Calls.

/// A running method.
pub struct Call {
    /// The object, or `null` in a static method.
    pub this: Zval,
    /// Has a value for every parameter.
    pub args: Vec<Zval>,
    /// How many arguments the caller gave.
    pub given: usize,
    /// The names of the class and the method.
    name: (&'static str, &'static str),
    scope: Scope,
}

impl Call {
    /// What `__METHOD__` is in PHP.
    pub fn method_name(&self) -> String {
        format!("{}::{}", self.name.0, self.name.1)
    }

    pub fn arg(&self, index: usize) -> &Zval {
        &self.args[index]
    }

    pub fn copy(&self, index: usize) -> Zval {
        self.args[index].shallow_clone()
    }

    /// The bytes of a parameter with the type `string`.
    pub fn text(&self, index: usize) -> &[u8] {
        php::bytes(&self.args[index]).unwrap_or_default()
    }

    pub fn get(&self, name: &str) -> Zval {
        read(&self.this, self.scope, name)
    }

    pub fn set(&self, name: &str, value: Zval) {
        write(&self.this, self.scope, name, &value);
    }

    /// Changes an array in a property without copying it. The property is
    /// `null` meanwhile, so `f` must not run PHP code.
    pub fn change<T>(&self, name: &str, f: impl FnOnce(&mut ZendHashTable) -> T) -> T {
        change(&self.this, self.scope, name, f)
    }

    /// Calls a method of the object, also one that is not public or that a
    /// subclass overrides. The name has to be in lower case.
    pub fn call(&self, name: &str, args: &[Zval]) -> R<Zval> {
        php::call_own(&self.this, name, args)
    }

    pub fn class_name(&self) -> &str {
        php::object(&self.this)
            .map(php::Object::class_name)
            .unwrap_or_default()
    }
}

fn scope_of(class: &str) -> Scope {
    let classes = CLASSES.get().and_then(|classes| classes.get(class));
    classes.copied().unwrap_or_default()
}

/// Reads a property of an object of a class of this module.
pub fn property(object: &Zval, class: &str, name: &str) -> Zval {
    read(object, scope_of(class), name)
}

pub fn set_property(object: &Zval, class: &str, name: &str, value: &Zval) {
    write(object, scope_of(class), name, value);
}

fn read(object: &Zval, scope: Scope, name: &str) -> Zval {
    let slot = scope.slot(name);
    debug_assert!(slot.is_some(), "no property {name}");
    match (php::object(object), slot) {
        (Some(object), Some(slot)) => object.slot(slot),
        _ => php::null(),
    }
}

fn write(object: &Zval, scope: Scope, name: &str, value: &Zval) {
    let slot = scope.slot(name);
    debug_assert!(slot.is_some(), "no property {name}");
    if let (Some(object), Some(slot)) = (php::object(object), slot) {
        object.set_slot(slot, php::copy(value));
    }
}

fn change<T>(
    object: &Zval,
    scope: Scope,
    name: &str,
    f: impl FnOnce(&mut ZendHashTable) -> T,
) -> T {
    let mut value = read(object, scope, name);
    write(object, scope, name, &php::null());
    if !value.is_array() {
        value = php::array(ZendHashTable::new());
    }
    let out = f(php::array_mut(&mut value).expect("an array"));
    write(object, scope, name, &value);
    out
}

ext_php_rs::zend_fastcall! {
    /// What PHP calls for every method.
    extern fn run(frame: &mut ExecuteData, out: &mut Zval) {
        ext_php_rs::zend::run_handler(std::panic::AssertUnwindSafe(|| {
            // SAFETY: PHP gives the frame of the function that it calls.
            let method = unsafe { key(frame.func) };
            let Some(method) = METHODS.get().and_then(|methods| methods.get(&method)) else {
                return;
            };
            let result = prepare(method, frame).and_then(|call| (method.handler)(&call));
            match result {
                Ok(value) => *out = value,
                Err(error) => error.throw(),
            }
        }));
    }
}

fn prepare(method: &'static Method, frame: &mut ExecuteData) -> R<Call> {
    /// `ZEND_CALL_HAS_EXTRA_NAMED_PARAMS`
    const HAS_NAMED: u32 = 1 << 27;
    const SLOT: usize = size_of::<ExecuteData>().div_ceil(size_of::<Zval>());
    // SAFETY: a frame has the number of its arguments here, and the arguments
    // behind itself.
    let given = unsafe { frame.This.u2.num_args } as usize;
    let first = unsafe { ptr::from_mut(frame).cast::<Zval>().add(SLOT) };
    // SAFETY: as above.
    let rest = method.parameters.last().filter(|p| p.is_variadic);
    let fixed = method.parameters.len() - usize::from(rest.is_some());
    let mut args: Vec<Zval> = (0..given.min(fixed))
        .map(|index| php::copy(unsafe { &*first.add(index) }))
        .collect();
    let this = match frame.This.is_object() {
        true => frame.This.shallow_clone(),
        false => php::null(),
    };
    if given < method.required {
        return Err(too_few(method, frame, given));
    }
    for (index, value) in args.iter_mut().enumerate() {
        check(method, frame, index, value)?;
    }
    for parameter in &method.parameters[args.len()..fixed] {
        args.push(default(parameter.default.unwrap_or("null")));
    }
    if rest.is_some() {
        // SAFETY: as above.
        let more = (fixed..given).map(|index| php::copy(unsafe { &*first.add(index) }));
        let mut more = php::list(more);
        // SAFETY: the flag says that the frame has such an array.
        let named = unsafe {
            match frame.This.u1.type_info & HAS_NAMED {
                0 => None,
                _ => frame.extra_named_params.as_ref(),
            }
        };
        if let (Some(more), Some(named)) = (php::array_mut(&mut more), named) {
            for (name, value) in php::pairs(named) {
                php::set_name(more, &name, php::copy(value));
            }
        }
        args.push(more);
    }
    Ok(Call {
        this,
        args,
        given,
        name: (&method.class, method.name),
        scope: method.scope,
    })
}

fn default(text: &str) -> Zval {
    match text {
        "null" => php::null(),
        "true" => php::bool(true),
        "false" => php::bool(false),
        "[]" => php::array(ZendHashTable::new()),
        _ => match text.strip_prefix('\'').and_then(|t| t.strip_suffix('\'')) {
            Some(text) => php::string(text),
            None => php::int(text.parse().unwrap_or_default()),
        },
    }
}

/// The caller, if it is code of a program.
fn caller(frame: &ExecuteData) -> Option<(&ExecuteData, &zend_function)> {
    const USER_FUNCTION: u8 = 2;
    let caller = frame.previous()?;
    // SAFETY: a frame points to its function, or to nothing.
    let function = unsafe { caller.func.as_ref() }?;
    // SAFETY: the type is the first field of every variant.
    (unsafe { function.type_ } == USER_FUNCTION).then_some((caller, function))
}

/// The file and the line that a call is in.
fn place(frame: &ExecuteData) -> Option<(String, u32)> {
    let (caller, function) = caller(frame)?;
    // SAFETY: the function is written in PHP, so it has a file. While it calls
    // something, its frame points to the running instruction.
    unsafe {
        let file = function.op_array.filename.as_ref()?;
        let line = caller.opline.as_ref()?.lineno;
        let file = String::from_utf8_lossy(AsRef::<[u8]>::as_ref(file)).into_owned();
        Some((file, line))
    }
}

fn too_few(method: &Method, frame: &ExecuteData, given: usize) -> crate::engine::error::Fail {
    let Method {
        class,
        name,
        required,
        ..
    } = method;
    let place = place(frame).map(|(file, line)| format!(" in {file} on line {line}"));
    let how = match *required == method.parameters.len() {
        true => "exactly",
        false => "at least",
    };
    let message = format!(
        "Too few arguments to function {class}::{name}(), {given} passed{} and {how} {required} expected",
        place.unwrap_or_default()
    );
    exception("ArgumentCountError", &message)
}

fn check(method: &Method, frame: &ExecuteData, index: usize, value: &mut Zval) -> R<()> {
    unsafe extern "C" {
        fn zend_verify_scalar_type_hint(
            mask: u32,
            value: *mut Zval,
            is_strict: bool,
            is_internal: bool,
        ) -> bool;
    }
    let parameter = &method.parameters[index];
    let Some(ty) = &parameter.ty else {
        return Ok(());
    };
    if ty.accepts(value) {
        return Ok(());
    }
    let mask = ty.mask & SCALAR;
    if mask != 0 {
        // SAFETY: `common` comes first in each variant.
        let is_strict = caller(frame)
            .is_some_and(|(_, f)| unsafe { f.common.fn_flags } & ZEND_ACC_STRICT_TYPES != 0);
        // SAFETY: the value is a copy that belongs to us.
        let fits = unsafe { zend_verify_scalar_type_hint(mask, value, is_strict, false) };
        php::check()?;
        if fits {
            return Ok(());
        }
    }
    let place = place(frame).map(|(file, line)| format!(", called in {file} on line {line}"));
    // PHP writes a default of `null` as part of the type.
    let expected = &parameter.text;
    let message = format!(
        "{}::{}(): Argument #{} (${}) must be of type {expected}, {} given{}",
        method.class,
        method.name,
        index + 1,
        parameter.name,
        php::given(value),
        place.unwrap_or_default()
    );
    Err(exception("TypeError", &message))
}

/// The class entry of an interface or class for a check.
pub fn is_a(value: &Zval, class: &str) -> bool {
    let scope = scope_of(class).class;
    // SAFETY: the table has only registered classes.
    php::object(value)
        .is_some_and(|o| scope != 0 && o.is_a(unsafe { &*(scope as *const ClassEntry) }))
}

#[cfg(test)]
mod tests {
    use super::*;

    #[test]
    fn signatures_are_read() {
        let text = "protected static find(string $name, ?Source $of = null, string|\\A $b = '', $c = []): ?array";
        let signature = Signature::parse(text);
        assert_eq!(signature.name, "find");
        assert!(signature.flags.contains(MethodFlags::Protected));
        assert!(signature.flags.contains(MethodFlags::Static));
        assert_eq!(signature.returns, Some("?array"));
        assert_eq!(signature.required(), 1);
        let names: Vec<_> = signature.parameters.iter().map(|p| p.name).collect();
        assert_eq!(names, ["name", "of", "b", "c"]);
        let types: Vec<_> = signature.parameters.iter().map(|p| &*p.text).collect();
        let source = "?Shopware\\PHPExtension\\Twig\\Source";
        assert_eq!(types, ["string", source, "A|string", ""]);
        assert!(signature.parameters[3].ty.is_none());
    }
}
