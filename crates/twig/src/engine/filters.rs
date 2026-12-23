//! The filters of Twig.

use std::cmp::Ordering;

use ext_php_rs::types::Zval;
use ext_php_rs::zend::ce;
use syntax::ast::Strategy;

use crate::classes::{environment, values};
use crate::engine::builtins::Filter;
use crate::engine::error::{R, fail};
use crate::engine::escape::{escape, url};
use crate::engine::host;
use crate::engine::ir::{Args, Expr};
use crate::engine::render::{Frame, Func, Renderer};
use crate::php::{self, Array};

/// Evaluated arguments by position. A gap or a missing one is `None`.
pub struct Values(pub Vec<Option<Zval>>, pub Named);

/// How many of the values had string keys in a spread value.
type Named = usize;

impl Values {
    pub fn get(&self, index: usize) -> Option<&Zval> {
        self.0.get(index)?.as_ref()
    }

    pub fn or_null(&self, index: usize) -> Zval {
        self.get(index).map(php::copy).unwrap_or_default()
    }

    pub fn required(&self, index: usize, name: &str) -> R<&Zval> {
        match self.get(index) {
            Some(value) => Ok(value),
            None => fail(format!("Value for argument \"{name}\" is required")),
        }
    }

    pub fn is_true(&self, index: usize) -> bool {
        self.get(index).is_some_and(php::truthy)
    }

    pub fn into_all(self) -> Vec<Zval> {
        self.0.into_iter().map(Option::unwrap_or_default).collect()
    }
}

impl Renderer<'_> {
    /// Arguments that may become strings.
    pub fn values(&mut self, frame: &mut Frame, args: &Args) -> R<Values> {
        let mut out = self.raw_values(frame, args)?;
        self.allow_rest(&mut out, 0)?;
        Ok(out)
    }

    /// Checks the arguments from position `start` on.
    pub fn allow_rest(&self, args: &mut Values, start: usize) -> R<()> {
        if self.is_sandboxed() {
            for value in args.0.iter_mut().skip(start).flatten() {
                *value = self.allow_text(std::mem::take(value))?;
            }
        }
        Ok(())
    }

    pub fn raw_values(&mut self, frame: &mut Frame, args: &Args) -> R<Values> {
        let mut out = Vec::new();
        for arg in &args.positional {
            out.push(arg.as_ref().map(|a| self.eval(frame, a)).transpose()?);
        }
        let mut names: Vec<Zval> = Vec::new();
        for value in &args.spread {
            let value = self.eval(frame, value)?;
            // PHP looks only at each value on its own.
            let mut is_named = false;
            php::unpack(&value, "TypeError", |key, value| {
                if is_named && !key.is_string() {
                    return Err(php::positional_after_named());
                }
                if key.is_string() {
                    if names.iter().any(|name| php::identical(name, &key)) {
                        return Err(values::exception(
                            "Error",
                            &format!(
                                "Named parameter ${} overwrites previous argument",
                                crate::engine::render::show(&key)
                            ),
                        ));
                    }
                    names.push(key);
                    is_named = true;
                }
                out.push(Some(value));
                Ok(true)
            })?;
        }
        Ok(Values(out, names.len()))
    }

    pub fn filter(
        &mut self,
        frame: &mut Frame,
        filter: Filter,
        value: &Expr,
        args: &Args,
    ) -> R<Zval> {
        match filter {
            Filter::Default => {
                let found = self.eval_defined(frame, value)?;
                let found = found.map(|value| self.allow_text(value)).transpose()?;
                // Like in Twig, an argument that is not needed can fail too.
                let args = self.values(frame, args)?;
                return match found {
                    Some(value) if !is_empty(&value)? => Ok(value),
                    _ => Ok(args.get(0).map_or_else(|| php::string(""), php::copy)),
                };
            }
            Filter::Map | Filter::Filter | Filter::Reduce | Filter::Find | Filter::Sort => {
                let value = self.eval_text(frame, value)?;
                return self.functional(frame, filter, &value, args);
            }
            _ => {}
        }
        let value = self.eval_text(frame, value)?;
        let args = self.values(frame, args)?;
        self.apply(filter, value, args)
    }

    fn functional(
        &mut self,
        frame: &mut Frame,
        filter: Filter,
        value: &Zval,
        args: &Args,
    ) -> R<Zval> {
        let arrow = args.positional.first().and_then(Option::as_ref);
        if !is_iterable(value) {
            let what = match filter {
                Filter::Filter => "sequence/mapping or \"Traversable\"",
                _ => "sequence or a mapping",
            };
            return fail(format!(
                "The \"{}\" filter expects a {what}, got \"{}\"",
                filter.name(),
                crate::engine::render::kind(value)
            ));
        }
        // Equal keys of a `Traversable` leave only the last value.
        let as_array;
        let value = match filter == Filter::Sort {
            true => {
                as_array = to_array(value)?;
                &as_array
            }
            false => value,
        };
        let sorted = || php::call_static(SORTER, "sort", &[php::copy(value)]);
        let Some(arrow) = arrow else {
            if filter == Filter::Sort {
                return sorted();
            }
            return fail(format!(
                "Value for argument \"arrow\" is required for filter \"{}\"",
                filter.name()
            ));
        };
        if filter == Filter::Sort && matches!(arrow, Expr::Const(c) if c.is_null()) {
            return sorted();
        }
        let func = self.func(frame, arrow, &format!("\"{}\" filter", filter.name()))?;
        let has_null = matches!(&func, Func::Wrong(value) if value.is_null());
        if has_null && filter == Filter::Sort {
            return sorted();
        }
        if has_null && filter == Filter::Filter && value.is_array() {
            let mut out = Array::new();
            php::each(value, |key, value| {
                if php::truthy(&value) {
                    php::set(&mut out, &key, value)?;
                }
                Ok(true)
            })?;
            return Ok(php::array(out));
        }
        if let Func::Wrong(callable) = &func
            && (filter == Filter::Sort || filter == Filter::Filter && value.is_array())
        {
            let (function, or_null) = match filter {
                Filter::Sort => ("uasort", ""),
                _ => ("array_filter", " or null"),
            };
            if filter == Filter::Filter {
                // PHP knows best what is wrong with it.
                php::call("array_filter", &[php::list([]), php::copy(callable)])?;
            }
            let why = match php::bytes(callable) {
                Some(_) => format!(
                    "function \"{}\" not found or invalid function name",
                    crate::engine::render::show(callable)
                ),
                None if callable.is_array() => {
                    "array callback must have exactly two members".to_owned()
                }
                None => "no array or string given".to_owned(),
            };
            return Err(values::type_error(&format!(
                "{function}(): Argument #2 ($callback) must be a valid callback{or_null}, {why}"
            )));
        }
        match filter {
            Filter::Sort => php::call_sorted(value, &mut |a, b| {
                let args = [php::copy(&a.1), php::copy(&b.1)];
                let result = self.call_func(frame, &func, &args)?;
                // `(a, b) => a > b` gives a boolean. PHP accepts that as well.
                let order = match result.long() {
                    Some(order) => order,
                    None => php::cast_int(php::to_float(&result))?,
                };
                Ok(order.signum() as i32)
            }),
            Filter::Map => {
                let mut out = Array::new();
                php::each(value, |key, value| {
                    let result = self.call_func(frame, &func, &[value, php::copy(&key)])?;
                    php::set(&mut out, &key, result)?;
                    Ok(true)
                })?;
                Ok(php::array(out))
            }
            Filter::Filter if !value.is_array() => {
                // Stays lazy, and keeps keys that occur more than once.
                let func = match func {
                    Func::Arrow(arrow) => self.arrow_object(frame, arrow)?,
                    Func::Php(callable) | Func::Wrong(callable) => callable,
                };
                let inner = php::new_object("IteratorIterator", &[php::copy(value)])?;
                php::new_object("CallbackFilterIterator", &[inner, func])
            }
            Filter::Filter => {
                let mut out = Array::new();
                php::each(value, |key, value| {
                    let args = [php::copy(&value), php::copy(&key)];
                    if php::truthy(&self.call_func(frame, &func, &args)?) {
                        php::set(&mut out, &key, value)?;
                    }
                    Ok(true)
                })?;
                Ok(php::array(out))
            }
            Filter::Find => {
                let mut found = php::null();
                php::each(value, |key, value| {
                    if php::truthy(&self.call_func(frame, &func, &[php::copy(&value), key])?) {
                        found = value;
                        return Ok(false);
                    }
                    Ok(true)
                })?;
                Ok(found)
            }
            _ => {
                let mut carry = match args.positional.get(1) {
                    Some(Some(initial)) => self.eval_text(frame, initial)?,
                    _ => php::null(),
                };
                php::each(value, |key, value| {
                    let args = [php::copy(&carry), value, key];
                    carry = self.call_func(frame, &func, &args)?;
                    Ok(true)
                })?;
                Ok(carry)
            }
        }
    }

    fn apply(&mut self, filter: Filter, value: Zval, args: Values) -> R<Zval> {
        match self.charset.clone() {
            Some(charset) => self.apply_with(filter, value, args, &php::string(charset)),
            None => self.apply_plain(filter, value, args),
        }
    }

    /// Filters for text that is not UTF-8. PHP knows the charsets.
    fn apply_with(&mut self, filter: Filter, value: Zval, args: Values, charset: &Zval) -> R<Zval> {
        let or_empty = |value: &Zval| match value.is_null() {
            true => php::string(""),
            false => php::copy(value),
        };
        let with = |function: &str, args: &[&Zval]| {
            let args: Vec<_> = args
                .iter()
                .chain([&charset])
                .map(|v| php::copy(v))
                .collect();
            php::call(function, &args)
        };
        match filter {
            Filter::Upper => with("mb_strtoupper", &[&or_empty(&value)]),
            Filter::Lower => with("mb_strtolower", &[&or_empty(&value)]),
            // 2 is `MB_CASE_TITLE`.
            Filter::Title => with("mb_convert_case", &[&or_empty(&value), &php::int(2)]),
            Filter::Capitalize => {
                let value = or_empty(&value);
                let first = with("mb_substr", &[&value, &php::int(0), &php::int(1)])?;
                let rest = with("mb_substr", &[&value, &php::int(1), &php::null()])?;
                let mut text = php::to_bytes(&with("mb_strtoupper", &[&first])?)?;
                text.extend(php::to_bytes(&with("mb_strtolower", &[&rest])?)?);
                Ok(php::string(text))
            }
            Filter::Length => Ok(php::int(length_with(&value, charset)?)),
            Filter::First if !is_iterable(&value) => {
                self.slice(&value, &php::int(0), Some(&php::int(1)), false)
            }
            Filter::Last if !is_iterable(&value) => {
                self.slice(&value, &php::int(-1), Some(&php::int(1)), false)
            }
            Filter::Slice => self.slice(
                &value,
                args.required(0, "start")?,
                args.get(1),
                args.is_true(2),
            ),
            // Twig splits into single characters without a look at the charset.
            Filter::Split
                if args.get(0).and_then(php::bytes) == Some(&b""[..])
                    && args.get(1).is_some_and(|size| php::to_float(size) > 1.0) =>
            {
                let value = or_empty(&value);
                let count = with("mb_strlen", &[&value])?.long().unwrap_or(0);
                let what = "split(): Argument #3 ($limit)";
                let size = php::int_argument(args.required(1, "limit")?, what)?;
                if count < size {
                    return Ok(php::list([value]));
                }
                let mut parts = Vec::new();
                for start in (0..count).step_by(size as usize) {
                    parts.push(with(
                        "mb_substr",
                        &[&value, &php::int(start), &php::int(size)],
                    )?);
                }
                Ok(php::list(parts))
            }
            Filter::Reverse if !is_iterable(&value) => {
                let value = php::to_utf8(value, &self.charset)?;
                php::from_utf8(self.apply_plain(filter, value, args)?, &self.charset)
            }
            Filter::Shuffle if value.is_string() => {
                let value = php::to_utf8(value, &self.charset)?;
                php::from_utf8(self.apply_plain(filter, value, args)?, &self.charset)
            }
            _ => self.apply_plain(filter, value, args),
        }
    }

    pub fn slice(
        &self,
        value: &Zval,
        start: &Zval,
        length: Option<&Zval>,
        keep_keys: bool,
    ) -> R<Zval> {
        match &self.charset {
            Some(charset) if !is_iterable(value) => {
                let length = length.map_or_else(php::null, php::copy);
                let args = [
                    php::to_string(value)?,
                    php::copy(start),
                    length,
                    php::string(charset),
                ];
                php::call("mb_substr", &args)
            }
            _ => slice(value, start, length, keep_keys),
        }
    }

    fn apply_plain(&mut self, filter: Filter, value: Zval, args: Values) -> R<Zval> {
        Ok(match filter {
            Filter::Raw => value,
            Filter::E | Filter::Escape => {
                let name = match args.get(0) {
                    Some(name) => {
                        let what = "Shopware\\PHPExtension\\Twig\\Runtime\\EscaperRuntime::escape(): Argument #2 ($strategy)";
                        php::to_bytes(&php::text_parameter(name, what)?)?
                    }
                    None => b"html".to_vec(),
                };
                let is_plain = args.get(1).is_none_or(|c| !php::truthy(c)) && !args.is_true(2);
                match Strategy::from_name(&name) {
                    Some(strategy) if is_plain && self.charset.is_none() => {
                        let is_text = php::object(&value).is_some_and(|o| o.is_a(ce::stringable()));
                        if !value.is_string() && !is_text {
                            return Ok(value);
                        }
                        let mut out = Vec::new();
                        php::with_str(&value, |text| escape(strategy, text, &mut out))??;
                        php::string(out)
                    }
                    _ => {
                        let runtime =
                            environment::runtime(self.env, &php::string(host::ESCAPER_RUNTIME))?;
                        let charset = args.or_null(1);
                        let auto = php::bool(args.is_true(2));
                        method(
                            &runtime,
                            "escape",
                            &[value, php::string(name), charset, auto],
                        )?
                    }
                }
            }
            Filter::Upper => {
                let value = php::text_argument(&value, "mb_strtoupper(): Argument #1 ($string)")?;
                change_case(&value, u8::to_ascii_uppercase, str::to_uppercase)?
            }
            Filter::Lower => {
                let value = php::text_argument(&value, "mb_strtolower(): Argument #1 ($string)")?;
                change_case(&value, u8::to_ascii_lowercase, str::to_lowercase)?
            }
            // Where a character ends depends on the version of PHP.
            Filter::Capitalize
                if !php::NAMES_VALUES
                    && php::bytes(&value).is_some_and(|v| str::from_utf8(v).is_err()) =>
            {
                self.apply_with(filter, value, args, &php::string("UTF-8"))?
            }
            Filter::Capitalize => text(&value, "mb_substr(): Argument #1 ($string)", |text| {
                let mut chars = text.chars();
                let first: String = chars
                    .next()
                    .into_iter()
                    .flat_map(char::to_uppercase)
                    .collect();
                first + &chars.as_str().to_lowercase()
            })?,
            // PHP does not split words where bytes are not valid.
            Filter::Title if php::bytes(&value).is_some_and(|v| str::from_utf8(v).is_err()) => {
                self.apply_with(filter, value, args, &php::string("UTF-8"))?
            }
            Filter::Title => text(&value, "mb_convert_case(): Argument #1 ($string)", title)?,
            Filter::Abs => php::call("abs", &[value])?,
            Filter::IntVal | Filter::FloatVal | Filter::StrVal | Filter::BoolVal => {
                php::call(filter.name(), &[scalar(value)?])?
            }
            Filter::Md5 | Filter::Sha256 => hash(filter.name(), value)?,
            Filter::Length => php::int(length(&value)?),
            Filter::First | Filter::Last => {
                let start = if filter == Filter::First { 0 } else { -1 };
                let part = slice(&value, &php::int(start), Some(&php::int(1)), false)?;
                match part.array() {
                    Some(items) => php::pairs(items)
                        .next()
                        .map_or_else(|| php::bool(false), |(_, v)| php::copy(v)),
                    None => part,
                }
            }
            Filter::Slice => {
                let start = args.required(0, "start")?;
                slice(&value, start, args.get(1), args.is_true(2))?
            }
            Filter::Reverse => {
                let keep = args.is_true(0);
                if value.is_array() {
                    php::call("array_reverse", &[value, php::bool(keep)])?
                } else if is_iterable(&value) {
                    let array = match keep {
                        true => to_array(&value)?,
                        false => {
                            let mut out = php::list([]);
                            merge_traversable(&mut out, &value, "reverse")?;
                            out
                        }
                    };
                    php::call("array_reverse", &[array, php::bool(keep)])?
                } else {
                    let chars = split_chars(&php::to_string(&value)?, 1, "reverse")?;
                    let chars = php::call("array_reverse", &[chars])?;
                    php::call("implode", &[php::string(""), chars])?
                }
            }
            Filter::Keys => {
                let mut out = Array::new();
                if let Some(array) = value.array() {
                    php::pairs(array).for_each(|(key, _)| php::push(&mut out, key));
                } else if is_iterable(&value) {
                    // The values may be costly, so nothing asks for them.
                    let mut iterator = value;
                    while php::object(&iterator).is_some_and(|o| o.is_a(ce::aggregate())) {
                        iterator = method(&iterator, "getiterator", &[])?;
                    }
                    method(&iterator, "rewind", &[])?;
                    while php::truthy(&method(&iterator, "valid", &[])?) {
                        php::push(&mut out, method(&iterator, "key", &[])?);
                        method(&iterator, "next", &[])?;
                    }
                }
                php::array(out)
            }
            Filter::Merge => {
                let mut out = php::list([]);
                let all = [value].into_iter().chain(args.into_all());
                for (at, other) in all.enumerate() {
                    if other.is_array() {
                        out = php::call("array_merge", &[out, other])?;
                    } else if is_iterable(&other) {
                        merge_traversable(&mut out, &other, "merge")?;
                    } else {
                        return fail(format!(
                            "The \"merge\" filter expects a sequence or a mapping, got \"{}\" for argument {}",
                            crate::engine::render::kind(&other),
                            at + 1
                        ));
                    }
                }
                out
            }
            Filter::Join => join(&value, &args)?,
            Filter::Split => {
                let delimiter = args.required(0, "delimiter")?;
                let limit = args.get(1).filter(|l| !l.is_null());
                if php::bytes(delimiter) == Some(&b""[..]) {
                    let what = "Shopware\\PHPExtension\\Twig\\Extension\\CoreExtension::splitIntoCharacters(): Argument #1 ($string)";
                    let size = match limit {
                        Some(limit) => php::int_argument(limit, "split(): Argument #3 ($limit)")?,
                        None => 1,
                    };
                    if size <= 1 {
                        split_chars(&php::text_argument(&value, what)?, 1, "split")?
                    } else {
                        let text =
                            php::text_argument(&value, "mb_strlen(): Argument #1 ($string)")?;
                        let text = php::to_bytes(&text)?;
                        if !php::NAMES_VALUES && str::from_utf8(&text).is_err() {
                            let chars = php::chars_by_first_byte(&text);
                            if (chars.len() as i64) < size {
                                return Ok(php::list([value]));
                            }
                            let parts = chars.chunks(size as usize);
                            return Ok(php::list(parts.map(|c| php::string(c.concat()))));
                        }
                        let text = php::utf8(&text);
                        let chars: Vec<char> = text.chars().collect();
                        if (chars.len() as i64) < size {
                            return Ok(php::list([match value.is_null() {
                                true => php::string(""),
                                false => value,
                            }]));
                        }
                        let parts = chars.chunks(size as usize);
                        php::list(parts.map(|c| php::string(c.iter().collect::<String>())))
                    }
                } else {
                    let what = "explode(): Argument #1 ($separator)";
                    let delimiter = php::text_argument(delimiter, what)?;
                    let text = php::text_argument(&value, "explode(): Argument #2 ($string)")?;
                    let limit = limit.map_or_else(|| php::int(i64::MAX), php::copy);
                    php::call("explode", &[delimiter, text, limit])?
                }
            }
            Filter::Replace => {
                let from = args.required(0, "from")?;
                if !is_iterable(from) {
                    return fail(format!(
                        "The \"replace\" filter expects a sequence or a mapping, got \"{}\"",
                        crate::engine::render::kind(from)
                    ));
                }
                let text = php::text_argument(&value, "strtr(): Argument #1 ($string)")?;
                php::call("strtr", &[text, to_array(from)?])?
            }
            Filter::Trim => trim(&value, &args)?,
            Filter::Nl2br => {
                let text = php::text_argument(&value, "nl2br(): Argument #1 ($string)")?;
                php::call("nl2br", &[text])?
            }
            Filter::StripTags => {
                let text = php::text_argument(&value, "strip_tags(): Argument #1 ($string)")?;
                php::call("strip_tags", &[text, args.or_null(0)])?
            }
            Filter::Spaceless => {
                let pattern = php::string(r"/>\s+</");
                let text = match value.is_null() {
                    true => php::string(""),
                    false => value,
                };
                let text = php::call("preg_replace", &[pattern, php::string("><"), text])?;
                php::call("trim", &[text])?
            }
            Filter::Format => {
                let what = "sprintf(): Argument #1 ($format)";
                let mut all = vec![php::text_argument(&value, what)?];
                all.extend(args.into_all());
                php::call("sprintf", &all)?
            }
            Filter::JsonEncode => {
                let options = args.get(0).map_or_else(|| php::int(0), php::copy);
                let depth = args.get(1).map_or_else(|| php::int(512), php::copy);
                php::call("json_encode", &[value, options, depth])?
            }
            Filter::UrlEncode => {
                if value.is_array() {
                    let rfc3986 = php::int(2);
                    let query = [value, php::string(""), php::string("&"), rfc3986];
                    php::call("http_build_query", &query)?
                } else {
                    let mut out = Vec::new();
                    let what = "rawurlencode(): Argument #1 ($string)";
                    let value = php::text_argument(&value, what)?;
                    php::with_str(&value, |text| url(text, &mut out))?;
                    php::string(out)
                }
            }
            Filter::Round => {
                let precision = args.get(0).map_or_else(|| php::int(0), php::copy);
                let value = php::float(php::to_float(&value));
                let method = match args.get(1) {
                    Some(name) => php::bytes(name).unwrap_or_default().to_vec(),
                    None => b"common".to_vec(),
                };
                match method.as_slice() {
                    b"common" => php::call("round", &[value, precision])?,
                    b"ceil" | b"floor" => {
                        let scale = php::arith(php::Arith::Pow, &php::int(10), &precision)?;
                        let scaled = php::arith(php::Arith::Mul, &value, &scale)?;
                        let name = if method == b"ceil" { "ceil" } else { "floor" };
                        let rounded = php::call(name, &[scaled])?;
                        let step = php::int(if name == "ceil" { -1 } else { 1 });
                        let next = php::arith(php::Arith::Add, &rounded, &step)?;
                        // The product can miss the number by a rounding error.
                        let is_next = php::arith(php::Arith::Div, &next, &scale)?;
                        let rounded = match php::to_float(&is_next) == php::to_float(&value) {
                            true => next,
                            false => rounded,
                        };
                        php::arith(php::Arith::Div, &rounded, &scale)?
                    }
                    _ => {
                        return fail(
                            "The \"round\" filter only supports the \"common\", \"ceil\", and \"floor\" methods",
                        );
                    }
                }
            }
            Filter::NumberFormat => {
                let defaults = self.core_setting("numberFormat", "getnumberformat")?;
                let default = |index: i64, fallback: Zval| {
                    let found = defaults.as_ref().and_then(|d| d.array()?.get(index));
                    found.map_or(fallback, php::copy)
                };
                let pick = |index: usize, fallback: Zval| match args.get(index) {
                    Some(value) if !value.is_null() => php::copy(value),
                    _ => default(index as i64, fallback),
                };
                let number = php::float(php::to_float(&value));
                let decimals = pick(0, php::int(0));
                let point = php::to_string(&pick(1, php::string(".")))?;
                let thousands = php::to_string(&pick(2, php::string(",")))?;
                php::call("number_format", &[number, decimals, point, thousands])?
            }
            Filter::Date => {
                let formats = self.core_setting("dateFormats", "getdateformat")?;
                let is_interval = php::object(&value).is_some_and(is_interval);
                let format = match args.get(0) {
                    Some(format) if !format.is_null() => php::copy(format),
                    _ => formats
                        .as_ref()
                        .and_then(|f| f.array()?.get(i64::from(is_interval)))
                        .map_or_else(
                            || php::string(if is_interval { "%d days" } else { "F j, Y H:i" }),
                            php::copy,
                        ),
                };
                let date = if is_interval {
                    value
                } else {
                    self.date(&value, args.get(1))?
                };
                method(&date, "format", &[format])?
            }
            Filter::DateModify => {
                let date = self.date(&value, Some(&php::bool(false)))?;
                method(&date, "modify", &[php::copy(args.required(0, "modifier")?)])?
            }
            Filter::Batch => batch(&value, &args)?,
            Filter::Column => {
                let name = php::copy(args.required(0, "name")?);
                let array = match is_iterable(&value) && !value.is_array() {
                    true => list_of(&value)?,
                    false => expect_array("column", &value)?,
                };
                if self.is_sandboxed() {
                    self.allow_column(&array, &name)?;
                    if let Some(index) = args.get(1).filter(|i| !i.is_null()) {
                        self.allow_column(&array, index)?;
                    }
                }
                php::call("array_column", &[array, name, args.or_null(1)])?
            }
            Filter::Shuffle => {
                let array = if value.is_string() {
                    split_chars(&value, 1, "shuffle")?
                } else if is_iterable(&value) {
                    list_of(&value)?
                } else {
                    return Ok(value);
                };
                // `shuffle` takes a reference, which Rust cannot pass by value.
                let mut items: Vec<Zval> = array
                    .array()
                    .map(|a| php::pairs(a).map(|(_, v)| php::copy(v)).collect())
                    .unwrap_or_default();
                for last in (1..items.len()).rev() {
                    let pick = php::call("mt_rand", &[php::int(0), php::int(last as i64)])?;
                    items.swap(last, pick.long().unwrap_or(0) as usize);
                }
                let shuffled = php::list(items);
                match value.is_string() {
                    true => php::call("implode", &[php::string(""), shuffled])?,
                    false => shuffled,
                }
            }
            Filter::ConvertEncoding => {
                let to = php::copy(args.required(0, "to")?);
                let from = php::copy(args.required(1, "from")?);
                let text = php::text_argument(&value, "iconv(): Argument #3 ($string)")?;
                php::call("iconv", &[from, to, text])?
            }
            Filter::Invoke => {
                if !values::is_closure(&value) {
                    return Err(values::type_error(&format!(
                        "Shopware\\PHPExtension\\Twig\\Extension\\CoreExtension::invoke(): Argument #1 ($arrow) must be of type Closure, {} given",
                        php::given(&value)
                    )));
                }
                php::call_value(&value, &args.into_all(), None)?
            }
            Filter::Default
            | Filter::Map
            | Filter::Filter
            | Filter::Reduce
            | Filter::Find
            | Filter::Sort => return fail("Unexpected filter"),
        })
    }

    /// `array_column` reads properties of objects.
    fn allow_column(&self, rows: &Zval, name: &Zval) -> R<()> {
        for (_, row) in rows.array().into_iter().flat_map(php::pairs) {
            if let Some(object) = php::object(row)
                && !self.sandbox.allows_property(object, name)?
            {
                return self.sandbox.denied_property(object, name);
            }
        }
        Ok(())
    }

    /// Reads a setting of `Twig\Extension\CoreExtension`, if PHP installed it.
    /// The class is final, so its property holds what the getter returns. Not
    /// if it is null: then the getter may have to find the value.
    fn core_setting(&self, property: &str, getter: &str) -> R<Option<Zval>> {
        if self.core.get().is_none() {
            let _ = self
                .core
                .set(host::extension(self.env, host::CORE_EXTENSION)?);
        }
        let Some(Some(core)) = self.core.get() else {
            return Ok(None);
        };
        if let Some(object) = php::object(core) {
            let found = php::own_property(object, property);
            if !found.is_null() {
                return Ok(Some(found));
            }
        }
        method(core, getter, &[]).map(Some)
    }

    /// Twig's `convertDate`. The timezone `false` keeps the one of the date.
    pub fn date(&self, value: &Zval, timezone: Option<&Zval>) -> R<Zval> {
        let zone = match timezone {
            Some(zone) if zone.is_false() => None,
            Some(zone) if !zone.is_null() => Some(match is_a(zone, "DateTimeZone") {
                true => php::copy(zone),
                false => {
                    let what = "DateTimeZone::__construct(): Argument #1 ($timezone)";
                    php::new_object("DateTimeZone", &[php::text_argument(zone, what)?])?
                }
            }),
            _ => Some(self.default_zone()?),
        };
        let in_zone = |date: Zval| {
            if let Some(zone) = &zone {
                method(&date, "settimezone", &[php::copy(zone)])?;
            }
            Ok(date)
        };
        if let Some(object) = php::object(value) {
            if object.is_a_named(&php::string("DateTimeImmutable")) {
                return match zone {
                    Some(zone) => method(value, "settimezone", &[zone]),
                    None => Ok(php::copy(value)),
                };
            }
            if object.is_a_named(&php::string("DateTime")) {
                // A copy, because `DateTime` changes in place.
                return in_zone(php::clone_object(object)?);
            }
        }
        if value.is_null() || php::bytes(value) == Some(&b"now"[..]) {
            let zone = match zone {
                Some(zone) => zone,
                None => self.default_zone()?,
            };
            return php::new_object("DateTime", &[php::string("now"), zone]);
        }
        let what = "DateTime::__construct(): Argument #1 ($datetime)";
        if value.is_array() || value.is_object() {
            // Twig looks at it as a text first. PHP has a warning or an error for that.
            php::to_string(value)?;
        }
        let mut text = php::to_bytes(&php::text_argument(value, what)?)?;
        let digits = text.strip_prefix(b"-").unwrap_or(&text);
        if value.is_double() && php::to_float(value).is_finite() {
            text = format!("@{:.6}", php::to_float(value)).into_bytes();
        } else if !digits.is_empty() && digits.iter().all(u8::is_ascii_digit) {
            text.insert(0, b'@');
        }
        // A text without a timezone is in that of PHP, not in that of Twig.
        in_zone(php::new_object("DateTime", &[php::string(text)])?)
    }

    fn default_zone(&self) -> R<Zval> {
        if let Some(zone) = self.core_setting("timezone", "gettimezone")? {
            return Ok(zone);
        }
        let name = php::call("date_default_timezone_get", &[])?;
        php::new_object("DateTimeZone", &[name])
    }
}

fn is_a(value: &Zval, class: &str) -> bool {
    php::object(value).is_some_and(|o| o.is_a_named(&php::string(class)))
}

fn is_interval(object: php::Object<'_>) -> bool {
    ext_php_rs::zend::ClassEntry::try_find("DateInterval").is_some_and(|c| object.is_a(c))
}

pub fn method(object: &Zval, name: &str, args: &[Zval]) -> R<Zval> {
    let found = match php::object(object) {
        Some(object) => php::call_method(object, name, args)?,
        None => None,
    };
    match found {
        Some(result) => Ok(result),
        None => fail(format!("The value has no method \"{name}\"")),
    }
}

pub fn is_iterable(value: &Zval) -> bool {
    value.is_array() || php::object(value).is_some_and(|o| o.is_traversable())
}

pub fn to_array(value: &Zval) -> R<Zval> {
    if value.is_array() {
        return Ok(php::copy(value));
    }
    let mut out = Array::new();
    php::each(value, |key, value| {
        php::set(&mut out, &key, value)?;
        Ok(true)
    })?;
    Ok(php::array(out))
}

/// The values of an array or a `Traversable`, without their keys.
pub fn list_of(value: &Zval) -> R<Zval> {
    if !is_iterable(value) {
        return Ok(php::copy(value));
    }
    let mut out = Array::new();
    php::each(value, |_, value| {
        php::push(&mut out, value);
        Ok(true)
    })?;
    Ok(php::array(out))
}

/// Does what `array_merge` would do with the items of a `Traversable`.
pub fn merge_traversable(out: &mut Zval, value: &Zval, filter: &str) -> R<()> {
    let mut is_reported = false;
    php::each(value, |mut key, value| {
        if !key.is_string() && !key.is_long() {
            if !is_reported {
                is_reported = true;
                php::deprecate(&format!(
                    "Since twig/twig 3.32: Passing a traversable that yields a key of type \"{}\" to the \"{filter}\" filter is deprecated; only integer and string keys are supported in Twig 4.0.",
                    crate::engine::render::kind(&key)
                ))?;
            }
            if key.is_null() {
                key = php::string("");
            } else if !key.is_object() && !key.is_array() {
                key = php::int(0);
            }
        }
        // A string of digits is a number as well.
        let is_number = key.is_long() || matches!(php::Key::of(&key), Some(php::Key::Int(_)));
        if let Some(out) = php::array_mut(out) {
            match is_number {
                true => php::push(out, value),
                false => php::set(out, &key, value)?,
            }
        }
        Ok(true)
    })
}

fn expect_array(filter: &str, value: &Zval) -> R<Zval> {
    if !is_iterable(value) {
        return fail(format!(
            "The \"{filter}\" filter expects a sequence or a mapping, got \"{}\"",
            crate::engine::render::kind(value)
        ));
    }
    to_array(value)
}

fn text(value: &Zval, argument: &str, f: impl FnOnce(&str) -> String) -> R<Zval> {
    let value = php::text_argument(value, argument)?;
    php::with_str(&value, |text| php::string(f(&php::utf8(text))))
}

const SORTER: &str = "Shopware\\PHPExtension\\Twig\\Internal\\Sorter";

/// Changes the case. Most text is ASCII, where bytes are enough.
fn change_case(
    value: &Zval,
    ascii: impl Fn(&u8) -> u8,
    unicode: impl FnOnce(&str) -> String,
) -> R<Zval> {
    php::with_str(value, |text| {
        if text.is_ascii() {
            php::string(text.iter().map(ascii).collect::<Vec<_>>())
        } else {
            php::string(unicode(&php::utf8(text)))
        }
    })
}

/// `mb_convert_case(..., MB_CASE_TITLE)`: a word starts after a non-letter.
/// What `intval` and similar filters convert: a scalar, `null` or the text of an
/// object.
fn scalar(value: Zval) -> R<Zval> {
    if php::object(&value).is_some_and(|o| o.is_a(ce::stringable())) {
        return php::to_string(&value);
    }
    if value.is_array() || value.is_object() {
        return fail(format!(
            "Non-scalar value given to intval/floatval/strval/boolval filter, {} given",
            crate::engine::render::kind(&value)
        ));
    }
    Ok(value)
}

/// The hash of a text, or of the JSON of an array.
fn hash(algorithm: &str, value: Zval) -> R<Zval> {
    const JSON_THROW_ON_ERROR: i64 = 1 << 22;
    let text = match value.is_array() {
        true => php::call("json_encode", &[value, php::int(JSON_THROW_ON_ERROR)])?,
        false => value,
    };
    if !text.is_string() {
        return fail(format!(
            "The {algorithm} filter expects a string or array as input, {} given",
            crate::engine::render::kind(&text)
        ));
    }
    php::call("hash", &[php::string(algorithm), text])
}

/// Upper case for the first letter of each word, like `MB_CASE_TITLE`.
fn title(text: &str) -> String {
    let mut out = String::with_capacity(text.len());
    // The rest of a word in lower case. The first letter takes part, because
    // it decides how a sigma at the end is written.
    let rest = |word: &str| {
        let first = word
            .chars()
            .next()
            .map_or(0, |c| c.to_lowercase().map(char::len_utf8).sum());
        word.to_lowercase().split_off(first)
    };
    let mut word: Option<usize> = None;
    for (at, c) in text.char_indices() {
        let is_cased = (c.is_lowercase() || c.is_uppercase()) && !is_ignored(c);
        match word {
            Some(_) if is_cased || is_ignored(c) => {}
            Some(start) => {
                out.push_str(&rest(&text[start..at]));
                out.push(c);
                word = None;
            }
            None if is_cased => {
                match c {
                    // Two letters in one character.
                    'Ǆ'..='ǆ' => out.push('ǅ'),
                    'Ǉ'..='ǉ' => out.push('ǈ'),
                    'Ǌ'..='ǌ' => out.push('ǋ'),
                    'Ǳ'..='ǳ' => out.push('ǲ'),
                    // One letter can become several, as in "Ss".
                    _ => {
                        let mut upper = c.to_uppercase();
                        out.extend(upper.next());
                        out.extend(upper.flat_map(char::to_lowercase));
                    }
                }
                word = Some(at);
            }
            None => out.push(c),
        }
    }
    if let Some(start) = word {
        out.push_str(&rest(&text[start..]));
    }
    out
}

/// Characters that do not end a word.
fn is_ignored(c: char) -> bool {
    matches!(
        c,
        '\'' | '’' | '‘' | '.' | ':' | '·' | '^' | '`' | '¨' | '¯' | '´' | '¸'
    ) || matches!(c, '\u{2B0}'..='\u{36F}' | '\u{200B}'..='\u{200F}' | '\u{AD}')
}

/// The length of a value with text in another charset than UTF-8.
pub fn length_with(value: &Zval, charset: &Zval) -> R<i64> {
    let is_text = match php::object(value) {
        None => !value.is_null() && !value.is_array(),
        Some(object) => {
            object.is_a(ce::stringable())
                && !object.is_a(ce::countable())
                && !object.is_traversable()
        }
    };
    if !is_text {
        return length(value);
    }
    let count = php::call("mb_strlen", &[php::to_string(value)?, php::copy(charset)])?;
    Ok(count.long().unwrap_or(0))
}

pub fn length(value: &Zval) -> R<i64> {
    if value.is_null() {
        return Ok(0);
    }
    if let Some(array) = value.array() {
        return Ok(array.len() as i64);
    }
    if let Some(object) = php::object(value) {
        if object.is_a(ce::countable()) {
            let count = php::call_method(object, "count", &[])?;
            return Ok(count.and_then(|c| c.long()).unwrap_or(0));
        }
        if object.is_traversable() {
            let mut count = 0;
            php::each(value, |_, _| {
                count += 1;
                Ok(true)
            })?;
            return Ok(count);
        }
        if !object.is_a(ce::stringable()) {
            return Ok(1);
        }
    }
    php::with_str(value, |text| match str::from_utf8(text) {
        Err(_) if !php::NAMES_VALUES => php::chars_by_first_byte(text).len() as i64,
        _ => String::from_utf8_lossy(text).chars().count() as i64,
    })
}

pub fn slice(value: &Zval, start: &Zval, length: Option<&Zval>, keep_keys: bool) -> R<Zval> {
    let (of_start, of_length) = match is_iterable(value) {
        true => (
            "array_slice(): Argument #2 ($offset)",
            "array_slice(): Argument #3 ($length)",
        ),
        false => (
            "mb_substr(): Argument #2 ($start)",
            "mb_substr(): Argument #3 ($length)",
        ),
    };
    let start = php::int_argument(start, of_start)?;
    let length = length
        .filter(|l| !l.is_null())
        .map(|l| php::int_of(l, of_length, "?int"))
        .transpose()?;
    if is_iterable(value) {
        let array = match length {
            // Reads no more of a `Traversable` than needed. It may be endless.
            Some(length) if !value.is_array() && start >= 0 && length >= 0 => {
                return slice_iterator(value, start, length, keep_keys);
            }
            _ if value.is_array() || keep_keys => to_array(value)?,
            _ => {
                let mut items = Vec::new();
                php::each(value, |_, value| {
                    items.push(value);
                    Ok(true)
                })?;
                php::list(items)
            }
        };
        let length = length.map_or_else(php::null, php::int);
        let args = [array, php::int(start), length, php::bool(keep_keys)];
        return php::call("array_slice", &args);
    }
    php::with_str(value, |bytes| {
        let text = php::utf8(bytes);
        let by_first_byte = match text {
            std::borrow::Cow::Owned(_) if !php::NAMES_VALUES => {
                Some(php::chars_by_first_byte(bytes))
            }
            _ => None,
        };
        let count = by_first_byte
            .as_ref()
            .map_or_else(|| text.chars().count(), Vec::len) as i64;
        let from = if start < 0 {
            (count + start).max(0)
        } else {
            start.min(count)
        };
        let to = match length {
            None => count,
            Some(length) if length < 0 => (count + length).max(from),
            Some(length) => from.saturating_add(length).min(count),
        };
        if let Some(chars) = by_first_byte {
            return php::string(chars[from as usize..to as usize].concat());
        }
        let part: String = text
            .chars()
            .skip(from as usize)
            .take((to - from) as usize)
            .collect();
        php::string(part)
    })
}

fn slice_iterator(value: &Zval, start: i64, length: i64, keep_keys: bool) -> R<Zval> {
    let end = start.saturating_add(length);
    let mut out = Array::new();
    let mut index = 0;
    if length > 0 {
        php::each(value, |key, value| {
            if index >= start {
                if keep_keys {
                    php::set(&mut out, &key, value)?;
                } else {
                    php::push(&mut out, value);
                }
            }
            index += 1;
            Ok(index < end)
        })?;
    }
    Ok(php::array(out))
}

fn join(value: &Zval, args: &Values) -> R<Zval> {
    let empty = php::string("");
    let glue = args.get(0).unwrap_or(&empty);
    // Only the same text of the same type counts as no other glue.
    let and = args
        .get(1)
        .filter(|and| !and.is_null() && !php::identical(and, glue));
    let mut items = Vec::new();
    if is_iterable(value) {
        php::each(value, |_, value| {
            items.push(value);
            Ok(true)
        })?;
    } else if !value.is_null() {
        items.push(php::copy(value));
    }
    if items.is_empty() {
        return Ok(empty);
    }
    if and.is_some()
        && let [item] = items.as_slice()
    {
        return php::to_string(item);
    }
    let of_glue = "implode(): Argument #1 ($separator)";
    if !php::HAS_84_MESSAGES && php::object(glue).is_some_and(|o| !o.is_a(ce::stringable())) {
        return Err(php::wrong_type(glue, of_glue, "array|string"));
    }
    let glue = php::text_argument(glue, of_glue)?;
    let glue = php::to_bytes(&glue)?;
    let last = items.len() - 1;
    let mut out = Vec::new();
    for (index, item) in items.iter().enumerate() {
        match and {
            Some(and) if index == last => php::with_str(and, |and| out.extend_from_slice(and))?,
            _ if index > 0 => out.extend_from_slice(&glue),
            _ => {}
        }
        php::with_str(item, |text| out.extend_from_slice(text))?;
    }
    Ok(php::string(out))
}

/// `mb_str_split`. An empty text gives an empty part.
pub fn split_chars(text: &Zval, size: usize, filter: &str) -> R<Zval> {
    php::with_str(text, |text| {
        let Ok(text) = str::from_utf8(text) else {
            return fail(format!(
                "Unable to split the string passed to \"{filter}\" into characters: Malformed UTF-8 characters, possibly incorrectly encoded"
            ));
        };
        if text.is_empty() {
            return Ok(php::list([php::string("")]));
        }
        let chars: Vec<char> = text.chars().collect();
        let parts = chars
            .chunks(size)
            .map(|c| php::string(c.iter().collect::<String>()));
        Ok(php::list(parts))
    })?
}

fn trim(value: &Zval, args: &Values) -> R<Zval> {
    if let ([], Some(text)) = (args.0.as_slice(), php::bytes(value)) {
        let is_text = |c: &u8| !matches!(c, b' ' | b'\n' | b'\r' | b'\t' | 0x0B | 0);
        let start = text.iter().position(is_text).unwrap_or(text.len());
        let end = text
            .iter()
            .rposition(is_text)
            .map_or(start, |last| last + 1);
        return Ok(match end - start == text.len() {
            true => php::copy(value),
            false => php::string(&text[start..end]),
        });
    }
    let side = match args.get(1) {
        Some(side) => php::bytes(side).unwrap_or_default().to_vec(),
        None => b"both".to_vec(),
    };
    let function = match side.as_slice() {
        b"both" => "trim",
        b"left" => "ltrim",
        b"right" => "rtrim",
        _ => return fail("Trimming side must be \"left\", \"right\" or \"both\""),
    };
    let mut call = vec![php::text_argument(
        value,
        &format!("{function}(): Argument #1 ($string)"),
    )?];
    let mask = args.get(0).filter(|m| !m.is_null());
    let what = format!("{function}(): Argument #2 ($characters)");
    let mask = mask.map(|m| php::text_argument(m, &what)).transpose()?;
    let mask = mask.filter(|m| php::bytes(m) != Some(&b" \t\n\r\0\x0B"[..]));
    call.extend(mask.as_ref().map(php::copy));
    let trimmed = php::call(function, &call)?;
    // Trimming spaces keeps the text safe. Another mask could cut an entity.
    match (
        values::markup_text(value).filter(|_| mask.is_none()),
        php::bytes(&trimmed),
    ) {
        (Some(_), Some(text)) => values::markup_like(value, php::string(text)),
        _ => Ok(trimmed),
    }
}

fn batch(value: &Zval, args: &Values) -> R<Zval> {
    let size = php::call("ceil", &[php::copy(args.required(0, "size")?)])?;
    let size = php::cast_int(php::to_float(&size))?;
    if size < 1 {
        // PHP has an error for it.
        php::call(
            "array_chunk",
            &[expect_array("batch", value)?, php::int(size)],
        )?;
    }
    let size = size as usize;
    let fill = args.get(1).filter(|f| !f.is_null());
    let keep_keys = args.get(2).is_none_or(php::truthy);
    let array = expect_array("batch", value)?;
    let mut rows = Vec::new();
    let mut row = Array::new();
    for (key, value) in array.array().into_iter().flat_map(php::pairs) {
        if row.len() == size {
            rows.push(php::array(std::mem::replace(&mut row, Array::new())));
        }
        if keep_keys {
            php::set(&mut row, &key, php::copy(value))?;
        } else {
            php::push(&mut row, php::copy(value));
        }
    }
    if !row.is_empty() {
        if let Some(fill) = fill {
            while row.len() < size {
                php::push(&mut row, php::copy(fill));
            }
        }
        rows.push(php::array(row));
    }
    Ok(php::list(rows))
}

/// Twig's `testEmpty`.
pub fn is_empty(value: &Zval) -> R<bool> {
    let value = value.dereference();
    if let Some(object) = php::object(value) {
        if object.is_a(ce::countable()) {
            return Ok(length(value)? == 0);
        }
        if object.is_traversable() {
            return Ok(php::Iter::new(value)?.next()?.is_none());
        }
        if object.is_a(ce::stringable()) {
            return php::with_str(value, <[u8]>::is_empty);
        }
        return Ok(false);
    }
    Ok(value.is_null()
        || value.is_false()
        || php::bytes(value).is_some_and(<[u8]>::is_empty)
        || value.array().is_some_and(|a| a.is_empty()))
}

/// A stable merge sort that stops at the first failing comparison.
///
/// The comparison can run PHP code, so it may fail or be inconsistent. The
/// sort of the standard library may panic on an inconsistent order.
pub fn merge_sort<T>(items: Vec<T>, compare: &mut dyn FnMut(&T, &T) -> R<i32>) -> R<Vec<T>> {
    let mut runs: Vec<Vec<T>> = items.into_iter().map(|item| vec![item]).collect();
    while runs.len() > 1 {
        let mut merged = Vec::with_capacity(runs.len().div_ceil(2));
        let mut pairs = runs.into_iter();
        while let Some(left) = pairs.next() {
            let Some(right) = pairs.next() else {
                merged.push(left);
                break;
            };
            let mut out = Vec::with_capacity(left.len() + right.len());
            let mut left = left.into_iter().peekable();
            let mut right = right.into_iter().peekable();
            while let (Some(a), Some(b)) = (left.peek(), right.peek()) {
                let next = match compare(a, b)?.cmp(&0) {
                    Ordering::Greater => right.next(),
                    _ => left.next(),
                };
                out.extend(next);
            }
            out.extend(left);
            out.extend(right);
            merged.push(out);
        }
        runs = merged;
    }
    Ok(runs.pop().unwrap_or_default())
}
