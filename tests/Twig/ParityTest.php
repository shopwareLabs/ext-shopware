<?php

declare(strict_types=1);

namespace Shopware\PHPExtension\Tests\Twig;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Shopware\PHPExtension\Twig\Environment;
use Shopware\PHPExtension\Twig\Error\Error;
use Shopware\PHPExtension\Twig\Error\RuntimeError;
use Shopware\PHPExtension\Twig\Error\SyntaxError;
use Shopware\PHPExtension\Twig\Extension\DebugExtension;
use Shopware\PHPExtension\Twig\Extension\SandboxExtension;
use Shopware\PHPExtension\Twig\Extension\StringLoaderExtension;
use Shopware\PHPExtension\Twig\Loader\ArrayLoader;
use Shopware\PHPExtension\Twig\Markup;
use Shopware\PHPExtension\Twig\Runtime\EscaperRuntime;
use Shopware\PHPExtension\Twig\Sandbox\Sandbox;
use Shopware\PHPExtension\Twig\Sandbox\SecurityNotAllowedFilterError;
use Shopware\PHPExtension\Twig\Sandbox\SecurityNotAllowedFunctionError;
use Shopware\PHPExtension\Twig\Sandbox\SecurityNotAllowedMethodError;
use Shopware\PHPExtension\Twig\Sandbox\SecurityPolicy;
use Shopware\PHPExtension\Twig\Sandbox\SecurityPolicyInterface;
use Shopware\PHPExtension\Twig\Source;
use Shopware\PHPExtension\Twig\TwigFunction;

/**
 * Details in which twig/twig gives the same result, but that its templates in
 * `Fixtures` do not cover.
 */
final class ParityTest extends TestCase
{
    private static function twig(string $template, array $options = []): Environment
    {
        return new Environment(new ArrayLoader(['t' => $template]), $options);
    }

    public static function values(): iterable
    {
        yield 'keys as text' => ['{{ {(no): 1, (half): 2, (true): 3}|keys|json_encode|raw }}', '["","0.5",1]'];
        yield 'destructuring gives the values' => ['{% do x = ([a, b] = [1]) %}{{ x|json_encode|raw }}', '[1,null]'];
        yield 'destructuring an object' => ['{% do [c, d] = ({v} = magic) %}{{ c }}{{ d }}', 'get'];
        yield 'magic property before magic call' => ['{{ magic.v }}', 'get'];
        yield 'magic call' => ['{{ magic.no }}', 'call'];
        yield 'closure' => ['{{ closure.__invoke("x") }}', '*x*'];
        yield 'invalid UTF-8' => ['{{ invalid|upper }}{{ invalid|slice(1) }}', \PHP_VERSION_ID < 80300 ? "A?B\u{FFFD}b" : 'A?B?b'];
        yield 'split returns a short value' => ['{{ 5|split("", 3)|json_encode|raw }}', '[5]'];
        yield 'no arrow' => ['{{ [0, 1, 2]|filter(null)|join(",") }}', '1,2'];
        yield 'a wrong callable that nothing calls' => ['{{ []|map(null)|length }}', '0'];
        yield 'one item needs no glue' => ['{{ [1]|join([], " and ") }}', '1'];
        yield 'sign before a power' => ['{{ -3 ** 2 }} {{ - -3 ** 2 }} {{ missing ?? -3 ** 2 }}', '-9 9 9'];
        yield 'right side that is not needed' => ['{{ 1 starts with failing.v ? "yes" : "no" }}', 'no'];
        yield 'loop in else' => ['{% for x in [] %}{% else %}{{ loop.index }}{{ loop.length }}{{ loop.revindex0 }}{% endfor %}', '10-1'];
        yield 'variables of else' => ['{% for x in [] %}{% else %}{% set y = 1 %}{{ y }}{% endfor %}{{ y is defined ? "defined" : "gone" }}', '1gone'];
        yield 'same keys' => ['{{ generator|sort|join(",") }}', '2'];
    }

    #[DataProvider('values')]
    public function testValue(string $template, string $expected): void
    {
        self::assertSame($expected, self::twig($template)->render('t', self::context()));
    }

    public static function failures(): iterable
    {
        foreach ([
            'upper' => 'mb_strtoupper(): Argument #1 ($string)',
            'trim' => 'trim(): Argument #1 ($string)',
            'striptags' => 'strip_tags(): Argument #1 ($string)',
            'title' => 'mb_convert_case(): Argument #1 ($string)',
            'split(",")' => 'explode(): Argument #2 ($string)',
        ] as $filter => $argument) {
            yield $filter => ["{{ []|$filter }}", $argument.' must be of type string, array given', \TypeError::class];
        }
        yield 'slice' => ['{{ "abc"|slice("x") }}', 'must be of type int, string given', \TypeError::class];
        yield 'spread' => ['{{ [...one]|length }}', 'Only arrays and Traversables can be unpacked', \Error::class];
        yield 'spread after a name' => ['{{ max(...{a: 1, 5: 2}) }}', 'Cannot use positional argument after named argument', \Error::class];
        yield 'callable' => ['{{ [1]|map("nope")|length }}', 'Call to undefined function nope()', \Error::class];
        yield 'bytes that are no text' => ['{{ constant(invalid) }}', "Constant \"a\xffb\" is undefined"];
        yield 'operands in the order of PHP' => ['{{ 2 * [one] }}', 'Unsupported operand types: array * int', \TypeError::class];
        yield 'length that is no number' => ['{{ "abc"|slice(0, "x") }}', 'mb_substr(): Argument #3 ($length) must be of type ?int, string given', \TypeError::class];
        yield 'constant' => ['{{ constant([]) }}', 'defined(): Argument #1 ($constant_name) must be of type string, array given', \TypeError::class];
        yield 'one name in a list' => ['{% include ["missing"] %}', 'Template "missing" is not defined'];
        yield 'block of a missing template' => ['{{ block("b", "missing") is defined }}', 'Template "missing" is not defined'];
        yield 'names in a call' => ['{{ max(...generator) }}', 'Named parameter $k overwrites previous argument', \Error::class];
        yield 'isset that fails' => ['{{ failing.v is defined }}', 'isset!', \RuntimeException::class];
    }

    public static function deprecations(): iterable
    {
        yield 'not' => ['{{ one % not no }}', 'not'];
        yield '??' => ['{{ one ?? 1 + 2 }}', '??'];
        yield '~' => ['{{ one + 1 ~ 2 }}', '~'];
        yield '|' => ['{{ -one|abs }}', '|'];
        yield 'parentheses' => ['{{ (one ?? 1) + (one ~ 2) }}{{ -(one|abs) }}', null];
        yield 'logical operators' => ['{{ one ?? 1 or not one ?? 1 }}', null];
        yield 'a number with a sign' => ['{{ (-1)|abs }}{{ one * -1 }}', null];
    }

    #[DataProvider('deprecations')]
    public function testPrecedenceDeprecation(string $template, ?string $operator): void
    {
        $messages = [];
        set_error_handler(static function (int $type, string $message) use (&$messages): bool {
            $messages[] = $message;

            return true;
        }, \E_USER_DEPRECATED);
        try {
            self::twig($template)->load('t');
        } finally {
            restore_error_handler();
        }
        self::assertCount(null === $operator ? 0 : 1, $messages);
        if (null !== $operator) {
            self::assertStringContainsString("As the \"$operator\" ", $messages[0]);
        }
    }

    public static function syntaxErrors(): iterable
    {
        yield 'default of a calculation' => ['{{ -1 ?? 1 }}', 'The "defined" test only works with simple variables'];
        yield 'default of a filter' => ['{{ a|upper ?? 1 }}', 'The "defined" test only works with simple variables'];
        yield 'pattern' => ['{{ a matches null }}', 'Passing null to parameter #1 ($pattern) of type string is deprecated'];
        yield 'assignment to a test' => ['{% do a is odd = 1 %}', 'Expression\Test\OddTest", only variables can be assigned'];
    }

    #[DataProvider('syntaxErrors')]
    public function testSyntaxError(string $template, string $message): void
    {
        $this->expectException(SyntaxError::class);
        $this->expectExceptionMessage($message);
        self::twig($template)->load('t');
    }

    public function testRenamedBlockReplacesTheOther(): void
    {
        $twig = new Environment(new ArrayLoader([
            't' => '{% use "blocks" with a as b %}{{ block("b") }}{{ block("a") is defined ? 1 : 0 }}',
            'blocks' => '{% block a %}A{% endblock %}{% block b %}B{% endblock %}',
        ]));
        self::assertSame('A0', $twig->render('t'));
    }

    #[DataProvider('failures')]
    public function testFailure(string $template, string $message, ?string $previous = null): void
    {
        try {
            self::twig($template)->render('t', self::context());
            self::fail('The template should fail.');
        } catch (Error $e) {
            self::assertStringContainsString($message, $e->getMessage());
            null === $previous ? self::assertNull($e->getPrevious()) : self::assertInstanceOf($previous, $e->getPrevious());
        }
    }

    public function testKeysDoesNotAskForTheValues(): void
    {
        $iterator = new class([1, 2]) extends \ArrayIterator {
            public function current(): mixed
            {
                throw new \LogicException('The value is not needed.');
            }
        };
        self::assertSame('0,1', self::twig('{{ a|keys|join(",") }}')->render('t', ['a' => $iterator]));
    }

    public function testCustomEscaper(): void
    {
        $twig = self::twig('{{ a|e("csv") }} {{ safe }}');
        $runtime = $twig->getRuntime(EscaperRuntime::class);
        $runtime->setEscaper('csv', static fn (string $text): string => '"'.$text.'"');
        $runtime->addSafeClass(SafeText::class, ['html']);
        self::assertSame('&quot;a&quot; <b>', $twig->render('t', ['a' => 'a', 'safe' => new SafeText()]));
    }

    public function testDumpNeedsDebug(): void
    {
        $twig = self::twig('{{ dump(a) }}', ['debug' => true]);
        $twig->addExtension(new DebugExtension());
        self::assertStringContainsString('int(5)', $twig->render('t', ['a' => 5]));
        $twig = self::twig('{{ dump(a) }}');
        $twig->addExtension(new DebugExtension());
        self::assertSame('', $twig->render('t', ['a' => 5]));
    }

    public function testTemplateFromString(): void
    {
        $twig = self::twig('{{ include(template_from_string("Hi {{ name }}")) }}');
        $twig->addExtension(new StringLoaderExtension());
        self::assertSame('Hi Ada', $twig->render('t', ['name' => 'Ada']));
    }

    public function testTemplateOfAnotherEnvironmentIsRefused(): void
    {
        $other = self::twig('x')->load('t');
        $this->expectException(RuntimeError::class);
        self::twig('{{ include(other) }}')->render('t', ['other' => $other]);
    }

    public function testStreamStartsWhenItIsRead(): void
    {
        $calls = 0;
        $twig = self::twig('a{{ f() }}');
        $twig->addFunction(new TwigFunction('f', static function () use (&$calls): string {
            ++$calls;

            return 'b';
        }));
        $stream = $twig->load('t')->stream();
        self::assertSame(0, $calls);
        self::assertSame('ab', implode('', iterator_to_array($stream, false)));
        self::assertSame(1, $calls);
    }

    public function testSourceCanBeSerialized(): void
    {
        $source = unserialize(serialize(new Source('code', 'name', 'path')));
        self::assertSame(['code', 'name', 'path'], [$source->getCode(), $source->getName(), $source->getPath()]);
    }

    public function testSandboxRendersOnlyWhatThePolicyAllows(): void
    {
        $twig = new Environment(new ArrayLoader(['ok' => '{{ a|upper }}', 'no' => '{{ a|lower }}']));
        $policy = new SecurityPolicy([], ['upper', 'escape']);
        $policy->setStrict(true);
        $sandbox = new Sandbox($twig, $policy);
        self::assertSame('A', $sandbox->render('ok', ['a' => 'a']));
        $this->expectException(SecurityNotAllowedFilterError::class);
        $sandbox->render('no', ['a' => 'a']);
    }

    public function testPolicyWrittenInPhp(): void
    {
        $policy = new class implements SecurityPolicyInterface {
            public function checkSecurity($tags, $filters, $functions, array $tests = []): void
            {
                if (\in_array('max', $functions, true)) {
                    throw new SecurityNotAllowedFunctionError('No max.', 'max');
                }
            }

            public function checkMethodAllowed($obj, $method): void
            {
                throw new SecurityNotAllowedMethodError('No methods.', $obj::class, $method);
            }

            public function checkPropertyAllowed($obj, $property): void
            {
            }
        };
        $twig = new Environment(new ArrayLoader(['a' => '{{ min(1, 2) }}', 'b' => '{{ max(1, 2) }}', 'c' => '{{ o.format("Y") }}']));
        $twig->addExtension(new SandboxExtension($policy, true));
        self::assertSame('1', $twig->render('a'));
        foreach (['b' => SecurityNotAllowedFunctionError::class, 'c' => SecurityNotAllowedMethodError::class] as $name => $class) {
            try {
                $twig->render($name, ['o' => new \DateTimeImmutable()]);
                self::fail("The template \"$name\" should fail.");
            } catch (\Exception $e) {
                self::assertInstanceOf($class, $e);
            }
        }
    }

    private static function context(): array
    {
        return [
            'one' => 1,
            'no' => false,
            'half' => 0.5,
            'invalid' => "a\xffb",
            'closure' => static fn (string $x): string => "*$x*",
            'generator' => (static function () {
                yield 'k' => 1;
                yield 'k' => 2;
            })(),
            'magic' => new class {
                public function __isset(string $name): bool
                {
                    return 'v' === $name;
                }

                public function __get(string $name): string
                {
                    return 'get';
                }

                public function __call(string $name, array $arguments): string
                {
                    return 'call';
                }
            },
            'failing' => new class {
                public function __isset(string $name): bool
                {
                    throw new \RuntimeException('isset!');
                }
            },
        ];
    }
}

final class SafeText
{
    public function __toString(): string
    {
        return '<b>';
    }
}
