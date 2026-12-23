# Shopware PHP Extension

A high-performance PHP extension written in Rust, providing bindings for:

- **LightningCSS** - Fast CSS parser, transformer, and minifier
- **[Sasso](https://github.com/momiji-rs/sasso)** - Fast Sass compiler, compatible with dart-sass
- **HtmlSanitizer** - Removes unsafe HTML, based on [Ammonia](https://github.com/rust-ammonia/ammonia)
- **Twig** - Twig 3 template engine, written in Rust. Only with the Cargo feature `twig`, which is off by default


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

# Build with the Twig engine
make build FEATURES=twig
```

The released packages do not contain the Twig engine.

## Running Tests

```bash
# Run tests with release build
make test

# Run tests with debug build
make test-debug

# Run also the tests of the Twig engine
make test FEATURES=twig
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

### Twig - Template Engine

This needs a build with the Cargo feature `twig`, see [Building](#building).

Render Twig 3 templates. The engine comes from [twig-zig](https://github.com/shyim/twig-zig).

```php
use Shopware\PHPExtension\Twig\Environment;
use Shopware\PHPExtension\Twig\Loader\FilesystemLoader;
use Shopware\PHPExtension\Twig\TwigFilter;

$twig = new Environment(new FilesystemLoader('/app/templates'), [
    'autoescape' => 'html',      // Default. Also js, css, url, html_attr, html_attr_relaxed, name or false
    'strict_variables' => true,  // Unknown variables are errors
]);

$twig->addFilter(new TwigFilter('shout', fn (string $text): string => strtoupper($text) . '!'));

echo $twig->render('page.html.twig', ['name' => 'Ada']);
```

The classes work like those of `twig/twig` 3.32 with the same name: loaders, `TwigFilter`, `TwigFunction`, `TwigTest`,
extensions, globals, runtime loaders, errors, `EscaperRuntime`, `AttributeExtension` with `#[AsTwigFilter]`,
`DebugExtension` for `dump()` and `StringLoaderExtension` for `template_from_string()`.

The engine does not replace `twig/twig` and does not need it, both can be used in the same application. So extensions
written for `twig/twig`, such as those of Symfony, Shopware and `twig/*-extra`, cannot be added: they have to use the
classes of this namespace.

Templates render as with `twig/twig`, and so do the parts of its API that programs use: `Lexer` with own delimiters,
`charset`, streaming, `SourcePolicyInterface`, `ProfilerExtension` with its dumpers and `DeprecationCollector`.

#### Own tags, operators and node visitors

The native engine renders templates without PHP code. An environment that has something of the following compiles its
templates to PHP instead, with the compiler of `twig/twig`, which the extension contains:

- Own tags (`TokenParser`), operators (`ExpressionParser`) or node visitors
- Filters, functions or tests with a `node_class` or `parser_callable`
- An own `Parser` or `Compiler`, or a subclass of `Lexer`

The result is the same, but such templates render at the speed of `twig/twig`, and not at that of the native engine. The
`cache` option is only for them: a directory or one of the `Cache` classes. The Shopware tags below exist only in the
native engine. Set `'native' => false` to compile all templates of an environment to PHP.

Like `twig/twig`, this needs the PHP extensions `ctype` and `mbstring`. The native engine does not.

Some differences to `twig/twig` remain:

- With the native engine there are no cache files and no PHP classes of templates. `TemplateWrapper::unwrap()` compiles
  the template for that
- A callback for unknown names can return a function, filter or test with a `node_class` or `parser_callable`. If that is
  noticed only when templates run already, just the template that needs it is compiled to PHP
- The global `twig_*()` functions, which `twig/twig` has deprecated, do not exist

Templates of the native engine stay in the memory of the PHP process and serve later requests. A changed template or
extension is noticed at once. As with the cache of `twig/twig`, the class of an extension stands for the filters, functions
and tests it returns, so extensions are not asked for them again while the templates are known. `shopware.twig_cache_size` in `php.ini` limits the size per process, the default is `64M`
and `0` turns the cache off.

#### Sandbox

Restrict what templates may use, for example when users write them. Everything that is not listed is an error:

```php
use Shopware\PHPExtension\Twig\Sandbox\SecurityPolicy;

$twig = new Environment($loader, [
    'sandbox' => new SecurityPolicy(
        allowedTags: ['if', 'for'],
        allowedFilters: ['upper', 'escape'], // Automatic escaping needs "escape"
        allowedMethods: [Product::class => ['getName']],
        allowedProperties: [Product::class => ['price']],
        allowedFunctions: ['max'],
    ),
]);
```

A `SandboxExtension` with a `SecurityPolicy` or your own `SecurityPolicyInterface` works as well, and
`new Sandbox($twig, $policy)` renders single templates in a sandbox.

`extends`, `use`, `parent()`, `block()`, `attribute()` and all tests stay allowed, unless `setStrict(true)` is called. Use
`['policy' => $policy, 'sandboxed' => false]` as option to restrict only what is included in `{% sandbox %}`.

#### Shopware tags

The tags of Shopware are built in:

| Tag | Purpose |
|-----|---------|
| `sw_extends`, `sw_include`, `sw_embed`, `sw_use`, `sw_import`, `sw_from` | Like the tags without `sw_`, but find the template in the hierarchy |
| `sw_block()`, `sw_icon`, `sw_thumbnails` | Blocks, icons and thumbnails |
| `foreach list as key => item`, `break`, `break 2`, `continue` | Loops as in PHP |
| `sw_macro_function` | Another name for `macro` |
| `return` | Ends a template or a macro. A macro then gives the value of `{% return value %}` |
| `trans`, `trans_default_domain` | Translations as in Symfony, without `for _self` |
| `sw_silent_feature_call` | Content for an old feature flag |

Pass the namespaces that can override templates, later ones win:

```php
$twig = new Environment($loader, [
    'template_hierarchy' => ['Storefront', 'Plugin', 'Theme'],
    'template_scopes' => ['default'],
    'silent_feature_call' => Feature::callSilentIfInactive(...),
]);
$twig->addFilter(new TwigFilter('trans', $translationExtension->trans(...)));
```

`sw_silent_feature_call` gives the name of the flag and a closure with its body to that callable, which decides whether the
body runs. `trans` needs a filter with the same name, which gets the message, the variables, the domain, the locale and the
count. A sandbox has to allow the tag and the filter.

The operators `&&` and `||`, the tests `array`, `bool`, `callable`, `float`, `int`, `object`, `scalar` and `string`, the
filters `intval`, `floatval`, `strval`, `boolval`, `md5` and `sha256` and the function `version_compare()` are built in too.
Do not add the `PhpSyntaxExtension` of Shopware: its own operators would turn off the native engine. Register only these of
it, because they need classes of Shopware:

- The filter `json_encode`. The one of Twig, which is used otherwise, **also shows the protected fields of entities**
- The function `array()`

Two things differ from Shopware on purpose. `sw_silent_feature_call` shows the output of its body, while Shopware does not
run a body that has output. And the `else` of a loop is only for empty loops, also after `break` or `continue`.

## Project Layout

Every feature is a crate of its own. `src/lib.rs` only puts them together to one PHP extension. The Twig
engine is optional: `cargo build --features twig`.

| Path | Content |
|------|---------|
| `crates/lightningcss` | LightningCSS bindings |
| `crates/sasso` | Sasso bindings |
| `crates/html-sanitizer` | HTML sanitizer |
| `crates/twig-syntax` | Twig lexer and parser, without PHP |
| `crates/twig` | Twig engine and its PHP classes |
| `tests` | PHPUnit tests of the whole extension |

A new feature needs a crate with a `register()` function, and a call of that in `src/lib.rs`.

## License

MIT, except for the Twig engine in `crates/twig` and `crates/twig-syntax`, the templates in `tests/Twig/Fixtures` and `tests/Twig/Support.php`, which
are BSD-3-Clause. `crates/twig/src/library/compiler.php` is the compiler of `twig/twig` and has the text of its license.
