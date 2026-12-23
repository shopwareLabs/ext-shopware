//! The functions and tests of Twig.

use ext_php_rs::types::Zval;
use ext_php_rs::zend::ce;

use crate::classes::{environment, values};
use crate::engine::builtins::{Function, Test};
use crate::engine::error::{R, fail};
use crate::engine::filters::{Values, is_empty, is_iterable, list_of, split_chars, to_array};
use crate::engine::ir::{Args, Expr};
use crate::engine::render::{Access, Call, Frame, Missing, Renderer, show};
use crate::php;

const OPERATIONS: &str = "Shopware\\PHPExtension\\Twig\\Internal\\Operations";

impl Renderer<'_> {
    pub fn function(&mut self, frame: &mut Frame, function: Function, args: &Args) -> R<Zval> {
        if function == Function::Parent {
            return self.parent_block_text(frame);
        }
        let has_spread = !args.spread.is_empty();
        let args = self.values(frame, args)?;
        if args.1 > 0 && matches!(function, Function::Max | Function::Min) {
            let name = if function == Function::Max {
                "max"
            } else {
                "min"
            };
            let why = match args.1 == args.0.len() {
                true => "expects at least 1 argument, 0 given",
                false => "does not accept unknown named parameters",
            };
            return Err(values::exception(
                "ArgumentCountError",
                &format!("{name}() {why}"),
            ));
        }
        let mut is_sandboxed = false;
        if function == Function::Include
            && let Some(sandboxed) = args.get(4)
        {
            is_sandboxed = php::truthy(sandboxed);
            let advice = match is_sandboxed {
                true => {
                    "use the \"render_sandboxed\" function to render untrusted templates instead"
                }
                false => "remove the argument as \"false\" has no effect",
            };
            php::deprecate(&format!(
                "Since twig/twig 3.29: The \"sandboxed\" argument of the \"include\" function is deprecated, {advice}."
            ))?;
        }
        // The arguments are not in the sandbox yet. Without a policy there is
        // nothing to turn on.
        let is_sandboxed = is_sandboxed && self.sandbox.has_policy();
        let _section = is_sandboxed.then(|| self.sandbox.depth.enter());
        Ok(match function {
            Function::Block | Function::SwBlock => {
                let hierarchy = function == Function::SwBlock;
                php::string(self.find_block_text(frame, &args, hierarchy)?)
            }
            Function::Include | Function::IncludeOnly | Function::SwInclude => {
                let template = args.required(0, "template")?;
                let hierarchy = function == Function::SwInclude;
                let is_only = function == Function::IncludeOnly;
                let ignore_missing = args.is_true(if is_only { 2 } else { 3 });
                let vars = args.get(1).map(php::copy);
                let vars = vars.unwrap_or_else(|| php::list([]));
                let with_context = !is_only && args.get(2).is_none_or(php::truthy);
                if is_only && !vars.is_array() {
                    return Err(values::type_error(&format!(
                        "Shopware\\PHPExtension\\Twig\\Extension\\CoreExtension::includeOnly(): Argument #3 ($variables) must be of type array, {} given",
                        php::given(&vars)
                    )));
                }
                // Lets PHP complain if the variables are no array.
                let context = match with_context {
                    true => php::call("array_merge", &[frame.context.shallow_clone(), vars])?,
                    false if vars.is_array() => vars,
                    false => php::call("array_merge", &[vars])?,
                };
                let Some(template) = self.resolve_any(template, hierarchy, ignore_missing)? else {
                    return Ok(php::string(""));
                };
                let text = self.template_text(&template, context)?;
                self.captured_text(text)?
            }
            Function::Source => {
                let class = environment::loader_class(self.env)?;
                let what = format!("{class}::getSourceContext(): Argument #1 ($name)");
                let name = php::text_parameter(args.required(0, "name")?, &what)?;
                let name = php::to_bytes(&name)?;
                match environment::source(self.env, &name) {
                    Err(e) if args.is_true(1) && e.is_missing_template() => php::string(""),
                    source => source?,
                }
            }
            Function::Constant => constant(&args)?,
            Function::VersionCompare => {
                let mut given = vec![
                    php::copy(args.required(0, "version1")?),
                    php::copy(args.required(1, "version2")?),
                ];
                given.extend(args.get(2).map(php::copy));
                php::call("version_compare", &given)?
            }
            Function::Cycle => cycle(args.required(0, "values")?, args.required(1, "position")?)?,
            Function::Date => self.date(&args.or_null(0), args.get(1))?,
            Function::Enum => {
                let what = "Shopware\\PHPExtension\\Twig\\Extension\\CoreExtension::enum(): Argument #1 ($enum)";
                let name = &php::text_parameter(args.required(0, "enum")?, what)?;
                if !enum_exists(name)? {
                    return fail(format!("\"{}\" is not an enum", show(name)));
                }
                match enum_cases(name)?.array().and_then(|c| c.get(0i64)) {
                    Some(first) => php::copy(first),
                    None => return fail(format!("\"{}\" is an empty enum", show(name))),
                }
            }
            Function::EnumCases => {
                let what = "Shopware\\PHPExtension\\Twig\\Extension\\CoreExtension::enumCases(): Argument #1 ($enum)";
                let name = &php::text_parameter(args.required(0, "enum")?, what)?;
                if !enum_exists(name)? {
                    return fail(format!("Enum \"{}\" does not exist", show(name)));
                }
                enum_cases(name)?
            }
            Function::Max | Function::Min => {
                let name = if function == Function::Max {
                    "max"
                } else {
                    "min"
                };
                let values = args.into_all();
                match values.len() {
                    2 if !has_spread => php::call_static(OPERATIONS, name, &values)?,
                    _ => php::call(name, &values)?,
                }
            }
            Function::Random => {
                let mut args = args;
                match args.0.first_mut() {
                    Some(Some(value)) if value.is_string() && self.charset.is_some() => {
                        *value = php::to_utf8(std::mem::take(value), &self.charset)?;
                        php::from_utf8(random(&args)?, &self.charset)?
                    }
                    _ => random(&args)?,
                }
            }
            Function::Range => {
                let mut call = vec![
                    php::copy(args.required(0, "low")?),
                    php::copy(args.required(1, "high")?),
                ];
                call.extend(args.get(2).map(php::copy));
                match range(&call) {
                    Some(list) => list,
                    None => php::call("range", &call)?,
                }
            }
            Function::Parent | Function::Attribute => return fail("Unexpected function"),
        })
    }

    fn find_block_text(&mut self, frame: &mut Frame, args: &Values, hierarchy: bool) -> R<Vec<u8>> {
        Ok(self.capture(|r| r.show_block(frame, args, hierarchy))?.0)
    }

    fn show_block(&mut self, frame: &mut Frame, args: &Values, hierarchy: bool) -> R<()> {
        let name = block_name(args)?;
        let template = match args.get(1).filter(|t| !t.is_null()) {
            None => None,
            Some(template) => self.resolve_any(template, hierarchy, false)?,
        };
        match template {
            None => self.block(frame, &name),
            Some(template) => {
                if !template.by_php.is_null() {
                    return self.block_by_php(frame, &template, &name);
                }
                let mut other = self.block_of(&template, frame)?;
                self.block(&mut other, &name)
            }
        }
    }

    /// Prints a block without putting its text together first. `false` if the
    /// expression is something else.
    pub fn print_block(&mut self, frame: &mut Frame, value: &Expr) -> R<bool> {
        match value {
            Expr::Function(Function::Parent, _) => {
                self.parent_block(frame)?;
            }
            Expr::Function(function @ (Function::Block | Function::SwBlock), args) => {
                let args = self.values(frame, args)?;
                self.show_block(frame, &args, *function == Function::SwBlock)?;
            }
            _ => return Ok(false),
        }
        Ok(true)
    }

    /// The function `attribute`. `None` stands for a missing attribute.
    pub fn attribute_function(
        &mut self,
        frame: &mut Frame,
        args: &Args,
        mode: Missing,
    ) -> R<Option<Zval>> {
        // The object itself does not become a string, unlike the rest.
        let mut args = self.raw_values(frame, args)?;
        self.allow_rest(&mut args, 1)?;
        let value = args.required(0, "variable")?;
        let key = args.required(1, "attribute")?;
        let (mut positional, mut named) = (Vec::new(), None);
        if let Some(given) = args.get(2).and_then(Zval::array) {
            for (name, value) in php::pairs(given) {
                if name.is_string() {
                    let named = named.get_or_insert_with(php::Array::new);
                    php::set_name(named, &name, php::copy(value));
                } else {
                    positional.push(php::copy(value));
                }
            }
        }
        let call = Call {
            args: &positional,
            named: named.as_deref(),
        };
        self.attribute(value, key, None, call, Access::Any, mode)
    }

    /// `function(...) is defined`
    pub fn function_defined(
        &mut self,
        frame: &mut Frame,
        function: Function,
        args: &Args,
    ) -> R<bool> {
        match function {
            Function::Block | Function::SwBlock => {
                let args = self.values(frame, args)?;
                let name = block_name(&args)?;
                match args.get(1).filter(|t| !t.is_null()) {
                    None => self.has_block(frame, &name),
                    Some(template) => {
                        let hierarchy = function == Function::SwBlock;
                        let Some(template) = self.resolve_any(template, hierarchy, false)? else {
                            return Ok(false);
                        };
                        if !template.by_php.is_null() {
                            return self.has_block_by_php(frame, &template, &name);
                        }
                        let mut other = self.block_of(&template, frame)?;
                        self.has_block(&mut other, &name)
                    }
                }
            }
            Function::Constant => {
                let args = self.values(frame, args)?;
                match constant_name(&args)? {
                    Some(name) => is_constant(&name),
                    None => Ok(true),
                }
            }
            _ => Ok(true),
        }
    }

    pub fn test(&mut self, frame: &mut Frame, test: Test, value: &Expr, args: &Args) -> R<bool> {
        let mut value = self.eval(frame, value)?;
        if test == Test::Empty {
            value = self.allow_text(value)?;
        }
        let args = match test {
            Test::Constant => self.values(frame, args)?,
            _ => self.raw_values(frame, args)?,
        };
        let remainder = |by: &Zval| -> R<bool> {
            let rest = php::arith(php::Arith::Mod, &value, by)?;
            Ok(rest.long() == Some(0))
        };
        let is_bool = value.is_true() || value.is_false();
        Ok(match test {
            Test::Empty => is_empty(&value)?,
            Test::Even => remainder(&php::int(2))?,
            Test::Odd => !remainder(&php::int(2))?,
            Test::DivisibleBy => remainder(args.required(0, "by")?)?,
            Test::Null | Test::None => value.is_null(),
            Test::True => value.is_true(),
            Test::False => value.is_false(),
            Test::Array => value.is_array(),
            Test::Bool | Test::Boolean => is_bool,
            Test::Callable => php::is_callable(&value),
            Test::Float => value.is_double(),
            Test::Int | Test::Integer => value.is_long(),
            Test::Object => value.is_object(),
            Test::Scalar => is_bool || value.is_long() || value.is_double() || value.is_string(),
            Test::String => value.is_string(),
            Test::SameAs => php::identical(&value, args.required(0, "other")?),
            Test::Iterable => is_iterable(&value),
            Test::Sequence => match value.array() {
                Some(array) => php::is_list(array),
                None => {
                    is_iterable(&value) && {
                        let array = to_array(&value)?;
                        array.array().is_some_and(php::is_list)
                    }
                }
            },
            Test::Mapping => match value.array() {
                Some(array) => !php::is_list(array),
                None if is_iterable(&value) => {
                    let array = to_array(&value)?;
                    !array.array().is_some_and(php::is_list)
                }
                None => value.is_object(),
            },
            Test::Constant => php::identical(&value, &constant(&args)?),
            Test::Defined => return fail("Unexpected test"),
        })
    }
}

/// The name of a block, which PHP uses as the key of an array.
fn block_name(args: &Values) -> R<Vec<u8>> {
    let name = args.required(0, "name")?;
    if name.is_double() || name.is_array() || name.is_object() {
        // PHP may have a warning or an error for it.
        php::call_static(OPERATIONS, "key", &[php::copy(name)])?;
    }
    php::to_bytes(name)
}

/// The full name of a constant. `None` asks for the class of the object.
fn constant_name(args: &Values) -> R<Option<Zval>> {
    let name = args.required(0, "constant")?;
    let Some(object) = args.get(1).filter(|o| !o.is_null()) else {
        return Ok(Some(php::copy(name)));
    };
    let Some(class) = php::object(object).map(php::Object::class_name) else {
        let what = if php::NAMES_VALUES {
            ""
        } else {
            "value of type "
        };
        return Err(values::type_error(&format!(
            "Cannot use \"::class\" on {what}{}",
            php::given(object)
        )));
    };
    if php::bytes(name) == Some(&b"class"[..]) {
        return Ok(None);
    }
    let name = php::to_bytes(name)?;
    Ok(Some(php::string([class.as_bytes(), b"::", &name].concat())))
}

fn is_constant(name: &Zval) -> R<bool> {
    Ok(php::truthy(&php::call("defined", &[php::copy(name)])?))
}

fn constant(args: &Values) -> R<Zval> {
    let check_only = args.is_true(2);
    let Some(name) = constant_name(args)? else {
        let class = php::object(&args.or_null(1)).map(|o| php::string(o.class_name()));
        return Ok(match check_only {
            true => php::bool(true),
            false => class.unwrap_or_default(),
        });
    };
    let exists = is_constant(&name)?;
    if check_only {
        return Ok(php::bool(exists));
    }
    if exists {
        return php::call("constant", &[name]);
    }
    let name = show(&php::to_string(&name)?);
    if name.to_ascii_lowercase().ends_with("::class") {
        return fail(format!(
            "You cannot use the Twig function \"constant\" to access \"{name}\". You could provide an object and call constant(\"class\", $object) or use the class name directly as a string."
        ));
    }
    fail(format!("Constant \"{name}\" is undefined"))
}

fn enum_exists(name: &Zval) -> R<bool> {
    let name = php::to_string(name)?;
    Ok(php::truthy(&php::call("enum_exists", &[name])?))
}

fn enum_cases(name: &Zval) -> R<Zval> {
    let cases = php::list([php::to_string(name)?, php::string("cases")]);
    php::call_value(&cases, &[], None)
}

/// Checks a name that is written in the template.
pub fn check_enum(name: &Zval, needs_case: bool) -> R<()> {
    let function = if needs_case { "enum" } else { "enum_cases" };
    let wrong = |what: &str| {
        fail(format!(
            "The first argument of the \"{function}\" function must be {what}"
        ))
    };
    if !name.is_string() {
        return wrong("a string");
    }
    if !enum_exists(name)? {
        return wrong(&format!("the name of an enum, \"{}\" given", show(name)));
    }
    if needs_case && enum_cases(name)?.array().is_none_or(|c| c.is_empty()) {
        return wrong(&format!("a non-empty enum, \"{}\" given", show(name)));
    }
    Ok(())
}

fn cycle(values: &Zval, position: &Zval) -> R<Zval> {
    let is_access = php::object(values).is_some_and(|o| o.is_a(ce::arrayaccess()));
    if !values.is_array() && !is_access {
        return fail(
            "The \"cycle\" function expects an array or \"ArrayAccess\" as first argument",
        );
    }
    let mut values = php::copy(values);
    if is_access && !php::object(&values).is_some_and(|o| o.is_a(ce::countable())) {
        php::deprecate(
            "Since twig/twig 3.12: Passing a non-countable sequence of values to \"Shopware\\PHPExtension\\Twig\\Extension\\CoreExtension::cycle()\" is deprecated.",
        )?;
        values = list_of(&values)?;
    }
    let count = php::call("count", &[php::copy(&values)])?;
    if !php::truthy(&count) {
        return fail("The \"cycle\" function expects a non-empty sequence");
    }
    let position = php::arith(php::Arith::Mod, position, &count)?;
    if let Some(object) = php::object(&values) {
        return Ok(php::call_method(object, "offsetget", &[position])?.unwrap_or_default());
    }
    match values.array().and_then(|v| php::get(v, &position)) {
        Some(found) => Ok(php::copy(found)),
        // PHP warns about it.
        None => php::call_static(OPERATIONS, "item", &[values, position]),
    }
}

/// The common case of a short integer range.
fn range(args: &[Zval]) -> Option<Zval> {
    let [low, high] = args else { return None };
    let (low, high) = (low.long()?, high.long()?);
    if low.abs_diff(high) > 1_000_000 {
        return None;
    }
    Some(if low <= high {
        php::list((low..=high).map(php::int))
    } else {
        php::list((high..=low).rev().map(php::int))
    })
}

fn random(args: &Values) -> R<Zval> {
    let int = |value: &Zval| match value.long() {
        Some(value) => Ok(value),
        None => php::cast_int(php::to_float(value)),
    };
    let between = |low: i64, high: i64| php::call("mt_rand", &[php::int(low), php::int(high)]);
    let max = args.get(1).filter(|m| !m.is_null());
    let value = args.or_null(0);
    if value.is_null() {
        return match max {
            None => php::call("mt_rand", &[]),
            Some(max) => between(0, int(max)?),
        };
    }
    if value.is_long() || value.is_double() {
        return match max {
            None if php::to_float(&value) < 0.0 => between(int(&value)?, 0),
            None => between(0, int(&value)?),
            Some(max) => between(int(&value)?, int(max)?),
        };
    }
    let items = match php::bytes(&value) {
        Some(b"") => return Ok(php::string("")),
        Some(_) => split_chars(&value, 1, "random")?,
        None if is_iterable(&value) => list_of(&value)?,
        None => return Ok(value),
    };
    let count = items.array().map_or(0, |a| a.len() as i64);
    if count == 0 {
        return fail("The \"random\" function cannot pick from an empty sequence or mapping");
    }
    let pick = between(0, count - 1)?;
    let found = items.array().and_then(|a| php::get(a, &pick));
    Ok(found.map(php::copy).unwrap_or_default())
}
