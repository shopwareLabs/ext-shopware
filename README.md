# Shopware PHP Extension

A high-performance PHP extension written in Rust, providing bindings for:

- **LightningCSS** - Fast CSS parser, transformer, and minifier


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



## License

MIT
