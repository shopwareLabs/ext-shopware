<?php

// The classes of the Twig engine that are written in PHP. `library.rs` splits
// this file, and each class is compiled when a program uses it.

namespace Shopware\PHPExtension\Twig\Extension {
    use Shopware\PHPExtension\Twig\Internal\Php\CoreExtension as PhpCore;
    use Shopware\PHPExtension\Twig\Node\Expression\ConstantExpression;
    use Shopware\PHPExtension\Twig\Node\Expression\Filter\EscapeFilter;
    use Shopware\PHPExtension\Twig\Node\Expression\Filter\RawFilter;
    use Shopware\PHPExtension\Twig\Node\Expression\FunctionNode\RenderSandboxedFunction;
    use Shopware\PHPExtension\Twig\Node\Node;
    use Shopware\PHPExtension\Twig\NodeVisitor\EscaperNodeVisitor;
    use Shopware\PHPExtension\Twig\NodeVisitor\OptimizerNodeVisitor;
    use Shopware\PHPExtension\Twig\NodeVisitor\SandboxNodeVisitor;
    use Shopware\PHPExtension\Twig\NodeVisitor\YieldNotReadyNodeVisitor;
    use Shopware\PHPExtension\Twig\Profiler\NodeVisitor\ProfilerNodeVisitor;
    use Shopware\PHPExtension\Twig\Sandbox\SecurityChecker;
    use Shopware\PHPExtension\Twig\TokenParser\AutoEscapeTokenParser;
    use Shopware\PHPExtension\Twig\TokenParser\SandboxTokenParser;
    use Shopware\PHPExtension\Twig\Attribute\AsTwigFilter;
    use Shopware\PHPExtension\Twig\Attribute\AsTwigFunction;
    use Shopware\PHPExtension\Twig\Attribute\AsTwigTest;
    use Shopware\PHPExtension\Twig\Environment;
    use Shopware\PHPExtension\Twig\FileExtensionEscapingStrategy;
    use Shopware\PHPExtension\Twig\Internal\SandboxState;
    use Shopware\PHPExtension\Twig\Internal\TemplateRunner;
    use Shopware\PHPExtension\Twig\Profiler\Profile;
    use Shopware\PHPExtension\Twig\Runtime\EscaperRuntime;
    use Shopware\PHPExtension\Twig\Runtime\SandboxBridgeRuntime;
    use Shopware\PHPExtension\Twig\Sandbox\Sandbox;
    use Shopware\PHPExtension\Twig\Sandbox\SecurityError;
    use Shopware\PHPExtension\Twig\Sandbox\SecurityPolicyInterface;
    use Shopware\PHPExtension\Twig\Sandbox\SourcePolicyInterface;
    use Shopware\PHPExtension\Twig\Source;
    use Shopware\PHPExtension\Twig\TemplateWrapper;
    use Shopware\PHPExtension\Twig\TwigFilter;
    use Shopware\PHPExtension\Twig\TwigFunction;
    use Shopware\PHPExtension\Twig\TwigTest;

    /** Reads the filters, functions and tests of a class from its attributes. */
    class AttributeExtension extends AbstractExtension
    {
        private ?array $callables = null;

        public function __construct(private ?string $class = null)
        {
            if (self::class === static::class && (null === $class || self::class === $class)) {
                throw new \InvalidArgumentException(sprintf('"%s" requires the name of a class with attributes.', self::class));
            }
            if (self::class !== static::class && null !== $class && static::class !== $class) {
                throw new \InvalidArgumentException(sprintf('Do not call the parent constructor when extending "%s", the attributes are read from the extension class itself.', self::class));
            }
        }

        final public function getClass(): string
        {
            return $this->class ?? static::class;
        }

        final public function getFilters(): array
        {
            return $this->callables(TwigFilter::class);
        }

        final public function getFunctions(): array
        {
            return $this->callables(TwigFunction::class);
        }

        final public function getTests(): array
        {
            return $this->callables(TwigTest::class);
        }

        public function getLastModified(): int
        {
            $file = (string) (new \ReflectionClass($this->getClass()))->getFileName();

            return max(parent::getLastModified(), is_file($file) ? filemtime($file) : 0);
        }

        private function callables(string $kind): array
        {
            if (null === $this->callables) {
                $this->callables = [
                    TwigFilter::class => $this->read(AsTwigFilter::class, TwigFilter::class),
                    TwigFunction::class => $this->read(AsTwigFunction::class, TwigFunction::class),
                    TwigTest::class => $this->read(AsTwigTest::class, TwigTest::class),
                ];
            }

            return $this->callables[$kind];
        }

        private function read(string $attributeClass, string $callableClass): array
        {
            $callables = [];
            $class = new \ReflectionClass($this->getClass());
            foreach ($class->getMethods() as $method) {
                foreach ($method->getAttributes($attributeClass) as $reflection) {
                    $attribute = $reflection->newInstance();
                    $callable = new $callableClass($attribute->name, [$class->name, $method->getName()], $this->options($attribute, $method));
                    if ($callable->getMinimalNumberOfRequiredArguments() > $method->getNumberOfParameters()) {
                        throw new \LogicException(sprintf('"%s::%s()" needs at least %d arguments to be used %s, but only %d defined.', $class->getName(), $method->getName(), $callable->getMinimalNumberOfRequiredArguments(), substr(strrchr($attributeClass, '\\'), 1), $method->getNumberOfParameters()));
                    }
                    $callables[$attribute->name] = $callable;
                }
            }

            return array_values($callables);
        }

        private function options(object $attribute, \ReflectionMethod $method): array
        {
            $options = [
                'needs_context' => $attribute->needsContext ?? false,
                'needs_environment' => $attribute->needsEnvironment ?? $this->needsEnvironment($method),
                'needs_charset' => $attribute->needsCharset ?? false,
                'needs_is_sandboxed' => $attribute->needsIsSandboxed ?? false,
                'is_variadic' => $method->isVariadic(),
                'always_allowed_in_sandbox' => $attribute->alwaysAllowedInSandbox ?? false,
                'deprecation_info' => $attribute->deprecationInfo,
            ];
            // Not every kind of attribute has all of these.
            $more = [
                'is_safe' => $attribute->isSafe ?? null,
                'is_safe_callback' => $attribute->isSafeCallback ?? null,
                'pre_escape' => $attribute->preEscape ?? null,
                'preserves_safety' => $attribute->preservesSafety ?? null,
            ];

            return $options + array_filter($more, static fn ($option) => null !== $option);
        }

        private function needsEnvironment(\ReflectionMethod $method): bool
        {
            $parameter = $method->getParameters()[0] ?? null;
            $type = $parameter?->getType();

            return $type instanceof \ReflectionNamedType && Environment::class === $type->getName() && !$parameter->isVariadic();
        }
    }
}

namespace Shopware\PHPExtension\Twig\Attribute {
    use Shopware\PHPExtension\Twig\DeprecatedCallableInfo;

    #[\Attribute(\Attribute::TARGET_CLASS)]
    final class YieldReady
    {
    }

    #[\Attribute(\Attribute::TARGET_METHOD)]
    final class FirstClassTwigCallableReady
    {
    }

    #[\Attribute(\Attribute::TARGET_METHOD | \Attribute::IS_REPEATABLE)]
    final class AsTwigFilter
    {
        public function __construct(
            public string $name,
            public ?bool $needsCharset = null,
            public ?bool $needsEnvironment = null,
            public ?bool $needsContext = null,
            public ?bool $needsIsSandboxed = null,
            public ?array $isSafe = null,
            public string|array|null $isSafeCallback = null,
            public ?string $preEscape = null,
            public ?array $preservesSafety = null,
            public ?DeprecatedCallableInfo $deprecationInfo = null,
            public ?bool $alwaysAllowedInSandbox = null,
        ) {
        }
    }

    #[\Attribute(\Attribute::TARGET_METHOD | \Attribute::IS_REPEATABLE)]
    final class AsTwigFunction
    {
        public function __construct(
            public string $name,
            public ?bool $needsCharset = null,
            public ?bool $needsEnvironment = null,
            public ?bool $needsContext = null,
            public ?bool $needsIsSandboxed = null,
            public ?array $isSafe = null,
            public string|array|null $isSafeCallback = null,
            public ?DeprecatedCallableInfo $deprecationInfo = null,
            public ?bool $alwaysAllowedInSandbox = null,
        ) {
        }
    }

    #[\Attribute(\Attribute::TARGET_METHOD | \Attribute::IS_REPEATABLE)]
    final class AsTwigTest
    {
        public function __construct(
            public string $name,
            public ?bool $needsCharset = null,
            public ?bool $needsEnvironment = null,
            public ?bool $needsContext = null,
            public ?bool $needsIsSandboxed = null,
            public ?DeprecatedCallableInfo $deprecationInfo = null,
            public ?bool $alwaysAllowedInSandbox = null,
        ) {
        }
    }
}

namespace Shopware\PHPExtension\Twig\Util {
    use Shopware\PHPExtension\Twig\Environment;
    use Shopware\PHPExtension\Twig\Error\SyntaxError;
    use Shopware\PHPExtension\Twig\Internal\TemplateRunner;

    /** Finds the deprecated features that templates use. */
    final class DeprecationCollector
    {
        public function __construct(private Environment $twig)
        {
        }

        public function collectDir(string $dir, string $ext = '.twig'): array
        {
            $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir), \RecursiveIteratorIterator::LEAVES_ONLY);

            return $this->collect(new TemplateDirIterator(new \RegexIterator($files, '{'.preg_quote($ext).'$}')));
        }

        /** Takes the texts of templates by their names. */
        public function collect(\Traversable $iterator): array
        {
            $deprecations = [];
            set_error_handler(static function ($type, $message) use (&$deprecations) {
                if (\E_USER_DEPRECATED === $type) {
                    $deprecations[] = $message;
                }

                return false;
            });
            try {
                foreach ($iterator as $name => $contents) {
                    try {
                        TemplateRunner::check($this->twig, (string) $name, (string) $contents);
                    } catch (SyntaxError) {
                        // It has no valid syntax, so nothing in it is deprecated.
                    }
                }
            } finally {
                restore_error_handler();
            }

            return $deprecations;
        }
    }

    class TemplateDirIterator extends \IteratorIterator
    {
        #[\ReturnTypeWillChange]
        public function current()
        {
            return file_get_contents(parent::current());
        }

        #[\ReturnTypeWillChange]
        public function key()
        {
            return (string) parent::key();
        }
    }
}

namespace Shopware\PHPExtension\Twig\Profiler {
    final class Profile implements \IteratorAggregate, \Serializable
    {
        public const ROOT = 'ROOT';
        public const BLOCK = 'block';
        public const TEMPLATE = 'template';
        public const MACRO = 'macro';
        private $starts = [];
        private $ends = [];
        private $profiles = [];

        public function __construct(
            private string $template = 'main',
            private string $type = self::ROOT,
            private string $name = 'main',
        ) {
            $this->name = str_starts_with($name, '__internal_') ? 'INTERNAL' : $name;
            $this->enter();
        }

        public function getTemplate(): string
        {
            return $this->template;
        }

        public function getType(): string
        {
            return $this->type;
        }

        public function getName(): string
        {
            return $this->name;
        }

        public function isRoot(): bool
        {
            return self::ROOT === $this->type;
        }

        public function isTemplate(): bool
        {
            return self::TEMPLATE === $this->type;
        }

        public function isBlock(): bool
        {
            return self::BLOCK === $this->type;
        }

        public function isMacro(): bool
        {
            return self::MACRO === $this->type;
        }

        public function getProfiles(): array
        {
            return $this->profiles;
        }

        public function addProfile(self $profile): void
        {
            $this->profiles[] = $profile;
        }

        /**
         * Returns the duration in microseconds.
         */
        public function getDuration(): float
        {
            if ($this->isRoot() && $this->profiles) {
                // for the root node with children, duration is the sum of all child durations
                $duration = 0;
                foreach ($this->profiles as $profile) {
                    $duration += $profile->getDuration();
                }

                return $duration;
            }

            return isset($this->ends['wt']) && isset($this->starts['wt']) ? $this->ends['wt'] - $this->starts['wt'] : 0;
        }

        /**
         * Returns the start time in microseconds.
         */
        public function getStartTime(): float
        {
            return $this->starts['wt'] ?? 0.0;
        }

        /**
         * Returns the end time in microseconds.
         */
        public function getEndTime(): float
        {
            return $this->ends['wt'] ?? 0.0;
        }

        /**
         * Returns the memory usage in bytes.
         */
        public function getMemoryUsage(): int
        {
            return isset($this->ends['mu']) && isset($this->starts['mu']) ? $this->ends['mu'] - $this->starts['mu'] : 0;
        }

        /**
         * Returns the peak memory usage in bytes.
         */
        public function getPeakMemoryUsage(): int
        {
            return isset($this->ends['pmu']) && isset($this->starts['pmu']) ? $this->ends['pmu'] - $this->starts['pmu'] : 0;
        }

        /**
         * Starts the profiling.
         */
        public function enter(): void
        {
            $this->starts = [
                'wt' => microtime(true),
                'mu' => memory_get_usage(),
                'pmu' => memory_get_peak_usage(),
            ];
        }

        /**
         * Stops the profiling.
         */
        public function leave(): void
        {
            $this->ends = [
                'wt' => microtime(true),
                'mu' => memory_get_usage(),
                'pmu' => memory_get_peak_usage(),
            ];
        }

        public function reset(): void
        {
            $this->starts = $this->ends = $this->profiles = [];
            $this->enter();
        }

        public function getIterator(): \Traversable
        {
            return new \ArrayIterator($this->profiles);
        }

        public function serialize(): string
        {
            return serialize($this->__serialize());
        }

        public function unserialize($data): void
        {
            $this->__unserialize(unserialize($data, ['allowed_classes' => [self::class]]));
        }

        public function __serialize(): array
        {
            return [$this->template, $this->name, $this->type, $this->starts, $this->ends, $this->profiles];
        }

        public function __unserialize(array $data): void
        {
            [$this->template, $this->name, $this->type, $this->starts, $this->ends, $this->profiles] = $data;
        }
    }
}

namespace Shopware\PHPExtension\Twig\Profiler\Dumper {
    use Shopware\PHPExtension\Twig\Profiler\Profile;

    abstract class BaseDumper
    {
        private $root;

        public function dump(Profile $profile): string
        {
            return $this->dumpProfile($profile);
        }

        abstract protected function formatTemplate(Profile $profile, $prefix): string;

        abstract protected function formatNonTemplate(Profile $profile, $prefix): string;

        abstract protected function formatTime(Profile $profile, $percent): string;

        protected function formatRoot(Profile $profile): string
        {
            return $profile->getName();
        }

        private function dumpProfile(Profile $profile, $prefix = '', $sibling = false): string
        {
            if ($profile->isRoot()) {
                $this->root = $profile->getDuration();
                $start = $this->formatRoot($profile);
            } else {
                if ($profile->isTemplate()) {
                    $start = $this->formatTemplate($profile, $prefix);
                } else {
                    $start = $this->formatNonTemplate($profile, $prefix);
                }
                $prefix .= $sibling ? '│ ' : '  ';
            }

            $percent = $this->root ? $profile->getDuration() / $this->root * 100 : 0;

            if ($profile->getDuration() * 1000 < 1) {
                $str = $start."\n";
            } else {
                $str = sprintf("%s %s\n", $start, $this->formatTime($profile, $percent));
            }

            $nCount = count($profile->getProfiles());
            foreach ($profile as $i => $p) {
                $str .= $this->dumpProfile($p, $prefix, $i + 1 !== $nCount);
            }

            return $str;
        }
    }

    final class TextDumper extends BaseDumper
    {
        protected function formatTemplate(Profile $profile, $prefix): string
        {
            return sprintf('%s└ %s', $prefix, $profile->getTemplate());
        }

        protected function formatNonTemplate(Profile $profile, $prefix): string
        {
            return sprintf('%s└ %s::%s(%s)', $prefix, $profile->getTemplate(), $profile->getType(), $profile->getName());
        }

        protected function formatTime(Profile $profile, $percent): string
        {
            return sprintf('%.2fms/%.0f%%', $profile->getDuration() * 1000, $percent);
        }
    }

    final class HtmlDumper extends BaseDumper
    {
        private static $colors = [
            'block' => '#dfd',
            'macro' => '#ddf',
            'template' => '#ffd',
            'big' => '#d44',
        ];

        public function dump(Profile $profile): string
        {
            return '<pre>'.parent::dump($profile).'</pre>';
        }

        protected function formatRoot(Profile $profile): string
        {
            return self::escape($profile->getName());
        }

        protected function formatTemplate(Profile $profile, $prefix): string
        {
            return sprintf('%s└ <span style="background-color: %s">%s</span>', $prefix, self::$colors['template'], self::escape($profile->getTemplate()));
        }

        protected function formatNonTemplate(Profile $profile, $prefix): string
        {
            return sprintf('%s└ %s::%s(<span style="background-color: %s">%s</span>)', $prefix, self::escape($profile->getTemplate()), $profile->getType(), self::$colors[$profile->getType()] ?? 'auto', self::escape($profile->getName()));
        }

        protected function formatTime(Profile $profile, $percent): string
        {
            return sprintf('<span style="color: %s">%.2fms/%.0f%%</span>', $percent > 20 ? self::$colors['big'] : 'auto', $profile->getDuration() * 1000, $percent);
        }

        private static function escape(string $value): string
        {
            return htmlspecialchars($value, \ENT_QUOTES | \ENT_SUBSTITUTE, 'UTF-8');
        }
    }

    final class BlackfireDumper
    {
        public function dump(Profile $profile): string
        {
            $data = [];
            $this->dumpProfile('main()', $profile, $data);
            $this->dumpChildren('main()', $profile, $data);

            $start = sprintf('%f', microtime(true));
            $str = <<<EOF
    file-format: BlackfireProbe
    cost-dimensions: wt mu pmu
    request-start: $start


    EOF;

            foreach ($data as $name => $values) {
                $str .= "$name//{$values['ct']} {$values['wt']} {$values['mu']} {$values['pmu']}\n";
            }

            return $str;
        }

        private function dumpChildren(string $parent, Profile $profile, &$data): void
        {
            foreach ($profile as $p) {
                if ($p->isTemplate()) {
                    $name = $p->getTemplate();
                } else {
                    $name = sprintf('%s::%s(%s)', $p->getTemplate(), $p->getType(), $p->getName());
                }
                $this->dumpProfile(sprintf('%s==>%s', $parent, $name), $p, $data);
                $this->dumpChildren($name, $p, $data);
            }
        }

        private function dumpProfile(string $edge, Profile $profile, &$data): void
        {
            if (isset($data[$edge])) {
                ++$data[$edge]['ct'];
                $data[$edge]['wt'] += floor($profile->getDuration() * 1000000);
                $data[$edge]['mu'] += $profile->getMemoryUsage();
                $data[$edge]['pmu'] += $profile->getPeakMemoryUsage();
            } else {
                $data[$edge] = [
                    'ct' => 1,
                    'wt' => floor($profile->getDuration() * 1000000),
                    'mu' => $profile->getMemoryUsage(),
                    'pmu' => $profile->getPeakMemoryUsage(),
                ];
            }
        }
    }
}

/** Describes the arguments of a call for the option `is_safe_callback`. */
namespace Shopware\PHPExtension\Twig\Internal {
    use Shopware\PHPExtension\Twig\Error\RuntimeError;
    use Shopware\PHPExtension\Twig\TemplateWrapper;

    /** Renders in a fiber that pauses after each part of the text. */
    final class Stream
    {
        /** Those that render a stream. */
        private static \WeakMap $fibers;

        private string $part = '';

        public static function of(TemplateWrapper $template, array $context, ?string $block = null): \Generator
        {
            self::$fibers ??= new \WeakMap();
            if (null !== ($current = \Fiber::getCurrent()) && !isset(self::$fibers[$current])) {
                // A template that pauses the fiber of the program must not pause that of the stream instead.
                yield null === $block ? $template->render($context) : $template->renderBlock($block, $context);

                return;
            }
            $stream = new self();
            $fiber = new \Fiber(static fn () => TemplateRunner::run($template, $context, $block, $stream));
            self::$fibers[$fiber] = true;
            $paused = $fiber->start();
            try {
                while (!$fiber->isTerminated()) {
                    if ($paused !== $stream) {
                        $paused = $fiber->throw(new \Error('Cannot suspend outside of fiber'));
                        continue;
                    }
                    try {
                        yield $stream->part;
                    } catch (\Throwable $error) {
                        $paused = $fiber->throw($error);
                        continue;
                    }
                    $paused = $fiber->resume(true);
                }
            } finally {
                if ($fiber->isSuspended()) {
                    try {
                        $fiber->resume(false);
                    } catch (\Throwable) {
                        // Nobody reads the stream any more.
                    }
                }
            }
        }

        /** Whether to go on. */
        public function part(string $part): bool
        {
            $this->part = $part;

            return \Fiber::suspend($this);
        }
    }

    /** What a sandbox needs to know about the parameters of PHP functions. */
    final class Parameter
    {
        /** How error messages name a function. */
        public static function callableName(\ReflectionFunctionAbstract $function): string
        {
            if ($function instanceof \ReflectionMethod) {
                return $function->class.'::'.$function->name;
            }
            if (str_contains($function->name, '{closure')) {
                return 'Closure';
            }
            $class = $function->getClosureThis() ? get_debug_type($function->getClosureThis()) : $function->getClosureScopeClass()?->name;

            return (null === $class ? '' : $class.'::').$function->name;
        }

        /** Whether PHP can never convert to a string what the parameter gets. */
        public static function isTyped(\ReflectionParameter $parameter): bool
        {
            return self::isClosed($parameter->getType(), $parameter->getDeclaringClass());
        }

        private static function isClosed(?\ReflectionType $type, ?\ReflectionClass $scope): bool
        {
            $isClosed = static fn ($type) => self::isClosed($type, $scope);
            if ($type instanceof \ReflectionUnionType) {
                return !array_filter($type->getTypes(), static fn ($type) => !$isClosed($type));
            }
            if ($type instanceof \ReflectionIntersectionType) {
                return (bool) array_filter($type->getTypes(), $isClosed);
            }
            if (!$type instanceof \ReflectionNamedType) {
                return false;
            }
            $name = $type->getName();
            if ($type->isBuiltin()) {
                return in_array($name, ['null', 'int', 'float', 'bool', 'true', 'false', 'void', 'never'], true);
            }
            $class = match ($name) {
                'self', 'static' => $scope,
                'parent' => $scope?->getParentClass() ?: null,
                default => class_exists($name, false) ? new \ReflectionClass($name) : null,
            };

            // A class that is not final can have a subclass that is a string.
            return $class?->isFinal()
                && !$class->implementsInterface(\Stringable::class)
                && !$class->implementsInterface(\Traversable::class);
        }
    }

    /** What the engine needs an error handler for. */
    final class Sorter
    {
        /** Sorts like PHP does, also where it has rules of its own, as for enums. */
        public static function sort(array $values): array
        {
            asort($values);

            return $values;
        }
    }

    /** Stands for what was added to an environment directly. */
    final class Signature
    {
        public static function of(array $filters, array $functions, array $tests, array $tokenParsers, array $nodeVisitors): string
        {
            $signature = [];
            foreach (['filter' => $filters, 'function' => $functions, 'test' => $tests] as $kind => $callables) {
                foreach ($callables as $name => $callable) {
                    $signature[$kind][$name] = self::describe($callable);
                }
            }
            foreach ($tokenParsers as $tag => $parser) {
                $signature['tags'][$tag] = $parser::class;
            }
            foreach ($nodeVisitors as $visitor) {
                $signature['visitors'][] = $visitor::class;
            }

            return hash('xxh128', serialize($signature));
        }

        private static function describe(\Shopware\PHPExtension\Twig\AbstractTwigCallable $callable): array
        {
            $signature = [$callable::class, self::plain($callable->getOptions())];
            $target = $callable->getCallable();
            // The code of the program fixes what has a name, so nothing is loaded for it.
            if (null === $target || is_string($target) || (is_array($target) && is_string($target[0]))) {
                return [...$signature, $target];
            }
            try {
                $reflection = new \Shopware\PHPExtension\Twig\Util\ReflectionCallable($callable);
            } catch (\LogicException) {
                return $signature;
            }
            $target = $reflection->getCallable();
            $signature[] = match (true) {
                is_array($target) && is_object($target[0]) => ['object_method' => [$target[0]::class, $target[1]]],
                is_object($target) => ['object' => $target::class],
                default => $target,
            };
            // Named arguments and the sandbox depend on the parameters. The text
            // shows them without running the code of default values.
            $precision = ini_set('precision', '-1');
            try {
                foreach ($reflection->getReflector()->getParameters() as $parameter) {
                    $signature[] = [(string) $parameter, $parameter->getDeclaringClass()?->name];
                }
            } finally {
                if (false !== $precision) {
                    ini_set('precision', $precision);
                }
            }

            return $signature;
        }

        private static function plain(mixed $value): mixed
        {
            return match (true) {
                is_array($value) => array_map(self::plain(...), $value),
                $value instanceof \UnitEnum => $value::class.'::'.$value->name,
                is_object($value) => $value::class,
                is_resource($value) => get_resource_type($value),
                default => $value,
            };
        }
    }

    /** What only PHP code can do exactly like PHP code. */
    final class Operations
    {
        public static function chain(iterable $first, mixed $last): \Generator
        {
            yield from $first;
            yield $last;
        }

        /** Loads the template only when the first part is read. */
        public static function stream(object $environment, string $template, string $method, mixed ...$args): \Generator
        {
            yield from $environment->load($template)->$method(...$args);
        }

        /** An escaper as `EscaperExtension::setEscaper()` takes it. */
        public static function escaper(callable $escaper, object $environment): \Closure
        {
            return static fn ($string, $charset) => $escaper($environment, $string, $charset);
        }

        /** Does what `trigger_deprecation()` of Symfony does. */
        public static function deprecate(string $package, string $version, string $message, mixed ...$args): void
        {
            @trigger_error(('' === $package.$version ? '' : "Since $package $version: ").($args ? vsprintf($message, $args) : $message), \E_USER_DEPRECATED);
        }

        /** Only for the warnings and errors. */
        public static function key(mixed $key): bool
        {
            return isset([][$key]);
        }

        public static function item(array $values, int|string $key): mixed
        {
            return $values[$key];
        }

        // PHP has faster code for two values, which decides differently if none
        // is larger. It uses that only for calls in PHP code.
        public static function min(mixed $a, mixed $b): mixed
        {
            return \min($a, $b);
        }

        public static function max(mixed $a, mixed $b): mixed
        {
            return \max($a, $b);
        }
    }

    final class Regexp
    {
        public static function match(string $regexp, ?string $str): int
        {
            $result = self::run($regexp, $str ?? '', $error);
            if (null !== $error) {
                throw new RuntimeError(sprintf('Regexp "%s" passed to "matches" is not valid: %s', $regexp, $error));
            }
            if (false === $result) {
                throw new RuntimeError(sprintf('Regexp "%s" passed to "matches" failed: %s.', $regexp, preg_last_error_msg()));
            }

            return $result;
        }

        public static function check(string $regexp): ?string
        {
            self::run($regexp, '', $error);

            return null === $error ? null : sprintf('Regexp "%s" passed to "matches" is not valid: %s.', $regexp, $error);
        }

        private static function run(string $regexp, string $str, ?string &$error): int|false
        {
            $error = null;
            set_error_handler(static function ($type, $message) use (&$error) {
                $error = substr($message, 14);

                return true;
            });
            try {
                return preg_match($regexp, $str);
            } finally {
                restore_error_handler();
            }
        }
    }
}

namespace Shopware\PHPExtension\Twig\Internal\Php {
    use Shopware\PHPExtension\Twig\Compiler;
    use Shopware\PHPExtension\Twig\Environment;
    use Shopware\PHPExtension\Twig\Error\Error;
    use Shopware\PHPExtension\Twig\Error\RuntimeError;
    use Shopware\PHPExtension\Twig\Error\SyntaxError;
    use Shopware\PHPExtension\Twig\ExpressionParser\ExpressionParsers;
    use Shopware\PHPExtension\Twig\ExpressionParser\Infix\BinaryOperatorExpressionParser;
    use Shopware\PHPExtension\Twig\ExpressionParser\InfixAssociativity;
    use Shopware\PHPExtension\Twig\ExpressionParser\Prefix\UnaryOperatorExpressionParser;
    use Shopware\PHPExtension\Twig\Cache;
    use Shopware\PHPExtension\Twig\Extension;
    use Shopware\PHPExtension\Twig\ExtensionSet;
    use Shopware\PHPExtension\Twig\Internal\Operations;
    use Shopware\PHPExtension\Twig\Lexer;
    use Shopware\PHPExtension\Twig\Loader\ArrayLoader;
    use Shopware\PHPExtension\Twig\Loader\ChainLoader;
    use Shopware\PHPExtension\Twig\Node\ModuleNode;
    use Shopware\PHPExtension\Twig\Node\Node;
    use Shopware\PHPExtension\Twig\NodeVisitor;
    use Shopware\PHPExtension\Twig\Parser;
    use Shopware\PHPExtension\Twig\Source;
    use Shopware\PHPExtension\Twig\Template;
    use Shopware\PHPExtension\Twig\TokenParser;
    use Shopware\PHPExtension\Twig\TokenStream;

    /** The tags, node visitors and operators of an extension set. */
    final class Syntax
    {
        private array $parsers = [];
        private array $visitors = [];
        private ExpressionParsers $operators;
        private array $builtins = ['filter' => [], 'function' => [], 'test' => []];
        private ?string $sandboxSignature = null;

        public function __construct(private ExtensionSet $set, array $parsers, array $visitors, private array $callbacks)
        {
            $this->operators = new ExpressionParsers();
            foreach ($set->getExtensions() as $extension) {
                if ($set::isNative($extension)) {
                    foreach (['filter' => $extension->getFilters(), 'function' => $extension->getFunctions(), 'test' => $extension->getTests()] as $kind => $callables) {
                        foreach ($callables as $callable) {
                            $this->builtins[$kind][$callable->getName()] = $callable;
                        }
                    }
                }
                foreach (self::parsers($extension) as $parser) {
                    $this->parsers[$parser->getTag()] = $parser;
                }
                foreach (self::list($extension, 'getNodeVisitors') as $visitor) {
                    $this->visitors[] = $visitor;
                }
                $this->operators->add(self::list($extension, 'getExpressionParsers'));
                if ($old = $this->operators($extension)) {
                    Operations::deprecate('twig/twig', '3.21', sprintf('Extension "%s" uses the old signature for "getOperators()", please implement "getExpressionParsers()" instead.', $extension::class));
                    $this->operators->add($old);
                }
            }
            foreach ($parsers as $tag => $parser) {
                $this->parsers[$tag] = $parser;
            }
            array_push($this->visitors, ...$visitors);
        }

        private static function list(Extension\ExtensionInterface $extension, string $method): array
        {
            $list = method_exists($extension, $method) ? $extension->$method() : [];

            return is_array($list) ? $list : iterator_to_array($list, false);
        }

        private static function parsers(Extension\ExtensionInterface $extension): array
        {
            $parsers = self::list($extension, 'getTokenParsers');
            foreach ($parsers as $parser) {
                if (!$parser instanceof TokenParser\TokenParserInterface) {
                    throw new \LogicException(sprintf('getTokenParsers() must return an array of \%s.', TokenParser\TokenParserInterface::class));
                }
            }

            return $parsers;
        }

        private static function oldOperators(Extension\ExtensionInterface $extension): array
        {
            $operators = $extension->getOperators();
            if (!is_array($operators)) {
                throw new \InvalidArgumentException(sprintf('"%s::getOperators()" must return an array with operators, got "%s".', $extension::class, get_debug_type($operators).(is_resource($operators) ? '' : '#'.$operators)));
            }
            if (2 !== count($operators)) {
                throw new \InvalidArgumentException(sprintf('"%s::getOperators()" must return an array of 2 elements, got %d.', $extension::class, count($operators)));
            }

            return array_values($operators);
        }

        private function operators(Extension\ExtensionInterface $extension): array
        {
            [$unary, $binary] = self::oldOperators($extension);
            $parsers = [];
            foreach ($unary as $name => $op) {
                $parsers[] = new UnaryOperatorExpressionParser($op['class'], $name, $op['precedence'], $op['precedence_change'] ?? null, '', $op['aliases'] ?? []);
            }
            foreach ($binary as $name => $op) {
                $side = match ($op['associativity']) {
                    1 => InfixAssociativity::Left,
                    2 => InfixAssociativity::Right,
                    default => throw new \InvalidArgumentException(sprintf('Invalid associativity "%s" for operator "%s".', $op['associativity'], $name)),
                };
                $args = [$op['class'], $name, $op['precedence'], $side, $op['precedence_change'] ?? null, '', $op['aliases'] ?? []];
                if (isset($op['callable'])) {
                    Operations::deprecate('twig/twig', '3.21', sprintf('Using a non-ExpressionParserInterface object to define the "%s" binary operator is deprecated.', $name));
                }
                $parsers[] = isset($op['callable']) ? new CallableOperator($op['callable'], ...$args) : new BinaryOperatorExpressionParser(...$args);
            }

            return $parsers;
        }

        /** The callables that Twig brings along, by kind and name. */
        public function builtins(): array
        {
            return $this->builtins;
        }

        public function getTokenParsers(): array
        {
            return $this->parsers;
        }

        public function getTokenParser(string $name): ?TokenParser\TokenParserInterface
        {
            if (isset($this->parsers[$name])) {
                return $this->parsers[$name];
            }
            foreach ($this->callbacks as $callback) {
                if (false !== $parser = $callback($name)) {
                    return $parser;
                }
            }

            return null;
        }

        public function getNodeVisitors(): array
        {
            return $this->visitors;
        }

        public function getExpressionParsers(): ExpressionParsers
        {
            return $this->operators;
        }

        /** What a sandbox always allows changes the compiled code. */
        public function getSandboxSignature(): string
        {
            if (null !== $this->sandboxSignature) {
                return $this->sandboxSignature;
            }
            $signature = [];
            foreach ([$this->parsers, $this->set->every('filter'), $this->set->every('function'), $this->set->every('test')] as $kind => $all) {
                $names = array_keys(array_filter($all, static fn ($one) => method_exists($one, 'isAlwaysAllowedInSandbox') && $one->isAlwaysAllowedInSandbox()));
                sort($names, \SORT_STRING);
                $signature[$kind] = $names;
            }

            return $this->sandboxSignature = hash('sha256', serialize($signature));
        }
    }

    /** An operator of the old kind that brings its own parser. */
    final class CallableOperator extends BinaryOperatorExpressionParser
    {
        private $callable;

        public function __construct(callable $callable, mixed ...$args)
        {
            parent::__construct(...$args);
            $this->callable = $callable;
        }

        public function parse(Parser $parser, \Shopware\PHPExtension\Twig\Node\Expression\AbstractExpression $expr, \Shopware\PHPExtension\Twig\Token $token): \Shopware\PHPExtension\Twig\Node\Expression\AbstractExpression
        {
            return ($this->callable)($parser, $expr);
        }
    }

    /** Compiles templates to PHP like twig/twig, for what the native engine cannot do. */
    final class Engine
    {
        private ?Lexer $lexer = null;
        private ?Parser $parser = null;
        private ?Compiler $compiler = null;
        private array $loaded = [];
        private array $removed = [];
        private mixed $option = null;
        private ?Cache\CacheInterface $cache = null;

        public function __construct(private Environment $env)
        {
        }

        public function setLexer(Lexer $lexer): void
        {
            $this->lexer = $lexer;
        }

        public function setParser(Parser $parser): void
        {
            $this->parser = $parser;
        }

        public function setCompiler(Compiler $compiler): void
        {
            $this->compiler = $compiler;
        }

        public function tokenize(Source $source): TokenStream
        {
            return ($this->lexer ??= new Lexer($this->env))->tokenize($source);
        }

        public function parse(TokenStream $stream): ModuleNode
        {
            return ($this->parser ??= new Parser($this->env))->parse($stream);
        }

        public function compile(Node $node): string
        {
            return ($this->compiler ??= new Compiler($this->env))->compile($node)->getSource();
        }

        public function compileSource(Source $source): string
        {
            try {
                return $this->env->compile($this->env->parse($this->env->tokenize($source)));
            } catch (Error $e) {
                $e->setSourceContext($source);
                throw $e;
            } catch (\Exception $e) {
                throw new SyntaxError(sprintf('An exception has been thrown during the compilation of a template ("%s").', $e->getMessage()), -1, $source, $e);
            }
        }

        /** The object for the `cache` option. */
        public function getCache(): Cache\CacheInterface
        {
            $option = $this->env->getCache();
            if (null === $this->cache || $option !== $this->option) {
                $this->option = $option;
                $this->cache = match (true) {
                    $option instanceof Cache\CacheInterface => $option,
                    is_string($option) => new Cache\FilesystemCache($option, $this->env->isAutoReload() ? Cache\FilesystemCache::FORCE_BYTECODE_INVALIDATION : 0),
                    default => new Cache\NullCache(),
                };
            }

            return $this->cache;
        }

        public function removeCache(string $name, string $class): void
        {
            $this->removed[$name] = true;
            $cache = $this->getCache();
            if (!$cache instanceof Cache\RemovableCacheInterface) {
                throw new \LogicException(sprintf('The "%s" cache class does not support removing template cache as it does not implement the "RemovableCacheInterface" interface.', $cache::class));
            }
            $cache->remove($name, $class);
        }

        public function loadTemplate(string $class, string $name, ?int $index = null): Template
        {
            $main = $class;
            $class .= null === $index ? '' : '___'.$index;
            if (isset($this->loaded[$class])) {
                return $this->loaded[$class];
            }
            if (!class_exists($class, false)) {
                $this->define($class, $main, $name, $index);
            }

            return $this->loaded[$class] = new $class($this->env);
        }

        private function define(string $class, string $main, string $name, ?int $index): void
        {
            $cache = $this->getCache();
            $key = $cache->generateKey($name, $main);
            if (!$this->env->isAutoReload() || $this->env->isTemplateFresh($name, $cache->getTimestamp($key))) {
                $cache->load($key);
            }
            if (class_exists($class, false)) {
                return;
            }
            $source = $this->env->getLoader()->getSourceContext($name);
            $content = $this->env->compileSource($source);
            if (!isset($this->removed[$name])) {
                $cache->write($key, $content);
                $cache->load($key);
            }
            if (!class_exists($main, false)) {
                // There is no cache, or it was cleared in the meantime.
                eval('?>'.$content);
            }
            if (!class_exists($class, false)) {
                throw new RuntimeError(sprintf('Failed to load Twig template "%s", index "%s": cache might be corrupted.', $name, $index), -1, $source);
            }
        }

        public function load(string $name): Template
        {
            return $this->env->loadTemplate($this->env->getTemplateClass($name), $name);
        }

        public function fromString(string $name, string $code): Template
        {
            $current = $this->env->getLoader();
            $this->env->setLoader(new ChainLoader([new ArrayLoader([$name => $code]), $current]));
            try {
                return $this->load($name);
            } finally {
                $this->env->setLoader($current);
            }
        }

        // What `TemplateWrapper` does with such a template.

        public static function stream(Template $template, array $context): iterable
        {
            yield from $template->yield($context);
        }

        public static function streamBlock(Template $template, array $context, string $name): iterable
        {
            yield from $template->yieldBlock($name, $context);
        }

        public static function displayBlock(Template $template, array $context, string $name): void
        {
            foreach ($template->yieldBlock($name, $context) as $data) {
                echo $data;
            }
        }
    }
}
