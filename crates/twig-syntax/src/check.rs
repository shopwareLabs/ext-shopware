//! Rules about where tags may stand, checked once a template is complete.

use crate::ast::*;
use crate::{Deprecation, show};

/// A message and its line.
type Result = std::result::Result<(), (String, u32)>;

/// Checks a template. A child only runs what is outside its blocks for the side
/// effects, so this also removes the blocks and the blank text from its body.
pub fn check(
    template: &mut Template,
    name: &[u8],
    is_embedded: bool,
    deprecations: &mut Vec<Deprecation>,
) -> Result {
    let is_child = template.extends;
    if is_child {
        template
            .body
            .retain(|stmt| !matches!(stmt.kind, StmtKind::Block(_)) && !is_blank(stmt));
        for stmt in &mut template.body {
            remove_blank(stmt);
        }
        if let Some(stmt) = template.body.iter().find(|stmt| prints(stmt)) {
            let message = "A template that extends another one cannot include content outside Twig blocks. Did you forget to put the content inside a {% block %} tag?";
            return Err((message.into(), stmt.line));
        }
    }
    let mut check = Check {
        name,
        is_child,
        has_extends: is_embedded,
        tags: Vec::new(),
        hidden: 0,
        scope: None,
        deprecations,
    };
    check.body(&template.body, true)?;
    for block in &template.blocks {
        check.scope = Some("block");
        check.body(&block.body, false)?;
    }
    for item in &template.macros {
        check.scope = Some("macro");
        check.body(&item.body, false)?;
    }
    Ok(())
}

struct Check<'a> {
    name: &'a [u8],
    is_child: bool,
    has_extends: bool,
    /// The tags around the current one.
    tags: Vec<(&'static str, u32)>,
    /// How many of them keep their output.
    hidden: u32,
    scope: Option<&'static str>,
    deprecations: &'a mut Vec<Deprecation>,
}

impl Check<'_> {
    fn body(&mut self, body: &[Stmt], is_root: bool) -> Result {
        for stmt in body {
            self.stmt(stmt, is_root)?;
        }
        Ok(())
    }

    fn stmt(&mut self, stmt: &Stmt, is_root: bool) -> Result {
        match &stmt.kind {
            StmtKind::Extends { .. } | StmtKind::HierarchyExtends { .. } => {
                if let Some(scope) = self.scope {
                    return Err((format!("Cannot use \"extend\" in a {scope}."), stmt.line));
                }
                if self.has_extends {
                    return Err(("Multiple extends tags are forbidden.".into(), stmt.line));
                }
                self.has_extends = true;
                let is_plain = matches!(stmt.kind, StmtKind::Extends { .. });
                let tag = if is_plain { "extends" } else { "sw_extends" };
                self.config(tag, stmt.line, is_root);
            }
            StmtKind::Config(tag) => self.config(tag, stmt.line, is_root),
            StmtKind::Block(_) => {
                if let Some((tag, line)) = self.tags.last()
                    && self.is_child
                    && self.scope.is_none()
                    && self.hidden == 0
                {
                    let message =
                        format!("A \"block\" tag cannot be under a \"{tag}\" tag (line {line}).");
                    return Err((message, stmt.line));
                }
            }
            kind => {
                let Some(tag) = tag(kind) else { return Ok(()) };
                let hides = u32::from(captures(kind));
                self.tags.push((tag, stmt.line));
                self.hidden += hides;
                for body in bodies(kind) {
                    self.body(body, false)?;
                }
                self.hidden -= hides;
                self.tags.pop();
            }
        }
        Ok(())
    }

    fn config(&mut self, tag: &str, line: u32, is_root: bool) {
        if is_root {
            return;
        }
        let name = show(self.name);
        self.deprecations.push(Deprecation::Message(format!(
            "Since twig/twig 3.28: Using the \"{tag}\" tag outside the root of a template is deprecated in {name} at line {line}."
        )));
    }
}

/// The name of a tag that has a body.
fn tag(kind: &StmtKind) -> Option<&'static str> {
    Some(match kind {
        StmtKind::If { .. } => "if",
        StmtKind::For(_) => "for",
        StmtKind::SetCapture { .. } => "set",
        StmtKind::Apply { .. } => "apply",
        StmtKind::With { .. } => "with",
        StmtKind::AutoEscape { .. } => "autoescape",
        StmtKind::Sandbox(_) => "sandbox",
        StmtKind::Group(_) => "guard",
        StmtKind::FeatureCall { .. } => "sw_silent_feature_call",
        _ => return None,
    })
}

fn captures(kind: &StmtKind) -> bool {
    matches!(kind, StmtKind::SetCapture { .. } | StmtKind::Apply { .. })
}

fn bodies(kind: &StmtKind) -> Vec<&Vec<Stmt>> {
    match kind {
        StmtKind::If { arms, otherwise } => {
            let arms = arms.iter().map(|arm| &arm.1);
            arms.chain([otherwise]).collect()
        }
        StmtKind::For(item) => vec![&item.body, &item.otherwise],
        StmtKind::SetCapture { body, .. }
        | StmtKind::Apply { body, .. }
        | StmtKind::With { body, .. }
        | StmtKind::AutoEscape { body, .. }
        | StmtKind::FeatureCall { body, .. }
        | StmtKind::Sandbox(body)
        | StmtKind::Group(body) => vec![body],
        _ => Vec::new(),
    }
}

fn is_blank(stmt: &Stmt) -> bool {
    let StmtKind::Text(text) = &stmt.kind else {
        return false;
    };
    let text = text.strip_prefix(b"\xEF\xBB\xBF").unwrap_or(text);
    text.iter().all(|c| matches!(c, b' ' | b'\t'..=b'\r'))
}

fn prints(stmt: &Stmt) -> bool {
    match &stmt.kind {
        StmtKind::Text(_) => !is_blank(stmt),
        StmtKind::Print(_)
        | StmtKind::Include(_)
        | StmtKind::Embed { .. }
        | StmtKind::Trans(_)
        | StmtKind::Apply { .. } => true,
        StmtKind::SetCapture { .. } => false,
        kind => bodies(kind).into_iter().flatten().any(prints),
    }
}

fn remove_blank(stmt: &mut Stmt) {
    let clean = |body: &mut Vec<Stmt>| {
        body.retain(|stmt| !is_blank(stmt));
        body.iter_mut().for_each(remove_blank);
    };
    match &mut stmt.kind {
        StmtKind::If { arms, otherwise } => {
            arms.iter_mut().for_each(|arm| clean(&mut arm.1));
            clean(otherwise);
        }
        StmtKind::For(item) => {
            clean(&mut item.body);
            clean(&mut item.otherwise);
        }
        StmtKind::With { body, .. }
        | StmtKind::AutoEscape { body, .. }
        | StmtKind::FeatureCall { body, .. }
        | StmtKind::Sandbox(body)
        | StmtKind::Group(body) => clean(body),
        _ => {}
    }
}
