//! Shows the arguments of a call to PHP, for the option `is_safe_callback`.
//!
//! The classes have the names and contents of those in Twig, but they only
//! describe an expression. The engine does not compile them.

use ext_php_rs::types::Zval;

use crate::engine::error::R;
use crate::php;
use syntax::ast::{Arg, BinaryOp, Element, Expr, MapItem, Target, UnaryOp};

const NAMESPACE: &str = "Shopware\\PHPExtension\\Twig\\Node";

struct Node {
    nodes: Vec<(Zval, Zval)>,
    attributes: Vec<(&'static str, Zval)>,
    line: u32,
}

impl Node {
    fn new(line: u32) -> Self {
        Self {
            nodes: Vec::new(),
            attributes: Vec::new(),
            line,
        }
    }

    fn node(mut self, name: &str, node: Zval) -> Self {
        self.nodes.push((php::string(name), node));
        self
    }

    fn attribute(mut self, name: &'static str, value: Zval) -> Self {
        self.attributes.push((name, value));
        self
    }

    fn create(self, class: &str) -> R<Zval> {
        let mut nodes = php::Array::new();
        for (key, node) in self.nodes {
            php::set(&mut nodes, &key, node)?;
        }
        let mut attributes = php::Array::new();
        for (name, value) in self.attributes {
            php::set(&mut attributes, &php::string(name), value)?;
        }
        let args = [
            php::string(format!("{NAMESPACE}\\{class}")),
            php::array(nodes),
            php::array(attributes),
            php::int(self.line.into()),
        ];
        php::call_static(&format!("{NAMESPACE}\\Node"), "describe", &args)
    }
}

/// The arguments of a filter or test, which may come without parentheses.
pub fn optional_arguments(args: &[Arg], line: u32) -> R<Zval> {
    match args {
        [] => Node::new(0).create("EmptyNode"),
        args => arguments(args, line),
    }
}

/// The arguments of a call, by position or name.
pub fn arguments(args: &[Arg], line: u32) -> R<Zval> {
    let mut node = Node::new(line);
    let mut position = 0;
    for arg in args {
        let value = expression(&arg.value, arg.line)?;
        let value = match arg.spread {
            true => Node::new(arg.line)
                .node("node", value)
                .create("Expression\\Unary\\SpreadUnary")?,
            false => value,
        };
        let key = match &arg.name {
            Some(name) => php::string(name),
            None => {
                position += 1;
                php::int(position - 1)
            }
        };
        node.nodes.push((key, value));
    }
    node.line = 0;
    node.create("Nodes")
}

fn constant(value: Zval, line: u32) -> R<Zval> {
    Node::new(line)
        .attribute("value", value)
        .create("Expression\\ConstantExpression")
}

/// Keys and values follow each other.
fn elements(items: Vec<(Option<&Expr>, &Expr, bool)>, line: u32) -> R<Zval> {
    let mut node = Node::new(line);
    for (at, (key, value, is_spread)) in items.into_iter().enumerate() {
        let key = match key {
            Some(key) => expression(key, line)?,
            None => constant(php::int(at as i64), line)?,
        };
        let mut value = expression(value, line)?;
        if is_spread {
            value = Node::new(line)
                .node("node", value)
                .create("Expression\\Unary\\SpreadUnary")?;
        }
        for part in [key, value] {
            let at = php::int(node.nodes.len() as i64);
            node.nodes.push((at, part));
        }
    }
    node.create("Expression\\ArrayExpression")
}

/// The arguments of a method or macro.
fn call_arguments(args: &[Arg], line: u32) -> R<Zval> {
    let mut node = Node::new(line);
    for (at, arg) in args.iter().enumerate() {
        let key = match &arg.name {
            Some(name) => constant(php::string(name), line)?,
            None => Node::new(line)
                .attribute("name", php::int(at as i64))
                .create("Expression\\Variable\\LocalVariable")?,
        };
        let mut value = expression(&arg.value, arg.line)?;
        if arg.spread {
            value = Node::new(arg.line)
                .node("node", value)
                .create("Expression\\Unary\\SpreadUnary")?;
        }
        for part in [key, value] {
            let at = php::int(node.nodes.len() as i64);
            node.nodes.push((at, part));
        }
    }
    node.create("Expression\\ArrayExpression")
}

/// A condition. Twig puts a test around what may not be a simple value.
fn condition(value: &Expr, line: u32) -> R<Zval> {
    let node = expression(value, line)?;
    let is_simple = matches!(
        value,
        Expr::Null
            | Expr::Bool(_)
            | Expr::Int(_)
            | Expr::Float(_)
            | Expr::Str(_)
            | Expr::List(_)
            | Expr::Map(_)
            | Expr::Unary(UnaryOp::Not, _)
            | Expr::Binary(..)
            | Expr::Concat(_)
            | Expr::Test { .. }
    );
    if is_simple {
        return Ok(node);
    }
    Node::new(line)
        .node("node", node)
        .attribute("name", php::string("true"))
        .attribute("type", php::string("test"))
        .create("Expression\\Test\\TrueTest")
}

fn variable(class: &str, name: &[u8], line: u32) -> R<Zval> {
    Node::new(line)
        .attribute("name", php::string(name))
        .create(class)
}

fn target(target: &Target, line: u32) -> R<Zval> {
    let assigned = "Expression\\Variable\\AssignContextVariable";
    match target {
        Target::Name(name) => variable(assigned, name, line),
        Target::List(names) => {
            let mut list = Node::new(line);
            for (at, name) in names.iter().enumerate() {
                let node = match name {
                    Some(name) => variable(assigned, name, line)?,
                    None => Node::new(line).create("Expression\\EmptyExpression")?,
                };
                list.nodes.push((php::int(at as i64), node));
            }
            list.create("Expression\\ListExpression")
        }
        Target::Map(pairs) => {
            let mut list = Node::new(line);
            for (key, name) in pairs {
                for part in [expression(key, line)?, variable(assigned, name, line)?] {
                    let at = php::int(list.nodes.len() as i64);
                    list.nodes.push((at, part));
                }
            }
            list.create("Expression\\ArrayExpression")
        }
    }
}

fn pair(class: &str, left: Zval, right: Zval, line: u32) -> R<Zval> {
    Node::new(line)
        .node("left", left)
        .node("right", right)
        .create(&format!("Expression\\Binary\\{class}Binary"))
}

fn expression(value: &Expr, line: u32) -> R<Zval> {
    match value {
        Expr::Null => constant(php::null(), line),
        Expr::Bool(value) => constant(php::bool(*value), line),
        Expr::Int(value) => constant(php::int(*value), line),
        Expr::Float(value) => constant(php::float(*value), line),
        Expr::Str(value) => constant(php::string(value), line),
        Expr::Name(name, line) => variable("Expression\\Variable\\ContextVariable", name, *line),
        Expr::List(items) => {
            let items = items.iter().filter_map(|item| match item {
                Element::Value(value) => Some((None, value, false)),
                Element::Spread(value) => Some((None, value, true)),
                Element::Hole(_) => None,
            });
            elements(items.collect(), line)
        }
        Expr::Map(items) => {
            let items = items.iter().map(|item| match item {
                MapItem::Pair(key, value) => (Some(key), value, false),
                MapItem::Spread(value) => (None, value, true),
            });
            elements(items.collect(), line)
        }
        Expr::Unary(op, value) => {
            let class = match op {
                UnaryOp::Not => "Expression\\Unary\\NotUnary",
                UnaryOp::Neg => "Expression\\Unary\\NegUnary",
                UnaryOp::Pos => "Expression\\Unary\\PosUnary",
            };
            let value = match op {
                UnaryOp::Not => condition(value, line)?,
                _ => expression(value, line)?,
            };
            Node::new(line)
                .node("node", value)
                .attribute("with_parentheses", php::bool(false))
                .create(class)
        }
        Expr::Binary(op, parts, line) => {
            let part = match op {
                BinaryOp::And | BinaryOp::Or | BinaryOp::Xor => condition,
                _ => expression,
            };
            let (left, right) = (part(&parts.0, *line)?, part(&parts.1, *line)?);
            pair(operator(*op), left, right, *line)
        }
        Expr::Concat(parts) => {
            let mut parts = parts.iter();
            let mut out = match parts.next() {
                Some(first) => expression(first, line)?,
                None => constant(php::string(""), line)?,
            };
            for part in parts {
                out = pair("Concat", out, expression(part, line)?, line)?;
            }
            Ok(out)
        }
        Expr::Cond(parts) => Node::new(line)
            .node("test", condition(&parts.0, line)?)
            .node("left", expression(&parts.1, line)?)
            .node("right", expression(&parts.2, line)?)
            .create("Expression\\Ternary\\ConditionalTernary"),
        Expr::Coalesce(parts) => {
            let (left, right) = (expression(&parts.0, line)?, expression(&parts.1, line)?);
            pair("NullCoalesce", left, right, line)
        }
        Expr::Elvis(parts) => {
            let (left, right) = (expression(&parts.0, line)?, expression(&parts.1, line)?);
            pair("Elvis", left, right, line)
        }
        Expr::Attr(attr) => {
            let line = attr.line;
            let args = call_arguments(attr.args.as_deref().unwrap_or_default(), line)?;
            let node = Node::new(line)
                .node("node", expression(&attr.object, line)?)
                .node("attribute", expression(&attr.key, line)?)
                .node("arguments", args);
            let kind = match (&attr.args, attr.subscript) {
                (Some(_), _) => "method",
                (None, true) => "array",
                (None, false) => "any",
            };
            node.attribute("type", php::string(kind))
                .attribute("null_safe", php::bool(attr.null_safe))
                .create("Expression\\GetAttrExpression")
        }
        Expr::Slice(parts) => {
            let length = match &parts.2 {
                Some(length) => expression(length, line)?,
                None => constant(php::null(), line)?,
            };
            let mut args = Node::new(0);
            args.nodes.push((php::int(0), expression(&parts.1, line)?));
            args.nodes.push((php::int(1), length));
            let args = args.create("Nodes")?;
            Node::new(line)
                .node("node", expression(&parts.0, line)?)
                .node("filter", constant(php::string("slice"), line)?)
                .node("arguments", args)
                .attribute("name", php::string("slice"))
                .attribute("type", php::string("filter"))
                .create("Expression\\FilterExpression")
        }
        Expr::Filter {
            value,
            name,
            args,
            line,
        } => Node::new(*line)
            .node("node", expression(value, *line)?)
            .node("filter", constant(php::string(name), *line)?)
            .node("arguments", optional_arguments(args, *line)?)
            .attribute("name", php::string(name))
            .attribute("type", php::string("filter"))
            .create("Expression\\FilterExpression"),
        Expr::Call { name, args, line } => Node::new(*line)
            .node("arguments", arguments(args, *line)?)
            .attribute("name", php::string(name))
            .attribute("type", php::string("function"))
            .create("Expression\\FunctionExpression"),
        Expr::Macro(call) => {
            let line = call.line;
            let from = variable("Expression\\Variable\\MacroVariable", &call.from, line)?;
            let mut node = Node::new(line)
                .node("template", from)
                .node("arguments", call_arguments(&call.args, line)?);
            node = match &call.name {
                Expr::Str(name) => node.attribute("name", php::string(name)),
                name => node
                    .node("name", expression(name, line)?)
                    .attribute("name", php::null()),
            };
            node.create("Expression\\MacroReferenceExpression")
        }
        Expr::Test {
            value,
            name,
            args,
            negated,
            line,
        } => {
            let mut test = Node::new(*line).node("node", expression(value, *line)?);
            if !args.is_empty() {
                test = test.node("arguments", arguments(args, *line)?);
            }
            let test = test
                .attribute("name", php::string(name))
                .attribute("type", php::string("test"))
                .create(match name.as_slice() {
                    b"even" => "Expression\\Test\\EvenTest",
                    b"odd" => "Expression\\Test\\OddTest",
                    b"defined" => "Expression\\Test\\DefinedTest",
                    b"same as" => "Expression\\Test\\SameasTest",
                    b"null" | b"none" => "Expression\\Test\\NullTest",
                    b"divisible by" => "Expression\\Test\\DivisiblebyTest",
                    b"constant" => "Expression\\Test\\ConstantTest",
                    b"true" => "Expression\\Test\\TrueTest",
                    _ => "Expression\\TestExpression",
                })?;
            if !negated {
                return Ok(test);
            }
            Node::new(*line)
                .node("node", test)
                .attribute("with_parentheses", php::bool(false))
                .create("Expression\\Unary\\NotUnary")
        }
        Expr::Arrow { params, body } => {
            let names = Target::List(params.iter().cloned().map(Some).collect());
            Node::new(line)
                .node("expr", expression(body, line)?)
                .node("names", target(&names, line)?)
                .create("Expression\\ArrowFunctionExpression")
        }
        Expr::Assign {
            target: to,
            value,
            line,
        } => pair("Set", target(to, *line)?, expression(value, *line)?, *line),
    }
}

/// The class of an operator, without `Binary` at the end.
fn operator(op: BinaryOp) -> &'static str {
    match op {
        BinaryOp::Add => "Add",
        BinaryOp::Sub => "Sub",
        BinaryOp::Mul => "Mul",
        BinaryOp::Div => "Div",
        BinaryOp::FloorDiv => "FloorDiv",
        BinaryOp::Mod => "Mod",
        BinaryOp::Pow => "Power",
        BinaryOp::Eq => "Equal",
        BinaryOp::Ne => "NotEqual",
        BinaryOp::Lt => "Less",
        BinaryOp::Gt => "Greater",
        BinaryOp::Le => "LessEqual",
        BinaryOp::Ge => "GreaterEqual",
        BinaryOp::Spaceship => "Spaceship",
        BinaryOp::Same => "SameAs",
        BinaryOp::NotSame => "NotSameAs",
        BinaryOp::And => "And",
        BinaryOp::Or => "Or",
        BinaryOp::Xor => "Xor",
        BinaryOp::BitAnd => "BitwiseAnd",
        BinaryOp::BitXor => "BitwiseXor",
        BinaryOp::BitOr => "BitwiseOr",
        BinaryOp::In => "In",
        BinaryOp::NotIn => "NotIn",
        BinaryOp::StartsWith => "StartsWith",
        BinaryOp::EndsWith => "EndsWith",
        BinaryOp::Matches => "Matches",
        BinaryOp::HasSome => "HasSome",
        BinaryOp::HasEvery => "HasEvery",
        BinaryOp::Range => "Range",
    }
}
