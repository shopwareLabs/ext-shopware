<?php

declare(strict_types=1);

namespace Shopware\PHPExtension\Tests\Twig;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Shopware\PHPExtension\Twig\Environment;
use Shopware\PHPExtension\Twig\Error\SyntaxError;
use Shopware\PHPExtension\Twig\Extension\AttributeExtension;
use Shopware\PHPExtension\Twig\Extension\DebugExtension;
use Shopware\PHPExtension\Twig\Extension\SandboxExtension;
use Shopware\PHPExtension\Twig\Extension\StringLoaderExtension;
use Shopware\PHPExtension\Twig\Loader\ArrayLoader;
use Shopware\PHPExtension\Twig\RuntimeLoader\FactoryRuntimeLoader;
use Shopware\PHPExtension\Twig\Sandbox\SecurityPolicy;
use Shopware\PHPExtension\Twig\TwigTest;

require_once __DIR__.'/Support.php';

/**
 * Renders the templates that Twig tests itself with.
 */
final class IntegrationTest extends TestCase
{
    private const FIXTURES = __DIR__.'/Fixtures';

    /**
     * @return iterable<string, array{string}>
     */
    public static function fixtures(): iterable
    {
        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(self::FIXTURES, \FilesystemIterator::SKIP_DOTS));
        foreach ($files as $file) {
            if ('test' === $file->getExtension()) {
                $name = substr($file->getPathname(), \strlen(self::FIXTURES) + 1);
                yield $name => [$name];
            }
        }
    }

    #[DataProvider('fixtures')]
    public function testFixture(string $file): void
    {
        [$head, $templates, $cases, $exception] = self::parse(file_get_contents(self::FIXTURES.'/'.$file));
        if (isset($head['CONDITION']) && !eval('return '.$head['CONDITION'].';')) {
            $this->markTestSkipped($head['CONDITION']);
        }

        foreach ($cases as $index => $case) {
            $deprecations = [];
            $previous = set_error_handler(static function (int $type, string $message, string $file, int $line) use (&$deprecations, &$previous): bool {
                if (\E_USER_DEPRECATED !== $type) {
                    return $previous ? (bool) $previous($type, $message, $file, $line) : false;
                }
                $deprecations[] = $message;

                return true;
            });
            try {
                // The spaces make each one another template.
                $sources = array_map(static fn (string $source): string => $source.str_repeat(' ', $index), $templates);
                $twig = self::environment($sources, isset($case['CONFIG']) ? eval($case['CONFIG'].';') : []);
                foreach (array_keys($sources) as $name) {
                    $twig->load($name);
                }
                $loading = \count($deprecations);
                $output = trim($twig->render('index.twig', eval(($case['DATA'] ?? 'return []').';')), "\n ");
            } catch (\Exception $e) {
                if (null === $exception) {
                    throw $e;
                }
                $this->assertStringMatchesFormat($exception, trim($e::class.': '.$e->getMessage()));

                continue;
            } finally {
                restore_error_handler();
            }

            $this->assertNull($exception, 'The template should have failed.');
            $this->assertSame(trim($case['EXPECT'], "\n "), $output);
            if (!isset($head['DEPRECATION'])) {
                // Like Twig, this expects a template to name those of its data.
                $deprecations = \array_slice($deprecations, 0, $loading);
            }
            $this->assertSame($head['DEPRECATION'] ?? '', implode("\n", $deprecations));
        }
    }

    /**
     * @return array{array<string, string>, array<string, string>, list<array<string, string>>, ?string}
     */
    private static function parse(string $test): array
    {
        preg_match_all('/^--(TEST|CONDITION|DEPRECATION|TEMPLATE|DATA|CONFIG|EXPECT|EXCEPTION)(?:\((.*?)\))?--(.*?)(?=^--(?:TEST|CONDITION|DEPRECATION|TEMPLATE|DATA|CONFIG|EXPECT|EXCEPTION)\b|\z)/ms', $test, $sections, \PREG_SET_ORDER);
        $head = $templates = $cases = [];
        $exception = null;
        foreach ($sections as [, $kind, $name, $text]) {
            match ($kind) {
                'TEMPLATE' => $templates[$name ?: 'index.twig'] = $text,
                'DATA' => $cases[] = ['DATA' => $text],
                'CONFIG', 'EXPECT' => $cases[array_key_last($cases)][$kind] = $text,
                'EXCEPTION' => $exception = trim($text),
                default => $head[$kind] = trim($text),
            };
        }

        // The last one ends before the line break.
        $last = array_key_last($templates);
        $templates[$last] = preg_replace('/\n\z/', '', $templates[$last]);

        return [$head, $templates, $cases ?: [[]], $exception];
    }

    /**
     * @param array<string, string> $templates
     * @param array<string, mixed>  $options
     */
    private static function environment(array $templates, array $options): Environment
    {
        $twig = new Environment(new ArrayLoader($templates), $options + ['strict_variables' => true]);
        $twig->addGlobal('global', 'global');
        $twig->addExtension(new DebugExtension());
        $twig->addExtension(new SandboxExtension(new SecurityPolicy([], [], [], [], ['dump']), false));
        $twig->addExtension(new StringLoaderExtension());
        $twig->addExtension(new TwigTestExtension());
        $twig->addExtension(new TwigTestExtensionWithAttributes('*'));
        $lazy = TwigTestLazyExtensionWithAttributes::class;
        $twig->addExtension(new AttributeExtension($lazy));
        $twig->addRuntimeLoader(new FactoryRuntimeLoader([$lazy => static fn () => new $lazy('+')]));

        $undefined = static fn (string $kind): \Closure => static function (string $name) use ($kind) {
            if (str_starts_with($name, 'throwing_undefined_')) {
                throw new SyntaxError("This $kind is undefined in the tests.");
            }

            // Must not get in the way of `divisible by` and `same as`.
            return 'test' === $kind && \in_array($name, ['divisible', 'same'], true) ? new TwigTest($name, static fn () => '') : false;
        };
        $twig->registerUndefinedFilterCallback($undefined('filter'));
        $twig->registerUndefinedFunctionCallback($undefined('function'));
        $twig->registerUndefinedTestCallback($undefined('test'));

        return $twig;
    }
}
