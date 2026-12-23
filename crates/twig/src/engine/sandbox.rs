//! The sandbox: what a template that is not trusted may use.
//!
//! Three things are checked while a sandbox is on:
//!
//! - the tags, filters, functions and tests of every template, before it runs
//! - every property and method a template reads, in `Renderer::attribute`
//! - every object that may become a string, with [`Sandbox::allow_text`]. PHP
//!   converts objects in many places, so this looks at values where they enter
//!   a filter, function or operator, including the elements of arrays.

// PHP code can name the parameters.
#![allow(non_snake_case)]

use std::cell::{Cell, RefCell};
use std::collections::HashMap;
use std::rc::Rc;

use ext_php_rs::flags::ClassFlags;
use ext_php_rs::prelude::*;
use ext_php_rs::types::{ZendHashTable, Zval};
use ext_php_rs::zend::ce;
use syntax::ast::Bytes;

use crate::classes::values::{class_object, markup_text, object_value};
use crate::engine::error::{Class, Fail, R, fail_as, fail_denied, source_object};
use crate::engine::host::SANDBOX_EXTENSION;
use crate::engine::ir::Template;
use crate::engine::render::{Renderer, last_code_line};
use crate::php;

const SECURITY_ERROR: &str = "Shopware\\PHPExtension\\Twig\\Sandbox\\SecurityError";

/// In the order in which Twig checks them.
#[derive(Debug, Clone, Copy, PartialEq, Eq, PartialOrd, Ord)]
pub enum Kind {
    Tag,
    Filter,
    Function,
    Test,
}

/// A name that a template uses.
#[derive(Debug, Clone, PartialEq, Eq)]
pub struct Used {
    pub kind: Kind,
    pub name: Bytes,
    pub line: u32,
}

// The policy.

/// Class names and the members of their objects that are allowed.
type Members = Vec<(Zval, Vec<Bytes>)>;

#[php_class]
#[php(name = "Shopware\\PHPExtension\\Twig\\Sandbox\\SecurityPolicy")]
#[php(implements(
    ce = || PhpInterfaceSecurityPolicyInterface::get_metadata().ce(),
    stub = "\\Shopware\\PHPExtension\\Twig\\Sandbox\\SecurityPolicyInterface"
))]
#[php(flags = ClassFlags::Final)]
pub struct SecurityPolicy {
    tags: Vec<Bytes>,
    filters: Vec<Bytes>,
    functions: Vec<Bytes>,
    tests: Vec<Bytes>,
    methods: Members,
    properties: Members,
    strict: bool,
}

/// The key `5` of an `ArrayAccess` object and the property `"5"` are not the
/// same for a policy, and nothing else than these two types can be allowed.
fn property_name(name: &Zval) -> Option<Bytes> {
    let name = name.dereference();
    match name.long().filter(|_| name.is_long()) {
        Some(number) => Some(format!("\0int {number}").into_bytes()),
        None => php::bytes(name).map(<[u8]>::to_vec),
    }
}

fn names(list: Option<&ZendHashTable>) -> Vec<Bytes> {
    let strings = |(_, v)| php::bytes(v).map(<[u8]>::to_vec);
    list.map(|l| php::pairs(l).filter_map(strings).collect())
        .unwrap_or_default()
}

fn members(map: Option<&ZendHashTable>) -> Members {
    let entry = |(class, list): (Zval, &Zval)| {
        // A single name needs no array.
        let list = match list.array() {
            Some(list) => php::pairs(list)
                .filter_map(|(_, v)| property_name(v))
                .collect(),
            None => vec![property_name(list)?],
        };
        class.is_string().then_some((class, list))
    };
    map.map(|m| php::pairs(m).filter_map(entry).collect())
        .unwrap_or_default()
}

fn lower(mut members: Members) -> Members {
    for name in members.iter_mut().flat_map(|m| &mut m.1) {
        name.make_ascii_lowercase();
    }
    members
}

fn has_member(members: &Members, object: php::Object<'_>, name: &[u8]) -> bool {
    members
        .iter()
        .any(|(class, names)| names.iter().any(|n| n == name) && object.is_a_named(class))
}

#[derive(Clone, Copy, PartialEq, Eq)]
enum Allowed {
    Yes,
    /// Twig 4 will need it in the policy.
    Implicitly,
    No,
}

/// What a class needs to be the policy of a sandbox. A method throws one of the
/// `SecurityNotAllowed...Error` exceptions for what is not allowed.
#[allow(dead_code)]
#[php_interface]
#[php(name = "Shopware\\PHPExtension\\Twig\\Sandbox\\SecurityPolicyInterface")]
pub trait SecurityPolicyInterface {
    fn check_security(&self, tags: &Zval, filters: &Zval, functions: &Zval) -> PhpResult<()>;
    fn check_method_allowed(&self, obj: &Zval, method: &Zval) -> PhpResult<()>;
    fn check_property_allowed(&self, obj: &Zval, property: &Zval) -> PhpResult<()>;
}

impl SecurityPolicy {
    fn has_method(&self, object: php::Object<'_>, name: &[u8]) -> bool {
        if object.class_name() == "Shopware\\PHPExtension\\Twig\\Markup" {
            // The other methods only read the text.
            if !matches!(name, b"__construct" | b"withcontent") {
                return true;
            }
        }
        has_member(&self.methods, object, name)
    }

    fn check(&self, used: &Used) -> R<()> {
        let allowed = self.allows(used);
        if allowed == Allowed::Yes {
            return Ok(());
        }
        let name = syntax::show(&used.name);
        if allowed == Allowed::Implicitly {
            let (version, what) = match used.kind {
                Kind::Tag => ("3.12", "tag"),
                Kind::Test => ("3.28", "test"),
                _ => ("3.27", "function"),
            };
            return php::deprecate(&format!(
                "Since twig/twig {version}: The \"{name}\" {what} is always allowed in sandboxes, but won't be in 4.0, please enable it explicitly in your sandbox policy if needed (or enable strict mode on the security policy to opt-in to the 4.0 behavior now)."
            ));
        }
        let class = match used.kind {
            Kind::Tag => Class::NotAllowedTag,
            Kind::Filter => Class::NotAllowedFilter,
            Kind::Function => Class::NotAllowedFunction,
            Kind::Test => Class::NotAllowedTest,
        };
        let message = format!("{:?} \"{name}\" is not allowed.", used.kind);
        fail_denied(class, message, vec![name.into_owned()])
    }

    fn from_options(options: &ZendHashTable) -> Self {
        let get = |name: &str| options.get(name).and_then(Zval::array);
        Self {
            tags: names(get("tags")),
            filters: names(get("filters")),
            functions: names(get("functions")),
            tests: names(get("tests")),
            methods: lower(members(get("methods"))),
            properties: members(get("properties")),
            strict: options.get("strict").is_some_and(php::truthy),
        }
    }

    fn allows(&self, used: &Used) -> Allowed {
        let (list, implicit) = match used.kind {
            Kind::Tag => (
                &self.tags,
                matches!(used.name.as_slice(), b"extends" | b"use"),
            ),
            Kind::Filter => (&self.filters, false),
            Kind::Function => (
                &self.functions,
                matches!(used.name.as_slice(), b"parent" | b"block" | b"attribute"),
            ),
            Kind::Test => (&self.tests, true),
        };
        if list.contains(&used.name) {
            return Allowed::Yes;
        }
        match implicit && !self.strict {
            true => Allowed::Implicitly,
            false => Allowed::No,
        }
    }
}

#[php_impl]
#[php(change_method_case = "camelCase")]
impl SecurityPolicy {
    pub fn check_security(
        &self,
        tags: &Zval,
        filters: &Zval,
        functions: &Zval,
        tests: Option<&Zval>,
    ) -> PhpResult<()> {
        if tests.is_none() {
            php::deprecate(
                "Since twig/twig 3.28: Not passing the \"$tests\" argument to \"Shopware\\PHPExtension\\Twig\\Sandbox\\SecurityPolicy::checkSecurity()\" is deprecated; it will be required in 4.0.",
            )?;
        }
        let lists = [
            (Kind::Tag, Some(tags)),
            (Kind::Filter, Some(filters)),
            (Kind::Function, Some(functions)),
            (Kind::Test, tests),
        ];
        for (kind, list) in lists {
            for name in names(list.and_then(|list| list.dereference().array())) {
                let line = 0;
                self.check(&Used { kind, name, line })?;
            }
        }
        Ok(())
    }

    pub fn check_method_allowed(&self, obj: &Zval, method: &Zval) -> PhpResult<()> {
        let name = php::to_bytes(method)?.to_ascii_lowercase();
        match php::object(obj) {
            Some(object) if !self.has_method(object, &name) => {
                Ok(denied_method(object, &php::string(name))?)
            }
            _ => Ok(()),
        }
    }

    pub fn check_property_allowed(&self, obj: &Zval, property: &Zval) -> PhpResult<()> {
        let name = property_name(property);
        let is_allowed = |o| name.is_some_and(|name| has_member(&self.properties, o, &name));
        match php::object(obj) {
            Some(object) if !is_allowed(object) => Ok(denied_property(object, property)?),
            _ => Ok(()),
        }
    }

    pub fn __construct(
        allowedTags: Option<&ZendHashTable>,
        allowedFilters: Option<&ZendHashTable>,
        allowedMethods: Option<&ZendHashTable>,
        allowedProperties: Option<&ZendHashTable>,
        allowedFunctions: Option<&ZendHashTable>,
        allowedTests: Option<&ZendHashTable>,
    ) -> Self {
        Self {
            tags: names(allowedTags),
            filters: names(allowedFilters),
            functions: names(allowedFunctions),
            tests: names(allowedTests),
            methods: lower(members(allowedMethods)),
            properties: members(allowedProperties),
            strict: false,
        }
    }

    pub fn set_allowed_tags(&mut self, tags: &ZendHashTable) {
        self.tags = names(Some(tags));
    }

    pub fn set_allowed_filters(&mut self, filters: &ZendHashTable) {
        self.filters = names(Some(filters));
    }

    pub fn set_allowed_methods(&mut self, methods: &ZendHashTable) {
        self.methods = lower(members(Some(methods)));
    }

    pub fn set_allowed_properties(&mut self, properties: &ZendHashTable) {
        self.properties = members(Some(properties));
    }

    pub fn set_allowed_functions(&mut self, functions: &ZendHashTable) {
        self.functions = names(Some(functions));
    }

    pub fn set_allowed_tests(&mut self, tests: &ZendHashTable) {
        self.tests = names(Some(tests));
    }

    pub fn set_strict(&mut self, strict: bool) {
        self.strict = strict;
    }

    pub fn is_strict(&self) -> bool {
        self.strict
    }
}

/// A `SandboxExtension` as the holder of its policy, and what it shares with
/// the environment. `None` for other values.
pub fn of_extension(value: &Zval) -> Option<(Zval, Depth)> {
    let extension = php::object(value)?;
    if !extension.is_a_named(&php::string(SANDBOX_EXTENSION)) {
        return None;
    }
    let state = php::own_property(extension, "state");
    let depth = class_object::<State>(&state)?.try_borrow().ok()?.0.clone();
    Some((php::copy(value), depth))
}

/// The state of an environment as an object for a `SandboxExtension`.
pub fn state_object(depth: Depth) -> R<Zval> {
    object_value(State(depth))
}

/// The policy at the start of a render. A `SandboxExtension` can change it.
pub fn policy(holder: &Zval) -> Zval {
    match of_extension(holder).and_then(|_| php::object(holder)) {
        Some(extension) => php::own_property(extension, "policy"),
        None => php::copy(holder),
    }
}

fn is_policy(value: &Zval) -> bool {
    const INTERFACE: &str = "Shopware\\PHPExtension\\Twig\\Sandbox\\SecurityPolicyInterface";
    php::object(value).is_some_and(|o| o.is_a_named(&php::string(INTERFACE)))
}

/// What the `sandbox` option turns on.
pub fn from_option(option: &Zval) -> R<(Zval, Depth)> {
    if is_policy(option) {
        return Ok((php::copy(option), Depth::new(true)));
    }
    if let Some(found) = of_extension(option) {
        return Ok(found);
    }
    if let Some(options) = option.array() {
        let depth = Depth::new(options.get("sandboxed").is_none_or(php::truthy));
        return Ok(match options.get("policy").map(Zval::dereference) {
            Some(policy) if is_policy(policy) => (php::copy(policy), depth),
            // Anything else would be a policy that is silently ignored.
            Some(_) => return invalid_option(),
            None => (object_value(SecurityPolicy::from_options(options))?, depth),
        });
    }
    invalid_option()
}

fn invalid_option<T>() -> R<T> {
    fail_as(
        Class::Runtime,
        "The \"sandbox\" option must be a SecurityPolicy, a SandboxExtension, or an array.",
    )
}

// The state of an environment.

/// Whether an environment is in its sandbox. All renders of the environment
/// share it, so a template that a PHP function renders from within a sandbox is
/// sandboxed as well.
#[derive(Clone, Default)]
pub struct Depth(Rc<Sections>);

#[derive(Default)]
struct Sections {
    /// How many sandboxed sections are open.
    open: Cell<u32>,
    /// `SandboxExtension::enableSandbox`
    is_enabled: Cell<bool>,
    always: bool,
    /// The deprecated `SourcePolicyInterface`, or `null`.
    source_policy: Zval,
}

impl Depth {
    /// Whether the whole environment is sandboxed.
    pub fn is_always(&self) -> bool {
        self.0.always
    }

    pub fn new(always: bool) -> Self {
        Self(Rc::new(Sections {
            always,
            ..Sections::default()
        }))
    }

    pub fn is_on(&self) -> bool {
        self.0.always || self.0.is_enabled.get() || self.0.open.get() > 0
    }

    pub fn enter(&self) -> Section {
        self.0.open.set(self.0.open.get() + 1);
        Section(self.clone())
    }
}

/// What a `SandboxExtension` shares with its environment.
#[php_class]
#[php(name = "Shopware\\PHPExtension\\Twig\\Internal\\SandboxState")]
#[php(flags = ClassFlags::Final)]
pub struct State(Depth);

#[php_impl]
impl State {
    pub fn __construct(always: bool, source_policy: &Zval) -> Self {
        Self(Depth(Rc::new(Sections {
            always,
            source_policy: php::copy(source_policy),
            ..Sections::default()
        })))
    }

    pub fn enable(&self, on: bool) {
        self.0.0.is_enabled.set(on);
    }

    /// Opens or closes a section of a template that was compiled to PHP.
    pub fn open(&self, open: bool) {
        let count = &self.0.0.open;
        count.set(match open {
            true => count.get() + 1,
            false => count.get().saturating_sub(1),
        });
    }

    pub fn is_on(&self) -> bool {
        self.0.is_on()
    }

    /// Checks a value that may become a string.
    pub fn allow_text(&self, policy: &Zval, value: &Zval) -> PhpResult<Zval> {
        let sandbox = Sandbox::new(php::copy(policy), self.0.clone());
        // The extension has looked at the source already.
        sandbox.by_source.set(true);
        Ok(sandbox.allow_text(php::copy(value))?)
    }
}

/// An open section. Closes when it is dropped, also after an error.
pub struct Section(Depth);

impl Drop for Section {
    fn drop(&mut self) {
        let open = &self.0.0.open;
        open.set(open.get().saturating_sub(1));
    }
}

#[derive(Default)]
pub struct Sandbox {
    /// `null` if the environment has no policy.
    pub policy: Zval,
    pub depth: Depth,
    /// The running template is sandboxed because of its source.
    pub by_source: Cell<bool>,
    /// Templates that passed. Holds them, so that an address is not used twice.
    checked: HashMap<*const Template, Rc<Template>>,
    /// What a policy that is written in PHP threw last for a property and for a
    /// method. It is only thrown again if the template cannot go on.
    denied: RefCell<[Option<Zval>; 2]>,
}

impl Sandbox {
    pub fn new(policy: Zval, depth: Depth) -> Self {
        Self {
            policy,
            depth,
            by_source: Cell::new(false),
            checked: HashMap::new(),
            denied: RefCell::default(),
        }
    }

    pub fn is_on(&self) -> bool {
        self.by_source.get() || self.depth.is_on()
    }

    pub fn has_source_policy(&self) -> bool {
        !self.depth.0.source_policy.is_null()
    }

    pub fn is_source_sandboxed(&self, template: &Template) -> R<bool> {
        if self.depth.is_on() {
            return Ok(true);
        }
        let Some(policy) = php::object(&self.depth.0.source_policy) else {
            return Ok(false);
        };
        let source = source_object(&template.source, &template.name, &template.path)?;
        let answer = php::call_method(policy, "enablesandbox", &[source])?;
        Ok(answer.is_some_and(|answer| php::truthy(&answer)))
    }

    pub fn has_policy(&self) -> bool {
        !self.policy.is_null()
    }

    fn policy<T>(&self, read: impl FnOnce(&SecurityPolicy) -> T) -> R<T> {
        match class_object::<SecurityPolicy>(&self.policy).map(|p| p.try_borrow()) {
            Some(Ok(policy)) => Ok(read(&policy)),
            _ => fail_as(Class::Security, "Sandbox has no security policy."),
        }
    }

    /// Asks a policy that is written in PHP. `None` for the built-in one.
    fn ask(
        &self,
        method: &str,
        object: php::Object<'_>,
        name: Zval,
        slot: usize,
    ) -> R<Option<bool>> {
        if class_object::<SecurityPolicy>(&self.policy).is_some() {
            return Ok(None);
        }
        let Some(policy) = php::object(&self.policy) else {
            return Ok(None);
        };
        match php::call_method(policy, method, &[object.value(), name]) {
            Ok(_) => Ok(Some(true)),
            Err(Fail::Thrown) => {
                let Some(exception) = php::take_exception() else {
                    return Err(Fail::Thrown);
                };
                let class = php::string(SECURITY_ERROR);
                if !php::object(&exception).is_some_and(|e| e.is_a_named(&class)) {
                    return Err(php::throw(exception));
                }
                self.denied.borrow_mut()[slot] = Some(exception);
                Ok(Some(false))
            }
            Err(error) => Err(error),
        }
    }

    pub fn allows_property(&self, object: php::Object<'_>, name: &Zval) -> R<bool> {
        if let Some(answer) = self.ask("checkpropertyallowed", object, php::copy(name), 0)? {
            return Ok(answer);
        }
        let name = property_name(name);
        self.policy(|p| name.is_some_and(|name| has_member(&p.properties, object, &name)))
    }

    /// `name` must be in lower case.
    pub fn allows_method(&self, object: php::Object<'_>, name: &[u8]) -> R<bool> {
        if let Some(answer) = self.ask("checkmethodallowed", object, php::string(name), 1)? {
            return Ok(answer);
        }
        self.policy(|p| p.has_method(object, name))
    }

    pub fn denied_property<T>(&self, object: php::Object<'_>, name: &Zval) -> R<T> {
        let thrown = self.denied.borrow_mut()[0].take();
        match thrown {
            Some(exception) => Err(php::throw(exception)),
            None => denied_property(object, name),
        }
    }

    pub fn denied_method<T>(&self, object: php::Object<'_>, name: &Zval) -> R<T> {
        let thrown = self.denied.borrow_mut()[1].take();
        match thrown {
            Some(exception) => Err(php::throw(exception)),
            None => denied_method(object, name),
        }
    }

    /// Checks the names that a template uses. Gives the line of an error.
    /// `end` is the line for an exception that says nothing about a name.
    fn check_names(&self, used: &[Used], end: impl FnOnce() -> u32) -> Result<(), (Fail, u32)> {
        if let Some(policy) = class_object::<SecurityPolicy>(&self.policy) {
            let Ok(policy) = policy.try_borrow() else {
                return Err((Fail::syntax("The policy is in use.".to_owned()), 1));
            };
            return used
                .iter()
                .try_for_each(|used| policy.check(used).map_err(|error| (error, used.line)));
        }
        let Some(policy) = php::object(&self.policy) else {
            let error = fail_as::<()>(Class::Security, "Sandbox has no security policy.");
            return error.map_err(|error| (error, 1));
        };
        let kinds = [
            (Kind::Tag, "gettagname"),
            (Kind::Filter, "getfiltername"),
            (Kind::Function, "getfunctionname"),
            (Kind::Test, "gettestname"),
        ];
        let mut lists = Vec::from(kinds.map(|(kind, _)| {
            let names = used.iter().filter(|used| used.kind == kind);
            php::list(names.map(|used| php::string(&used.name)))
        }));
        let checked = takes_tests(policy).and_then(|takes_tests| {
            if !takes_tests {
                lists.pop();
            }
            php::call_method(policy, "checksecurity", &lists)
        });
        let Err(error) = checked else {
            return Ok(());
        };
        let Some(exception) = php::take_exception() else {
            return Err((error, 1));
        };
        let is_ours = php::object(&exception)
            .is_some_and(|e| e.is_a_named(&php::string(Class::Security.name())));
        let mut line = if is_ours { 1 } else { end() };
        for (kind, getter) in kinds {
            let name = php::object(&exception)
                .and_then(|e| php::call_method(e, getter, &[]).ok().flatten());
            if let Some(name) = name {
                let is_it =
                    |u: &&Used| u.kind == kind && php::bytes(&name) == Some(u.name.as_slice());
                line = used.iter().find(is_it).map_or(line, |used| used.line);
            }
        }
        Err((php::throw(exception), line))
    }
}

/// Whether `checkSecurity` of the policy has the newer parameter for tests.
fn takes_tests(policy: php::Object<'_>) -> R<bool> {
    let args = [policy.value(), php::string("checkSecurity")];
    let method = php::new_object("ReflectionMethod", &args)?;
    let count = crate::engine::filters::method(&method, "getnumberofparameters", &[])?;
    if count.long().is_some_and(|count| count >= 4) {
        return Ok(true);
    }
    php::deprecate(&format!(
        "Since twig/twig 3.28: The \"{}::checkSecurity()\" method will take a 4th \"array $tests\" argument in 4.0; not declaring it is deprecated.",
        policy.class_name()
    ))?;
    Ok(false)
}

fn denied_property<T>(object: php::Object<'_>, name: &Zval) -> R<T> {
    denied_member(Class::NotAllowedProperty, "property", object, name)
}

fn denied_method<T>(object: php::Object<'_>, name: &Zval) -> R<T> {
    denied_member(Class::NotAllowedMethod, "method", object, name)
}

fn denied_member<T>(class: Class, what: &str, object: php::Object<'_>, name: &Zval) -> R<T> {
    let (name, owner) = (crate::engine::render::show(name), object.class_name());
    let message = format!("Calling \"{name}\" {what} on a \"{owner}\" object is not allowed.");
    fail_denied(class, message, vec![owner.to_owned(), name])
}

/// What was seen while looking for objects that become strings.
#[derive(Default)]
struct Seen {
    /// The iterators and what replaces them. Keeps the objects, so that an
    /// address is not used twice.
    iterators: HashMap<usize, (Zval, Option<Zval>)>,
    /// The arrays around the current value, which may contain themselves.
    arrays: Vec<*const php::Array>,
}

impl Renderer<'_> {
    pub fn is_sandboxed(&self) -> bool {
        self.sandbox.is_on()
    }

    /// Fails if the sandbox is on and does not allow a name of the template.
    pub fn check_template(&mut self, template: &Rc<Template>) -> R<()> {
        if !self.is_sandboxed() || self.sandbox.checked.contains_key(&Rc::as_ptr(template)) {
            return Ok(());
        }
        let checked = self
            .sandbox
            .check_names(&template.used, || last_code_line(template));
        checked.map_err(|(error, line)| error.at(template, line))?;
        self.sandbox
            .checked
            .insert(Rc::as_ptr(template), template.clone());
        Ok(())
    }

    /// The tag `use` is checked even if nothing else of the template runs.
    pub fn check_use(&self, template: &Rc<Template>) -> R<()> {
        if !self.is_sandboxed() || template.uses.is_empty() {
            return Ok(());
        }
        let is_use = |used: &&Used| used.kind == Kind::Tag && used.name == b"use";
        let used: Vec<_> = template.used.iter().filter(is_use).cloned().collect();
        let checked = self.sandbox.check_names(&used, || last_code_line(template));
        checked.map_err(|(error, line)| error.at(template, line))
    }

    pub fn allow_text(&self, value: Zval) -> R<Zval> {
        self.sandbox.allow_text(value)
    }

    pub fn allow_texts(&self, values: &mut [Zval]) -> R<()> {
        self.sandbox.allow_texts(values)
    }
}

impl Sandbox {
    /// Checks a value that may become a string. An iterator that can only be
    /// read once is replaced by what it gave.
    pub fn allow_text(&self, value: Zval) -> R<Zval> {
        if !self.is_on() || !(value.is_array() || value.is_object()) {
            return Ok(value);
        }
        Ok(self
            .replaced(&value, &mut Seen::default())?
            .unwrap_or(value))
    }

    pub fn allow_texts(&self, values: &mut [Zval]) -> R<()> {
        if self.is_on() {
            for value in values {
                *value = self.allow_text(std::mem::take(value))?;
            }
        }
        Ok(())
    }

    /// Checks a value. `None` means that it stays as it is.
    fn replaced(&self, value: &Zval, seen: &mut Seen) -> R<Option<Zval>> {
        let value = value.dereference();
        if let Some(array) = value.array() {
            let address: *const php::Array = array;
            if seen.arrays.contains(&address) {
                return Ok(None);
            }
            seen.arrays.push(address);
            let mut changed = Vec::new();
            for (key, item) in php::pairs(array) {
                if let Some(item) = self.replaced(item, seen)? {
                    changed.push((key, item));
                }
            }
            seen.arrays.pop();
            if changed.is_empty() {
                return Ok(None);
            }
            let mut out = value.shallow_clone();
            if let Some(out) = php::array_mut(&mut out) {
                for (key, item) in changed {
                    php::set(out, &key, item)?;
                }
            }
            return Ok(Some(out));
        }
        let Some(object) = php::object(value) else {
            return Ok(None);
        };
        if markup_text(value).is_some() {
            return Ok(None);
        }
        let is_stringable = object.is_a(ce::stringable());
        if is_stringable && !self.allows_method(object, b"__tostring")? {
            return self.denied_method(object, &php::string("__tostring"));
        }
        if !object.is_traversable() {
            return Ok(None);
        }
        if let Some((_, replaced)) = seen.iterators.get(&object.id()) {
            return Ok(replaced.as_ref().map(php::copy));
        }
        seen.iterators
            .insert(object.id(), (value.shallow_clone(), None));
        let (mut keys, mut values) = (Vec::new(), Vec::new());
        php::each(value, |key, item| {
            let item = self.replaced(&item, seen)?.unwrap_or(item);
            keys.push(key);
            values.push(item);
            Ok(true)
        })?;
        // `getIterator` starts anew each time, so the object can stay. It must
        // stay if it is used as a string.
        if is_stringable || object.is_a(ce::aggregate()) {
            return Ok(None);
        }
        let replay = object_value(Replay {
            keys,
            values,
            at: 0,
        })?;
        seen.iterators.insert(
            object.id(),
            (value.shallow_clone(), Some(php::copy(&replay))),
        );
        Ok(Some(replay))
    }
}

/// The items of an iterator that was read to check them.
#[php_class]
#[php(name = "Shopware\\PHPExtension\\Twig\\Sandbox\\Replay")]
#[php(flags = ClassFlags::Final)]
#[php(implements(ce = ce::iterator, stub = "\\Iterator"))]
#[php(no_constructor)]
#[derive(Default)]
pub struct Replay {
    keys: Vec<Zval>,
    values: Vec<Zval>,
    at: usize,
}

#[php_impl]
impl Replay {
    pub fn current(&self) -> Zval {
        self.values.get(self.at).map(php::copy).unwrap_or_default()
    }

    pub fn key(&self) -> Zval {
        self.keys.get(self.at).map(php::copy).unwrap_or_default()
    }

    pub fn next(&mut self) {
        self.at += 1;
    }

    pub fn rewind(&mut self) {
        self.at = 0;
    }

    pub fn valid(&self) -> bool {
        self.at < self.keys.len()
    }
}
