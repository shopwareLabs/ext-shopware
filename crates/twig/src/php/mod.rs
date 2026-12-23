//! The boundary to the Zend engine. All `unsafe` code of the extension is here.
//!
//! Every function that can run PHP code reports a pending exception as
//! [`Fail::Thrown`]. Values are plain [`Zval`]s, so arrays and objects are
//! shared with PHP by reference count and never copied on the way in or out.
//!
//! PHP writes to reference counts, hashes and properties at any time. Rust may
//! assume that nothing changes behind a `&`, so a pointer that is written
//! through must never come from a reference. Objects and strings are therefore
//! passed on as the raw pointers their zval holds, see [`Object`] and [`text`].

pub mod native;

use ext_php_rs::boxed::ZBox;
use ext_php_rs::ffi::{
    _call_user_function_impl, ZEND_ACC_HAS_RETURN_TYPE, ZEND_ACC_NOT_SERIALIZABLE, ZEND_ACC_PUBLIC,
    ZEND_ACC_STATIC, php_output_write, zend_call_known_function, zend_fetch_function_str,
    zend_function, zend_hash_find, zend_hash_update, zend_is_callable, zend_is_identical,
    zend_is_true, zend_lookup_class_ex, zend_result, zend_string,
};
use ext_php_rs::types::{ArrayKey, ZendHashTable, ZendObject, ZendStr, Zval};
use ext_php_rs::zend::{ClassEntry, ExecutorGlobals, ce};
use std::marker::PhantomData;
use std::ptr;

use crate::classes::values::Charset;
use crate::engine::error::{Fail, R, fail};

pub type Array = ZendHashTable;

const IS_STRING: u32 = 6;
const REFCOUNTED: u32 = 1 << 8;
/// `GC_IMMUTABLE`, which marks interned strings.
const GC_IMMUTABLE: u32 = 1 << 6;

// Exported by PHP, but not part of the bindings of ext-php-rs.
unsafe extern "C" {
    fn zend_compare(a: *const Zval, b: *const Zval) -> i32;
    fn zval_get_string_func(value: *const Zval) -> *mut zend_string;
    fn zval_get_double_func(value: *const Zval) -> f64;
    fn concat_function(out: *mut Zval, a: *const Zval, b: *const Zval) -> zend_result;
    fn add_function(out: *mut Zval, a: *const Zval, b: *const Zval) -> zend_result;
    fn sub_function(out: *mut Zval, a: *const Zval, b: *const Zval) -> zend_result;
    fn mul_function(out: *mut Zval, a: *const Zval, b: *const Zval) -> zend_result;
    fn div_function(out: *mut Zval, a: *const Zval, b: *const Zval) -> zend_result;
    fn mod_function(out: *mut Zval, a: *const Zval, b: *const Zval) -> zend_result;
    fn pow_function(out: *mut Zval, a: *const Zval, b: *const Zval) -> zend_result;
    fn bitwise_or_function(out: *mut Zval, a: *const Zval, b: *const Zval) -> zend_result;
    fn bitwise_and_function(out: *mut Zval, a: *const Zval, b: *const Zval) -> zend_result;
    fn bitwise_xor_function(out: *mut Zval, a: *const Zval, b: *const Zval) -> zend_result;
}

#[derive(Debug, Clone, Copy)]
pub enum Arith {
    Add,
    Sub,
    Mul,
    Div,
    Mod,
    Pow,
    BitOr,
    BitAnd,
    BitXor,
}

/// PHP's own operator, with its conversions and errors.
pub fn arith(op: Arith, a: &Zval, b: &Zval) -> R<Zval> {
    let function = match op {
        Arith::Add => add_function,
        Arith::Sub => sub_function,
        Arith::Mul => mul_function,
        Arith::Div => div_function,
        Arith::Mod => mod_function,
        Arith::Pow => pow_function,
        Arith::BitOr => bitwise_or_function,
        Arith::BitAnd => bitwise_and_function,
        Arith::BitXor => bitwise_xor_function,
    };
    let mut out = Zval::new();
    // SAFETY: all three are valid zvals, and `out` does not alias the operands.
    unsafe { function(&raw mut out, a, b) };
    check()?;
    Ok(out)
}

/// Appends to a string. Only copies it if someone shares it.
pub fn append(text: &mut Zval, value: &Zval) -> R<()> {
    let value = to_string(value)?;
    let text = ptr::from_mut(text);
    // SAFETY: valid zvals. The function allows that the result is an operand.
    unsafe { concat_function(text, text, &raw const value) };
    check()
}

/// PHP's `<=>`.
pub fn compare(a: &Zval, b: &Zval) -> R<i32> {
    // SAFETY: both are valid zvals.
    let order = unsafe { zend_compare(a, b) };
    check()?;
    Ok(order)
}

/// PHP's `===`.
pub fn identical(a: &Zval, b: &Zval) -> bool {
    // SAFETY: both are valid zvals.
    unsafe {
        // PHP 8.2 declares them mutable, but does not write either.
        zend_is_identical(
            ptr::from_ref(a.dereference()).cast_mut(),
            ptr::from_ref(b.dereference()).cast_mut(),
        )
    }
}

// The PHP function returns an int before PHP 8.4, and a bool since.
#[allow(clippy::useless_conversion)]
pub fn truthy(value: &Zval) -> bool {
    // SAFETY: a valid zval.
    unsafe { i32::from(zend_is_true(ptr::from_ref(value).cast_mut())) != 0 }
}

pub fn to_float(value: &Zval) -> f64 {
    // SAFETY: a valid zval.
    unsafe { zval_get_double_func(value) }
}

pub fn has_exception() -> bool {
    ExecutorGlobals::has_exception()
}

/// Fails if a call left an exception behind.
pub fn check() -> R<()> {
    if ExecutorGlobals::has_exception() {
        Err(Fail::Thrown)
    } else {
        Ok(())
    }
}

/// The value itself, or a new reference to it.
pub fn copy(value: &Zval) -> Zval {
    value.dereference().shallow_clone()
}

pub fn null() -> Zval {
    Zval::null()
}

pub fn bool(value: bool) -> Zval {
    let mut out = Zval::new();
    out.set_bool(value);
    out
}

pub fn int(value: i64) -> Zval {
    let mut out = Zval::new();
    out.set_long(value);
    out
}

pub fn float(value: f64) -> Zval {
    let mut out = Zval::new();
    out.set_double(value);
    out
}

pub fn string(value: impl AsRef<[u8]>) -> Zval {
    let mut out = Zval::new();
    out.set_zend_string(ZendStr::new(value, false));
    out
}

pub fn array(value: ZBox<Array>) -> Zval {
    let mut out = Zval::new();
    out.set_hashtable(value);
    out
}

pub fn list(values: impl IntoIterator<Item = Zval>) -> Zval {
    let mut out = Array::new();
    for value in values {
        push(&mut out, value);
    }
    array(out)
}

/// The bytes of a string value.
pub fn bytes(value: &Zval) -> Option<&[u8]> {
    value.zend_str().map(ZendStr::as_bytes)
}

/// Calls `f` with the value converted to a string as PHP does.
pub fn with_str<T>(value: &Zval, f: impl FnOnce(&[u8]) -> T) -> R<T> {
    let value = value.dereference();
    if let Some(text) = bytes(value) {
        return Ok(f(text));
    }
    if let Some(n) = value.long() {
        let mut buffer = [0u8; 20];
        return Ok(f(format_int(n, &mut buffer)));
    }
    if value.is_null() || value.is_false() {
        return Ok(f(b""));
    }
    let text = convert_to_string(value)?;
    Ok(f(bytes(&text).unwrap_or_default()))
}

pub fn to_bytes(value: &Zval) -> R<Vec<u8>> {
    with_str(value, <[u8]>::to_vec)
}

/// An argument that has to be a string. The names are for the error, which is
/// the one of the PHP function that Twig calls.
pub fn text_argument(value: &Zval, argument: &str) -> R<Zval> {
    let is_text = |o: Object<'_>| o.is_a(ce::stringable());
    if value.is_array() || object(value).is_some_and(|o| !is_text(o)) {
        return Err(wrong_type(value, argument, "string"));
    }
    to_string(value)
}

/// Like [`text_argument`], but `null` is an error too.
pub fn text_parameter(value: &Zval, argument: &str) -> R<Zval> {
    if value.is_null() {
        return Err(wrong_type(value, argument, "string"));
    }
    text_argument(value, argument)
}

/// The cast `(int)`. PHP has rules of its own for floats that do not fit.
pub fn cast_int(number: f64) -> R<i64> {
    if (-(2f64.powi(63))..2f64.powi(63)).contains(&number) {
        return Ok(number as i64);
    }
    Ok(call("intval", &[float(number)])?.long().unwrap_or(0))
}

/// An argument that has to be an integer.
pub fn int_argument(value: &Zval, argument: &str) -> R<i64> {
    int_of(value, argument, "int")
}

/// `expected` is the type for the message.
pub fn int_of(value: &Zval, argument: &str, expected: &str) -> R<i64> {
    let value = value.dereference();
    if let Some(number) = value.long().filter(|_| value.is_long()) {
        return Ok(number);
    }
    let is_number = value.is_null()
        || value.is_bool()
        || value.is_double()
        || value.is_string() && call("is_numeric", &[copy(value)])?.is_true();
    let number = if is_number { to_float(value) } else { 0.0 };
    if !is_number || !(-(2f64.powi(63))..2f64.powi(63)).contains(&number) {
        return Err(wrong_type(value, argument, expected));
    }
    // A text can hold more digits than a float.
    match value.is_string() {
        true => Ok(call("intval", &[copy(value)])?.long().unwrap_or(0)),
        false => Ok(number as i64),
    }
}

pub fn wrong_type(value: &Zval, argument: &str, expected: &str) -> Fail {
    let kind = given(value);
    crate::classes::values::type_error(&format!(
        "{argument} must be of type {expected}, {kind} given"
    ))
}

/// PHP 8.4 changed the messages of `implode` and of the spread operator.
pub const HAS_84_MESSAGES: bool = ext_php_rs::ffi::ZEND_MODULE_API_NO >= 20_240_924;

/// Whether PHP names the values `true` and `false` in messages, as of PHP 8.3.
pub const NAMES_VALUES: bool = ext_php_rs::ffi::ZEND_MODULE_API_NO >= 20_230_831;

/// The type of a value as in the type errors of PHP.
pub fn given(value: &Zval) -> &str {
    match crate::engine::render::kind(value) {
        "bool" if NAMES_VALUES && value.dereference().is_true() => "true",
        "bool" if NAMES_VALUES => "false",
        kind => kind,
    }
}

/// Visits what the spread operator gives. It accepts nothing else. `error` is
/// the class of the exception, which is not the same for lists and calls.
pub fn unpack(value: &Zval, error: &str, f: impl FnMut(Zval, Zval) -> R<bool>) -> R<()> {
    if !crate::engine::filters::is_iterable(value) {
        let mut message = "Only arrays and Traversables can be unpacked".to_owned();
        if HAS_84_MESSAGES {
            message += &format!(", {} given", given(value));
        }
        let error = if value.is_object() {
            "TypeError"
        } else {
            error
        };
        return Err(crate::classes::values::exception(error, &message));
    }
    each(value, f)
}

pub fn positional_after_named() -> Fail {
    crate::classes::values::exception(
        "Error",
        "Cannot use positional argument after named argument during unpacking",
    )
}

/// The characters of a text that is no UTF-8 for `mb_substr` and `mb_strlen`
/// before PHP 8.3. Only the first byte of a character tells its length.
pub fn chars_by_first_byte(mut text: &[u8]) -> Vec<&[u8]> {
    let mut chars = Vec::new();
    while let Some(first) = text.first() {
        let size = match first {
            0xC2..=0xDF => 2,
            0xE0..=0xEF => 3,
            0xF0..=0xF4 => 4,
            _ => 1,
        };
        let (char, rest) = text.split_at(size.min(text.len()));
        chars.push(char);
        text = rest;
    }
    chars
}

/// The text with "?" for bytes that are no UTF-8, like the functions of mbstring.
pub fn utf8(text: &[u8]) -> std::borrow::Cow<'_, str> {
    if let Ok(text) = str::from_utf8(text) {
        return text.into();
    }
    let mut out = String::with_capacity(text.len());
    for chunk in text.utf8_chunks() {
        out.push_str(chunk.valid());
        if !chunk.invalid().is_empty() {
            out.push('?');
        }
    }
    out.into()
}

/// A string zval, sharing the value when it is a string already.
pub fn to_string(value: &Zval) -> R<Zval> {
    let value = value.dereference();
    if value.is_string() {
        Ok(value.shallow_clone())
    } else {
        convert_to_string(value)
    }
}

fn convert_to_string(value: &Zval) -> R<Zval> {
    let mut out = Zval::new();
    // SAFETY: returns an owned zend_string, also when it throws.
    out.set_zend_string(unsafe { ZBox::from_raw(zval_get_string_func(value)) });
    check()?;
    Ok(out)
}

fn format_int(value: i64, buffer: &mut [u8; 20]) -> &[u8] {
    let mut at = buffer.len();
    let mut rest = value.unsigned_abs();
    loop {
        at -= 1;
        buffer[at] = b'0' + (rest % 10) as u8;
        rest /= 10;
        if rest == 0 {
            break;
        }
    }
    if value < 0 {
        at -= 1;
        buffer[at] = b'-';
    }
    &buffer[at..]
}

// Arrays.

/// The array of a value for writing. Copies it first if anyone shares it.
pub fn array_mut(value: &mut Zval) -> Option<&mut Array> {
    // PHP keeps literal arrays immutable and does not count references to
    // them. `Zval::array_mut` would copy one, but still mark the copy as not
    // counted, so it would never be freed and never be seen as shared.
    if let Some(literal) = value.array().filter(|a| a.is_immutable()) {
        *value = array(literal.to_owned());
    }
    value.array_mut()
}

/// The string of a value, for functions of PHP that store its hash in it.
fn text(value: &Zval) -> Option<*mut ZendStr> {
    let value = value.dereference();
    if !value.is_string() {
        return None;
    }
    // SAFETY: the type says which field of the union is in use.
    Some(unsafe { value.value.str_ })
}

/// Finds a value by a name that is known not to be numeric.
pub fn get_name<'a>(array: &'a Array, name: &Zval) -> Option<&'a Zval> {
    let name = text(name)?;
    // SAFETY: both are valid. The lookup only caches the hash in the string.
    unsafe { zend_hash_find(array, name).as_ref() }
}

pub fn set_name(array: &mut Array, name: &Zval, value: Zval) {
    let Some(name) = text(name) else { return };
    let mut value = std::mem::ManuallyDrop::new(value);
    // SAFETY: all are valid. The array takes over the value, and its own
    // reference to the name. It frees the old value.
    unsafe { zend_hash_update(array, name, &raw mut *value) };
}

pub fn remove(array: &mut Array, key: &Zval) {
    if let Some(key) = Key::of(key) {
        array.remove(key.array_key());
    }
}

pub fn remove_name(array: &mut Array, name: &Zval) {
    if let Some(name) = name.zend_str() {
        array.remove(ArrayKey::ZendString(name));
    }
}

pub fn push(array: &mut Array, value: Zval) {
    // Fails only when the largest index is taken. PHP reports that as well.
    let _ = array.push(value);
}

/// An offset as PHP normalizes it: numeric strings, floats, booleans and null.
pub enum Key<'a> {
    Int(i64),
    Str(&'a ZendStr),
    Empty,
}

impl<'a> Key<'a> {
    pub fn of(value: &'a Zval) -> Option<Self> {
        let value = value.dereference();
        if let Some(text) = value.zend_str() {
            return Some(match ArrayKey::from(text) {
                ArrayKey::Long(index) => Key::Int(index),
                _ => Key::Str(text),
            });
        }
        if let Some(index) = value.long() {
            return Some(Key::Int(index));
        }
        if let Some(number) = value.double() {
            return Some(Key::Int(number as i64));
        }
        if let Some(flag) = value.bool() {
            return Some(Key::Int(flag.into()));
        }
        value.is_null().then_some(Key::Empty)
    }

    fn array_key(&self) -> ArrayKey<'a> {
        match *self {
            Key::Int(index) => ArrayKey::Long(index),
            Key::Str(text) => ArrayKey::ZendString(text),
            Key::Empty => ArrayKey::Str(""),
        }
    }
}

pub fn get<'a>(array: &'a Array, key: &Zval) -> Option<&'a Zval> {
    array.get(Key::of(key)?.array_key())
}

pub fn set(array: &mut Array, key: &Zval, value: Zval) -> R<()> {
    let Some(key) = Key::of(key) else {
        return fail("Illegal offset type");
    };
    let _ = array.insert(key.array_key(), value);
    Ok(())
}

/// Keys and values, in order. The keys share the strings of the array.
pub fn pairs(array: &Array) -> impl Iterator<Item = (Zval, &Zval)> {
    let mut at = 0;
    std::iter::from_fn(move || next_entry(array, &mut at))
}

/// The entry at position `at` or after it, and moves `at` behind it.
fn next_entry<'a>(array: &'a Array, at: &mut u32) -> Option<(Zval, &'a Zval)> {
    const PACKED: u32 = 1 << 2;
    while *at < array.nNumUsed {
        let index = *at as usize;
        *at += 1;
        // SAFETY: the flag tells which kind of table it is. Positions below
        // `nNumUsed` are initialized, and the unused ones are marked so.
        let (value, key) = unsafe {
            if array.u.flags & PACKED != 0 {
                (&*array.__bindgen_anon_1.arPacked.add(index), None)
            } else {
                let bucket = &*array.__bindgen_anon_1.arData.add(index);
                (&bucket.val, Some((bucket.h, bucket.key)))
            }
        };
        if value.get_type() == ext_php_rs::flags::DataType::Undef {
            continue;
        }
        let key = match key {
            None => int(index as i64),
            Some((number, text)) if text.is_null() => int(number as i64),
            Some((_, text)) => share(text),
        };
        return Some((key, value.dereference()));
    }
    None
}

/// A new reference to a string of the engine.
fn share(text: *mut zend_string) -> Zval {
    let mut borrowed = std::mem::ManuallyDrop::new(Zval::new());
    // SAFETY: a live string. The first value only lends it to the clone, which
    // counts its reference unless PHP keeps the string forever.
    unsafe {
        let is_interned = (*text).gc.u.type_info & GC_IMMUTABLE != 0;
        borrowed.value.str_ = text;
        borrowed.u1.type_info = if is_interned {
            IS_STRING
        } else {
            IS_STRING | REFCOUNTED
        };
    }
    borrowed.shallow_clone()
}

pub fn is_list(array: &Array) -> bool {
    array.has_sequential_keys()
}

// Objects.

/// An object that a zval keeps alive.
#[derive(Clone, Copy)]
pub struct Object<'a> {
    pointer: *mut ZendObject,
    owner: PhantomData<&'a Zval>,
}

/// The object of a value.
pub fn object(value: &Zval) -> Option<Object<'_>> {
    let value = value.dereference();
    if !value.is_object() {
        return None;
    }
    // SAFETY: the type says which field of the union is in use.
    Some(Object {
        pointer: unsafe { value.value.obj },
        owner: PhantomData,
    })
}

impl<'a> Object<'a> {
    /// Another reference to the object.
    pub fn value(self) -> Zval {
        let mut out = Zval::new();
        // SAFETY: a live object. This counts the new reference.
        out.set_object(unsafe { &mut *self.pointer });
        out
    }

    fn class(self) -> &'a ClassEntry {
        // SAFETY: a live object has a class, which lives longer than it.
        unsafe { &*(*self.pointer).ce }
    }

    fn handlers(self) -> &'a ext_php_rs::ffi::zend_object_handlers {
        // SAFETY: a live object has handlers, which are never freed.
        unsafe { &*(*self.pointer).handlers }
    }

    pub fn class_name(self) -> &'a str {
        self.class().name().unwrap_or_default()
    }

    pub fn is_a(self, class: &ClassEntry) -> bool {
        self.class().instance_of(class)
    }

    /// PHP's `$object instanceof $class`, which does not load the class.
    pub fn is_a_named(self, class: &Zval) -> bool {
        const NO_AUTOLOAD: u32 = 0x80;
        let Some(name) = text(class) else {
            return false;
        };
        // SAFETY: a live string, and a class lives as long as the request.
        let class = unsafe { zend_lookup_class_ex(name, ptr::null_mut(), NO_AUTOLOAD).as_ref() };
        class.is_some_and(|class| self.is_a(class))
    }

    /// Different for every object that is alive.
    /// Whether the class has this name, or one of its parents has. Unlike
    /// [`Self::is_a_named`], it never loads a class.
    pub fn descends_from(self, name: &str) -> bool {
        let mut class = Some(self.class());
        while let Some(found) = class {
            if found.name() == Some(name) {
                return true;
            }
            class = found.parent();
        }
        false
    }

    /// Reads a declared property by its place in the object.
    pub fn slot(self, index: usize) -> Zval {
        // SAFETY: see `slot_pointer`. The value is copied.
        unsafe { self.slot_pointer(index).as_ref() }
            .map(copy)
            .unwrap_or_default()
    }

    /// Writes a declared property without a type by its place in the object.
    pub fn set_slot(self, index: usize, value: Zval) {
        let place = self.slot_pointer(index);
        // SAFETY: see `slot_pointer`. A reference that PHP code made stays one.
        // The old value is freed last, because that can run PHP code.
        unsafe {
            let place = match (*place).is_reference() {
                true => &raw mut (*(*place).value.ref_).val,
                false => place,
            };
            drop(ptr::replace(place, value));
        }
    }

    fn slot_pointer(self, index: usize) -> *mut Zval {
        debug_assert!(index < self.class().default_properties_count as usize);
        // SAFETY: an object ends with a value for each property that its class
        // declares. The callers use only slots of the class of the object.
        unsafe {
            (&raw mut (*self.pointer).properties_table)
                .cast::<Zval>()
                .add(index)
        }
    }

    /// The class that has the code of a method, which is given in lower case.
    pub fn declares(self, method: &str) -> Option<&'a str> {
        let entry = get_name(&self.class().function_table, &string(method))?;
        // SAFETY: a function table holds only pointers to functions, and a
        // function of a class points to the class.
        unsafe {
            entry
                .ptr::<zend_function>()?
                .as_ref()?
                .common
                .scope
                .as_ref()?
        }
        .name()
    }

    pub fn id(self) -> usize {
        self.pointer.addr()
    }

    pub fn is_traversable(self) -> bool {
        self.is_a(ce::traversable())
    }

    pub fn has_magic_call(self) -> bool {
        !self.class().__call.is_null()
    }
}

/// `$this` of the running method.
pub fn this() -> Zval {
    let frame = ExecutorGlobals::get().current_execute_data;
    // SAFETY: PHP calls every method with a frame, whose `This` it keeps alive.
    unsafe { frame.as_ref() }
        .map(|frame| frame.This.shallow_clone())
        .unwrap_or_default()
}

// Calls.

fn call_known(
    function: *mut zend_function,
    object: Option<Object<'_>>,
    args: &[Zval],
    named: *mut Array,
) -> R<Zval> {
    let mut out = Zval::new();
    let object = object.map_or(ptr::null_mut(), |o| o.pointer);
    let class = if object.is_null() {
        // A static method runs in the scope of its class. A function has none.
        // SAFETY: `common` comes first in every variant of the union.
        unsafe { (*function).common.scope }
    } else {
        // SAFETY: `object` points to a live object.
        unsafe { (*object).ce }
    };
    // SAFETY: the callers give a function of the engine's tables and, for a
    // method, an object of its class. PHP copies the arguments.
    unsafe {
        zend_call_known_function(
            function,
            object,
            class,
            &raw mut out,
            args.len() as u32,
            args.as_ptr().cast_mut(),
            named,
        );
    }
    check()?;
    Ok(deref(out))
}

fn deref(value: Zval) -> Zval {
    if value.is_reference() {
        copy(&value)
    } else {
        value
    }
}

/// Calls a global PHP function by its lower-case name.
pub fn call(name: &str, args: &[Zval]) -> R<Zval> {
    // SAFETY: a pointer and length of a live string.
    let function = unsafe { zend_fetch_function_str(name.as_ptr().cast(), name.len()) };
    if function.is_null() {
        return fail(format!("The PHP function \"{name}\" is not available."));
    }
    call_known(function, None, args, ptr::null_mut())
}

pub fn call_value(callable: &Zval, args: &[Zval], named: Option<&Array>) -> R<Zval> {
    let mut out = Zval::new();
    let named = named.map_or(ptr::null_mut(), |n| ptr::from_ref(n).cast_mut());
    // SAFETY: valid zvals. PHP copies the arguments and only reads `named`.
    let result = unsafe {
        _call_user_function_impl(
            ptr::null_mut(),
            ptr::from_ref(callable).cast_mut(),
            &raw mut out,
            args.len() as u32,
            args.as_ptr().cast_mut(),
            named,
        )
    };
    check()?;
    if result < 0 {
        return fail("The value is not callable.");
    }
    Ok(deref(out))
}

pub fn is_callable(value: &Zval) -> bool {
    // SAFETY: a valid zval, and the name is not requested.
    unsafe { zend_is_callable(ptr::from_ref(value).cast_mut(), 0, ptr::null_mut()) }
}

/// A public method that belongs to the class of the object it was found on.
pub struct Method<'a> {
    object: Object<'a>,
    function: *mut zend_function,
}

impl<'a> Method<'a> {
    pub fn name(&self) -> Zval {
        // SAFETY: see `find`. Every function of a class has a name.
        let name = unsafe { (*self.function).common.function_name.as_ref() };
        name.map(|name| string(name.as_bytes())).unwrap_or_default()
    }

    /// `name` must be in lower case.
    pub fn find(object: Object<'a>, name: &Zval) -> Option<Self> {
        let entry = get_name(&object.class().function_table, name)?;
        // SAFETY: a function table holds only pointers to functions, which live
        // as long as the class.
        let function = unsafe { entry.ptr::<zend_function>()? };
        // SAFETY: as above. `common` is the shared head of every variant.
        let flags = unsafe { (*function).common.fn_flags };
        (flags & ZEND_ACC_PUBLIC != 0).then_some(Self { object, function })
    }

    pub fn call(&self, args: &[Zval], named: Option<&Array>) -> R<Zval> {
        let named = named.map_or(ptr::null_mut(), |n| ptr::from_ref(n).cast_mut());
        // SAFETY: see `find`.
        let is_static = unsafe { (*self.function).common.fn_flags } & ZEND_ACC_STATIC != 0;
        if !is_static {
            return call_known(self.function, Some(self.object), args, named);
        }
        let mut out = Zval::new();
        // SAFETY: a static method takes a class and no object.
        unsafe {
            zend_call_known_function(
                self.function,
                ptr::null_mut(),
                (*self.object.pointer).ce,
                &raw mut out,
                args.len() as u32,
                args.as_ptr().cast_mut(),
                named,
            );
        }
        check()?;
        Ok(deref(out))
    }
}

/// Calls a method by its lower-case name, if the object has it.
pub fn call_method(object: Object<'_>, name: &str, args: &[Zval]) -> R<Option<Zval>> {
    match Method::find(object, &string(name)) {
        Some(method) => method.call(args, None).map(Some),
        None => Ok(None),
    }
}

/// Whether a class has a constant of this name, also if it is not public.
pub fn has_constant(object: Object<'_>, name: &[u8]) -> bool {
    // SAFETY: a live object has a class, which outlives it.
    let class = unsafe { &*(*object.pointer).ce };
    pairs(&class.constants_table).any(|(key, _)| bytes(&key) == Some(name))
}

/// Reads a property that is visible from outside the class. With `probe` it
/// only looks whether there is one.
pub fn property(object: Object<'_>, name: &Zval, probe: bool) -> R<Option<Zval>> {
    const EXISTS: i32 = 2;
    const IS_SET: i32 = 0;
    const READ: i32 = 0;
    let Some(name) = text(name) else {
        return Ok(None);
    };
    let object_ptr = object.pointer;
    let handlers = object.handlers();
    let (Some(has), Some(read)) = (handlers.has_property, handlers.read_property) else {
        return Ok(None);
    };
    // SAFETY: a live object and string. No cache slot is given.
    let mut exists = unsafe { has(object_ptr, name, EXISTS, ptr::null_mut()) } != 0;
    if !exists {
        // Only this asks `__isset()`.
        // SAFETY: as above.
        exists = unsafe { has(object_ptr, name, IS_SET, ptr::null_mut()) } != 0;
    }
    check()?;
    if !exists || probe {
        return Ok(exists.then(null));
    }
    let mut buffer = Zval::new();
    // SAFETY: as above. The result points into the object or to `buffer`, and
    // is copied before either can change.
    let value = unsafe { read(object_ptr, name, READ, ptr::null_mut(), &raw mut buffer).as_ref() }
        .map(copy);
    check()?;
    Ok(value)
}

/// Creates an object through its constructor.
pub fn new_object(class: &str, args: &[Zval]) -> R<Zval> {
    let Some(class) = ClassEntry::try_find(class) else {
        return fail(format!("The class \"{class}\" does not exist."));
    };
    let mut new = class.new();
    check()?;
    let mut out = Zval::new();
    // Takes its own reference. The box gives up the first one.
    out.set_object(&mut new);
    drop(new);
    if let Some(object) = object(&out) {
        call_method(object, "__construct", args)?;
    }
    Ok(out)
}

/// A public static method. Must not outlive the request.
pub struct StaticMethod {
    function: *mut zend_function,
}

impl StaticMethod {
    /// Finds a method by its lower-case name.
    pub fn find(class: &str, name: &str) -> R<Self> {
        let function = ClassEntry::try_find(class)
            .and_then(|class| get_name(&class.function_table, &string(name)))
            // SAFETY: a function table holds only pointers to functions.
            .and_then(|entry| unsafe { entry.ptr::<zend_function>() });
        match function {
            Some(function) => Ok(Self { function }),
            None => fail(format!("The method \"{class}::{name}\" does not exist.")),
        }
    }

    pub fn call(&self, args: &[Zval]) -> R<Zval> {
        call_known(self.function, None, args, ptr::null_mut())
    }
}

/// Calls a public static method by its lower-case name.
pub fn call_static(class: &str, name: &str, args: &[Zval]) -> R<Zval> {
    StaticMethod::find(class, name)?.call(args)
}

/// Visits an array or a `Traversable`. The callback returns `false` to stop.
pub fn each(value: &Zval, mut f: impl FnMut(Zval, Zval) -> R<bool>) -> R<()> {
    let mut iter = Iter::new(value)?;
    while let Some((key, value)) = iter.next()? {
        if !f(key, value)? {
            break;
        }
    }
    Ok(())
}

/// Walks an array or a `Traversable`. It keeps its own reference to the value,
/// so the template may change the variable during the loop.
pub struct Iter {
    // Declared first, so that it is freed before the object it iterates.
    source: Source,
    value: Box<Zval>,
}

enum Source {
    Empty,
    Array { at: u32 },
    Object { iter: ObjectIter, started: bool },
}

struct ObjectIter(ptr::NonNull<ext_php_rs::types::ZendIterator>);

impl Drop for ObjectIter {
    fn drop(&mut self) {
        // SAFETY: an iterator is a reference counted object, and this is the
        // reference `get_iterator` returned.
        unsafe {
            ext_php_rs::ffi::ext_php_rs_zend_object_release(self.0.as_ptr().cast());
        }
    }
}

impl Iter {
    /// Anything that cannot be iterated is an empty sequence, as in Twig.
    pub fn new(value: &Zval) -> R<Self> {
        let value = Box::new(copy(value));
        let source = if value.is_array() {
            // Nobody changes the table: every writer separates it first.
            Source::Array { at: 0 }
        } else if let Some(object) = object(&value).filter(|o| o.is_traversable()) {
            let class = object.class();
            let Some(get_iterator) = class.get_iterator else {
                return Ok(Self {
                    source: Source::Empty,
                    value,
                });
            };
            // SAFETY: a traversable class gives an iterator or throws.
            let iter = unsafe {
                get_iterator(
                    ptr::from_ref(class).cast_mut(),
                    ptr::from_ref(&*value).cast_mut(),
                    0,
                )
            };
            check()?;
            match ptr::NonNull::new(iter) {
                Some(iter) => Source::Object {
                    iter: ObjectIter(iter),
                    started: false,
                },
                None => Source::Empty,
            }
        } else {
            Source::Empty
        };
        Ok(Self { source, value })
    }

    pub fn next(&mut self) -> R<Option<(Zval, Zval)>> {
        match &mut self.source {
            Source::Empty => Ok(None),
            Source::Array { at } => {
                let entry = self.value.array().and_then(|array| next_entry(array, at));
                Ok(entry.map(|(key, value)| (key, copy(value))))
            }
            Source::Object { iter, started } => {
                // SAFETY: this is the only reference to the iterator.
                let iter = unsafe { iter.0.as_mut() };
                if *started {
                    iter.move_forward();
                } else {
                    *started = true;
                    iter.index = 0;
                    iter.rewind();
                }
                check()?;
                if !iter.valid() {
                    check()?;
                    return Ok(None);
                }
                let value = iter.get_current_data().map(copy).unwrap_or_default();
                check()?;
                // Without keys PHP counts, and it keeps the count in `index`.
                let key = match iter.get_current_key() {
                    Some(key) => key,
                    None => int(iter.index as i64),
                };
                iter.index += 1;
                check()?;
                Ok(Some((key, value)))
            }
        }
    }

    /// The length, when it is known without iterating.
    pub fn len(&self) -> R<Option<i64>> {
        if let Some(array) = self.value.array() {
            return Ok(Some(array.len() as i64));
        }
        match object(&self.value) {
            Some(object) if object.is_a(ce::countable()) => {
                Ok(call_method(object, "count", &[])?.and_then(|n| n.long()))
            }
            _ => Ok(None),
        }
    }
}

/// Writes to PHP's output layer.
pub fn echo(text: &[u8]) {
    // SAFETY: a pointer and length of a live buffer.
    unsafe { php_output_write(text.as_ptr().cast(), text.len()) };
}

/// Does what `@trigger_error(..., E_USER_DEPRECATED)` does. Only a handler sees
/// it, which may turn it into an exception.
pub fn deprecate(message: &str) -> R<()> {
    const E_USER_DEPRECATED: i64 = 16384;
    let message = string(syntax::message(message));
    silenced(|| call("trigger_error", &[message, int(E_USER_DEPRECATED)])).map(drop)
}

type Pair = (Zval, Zval);

/// Sorts by value and keeps the keys, like `uasort`.
pub fn call_sorted(value: &Zval, order: &mut dyn FnMut(&Pair, &Pair) -> R<i32>) -> R<Zval> {
    let mut items = Vec::new();
    each(value, |key, value| {
        items.push((key, value));
        Ok(true)
    })?;
    let mut out = Array::new();
    for (key, value) in crate::engine::filters::merge_sort(items, order)? {
        set(&mut out, &key, value)?;
    }
    Ok(array(out))
}

pub fn clone_object(object: Object<'_>) -> R<Zval> {
    let Some(clone) = object.handlers().clone_obj else {
        return fail("The object cannot be cloned");
    };
    // SAFETY: a live object. The handler returns a new one that we own.
    let mut copy = unsafe { ZBox::from_raw(clone(object.pointer)) };
    check()?;
    let mut out = Zval::new();
    out.set_object(&mut copy);
    Ok(out)
}

/// Writes a property that `Exception` declares.
pub fn set_exception_property(exception: &Zval, name: &str, value: &Zval) {
    unsafe extern "C" {
        fn zend_update_property(
            scope: *mut ClassEntry,
            object: *mut ZendObject,
            name: *const std::ffi::c_char,
            length: usize,
            value: *mut Zval,
        );
    }
    let Some(object) = object(exception) else {
        return;
    };
    let mut value = copy(value);
    // SAFETY: a live object and a class that all exceptions have as a parent.
    // PHP takes its own reference to the value.
    unsafe {
        zend_update_property(
            ptr::from_ref(ce::exception()).cast_mut(),
            object.pointer,
            name.as_ptr().cast(),
            name.len(),
            &raw mut value,
        );
    }
}

/// Reads a property as the class of the object sees it, also a protected one.
pub fn own_property(object: Object<'_>, name: &str) -> Zval {
    unsafe extern "C" {
        fn zend_read_property(
            scope: *mut ClassEntry,
            object: *mut ZendObject,
            name: *const std::ffi::c_char,
            length: usize,
            silent: bool,
            buffer: *mut Zval,
        ) -> *mut Zval;
    }
    let mut buffer = Zval::new();
    // SAFETY: a live object and a class. The result points into the object
    // or to `buffer`, and is copied before either can change.
    unsafe {
        zend_read_property(
            ptr::from_ref(object.class()).cast_mut(),
            object.pointer,
            name.as_ptr().cast(),
            name.len(),
            true,
            &raw mut buffer,
        )
        .as_ref()
    }
    .map(copy)
    .unwrap_or_default()
}

/// Calls a method by its lower-case name as the object itself does, so it need
/// not be public.
pub fn call_own(value: &Zval, name: &str, args: &[Zval]) -> R<Zval> {
    let found = object(value).and_then(|object| {
        let entry = get_name(&object.class().function_table, &string(name))?;
        // SAFETY: a function table holds only pointers to functions, which live
        // as long as the class.
        let function = unsafe { entry.ptr::<zend_function>()? };
        Some(Method { object, function })
    });
    match found {
        Some(method) => method.call(args, None),
        None => fail(format!("The value has no method \"{name}\"")),
    }
}

/// Does what the operator `@` does.
pub fn silenced<T>(f: impl FnOnce() -> R<T>) -> R<T> {
    /// What `@` does not silence.
    const FATAL: i64 = 4437;
    let reporting = |level: &[Zval]| Ok::<_, Fail>(call("error_reporting", level)?.long());
    let level = reporting(&[])?.unwrap_or(0);
    reporting(&[int(level & FATAL)])?;
    let result = f();
    let exception = take_exception();
    // A handler may have set another level.
    if reporting(&[])? == Some(level & FATAL) {
        reporting(&[int(level)])?;
    }
    match exception {
        Some(exception) => Err(throw(exception)),
        None => result,
    }
}

/// The file of a class that is written in PHP and already loaded.
pub fn class_file(name: &str) -> Option<Vec<u8>> {
    const ZEND_USER_CLASS: i8 = 2;
    // It is a `c_char`, which has no sign on some platforms.
    #[allow(clippy::unnecessary_cast)]
    let class = ClassEntry::try_find(name).filter(|class| class.type_ as i8 == ZEND_USER_CLASS)?;
    // SAFETY: the type says which part of the union is in use. A class keeps
    // the name of its file alive.
    let file = unsafe { class.info.user.filename.as_ref() }?;
    Some(AsRef::<[u8]>::as_ref(file).to_vec())
}

/// Whether a class has a static method of this lower-case name. `None` if it
/// has no such method. May load the class.
pub fn is_static_method(class: &Zval, method: &Zval) -> R<Option<bool>> {
    let Some(class) = text(class) else {
        return Ok(None);
    };
    // SAFETY: a live string, and a class lives as long as the request.
    let class = unsafe { zend_lookup_class_ex(class, ptr::null_mut(), 0).as_ref() };
    check()?;
    let entry = class.and_then(|class| get_name(&class.function_table, method));
    // SAFETY: a function table holds only pointers to functions.
    Ok(entry.and_then(|entry| unsafe {
        let function = entry.ptr::<zend_function>()?;
        Some((*function).common.fn_flags & ZEND_ACC_STATIC != 0)
    }))
}

/// Lets `serialize` take the objects of an internal class. Must run before any
/// PHP code.
pub fn allow_serialization(class: &str) {
    unsafe extern "C" {
        fn zend_lookup_class(name: *mut zend_string) -> *mut ClassEntry;
    }
    let name = string(class);
    let Some(name) = text(&name) else { return };
    // SAFETY: a live string. A class entry is not const, and no code that reads
    // the flags of this one is running yet.
    unsafe {
        let class = zend_lookup_class(name);
        if !class.is_null() {
            (*class).ce_flags &= !ZEND_ACC_NOT_SERIALIZABLE;
        }
    }
}

/// Runs PHP code that starts with `<?php`.
pub fn execute(code: &[u8]) -> R<()> {
    use ext_php_rs::php_eval::{PhpEvalError, execute};
    match execute(code) {
        Ok(()) => check(),
        Err(PhpEvalError::ExecutionFailed | PhpEvalError::CompilationFailed)
            if ExecutorGlobals::has_exception() =>
        {
            Err(Fail::Thrown)
        }
        // PHP has reported the error. The request must still end.
        // SAFETY: like `exit`. It leaves no value of this function behind.
        Err(PhpEvalError::Bailout) => unsafe { ext_php_rs::zend::bailout() },
        Err(error) => fail(error.to_string()),
    }
}

/// Takes the pending exception, unless the script is just ending with `exit`.
pub fn take_exception() -> Option<Zval> {
    let is_throwable = ExecutorGlobals::get()
        .exception()
        .is_some_and(|e| e.instance_of(ce::throwable()));
    if !is_throwable {
        return None;
    }
    let mut exception = ExecutorGlobals::take_exception()?;
    let mut out = Zval::new();
    out.set_object(&mut exception);
    Some(out)
}

pub fn throw(exception: Zval) -> Fail {
    let _ = ext_php_rs::exception::throw_object(exception);
    Fail::Thrown
}

type Owned = std::collections::HashMap<Box<[u8]>, ZBox<ZendStr>>;

thread_local! {
    /// Strings that nothing owns any more, but that PHP may still hold.
    static UNUSED: std::cell::RefCell<Vec<Owned>> = const { std::cell::RefCell::new(Vec::new()) };
}

/// Strings that outlive the request, for templates that do so too.
///
/// PHP treats them like interned strings: it neither counts references to them
/// nor frees them. So they stay until [`free_strings`], after they were dropped.
#[derive(Default)]
pub struct Strings {
    /// `None` makes ordinary strings.
    owned: Option<Owned>,
}

impl Strings {
    pub fn persistent() -> Self {
        Self {
            owned: Some(Owned::new()),
        }
    }

    /// An empty set of the same kind.
    pub fn fresh(&self) -> Self {
        match self.owned {
            Some(_) => Self::persistent(),
            None => Self::default(),
        }
    }

    pub fn get(&mut self, value: &[u8]) -> Zval {
        let Some(owned) = &mut self.owned else {
            return string(value);
        };
        let kept = owned.entry(value.into()).or_insert_with(|| {
            let mut new = ZendStr::new(value, true);
            // SAFETY: a new string that nobody else has. With the flag PHP
            // shares it without counting.
            unsafe { new.gc.u.type_info |= GC_IMMUTABLE };
            new
        });
        let mut out = std::mem::ManuallyDrop::new(Zval::new());
        out.value.str_ = ptr::from_mut(&mut **kept);
        out.u1.type_info = IS_STRING;
        std::mem::ManuallyDrop::into_inner(out)
    }
}

impl Drop for Strings {
    fn drop(&mut self) {
        let Some(owned) = self.owned.take() else {
            return;
        };
        // At the end of the thread it is too late to free them.
        let _ = UNUSED.try_with(|unused| match unused.try_borrow_mut() {
            Ok(mut unused) => unused.push(owned),
            Err(_) => std::mem::forget(owned),
        });
    }
}

/// Frees what was dropped before. Only for the start of a request, when PHP
/// holds no value of the last one.
pub fn free_strings() {
    for mut owned in UNUSED.take() {
        for string in owned.values_mut() {
            // SAFETY: nobody uses the string. Without the flag its box frees it.
            unsafe { string.gc.u.type_info &= !GC_IMMUTABLE };
        }
    }
}

/// `JsonSerializable`. Classes cannot be looked up by name at module startup.
pub fn json_serializable() -> &'static ClassEntry {
    unsafe extern "C" {
        static php_json_serializable_ce: *const ClassEntry;
    }
    // SAFETY: json is always part of PHP and starts before shared extensions.
    #[expect(clippy::expect_used, reason = "PHP cannot run without json")]
    unsafe { php_json_serializable_ce.as_ref() }.expect("the json extension is loaded")
}

/// Reads a value that only `(array) $object` shows, like `timezone` of a
/// `DateTime`. Classes without a cast of their own have none.
pub fn cast_property(value: &Zval, name: &Zval) -> R<Option<Zval>> {
    const ARRAY_CAST: i32 = 1;
    unsafe extern "C" {
        fn zend_get_properties_for(object: *mut Zval, purpose: i32) -> *mut Array;
        fn zend_array_destroy(array: *mut Array);
    }
    if object(value).is_none_or(|o| o.handlers().get_properties_for.is_none()) {
        return Ok(None);
    }
    let mut value = copy(value);
    // SAFETY: a valid object. PHP hands over a reference to the table.
    let pointer = unsafe { zend_get_properties_for(&raw mut value, ARRAY_CAST) };
    check()?;
    // SAFETY: null or a live table.
    let Some(table) = (unsafe { pointer.as_ref() }) else {
        return Ok(None);
    };
    let found = get_name(table, name).map(copy);
    // SAFETY: gives up our reference, as `zend_release_properties` does.
    unsafe {
        if !table.is_immutable() {
            (*pointer).gc.refcount -= 1;
            if (*pointer).gc.refcount == 0 {
                zend_array_destroy(pointer);
            }
        }
    }
    Ok(found)
}

/// Makes PHP forget the return types of methods. The names have spaces between
/// them.
pub fn untype(class: &str, methods: &str) {
    let Some(class) = ClassEntry::try_find(class) else {
        return;
    };
    for name in methods.split(' ') {
        let method = class.function_table.get(name.to_ascii_lowercase().as_str());
        // SAFETY: the function table holds functions, which live as long as
        // their class. Nothing else uses the flags while a request starts.
        unsafe {
            if let Some(function) = method.and_then(|m| m.ptr::<zend_function>()) {
                (*function).common.fn_flags &= !ZEND_ACC_HAS_RETURN_TYPE;
            }
        }
    }
}

unsafe extern "C" {
    fn php_output_start_default() -> zend_result;
    fn php_output_get_level() -> i32;
    fn php_output_get_length(out: *mut Zval) -> zend_result;
    fn php_output_get_contents(out: *mut Zval) -> zend_result;
    fn php_output_clean() -> zend_result;
    fn php_output_discard() -> zend_result;
}

/// How many output buffers are open.
pub fn output_level() -> i32 {
    // SAFETY: only reads the state of the request.
    unsafe { php_output_get_level() }
}

/// Moves what the innermost output buffer holds to `out`.
pub fn take_output(out: &mut Vec<u8>) {
    let mut value = Zval::new();
    // SAFETY: valid zvals. The buffer is copied before it is cleared.
    unsafe {
        php_output_get_length(&raw mut value);
        if value.long().unwrap_or(0) == 0 {
            return;
        }
        php_output_get_contents(&raw mut value);
        php_output_clean();
    }
    out.extend_from_slice(bytes(&value).unwrap_or_default());
}

/// An output buffer, as of `ob_start()`. It ends when it is dropped, with those
/// that somebody opened inside and did not close.
pub struct Buffer {
    outer: i32,
}

impl Buffer {
    pub fn start() -> Self {
        let outer = output_level();
        // SAFETY: takes no arguments.
        unsafe { php_output_start_default() };
        Self { outer }
    }

    /// What was printed. Like `ob_get_clean()`, but also gives the text of
    /// buffers that were opened inside.
    pub fn finish(self, out: &mut Vec<u8>) {
        let mut parts = Vec::new();
        while output_level() > self.outer {
            let mut part = Vec::new();
            take_output(&mut part);
            parts.push(part);
            // SAFETY: a buffer is open.
            unsafe { php_output_discard() };
        }
        parts
            .iter()
            .rev()
            .for_each(|part| out.extend_from_slice(part));
    }
}

impl Drop for Buffer {
    fn drop(&mut self) {
        while output_level() > self.outer {
            // SAFETY: a buffer is open. PHP refuses in an output callback.
            if unsafe { php_output_discard() } != 0 {
                break;
            }
        }
    }
}

/// The running fiber, or 0, and the size of the stacks of fibers.
pub fn fiber() -> (usize, usize) {
    let globals = ExecutorGlobals::get();
    // Older versions of PHP have a signed number.
    #[allow(clippy::unnecessary_cast)]
    let size = globals.fiber_stack_size as usize;
    (globals.active_fiber.addr(), size)
}

/// Text in UTF-8, which the engine works with.
pub fn to_utf8(value: Zval, charset: &Charset) -> R<Zval> {
    match charset {
        None => Ok(value),
        Some(charset) => convert(&value, string(charset), string("UTF-8")),
    }
}

pub fn from_utf8(value: Zval, charset: &Charset) -> R<Zval> {
    match charset {
        None => Ok(value),
        Some(charset) => convert(&value, string("UTF-8"), string(charset)),
    }
}

fn convert(value: &Zval, from: Zval, to: Zval) -> R<Zval> {
    // `false`, for text that is not valid, becomes an empty string.
    to_string(&call("iconv", &[from, to, to_string(value)?])?)
}

/// The file that this code was loaded from.
pub fn library_file() -> Option<std::fs::Metadata> {
    use std::os::unix::ffi::OsStrExt;

    #[repr(C)]
    struct Info {
        file: *const std::ffi::c_char,
        base: *mut std::ffi::c_void,
        symbol: *const std::ffi::c_char,
        address: *mut std::ffi::c_void,
    }
    unsafe extern "C" {
        fn dladdr(address: *const std::ffi::c_void, info: *mut Info) -> std::ffi::c_int;
    }

    let mut info = Info {
        file: std::ptr::null(),
        base: std::ptr::null_mut(),
        symbol: std::ptr::null(),
        address: std::ptr::null_mut(),
    };
    let here = library_file as *const std::ffi::c_void;
    // SAFETY: `info` has the layout of `Dl_info`, and `here` is in this library.
    // The name stays valid as long as the library is loaded.
    let file = unsafe {
        if dladdr(here, &raw mut info) == 0 || info.file.is_null() {
            return None;
        }
        std::ffi::CStr::from_ptr(info.file)
    };
    std::fs::metadata(std::ffi::OsStr::from_bytes(file.to_bytes())).ok()
}

/// Whether PHP names this as the file of the classes in `library.php`.
pub fn is_own_code(file: &[u8]) -> bool {
    file == b"embedded_php"
}

/// When this extension was built.
pub fn library_time() -> i64 {
    use std::os::unix::fs::MetadataExt;
    library_file().map_or(0, |file| file.mtime())
}

/// Differs between versions of PHP and of this extension.
pub fn library_id() -> Vec<u8> {
    use std::os::unix::fs::MetadataExt;
    use std::sync::OnceLock;

    static ID: OnceLock<String> = OnceLock::new();
    let id = ID.get_or_init(|| {
        let file = library_file().map(|file| (file.mtime(), file.size()));
        let version = env!("CARGO_PKG_VERSION");
        format!("{version}:{}:{file:?}", ext_php_rs::ffi::ZEND_MODULE_API_NO)
    });
    id.clone().into_bytes()
}
