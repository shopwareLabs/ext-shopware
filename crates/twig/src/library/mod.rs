//! The classes of `library.php` and `compiler.php`, each as a piece of code of
//! its own. Compiling all of them takes PHP longer than rendering a page.

use std::collections::HashMap;
use std::fmt::Write;
use std::sync::OnceLock;

/// The large file with the compiler comes last. It is not even split unless a
/// program needs it, so what every environment uses belongs into the first.
const FILES: [&str; 2] = [include_str!("library.php"), include_str!("compiler.php")];

/// The code that defines a class, if it is one of the file.
pub fn code(class: &[u8]) -> Option<&'static str> {
    static CLASSES: [OnceLock<HashMap<String, String>>; 2] = [const { OnceLock::new() }; 2];
    if !class.starts_with(b"Shopware\\PHPExtension\\Twig\\") {
        return None;
    }
    let class = str::from_utf8(class).ok()?;
    let mut files = CLASSES.iter().zip(FILES);
    files.find_map(|(classes, file)| {
        let code = classes.get_or_init(|| split(file)).get(class)?;
        Some(code.as_str())
    })
}

/// Relies on the layout of the file: every class is indented by four spaces,
/// and what is in it by more.
fn split(file: &str) -> HashMap<String, String> {
    let mut classes = HashMap::new();
    let (mut namespace, mut imports) = ("", String::new());
    let mut attributes = String::new();
    let mut current: Option<(String, String)> = None;
    for line in file.lines() {
        if let Some((_, code)) = &mut current {
            let _ = writeln!(code, "{line}");
            if line == "    }" {
                classes.extend(current.take());
            }
        } else if let Some(name) = line.strip_prefix("namespace ") {
            namespace = name.trim_end_matches(" {");
            imports.clear();
        } else if line.starts_with("    use ") {
            let _ = writeln!(imports, "{line}");
        } else if let Some(name) = class_name(line) {
            let code = format!("<?php\nnamespace {namespace};\n{imports}{attributes}{line}\n");
            current = Some((format!("{namespace}\\{name}"), code));
            attributes.clear();
        } else if line.starts_with("    #[") {
            let _ = writeln!(attributes, "{line}");
        }
    }
    classes
}

fn class_name(line: &str) -> Option<&str> {
    let line = line.strip_prefix("    ")?;
    let line = line
        .trim_start_matches("final ")
        .trim_start_matches("abstract ");
    let name = line
        .strip_prefix("class ")
        .or_else(|| line.strip_prefix("interface "))
        .or_else(|| line.strip_prefix("trait "))
        .or_else(|| line.strip_prefix("enum "))?;
    name.split([' ', ':']).next()
}

#[cfg(test)]
mod tests {
    use super::*;

    #[test]
    fn every_class_is_found() {
        for file in FILES {
            let names = file.lines().filter(|l| class_name(l).is_some());
            assert_eq!(split(file).len(), names.count());
        }
        let name = b"Shopware\\PHPExtension\\Twig\\ExpressionParser\\InfixAssociativity";
        assert!(code(name).unwrap().contains("enum InfixAssociativity"));
        let code = code(b"Shopware\\PHPExtension\\Twig\\Profiler\\Dumper\\TextDumper").unwrap();
        assert!(
            code.starts_with("<?php\nnamespace Shopware\\PHPExtension\\Twig\\Profiler\\Dumper;\n    use Shopware\\PHPExtension\\Twig\\")
        );
        assert!(code.ends_with("\n    }\n"));
        assert!(!code.contains("class HtmlDumper"));
    }
}
