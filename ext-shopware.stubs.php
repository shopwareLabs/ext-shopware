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
