<?php

declare(strict_types=1);

namespace Shopware\PHPExtension\Tests\Twig;

use PHPUnit\Framework\TestCase;
use Shopware\PHPExtension\Twig\Environment;
use Shopware\PHPExtension\Twig\Error\RuntimeError;
use Shopware\PHPExtension\Twig\Error\SyntaxError;
use Shopware\PHPExtension\Twig\Extension\AbstractExtension;
use Shopware\PHPExtension\Twig\Extension\DebugExtension;
use Shopware\PHPExtension\Twig\Loader\ArrayLoader;
use Shopware\PHPExtension\Twig\Loader\FilesystemLoader;
use Shopware\PHPExtension\Twig\Source;
use Shopware\PHPExtension\Twig\TwigFilter;
use Shopware\PHPExtension\Twig\TwigFunction;

/** Classes of the extension behave like classes that are written in PHP. */
final class NativeClassTest extends TestCase
{
    public function testSubclassUsesProtectedMembers(): void
    {
        $loader = new class(__DIR__) extends FilesystemLoader {
            /** @var list<string> */
            public array $asked = [];

            /** @return array<string, list<string>> */
            public function paths(): array
            {
                return $this->paths;
            }

            protected function findTemplate(string $name, bool $throw = true): ?string
            {
                $this->asked[] = $name;

                return parent::findTemplate($name, $throw);
            }
        };

        self::assertTrue($loader->exists('Support.php'));
        self::assertFalse($loader->exists('missing'));
        self::assertSame(['Support.php', 'missing'], $loader->asked);
        self::assertSame(['__main__' => [__DIR__]], $loader->paths());
    }

    public function testSubclassWithoutParentConstructor(): void
    {
        $loader = new class extends FilesystemLoader {
            public function __construct()
            {
            }
        };

        self::assertSame([], $loader->getNamespaces());
        self::assertFalse($loader->exists('any'));
    }

    public function testCloneIsIndependent(): void
    {
        $loader = new FilesystemLoader(__DIR__);
        $clone = clone $loader;
        $clone->addPath(__DIR__, 'other');

        self::assertSame(['__main__'], $loader->getNamespaces());
        self::assertSame(['__main__', 'other'], $clone->getNamespaces());
    }

    public function testNamedAndDefaultArguments(): void
    {
        $filter = new TwigFilter(name: 'f', options: ['is_variadic' => true]);

        self::assertNull($filter->getCallable());
        self::assertTrue($filter->isVariadic());
    }

    public function testArgumentsAreChecked(): void
    {
        try {
            /* @phpstan-ignore argument.type */
            new TwigFilter(5);
            self::fail('A name has to be a string');
        } catch (\TypeError $error) {
            self::assertStringContainsString('TwigFilter::__construct(): Argument #1 ($name) must be of type string, int given, called in '.__FILE__, $error->getMessage());
        }

        $this->expectException(\ArgumentCountError::class);
        $this->expectExceptionMessage('Too few arguments to function '.TwigFunction::class.'::__construct(), 0 passed in '.__FILE__);
        /* @phpstan-ignore arguments.count */
        new TwigFunction();
    }

    public function testErrorKnowsItsPlace(): void
    {
        $previous = new \LogicException('first');
        $error = new RuntimeError('Broken.', 3, new Source('', 'page', '/page.twig'), $previous);

        self::assertSame('Broken in "page" at line 3.', $error->getMessage());
        self::assertSame(['/page.twig', 3, $previous], [$error->getFile(), $error->getLine(), $error->getPrevious()]);

        $error->appendMessage(' More?');
        $error->setSourceContext(null);
        self::assertSame('Broken. More at line 3?', $error->getMessage());
    }

    public function testSuggestionsUseTheMethodOfASubclass(): void
    {
        $error = new class('Unknown "uper".') extends SyntaxError {
            public function appendMessage($rawMessage): void
            {
                parent::appendMessage(strtoupper($rawMessage));
            }
        };
        $error->addSuggestions('uper', ['lower', 'upper']);

        self::assertSame('Unknown "uper". DID YOU MEAN "UPPER"?', $error->getMessage());
    }

    public function testVariadicMethodTakesNamedArguments(): void
    {
        $twig = new Environment(new ArrayLoader(), ['debug' => true]);

        self::assertSame(DebugExtension::dump($twig, ['a' => 1]), DebugExtension::dump($twig, [], ['a' => 1]));
        self::assertSame(DebugExtension::dump($twig, [], 1), DebugExtension::dump($twig, [], value: 1));
    }

    /** Like Twig with a warm cache, a known template does not ask the extensions for what they contain. */
    public function testExtensionsAreAskedOnlyOnce(): void
    {
        $extension = new class extends AbstractExtension {
            public int $asked = 0;

            public function getFilters(): array
            {
                ++$this->asked;

                return [new TwigFilter('mark', 'strrev')];
            }
        };
        $render = static function () use ($extension): string {
            $twig = new Environment(new ArrayLoader(['asked-once' => '{{ "ab"|mark }}']));
            $twig->addExtension($extension);

            return $twig->render('asked-once');
        };

        self::assertSame('ba', $render());
        $asked = $extension->asked;
        self::assertSame('ba', $render());
        self::assertSame($asked, $extension->asked);
    }
}
