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

