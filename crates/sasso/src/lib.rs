#![cfg_attr(windows, feature(abi_vectorcall))]
// Constructor parameters are camelCase, as PHP callers use them as named arguments
#![allow(non_snake_case)]

use std::cell::RefCell;
use std::path::{Path, PathBuf};
use std::rc::Rc;

use ext_php_rs::convert::{IntoZval, StubLiteral};
use ext_php_rs::flags::ClassFlags;
use ext_php_rs::prelude::*;
use ext_php_rs::types::ZendClassObject;
use ext_php_rs::zend::{ExecutorGlobals, bailout, ce};
use sasso::{DependencySet, Options, WarnEvent, WarnKind};

mod importer;

use importer::{ImportCallback, PhpImporter, read_file};

/// How the generated CSS is formatted
#[php_enum]
#[php(name = "Shopware\\PHPExtension\\Sasso\\OutputStyle")]
#[derive(Clone, Copy)]
pub enum OutputStyle {
    /// Human-readable, indented CSS
    #[php(value = "expanded")]
    Expanded,
    /// Minified CSS
    #[php(value = "compressed")]
    Compressed,
}

impl From<OutputStyle> for sasso::OutputStyle {
    fn from(style: OutputStyle) -> Self {
        match style {
            OutputStyle::Expanded => Self::Expanded,
            OutputStyle::Compressed => Self::Compressed,
        }
    }
}

impl StubLiteral for OutputStyle {
    fn stub_literal(&self) -> String {
        let case = match self {
            Self::Expanded => "Expanded",
            Self::Compressed => "Compressed",
        };
        format!("\\Shopware\\PHPExtension\\Sasso\\OutputStyle::{case}")
    }
}

/// The syntax a stylesheet is written in
#[php_enum]
#[php(name = "Shopware\\PHPExtension\\Sasso\\Syntax")]
#[derive(Clone, Copy)]
pub enum Syntax {
    /// SCSS, with braces and semicolons
    #[php(value = "scss")]
    Scss,
    /// The indented syntax of `.sass` files
    #[php(value = "sass")]
    Sass,
    /// Plain CSS, Sass features are rejected
    #[php(value = "css")]
    Css,
}

impl From<Syntax> for sasso::Syntax {
    fn from(syntax: Syntax) -> Self {
        match syntax {
            Syntax::Scss => Self::Scss,
            Syntax::Sass => Self::Sass,
            Syntax::Css => Self::Css,
        }
    }
}

impl StubLiteral for Syntax {
    fn stub_literal(&self) -> String {
        let case = match self {
            Self::Scss => "Scss",
            Self::Sass => "Sass",
            Self::Css => "Css",
        };
        format!("\\Shopware\\PHPExtension\\Sasso\\Syntax::{case}")
    }
}

/// Thrown when a stylesheet cannot be compiled
///
/// `getMessage()` returns the full diagnostic, including a source snippet and the Sass stack trace.
#[php_class]
#[php(name = "Shopware\\PHPExtension\\Sasso\\SassoException")]
#[php(extends(ce = ce::exception, stub = "\\Exception"))]
#[php(no_constructor)]
#[derive(Default)]
pub struct SassoException {
    sass_message: String,
    sass_line: Option<i64>,
    sass_column: Option<i64>,
}

#[php_impl]
impl SassoException {
    /// The error message without source snippet and stack trace
    #[php(getter)]
    pub fn get_sass_message(&self) -> String {
        self.sass_message.clone()
    }

    /// The line in the stylesheet, starting at 1, or null when unknown
    #[php(getter)]
    pub fn get_sass_line(&self) -> Option<i64> {
        self.sass_line
    }

    /// The column in the stylesheet, starting at 1, or null when unknown
    #[php(getter)]
    pub fn get_sass_column(&self) -> Option<i64> {
        self.sass_column
    }
}

impl SassoException {
    /// Builds the PHP exception. A PHP exception that is already pending, for example one thrown by
    /// the import callback, keeps propagating instead.
    fn create(message: String, error: Self) -> PhpException {
        let fallback = PhpException::from_message(message.clone());
        if ExecutorGlobals::has_exception() {
            return fallback;
        }

        let Ok(object) = ZendClassObject::new(error).into_zval(false) else {
            return fallback;
        };
        // Exception::__construct() sets the protected message property
        let constructed = object
            .object()
            .is_some_and(|o| o.try_call_method("__construct", vec![&message]).is_ok());

        if constructed { fallback.with_object(object) } else { fallback }
    }

    fn from_message(message: String) -> PhpException {
        let error = Self {
            sass_message: message.clone(),
            ..Self::default()
        };
        Self::create(message, error)
    }

    fn from_error(error: &sasso::Error) -> PhpException {
        // sasso uses 0 for an unknown position
        let position = |value: usize| i64::try_from(value).ok().filter(|v| *v > 0);

        Self::create(
            error.to_string(),
            Self {
                sass_message: error.message.clone(),
                sass_line: position(error.line),
                sass_column: position(error.col),
            },
        )
    }
}

/// The outcome of a successful compilation
#[php_class]
#[php(name = "Shopware\\PHPExtension\\Sasso\\CompileResult")]
#[php(flags = ClassFlags::Final)]
pub struct CompileResult {
    css: String,
    source_map: Option<String>,
    loaded_files: Vec<String>,
    warnings: Vec<String>,
    debug_messages: Vec<String>,
}

#[php_impl]
impl CompileResult {
    /// The generated CSS
    #[php(getter)]
    pub fn get_css(&self) -> String {
        self.css.clone()
    }

    /// The source map as JSON, or null when source maps are disabled
    #[php(getter)]
    pub fn get_source_map(&self) -> Option<String> {
        self.source_map.clone()
    }

    /// Absolute paths of all files read during the compilation, for example to invalidate a cache
    #[php(getter)]
    pub fn get_loaded_files(&self) -> Vec<String> {
        self.loaded_files.clone()
    }

    /// Formatted `@warn` messages and deprecation warnings
    #[php(getter)]
    pub fn get_warnings(&self) -> Vec<String> {
        self.warnings.clone()
    }

    /// Formatted `@debug` messages
    #[php(getter)]
    pub fn get_debug_messages(&self) -> Vec<String> {
        self.debug_messages.clone()
    }
}

/// Sasso - A fast Sass compiler, compatible with dart-sass
///
/// Example usage:
/// ```php
/// $sasso = new Sasso(loadPaths: ['node_modules'], style: OutputStyle::Compressed);
/// $css = $sasso->compileFile('theme.scss')->css;
/// ```
#[php_class]
#[php(name = "Shopware\\PHPExtension\\Sasso\\Sasso")]
#[php(flags = ClassFlags::Final)]
pub struct Sasso {
    load_paths: Vec<PathBuf>,
    style: OutputStyle,
    source_map: bool,
    source_map_include_sources: bool,
    importer: Option<ImportCallback>,
    quiet_deps: bool,
    silence_deprecations: Vec<String>,
}

#[php_impl]
impl Sasso {
    /// Create a new compiler. It can be reused for any number of compilations.
    ///
    /// - `loadPaths`: directories searched for `@use`, `@forward` and `@import`
    /// - `style`: format of the generated CSS
    /// - `sourceMap`: generate a source map
    /// - `sourceMapIncludeSources`: embed the content of all sources in the source map
    /// - `importer`: `function (string $url, ?string $containingFile): ?string`, called for a URL that is
    ///   not found next to the current file, before the load paths. Returns the path of the stylesheet to
    ///   load, or null to continue with the load paths. The path can omit the extension and the leading
    ///   underscore of partials.
    /// - `quietDeps`: hide deprecation warnings of files found by the importer or a load path
    /// - `silenceDeprecations`: ids of deprecations to hide, for example `import`
    #[php(defaults(
        loadPaths = Vec::<String>::new(),
        style = OutputStyle::Expanded,
        sourceMap = false,
        sourceMapIncludeSources = false,
        quietDeps = false,
        silenceDeprecations = Vec::<String>::new()
    ))]
    pub fn __construct(
        loadPaths: Vec<String>,
        style: OutputStyle,
        sourceMap: bool,
        sourceMapIncludeSources: bool,
        importer: Option<ImportCallback>,
        quietDeps: bool,
        silenceDeprecations: Vec<String>,
    ) -> Self {
        Self {
            load_paths: loadPaths.into_iter().map(PathBuf::from).collect(),
            style,
            source_map: sourceMap,
            source_map_include_sources: sourceMapIncludeSources,
            importer,
            quiet_deps: quietDeps,
            silence_deprecations: silenceDeprecations,
        }
    }

    /// Compile a stylesheet file, the syntax is detected by its extension
    ///
    /// Throws a SassoException when the file cannot be read or compiled
    pub fn compile_file(&self, path: String) -> PhpResult<CompileResult> {
        let absolute = std::path::absolute(&path)
            .map_err(|e| SassoException::from_message(format!("Cannot read {path}: {e}")))?;
        let file = read_file(&absolute).map_err(SassoException::from_message)?;
        let url = absolute.to_string_lossy().into_owned();

        self.compile(&file.contents, file.syntax, Some(&url), vec![url.clone()])
    }

    /// Compile a stylesheet from a string
    ///
    /// `path` is the file the source belongs to. It is used in error messages and source maps, and
    /// relative imports are resolved against its directory. The file does not have to exist.
    ///
    /// Throws a SassoException when the source cannot be compiled
    #[php(defaults(syntax = Syntax::Scss))]
    pub fn compile_string(&self, source: &str, syntax: Syntax, path: Option<String>) -> PhpResult<CompileResult> {
        self.compile(source, syntax.into(), path.as_deref(), Vec::new())
    }
}

#[derive(Default)]
struct Messages {
    warnings: Vec<String>,
    debug: Vec<String>,
}

impl Sasso {
    fn compile(
        &self,
        source: &str,
        syntax: sasso::Syntax,
        url: Option<&str>,
        loaded_files: Vec<String>,
    ) -> PhpResult<CompileResult> {
        let dependencies = DependencySet::default();
        let importer = PhpImporter::new(
            url.map(Path::new),
            &self.load_paths,
            self.importer.as_ref(),
            dependencies.clone(),
            loaded_files,
        );
        let messages = Rc::new(RefCell::new(Messages::default()));

        let result = {
            let collected = Rc::clone(&messages);
            let mut options = Options::new()
                .with_style(self.style.into())
                .with_syntax(syntax)
                .with_importer(&importer)
                .with_anonymous_diagnostics(true)
                .with_source_map_include_sources(self.source_map_include_sources)
                .with_silenced_deprecations(&self.silence_deprecations)
                // Without a handler, sasso prints to stderr
                .with_warn_handler(Rc::new(move |event: &WarnEvent<'_>| {
                    let mut messages = collected.borrow_mut();
                    let formatted = event.formatted.trim_end().to_owned();
                    match event.kind {
                        WarnKind::Warn => messages.warnings.push(formatted),
                        WarnKind::Debug => messages.debug.push(formatted),
                    }
                }));
            if let Some(url) = url {
                options = options.with_url(url);
            }
            if self.quiet_deps {
                options = options.with_quiet_deps(dependencies);
            }

            if self.source_map {
                sasso::compile_with_source_map(source, &options).map(|r| (r.css, Some(r.source_map.to_json())))
            } else {
                sasso::compile(source, &options).map(|css| (css, None))
            }
        };

        let outcome = importer.finish();
        let messages = messages.take();

        if outcome.bailed_out {
            drop((result, outcome, messages));
            // SAFETY: continues the fatal error that the import callback raised. The compiler has
            // returned and its state is dropped.
            unsafe { bailout() }
        }

        // An exception thrown by the callback takes precedence, even if sasso recovered from the import
        if ExecutorGlobals::has_exception() {
            return Err(PhpException::from_message(String::new()));
        }

        let (css, source_map) = result.map_err(|e| SassoException::from_error(&e))?;

        Ok(CompileResult {
            css,
            source_map,
            loaded_files: outcome.loaded_files,
            warnings: messages.warnings,
            debug_messages: messages.debug,
        })
    }
}

/// Adds the classes to the extension.
pub fn register(module: ModuleBuilder) -> ModuleBuilder {
    module
        .enumeration::<OutputStyle>()
        .enumeration::<Syntax>()
        .class::<CompileResult>()
        .class::<SassoException>()
        .class::<Sasso>()
}
