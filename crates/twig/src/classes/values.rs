//! The PHP classes for values, sources and arrow functions.

// PHP code can name the parameters.
#![allow(non_snake_case)]

use std::rc::Rc;

use syntax::ast::{Bytes, Strategy};

use ext_php_rs::boxed::ZBox;
use ext_php_rs::class::RegisteredClass;
use ext_php_rs::convert::{FromZval, IntoZval};
use ext_php_rs::exception::PhpException;
use ext_php_rs::flags::DataType;
use ext_php_rs::prelude::*;
use ext_php_rs::types::{ZendClassObject, ZendHashTable, Zval};
use ext_php_rs::zend::ce;

use crate::engine::error::{Fail, R, fail};
use crate::engine::ir::Arrow;
use crate::engine::render::{self, Frame, Section};
use crate::php;

/// A PHP string, also when its bytes are not UTF-8. PHP sees the type `string`.
#[derive(Debug)]
pub struct Text(pub Zval);

impl IntoZval for Text {
    const TYPE: DataType = DataType::String;
    const NULLABLE: bool = false;

    fn set_zval(self, out: &mut Zval, _persistent: bool) -> ext_php_rs::error::Result<()> {
        *out = self.0;
        Ok(())
    }
}

impl FromZval<'_> for Text {
    const TYPE: DataType = DataType::String;

    fn from_zval(value: &Zval) -> Option<Self> {
        let value = value.dereference();
        // PHP converts a scalar as well, but not `null` or an array.
        if value.is_null() || value.is_array() {
            return None;
        }
        php::to_string(value).ok().map(Self)
    }
}

// Markup.

/// Text that is already escaped.
#[derive(Default)]
#[php_class]
#[php(name = "Shopware\\PHPExtension\\Twig\\Markup")]
#[php(implements(ce = ce::countable, stub = "\\Countable"))]
#[php(implements(ce = php::json_serializable, stub = "\\JsonSerializable"))]
pub struct Markup {
    text: Zval,
    /// The escaping strategies it is safe for. `None` means all of them.
    strategies: Option<Vec<Bytes>>,
    charset: Charset,
}

/// The name of a charset. `None` for UTF-8.
pub type Charset = Option<Rc<[u8]>>;

pub fn charset(name: &[u8]) -> Charset {
    let name = name.to_ascii_uppercase();
    (name != b"UTF-8" && name != b"UTF8").then(|| name.into())
}

/// The charset of a `Markup`, which keeps the name as it is.
fn own_charset(name: &[u8]) -> Charset {
    (name != b"UTF-8").then(|| name.into())
}

pub fn charset_name(charset: &Charset) -> Zval {
    php::string(charset.as_deref().unwrap_or(b"UTF-8"))
}

impl Clone for Markup {
    fn clone(&self) -> Self {
        Self {
            text: self.text.shallow_clone(),
            strategies: self.strategies.clone(),
            charset: self.charset.clone(),
        }
    }
}

impl Markup {
    pub fn is_safe(&self, strategy: &[u8]) -> bool {
        let covers = |declared: &Bytes| match declared.as_slice() {
            b"all" => true,
            b"html_attr" if matches!(strategy, b"html_attr_relaxed" | b"html") => true,
            b"html_attr_relaxed" if strategy == b"html" => true,
            declared => declared == strategy,
        };
        self.strategies
            .as_ref()
            .is_none_or(|list| list.iter().any(covers))
    }
}

#[php_impl]
impl Markup {
    pub fn __construct(
        content: &Zval,
        charset: &Zval,
        safeStrategies: Option<&ZendHashTable>,
    ) -> PhpResult<Self> {
        let charset = php::bytes(charset).and_then(own_charset);
        let strategies = safeStrategies.map(|list| {
            php::pairs(list)
                .filter_map(|(_, s)| php::bytes(s).map(<[u8]>::to_vec))
                .collect()
        });
        Ok(Self {
            text: php::to_string(content)?,
            strategies,
            charset,
        })
    }

    #[php(name = "__toString")]
    pub fn to_text(&self) -> Text {
        Text(self.text.shallow_clone())
    }

    pub fn count(&self) -> PhpResult<i64> {
        Ok(match &self.charset {
            None => crate::engine::filters::length(&self.text)?,
            Some(charset) => {
                crate::engine::filters::length_with(&self.text, &php::string(charset))?
            }
        })
    }

    pub fn json_serialize(&self) -> Text {
        Text(self.text.shallow_clone())
    }

    pub fn get_charset(&self) -> Text {
        Text(charset_name(&self.charset))
    }

    pub fn is_safe_for(&self, strategy: Text) -> bool {
        self.is_safe(php::bytes(&strategy.0).unwrap_or_default())
    }

    pub fn with_content(&self, content: Text) -> PhpResult<Zval> {
        Ok(object_value(Self {
            text: content.0,
            strategies: self.strategies.clone(),
            charset: self.charset.clone(),
        })?)
    }

    #[php(name = "__serialize")]
    pub fn to_array(&self) -> ZBox<ZendHashTable> {
        let mut data = ZendHashTable::new();
        php::push(&mut data, self.text.shallow_clone());
        if let Some(strategies) = &self.strategies {
            php::push(&mut data, php::list(strategies.iter().map(php::string)));
        } else if self.charset.is_some() {
            php::push(&mut data, php::null());
        }
        if self.charset.is_some() {
            php::push(&mut data, charset_name(&self.charset));
        }
        data
    }

    #[php(name = "__unserialize")]
    pub fn restore(&mut self, data: &ZendHashTable) -> PhpResult<()> {
        self.text = php::to_string(data.get(0i64).unwrap_or(&php::null()))?;
        let strategies = data.get(1i64).and_then(Zval::array).map(|list| {
            php::pairs(list)
                .filter_map(|(_, s)| php::bytes(s).map(<[u8]>::to_vec))
                .collect()
        });
        self.strategies = strategies;
        self.charset = data.get(2i64).and_then(php::bytes).and_then(own_charset);
        Ok(())
    }
}

pub fn markup(text: Vec<u8>, charset: Charset) -> R<Zval> {
    object_value(Markup {
        text: php::string(text),
        strategies: None,
        charset,
    })
}

/// The text of a `Twig\Markup`.
pub fn markup_text(value: &Zval) -> Option<Zval> {
    let markup = class_object::<Markup>(value)?.try_borrow().ok()?;
    Some(markup.text.shallow_clone())
}

/// The text of a `Twig\Markup`, and whether it is safe for the strategy.
pub fn markup_for(value: &Zval, strategy: Option<Strategy>) -> Option<(Zval, bool)> {
    let markup = class_object::<Markup>(value)?.try_borrow().ok()?;
    let is_safe = strategy.is_none_or(|strategy| markup.is_safe(strategy.name().as_bytes()));
    Some((markup.text.shallow_clone(), is_safe))
}

/// The same kind of markup with another text.
pub fn markup_like(value: &Zval, text: Zval) -> R<Zval> {
    let markup = class_object::<Markup>(value).and_then(|m| m.try_borrow().ok());
    let (strategies, charset) = markup
        .map(|m| (m.strategies.clone(), m.charset.clone()))
        .unwrap_or_default();
    object_value(Markup {
        text,
        strategies,
        charset,
    })
}

pub fn object_value<T: RegisteredClass>(value: T) -> R<Zval> {
    ZendClassObject::new(value)
        .into_zval(false)
        .or_else(|_| fail(format!("Could not create a {} object", T::CLASS_NAME)))
}

pub fn class_object<T: RegisteredClass>(value: &Zval) -> Option<&ZendClassObject<T>> {
    ZendClassObject::from_zend_obj(value.object()?)
}

pub fn type_error(message: &str) -> Fail {
    exception("TypeError", message)
}

/// Throws an exception that is not an error of Twig.
pub fn exception(class: &str, message: &str) -> Fail {
    match php::new_object(class, &[php::string(syntax::message(message))]) {
        Ok(exception) => php::throw(exception),
        Err(error) => error,
    }
}

/// What the `EscaperRuntime` uses for the strategies that are built in.
#[php_class]
#[php(name = "Shopware\\PHPExtension\\Twig\\Internal\\Escaper")]
#[php(flags = ext_php_rs::flags::ClassFlags::Final)]
#[php(no_constructor)]
#[derive(Default)]
pub struct Escaper;

#[php_impl]
impl Escaper {
    /// Escapes UTF-8 text. `null` if the strategy is not built in.
    pub fn escape(text: Text, strategy: Text) -> PhpResult<Zval> {
        let name = php::bytes(&strategy.0).unwrap_or_default();
        let Some(strategy) = Strategy::from_name(name) else {
            return Ok(php::null());
        };
        let mut out = Vec::new();
        let text = php::bytes(&text.0).unwrap_or_default();
        crate::engine::escape::escape(strategy, text, &mut out)?;
        Ok(php::string(out))
    }
}

// Sources.

#[php_class]
#[php(name = "Shopware\\PHPExtension\\Twig\\Source")]
#[php(flags = ext_php_rs::flags::ClassFlags::Final)]
#[derive(Default)]
pub struct Source {
    pub code: Zval,
    pub name: Zval,
    /// A `Closure` until the path is needed, if it was made with one.
    pub path: Zval,
}

impl Clone for Source {
    fn clone(&self) -> Self {
        Self {
            code: self.code.shallow_clone(),
            name: self.name.shallow_clone(),
            path: self.path.shallow_clone(),
        }
    }
}

#[php_impl]
impl Source {
    pub fn create_with_lazy_path(code: Text, name: Text, path: &Zval) -> PhpResult<Zval> {
        Ok(object_value(Self {
            code: code.0,
            name: name.0,
            path: php::copy(path),
        })?)
    }

    pub fn __construct(code: &Zval, name: &Zval, path: Option<&Zval>) -> PhpResult<Self> {
        Ok(Self {
            code: php::to_string(code)?,
            name: php::to_string(name)?,
            path: php::to_string(path.unwrap_or(&php::string("")))?,
        })
    }

    pub fn get_code(&self) -> Text {
        Text(self.code.shallow_clone())
    }

    pub fn get_name(&self) -> Text {
        Text(self.name.shallow_clone())
    }

    pub fn get_path(self_: &ZendClassObject<Self>) -> PhpResult<Text> {
        let path = self_.try_borrow()?.path.shallow_clone();
        if !path.is_object() {
            return Ok(Text(path));
        }
        let path = php::to_string(&php::call_value(&path, &[], None)?)?;
        self_.try_borrow_mut()?.path = path.shallow_clone();
        Ok(Text(path))
    }

    #[php(name = "__serialize")]
    pub fn to_array(self_: &ZendClassObject<Self>) -> PhpResult<ZBox<ZendHashTable>> {
        let path = Self::get_path(self_)?.0;
        let this = self_.try_borrow()?;
        let mut data = ZendHashTable::new();
        for part in [this.code.shallow_clone(), this.name.shallow_clone(), path] {
            php::push(&mut data, part);
        }
        Ok(data)
    }

    #[php(name = "__unserialize")]
    pub fn restore(&mut self, data: &ZendHashTable) -> PhpResult<()> {
        let part = |at: i64| php::to_string(data.get(at).unwrap_or(&php::null()));
        (self.code, self.name, self.path) = (part(0)?, part(1)?, part(2)?);
        Ok(())
    }

    /// The column for an offset in bytes, both counted by Twig's rules.
    pub fn get_column(&self, offset: i64) -> Option<i64> {
        let offset = usize::try_from(offset).ok()?;
        let code = php::bytes(&self.code).unwrap_or_default();
        let before = &code[..offset.min(code.len())];
        let line = before
            .rsplit(|&c| c == b'\n' || c == b'\r')
            .next()
            .unwrap_or_default();
        i64::try_from(line.len() + 1).ok()
    }
}

// Arrow functions.

/// An arrow function of a template as a PHP callable.
#[php_class]
#[php(name = "Shopware\\PHPExtension\\Twig\\Arrow")]
#[php(flags = ext_php_rs::flags::ClassFlags::Final)]
#[derive(Default)]
#[php(no_constructor)]
pub struct ArrowFunction {
    env: Zval,
    context: Zval,
    code: Option<Code>,
    /// Made in a sandbox. It must not leave it when PHP calls it later.
    sandboxed: bool,
}

enum Code {
    Arrow(Rc<Arrow>, Frame),
    Section(Rc<Section>),
}

#[php_impl]
impl ArrowFunction {
    pub fn __invoke(self_: &ZendClassObject<Self>, args: &[&Zval]) -> PhpResult<Zval> {
        // The function may call itself, so nothing stays borrowed.
        let this = self_.try_borrow()?;
        let (arrow, frame) = match &this.code {
            Some(Code::Arrow(arrow, frame)) => (arrow, frame),
            Some(Code::Section(section)) => {
                let (env, section) = (this.env.shallow_clone(), section.clone());
                drop(this);
                render::call_section(&env, &section)?;
                return Ok(php::null());
            }
            None => {
                return Err(PhpException::from_message(
                    "The arrow function has no code".to_owned(),
                ));
            }
        };
        let (env, arrow) = (this.env.shallow_clone(), arrow.clone());
        let sandboxed = this.sandboxed;
        let mut frame = frame.place();
        frame.context = this.context.shallow_clone();
        drop(this);
        let args: Vec<Zval> = args.iter().map(|arg| php::copy(arg)).collect();
        Ok(render::call_arrow(
            &env, &arrow, &mut frame, &args, sandboxed,
        )?)
    }
}

/// `Closure`, or an arrow function of a template.
pub fn is_closure(value: &Zval) -> bool {
    class_object::<ArrowFunction>(value).is_some()
        || php::object(value).is_some_and(|o| o.class_name() == "Closure")
}

/// A `Closure` that runs the body of a tag.
pub fn section(env: &Zval, section: Rc<Section>) -> R<Zval> {
    let run = object_value(ArrowFunction {
        env: env.shallow_clone(),
        context: php::null(),
        code: Some(Code::Section(section)),
        sandboxed: false,
    })?;
    php::call_static("Closure", "fromcallable", &[run])
}

/// The context is a field of its own, where the cycle collector finds it.
pub fn arrow(
    env: &Zval,
    context: Zval,
    arrow: Rc<Arrow>,
    frame: Frame,
    sandboxed: bool,
) -> R<Zval> {
    let code = Some(Code::Arrow(arrow, frame));
    object_value(ArrowFunction {
        env: env.shallow_clone(),
        context,
        code,
        sandboxed,
    })
}
