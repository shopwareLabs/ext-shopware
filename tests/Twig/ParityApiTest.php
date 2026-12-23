<?php

declare(strict_types=1);

namespace Shopware\PHPExtension\Tests\Twig;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Shopware\PHPExtension\Twig\DeprecatedCallableInfo;
use Shopware\PHPExtension\Twig\Environment;
use Shopware\PHPExtension\Twig\Error\RuntimeError;
use Shopware\PHPExtension\Twig\Extension\ProfilerExtension;
use Shopware\PHPExtension\Twig\Extension\SandboxExtension;
use Shopware\PHPExtension\Twig\Lexer;
use Shopware\PHPExtension\Twig\Loader\ArrayLoader;
use Shopware\PHPExtension\Twig\Markup;
use Shopware\PHPExtension\Twig\Node\Expression\ConstantExpression;
use Shopware\PHPExtension\Twig\Node\Node;
use Shopware\PHPExtension\Twig\Profiler\Dumper\TextDumper;
use Shopware\PHPExtension\Twig\Profiler\Profile;
use Shopware\PHPExtension\Twig\Sandbox\SecurityNotAllowedFilterError;
use Shopware\PHPExtension\Twig\Sandbox\SecurityPolicy;
use Shopware\PHPExtension\Twig\Sandbox\SourcePolicyInterface;
use Shopware\PHPExtension\Twig\Source;
use Shopware\PHPExtension\Twig\TwigFilter;
use Shopware\PHPExtension\Twig\TwigFunction;
use Shopware\PHPExtension\Twig\Util\DeprecationCollector;

/** What programs can do with an `Environment`. twig/twig gives the same results. */
final class ParityApiTest extends TestCase
{
    /** @param array<string, string> $templates */
    private static function twig(array $templates, array $options = []): Environment
    {
        return new Environment(new ArrayLoader($templates), $options);
    }

    public function testLexer(): void
    {
        $twig = self::twig(['t' => "<# no #>[[ v ]]{{ v }}<%_ if v _%>  \"[[ \"%{v}!\" ]]\"  <%_ endif %>\n."]);
        $twig->setLexer(new Lexer($twig, [
            'tag_block' => ['<%', '%>'],
            'tag_variable' => ['[[', ']]'],
            'tag_comment' => ['<#', '#>'],
            'whitespace_trim' => '_',
        ]));
        self::assertSame('1{{ v }}"%{v}!".', $twig->render('t', ['v' => 1]));
        self::assertSame('[[ 1 ]]', self::twig(['t' => '[[ {{ v }} ]]'])->render('t', ['v' => 1]));
    }

    public function testCharset(): void
    {
        $twig = self::twig(['t' => "{{ v|upper }}{{ v|length }}{{ '\xe9<'|slice(0, 1) }}"], ['charset' => 'iso-8859-1']);
        self::assertSame("\xc9\xc92\xe9", $twig->render('t', ['v' => "\xe9\xe9"]));
        self::assertSame('ISO-8859-1', $twig->getCharset());
    }

    public function testSafeCallback(): void
    {
        $twig = self::twig(['t' => '{{ mark("b") }}{{ mark(x) }}']);
        $twig->addFunction(new TwigFunction('mark', static fn (string $x): string => "<$x>", [
            'is_safe_callback' => static fn (Node $args): array => $args->getNode('0') instanceof ConstantExpression ? ['html'] : [],
        ]));
        self::assertSame('<b>&lt;b&gt;', $twig->render('t', ['x' => 'b']));
    }

    public function testStreamInParts(): void
    {
        $twig = self::twig(['t' => 'a{{ step() }}b{% block x %}c{{ step() }}{% endblock %}d']);
        $steps = 0;
        $twig->addFunction(new TwigFunction('step', static function () use (&$steps): string {
            return (string) ++$steps;
        }));
        $seen = [];
        foreach ($twig->load('t')->stream() as $part) {
            $seen[] = $part.$steps;
        }
        self::assertSame(['a0', '11', 'b1', 'c1', '22', 'd2'], $seen);
    }

    public function testDisplayPrintsBeforeAnError(): void
    {
        $twig = self::twig(['t' => 'before {{ fail() }}']);
        $twig->addFunction(new TwigFunction('fail', static fn () => throw new \LogicException('no')));
        ob_start();
        try {
            $twig->display('t');
            self::fail('No error');
        } catch (RuntimeError $e) {
            self::assertInstanceOf(\LogicException::class, $e->getPrevious());
        } finally {
            $text = ob_get_clean();
        }
        self::assertSame('before ', $text);
    }

    public function testFunctionsMayEcho(): void
    {
        $twig = self::twig(['t' => 'a{% set x %}b{{ say() }}{% endset %}c{{ say() }}{{ x }}']);
        $twig->addFunction(new TwigFunction('say', static function (): void {
            echo 'said';
        }));
        self::assertSame('acsaidbsaid', $twig->render('t'));
    }

    public function testSourcePolicy(): void
    {
        $policy = new class implements SourcePolicyInterface {
            public function enableSandbox(Source $source): bool
            {
                return str_starts_with($source->getName(), 'user/');
            }
        };
        $twig = self::twig(['t' => '{{ "a"|upper }}{{ include("user/x") }}', 'user/x' => '{{ "b"|upper }}']);
        $twig->addExtension(@new SandboxExtension(new SecurityPolicy([], ['escape']), false, $policy));
        $this->expectException(SecurityNotAllowedFilterError::class);
        $this->expectExceptionMessage('Filter "upper" is not allowed in "user/x" at line 1.');
        $twig->render('t');
    }

    public function testProfiler(): void
    {
        $twig = self::twig(['t' => '{% block a %}{{ include("i") }}{% endblock %}', 'i' => '']);
        $twig->addExtension(new ProfilerExtension($profile = new Profile()));
        $twig->render('t');
        $names = [];
        $walk = static function (Profile $profile, int $depth) use (&$walk, &$names): void {
            $names[] = $depth.$profile->getType().':'.$profile->getName();
            foreach ($profile as $child) {
                $walk($child, $depth + 1);
            }
        };
        $walk($profile, 0);
        self::assertSame(['0ROOT:main', '1template:t', '2block:a', '3template:i'], $names);
        self::assertStringContainsString('└ t::block(a)', (new TextDumper())->dump($profile));
    }

    public function testClone(): void
    {
        $twig = self::twig(['t' => '{{ g ?? "none" }}']);
        $copy = @clone $twig;
        $copy->addGlobal('g', 'set');
        self::assertSame('none', $twig->render('t'));
        self::assertSame('set', $copy->render('t'));
    }

    public function testReload(): void
    {
        $twig = self::twig([]);
        self::assertFalse($twig->isAutoReload());
        $twig->enableAutoReload();
        self::assertTrue($twig->isAutoReload());
        self::assertFalse($twig->getCache());
    }

    public function testDeprecationCollector(): void
    {
        $twig = self::twig([]);
        $twig->addFilter(new TwigFilter('old', 'strtoupper', [
            'deprecation_info' => new DeprecatedCallableInfo('acme/lib', '1.2', 'new'),
        ]));
        $found = (new DeprecationCollector($twig))->collect(new \ArrayIterator(['a' => '{{ x|old }}', 'b' => '{% if %}', 'c' => 'x']));
        self::assertSame(['Since acme/lib 1.2: Twig Filter "old" is deprecated; use "new" instead in a at line 1.'], $found);
    }

    public static function templates(): iterable
    {
        yield 'changed parent' => ['{% extends p %}{% block x %}{{ parent() }}{% set p = "B" %}{{ parent() }}{% endblock %}', '[axbx]'];
        yield 'blocks that are shown stay' => ['{% extends p %}{% block x %}{% set p = "B" %}{{ block("y") }}{{ block("z") }}{% endblock %}', '[aybz]'];
        yield 'block before the parent' => ['{% extends "A" %}{% set q %}{{ block("x") }}{% endset %}{% block x %}{{ q ?? "" }}{{ parent() }}{% endblock %}', '[axax]'];
        yield 'macro in extends' => ['{% import _self as m %}{% macro n(a) %}{{ a }}{% endmacro %}{% extends m.n(p) %}{% block x %}{{ parent() }}!{% endblock %}', '[ax!]'];
        yield 'text in a used template' => ['{% use "B" %}{{ block("x") }}', 'bx'];
        yield 'loop over a text' => ['{% for i in "ab" %}{% else %}{{ loop.length }}{% endfor %}', '0'];
        yield 'order after a loop' => ['{% for p in [1] %}{% endfor %}{{ _context|keys|join(",") }}', 'q2,p'];
        yield 'is not before a power' => ['{{ 1 is not empty ** 2 ? "yes" : "no" }}{{ (1 not in [1]) ** 0 ? "yes" : "no" }}', 'yesno'];
        yield 'two signs before a power' => ['{{ missing ?? - -2 ** 2 }} {{ - -2 ** 2 }}', '4 4'];
        yield 'nothing is defined after ?.' => ['{{ (missing?.x is defined) is null ? "null" : "bool" }}', 'null'];
        yield 'title of invalid UTF-8' => ['{{ "a\xffb"|title }}', 'A?b'];
        yield 'variables of a loop' => ['{% for i in [1] %}{{ _context|keys|join(",") }}{% endfor %}', 'p,q2,_parent,_seq,loop,i,_key'];
    }

    #[DataProvider('templates')]
    public function testTemplate(string $template, string $expected): void
    {
        $twig = self::twig([
            't' => $template,
            'A' => '[{% block x %}ax{% endblock %}{% if false %}{% block y %}ay{% endblock %}{% endif %}]',
            'B' => '({% block x %}bx{% endblock %}{% block z %}bz{% endblock %})',
        ]);
        self::assertSame($expected, $twig->render('t', ['p' => 'A', 'q2' => 1]));
    }

    /** Which of two equal values wins depends on the version of PHP. */
    public function testSmallestAndLargest(): void
    {
        $results = [];
        $twig = self::twig(['t' => '{% do keep(min(a, b), max(a, b)) %}']);
        $twig->addFunction(new TwigFunction('keep', static function (mixed ...$values) use (&$results): void {
            $results = $values;
        }));
        foreach ([[null, false], [1, 1.0], ['1', 1], [2, 1]] as [$a, $b]) {
            $twig->render('t', ['a' => $a, 'b' => $b]);
            self::assertSame([\min($a, $b), \max($a, $b)], $results);
        }
    }

    public function testMacrosOfABodyThatDidNotRun(): void
    {
        $twig = self::twig(['t' => "{% if false %}\n{% from _self import m %}{% endif %}{% macro m() %}{% endmacro %}\n\n{{ m() }}"]);
        $this->expectException(RuntimeError::class);
        $this->expectExceptionMessage('are not available because the body was not rendered; move the "import" or "from" tag inside the block or the macro that uses it in "t" at line 2.');
        $twig->render('t');
    }

    public function testDeprecationsAreSilent(): void
    {
        set_error_handler(null);
        ob_start();
        try {
            $result = self::twig(['t' => '{{ "\\d" }}'])->render('t');
        } finally {
            $text = ob_get_clean();
            restore_error_handler();
        }
        self::assertSame(['d', ''], [$result, $text]);
    }

    public function testMarkup(): void
    {
        $copy = clone new Markup("\xe9", 'ISO-8859-1');
        self::assertCount(1, $copy);
    }
}
