use std::cell::{Cell, RefCell};
use std::ffi::{CString, c_char, c_int};
use std::panic::AssertUnwindSafe;
use std::path::{Path, PathBuf};

use ext_php_rs::convert::FromZval;
use ext_php_rs::flags::DataType;
use ext_php_rs::gc::{GcRoots, GcTrace};
use ext_php_rs::prelude::*;
use ext_php_rs::types::Zval;
use ext_php_rs::zend::{CatchError, try_catch};
use sasso::{CanonicalUrl, CanonicalizeContext, DependencySet, FsImporter, Importer, ImporterError, ImporterResult};

unsafe extern "C" {
    fn php_check_open_basedir_ex(path: *const c_char, warn: c_int) -> c_int;
}

/// A PHP callable that is kept for later calls
pub struct ImportCallback(Zval);

impl FromZval<'_> for ImportCallback {
    const TYPE: DataType = DataType::Callable;

    fn from_zval(zval: &Zval) -> Option<Self> {
        zval.is_callable().then(|| Self(zval.shallow_clone()))
    }
}

// SAFETY: reports the only PHP value of the struct, once.
unsafe impl GcTrace for ImportCallback {
    unsafe fn gc_trace(&self, roots: &mut GcRoots) {
        unsafe { self.0.gc_trace(roots) };
    }
}

/// What the importer collected during a compilation
pub struct ImportOutcome {
    pub loaded_files: Vec<String>,
    pub bailed_out: bool,
}

/// Resolves imports like dart-sass: relative to the containing file, then the PHP callback, then the
/// load paths.
pub struct PhpImporter<'a> {
    entry: Option<&'a Path>,
    load_paths: &'a [PathBuf],
    callback: Option<&'a ImportCallback>,
    dependencies: DependencySet,
    files: FsImporter,
    loaded_files: RefCell<Vec<String>>,
    bailed_out: Cell<bool>,
}

impl<'a> PhpImporter<'a> {
    pub fn new(
        entry: Option<&'a Path>,
        load_paths: &'a [PathBuf],
        callback: Option<&'a ImportCallback>,
        dependencies: DependencySet,
        loaded_files: Vec<String>,
    ) -> Self {
        Self {
            entry,
            load_paths,
            callback,
            dependencies,
            files: FsImporter::new(Vec::new()),
            loaded_files: RefCell::new(loaded_files),
            bailed_out: Cell::new(false),
        }
    }

    pub fn finish(self) -> ImportOutcome {
        ImportOutcome {
            loaded_files: self.loaded_files.into_inner(),
            bailed_out: self.bailed_out.get(),
        }
    }

    /// Looks up `url` relative to `directory`, including partials, extensions and index files
    fn find_in(
        &self,
        directory: &Path,
        url: &str,
        ctx: &CanonicalizeContext<'_>,
    ) -> Result<Option<CanonicalUrl>, ImporterError> {
        // FsImporter resolves against the directory of the containing file, so name any file in it
        let sibling = CanonicalUrl::new(directory.join("_").to_string_lossy());

        self.files.canonicalize(
            url,
            &CanonicalizeContext {
                from_import: ctx.from_import,
                containing_url: Some(&sibling),
            },
        )
    }

    fn call(&self, callback: &ImportCallback, url: &str, containing: Option<&str>) -> Result<Option<String>, ImporterError> {
        // A fatal error in PHP jumps out of the current call. Stop it here, as skipping the frames of
        // the compiler would leave its state broken. It continues after the compiler returned.
        let result = try_catch(AssertUnwindSafe(|| {
            ZendCallable::new(&callback.0)?.try_call(vec![&url, &containing])
        }));

        let value = match result {
            Ok(Ok(value)) => value,
            Ok(Err(e)) => return Err(error(format!("The importer failed: {e}"))),
            Err(e) => {
                self.bailed_out.set(matches!(e, CatchError::Bailout));
                return Err(error(format!("The importer failed: {e}")));
            }
        };

        if value.is_null() {
            return Ok(None);
        }

        match value.str() {
            Some(path) => Ok(Some(path.to_owned())),
            None => Err(error(format!(
                "The importer must return a string or null, {} returned",
                value.get_type()
            ))),
        }
    }
}

impl Importer for PhpImporter<'_> {
    fn canonicalize(&self, url: &str, ctx: &CanonicalizeContext<'_>) -> Result<Option<CanonicalUrl>, ImporterError> {
        // A source without a path has a placeholder as containing URL. Nothing is relative to it.
        let containing = ctx
            .containing_url
            .map(CanonicalUrl::as_str)
            .filter(|c| self.entry.is_some() || Path::new(c).is_absolute());

        if let Some(containing) = containing {
            let directory = Path::new(containing).parent().unwrap_or(Path::new(""));
            if let Some(found) = self.find_in(directory, url, ctx)? {
                if self.dependencies.is_dependency(containing) {
                    self.dependencies.mark(found.as_str());
                }
                return Ok(Some(found));
            }
        }

        if let Some(callback) = self.callback
            && let Some(path) = self.call(callback, url, containing)?
        {
            let found = self
                .find_in(Path::new(""), &path, ctx)?
                .ok_or_else(|| error(format!("The importer returned \"{path}\" for \"{url}\", but it does not exist")))?;
            self.dependencies.mark(found.as_str());
            return Ok(Some(found));
        }

        for load_path in self.load_paths {
            if let Some(found) = self.find_in(load_path, url, ctx)? {
                self.dependencies.mark(found.as_str());
                return Ok(Some(found));
            }
        }

        Ok(None)
    }

    fn load(&self, canonical: &CanonicalUrl) -> Result<Option<ImporterResult>, ImporterError> {
        let file = read_file(Path::new(canonical.as_str())).map_err(error)?;

        let mut loaded = self.loaded_files.borrow_mut();
        if !loaded.iter().any(|f| f == canonical.as_str()) {
            loaded.push(canonical.as_str().to_owned());
        }

        Ok(Some(file))
    }
}

fn error(message: String) -> ImporterError {
    ImporterError { message }
}

/// Reads a stylesheet, honoring the `open_basedir` setting of PHP
pub fn read_file(path: &Path) -> Result<ImporterResult, String> {
    let c_path = CString::new(path.as_os_str().as_encoded_bytes())
        .map_err(|_| "Cannot read a path that contains a NUL byte".to_owned())?;

    // SAFETY: `c_path` is NUL-terminated and outlives the call.
    if unsafe { php_check_open_basedir_ex(c_path.as_ptr(), 0) } != 0 {
        return Err(format!("Cannot read {}: open_basedir restriction in effect", path.display()));
    }

    let contents = std::fs::read_to_string(path).map_err(|e| format!("Cannot read {}: {e}", path.display()))?;
    let syntax = match path.extension().and_then(|e| e.to_str()) {
        Some(e) if e.eq_ignore_ascii_case("sass") => sasso::Syntax::Sass,
        Some(e) if e.eq_ignore_ascii_case("css") => sasso::Syntax::Css,
        _ => sasso::Syntax::Scss,
    };

    Ok(ImporterResult {
        contents,
        syntax,
        source_map_url: None,
    })
}
