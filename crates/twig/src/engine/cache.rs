//! Compiled templates that stay in memory between requests.
//!
//! Each PHP process, or each thread of a threaded PHP, has its own. An entry is
//! used only for a template with the same name and source text, in an
//! environment with the same extensions, and only while the PHP files that were
//! read for it are the same. So nothing in it can be out of date.
//!
//! PHP may hold strings of a template until the end of the request, see
//! [`crate::php::Strings`]. So entries are dropped only when a request starts.

use std::cell::RefCell;
use std::collections::{HashMap, HashSet};
use std::rc::Rc;
use std::time::SystemTime;

use syntax::ast::{Bytes, Strategy};

use crate::engine::ir::Template;
use crate::php;

#[derive(Clone, PartialEq, Eq, Hash)]
pub struct Key {
    /// Stands for the extensions of the environment, see [`engine`].
    engine: usize,
    strategy: Option<Strategy>,
    scopes: Vec<Bytes>,
    name: Bytes,
}

impl Key {
    pub fn new(engine: usize, strategy: Option<Strategy>, scopes: &[Bytes], name: &[u8]) -> Self {
        Self {
            engine,
            strategy,
            scopes: scopes.to_vec(),
            name: name.to_vec(),
        }
    }
}

/// The time and size of a file. `None` if they are not known.
pub type Stamp = Option<(SystemTime, u64)>;

/// What changes whenever a file does: its device, inode, size, and the times of
/// the last changes to its text and its inode.
pub type SourceStamp = [i64; 7];

/// Identifies the current text of a file, to be called before it is read.
/// `None` if the file changed so recently that another change could have the
/// same times.
#[cfg(unix)]
pub fn source_stamp(path: &[u8]) -> Option<SourceStamp> {
    use std::os::unix::fs::MetadataExt;
    const SETTLED: i64 = 2;
    let file = std::fs::metadata(str::from_utf8(path).ok()?).ok()?;
    let now = SystemTime::now()
        .duration_since(SystemTime::UNIX_EPOCH)
        .ok()?;
    let is_settled =
        file.mtime().max(file.ctime()) + SETTLED < i64::try_from(now.as_secs()).ok()?;
    is_settled.then_some([
        file.dev().cast_signed(),
        file.ino().cast_signed(),
        file.size().cast_signed(),
        file.mtime(),
        file.mtime_nsec(),
        file.ctime(),
        file.ctime_nsec(),
    ])
}

#[cfg(not(unix))]
pub fn source_stamp(_: &[u8]) -> Option<SourceStamp> {
    None
}

struct Entry {
    code: Box<[u8]>,
    path: Box<[u8]>,
    /// Of the file `path`, if a loader is known to read just that.
    source: Option<SourceStamp>,
    compiled: Rc<Template>,
    /// The PHP files of the callables it uses.
    files: Vec<(Bytes, Stamp)>,
    size: usize,
    /// The last request that used it.
    used: u64,
}

struct Store {
    request: u64,
    limit: usize,
    size: usize,
    next_engine: usize,
    engines: HashMap<Bytes, usize>,
    /// Engines without anything that only templates compiled to PHP can have.
    native: HashSet<usize>,
    entries: HashMap<Key, Entry>,
    /// Entries that were replaced during this request.
    replaced: Vec<Entry>,
    slots: HashMap<(u8, Bytes), usize>,
    /// Files seen in this request, whose code cannot change until the next.
    stamps: HashMap<Bytes, Stamp>,
}

impl Store {
    fn stamp(&mut self, path: &[u8]) -> Stamp {
        if let Some(stamp) = self.stamps.get(path) {
            return *stamp;
        }
        let file = str::from_utf8(path)
            .ok()
            .and_then(|path| std::fs::metadata(path).ok());
        let stamp = file.and_then(|file| Some((file.modified().ok()?, file.len())));
        self.stamps.insert(path.to_vec(), stamp);
        stamp
    }

    /// The template of an entry, unless PHP files it depends on have changed.
    fn current(&mut self, key: &Key) -> Option<Rc<Template>> {
        let files = self.entries.get(key)?.files.clone();
        if files.iter().any(|(path, stamp)| self.stamp(path) != *stamp) {
            return None;
        }
        let used = self.request;
        let entry = self.entries.get_mut(key)?;
        entry.used = used;
        Some(entry.compiled.clone())
    }
}

const DEFAULT_LIMIT: usize = 64 * 1024 * 1024;
/// Every engine is a different set of extensions. Real programs have few.
const MAX_ENGINES: usize = 256;

thread_local! {
    static STORE: RefCell<Store> = RefCell::new(Store {
        request: 0,
        limit: DEFAULT_LIMIT,
        size: 0,
        next_engine: 0,
        engines: HashMap::new(),
        native: HashSet::new(),
        entries: HashMap::new(),
        replaced: Vec::new(),
        slots: HashMap::new(),
        stamps: HashMap::new(),
    });
}

/// Frees what the last request replaced, and what was not used for long.
pub fn start_request(limit: Option<usize>) {
    STORE.with_borrow_mut(|store| {
        store.request += 1;
        store.stamps.clear();
        store.limit = limit.unwrap_or(DEFAULT_LIMIT);
        for old in std::mem::take(&mut store.replaced) {
            store.size -= old.size;
        }
        if store.engines.len() > MAX_ENGINES {
            store.engines.clear();
            store.native.clear();
            store.entries.clear();
            store.size = 0;
        }
        if store.size > store.limit {
            let mut by_age: Vec<_> = store
                .entries
                .iter()
                .map(|(key, e)| (e.used, e.size, key.clone()))
                .collect();
            by_age.sort_unstable_by_key(|(used, ..)| *used);
            for (_, size, key) in by_age {
                if store.size <= store.limit / 4 * 3 {
                    break;
                }
                store.entries.remove(&key);
                store.size -= size;
            }
        }
    });
    php::free_strings();
}

/// Whether another template may stay in memory. Without room, templates belong
/// to the environment only and are freed with it.
pub fn has_room() -> bool {
    STORE.with_borrow(|store| store.size < store.limit)
}

/// The number of a set of extensions, which is never used for another one.
pub fn engine(signature: Bytes) -> usize {
    STORE.with_borrow_mut(|store| {
        let next = store.next_engine;
        let engine = *store.engines.entry(signature).or_insert(next);
        if engine == next {
            store.next_engine += 1;
        }
        engine
    })
}

/// Whether [`set_native`] was called for this engine.
pub fn is_native(engine: usize) -> bool {
    STORE.with_borrow(|store| store.native.contains(&engine))
}

pub fn set_native(engine: usize) {
    STORE.with_borrow_mut(|store| store.native.insert(engine));
}

pub fn stamp(path: &[u8]) -> Stamp {
    STORE.with_borrow_mut(|store| store.stamp(path))
}

/// Forgets a template, so that it is compiled again.
pub fn remove(name: &[u8]) {
    STORE.with_borrow_mut(|store| {
        let Store {
            entries, replaced, ..
        } = store;
        // Still counted, because they are freed only later.
        replaced.extend(
            entries
                .extract_if(|key, _| key.name == name)
                .map(|(_, entry)| entry),
        );
    });
}

/// Finds the entry of a template with this text.
pub fn find(
    key: &Key,
    code: &[u8],
    path: &[u8],
    source: Option<SourceStamp>,
) -> Option<Rc<Template>> {
    STORE.with_borrow_mut(|store| {
        let entry = store.entries.get_mut(key)?;
        if *entry.code != *code || *entry.path != *path {
            return None;
        }
        entry.source = source;
        store.current(key)
    })
}

/// Finds the entry of a template that is read from a file, without its text.
pub fn find_file(key: &Key, path: &[u8], source: SourceStamp) -> Option<Rc<Template>> {
    STORE.with_borrow_mut(|store| {
        let entry = store.entries.get(key)?;
        if entry.source != Some(source) || *entry.path != *path {
            return None;
        }
        store.current(key)
    })
}

pub fn add(
    key: Key,
    code: &[u8],
    path: &[u8],
    source: Option<SourceStamp>,
    files: Vec<Bytes>,
    compiled: Rc<Template>,
) {
    // Measured: the compiled form takes about ten times the space of the text.
    let size = 256 + path.len() + code.len() * 12;
    STORE.with_borrow_mut(|store| {
        let files = files
            .into_iter()
            .map(|file| (file.clone(), store.stamp(&file)))
            .collect();
        let (code, path, used) = (code.into(), path.into(), store.request);
        store.size += size;
        if let Some(old) = store.entries.insert(
            key,
            Entry {
                code,
                path,
                source,
                compiled,
                files,
                size,
                used,
            },
        ) {
            // Still counted, because it is freed only later.
            store.replaced.push(old);
        }
    });
}

/// The index of a callable, the same in all environments.
pub fn slot(kind: u8, name: &[u8]) -> usize {
    STORE.with_borrow_mut(|store| {
        let next = store.slots.len();
        *store.slots.entry((kind, name.to_vec())).or_insert(next)
    })
}
