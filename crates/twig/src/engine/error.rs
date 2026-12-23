//! Failures of the engine and the exceptions they become.

use ext_php_rs::exception::PhpException;
use ext_php_rs::types::Zval;
use ext_php_rs::zend::ExecutorGlobals;

use crate::classes::values::{Source, object_value};
use crate::engine::filters::method;
use crate::engine::ir::Template;
use crate::php;
use syntax::message;

pub type R<T> = Result<T, Fail>;

#[derive(Debug, Clone, Copy, PartialEq, Eq)]
pub enum Class {
    Syntax,
    Loader,
    Runtime,
    Security,
    NotAllowedTag,
    NotAllowedFilter,
    NotAllowedFunction,
    NotAllowedTest,
    NotAllowedMethod,
    NotAllowedProperty,
}

const ERROR: &str = "Shopware\\PHPExtension\\Twig\\Error\\Error";

impl Class {
    pub fn name(self) -> &'static str {
        match self {
            Self::Syntax => "Shopware\\PHPExtension\\Twig\\Error\\SyntaxError",
            Self::Loader => "Shopware\\PHPExtension\\Twig\\Error\\LoaderError",
            Self::Runtime => "Shopware\\PHPExtension\\Twig\\Error\\RuntimeError",
            Self::Security => "Shopware\\PHPExtension\\Twig\\Sandbox\\SecurityError",
            Self::NotAllowedTag => {
                "Shopware\\PHPExtension\\Twig\\Sandbox\\SecurityNotAllowedTagError"
            }
            Self::NotAllowedFilter => {
                "Shopware\\PHPExtension\\Twig\\Sandbox\\SecurityNotAllowedFilterError"
            }
            Self::NotAllowedFunction => {
                "Shopware\\PHPExtension\\Twig\\Sandbox\\SecurityNotAllowedFunctionError"
            }
            Self::NotAllowedTest => {
                "Shopware\\PHPExtension\\Twig\\Sandbox\\SecurityNotAllowedTestError"
            }
            Self::NotAllowedMethod => {
                "Shopware\\PHPExtension\\Twig\\Sandbox\\SecurityNotAllowedMethodError"
            }
            Self::NotAllowedProperty => {
                "Shopware\\PHPExtension\\Twig\\Sandbox\\SecurityNotAllowedPropertyError"
            }
        }
    }
}

/// Where an error happened.
#[derive(Debug)]
struct Place {
    /// `Twig\Source`
    source: Zval,
    line: u32,
}

#[derive(Debug)]
pub struct Raise {
    pub class: Class,
    pub message: String,
    /// What a sandbox did not allow. The constructors of its errors take it.
    pub denied: Vec<String>,
    /// Only the parser knows it.
    pub column: Option<u32>,
    place: Option<Place>,
}

#[derive(Debug)]
pub enum Fail {
    /// PHP has a pending exception.
    Thrown,
    /// PHP has a pending exception that names the template and the line.
    Placed,
    Raise(Box<Raise>),
}

/// A runtime error at the current line.
pub fn fail<T>(message: impl Into<String>) -> R<T> {
    fail_as(Class::Runtime, message)
}

/// An error of another class at the current line.
pub fn fail_as<T>(class: Class, message: impl Into<String>) -> R<T> {
    fail_denied(class, message, Vec::new())
}

pub fn fail_denied<T>(class: Class, message: impl Into<String>, denied: Vec<String>) -> R<T> {
    Err(Fail::Raise(Box::new(Raise {
        class,
        message: message.into(),
        denied,
        column: None,
        place: None,
    })))
}

pub fn source_object(code: &Zval, name: &[u8], path: &Zval) -> R<Zval> {
    object_value(Source {
        code: php::copy(code),
        name: php::string(name),
        path: php::copy(path),
    })
}

impl Fail {
    pub fn syntax(message: String) -> Self {
        let class = Class::Syntax;
        Fail::Raise(Box::new(Raise {
            class,
            message,
            denied: Vec::new(),
            column: None,
            place: None,
        }))
    }

    /// Like [`Self::at`], but not for exceptions of PHP. Those belong to the
    /// line of the statement.
    pub fn raised_at(self, template: &Template, line: u32) -> Self {
        match self {
            Fail::Raise(_) => self.at(template, line),
            thrown => thrown,
        }
    }

    /// Adds the template and line, unless an inner template did so before.
    pub fn at(self, template: &Template, line: u32) -> Self {
        self.placed(&template.source, &template.name, &template.path, line)
    }

    pub fn placed(self, code: &Zval, name: &[u8], path: &Zval, line: u32) -> Self {
        match self {
            Fail::Raise(mut raise) => {
                if raise.place.is_none() {
                    match source_object(code, name, path) {
                        Ok(source) => raise.place = Some(Place { source, line }),
                        Err(error) => return error,
                    }
                }
                Fail::Raise(raise)
            }
            Fail::Thrown => match source_object(code, name, path) {
                Ok(source) => place_exception(source, line).err().unwrap_or(Fail::Placed),
                Err(error) => error,
            },
            placed => placed,
        }
    }

    /// Makes an exception of PHP that ended a compilation the cause of a syntax
    /// error. An `Error` of PHP stays as it is.
    pub fn while_compiling(self, code: &[u8], name: &[u8], path: &[u8]) -> Self {
        if !matches!(self, Fail::Thrown) {
            return self;
        }
        let Some(exception) = php::take_exception() else {
            return self;
        };
        let is_plain = php::object(&exception).is_some_and(|e| {
            e.is_a_named(&php::string("Exception")) && !e.is_a_named(&php::string(ERROR))
        });
        if !is_plain {
            return php::throw(exception);
        }
        let error = || {
            let message = method(&exception, "getmessage", &[])?;
            let message = [
                b"An exception has been thrown during the compilation of a template (\"",
                php::bytes(&message).unwrap_or_default(),
                b"\").",
            ]
            .concat();
            let source = source_object(&php::string(code), name, &php::string(path))?;
            let args = [
                php::string(message),
                php::int(-1),
                source,
                php::copy(&exception),
            ];
            php::new_object(Class::Syntax.name(), &args)
        };
        match error() {
            Ok(error) => php::throw(error),
            Err(error) => error,
        }
    }

    /// If this is a loader error, consumes it.
    pub fn is_missing_template(&self) -> bool {
        self.take_if(Class::Loader)
    }

    /// If this is an error of a class, consumes it.
    pub fn take_if(&self, class: Class) -> bool {
        match self {
            Fail::Raise(raise) => raise.class == class,
            Fail::Thrown | Fail::Placed => {
                let Some(exception) = php::take_exception() else {
                    return false;
                };
                let class = php::string(class.name());
                let is_it = php::object(&exception).is_some_and(|e| e.is_a_named(&class));
                if !is_it {
                    php::throw(exception);
                }
                is_it
            }
        }
    }

    /// Leaves a pending exception in any case.
    pub fn throw(self) {
        let error = match self {
            Fail::Thrown | Fail::Placed => return,
            Fail::Raise(raise) => raise.exception(),
        };
        match error {
            Ok(exception) => drop(php::throw(exception)),
            Err(Fail::Raise(raise)) => {
                // Not even the class of the error could be loaded.
                PhpException::from_message(raise.message.replace('\0', "\\0")).throw();
            }
            Err(_) => {}
        }
    }
}

/// The line in an error of Twig, which is -1 if it belongs to none.
fn line_number(line: u32) -> Zval {
    php::int(match line {
        0 => -1,
        line => line.into(),
    })
}

impl Raise {
    fn exception(mut self) -> R<Zval> {
        // As in the messages of Twig, which puts the place before it.
        if !self.message.ends_with(['.', '?', '!']) {
            self.message.push('.');
        }
        let mut args = vec![php::string(message(&self.message))];
        if self.denied.is_empty() {
            if let Some(place) = self.place {
                args.extend([line_number(place.line), place.source]);
                if let Some(column) = self.column {
                    args.extend([php::null(), php::int(column.into())]);
                }
            }
            return php::new_object(self.class.name(), &args);
        }
        args.extend(self.denied.iter().map(|name| php::string(message(name))));
        let exception = php::new_object(self.class.name(), &args)?;
        if let (Some(place), Some(object)) = (self.place, php::object(&exception)) {
            php::call_method(object, "setsourcecontext", &[place.source])?;
            php::call_method(object, "settemplateline", &[line_number(place.line)])?;
        }
        Ok(exception)
    }
}

/// Does what Twig does with an exception that leaves a template: an error of
/// Twig learns its place, and any other becomes the cause of a runtime error.
fn place_exception(source: Zval, line: u32) -> R<()> {
    // `exit` is not an exception that anyone may see.
    let Some(exception) = php::take_exception() else {
        return Ok(());
    };
    let line = line_number(line);
    let Some(object) = php::object(&exception) else {
        return Ok(());
    };
    if object.is_a_named(&php::string(ERROR)) {
        let get = |name| Ok::<_, Fail>(php::call_method(object, name, &[])?.unwrap_or_default());
        if get("getsourcecontext")?.is_null() {
            php::call_method(object, "setsourcecontext", &[source])?;
        }
        if get("gettemplateline")?.long() == Some(-1) {
            php::call_method(object, "settemplateline", &[line])?;
        }
        php::throw(exception);
        return Ok(());
    }
    let message = php::call_method(object, "getmessage", &[])?.unwrap_or_default();
    let message = [
        b"An exception has been thrown during the rendering of a template (\"",
        php::bytes(&message).unwrap_or_default(),
        b"\").",
    ]
    .concat();
    let args = [php::string(message), line, source, php::copy(&exception)];
    php::throw(php::new_object(Class::Runtime.name(), &args)?);
    Ok(())
}

impl From<Fail> for PhpException {
    fn from(fail: Fail) -> Self {
        fail.throw();
        debug_assert!(ExecutorGlobals::has_exception());
        // Throwing keeps an exception that is already pending.
        PhpException::from_message(String::new())
    }
}
