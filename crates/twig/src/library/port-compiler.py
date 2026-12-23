#!/usr/bin/env python3
"""Writes compiler.php from a checkout of twig/twig.

usage: crates/twig/src/library/port-compiler.py path/to/twig

It moves the classes into the namespace of this extension and brings them into
the layout that library.rs splits: one class per namespace block, indented by
four spaces.
"""

import re
import sys
from pathlib import Path

OWN = "Shopware\\PHPExtension\\Twig"
DIRECTORIES = [
    "Cache", "ExpressionParser", "Node", "NodeVisitor", "Profiler/Node",
    "Profiler/NodeVisitor", "Test", "TokenParser", "Util",
]
FILES = [
    "BlockChain", "Compiler", "ExpressionParser", "Extension/StagingExtension", "Lexer",
    "MacroNamespace", "NodeTraverser", "OperatorPrecedenceChange", "Parser",
    "Sandbox/SecurityChecker", "Template", "Token", "TokenStream", "TwigMacro",
]
# library.php has its own version of these.
SKIPPED = {"Util/DeprecationCollector", "Util/TemplateDirIterator"}

DECLARATION = re.compile(
    r"^(?:(?:final|abstract|readonly) )*(?:class|interface|trait|enum) \w+", re.M
)

NODE = r"""
    /** @internal Describes a part of a template that the native engine compiles. */
    public static function describe(string $class, array $nodes, array $attributes, int $lineno): self
    {
        $node = (new \ReflectionClass($class))->newInstanceWithoutConstructor();
        $node->nodes = $nodes;
        $node->attributes = $attributes;
        $node->lineno = $lineno;

        return $node;
    }
"""

LEXER = r"""
    /** @internal What the native engine uses. */
    public function getOptions(): array
    {
        $options = $this->options;
        foreach (['tag_comment', 'tag_block', 'tag_variable', 'interpolation'] as $name) {
            foreach ([0, 1] as $side) {
                if ('' === (string) ($options[$name][$side] ?? '')) {
                    throw new \LogicException(sprintf('The option "%s" of the lexer needs two texts that are not empty.', $name));
                }
            }
        }
        foreach (['whitespace_trim', 'whitespace_line_trim'] as $name) {
            if ('' === (string) $options[$name]) {
                throw new \LogicException(sprintf('The option "%s" of the lexer must not be empty.', $name));
            }
        }
        // It is written like the inside of `[...]` in a regular expression.
        $all = implode('', array_map(chr(...), range(0, 255)));
        $options['whitespace_line_chars'] = preg_replace('{[^'.$options['whitespace_line_chars'].']}s', '', $all);

        return $options;
    }
"""

CHECKER = r"""
    private ?\Twig\Internal\SandboxState $state = null;

    /** @internal The native engine and the templates compiled to PHP have one sandbox. */
    public function share(\Twig\Internal\SandboxState $state): void
    {
        $this->state = $state;
    }
"""

ADDED = {
    "Node/Node": NODE,
    "Lexer": LEXER,
    "Sandbox/SecurityChecker": CHECKER,
}
# Each has to be there exactly once.
REPLACED = {
    "Sandbox/SecurityChecker": [
        ("++$this->sandboxDepth;", "++$this->sandboxDepth;\n        $this->state?->open(true);"),
        ("--$this->sandboxDepth;", "--$this->sandboxDepth;\n        $this->state?->open(false);"),
        ("return $this->sandboxedGlobally || ", "return $this->state?->isOn() || $this->sandboxedGlobally || "),
    ],
}


def rename(text):
    """`Twig\\X` in code and `Twig\\\\X` in strings."""
    for slash in ("\\", "\\\\"):
        s = re.escape(slash)
        own = OWN.replace("\\", slash) + slash
        text = re.sub(rf"(?<![\w\\])({s})?Twig{s}(?=[A-Z])", lambda m: (m[1] or "") + own, text)
    # The public class only has the settings, so that it is quick to compile.
    text = re.sub(
        r"(?<!\w)Extension(\\+)CoreExtension", r"Internal\1Php\1CoreExtension", text
    )
    deprecate = "\\" + OWN + "\\Internal\\Operations::deprecate("
    return re.sub(r"(?<![\w>:\\])\\?trigger_deprecation\(", lambda _: deprecate, text)


def port(source, name):
    """The namespace block of a file."""
    text = (source / f"{name}.php").read_text()
    namespace = re.search(r"^namespace ([\w\\]+);\n", text, re.M)
    start = DECLARATION.search(text, namespace.end())
    if DECLARATION.search(text, start.end()):
        sys.exit(f"{name} has more than one class")
    head, code = text[namespace.end():start.start()], text[start.start():].rstrip()
    for old, new in REPLACED.get(name, []):
        if code.count(old) != 1:
            sys.exit(f"{name} has changed: {old}")
        code = code.replace(old, new)
    if name in ADDED:
        code = code.removesuffix("}").rstrip() + "\n" + ADDED[name] + "}"
    imports = re.findall(r"^use [^;]+;", head, re.M)
    namespace = namespace[1]
    if name == "Extension/CoreExtension":
        # It moves to another namespace, but messages keep the public name.
        for other in ("AbstractExtension", "SandboxExtension", "EscaperExtension"):
            line = f"use {namespace}\\{other};"
            if line not in imports:
                imports.append(line)
        namespace = "Twig\\Internal\\Php"
        code = code.replace("__METHOD__", f"'{OWN}\\Extension\\\\'.'CoreExtension::cycle'")
    lines = [*imports, *([""] if imports else []), *re.findall(r"^#\[.*\]$", head, re.M)]
    lines += code.split("\n")
    body = "\n".join(f"    {line}" if line else "" for line in lines)
    return f"namespace {rename(namespace + chr(92) + 'X')[:-2]} {{\n{rename(body)}\n}}\n"


def main():
    if len(sys.argv) != 2:
        sys.exit(__doc__)
    root = Path(sys.argv[1])
    source = root / "src"
    names = {str(f.relative_to(source))[:-4] for d in DIRECTORIES for f in (source / d).rglob("*.php")}
    names = sorted((names | set(FILES)) - SKIPPED) + ["Extension/CoreExtension"]
    license = "".join(f" * {line}".rstrip() + "\n" for line in (root / "LICENSE").read_text().splitlines())
    intro = (
        "<?php\n\n// Written by port-compiler.py, do not edit.\n//\n"
        "// The compiler of twig/twig. Only environments use it that have own tags,\n"
        "// operators, node visitors or node classes, or that turn the native engine off.\n\n"
        f"/*\n{license} */\n\n"
    )
    out = Path(__file__).with_name("compiler.php")
    out.write_text(intro + "\n".join(port(source, name) for name in names))
    print(f"{out}: {len(names)} classes")


if __name__ == "__main__":
    main()
