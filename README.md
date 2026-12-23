# Shopware PHP Extension

A high-performance PHP extension written in Rust, providing bindings for:

- **LightningCSS** - Fast CSS parser, transformer, and minifier
- **[Sasso](https://github.com/momiji-rs/sasso)** - Fast Sass compiler, compatible with dart-sass
- **HtmlSanitizer** - Removes unsafe HTML, based on [Ammonia](https://github.com/rust-ammonia/ammonia)


## Requirements

- PHP 8.1+
- Rust (latest stable)
- System dependencies:

  - pkg-config

### macOS

```bash
brew install pkg-config
```

### Ubuntu/Debian

```bash
sudo apt-get install pkg-config
```

## Building

```bash
# Install dependencies
composer install

# Build release version
make build

# Build debug version
make build-debug
```

## Running Tests

```bash
# Run tests with release build
make test

# Run tests with debug build
make test-debug
```

## PHP Classes

### LightningCSS - CSS Processing

Fast CSS parsing, minification, and transformation.

```php
use Shopware\PHPExtension\LightningCSS\LightningCSS;

$css = new LightningCSS();

// Minify CSS
$minified = $css->minify('body { color: red; }');
// Returns: "body{color:red}"

// Format/pretty-print CSS
$formatted = $css->format('body{color:red}');
// Returns formatted CSS with newlines

// Validate CSS syntax
$isValid = $css->validate('body { color: red; }'); // Returns: true

// Analyze CSS
$info = $css->analyze('body { color: red; } .test { margin: 10px; }');
// Returns: ['rules_count' => 2]

// Set browser targets for compatibility
$css->setBrowserTargets([
    'chrome' => 95,
    'firefox' => 90,
    'safari' => 14,
    'edge' => 95,
    'ie' => 11,
    'opera' => 80,
    'ios_safari' => 14,
    'android' => 95,
    'samsung' => 15,
]);

// Transform CSS with vendor prefixes for older browsers
$transformed = $css->transform('.test { user-select: none; }');
```

### Sasso - Sass Compiler

Compile SCSS and Sass to CSS.

```php
use Shopware\PHPExtension\Sasso\OutputStyle;
use Shopware\PHPExtension\Sasso\Sasso;
use Shopware\PHPExtension\Sasso\SassoException;
use Shopware\PHPExtension\Sasso\Syntax;

// All options are optional, the compiler can be reused
$sasso = new Sasso(
    loadPaths: ['/app/node_modules'],
    style: OutputStyle::Compressed,
    sourceMap: true,
    sourceMapIncludeSources: false,
    quietDeps: true,
    silenceDeprecations: ['import'],
);

// Compile a file, the syntax is detected by its extension
$result = $sasso->compileFile('/app/theme.scss');

$result->css;           // The generated CSS
$result->sourceMap;     // The source map as JSON, or null when disabled
$result->loadedFiles;   // All files that were read, for example to invalidate a cache
$result->warnings;      // Formatted @warn messages and deprecation warnings
$result->debugMessages; // Formatted @debug messages

// Compile a string. Imports are resolved relative to the optional path
$sasso->compileString('.a { .b { color: red; } }');
$sasso->compileString(".a\n  color: red", Syntax::Sass);
$sasso->compileString('@use "variables";', path: '/app/theme.scss');

// Errors contain the position in the stylesheet
try {
    $sasso->compileString('.a { color: $missing; }');
} catch (SassoException $e) {
    $e->getMessage(); // Full message with source snippet and Sass stack trace
    $e->sassMessage;  // "Undefined variable."
    $e->sassLine;     // 1
    $e->sassColumn;   // 13
}
```

Use an importer to resolve imports yourself. It is called for URLs that are not found next to the
current file, before the load paths are searched. It returns the path of a stylesheet, where the
extension and the leading underscore can be omitted, or `null` to continue with the load paths.

```php
$sasso = new Sasso(
    importer: fn (string $url, ?string $containingFile): ?string => str_starts_with($url, '~')
        ? '/app/node_modules/' . substr($url, 1)
        : null,
);
```

### HtmlSanitizer - HTML Sanitizer

Remove unsafe HTML, for example from user input.

```php
use Shopware\PHPExtension\HtmlSanitizer\HtmlSanitizer;

$sanitizer = new HtmlSanitizer();
$sanitizer->sanitize('<p onclick="x()">Hi <script>y</script></p>'); // <p>Hi </p>

// Own rules, for example for comments of users
$comments = new HtmlSanitizer(
    tags: ['p', 'br', 'b', 'i', 'a'],
    attributes: ['a' => ['href']],
    schemes: ['https'],
    relative: false,
    rel: 'nofollow ugc',
);
```

Create it once and use it for many texts. All arguments are optional:

| Argument | Meaning | Default |
|---|---|---|
| `tags` | Allowed tags. Others are removed, but their text stays, except for scripts and styles. `[]` leaves only text | Text, lists, tables, links and images |
| `attributes` | Allowed attributes by tag, with `*` for all tags. `data-` and `aria-` names have to be given in full | `title`, `lang` and `dir`, and what links, images and tables need |
| `schemes` | Allowed schemes of URLs | `http`, `https`, `mailto`, `tel` |
| `styles` | Allowed CSS properties, the attribute `style` must be allowed too | none |
| `relative` | Allow URLs without a scheme or host | `true` |
| `rel` | The `rel` of all links, instead of their own | `null` |
| `length` | Maximum length of the HTML in bytes | `1000000` |

- Rules that could let scripts through, such as `script`, `svg`, `onclick` or `javascript`, throw a `ValueError`.
- HTML that is too long, or has more than 256 elements inside of each other, throws a `LengthException`.
- Links with a `target` always get `rel="noreferrer noopener"`.
- An `id` or `name` is kept only once per text. Allow them, and `class`, only if the text may use those of your page.
- The result is safe between tags, but not inside of an attribute or a script.

## Project Layout

Every feature is a crate of its own. `src/lib.rs` only puts them together to one PHP extension.

| Path | Content |
|------|---------|
| `crates/lightningcss` | LightningCSS bindings |
| `crates/sasso` | Sasso bindings |
| `crates/html-sanitizer` | HTML sanitizer |
| `tests` | PHPUnit tests of the whole extension |

A new feature needs a crate with a `register()` function, and a call of that in `src/lib.rs`.

## License

MIT
