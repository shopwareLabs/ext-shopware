//! Binary operators.

use ext_php_rs::types::Zval;
use syntax::ast::BinaryOp;

use crate::classes::values::markup_text;
use crate::engine::error::{R, fail};
use crate::engine::filters::is_iterable;
use crate::engine::ir::Expr;
use crate::engine::render::{Frame, Renderer, show, truthy};
use crate::php::{self, Arith};

impl Renderer<'_> {
    pub fn binary(
        &mut self,
        frame: &mut Frame,
        op: BinaryOp,
        left: &Expr,
        right: &Expr,
    ) -> R<Zval> {
        match op {
            BinaryOp::And => {
                return Ok(php::bool(
                    self.truth(frame, left)? && self.truth(frame, right)?,
                ));
            }
            BinaryOp::Or => {
                return Ok(php::bool(
                    self.truth(frame, left)? || self.truth(frame, right)?,
                ));
            }
            BinaryOp::HasSome | BinaryOp::HasEvery => {
                let list = self.eval(frame, left)?;
                let some = op == BinaryOp::HasSome;
                let name = if some { "has some" } else { "has every" };
                if !is_iterable(&list) {
                    let kind = crate::engine::render::kind(&list);
                    return fail(format!(
                        "The \"{name}\" test expects a sequence or a mapping, got \"{kind}\""
                    ));
                }
                let what = format!("\"{name}\" operator");
                let what = what.as_str();
                let func = self.func(frame, right, what)?;
                let mut result = !some;
                php::each(&list, |key, value| {
                    if php::truthy(&self.call_func(frame, &func, &[value, key])?) == some {
                        result = some;
                        return Ok(false);
                    }
                    Ok(true)
                })?;
                return Ok(php::bool(result));
            }
            _ => {}
        }
        // Twig passes the pattern first.
        let pattern = match op {
            BinaryOp::Matches => Some(self.eval(frame, right)?),
            _ => None,
        };
        let a = self.eval(frame, left)?;
        if matches!(op, BinaryOp::StartsWith | BinaryOp::EndsWith) && !a.is_string() {
            return Ok(php::bool(false));
        }
        let b = match pattern {
            Some(pattern) => pattern,
            None => self.eval(frame, right)?,
        };
        if let (Some(x), Some(y)) = (a.long(), b.long())
            && let Some(result) = int_op(op, x, y)
        {
            return Ok(result);
        }
        // PHP swaps these when it compiles them, which its messages show.
        let is_swapped = matches!(left, Expr::Const(_))
            && !matches!(right, Expr::Const(_))
            && matches!(
                op,
                BinaryOp::Mul | BinaryOp::BitAnd | BinaryOp::BitOr | BinaryOp::BitXor
            );
        let (a, b) = if is_swapped { (b, a) } else { (a, b) };
        let (a, b) = match op {
            BinaryOp::Eq
            | BinaryOp::Ne
            | BinaryOp::Lt
            | BinaryOp::Le
            | BinaryOp::Gt
            | BinaryOp::Ge
            | BinaryOp::Spaceship
            | BinaryOp::In
            | BinaryOp::NotIn
            | BinaryOp::Matches => (self.allow_text(a)?, self.allow_text(b)?),
            _ => (a, b),
        };
        let order = |test: fn(i32) -> bool| Ok(php::bool(test(php::compare(&a, &b)?)));
        match op {
            BinaryOp::Add => php::arith(Arith::Add, &a, &b),
            BinaryOp::Sub => php::arith(Arith::Sub, &a, &b),
            BinaryOp::Mul => php::arith(Arith::Mul, &a, &b),
            BinaryOp::Div => php::arith(Arith::Div, &a, &b),
            BinaryOp::Mod => php::arith(Arith::Mod, &a, &b),
            BinaryOp::Pow => php::arith(Arith::Pow, &a, &b),
            BinaryOp::BitAnd => php::arith(Arith::BitAnd, &a, &b),
            BinaryOp::BitOr => php::arith(Arith::BitOr, &a, &b),
            BinaryOp::BitXor => php::arith(Arith::BitXor, &a, &b),
            BinaryOp::FloorDiv => {
                let quotient = php::arith(Arith::Div, &a, &b)?;
                php::cast_int(php::to_float(&quotient).floor()).map(php::int)
            }
            BinaryOp::Eq => order(|o| o == 0),
            BinaryOp::Ne => order(|o| o != 0),
            BinaryOp::Lt => order(|o| o < 0),
            BinaryOp::Le => order(|o| o <= 0),
            // PHP swaps the operands, which matters for values without an order.
            BinaryOp::Gt => Ok(php::bool(php::compare(&b, &a)? < 0)),
            BinaryOp::Ge => Ok(php::bool(php::compare(&b, &a)? <= 0)),
            BinaryOp::Spaceship => Ok(php::int(php::compare(&a, &b)?.signum().into())),
            BinaryOp::Same => Ok(php::bool(php::identical(&a, &b))),
            BinaryOp::NotSame => Ok(php::bool(!php::identical(&a, &b))),
            BinaryOp::Xor => Ok(php::bool(truthy(&a) != truthy(&b))),
            BinaryOp::In => Ok(php::bool(contains(&a, &b)?)),
            BinaryOp::NotIn => Ok(php::bool(!contains(&a, &b)?)),
            BinaryOp::StartsWith => Ok(php::bool(matches!(
                (php::bytes(&a), php::bytes(&b)),
                (Some(a), Some(b)) if a.starts_with(b)
            ))),
            BinaryOp::EndsWith => Ok(php::bool(matches!(
                (php::bytes(&a), php::bytes(&b)),
                (Some(a), Some(b)) if a.ends_with(b)
            ))),
            BinaryOp::Matches => matches(&a, &b, matches!(right, Expr::Const(_))),
            BinaryOp::And
            | BinaryOp::Or
            | BinaryOp::HasSome
            | BinaryOp::HasEvery
            | BinaryOp::Range => fail("Unexpected operator"),
        }
    }
}

/// Integer operators that need no conversion. Overflow is left to PHP, which
/// continues with a float.
fn int_op(op: BinaryOp, a: i64, b: i64) -> Option<Zval> {
    Some(match op {
        BinaryOp::Add => php::int(a.checked_add(b)?),
        BinaryOp::Sub => php::int(a.checked_sub(b)?),
        BinaryOp::Mul => php::int(a.checked_mul(b)?),
        BinaryOp::Mod => php::int(a.checked_rem(b)?),
        BinaryOp::Eq | BinaryOp::Same => php::bool(a == b),
        BinaryOp::Ne | BinaryOp::NotSame => php::bool(a != b),
        BinaryOp::Lt => php::bool(a < b),
        BinaryOp::Gt => php::bool(a > b),
        BinaryOp::Le => php::bool(a <= b),
        BinaryOp::Ge => php::bool(a >= b),
        BinaryOp::Spaceship => php::int(a.cmp(&b) as i64),
        _ => return None,
    })
}

const REGEXP: &str = "Shopware\\PHPExtension\\Twig\\Internal\\Regexp";

/// `is_checked` says that the pattern passed [`check_pattern`].
fn matches(subject: &Zval, pattern: &Zval, is_checked: bool) -> R<Zval> {
    let subject = match subject.is_null() {
        true => php::string(""),
        false => php::copy(subject),
    };
    if is_checked && subject.is_string() {
        let found = php::call("preg_match", &[php::copy(pattern), php::copy(&subject)])?;
        if !found.is_false() {
            return Ok(found);
        }
    }
    php::call_static(REGEXP, "match", &[php::copy(pattern), subject])
}

/// Fails if a pattern that is written in the template is not valid.
pub fn check_pattern(pattern: &Zval) -> R<()> {
    if pattern.is_null() {
        return fail(
            "Regexp \"\" passed to \"matches\" is not valid: Passing null to parameter #1 ($pattern) of type string is deprecated",
        );
    }
    let error = php::call_static(REGEXP, "check", &[php::to_string(pattern)?])?;
    match error.is_null() {
        true => Ok(()),
        false => fail(show(&error)),
    }
}

/// Twig's `inFilter`.
fn contains(needle: &Zval, haystack: &Zval) -> R<bool> {
    let needle = markup_text(needle).unwrap_or_else(|| php::copy(needle));
    let haystack = markup_text(haystack).unwrap_or_else(|| php::copy(haystack));
    if let Some(text) = php::bytes(&haystack) {
        if !(needle.is_string() || needle.is_long() || needle.is_double()) {
            return Ok(false);
        }
        return php::with_str(&needle, |needle| {
            needle.is_empty() || text.windows(needle.len()).any(|w| w == needle)
        });
    }
    let mut found = false;
    if !is_iterable(&haystack) {
        return Ok(false);
    }
    php::each(&haystack, |_, value| {
        found = if let (Some(a), Some(b)) = (needle.long(), value.long()) {
            a == b
        } else if needle.is_object() {
            php::identical(&needle, &value)
        } else {
            php::compare(&needle, &value)? == 0
        };
        Ok(!found)
    })?;
    Ok(found)
}
