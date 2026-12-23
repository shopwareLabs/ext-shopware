<?php

// Stubs for ext-shopware

namespace Shopware\PHPExtension\LightningCSS {
    /**
     * LightningCSS - A fast CSS parser, transformer, and minifier
     *
     * Example usage:
     * ```php
     * $css = new LightningCSS();
     * $result = $css->minify('body { color: red; }');
     * ```
     */
    class LightningCSS {
        /**
         * Set browser targets for compatibility transformations
         *
         * Example:
         * ```php
         * $css->setBrowserTargets([
         *     'chrome' => 95,
         *     'firefox' => 90,
         *     'safari' => 14,
         * ]);
         * ```
         */
        public function setBrowserTargets(array $browsers): mixed {}

        /**
         * Minify CSS code
         *
         * Returns minified CSS string
         */
        public function minify(string $css): string {}

        /**
         * Transform CSS for browser compatibility without minification
         *
         * Adds vendor prefixes and transforms modern syntax for older browsers
         */
        public function transform(string $css): string {}

        /**
         * Parse and pretty-print CSS (formats the CSS)
         */
        public function format(string $css): string {}

        /**
         * Validate CSS syntax
         *
         * Returns true if CSS is valid, throws exception with details if invalid
         */
        public function validate(string $css): bool {}

        /**
         * Parse CSS and return analysis information
         *
         * Returns an array with information about the stylesheet
         */
        public function analyze(string $css): mixed {}

        /**
         * Create a new LightningCSS instance
         */
        public function __construct() {}
    }
}

namespace Shopware\PHPExtension\Sasso {
    /**
     * How the generated CSS is formatted
     */
    enum OutputStyle: string {
        /** Human-readable, indented CSS */
        case Expanded = 'expanded';

        /** Minified CSS */
        case Compressed = 'compressed';
    }

    /**
     * The syntax a stylesheet is written in
     */
    enum Syntax: string {
        /** SCSS, with braces and semicolons */
        case Scss = 'scss';

        /** The indented syntax of `.sass` files */
        case Sass = 'sass';

        /** Plain CSS, Sass features are rejected */
        case Css = 'css';
    }

    /**
     * Thrown when a stylesheet cannot be compiled
     *
     * `getMessage()` returns the full diagnostic, including a source snippet and the Sass stack trace.
     */
    class SassoException extends \Exception {
        /** The error message without source snippet and stack trace */
        public readonly string $sassMessage;

        /** The line in the stylesheet, starting at 1, or null when unknown */
        public readonly ?int $sassLine;

        /** The column in the stylesheet, starting at 1, or null when unknown */
        public readonly ?int $sassColumn;
    }

    /**
     * The outcome of a successful compilation
     */
    final class CompileResult {
        /** The generated CSS */
        public readonly string $css;

        /** The source map as JSON, or null when source maps are disabled */
        public readonly ?string $sourceMap;

        /**
         * Absolute paths of all files read during the compilation, for example to invalidate a cache
         *
         * @var list<string>
         */
        public readonly array $loadedFiles;

        /**
         * Formatted `@warn` messages and deprecation warnings
         *
         * @var list<string>
         */
        public readonly array $warnings;

        /**
         * Formatted `@debug` messages
         *
         * @var list<string>
         */
        public readonly array $debugMessages;

        private function __construct() {}
    }

    /**
     * Sasso - A fast Sass compiler, compatible with dart-sass
     *
     * Example usage:
     * ```php
     * $sasso = new Sasso(loadPaths: ['node_modules'], style: OutputStyle::Compressed);
     * $css = $sasso->compileFile('theme.scss')->css;
     * ```
     */
    final class Sasso {
        /**
         * Create a new compiler. It can be reused for any number of compilations.
         *
         * @param list<string> $loadPaths Directories searched for `@use`, `@forward` and `@import`
         * @param OutputStyle $style Format of the generated CSS
         * @param bool $sourceMap Generate a source map
         * @param bool $sourceMapIncludeSources Embed the content of all sources in the source map
         * @param (callable(string $url, ?string $containingFile): ?string)|null $importer Called for a URL that
         *        is not found next to the current file, before the load paths. Returns the path of the stylesheet
         *        to load, or null to continue with the load paths. The path can omit the extension and the
         *        leading underscore of partials.
         * @param bool $quietDeps Hide deprecation warnings of files found by the importer or a load path
         * @param list<string> $silenceDeprecations Ids of deprecations to hide, for example `import`
         */
        public function __construct(
            array $loadPaths = [],
            OutputStyle $style = OutputStyle::Expanded,
            bool $sourceMap = false,
            bool $sourceMapIncludeSources = false,
            ?callable $importer = null,
            bool $quietDeps = false,
            array $silenceDeprecations = [],
        ) {}

        /**
         * Compile a stylesheet file, the syntax is detected by its extension
         *
         * @throws SassoException when the file cannot be read or compiled
         */
        public function compileFile(string $path): CompileResult {}

        /**
         * Compile a stylesheet from a string
         *
         * @param string|null $path The file the source belongs to. It is used in error messages and source maps,
         *        and relative imports are resolved against its directory. The file does not have to exist.
         *
         * @throws SassoException when the source cannot be compiled
         */
        public function compileString(string $source, Syntax $syntax = Syntax::Scss, ?string $path = null): CompileResult {}
    }
}

namespace Shopware\PHPExtension\HtmlSanitizer {
    /**
     * HtmlSanitizer - Removes unsafe HTML
     *
     * Rules can only allow elements, attributes, schemes and CSS properties that are known to be safe, so
     * no configuration lets a script through.
     *
     * Example usage:
     * ```php
     * $sanitizer = new HtmlSanitizer();
     * $sanitizer->sanitize('<p onclick="x()">Hi <script>y</script></p>'); // <p>Hi </p>
     * ```
     */
    final class HtmlSanitizer {
        /**
         * Create a new sanitizer. It can be reused for any number of texts.
         *
         * @param list<string>|null $tags Allowed tags. The text of other tags stays, except for scripts and styles.
         * @param array<string, list<string>>|null $attributes Allowed attributes by tag, with `*` for all tags
         * @param list<string>|null $schemes Allowed schemes of URLs
         * @param list<string>|null $styles Allowed CSS properties, needs the attribute `style` to be allowed too
         * @param bool $relative Allow URLs without scheme or host
         * @param string|null $rel The `rel` of all links, instead of their own
         * @param int $length Maximum length of the HTML in bytes
         *
         * @throws \ValueError for rules that are unknown or unsafe
         */
        public function __construct(
            ?array $tags = null,
            ?array $attributes = null,
            ?array $schemes = null,
            ?array $styles = null,
            bool $relative = true,
            ?string $rel = null,
            int $length = 1000000,
        ) {}

        /**
         * Returns the safe part of the HTML. Bytes that are not valid UTF-8 are replaced.
         *
         * The result is safe between tags, but not inside of an attribute or a script.
         *
         * @throws \LengthException when the HTML is too long or nested too deep
         */
        public function sanitize(string $html): string {}
    }
}

namespace Shopware\PHPExtension\Twig {
    interface TwigCallableInterface extends \Stringable {
        public function getName(): string;

        public function getType(): string;

        public function getDynamicName(): string;

        public function getCallable();

        public function needsCharset(): bool;

        public function needsEnvironment(): bool;

        public function needsContext(): bool;

        public function withDynamicArguments(string $name, string $dynamicName, array $arguments): \Shopware\PHPExtension\Twig\TwigCallableInterface;

        public function getArguments(): array;

        public function isVariadic(): bool;

        public function isDeprecated(): bool;

        public function getDeprecatingPackage(): string;

        public function getDeprecatedVersion(): string;

        public function getAlternative(): ?string;

        public function getMinimalNumberOfRequiredArguments(): int;

        public function getNodeClass(): string;
    }

    /**
     * Options: needs_environment, needs_context, needs_charset, needs_is_sandboxed, is_safe, pre_escape, preserves_safety,
     * is_variadic, always_allowed_in_sandbox and deprecation_info. An environment that has a callable with
     * node_class or parser_callable compiles its templates to PHP.
     */
    abstract class AbstractTwigCallable implements \Shopware\PHPExtension\Twig\TwigCallableInterface {
        public function __construct(string $name, $callable = null, array $options = []) {}

        abstract public function getType(): string;

        public function __toString(): string {}

        public function getName(): string {}

        public function getDynamicName(): string {}

        public function getCallable() {}

        public function needsCharset(): bool {}

        public function needsEnvironment(): bool {}

        public function needsContext(): bool {}

        public function needsIsSandboxed(): bool {}

        public function isAlwaysAllowedInSandbox(): bool {}

        public function isVariadic(): bool {}

        public function isDeprecated(): bool {}

        public function triggerDeprecation(?string $file = null, ?int $line = null): void {}

        public function getArguments(): array {}

        /** @deprecated use withDynamicArguments() */
        public function setArguments(array $arguments): void {}

        /** @deprecated use triggerDeprecation() */
        public function getDeprecatingPackage(): string {}

        /** @deprecated use triggerDeprecation() */
        public function getDeprecatedVersion(): string {}

        /** @deprecated use triggerDeprecation() */
        public function getAlternative(): ?string {}

        public function withDynamicArguments(string $name, string $dynamicName, array $arguments): static {}

        public function getMinimalNumberOfRequiredArguments(): int {}
    }

    final class TwigFilter extends \Shopware\PHPExtension\Twig\AbstractTwigCallable {
        public function getNodeClass(): string {}

        public function getType(): string {}

        public function getSafe(\Shopware\PHPExtension\Twig\Node\Node $filterArgs): ?array {}

        public function getPreservesSafety(): array {}

        public function getPreEscape(): ?string {}
    }

    final class TwigFunction extends \Shopware\PHPExtension\Twig\AbstractTwigCallable {
        public function getNodeClass(): string {}

        public function getType(): string {}

        public function getParserCallable(): ?callable {}

        public function getSafe(\Shopware\PHPExtension\Twig\Node\Node $functionArgs): ?array {}
    }

    final class TwigTest extends \Shopware\PHPExtension\Twig\AbstractTwigCallable {
        public function getNodeClass(): string {}

        public function getType(): string {}

        public function needsCharset(): bool {}

        public function needsEnvironment(): bool {}

        public function needsContext(): bool {}

        public function hasOneMandatoryArgument(): bool {}
    }

    class FileExtensionEscapingStrategy {
        public static function guess(string $name) {}
    }

    final class DeprecatedCallableInfo {
        public function __construct(string $package, string $version, ?string $altName = null, ?string $altPackage = null, ?string $altVersion = null) {}

        public function setType(string $type): void {}

        public function setName(string $name): void {}

        public function triggerDeprecation(?string $file = null, ?int $line = null): void {}
    }

    final class ExtensionSet {
        public function initRuntime(): void {}

        public function isInitialized(): bool {}

        public function hasExtension(string $class): bool {}

        public function getExtension(string $class): \Shopware\PHPExtension\Twig\Extension\ExtensionInterface {}

        /** What `Environment::getExtension()` gives. */
        public function extensionFor(string $class, \Shopware\PHPExtension\Twig\Environment $env): \Shopware\PHPExtension\Twig\Extension\ExtensionInterface {}

        /** An extension can be the runtime of its own functions. */
        public function asRuntime(string $class): ?\Shopware\PHPExtension\Twig\Extension\ExtensionInterface {}

        public function getExtensions(): array {}

        public function addExtension(\Shopware\PHPExtension\Twig\Extension\ExtensionInterface $extension): void {}

        public function getLastModified(): int {}

        public function resetGlobals(): void {}

        public function getGlobals(): array {}

        public function addFilter(\Shopware\PHPExtension\Twig\TwigFilter $filter): void {}

        public function addFunction(\Shopware\PHPExtension\Twig\TwigFunction $function): void {}

        public function addTest(\Shopware\PHPExtension\Twig\TwigTest $test): void {}

        public function getFilters(): array {}

        public function getFunctions(): array {}

        public function getTests(): array {}

        public function getFilter(string $name): ?\Shopware\PHPExtension\Twig\TwigFilter {}

        public function getFunction(string $name): ?\Shopware\PHPExtension\Twig\TwigFunction {}

        public function getTest(string $name): ?\Shopware\PHPExtension\Twig\TwigTest {}

        /** Tags, node visitors and operators, those of Twig included. */
        public function syntax(): \Shopware\PHPExtension\Twig\Internal\Php\Syntax {}

        /** Whether something was added that only templates compiled to PHP can have. */
        public function needsPhp(): bool {}

        /** The native engine has all of these extensions itself. */
        public static function isNative(\Shopware\PHPExtension\Twig\Extension\ExtensionInterface $extension): bool {}

        /** The sandbox of the `sandbox` option, for templates that are compiled to PHP. */
        public function addSandbox(\Shopware\PHPExtension\Twig\Extension\SandboxExtension $extension): void {}

        /** What was added directly and changes the compiled code. */
        public function getStagedSignature(): string {}

        /** For an own lexer, parser or compiler. */
        public function requirePhp(): void {}

        /** A callable of an extension, or one that Twig brings along. */
        public function any(string $kind, string $name): ?\Shopware\PHPExtension\Twig\AbstractTwigCallable {}

        public function every(string $kind): array {}

        public function addTokenParser(\Shopware\PHPExtension\Twig\TokenParser\TokenParserInterface $parser): void {}

        public function addNodeVisitor(\Shopware\PHPExtension\Twig\NodeVisitor\NodeVisitorInterface $visitor): void {}

        public function registerUndefinedTokenParserCallback(callable $callable): void {}

        public function registerUndefinedFilterCallback(callable $callable): void {}

        public function registerUndefinedFunctionCallback(callable $callable): void {}

        public function registerUndefinedTestCallback(callable $callable): void {}
    }

    final class BlockChain {
        /**
         * @param iterable<string|TemplateWrapper|self> $templates Templates and nested chains ordered from highest to lowest precedence
         * @param array<string, mixed>                  $context   Default variables used to resolve dynamic parent expressions
         */
        public function __construct(\Shopware\PHPExtension\Twig\Environment $env, iterable $templates, array $context = []) {}

        /**
         * @param array<string, mixed> $context
         */
        public function hasBlock(string $name, array $context = []): bool {}

        /**
         * @param array<string, mixed> $context
         *
         * @return string[]
         */
        public function getBlockNames(array $context = []): array {}

        /**
         * Returns the source of the template that defines a block and the line of its tag in that template.
         *
         * @param array<string, mixed> $context
         *
         * @return array{Source, int|null}
         */
        public function getBlockSource(string $name, array $context = []): array {}

        /**
         * @param array<string, mixed> $context
         *
         * @return iterable<scalar|\Stringable|null>
         */
        public function streamBlock(string $name, array $context = []): iterable {}

        /**
         * @param array<string, mixed> $context
         */
        public function renderBlock(string $name, array $context = []): string {}

        /**
         * @param array<string, mixed> $context
         */
        public function displayBlock(string $name, array $context = []): void {}
    }

    class Compiler {
        public function __construct(\Shopware\PHPExtension\Twig\Environment $env) {}

        public function getEnvironment(): \Shopware\PHPExtension\Twig\Environment {}

        public function getSource(): string {}

        /**
         * @return $this
         */
        public function reset(int $indentation = 0) {}

        /**
         * @return $this
         */
        public function compile(\Shopware\PHPExtension\Twig\Node\Node $node, int $indentation = 0) {}

        /**
         * @return $this
         */
        public function subcompile(\Shopware\PHPExtension\Twig\Node\Node $node, bool $raw = true) {}

        /**
         * Adds a raw string to the compiled code.
         *
         * @return $this
         */
        public function raw(string $string) {}

        /**
         * Writes a string to the compiled code by adding indentation.
         *
         * @return $this
         */
        public function write(...$strings) {}

        /**
         * Adds a quoted string to the compiled code.
         *
         * @return $this
         */
        public function string(string $value) {}

        /**
         * Returns a PHP representation of a given value.
         *
         * @return $this
         */
        public function repr($value) {}

        /**
         * @return $this
         */
        public function addDebugInfo(\Shopware\PHPExtension\Twig\Node\Node $node) {}

        public function getDebugInfo(): array {}

        /**
         * @return $this
         */
        public function indent(int $step = 1) {}

        /**
         * @return $this
         *
         * @throws \LogicException When trying to outdent too much so the indentation would become negative
         */
        public function outdent(int $step = 1) {}

        public function getVarName(): string {}
    }

    class ExpressionParser {
        public const OPERATOR_LEFT = 1;

        public const OPERATOR_RIGHT = 2;

        public function __construct(\Shopware\PHPExtension\Twig\Parser $parser, \Shopware\PHPExtension\Twig\Environment $env) {}

        public function parseExpression($precedence = 0) {}

        /**
         * @deprecated since Twig 3.21
         */
        public function parsePrimaryExpression() {}

        /**
         * @deprecated since Twig 3.21
         */
        public function parseStringExpression() {}

        /**
         * @deprecated since Twig 3.11, use parseExpression() instead
         */
        public function parseArrayExpression() {}

        /**
         * @deprecated since Twig 3.21
         */
        public function parseSequenceExpression() {}

        /**
         * @deprecated since Twig 3.11, use parseExpression() instead
         */
        public function parseHashExpression() {}

        /**
         * @deprecated since Twig 3.21
         */
        public function parseMappingExpression() {}

        /**
         * @deprecated since Twig 3.21
         */
        public function parsePostfixExpression($node) {}

        /**
         * @deprecated since Twig 3.21
         */
        public function parseSubscriptExpression($node) {}

        /**
         * @deprecated since Twig 3.21
         */
        public function parseFilterExpression($node) {}

        /**
         * @deprecated since Twig 3.21
         */
        public function parseFilterExpressionRaw($node) {}

        /**
         * Parses arguments.
         *
         * @return Node
         *
         * @throws SyntaxError
         *
         * @deprecated since Twig 3.19 Use Shopware\PHPExtension\Twig\ExpressionParser\Infix\ArgumentsTrait::parseNamedArguments() instead
         */
        public function parseArguments() {}

        /**
         * @deprecated since Twig 3.21, use "AbstractTokenParser::parseAssignmentExpression()" instead
         */
        public function parseAssignmentExpression() {}

        /**
         * @deprecated since Twig 3.21
         */
        public function parseMultitargetExpression() {}

        /**
         * @deprecated since Twig 3.19 Use Shopware\PHPExtension\Twig\ExpressionParser\Infix\ArgumentsTrait::parseNamedArguments() instead
         */
        public function parseOnlyArguments() {}
    }

    class Lexer {
        public const STATE_DATA = 0;

        public const STATE_BLOCK = 1;

        public const STATE_VAR = 2;

        public const STATE_STRING = 3;

        public const STATE_INTERPOLATION = 4;

        public const REGEX_NAME = '/[a-zA-Z_\\x7f-\\xff][a-zA-Z0-9_\\x7f-\\xff]*/A';

        public const REGEX_STRING = '/"([^#"\\\\]*(?:\\\\.[^#"\\\\]*)*)"|\'([^\'\\\\]*(?:\\\\.[^\'\\\\]*)*)\'/As';

        public const REGEX_NUMBER = '/(?(DEFINE)
            (?<LNUM>[0-9]+(_[0-9]+)*)               # Integers (with underscores)   123_456
            (?<FRAC>\\.(?&LNUM))                     # Fractional part               .456
            (?<EXPONENT>[eE][+-]?(?&LNUM))          # Exponent part                 E+10
            (?<DNUM>(?&LNUM)(?:(?&FRAC))?)          # Decimal number                123_456.456
        )(?:(?&DNUM)(?:(?&EXPONENT))?)              #                               123_456.456E+10
        /Ax';

        public const REGEX_DQ_STRING_DELIM = '/"/A';

        public const REGEX_DQ_STRING_PART = '/[^#"\\\\]*(?:(?:\\\\.|#(?!\\{))[^#"\\\\]*)*/As';

        public const REGEX_INLINE_COMMENT = '/#[^\\n]*/A';

        public const PUNCTUATION = '()[]{}?:.,|';

        public function __construct(\Shopware\PHPExtension\Twig\Environment $env, array $options = []) {}

        public function tokenize(\Shopware\PHPExtension\Twig\Source $source): \Shopware\PHPExtension\Twig\TokenStream {}
    }

    final class NodeTraverser {
        /**
         * @param NodeVisitorInterface[] $visitors
         */
        public function __construct(\Shopware\PHPExtension\Twig\Environment $env, array $visitors = []) {}

        public function addVisitor(\Shopware\PHPExtension\Twig\NodeVisitor\NodeVisitorInterface $visitor): void {}

        /**
         * Traverses a node and calls the registered visitors.
         */
        public function traverse(\Shopware\PHPExtension\Twig\Node\Node $node): \Shopware\PHPExtension\Twig\Node\Node {}
    }

    class OperatorPrecedenceChange extends \Shopware\PHPExtension\Twig\ExpressionParser\PrecedenceChange {
        public function __construct(string $package, string $version, int $newPrecedence) {}
    }

    class Parser {
        public function __construct(\Shopware\PHPExtension\Twig\Environment $env) {}

        public function getEnvironment(): \Shopware\PHPExtension\Twig\Environment {}

        public function getVarName(): string {}

        /**
         * @throws SyntaxError
         */
        public function parse(\Shopware\PHPExtension\Twig\TokenStream $stream, $test = null, bool $dropNeedle = false): \Shopware\PHPExtension\Twig\Node\ModuleNode {}

        public function shouldIgnoreUnknownTwigCallables(): bool {}

        /**
         * Parses a discarded part of the template: what it registers (parent, blocks, macros, ...) is discarded as well.
         */
        public function subparseIgnoreUnknownTwigCallables($test, bool $dropNeedle = false): void {}

        /**
         * @throws SyntaxError
         */
        public function subparse($test, bool $dropNeedle = false): \Shopware\PHPExtension\Twig\Node\Node {}

        public function getBlockStack(): array {}

        /**
         * @return string|null
         */
        public function peekBlockStack() {}

        public function popBlockStack(): void {}

        public function pushBlockStack($name): void {}

        public function hasBlock(string $name): bool {}

        public function getBlock(string $name): \Shopware\PHPExtension\Twig\Node\Node {}

        public function setBlock(string $name, \Shopware\PHPExtension\Twig\Node\BlockNode $value): void {}

        public function hasMacro(string $name): bool {}

        public function setDocumentationTarget(\Shopware\PHPExtension\Twig\Node\Node $node): void {}

        public function setMacro(string $name, \Shopware\PHPExtension\Twig\Node\MacroNode $node): void {}

        public function addTrait($trait): void {}

        public function hasTraits(): bool {}

        /**
         * @return void
         */
        public function embedTemplate(\Shopware\PHPExtension\Twig\Node\ModuleNode $template) {}

        public function addImportedSymbol(string $type, string $alias, ?string $name = null, \Shopware\PHPExtension\Twig\Node\Expression\AbstractExpression|\Shopware\PHPExtension\Twig\Node\Expression\Variable\AssignMacroVariable|null $internalRef = null): void {}

        /**
         * @return array{name: string, node: AssignMacroVariable|null}|null
         */
        public function getImportedSymbol(string $type, string $alias) {}

        public function isMainScope(): bool {}

        public function pushLocalScope(): void {}

        public function popLocalScope(): void {}

        /**
         * @deprecated since Twig 3.21
         */
        public function getExpressionParser(): \Shopware\PHPExtension\Twig\ExpressionParser {}

        public function parseExpression(int $precedence = 0): \Shopware\PHPExtension\Twig\Node\Expression\AbstractExpression {}

        public function getParent(): ?\Shopware\PHPExtension\Twig\Node\Node {}

        /**
         * @return bool
         */
        public function hasInheritance() {}

        public function setParent(?\Shopware\PHPExtension\Twig\Node\Node $parent, bool $throwOnMultiple = true): void {}

        public function getStream(): \Shopware\PHPExtension\Twig\TokenStream {}

        public function getCurrentToken(): \Shopware\PHPExtension\Twig\Token {}

        public function getFunction(string $name, int $line): \Shopware\PHPExtension\Twig\TwigFunction {}

        public function getFilter(string $name, int $line): \Shopware\PHPExtension\Twig\TwigFilter {}

        public function getTest(int $line): \Shopware\PHPExtension\Twig\TwigTest {}
    }

    final class Token implements \Stringable {
        public const EOF_TYPE = -1;

        public const TEXT_TYPE = 0;

        public const BLOCK_START_TYPE = 1;

        public const VAR_START_TYPE = 2;

        public const BLOCK_END_TYPE = 3;

        public const VAR_END_TYPE = 4;

        public const NAME_TYPE = 5;

        public const NUMBER_TYPE = 6;

        public const STRING_TYPE = 7;

        public const OPERATOR_TYPE = 8;

        public const PUNCTUATION_TYPE = 9;

        public const INTERPOLATION_START_TYPE = 10;

        public const INTERPOLATION_END_TYPE = 11;

        public const ARROW_TYPE = 12;

        public const SPREAD_TYPE = 13;

        /**
         * @param non-negative-int|null $offset
         */
        public function __construct(int $type, $value, int $lineno, ?int $offset = null, ?string $documentation = null) {}

        public function __toString(): string {}

        /**
         * Tests the current token for a type and/or a value.
         *
         * Parameters may be:
         *  * just type
         *  * type and value (or array of possible values)
         *  * just value (or array of possible values) (NAME_TYPE is used as type)
         *
         * @param array|string|int  $type   The type to test
         * @param array|string|null $values The token value
         */
        public function test($type, $values = null): bool {}

        public function getLine(): int {}

        /**
         * Returns the 0-based byte offset of the token in the source code.
         *
         * Returns null for tokens that are not tied to a source position (e.g.
         * tokens synthesized by a token parser).
         *
         * @return non-negative-int|null
         */
        public function getOffset(): ?int {}

        public function getDocumentation(): ?string {}

        /**
         * @deprecated since Twig 3.19
         */
        public function getType(): int {}

        public function getValue() {}

        public function toEnglish(): string {}

        public static function typeToString(int $type, bool $short = false): string {}

        public static function typeToEnglish(int $type): string {}
    }

    final class TokenStream implements \Stringable {
        public function __construct(array $tokens, ?\Shopware\PHPExtension\Twig\Source $source = null) {}

        public function __toString(): string {}

        public function injectTokens(array $tokens): void {}

        /**
         * Sets the pointer to the next token and returns the old one.
         */
        public function next(): \Shopware\PHPExtension\Twig\Token {}

        /**
         * Tests a token, sets the pointer to the next one and returns it or throws a syntax error.
         *
         * @return Token|null The next token if the condition is true, null otherwise
         */
        public function nextIf($primary, $secondary = null) {}

        /**
         * Tests a token and returns it or throws a syntax error.
         */
        public function expect($type, $value = null, ?string $message = null): \Shopware\PHPExtension\Twig\Token {}

        /**
         * Looks at the next token.
         */
        public function look(int $number = 1): \Shopware\PHPExtension\Twig\Token {}

        /**
         * Tests the current token.
         */
        public function test($primary, $secondary = null): bool {}

        /**
         * Checks if end of stream was reached.
         */
        public function isEOF(): bool {}

        public function getCurrent(): \Shopware\PHPExtension\Twig\Token {}

        public function getSourceContext(): \Shopware\PHPExtension\Twig\Source {}
    }

    class Markup implements \Stringable, \Countable, \JsonSerializable {
        public function __toString(): string {}

        public function count(): int {}

        public function jsonSerialize(): string {}

        public function getCharset(): string {}

        public function isSafeFor(string $strategy): bool {}

        public function withContent(string $content): \Shopware\PHPExtension\Twig\Markup {}

        public function __serialize(): array {}

        public function __unserialize(array $data): void {}

        public function __construct(string|\Stringable $content, string $charset = 'UTF-8', ?array $safeStrategies = null) {}
    }

    final class Source {
        public static function createWithLazyPath(string $code, string $name, string|\Closure $path): \Shopware\PHPExtension\Twig\Source {}

        public function getCode(): string {}

        public function getName(): string {}

        public function getPath(): string {}

        public function __serialize(): array {}

        public function __unserialize(array $data): void {}

        public function getColumn(int $offset): ?int {}

        public function __construct(string $code, string $name, string $path = '') {}
    }

    final class TemplateWrapper {
        public function render(array $context = []): string {}

        public function display(array $context = []): void {}

        public function stream(array $context = []): iterable {}

        public function streamBlock(string $name, array $context = []): iterable {}

        public function renderBlock(string $name, array $context = []): string {}

        public function displayBlock(string $name, array $context = []): void {}

        public function hasBlock(string $name, array $context = []): bool {}

        public function getBlockNames(array $context = []): array {}

        public function getTemplateName(): string {}

        public function getSourceContext(): \Shopware\PHPExtension\Twig\Source {}

        public function getDefaultEscapeStrategy(): string|false {}

        public function isOwnedBy(\Shopware\PHPExtension\Twig\Environment $env): bool {}

        /** The template as an object. A template of the native engine is compiled to PHP for that. */
        public function unwrap(?\Shopware\PHPExtension\Twig\Environment $env = null): \Shopware\PHPExtension\Twig\Template {}

        public function __construct(\Shopware\PHPExtension\Twig\Environment $env, \Shopware\PHPExtension\Twig\Template $template) {}
    }

    /**
     * A Twig 3 engine, only in builds with the Cargo feature "twig". It is independent of twig/twig, whose classes have the
     * same names in another namespace.
     *
     * Options:
     * - autoescape: "html" (default), "js", "css", "url", "html_attr", "html_attr_relaxed", "name", false or a callable
     * - strict_variables: whether unknown variables are errors, false by default
     * - sandbox: a SecurityPolicy, a SandboxExtension, or an array with the keys policy and sandboxed, or tags, filters,
     *   methods, properties, functions, tests and strict
     * - template_hierarchy: namespaces that sw_extends, sw_include, sw_embed, sw_use, sw_import and sw_from search, later
     *   ones win
     * - silent_feature_call: runs the body of sw_silent_feature_call, a callable(string $flag, \Closure $body): void
     * - template_scopes: active scopes of sw_extends, ["default"] by default
     *
     * Example usage:
     * ```php
     * $twig = new Environment(new FilesystemLoader('/app/templates'));
     * $html = $twig->render('page.html.twig', ['name' => 'Ada']);
     * ```
     */
    class Environment {
        public const VERSION = '3.32.1';

        public const VERSION_ID = 33201;

        public const MAJOR_VERSION = 3;

        public const MINOR_VERSION = 32;

        public const RELEASE_VERSION = 1;

        public const EXTRA_VERSION = '';

        public function render(string|\Shopware\PHPExtension\Twig\TemplateWrapper $name, array $context = []): string {}

        public function display(string|\Shopware\PHPExtension\Twig\TemplateWrapper $name, array $context = []): void {}

        public function load(string|\Shopware\PHPExtension\Twig\TemplateWrapper $name): \Shopware\PHPExtension\Twig\TemplateWrapper {}

        public function createTemplate(string $template, ?string $name = null): \Shopware\PHPExtension\Twig\TemplateWrapper {}

        public function resolveTemplate(string|array|\Shopware\PHPExtension\Twig\TemplateWrapper $names): \Shopware\PHPExtension\Twig\TemplateWrapper {}

        public function enableStrictVariables(): void {}

        public function disableStrictVariables(): void {}

        public function isStrictVariables(): bool {}

        public function enableDebug(): void {}

        public function disableDebug(): void {}

        public function enableAutoReload(): void {}

        public function disableAutoReload(): void {}

        public function isAutoReload(): bool {}

        public function getCache(bool $original = true): string|false {}

        /** There is nothing to store, so a directory has no effect. */
        public function setCache(string|false $cache): void {}

        public function removeCache(string $name): void {}

        public function getExpressionParsers(): \Shopware\PHPExtension\Twig\ExpressionParser\ExpressionParsers {}

        public function getTokenParsers(): array {}

        public function getTokenParser(string $name): ?\Shopware\PHPExtension\Twig\TokenParser\TokenParserInterface {}

        public function getNodeVisitors(): array {}

        public function tokenize(\Shopware\PHPExtension\Twig\Source $source): \Shopware\PHPExtension\Twig\TokenStream {}

        public function parse(\Shopware\PHPExtension\Twig\TokenStream $stream): \Shopware\PHPExtension\Twig\Node\ModuleNode {}

        public function compile(\Shopware\PHPExtension\Twig\Node\Node $node): string {}

        public function compileSource(\Shopware\PHPExtension\Twig\Source $source): string {}

        public function setParser(\Shopware\PHPExtension\Twig\Parser $parser): void {}

        public function setCompiler(\Shopware\PHPExtension\Twig\Compiler $compiler): void {}

        public function loadTemplate(string $cls, string $name, ?int $index = null): \Shopware\PHPExtension\Twig\Template {}

        public function addTokenParser(\Shopware\PHPExtension\Twig\TokenParser\TokenParserInterface $parser): void {}

        public function addNodeVisitor(\Shopware\PHPExtension\Twig\NodeVisitor\NodeVisitorInterface $visitor): void {}

        public function registerUndefinedTokenParserCallback(callable $callable): void {}

        public function isTemplateFresh(string $name, int $time): bool {}

        public function getTemplateClass(string $name, ?int $index = null): string {}

        public function __clone(): void {}

        public function useYield(): bool {}

        public function isDebug(): bool {}

        public function getCharset(): string {}

        public function setCharset(string $charset): void {}

        public function setLexer(\Shopware\PHPExtension\Twig\Lexer $lexer): void {}

        public function setLoader(\Shopware\PHPExtension\Twig\Loader\LoaderInterface $loader): void {}

        public function getLoader(): \Shopware\PHPExtension\Twig\Loader\LoaderInterface {}

        public function addGlobal(string $name, mixed $value): void {}

        public function getGlobals(): array {}

        public function mergeGlobals(array $context): array {}

        public function resetGlobals(): void {}

        public function hasExtension(string $class): bool {}

        public function getExtension(string $class): \Shopware\PHPExtension\Twig\Extension\ExtensionInterface {}

        public function addExtension(\Shopware\PHPExtension\Twig\Extension\ExtensionInterface $extension): void {}

        public function setExtensions(array $extensions): void {}

        public function getExtensions(): array {}

        public function addRuntimeLoader(\Shopware\PHPExtension\Twig\RuntimeLoader\RuntimeLoaderInterface $loader): void {}

        public function getRuntime(string $class): object {}

        public function addFilter(\Shopware\PHPExtension\Twig\TwigFilter $filter): void {}

        public function getFilter(string $name): ?\Shopware\PHPExtension\Twig\TwigFilter {}

        public function getFilters(): array {}

        public function registerUndefinedFilterCallback(callable $callable): void {}

        public function addFunction(\Shopware\PHPExtension\Twig\TwigFunction $function): void {}

        public function getFunction(string $name): ?\Shopware\PHPExtension\Twig\TwigFunction {}

        public function getFunctions(): array {}

        public function registerUndefinedFunctionCallback(callable $callable): void {}

        public function addTest(\Shopware\PHPExtension\Twig\TwigTest $test): void {}

        public function getTest(string $name): ?\Shopware\PHPExtension\Twig\TwigTest {}

        public function getTests(): array {}

        public function registerUndefinedTestCallback(callable $callable): void {}

        public function __construct(\Shopware\PHPExtension\Twig\Loader\LoaderInterface $loader, ?array $options = null) {}
    }
}

namespace Shopware\PHPExtension\Twig\Attribute {
    #[\Attribute(\Attribute::TARGET_CLASS)]
    final class YieldReady {
    }

    #[\Attribute(\Attribute::TARGET_METHOD)]
    final class FirstClassTwigCallableReady {
    }

    #[\Attribute(\Attribute::TARGET_METHOD | \Attribute::IS_REPEATABLE)]
    final class AsTwigFilter {
        public function __construct(public string $name, public ?bool $needsCharset = null, public ?bool $needsEnvironment = null, public ?bool $needsContext = null, public ?bool $needsIsSandboxed = null, public ?array $isSafe = null, public array|string|null $isSafeCallback = null, public ?string $preEscape = null, public ?array $preservesSafety = null, public ?\Shopware\PHPExtension\Twig\DeprecatedCallableInfo $deprecationInfo = null, public ?bool $alwaysAllowedInSandbox = null) {}
    }

    #[\Attribute(\Attribute::TARGET_METHOD | \Attribute::IS_REPEATABLE)]
    final class AsTwigFunction {
        public function __construct(public string $name, public ?bool $needsCharset = null, public ?bool $needsEnvironment = null, public ?bool $needsContext = null, public ?bool $needsIsSandboxed = null, public ?array $isSafe = null, public array|string|null $isSafeCallback = null, public ?\Shopware\PHPExtension\Twig\DeprecatedCallableInfo $deprecationInfo = null, public ?bool $alwaysAllowedInSandbox = null) {}
    }

    #[\Attribute(\Attribute::TARGET_METHOD | \Attribute::IS_REPEATABLE)]
    final class AsTwigTest {
        public function __construct(public string $name, public ?bool $needsCharset = null, public ?bool $needsEnvironment = null, public ?bool $needsContext = null, public ?bool $needsIsSandboxed = null, public ?\Shopware\PHPExtension\Twig\DeprecatedCallableInfo $deprecationInfo = null, public ?bool $alwaysAllowedInSandbox = null) {}
    }
}

namespace Shopware\PHPExtension\Twig\Cache {
    interface CacheInterface {
        /**
         * Generates a cache key for the given template class name.
         */
        public function generateKey(string $name, string $className): string;

        /**
         * Writes the compiled template to cache.
         *
         * @param string $content The template representation as a PHP class
         */
        public function write(string $key, string $content): void;

        /**
         * Loads a template from the cache.
         */
        public function load(string $key): void;

        /**
         * Returns the modification timestamp of a key.
         */
        public function getTimestamp(string $key): int;
    }

    final class ChainCache implements \Shopware\PHPExtension\Twig\Cache\CacheInterface, \Shopware\PHPExtension\Twig\Cache\RemovableCacheInterface {
        /**
         * @param iterable<CacheInterface> $caches The ordered list of caches used to store and fetch cached items
         */
        public function __construct(iterable $caches) {}

        public function generateKey(string $name, string $className): string {}

        public function write(string $key, string $content): void {}

        public function load(string $key): void {}

        public function getTimestamp(string $key): int {}

        public function remove(string $name, string $cls): void {}
    }

    class FilesystemCache implements \Shopware\PHPExtension\Twig\Cache\CacheInterface, \Shopware\PHPExtension\Twig\Cache\RemovableCacheInterface {
        public const FORCE_BYTECODE_INVALIDATION = 1;

        public function __construct(string $directory, int $options = 0) {}

        public function generateKey(string $name, string $className): string {}

        public function load(string $key): void {}

        public function write(string $key, string $content): void {}

        public function remove(string $name, string $cls): void {}

        public function getTimestamp(string $key): int {}
    }

    final class NullCache implements \Shopware\PHPExtension\Twig\Cache\CacheInterface, \Shopware\PHPExtension\Twig\Cache\RemovableCacheInterface {
        public function generateKey(string $name, string $className): string {}

        public function write(string $key, string $content): void {}

        public function load(string $key): void {}

        public function getTimestamp(string $key): int {}

        public function remove(string $name, string $cls): void {}
    }

    class ReadOnlyFilesystemCache extends \Shopware\PHPExtension\Twig\Cache\FilesystemCache {
        public function write(string $key, string $content): void {}
    }

    interface RemovableCacheInterface {
        public function remove(string $name, string $cls): void;
    }
}

namespace Shopware\PHPExtension\Twig\Error {
    class Error extends \Exception {
        public function __construct(string $message, int $lineno = -1, ?\Shopware\PHPExtension\Twig\Source $source = null, ?\Throwable $previous = null, ?int $columnno = null) {}

        public function getRawMessage(): string {}

        public function getTemplateLine(): int {}

        public function setTemplateLine(int $lineno): void {}

        public function getTemplateColumn(): ?int {}

        public function setTemplateColumn(?int $columnno): void {}

        public function getSourceContext(): ?\Shopware\PHPExtension\Twig\Source {}

        public function setSourceContext(?\Shopware\PHPExtension\Twig\Source $source = null): void {}

        /** The engine always knows the place. */
        public function guess(): void {}

        public function appendMessage($rawMessage): void {}
    }

    class SyntaxError extends \Shopware\PHPExtension\Twig\Error\Error {
        public function addSuggestions(string $name, array $items): void {}
    }

    class RuntimeError extends \Shopware\PHPExtension\Twig\Error\Error {
    }

    class LoaderError extends \Shopware\PHPExtension\Twig\Error\Error {
    }
}

namespace Shopware\PHPExtension\Twig\ExpressionParser {
    abstract class AbstractExpressionParser implements \Shopware\PHPExtension\Twig\ExpressionParser\ExpressionParserInterface {
        public function __toString(): string {}

        public function getPrecedenceChange(): ?\Shopware\PHPExtension\Twig\ExpressionParser\PrecedenceChange {}

        public function getAliases(): array {}

        public function getOperatorTokens(): array {}
    }

    interface ExpressionParserDescriptionInterface {
        public function getDescription(): string;
    }

    interface ExpressionParserInterface extends \Stringable {
        public function __toString(): string;

        public function getName(): string;

        public function getPrecedence(): int;

        public function getPrecedenceChange(): ?\Shopware\PHPExtension\Twig\ExpressionParser\PrecedenceChange;

        /**
         * @return array<string>
         */
        public function getAliases(): array;
    }

    enum InfixAssociativity implements \UnitEnum {
        case Left;

        case Right;
    }

    interface InfixExpressionParserInterface extends \Shopware\PHPExtension\Twig\ExpressionParser\ExpressionParserInterface {
        /**
         * @throws SyntaxError
         */
        public function parse(\Shopware\PHPExtension\Twig\Parser $parser, \Shopware\PHPExtension\Twig\Node\Expression\AbstractExpression $left, \Shopware\PHPExtension\Twig\Token $token): \Shopware\PHPExtension\Twig\Node\Expression\AbstractExpression;

        public function getAssociativity(): \Shopware\PHPExtension\Twig\ExpressionParser\InfixAssociativity;
    }

    class PrecedenceChange {
        public function __construct(string $package, string $version, int $newPrecedence) {}

        public function getPackage(): string {}

        public function getVersion(): string {}

        public function getNewPrecedence(): int {}
    }

    interface PrefixExpressionParserInterface extends \Shopware\PHPExtension\Twig\ExpressionParser\ExpressionParserInterface {
        /**
         * @throws SyntaxError
         */
        public function parse(\Shopware\PHPExtension\Twig\Parser $parser, \Shopware\PHPExtension\Twig\Token $token): \Shopware\PHPExtension\Twig\Node\Expression\AbstractExpression;
    }
}

namespace Shopware\PHPExtension\Twig\ExpressionParser\Infix {
    trait ArgumentsTrait {
    }
}

namespace Shopware\PHPExtension\Twig\Extension {
    interface ExtensionInterface {
        /** @return TokenParserInterface[] */
        public function getTokenParsers();

        /** @return NodeVisitorInterface[] */
        public function getNodeVisitors();

        /** @return array<array> First the unary operators, then the binary ones */
        public function getOperators();

        /** @return TwigFilter[] */
        public function getFilters();

        /** @return TwigTest[] */
        public function getTests();

        /** @return TwigFunction[] */
        public function getFunctions();
    }

    interface LastModifiedExtensionInterface extends \Shopware\PHPExtension\Twig\Extension\ExtensionInterface {
        public function getLastModified(): int;
    }

    interface GlobalsInterface {
        public function getGlobals(): array;
    }

    abstract class AbstractExtension implements \Shopware\PHPExtension\Twig\Extension\LastModifiedExtensionInterface {
        /** This engine cannot use own tags. */
        public function getTokenParsers() {}

        /** This engine cannot use node visitors. */
        public function getNodeVisitors() {}

        /** This engine cannot use own operators. */
        public function getOperators() {}

        /** This engine cannot use own operators. */
        public function getExpressionParsers(): array {}

        public function getFilters() {}

        public function getTests() {}

        public function getFunctions() {}

        public function getLastModified(): int {}
    }

    final class CoreExtension extends \Shopware\PHPExtension\Twig\Extension\AbstractExtension {
        public const ARRAY_LIKE_CLASSES = ['ArrayIterator', 'ArrayObject', 'CachingIterator', 'RecursiveArrayIterator', 'RecursiveCachingIterator', 'SplDoublyLinkedList', 'SplFixedArray', 'SplObjectStorage', 'SplQueue', 'SplStack', 'WeakMap'];

        public static function __callStatic(string $name, array $arguments): mixed {}

        public function __call(string $name, array $arguments): mixed {}

        public function getTokenParsers(): array {}

        public function getFilters(): array {}

        public function getFunctions(): array {}

        public function getTests(): array {}

        public function getNodeVisitors(): array {}

        public function getExpressionParsers(): array {}

        public function setDateFormat(?string $format = null, ?string $dateIntervalFormat = null): void {}

        public function getDateFormat(): array {}

        public function setTimezone(\DateTimeZone|string $timezone): void {}

        public function getTimezone(): \DateTimeZone {}

        public function setNumberFormat(int $decimal, string $decimalPoint, string $thousandSep): void {}

        public function getNumberFormat(): array {}

        public function formatDate($date, $format = null, $timezone = null): string {}

        /** The time zone `false` keeps that of the date. */
        public function convertDate($date = null, $timezone = null) {}

        public function formatNumber($number, $decimal = null, $decimalPoint = null, $thousandSep = null): string {}
    }

    final class EscaperExtension extends \Shopware\PHPExtension\Twig\Extension\AbstractExtension {
        public function __construct($defaultStrategy = 'html') {}

        public function setDefaultStrategy($defaultStrategy): void {}

        public function getDefaultStrategy(string $name) {}

        public function getTokenParsers(): array {}

        public function getNodeVisitors(): array {}

        public function getFilters(): array {}

        public function setEnvironment(\Shopware\PHPExtension\Twig\Environment $environment): void {}

        public function setEscaperRuntime(\Shopware\PHPExtension\Twig\Runtime\EscaperRuntime $escaper): void {}

        public function setEscaper($strategy, callable $callable): void {}

        public function getEscapers() {}

        public function setSafeClasses(array $safeClasses = []): void {}

        public function addSafeClass(string $class, array $strategies): void {}
    }

    final class SandboxExtension extends \Shopware\PHPExtension\Twig\Extension\AbstractExtension {
        public function __construct(\Shopware\PHPExtension\Twig\Sandbox\SecurityPolicyInterface $policy, $sandboxed = false, ?\Shopware\PHPExtension\Twig\Sandbox\SourcePolicyInterface $sourcePolicy = null) {}

        public function enableSandbox(): void {}

        public function disableSandbox(): void {}

        public function isSandboxed(?\Shopware\PHPExtension\Twig\Source $source = null): bool {}

        public function isSandboxedGlobally(): bool {}

        public function checkSecurity($tags, $filters, $functions, $tests = [], $source = null): void {}

        public function checkMethodAllowed($obj, $method, int $lineno = -1, ?\Shopware\PHPExtension\Twig\Source $source = null): void {}

        public function checkPropertyAllowed($obj, $property, int $lineno = -1, ?\Shopware\PHPExtension\Twig\Source $source = null): void {}

        /** Gives the value back, or what replaces an iterator that had to be read. */
        public function ensureToStringAllowed($obj, int $lineno = -1, ?\Shopware\PHPExtension\Twig\Source $source = null) {}

        public function ensureSpreadAllowed(iterable $obj, int $lineno = -1, ?\Shopware\PHPExtension\Twig\Source $source = null): array {}

        public function getSecurityPolicy(): \Shopware\PHPExtension\Twig\Sandbox\SecurityPolicyInterface {}

        public function setSecurityPolicy(\Shopware\PHPExtension\Twig\Sandbox\SecurityPolicyInterface $policy): void {}

        public function getTokenParsers(): array {}

        public function getNodeVisitors(): array {}
    }

    final class SandboxBridgeExtension extends \Shopware\PHPExtension\Twig\Extension\AbstractExtension {
        public function getFunctions(): array {}
    }

    final class StringLoaderExtension extends \Shopware\PHPExtension\Twig\Extension\AbstractExtension {
        public function getFunctions(): array {}

        public static function templateFromString(\Shopware\PHPExtension\Twig\Environment $env, \Stringable|string $template, ?string $name = null): \Shopware\PHPExtension\Twig\TemplateWrapper {}
    }

    final class DebugExtension extends \Shopware\PHPExtension\Twig\Extension\AbstractExtension {
        public function getFunctions(): array {}

        public static function dump(\Shopware\PHPExtension\Twig\Environment $env, $context, ...$vars) {}
    }

    final class OptimizerExtension extends \Shopware\PHPExtension\Twig\Extension\AbstractExtension {
        public function __construct(int $optimizers = -1) {}

        public function getNodeVisitors(): array {}
    }

    class ProfilerExtension extends \Shopware\PHPExtension\Twig\Extension\AbstractExtension {
        public function __construct(\Shopware\PHPExtension\Twig\Profiler\Profile $profile) {}

        public function enter(\Shopware\PHPExtension\Twig\Profiler\Profile $profile) {}

        public function leave(\Shopware\PHPExtension\Twig\Profiler\Profile $profile) {}

        public function getNodeVisitors(): array {}
    }

    class AttributeExtension extends \Shopware\PHPExtension\Twig\Extension\AbstractExtension {
        public function __construct(?string $class = null) {}

        final public function getClass(): string {}

        final public function getFilters(): array {}

        final public function getFunctions(): array {}

        final public function getTests(): array {}

        public function getLastModified(): int {}
    }

    interface RuntimeExtensionInterface {
    }
}

namespace Shopware\PHPExtension\Twig\Loader {
    class FilesystemLoader implements \Shopware\PHPExtension\Twig\Loader\LoaderInterface {
        public const MAIN_NAMESPACE = '__main__';

        public function __construct($paths = [], ?string $rootPath = null) {}

        public function getPaths(string $namespace = self::MAIN_NAMESPACE): array {}

        public function getNamespaces(): array {}

        public function setPaths($paths, string $namespace = self::MAIN_NAMESPACE): void {}

        public function addPath(string $path, string $namespace = self::MAIN_NAMESPACE, bool $check = true): void {}

        public function prependPath(string $path, string $namespace = self::MAIN_NAMESPACE, bool $check = true): void {}

        public function getSourceContext(string $name): \Shopware\PHPExtension\Twig\Source {}

        public function getCacheKey(string $name): string {}

        public function exists(string $name) {}

        public function isFresh(string $name, int $time): bool {}
    }

    final class ChainLoader implements \Shopware\PHPExtension\Twig\Loader\LoaderInterface {
        /** An iterator is only read when a template is needed. */
        public function __construct(iterable $loaders = []) {}

        public function addLoader(\Shopware\PHPExtension\Twig\Loader\LoaderInterface $loader): void {}

        public function getLoaders(): array {}

        public function getSourceContext(string $name): \Shopware\PHPExtension\Twig\Source {}

        public function exists(string $name): bool {}

        public function getCacheKey(string $name): string {}

        public function isFresh(string $name, int $time): bool {}
    }

    final class ArrayLoader implements \Shopware\PHPExtension\Twig\Loader\LoaderInterface {
        public function setTemplate(string $name, string $template): void {}

        public function getSourceContext(string $name): \Shopware\PHPExtension\Twig\Source {}

        public function getCacheKey(string $name): string {}

        public function isFresh(string $name, int $time): bool {}

        public function exists(string $name): bool {}

        public function __construct(?array $templates = null) {}
    }

    interface LoaderInterface {
        public function getSourceContext(string $name): \Shopware\PHPExtension\Twig\Source;

        public function getCacheKey(string $name): string;

        public function isFresh(string $name, int $time): bool;

        public function exists(string $name): bool;
    }
}

namespace Shopware\PHPExtension\Twig\Node {
    class AutoEscapeNode extends \Shopware\PHPExtension\Twig\Node\Node {
        public function __construct($value, \Shopware\PHPExtension\Twig\Node\Node $body, int $lineno) {}

        public function compile(\Shopware\PHPExtension\Twig\Compiler $compiler): void {}
    }

    class BlockNode extends \Shopware\PHPExtension\Twig\Node\Node {
        public function __construct(string $name, \Shopware\PHPExtension\Twig\Node\Node $body, int $lineno) {}

        public function compile(\Shopware\PHPExtension\Twig\Compiler $compiler): void {}
    }

    class BlockReferenceNode extends \Shopware\PHPExtension\Twig\Node\Node implements \Shopware\PHPExtension\Twig\Node\NodeOutputInterface {
        public function __construct(string $name, int $lineno) {}

        public function compile(\Shopware\PHPExtension\Twig\Compiler $compiler): void {}
    }

    class BodyNode extends \Shopware\PHPExtension\Twig\Node\Node {
    }

    class CaptureNode extends \Shopware\PHPExtension\Twig\Node\Node {
        public function __construct(\Shopware\PHPExtension\Twig\Node\Node $body, int $lineno) {}

        public function compile(\Shopware\PHPExtension\Twig\Compiler $compiler): void {}
    }

    class CheckSecurityCallNode extends \Shopware\PHPExtension\Twig\Node\Node {
        /**
         * @return void
         */
        public function compile(\Shopware\PHPExtension\Twig\Compiler $compiler) {}
    }

    class CheckSecurityNode extends \Shopware\PHPExtension\Twig\Node\Node {
        /**
         * @param array<string, int> $usedFilters
         * @param array<string, int> $usedTags
         * @param array<string, int> $usedFunctions
         * @param array<string, int> $usedTests
         */
        public function __construct(array $usedFilters, array $usedTags, array $usedFunctions, array $usedTests = []) {}

        public function compile(\Shopware\PHPExtension\Twig\Compiler $compiler): void {}
    }

    class CheckToStringNode extends \Shopware\PHPExtension\Twig\Node\Expression\AbstractExpression {
        public function __construct(\Shopware\PHPExtension\Twig\Node\Expression\AbstractExpression $expr, bool $spread = false) {}

        public function compile(\Shopware\PHPExtension\Twig\Compiler $compiler): void {}
    }

    interface CoercesChildrenToStringInterface {
        /**
         * Returns the names of the child nodes that will be coerced to
         * string when this node is evaluated.
         *
         * @return string[]
         */
        public function getStringCoercedChildNames(): array;
    }

    class ConfigNode extends \Shopware\PHPExtension\Twig\Node\Node {
        public function __construct(int $lineno) {}
    }

    class DeprecatedNode extends \Shopware\PHPExtension\Twig\Node\Node implements \Shopware\PHPExtension\Twig\Node\CoercesChildrenToStringInterface {
        public function __construct(\Shopware\PHPExtension\Twig\Node\Expression\AbstractExpression $expr, int $lineno) {}

        public function compile(\Shopware\PHPExtension\Twig\Compiler $compiler): void {}

        public function getStringCoercedChildNames(): array {}
    }

    class DoNode extends \Shopware\PHPExtension\Twig\Node\Node {
        public function __construct(\Shopware\PHPExtension\Twig\Node\Expression\AbstractExpression $expr, int $lineno) {}

        public function compile(\Shopware\PHPExtension\Twig\Compiler $compiler): void {}
    }

    class EmbedNode extends \Shopware\PHPExtension\Twig\Node\IncludeNode {
        public function __construct(string $name, int $index, ?\Shopware\PHPExtension\Twig\Node\Expression\AbstractExpression $variables, bool $only, bool $ignoreMissing, int $lineno) {}
    }

    final class EmptyNode extends \Shopware\PHPExtension\Twig\Node\Node {
        public function __construct(int $lineno = 0) {}

        public function setNode(string $name, \Shopware\PHPExtension\Twig\Node\Node $node): void {}
    }

    class FlushNode extends \Shopware\PHPExtension\Twig\Node\Node {
        public function __construct(int $lineno) {}

        public function compile(\Shopware\PHPExtension\Twig\Compiler $compiler): void {}
    }

    class ForElseNode extends \Shopware\PHPExtension\Twig\Node\Node {
        public function __construct(\Shopware\PHPExtension\Twig\Node\Node $body, int $lineno) {}

        public function compile(\Shopware\PHPExtension\Twig\Compiler $compiler): void {}
    }

    class ForLoopNode extends \Shopware\PHPExtension\Twig\Node\Node {
        public function __construct(int $lineno) {}

        public function compile(\Shopware\PHPExtension\Twig\Compiler $compiler): void {}
    }

    class ForNode extends \Shopware\PHPExtension\Twig\Node\Node {
        public function __construct(\Shopware\PHPExtension\Twig\Node\Expression\Variable\AssignContextVariable $keyTarget, \Shopware\PHPExtension\Twig\Node\Expression\Variable\AssignContextVariable $valueTarget, \Shopware\PHPExtension\Twig\Node\Expression\AbstractExpression $seq, ?\Shopware\PHPExtension\Twig\Node\Node $ifexpr, \Shopware\PHPExtension\Twig\Node\Node $body, ?\Shopware\PHPExtension\Twig\Node\Node $else, int $lineno) {}

        public function compile(\Shopware\PHPExtension\Twig\Compiler $compiler): void {}
    }

    class IfNode extends \Shopware\PHPExtension\Twig\Node\Node {
        public function __construct(\Shopware\PHPExtension\Twig\Node\Node $tests, ?\Shopware\PHPExtension\Twig\Node\Node $else, int $lineno) {}

        public function compile(\Shopware\PHPExtension\Twig\Compiler $compiler): void {}
    }

    class ImportNode extends \Shopware\PHPExtension\Twig\Node\Node implements \Shopware\PHPExtension\Twig\Node\CoercesChildrenToStringInterface {
        public function __construct(\Shopware\PHPExtension\Twig\Node\Expression\AbstractExpression $expr, \Shopware\PHPExtension\Twig\Node\Expression\AbstractExpression|\Shopware\PHPExtension\Twig\Node\Expression\Variable\AssignMacroVariable $var, int $lineno) {}

        public function compile(\Shopware\PHPExtension\Twig\Compiler $compiler): void {}

        public function getStringCoercedChildNames(): array {}
    }

    class IncludeNode extends \Shopware\PHPExtension\Twig\Node\Node implements \Shopware\PHPExtension\Twig\Node\NodeOutputInterface, \Shopware\PHPExtension\Twig\Node\CoercesChildrenToStringInterface {
        public function __construct(\Shopware\PHPExtension\Twig\Node\Expression\AbstractExpression $expr, ?\Shopware\PHPExtension\Twig\Node\Expression\AbstractExpression $variables, bool $only, bool $ignoreMissing, int $lineno) {}

        public function compile(\Shopware\PHPExtension\Twig\Compiler $compiler): void {}

        public function getStringCoercedChildNames(): array {}
    }

    class MacroNode extends \Shopware\PHPExtension\Twig\Node\Node {
        public const VARARGS_NAME = 'varargs';

        /**
         * @param BodyNode        $body
         * @param ArrayExpression $arguments
         */
        public function __construct(string $name, \Shopware\PHPExtension\Twig\Node\Node $body, \Shopware\PHPExtension\Twig\Node\Node $arguments, int $lineno, ?string $variadicName = null) {}

        public function compile(\Shopware\PHPExtension\Twig\Compiler $compiler): void {}
    }

    final class MacrosNode extends \Shopware\PHPExtension\Twig\Node\Node {
        /**
         * @param array<string, MacroNode> $macros
         */
        public function __construct(array $macros = []) {}

        public function setNode(string $name, \Shopware\PHPExtension\Twig\Node\Node $node): void {}

        public function compile(\Shopware\PHPExtension\Twig\Compiler $compiler): void {}
    }

    final class ModuleNode extends \Shopware\PHPExtension\Twig\Node\Node implements \Shopware\PHPExtension\Twig\Node\CoercesChildrenToStringInterface {
        /**
         * @param BodyNode   $body
         * @param MacrosNode $macros
         */
        public function __construct(\Shopware\PHPExtension\Twig\Node\Node $body, ?\Shopware\PHPExtension\Twig\Node\Expression\AbstractExpression $parent, \Shopware\PHPExtension\Twig\Node\Node $blocks, \Shopware\PHPExtension\Twig\Node\Node $macros, \Shopware\PHPExtension\Twig\Node\Node $traits, $embeddedTemplates, \Shopware\PHPExtension\Twig\Source $source) {}

        public function setIndex($index): void {}

        public function compile(\Shopware\PHPExtension\Twig\Compiler $compiler): void {}

        public function getStringCoercedChildNames(): array {}
    }

    class NameDeprecation {
        public function __construct(string $package = '', string $version = '', string $newName = '') {}

        public function getPackage(): string {}

        public function getVersion(): string {}

        public function getNewName(): string {}
    }

    class Node implements \Countable, \IteratorAggregate, \Stringable {
        /**
         * @param array<string|int, Node> $nodes      An array of named nodes
         * @param array                   $attributes An array of attributes (should not be nodes)
         * @param int                     $lineno     The line number
         */
        public function __construct(array $nodes = [], array $attributes = [], int $lineno = 0) {}

        public function __toString(): string {}

        public function __clone() {}

        /**
         * @return void
         */
        public function compile(\Shopware\PHPExtension\Twig\Compiler $compiler) {}

        public function getTemplateLine(): int {}

        public function getNodeTag(): ?string {}

        public function getDocumentation(): ?string {}

        public function hasAttribute(string $name): bool {}

        public function getAttribute(string $name) {}

        public function setAttribute(string $name, $value): void {}

        public function deprecateAttribute(string $name, \Shopware\PHPExtension\Twig\Node\NameDeprecation $dep): void {}

        public function removeAttribute(string $name): void {}

        /**
         * @param string|int $name
         */
        public function hasNode(string $name): bool {}

        /**
         * @param string|int $name
         */
        public function getNode(string $name): \Shopware\PHPExtension\Twig\Node\Node {}

        /**
         * @param string|int $name
         */
        public function setNode(string $name, \Shopware\PHPExtension\Twig\Node\Node $node): void {}

        /**
         * @param string|int $name
         */
        public function removeNode(string $name): void {}

        /**
         * @param string|int $name
         */
        public function deprecateNode(string $name, \Shopware\PHPExtension\Twig\Node\NameDeprecation $dep): void {}

        /**
         * @return int
         */
        public function count() {}

        public function getIterator(): \Traversable {}

        public function getTemplateName(): ?string {}

        public function setSourceContext(\Shopware\PHPExtension\Twig\Source $source): void {}

        public function getSourceContext(): ?\Shopware\PHPExtension\Twig\Source {}
    }

    interface NodeCaptureInterface {
    }

    final class NodeDocumentation {
        public static function add(\Shopware\PHPExtension\Twig\Node\Node $node, \Shopware\PHPExtension\Twig\Token ...$tokens): void {}

        public static function move(\Shopware\PHPExtension\Twig\Node\Node $source, \Shopware\PHPExtension\Twig\Node\Node $target): void {}
    }

    interface NodeOutputInterface {
    }

    final class Nodes extends \Shopware\PHPExtension\Twig\Node\Node {
        public function __construct(array $nodes = [], int $lineno = 0) {}
    }

    class PrintNode extends \Shopware\PHPExtension\Twig\Node\Node implements \Shopware\PHPExtension\Twig\Node\NodeOutputInterface, \Shopware\PHPExtension\Twig\Node\CoercesChildrenToStringInterface {
        public function __construct(\Shopware\PHPExtension\Twig\Node\Expression\AbstractExpression $expr, int $lineno) {}

        public function compile(\Shopware\PHPExtension\Twig\Compiler $compiler): void {}

        public function getStringCoercedChildNames(): array {}
    }

    class SandboxNode extends \Shopware\PHPExtension\Twig\Node\Node {
        public function __construct(\Shopware\PHPExtension\Twig\Node\Node $body, int $lineno) {}

        public function compile(\Shopware\PHPExtension\Twig\Compiler $compiler): void {}
    }

    class SetNode extends \Shopware\PHPExtension\Twig\Node\Node implements \Shopware\PHPExtension\Twig\Node\NodeCaptureInterface {
        public function __construct(bool $capture, \Shopware\PHPExtension\Twig\Node\Node $names, \Shopware\PHPExtension\Twig\Node\Node $values, int $lineno) {}

        public function compile(\Shopware\PHPExtension\Twig\Compiler $compiler): void {}
    }

    class TextNode extends \Shopware\PHPExtension\Twig\Node\Node implements \Shopware\PHPExtension\Twig\Node\NodeOutputInterface {
        public function __construct(string $data, int $lineno) {}

        public function compile(\Shopware\PHPExtension\Twig\Compiler $compiler): void {}

        public function isBlank(): bool {}
    }

    final class TypeNode extends \Shopware\PHPExtension\Twig\Node\Node {
    }

    class TypesNode extends \Shopware\PHPExtension\Twig\Node\Node {
        /**
         * @param array<string, array{type: string, optional: bool}> $types
         */
        public function __construct(array $types, int $lineno) {}

        /**
         * @return void
         */
        public function compile(\Shopware\PHPExtension\Twig\Compiler $compiler) {}
    }

    class WithNode extends \Shopware\PHPExtension\Twig\Node\Node {
        public function __construct(\Shopware\PHPExtension\Twig\Node\Node $body, ?\Shopware\PHPExtension\Twig\Node\Node $variables, bool $only, int $lineno) {}

        public function compile(\Shopware\PHPExtension\Twig\Compiler $compiler): void {}
    }
}

namespace Shopware\PHPExtension\Twig\NodeVisitor {
    abstract class AbstractNodeVisitor implements \Shopware\PHPExtension\Twig\NodeVisitor\NodeVisitorInterface {
        final public function enterNode(\Shopware\PHPExtension\Twig\Node\Node $node, \Shopware\PHPExtension\Twig\Environment $env): \Shopware\PHPExtension\Twig\Node\Node {}

        final public function leaveNode(\Shopware\PHPExtension\Twig\Node\Node $node, \Shopware\PHPExtension\Twig\Environment $env): ?\Shopware\PHPExtension\Twig\Node\Node {}
    }

    interface NodeVisitorInterface {
        /**
         * Called before child nodes are visited.
         *
         * @return Node The modified node
         */
        public function enterNode(\Shopware\PHPExtension\Twig\Node\Node $node, \Shopware\PHPExtension\Twig\Environment $env): \Shopware\PHPExtension\Twig\Node\Node;

        /**
         * Called after child nodes are visited.
         *
         * @return Node|null The modified node or null if the node must be removed
         */
        public function leaveNode(\Shopware\PHPExtension\Twig\Node\Node $node, \Shopware\PHPExtension\Twig\Environment $env): ?\Shopware\PHPExtension\Twig\Node\Node;

        /**
         * Returns the priority for this visitor.
         *
         * Priority should be between -10 and 10 (0 is the default).
         *
         * @return int The priority level
         */
        public function getPriority();
    }
}

namespace Shopware\PHPExtension\Twig\Node\Expression {
    abstract class AbstractExpression extends \Shopware\PHPExtension\Twig\Node\Node {
        public function isGenerator(): bool {}

        /**
         * @return static
         */
        public function setExplicitParentheses(): \Shopware\PHPExtension\Twig\Node\Expression\AbstractExpression {}

        public function hasExplicitParentheses(): bool {}
    }

    class ArrayExpression extends \Shopware\PHPExtension\Twig\Node\Expression\AbstractExpression implements \Shopware\PHPExtension\Twig\Node\Expression\SupportDefinedTestInterface, \Shopware\PHPExtension\Twig\Node\Expression\ReturnArrayInterface, \Shopware\PHPExtension\Twig\Node\CoercesChildrenToStringInterface {
        public function __construct(array $elements, int $lineno) {}

        public function getKeyValuePairs(): array {}

        public function hasElement(\Shopware\PHPExtension\Twig\Node\Expression\AbstractExpression $key): bool {}

        public function addElement(\Shopware\PHPExtension\Twig\Node\Expression\AbstractExpression $value, ?\Shopware\PHPExtension\Twig\Node\Expression\AbstractExpression $key = null): void {}

        public function getStringCoercedChildNames(): array {}

        public function compile(\Shopware\PHPExtension\Twig\Compiler $compiler): void {}

        public function enableDefinedTest(): void {}

        public function isDefinedTestEnabled(): bool {}
    }

    class ArrowFunctionExpression extends \Shopware\PHPExtension\Twig\Node\Expression\AbstractExpression {
        public function __construct(\Shopware\PHPExtension\Twig\Node\Expression\AbstractExpression $expr, \Shopware\PHPExtension\Twig\Node\Node $names, $lineno) {}

        public function compile(\Shopware\PHPExtension\Twig\Compiler $compiler): void {}
    }

    class AssignNameExpression extends \Shopware\PHPExtension\Twig\Node\Expression\Variable\ContextVariable {
        public function __construct(string $name, int $lineno) {}

        public function compile(\Shopware\PHPExtension\Twig\Compiler $compiler): void {}
    }

    class BlockReferenceExpression extends \Shopware\PHPExtension\Twig\Node\Expression\AbstractExpression implements \Shopware\PHPExtension\Twig\Node\Expression\SupportDefinedTestInterface, \Shopware\PHPExtension\Twig\Node\CoercesChildrenToStringInterface {
        /**
         * @param AbstractExpression $name
         */
        public function __construct(\Shopware\PHPExtension\Twig\Node\Node $name, ?\Shopware\PHPExtension\Twig\Node\Node $template, int $lineno) {}

        public function compile(\Shopware\PHPExtension\Twig\Compiler $compiler): void {}

        public function getStringCoercedChildNames(): array {}

        public function getAttribute($name, $default = null) {}

        public function setAttribute(string $name, $value): void {}

        public function enableDefinedTest(): void {}

        public function isDefinedTestEnabled(): bool {}
    }

    abstract class CallExpression extends \Shopware\PHPExtension\Twig\Node\Expression\AbstractExpression {
    }

    class ConditionalExpression extends \Shopware\PHPExtension\Twig\Node\Expression\AbstractExpression implements \Shopware\PHPExtension\Twig\Node\Expression\OperatorEscapeInterface {
        public function __construct(\Shopware\PHPExtension\Twig\Node\Expression\AbstractExpression $expr1, \Shopware\PHPExtension\Twig\Node\Expression\AbstractExpression $expr2, \Shopware\PHPExtension\Twig\Node\Expression\AbstractExpression $expr3, int $lineno) {}

        public function compile(\Shopware\PHPExtension\Twig\Compiler $compiler): void {}

        public function getOperandNamesToEscape(): array {}
    }

    class ConstantExpression extends \Shopware\PHPExtension\Twig\Node\Expression\AbstractExpression implements \Shopware\PHPExtension\Twig\Node\Expression\SupportDefinedTestInterface, \Shopware\PHPExtension\Twig\Node\Expression\ReturnPrimitiveTypeInterface {
        public function __construct($value, int $lineno) {}

        public function compile(\Shopware\PHPExtension\Twig\Compiler $compiler): void {}

        public function enableDefinedTest(): void {}

        public function isDefinedTestEnabled(): bool {}
    }

    class FilterExpression extends \Shopware\PHPExtension\Twig\Node\Expression\CallExpression implements \Shopware\PHPExtension\Twig\Node\CoercesChildrenToStringInterface {
        /**
         * @param AbstractExpression $node
         */
        public function __construct(\Shopware\PHPExtension\Twig\Node\Node $node, \Shopware\PHPExtension\Twig\TwigFilter|\Shopware\PHPExtension\Twig\Node\Expression\ConstantExpression $filter, \Shopware\PHPExtension\Twig\Node\Node $arguments, int $lineno) {}

        public function compile(\Shopware\PHPExtension\Twig\Compiler $compiler): void {}

        public function getStringCoercedChildNames(): array {}
    }

    class FunctionExpression extends \Shopware\PHPExtension\Twig\Node\Expression\CallExpression implements \Shopware\PHPExtension\Twig\Node\Expression\SupportDefinedTestInterface, \Shopware\PHPExtension\Twig\Node\CoercesChildrenToStringInterface {
        public function __construct(\Shopware\PHPExtension\Twig\TwigFunction|string $function, \Shopware\PHPExtension\Twig\Node\Node $arguments, int $lineno) {}

        public function enableDefinedTest(): void {}

        /**
         * @return void
         */
        public function compile(\Shopware\PHPExtension\Twig\Compiler $compiler) {}

        public function getStringCoercedChildNames(): array {}

        public function getAttribute($name, $default = null) {}

        public function setAttribute(string $name, $value): void {}

        public function isDefinedTestEnabled(): bool {}
    }

    class GetAttrExpression extends \Shopware\PHPExtension\Twig\Node\Expression\AbstractExpression implements \Shopware\PHPExtension\Twig\Node\Expression\SupportDefinedTestInterface, \Shopware\PHPExtension\Twig\Node\CoercesChildrenToStringInterface {
        /**
         * @param ArrayExpression|NameExpression|null $arguments
         */
        public function __construct(\Shopware\PHPExtension\Twig\Node\Expression\AbstractExpression $node, \Shopware\PHPExtension\Twig\Node\Expression\AbstractExpression $attribute, ?\Shopware\PHPExtension\Twig\Node\Expression\AbstractExpression $arguments, string $type, int $lineno, bool $nullSafe = false) {}

        public function enableDefinedTest(): void {}

        public function compile(\Shopware\PHPExtension\Twig\Compiler $compiler): void {}

        public function getStringCoercedChildNames(): array {}

        public function getAttribute($name, $default = null) {}

        public function setAttribute(string $name, $value): void {}

        public function isDefinedTestEnabled(): bool {}
    }

    class ListExpression extends \Shopware\PHPExtension\Twig\Node\Expression\AbstractExpression {
        /**
         * @param array<AssignContextVariable> $items
         */
        public function __construct(array $items, int $lineno) {}

        public function compile(\Shopware\PHPExtension\Twig\Compiler $compiler): void {}
    }

    class MacroReferenceExpression extends \Shopware\PHPExtension\Twig\Node\Expression\AbstractExpression implements \Shopware\PHPExtension\Twig\Node\Expression\SupportDefinedTestInterface, \Shopware\PHPExtension\Twig\Node\CoercesChildrenToStringInterface {
        /**
         * @param string|AbstractExpression $name The bare macro name (a static identifier) or, for a dynamic
         *                                        call, an expression resolving to the macro name
         */
        public function __construct(\Shopware\PHPExtension\Twig\Node\Expression\Variable\MacroVariable $template, \Shopware\PHPExtension\Twig\Node\Expression\AbstractExpression|string $name, \Shopware\PHPExtension\Twig\Node\Expression\AbstractExpression $arguments, int $lineno) {}

        public function __clone() {}

        public function compile(\Shopware\PHPExtension\Twig\Compiler $compiler): void {}

        public function getStringCoercedChildNames(): array {}

        public function getAttribute($name, $default = null) {}

        public function setAttribute(string $name, $value): void {}

        public function enableDefinedTest(): void {}

        public function isDefinedTestEnabled(): bool {}
    }

    class MethodCallExpression extends \Shopware\PHPExtension\Twig\Node\Expression\AbstractExpression implements \Shopware\PHPExtension\Twig\Node\Expression\SupportDefinedTestInterface {
        public function __construct(\Shopware\PHPExtension\Twig\Node\Expression\AbstractExpression $node, string $method, \Shopware\PHPExtension\Twig\Node\Expression\ArrayExpression $arguments, int $lineno) {}

        public function compile(\Shopware\PHPExtension\Twig\Compiler $compiler): void {}

        public function getAttribute($name, $default = null) {}

        public function setAttribute(string $name, $value): void {}

        public function enableDefinedTest(): void {}

        public function isDefinedTestEnabled(): bool {}
    }

    class NameExpression extends \Shopware\PHPExtension\Twig\Node\Expression\AbstractExpression implements \Shopware\PHPExtension\Twig\Node\Expression\SupportDefinedTestInterface {
        public function __construct(string $name, int $lineno) {}

        public function compile(\Shopware\PHPExtension\Twig\Compiler $compiler): void {}

        /**
         * @deprecated since Twig 3.11 (to be removed in 4.0)
         */
        public function isSpecial() {}

        /**
         * @deprecated since Twig 3.11 (to be removed in 4.0)
         */
        public function isSimple() {}

        public function getAttribute($name, $default = null) {}

        public function setAttribute(string $name, $value): void {}

        public function enableDefinedTest(): void {}

        public function isDefinedTestEnabled(): bool {}
    }

    class NullCoalesceExpression extends \Shopware\PHPExtension\Twig\Node\Expression\ConditionalExpression {
        /**
         * @param AbstractExpression $left
         * @param AbstractExpression $right
         */
        public function __construct(\Shopware\PHPExtension\Twig\Node\Node $left, \Shopware\PHPExtension\Twig\Node\Node $right, int $lineno) {}

        public function compile(\Shopware\PHPExtension\Twig\Compiler $compiler): void {}
    }

    interface OperatorEscapeInterface {
        /**
         * @return string[]
         */
        public function getOperandNamesToEscape(): array;
    }

    class ParentExpression extends \Shopware\PHPExtension\Twig\Node\Expression\AbstractExpression {
        public function __construct(string $name, int $lineno) {}

        public function compile(\Shopware\PHPExtension\Twig\Compiler $compiler): void {}
    }

    interface ReturnArrayInterface extends \Shopware\PHPExtension\Twig\Node\Expression\ReturnPrimitiveTypeInterface {
    }

    interface ReturnBoolInterface extends \Shopware\PHPExtension\Twig\Node\Expression\ReturnPrimitiveTypeInterface {
    }

    interface ReturnNumberInterface extends \Shopware\PHPExtension\Twig\Node\Expression\ReturnPrimitiveTypeInterface {
    }

    interface ReturnPrimitiveTypeInterface {
    }

    interface ReturnStringInterface extends \Shopware\PHPExtension\Twig\Node\Expression\ReturnPrimitiveTypeInterface {
    }

    interface SupportDefinedTestInterface {
        public function enableDefinedTest(): void;

        public function isDefinedTestEnabled(): bool;
    }

    trait SupportDefinedTestTrait {
        public function enableDefinedTest(): void {}

        public function isDefinedTestEnabled(): bool {}
    }

    class TempNameExpression extends \Shopware\PHPExtension\Twig\Node\Expression\AbstractExpression {
        public const RESERVED_NAMES = ['varargs', 'context', 'macros', 'blocks', 'this'];

        public const RESERVED_NAME_PREFIX = '͜';

        public function __construct(string|int|null $name, int $lineno) {}

        public function compile(\Shopware\PHPExtension\Twig\Compiler $compiler): void {}
    }

    class TestExpression extends \Shopware\PHPExtension\Twig\Node\Expression\CallExpression implements \Shopware\PHPExtension\Twig\Node\Expression\ReturnBoolInterface, \Shopware\PHPExtension\Twig\Node\CoercesChildrenToStringInterface {
        /**
         * @param AbstractExpression $node
         */
        public function __construct(\Shopware\PHPExtension\Twig\Node\Node $node, \Shopware\PHPExtension\Twig\TwigTest|string $test, ?\Shopware\PHPExtension\Twig\Node\Node $arguments, int $lineno) {}

        public function compile(\Shopware\PHPExtension\Twig\Compiler $compiler): void {}

        public function getStringCoercedChildNames(): array {}
    }

    class VariadicExpression extends \Shopware\PHPExtension\Twig\Node\Expression\ArrayExpression {
        public function compile(\Shopware\PHPExtension\Twig\Compiler $compiler): void {}
    }
}

namespace Shopware\PHPExtension\Twig\Node\Expression\Binary {
    abstract class AbstractBinary extends \Shopware\PHPExtension\Twig\Node\Expression\AbstractExpression implements \Shopware\PHPExtension\Twig\Node\Expression\Binary\BinaryInterface {
        /**
         * @param AbstractExpression $left
         * @param AbstractExpression $right
         */
        public function __construct(\Shopware\PHPExtension\Twig\Node\Node $left, \Shopware\PHPExtension\Twig\Node\Node $right, int $lineno) {}

        public function compile(\Shopware\PHPExtension\Twig\Compiler $compiler): void {}

        abstract public function operator(\Shopware\PHPExtension\Twig\Compiler $compiler): \Shopware\PHPExtension\Twig\Compiler;
    }

    class AddBinary extends \Shopware\PHPExtension\Twig\Node\Expression\Binary\AbstractBinary implements \Shopware\PHPExtension\Twig\Node\Expression\ReturnNumberInterface {
        public function operator(\Shopware\PHPExtension\Twig\Compiler $compiler): \Shopware\PHPExtension\Twig\Compiler {}
    }

    class AndBinary extends \Shopware\PHPExtension\Twig\Node\Expression\Binary\AbstractBinary implements \Shopware\PHPExtension\Twig\Node\Expression\ReturnBoolInterface {
        public function __construct(\Shopware\PHPExtension\Twig\Node\Node $left, \Shopware\PHPExtension\Twig\Node\Node $right, int $lineno) {}

        public function operator(\Shopware\PHPExtension\Twig\Compiler $compiler): \Shopware\PHPExtension\Twig\Compiler {}
    }

    class BitwiseAndBinary extends \Shopware\PHPExtension\Twig\Node\Expression\Binary\AbstractBinary implements \Shopware\PHPExtension\Twig\Node\Expression\ReturnNumberInterface {
        public function operator(\Shopware\PHPExtension\Twig\Compiler $compiler): \Shopware\PHPExtension\Twig\Compiler {}
    }

    class BitwiseOrBinary extends \Shopware\PHPExtension\Twig\Node\Expression\Binary\AbstractBinary implements \Shopware\PHPExtension\Twig\Node\Expression\ReturnNumberInterface {
        public function operator(\Shopware\PHPExtension\Twig\Compiler $compiler): \Shopware\PHPExtension\Twig\Compiler {}
    }

    class BitwiseXorBinary extends \Shopware\PHPExtension\Twig\Node\Expression\Binary\AbstractBinary implements \Shopware\PHPExtension\Twig\Node\Expression\ReturnNumberInterface {
        public function operator(\Shopware\PHPExtension\Twig\Compiler $compiler): \Shopware\PHPExtension\Twig\Compiler {}
    }

    class ConcatBinary extends \Shopware\PHPExtension\Twig\Node\Expression\Binary\AbstractBinary implements \Shopware\PHPExtension\Twig\Node\Expression\ReturnStringInterface, \Shopware\PHPExtension\Twig\Node\CoercesChildrenToStringInterface {
        public function operator(\Shopware\PHPExtension\Twig\Compiler $compiler): \Shopware\PHPExtension\Twig\Compiler {}

        public function getStringCoercedChildNames(): array {}
    }

    class DivBinary extends \Shopware\PHPExtension\Twig\Node\Expression\Binary\AbstractBinary implements \Shopware\PHPExtension\Twig\Node\Expression\ReturnNumberInterface {
        public function operator(\Shopware\PHPExtension\Twig\Compiler $compiler): \Shopware\PHPExtension\Twig\Compiler {}
    }

    final class ElvisBinary extends \Shopware\PHPExtension\Twig\Node\Expression\Binary\AbstractBinary implements \Shopware\PHPExtension\Twig\Node\Expression\OperatorEscapeInterface {
        /**
         * @param AbstractExpression $left
         * @param AbstractExpression $right
         */
        public function __construct(\Shopware\PHPExtension\Twig\Node\Node $left, \Shopware\PHPExtension\Twig\Node\Node $right, int $lineno) {}

        public function compile(\Shopware\PHPExtension\Twig\Compiler $compiler): void {}

        public function operator(\Shopware\PHPExtension\Twig\Compiler $compiler): \Shopware\PHPExtension\Twig\Compiler {}

        public function getOperandNamesToEscape(): array {}
    }

    class EndsWithBinary extends \Shopware\PHPExtension\Twig\Node\Expression\Binary\AbstractBinary implements \Shopware\PHPExtension\Twig\Node\Expression\ReturnBoolInterface {
        public function compile(\Shopware\PHPExtension\Twig\Compiler $compiler): void {}

        public function operator(\Shopware\PHPExtension\Twig\Compiler $compiler): \Shopware\PHPExtension\Twig\Compiler {}
    }

    class EqualBinary extends \Shopware\PHPExtension\Twig\Node\Expression\Binary\AbstractBinary implements \Shopware\PHPExtension\Twig\Node\Expression\ReturnBoolInterface, \Shopware\PHPExtension\Twig\Node\CoercesChildrenToStringInterface {
        public function compile(\Shopware\PHPExtension\Twig\Compiler $compiler): void {}

        public function operator(\Shopware\PHPExtension\Twig\Compiler $compiler): \Shopware\PHPExtension\Twig\Compiler {}

        public function getStringCoercedChildNames(): array {}
    }

    class FloorDivBinary extends \Shopware\PHPExtension\Twig\Node\Expression\Binary\AbstractBinary implements \Shopware\PHPExtension\Twig\Node\Expression\ReturnNumberInterface {
        public function compile(\Shopware\PHPExtension\Twig\Compiler $compiler): void {}

        public function operator(\Shopware\PHPExtension\Twig\Compiler $compiler): \Shopware\PHPExtension\Twig\Compiler {}
    }

    class GreaterBinary extends \Shopware\PHPExtension\Twig\Node\Expression\Binary\AbstractBinary implements \Shopware\PHPExtension\Twig\Node\Expression\ReturnBoolInterface, \Shopware\PHPExtension\Twig\Node\CoercesChildrenToStringInterface {
        public function compile(\Shopware\PHPExtension\Twig\Compiler $compiler): void {}

        public function operator(\Shopware\PHPExtension\Twig\Compiler $compiler): \Shopware\PHPExtension\Twig\Compiler {}

        public function getStringCoercedChildNames(): array {}
    }

    class GreaterEqualBinary extends \Shopware\PHPExtension\Twig\Node\Expression\Binary\AbstractBinary implements \Shopware\PHPExtension\Twig\Node\Expression\ReturnBoolInterface, \Shopware\PHPExtension\Twig\Node\CoercesChildrenToStringInterface {
        public function compile(\Shopware\PHPExtension\Twig\Compiler $compiler): void {}

        public function operator(\Shopware\PHPExtension\Twig\Compiler $compiler): \Shopware\PHPExtension\Twig\Compiler {}

        public function getStringCoercedChildNames(): array {}
    }

    class HasEveryBinary extends \Shopware\PHPExtension\Twig\Node\Expression\Binary\AbstractBinary implements \Shopware\PHPExtension\Twig\Node\Expression\ReturnBoolInterface {
        public function compile(\Shopware\PHPExtension\Twig\Compiler $compiler): void {}

        public function operator(\Shopware\PHPExtension\Twig\Compiler $compiler): \Shopware\PHPExtension\Twig\Compiler {}
    }

    class HasSomeBinary extends \Shopware\PHPExtension\Twig\Node\Expression\Binary\AbstractBinary implements \Shopware\PHPExtension\Twig\Node\Expression\ReturnBoolInterface {
        public function compile(\Shopware\PHPExtension\Twig\Compiler $compiler): void {}

        public function operator(\Shopware\PHPExtension\Twig\Compiler $compiler): \Shopware\PHPExtension\Twig\Compiler {}
    }

    class InBinary extends \Shopware\PHPExtension\Twig\Node\Expression\Binary\AbstractBinary implements \Shopware\PHPExtension\Twig\Node\Expression\ReturnBoolInterface, \Shopware\PHPExtension\Twig\Node\CoercesChildrenToStringInterface {
        public function compile(\Shopware\PHPExtension\Twig\Compiler $compiler): void {}

        public function operator(\Shopware\PHPExtension\Twig\Compiler $compiler): \Shopware\PHPExtension\Twig\Compiler {}

        public function getStringCoercedChildNames(): array {}
    }

    class LessBinary extends \Shopware\PHPExtension\Twig\Node\Expression\Binary\AbstractBinary implements \Shopware\PHPExtension\Twig\Node\Expression\ReturnBoolInterface, \Shopware\PHPExtension\Twig\Node\CoercesChildrenToStringInterface {
        public function compile(\Shopware\PHPExtension\Twig\Compiler $compiler): void {}

        public function operator(\Shopware\PHPExtension\Twig\Compiler $compiler): \Shopware\PHPExtension\Twig\Compiler {}

        public function getStringCoercedChildNames(): array {}
    }

    class LessEqualBinary extends \Shopware\PHPExtension\Twig\Node\Expression\Binary\AbstractBinary implements \Shopware\PHPExtension\Twig\Node\Expression\ReturnBoolInterface, \Shopware\PHPExtension\Twig\Node\CoercesChildrenToStringInterface {
        public function compile(\Shopware\PHPExtension\Twig\Compiler $compiler): void {}

        public function operator(\Shopware\PHPExtension\Twig\Compiler $compiler): \Shopware\PHPExtension\Twig\Compiler {}

        public function getStringCoercedChildNames(): array {}
    }

    class MatchesBinary extends \Shopware\PHPExtension\Twig\Node\Expression\Binary\AbstractBinary implements \Shopware\PHPExtension\Twig\Node\Expression\ReturnBoolInterface, \Shopware\PHPExtension\Twig\Node\CoercesChildrenToStringInterface {
        public function __construct(\Shopware\PHPExtension\Twig\Node\Node $left, \Shopware\PHPExtension\Twig\Node\Node $right, int $lineno) {}

        public function compile(\Shopware\PHPExtension\Twig\Compiler $compiler): void {}

        public function operator(\Shopware\PHPExtension\Twig\Compiler $compiler): \Shopware\PHPExtension\Twig\Compiler {}

        public function getStringCoercedChildNames(): array {}
    }

    class ModBinary extends \Shopware\PHPExtension\Twig\Node\Expression\Binary\AbstractBinary implements \Shopware\PHPExtension\Twig\Node\Expression\ReturnNumberInterface {
        public function operator(\Shopware\PHPExtension\Twig\Compiler $compiler): \Shopware\PHPExtension\Twig\Compiler {}
    }

    class MulBinary extends \Shopware\PHPExtension\Twig\Node\Expression\Binary\AbstractBinary implements \Shopware\PHPExtension\Twig\Node\Expression\ReturnNumberInterface {
        public function operator(\Shopware\PHPExtension\Twig\Compiler $compiler): \Shopware\PHPExtension\Twig\Compiler {}
    }

    class NotEqualBinary extends \Shopware\PHPExtension\Twig\Node\Expression\Binary\AbstractBinary implements \Shopware\PHPExtension\Twig\Node\Expression\ReturnBoolInterface, \Shopware\PHPExtension\Twig\Node\CoercesChildrenToStringInterface {
        public function compile(\Shopware\PHPExtension\Twig\Compiler $compiler): void {}

        public function operator(\Shopware\PHPExtension\Twig\Compiler $compiler): \Shopware\PHPExtension\Twig\Compiler {}

        public function getStringCoercedChildNames(): array {}
    }

    class NotInBinary extends \Shopware\PHPExtension\Twig\Node\Expression\Binary\AbstractBinary implements \Shopware\PHPExtension\Twig\Node\Expression\ReturnBoolInterface, \Shopware\PHPExtension\Twig\Node\CoercesChildrenToStringInterface {
        public function compile(\Shopware\PHPExtension\Twig\Compiler $compiler): void {}

        public function operator(\Shopware\PHPExtension\Twig\Compiler $compiler): \Shopware\PHPExtension\Twig\Compiler {}

        public function getStringCoercedChildNames(): array {}
    }

    class NotSameAsBinary extends \Shopware\PHPExtension\Twig\Node\Expression\Binary\AbstractBinary implements \Shopware\PHPExtension\Twig\Node\Expression\ReturnBoolInterface {
        public function operator(\Shopware\PHPExtension\Twig\Compiler $compiler): \Shopware\PHPExtension\Twig\Compiler {}
    }

    final class NullCoalesceBinary extends \Shopware\PHPExtension\Twig\Node\Expression\Binary\AbstractBinary implements \Shopware\PHPExtension\Twig\Node\Expression\OperatorEscapeInterface {
        /**
         * @param AbstractExpression $left
         * @param AbstractExpression $right
         */
        public function __construct(\Shopware\PHPExtension\Twig\Node\Node $left, \Shopware\PHPExtension\Twig\Node\Node $right, int $lineno) {}

        public function compile(\Shopware\PHPExtension\Twig\Compiler $compiler): void {}

        public function operator(\Shopware\PHPExtension\Twig\Compiler $compiler): \Shopware\PHPExtension\Twig\Compiler {}

        public function getOperandNamesToEscape(): array {}
    }

    class OrBinary extends \Shopware\PHPExtension\Twig\Node\Expression\Binary\AbstractBinary implements \Shopware\PHPExtension\Twig\Node\Expression\ReturnBoolInterface {
        public function __construct(\Shopware\PHPExtension\Twig\Node\Node $left, \Shopware\PHPExtension\Twig\Node\Node $right, int $lineno) {}

        public function operator(\Shopware\PHPExtension\Twig\Compiler $compiler): \Shopware\PHPExtension\Twig\Compiler {}
    }

    class PowerBinary extends \Shopware\PHPExtension\Twig\Node\Expression\Binary\AbstractBinary implements \Shopware\PHPExtension\Twig\Node\Expression\ReturnNumberInterface {
        public function operator(\Shopware\PHPExtension\Twig\Compiler $compiler): \Shopware\PHPExtension\Twig\Compiler {}
    }

    class RangeBinary extends \Shopware\PHPExtension\Twig\Node\Expression\Binary\AbstractBinary implements \Shopware\PHPExtension\Twig\Node\Expression\ReturnArrayInterface, \Shopware\PHPExtension\Twig\Node\CoercesChildrenToStringInterface {
        public function compile(\Shopware\PHPExtension\Twig\Compiler $compiler): void {}

        public function operator(\Shopware\PHPExtension\Twig\Compiler $compiler): \Shopware\PHPExtension\Twig\Compiler {}

        public function getStringCoercedChildNames(): array {}
    }

    class SameAsBinary extends \Shopware\PHPExtension\Twig\Node\Expression\Binary\AbstractBinary implements \Shopware\PHPExtension\Twig\Node\Expression\ReturnBoolInterface {
        public function operator(\Shopware\PHPExtension\Twig\Compiler $compiler): \Shopware\PHPExtension\Twig\Compiler {}
    }

    class SetBinary extends \Shopware\PHPExtension\Twig\Node\Expression\Binary\AbstractBinary {
        /**
         * @param ContextVariable    $left
         * @param AbstractExpression $right
         */
        public function __construct(\Shopware\PHPExtension\Twig\Node\Node $left, \Shopware\PHPExtension\Twig\Node\Node $right, int $lineno) {}

        public function operator(\Shopware\PHPExtension\Twig\Compiler $compiler): \Shopware\PHPExtension\Twig\Compiler {}
    }

    class SpaceshipBinary extends \Shopware\PHPExtension\Twig\Node\Expression\Binary\AbstractBinary implements \Shopware\PHPExtension\Twig\Node\Expression\ReturnNumberInterface, \Shopware\PHPExtension\Twig\Node\CoercesChildrenToStringInterface {
        public function operator(\Shopware\PHPExtension\Twig\Compiler $compiler): \Shopware\PHPExtension\Twig\Compiler {}

        public function getStringCoercedChildNames(): array {}
    }

    class StartsWithBinary extends \Shopware\PHPExtension\Twig\Node\Expression\Binary\AbstractBinary implements \Shopware\PHPExtension\Twig\Node\Expression\ReturnBoolInterface {
        public function compile(\Shopware\PHPExtension\Twig\Compiler $compiler): void {}

        public function operator(\Shopware\PHPExtension\Twig\Compiler $compiler): \Shopware\PHPExtension\Twig\Compiler {}
    }

    class SubBinary extends \Shopware\PHPExtension\Twig\Node\Expression\Binary\AbstractBinary implements \Shopware\PHPExtension\Twig\Node\Expression\ReturnNumberInterface {
        public function operator(\Shopware\PHPExtension\Twig\Compiler $compiler): \Shopware\PHPExtension\Twig\Compiler {}
    }

    class XorBinary extends \Shopware\PHPExtension\Twig\Node\Expression\Binary\AbstractBinary implements \Shopware\PHPExtension\Twig\Node\Expression\ReturnBoolInterface {
        public function __construct(\Shopware\PHPExtension\Twig\Node\Node $left, \Shopware\PHPExtension\Twig\Node\Node $right, int $lineno) {}

        public function operator(\Shopware\PHPExtension\Twig\Compiler $compiler): \Shopware\PHPExtension\Twig\Compiler {}
    }
}

namespace Shopware\PHPExtension\Twig\Node\Expression\Filter {
    class DefaultFilter extends \Shopware\PHPExtension\Twig\Node\Expression\FilterExpression {
        /**
         * @param AbstractExpression $node
         */
        public function __construct(\Shopware\PHPExtension\Twig\Node\Node $node, \Shopware\PHPExtension\Twig\TwigFilter|\Shopware\PHPExtension\Twig\Node\Expression\ConstantExpression $filter, \Shopware\PHPExtension\Twig\Node\Node $arguments, int $lineno) {}

        public function compile(\Shopware\PHPExtension\Twig\Compiler $compiler): void {}
    }

    class RawFilter extends \Shopware\PHPExtension\Twig\Node\Expression\FilterExpression {
        /**
         * @param AbstractExpression $node
         */
        public function __construct(\Shopware\PHPExtension\Twig\Node\Node $node, \Shopware\PHPExtension\Twig\TwigFilter|\Shopware\PHPExtension\Twig\Node\Expression\ConstantExpression|null $filter = null, ?\Shopware\PHPExtension\Twig\Node\Node $arguments = null, int $lineno = 0) {}

        public function compile(\Shopware\PHPExtension\Twig\Compiler $compiler): void {}
    }
}

namespace Shopware\PHPExtension\Twig\Node\Expression\FunctionNode {
    class EnumCasesFunction extends \Shopware\PHPExtension\Twig\Node\Expression\FunctionExpression {
        public function compile(\Shopware\PHPExtension\Twig\Compiler $compiler): void {}
    }

    class EnumFunction extends \Shopware\PHPExtension\Twig\Node\Expression\FunctionExpression {
        public function compile(\Shopware\PHPExtension\Twig\Compiler $compiler): void {}
    }
}

namespace Shopware\PHPExtension\Twig\Node\Expression\Ternary {
    final class ConditionalTernary extends \Shopware\PHPExtension\Twig\Node\Expression\AbstractExpression implements \Shopware\PHPExtension\Twig\Node\Expression\OperatorEscapeInterface {
        public function __construct(\Shopware\PHPExtension\Twig\Node\Expression\AbstractExpression $test, \Shopware\PHPExtension\Twig\Node\Expression\AbstractExpression $left, \Shopware\PHPExtension\Twig\Node\Expression\AbstractExpression $right, int $lineno) {}

        public function compile(\Shopware\PHPExtension\Twig\Compiler $compiler): void {}

        public function getOperandNamesToEscape(): array {}
    }
}

namespace Shopware\PHPExtension\Twig\Node\Expression\Unary {
    abstract class AbstractUnary extends \Shopware\PHPExtension\Twig\Node\Expression\AbstractExpression implements \Shopware\PHPExtension\Twig\Node\Expression\Unary\UnaryInterface {
        /**
         * @param AbstractExpression $node
         */
        public function __construct(\Shopware\PHPExtension\Twig\Node\Node $node, int $lineno) {}

        public function compile(\Shopware\PHPExtension\Twig\Compiler $compiler): void {}

        abstract public function operator(\Shopware\PHPExtension\Twig\Compiler $compiler): \Shopware\PHPExtension\Twig\Compiler;
    }

    class NegUnary extends \Shopware\PHPExtension\Twig\Node\Expression\Unary\AbstractUnary {
        public function operator(\Shopware\PHPExtension\Twig\Compiler $compiler): \Shopware\PHPExtension\Twig\Compiler {}
    }

    class NotUnary extends \Shopware\PHPExtension\Twig\Node\Expression\Unary\AbstractUnary implements \Shopware\PHPExtension\Twig\Node\Expression\ReturnBoolInterface {
        public function __construct(\Shopware\PHPExtension\Twig\Node\Node $node, int $lineno) {}

        public function operator(\Shopware\PHPExtension\Twig\Compiler $compiler): \Shopware\PHPExtension\Twig\Compiler {}
    }

    class PosUnary extends \Shopware\PHPExtension\Twig\Node\Expression\Unary\AbstractUnary {
        public function operator(\Shopware\PHPExtension\Twig\Compiler $compiler): \Shopware\PHPExtension\Twig\Compiler {}
    }

    final class SpreadUnary extends \Shopware\PHPExtension\Twig\Node\Expression\Unary\AbstractUnary {
        public function operator(\Shopware\PHPExtension\Twig\Compiler $compiler): \Shopware\PHPExtension\Twig\Compiler {}
    }

    final class StringCastUnary extends \Shopware\PHPExtension\Twig\Node\Expression\Unary\AbstractUnary {
        public function operator(\Shopware\PHPExtension\Twig\Compiler $compiler): \Shopware\PHPExtension\Twig\Compiler {}
    }
}

namespace Shopware\PHPExtension\Twig\Node\Expression\Variable {
    final class AssignContextVariable extends \Shopware\PHPExtension\Twig\Node\Expression\AssignNameExpression {
    }

    class AssignMacroVariable extends \Shopware\PHPExtension\Twig\Node\Expression\AbstractExpression {
        public function __construct(\Shopware\PHPExtension\Twig\Node\Expression\Variable\MacroVariable $var, bool $global = true) {}

        public function compile(\Shopware\PHPExtension\Twig\Compiler $compiler): void {}
    }

    final class AssignTemplateVariable extends \Shopware\PHPExtension\Twig\Node\Expression\Variable\AssignMacroVariable {
        public function __construct(\Shopware\PHPExtension\Twig\Node\Expression\Variable\TemplateVariable $var, bool $global = true) {}
    }

    class ContextVariable extends \Shopware\PHPExtension\Twig\Node\Expression\NameExpression {
    }

    final class LocalVariable extends \Shopware\PHPExtension\Twig\Node\Expression\TempNameExpression {
    }

    class MacroVariable extends \Shopware\PHPExtension\Twig\Node\Expression\TempNameExpression {
        public function getName(\Shopware\PHPExtension\Twig\Compiler $compiler): string {}

        public function compile(\Shopware\PHPExtension\Twig\Compiler $compiler): void {}
    }

    class TemplateVariable extends \Shopware\PHPExtension\Twig\Node\Expression\Variable\MacroVariable {
        public function __construct(string|int|null $name, int $lineno) {}
    }
}

namespace Shopware\PHPExtension\Twig\Profiler {
    final class Profile implements \IteratorAggregate, \Serializable {
        public const ROOT = 'ROOT';

        public const BLOCK = 'block';

        public const TEMPLATE = 'template';

        public const MACRO = 'macro';

        public function __construct(string $template = 'main', string $type = self::ROOT, string $name = 'main') {}

        public function getTemplate(): string {}

        public function getType(): string {}

        public function getName(): string {}

        public function isRoot(): bool {}

        public function isTemplate(): bool {}

        public function isBlock(): bool {}

        public function isMacro(): bool {}

        public function getProfiles(): array {}

        public function addProfile(\Shopware\PHPExtension\Twig\Profiler\Profile $profile): void {}

        /**
         * Returns the duration in microseconds.
         */
        public function getDuration(): float {}

        /**
         * Returns the start time in microseconds.
         */
        public function getStartTime(): float {}

        /**
         * Returns the end time in microseconds.
         */
        public function getEndTime(): float {}

        /**
         * Returns the memory usage in bytes.
         */
        public function getMemoryUsage(): int {}

        /**
         * Returns the peak memory usage in bytes.
         */
        public function getPeakMemoryUsage(): int {}

        /**
         * Starts the profiling.
         */
        public function enter(): void {}

        /**
         * Stops the profiling.
         */
        public function leave(): void {}

        public function reset(): void {}

        public function getIterator(): \Traversable {}

        public function serialize(): string {}

        public function unserialize($data): void {}

        public function __serialize(): array {}

        public function __unserialize(array $data): void {}
    }
}

namespace Shopware\PHPExtension\Twig\Profiler\Dumper {
    abstract class BaseDumper {
        public function dump(\Shopware\PHPExtension\Twig\Profiler\Profile $profile): string {}
    }

    final class TextDumper extends \Shopware\PHPExtension\Twig\Profiler\Dumper\BaseDumper {
    }

    final class HtmlDumper extends \Shopware\PHPExtension\Twig\Profiler\Dumper\BaseDumper {
        public function dump(\Shopware\PHPExtension\Twig\Profiler\Profile $profile): string {}
    }

    final class BlackfireDumper {
        public function dump(\Shopware\PHPExtension\Twig\Profiler\Profile $profile): string {}
    }
}

namespace Shopware\PHPExtension\Twig\Profiler\Node {
    class EnterProfileNode extends \Shopware\PHPExtension\Twig\Node\Node {
        public function __construct(string $extensionName, string $type, string $name, string $varName) {}

        public function compile(\Shopware\PHPExtension\Twig\Compiler $compiler): void {}
    }

    class LeaveProfileNode extends \Shopware\PHPExtension\Twig\Node\Node {
        public function __construct(string $varName) {}

        public function compile(\Shopware\PHPExtension\Twig\Compiler $compiler): void {}
    }
}

namespace Shopware\PHPExtension\Twig\Profiler\NodeVisitor {
    final class ProfilerNodeVisitor implements \Shopware\PHPExtension\Twig\NodeVisitor\NodeVisitorInterface {
        public function __construct(string $extensionName) {}

        public function enterNode(\Shopware\PHPExtension\Twig\Node\Node $node, \Shopware\PHPExtension\Twig\Environment $env): \Shopware\PHPExtension\Twig\Node\Node {}

        public function leaveNode(\Shopware\PHPExtension\Twig\Node\Node $node, \Shopware\PHPExtension\Twig\Environment $env): ?\Shopware\PHPExtension\Twig\Node\Node {}

        public function getPriority(): int {}
    }
}

namespace Shopware\PHPExtension\Twig\Runtime {
    final class EscaperRuntime implements \Shopware\PHPExtension\Twig\Extension\RuntimeExtensionInterface {
        public const IMPLIED_STRATEGIES = [0 => 'html_attr_relaxed', 1 => 'html', 0 => 'html'];

        public $safeClasses;

        public $safeLookup;

        public function __construct($charset = 'UTF-8') {}

        public function setEscaper($strategy, callable $callable): void {}

        public function getEscapers() {}

        public function setSafeClasses(array $safeClasses = []): void {}

        public function addSafeClass(string $class, array $strategies): void {}

        public function escape($string, string $strategy = 'html', ?string $charset = null, bool $autoescape = false) {}
    }

    final class SandboxBridgeRuntime implements \Shopware\PHPExtension\Twig\Extension\RuntimeExtensionInterface {
        public function __construct(\Shopware\PHPExtension\Twig\Sandbox\SandboxInterface $sandbox) {}

        public function render(string $name, array $context): string {}
    }
}

namespace Shopware\PHPExtension\Twig\RuntimeLoader {
    interface RuntimeLoaderInterface {
        public function load(string $class);
    }

    class FactoryRuntimeLoader implements \Shopware\PHPExtension\Twig\RuntimeLoader\RuntimeLoaderInterface {
        public function __construct(array $map = []) {}

        public function load(string $class) {}
    }

    class ContainerRuntimeLoader implements \Shopware\PHPExtension\Twig\RuntimeLoader\RuntimeLoaderInterface {
        public function __construct(\Psr\Container\ContainerInterface $container) {}

        public function load(string $class) {}
    }
}

namespace Shopware\PHPExtension\Twig\Sandbox {
    interface SourcePolicyInterface {
        public function enableSandbox(\Shopware\PHPExtension\Twig\Source $source): bool;
    }

    interface SandboxInterface {
        public function render(string $name, array $context = []): string;

        public function display(string $name, array $context = []): void;

        public function stream(string $name, array $context = []): iterable;

        public function renderBlock(string $name, string $block, array $context = []): string;

        public function displayBlock(string $name, string $block, array $context = []): void;

        public function streamBlock(string $name, string $block, array $context = []): iterable;

        public function createTemplate(string $template, ?string $name = null): \Shopware\PHPExtension\Twig\TemplateWrapper;
    }

    final class Sandbox implements \Shopware\PHPExtension\Twig\Sandbox\SandboxInterface {
        public function __construct(\Shopware\PHPExtension\Twig\Environment $env, \Shopware\PHPExtension\Twig\Sandbox\SecurityPolicyInterface $policy) {}

        public function render(string $name, array $context = []): string {}

        public function display(string $name, array $context = []): void {}

        public function stream(string $name, array $context = []): iterable {}

        public function renderBlock(string $name, string $block, array $context = []): string {}

        public function displayBlock(string $name, string $block, array $context = []): void {}

        public function streamBlock(string $name, string $block, array $context = []): iterable {}

        public function createTemplate(string $template, ?string $name = null): \Shopware\PHPExtension\Twig\TemplateWrapper {}
    }

    class SecurityError extends \Shopware\PHPExtension\Twig\Error\Error {
    }

    final class SecurityNotAllowedTagError extends \Shopware\PHPExtension\Twig\Sandbox\SecurityError {
        public function __construct(string $message, string $tagName) {}

        public function getTagName(): string {}
    }

    final class SecurityNotAllowedFilterError extends \Shopware\PHPExtension\Twig\Sandbox\SecurityError {
        public function __construct(string $message, string $functionName) {}

        public function getFilterName(): string {}
    }

    final class SecurityNotAllowedFunctionError extends \Shopware\PHPExtension\Twig\Sandbox\SecurityError {
        public function __construct(string $message, string $functionName) {}

        public function getFunctionName(): string {}
    }

    final class SecurityNotAllowedTestError extends \Shopware\PHPExtension\Twig\Sandbox\SecurityError {
        public function __construct(string $message, string $testName) {}

        public function getTestName(): string {}
    }

    final class SecurityNotAllowedMethodError extends \Shopware\PHPExtension\Twig\Sandbox\SecurityError {
        public function __construct(string $message, string $className, string $methodName) {}

        public function getClassName(): string {}

        public function getMethodName(): string {}
    }

    final class SecurityNotAllowedPropertyError extends \Shopware\PHPExtension\Twig\Sandbox\SecurityError {
        public function __construct(string $message, string $className, string $propertyName) {}

        public function getClassName(): string {}

        public function getPropertyName(): string {}
    }

    /**
     * What templates in a sandbox may use. Everything that is not in a list is an error.
     */
    final class SecurityPolicy implements \Shopware\PHPExtension\Twig\Sandbox\SecurityPolicyInterface {
        public function checkSecurity(array $tags, array $filters, array $functions, array $tests = []): void {}

        public function checkMethodAllowed(object $obj, string $method): void {}

        public function checkPropertyAllowed(object $obj, string $property): void {}

        public function setAllowedTags(array $tags): void {}

        public function setAllowedFilters(array $filters): void {}

        public function setAllowedMethods(array $methods): void {}

        public function setAllowedProperties(array $properties): void {}

        public function setAllowedFunctions(array $functions): void {}

        public function setAllowedTests(array $tests): void {}

        public function setStrict(bool $strict): void {}

        public function isStrict(): bool {}

        public function __construct(?array $allowedTags = null, ?array $allowedFilters = null, ?array $allowedMethods = null, ?array $allowedProperties = null, ?array $allowedFunctions = null, ?array $allowedTests = null) {}
    }

    interface SecurityPolicyInterface {
        public function checkSecurity($tags, $filters, $functions): void;

        public function checkMethodAllowed($obj, $method): void;

        public function checkPropertyAllowed($obj, $property): void;
    }
}

namespace Shopware\PHPExtension\Twig\TokenParser {
    abstract class AbstractTokenParser implements \Shopware\PHPExtension\Twig\TokenParser\TokenParserInterface {
        public function setParser(\Shopware\PHPExtension\Twig\Parser $parser): void {}

        public function isAlwaysAllowedInSandbox(): bool {}
    }

    interface TokenParserInterface {
        /**
         * Sets the parser associated with this token parser.
         */
        public function setParser(\Shopware\PHPExtension\Twig\Parser $parser): void;

        /**
         * Parses a token and returns a node.
         *
         * @return Node
         *
         * @throws SyntaxError
         */
        public function parse(\Shopware\PHPExtension\Twig\Token $token);

        /**
         * Gets the tag name associated with this token parser.
         *
         * @return string
         */
        public function getTag();
    }
}

namespace Shopware\PHPExtension\Twig\Util {
    final class DeprecationCollector {
        public function __construct(\Shopware\PHPExtension\Twig\Environment $twig) {}

        public function collectDir(string $dir, string $ext = '.twig'): array {}

        /** Takes the texts of templates by their names. */
        public function collect(\Traversable $iterator): array {}
    }

    class TemplateDirIterator extends \IteratorIterator {
        public function current() {}

        public function key() {}
    }
}
