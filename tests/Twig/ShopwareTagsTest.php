<?php

declare(strict_types=1);

namespace Shopware\PHPExtension\Tests\Twig;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Shopware\PHPExtension\Twig\Environment;
use Shopware\PHPExtension\Twig\Error\LoaderError;
use Shopware\PHPExtension\Twig\Error\RuntimeError;
use Shopware\PHPExtension\Twig\Error\SyntaxError;
use Shopware\PHPExtension\Twig\Loader\ArrayLoader;
use Shopware\PHPExtension\Twig\Sandbox\SecurityError;
use Shopware\PHPExtension\Twig\Sandbox\SecurityPolicy;
use Shopware\PHPExtension\Twig\TwigFilter;

final class ShopwareTagsTest extends TestCase
{
    private const TEMPLATES = [
        '@Storefront/macros.twig' => '{% macro hi(name) %}Hi {{ name }}{% endmacro %}',
        '@Theme/macros.twig' => '{% macro hi(name) %}Hello {{ name }}{% endmacro %}',
        '@Storefront/blocks.twig' => '{% block one %}store{% endblock %}',
        '@Theme/blocks.twig' => '{% block one %}theme{% endblock %}',
        '@Storefront/box.twig' => 'store[{% block body %}{{ text }}{% endblock %}]',
        '@Theme/box.twig' => 'theme[{% block body %}{{ text }}{% endblock %}]',
    ];

    #[DataProvider('templates')]
    public function testOutput(string $template, string $expected): void
    {
        $this->assertSame($expected, $this->render($template));
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function templates(): iterable
    {
        yield 'foreach' => ['{% foreach list as item %}{{ loop.index0 }}{{ item }}{% endforeach %}', '01122334'];
        yield 'foreach with key' => ['{% foreach map as key => item %}{{ key }}{{ item }}{% endforeach %}', 'x1y2'];
        yield 'foreach else' => ['{% foreach [] as item %}x{% else %}none{% endforeach %}', 'none'];
        yield 'break' => ['{% for i in list %}{% if i == 3 %}{% break %}{% endif %}{{ i }}{% endfor %}|', '12|'];
        yield 'break 2' => ['{% for i in list %}{% for j in list %}{{ j }}{% break 2 %}{% endfor %}x{% endfor %}|', '1|'];
        yield 'break in with' => ['{% set a = 1 %}{% for i in list %}{% with {a: 2} %}{{ a }}{% break %}{% endwith %}{% endfor %}{{ a }}', '21'];
        yield 'continue' => ['{% for i in list %}{% if i == 2 %}{% continue %}{% endif %}{{ i }}{{ loop.revindex }},{% endfor %}', '14,32,41,'];
        yield 'else is for empty loops' => ['{% for i in list %}{% continue %}{% else %}none{% endfor %}', ''];

        yield 'macro returns a value' => ['{% sw_macro_function add(a, b = 5) %}text{% return a + b %}{% end_sw_macro_function %}{{ _self.add(1) + 1 }}', '7'];
        yield 'macro returns an array' => ['{% macro f() %}{% return [1, 2] %}{% endmacro %}{{ _self.f()[1] }}', '2'];
        yield 'macro returns null' => ['{% macro f() %}x{% return null %}{% endmacro %}{{ _self.f() is null ? "yes" : "no" }}', 'yes'];
        yield 'macro returns what it printed' => ['{% macro f() %}<b>{% return %}x{% endmacro %}{{ _self.f() }}', '<b>'];
        yield 'macros nest' => ['{% macro f(n) %}{% return n < 2 ? 1 : n * _self.f(n - 1) %}{% endmacro %}{{ _self.f(5) }}', '120'];
        yield 'macro ignores a nested return' => ['{% macro g() %}{% return 5 %}{% endmacro %}{% macro f() %}a{% do _self.g() %}b{% endmacro %}{{ _self.f() }}', 'ab'];

        yield 'sw_import' => ['{% sw_import "@Storefront/macros.twig" as m %}{{ m.hi("Ada") }}', 'Hello Ada'];
        yield 'import' => ['{% import "@Storefront/macros.twig" as m %}{{ m.hi("Ada") }}', 'Hi Ada'];
        yield 'sw_from' => ['{% sw_from "@Storefront/macros.twig" import hi as greet %}{{ greet("Ada") }}', 'Hello Ada'];
        yield 'sw_use' => ['{% sw_use "@Storefront/blocks.twig" with one as uno %}{{ block("uno") }}', 'theme'];
        yield 'use' => ['{% use "@Storefront/blocks.twig" %}{{ block("one") }}', 'store'];
        yield 'sw_embed' => ['{% sw_embed "@Storefront/box.twig" with {text: "t"} %}{% block body %}({{ parent() }}){% endblock %}{% end_sw_embed %}', 'theme[(t)]'];
        yield 'sw_embed by variable' => ['{% set name = "@Storefront/box.twig" %}{% sw_embed name %}{% end_sw_embed %}', 'theme[]'];
        yield 'sw_embed ignore missing' => ['a{% sw_embed "@Storefront/no.twig" ignore missing %}{% end_sw_embed %}b', 'ab'];

        yield 'trans' => ['{% trans %} <b>%name%</b> 100%% {% endtrans %}', '<b>Ada</b> 100%|messages|'];
        yield 'trans with' => ['{% trans with {"%name%": "Eve"} from "app" into "fr" %}%name%{% endtrans %}', 'Eve|app|fr'];
        yield 'trans with variable' => ['{% trans with vars %}%name% %text%{% endtrans %}', 'Bob |messages|'];
        yield 'trans count' => ['{% trans count 3 %}%count% items{% endtrans %}', '3 items|messages|'];
        yield 'default domain' => ['{% trans_default_domain "app" %}{% trans %}a{% endtrans %} {{ "b"|trans }} {{ "c"|trans({}, "own") }}', 'a|app| b|app| c|own|'];
        yield 'default domain by variable' => ['{% trans_default_domain name|lower %}{% block b %}{{ "b"|trans }}{% endblock %}', 'b|ada|'];
        yield 'default domain of a block' => ['{% block b %}{% trans_default_domain "in" %}{{ "b"|trans }}{% endblock %} {{ "c"|trans }}', 'b|in| c||'];
    }

    #[DataProvider('errors')]
    public function testSyntaxError(string $template, string $message): void
    {
        $this->expectException(SyntaxError::class);
        $this->expectExceptionMessage($message);
        $this->render($template);
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function errors(): iterable
    {
        yield 'break outside of a loop' => ['{% break %}', "Break tag is only allowed in 'for' or 'foreach' loops"];
        yield 'too many loops' => ['{% for i in list %}{% break 2 %}{% endfor %}', 'the maximum number is 1'];
        yield 'continue with a number' => ['{% for i in list %}{% continue 2 %}{% endfor %}', 'Continue tag cannot be used with a number higher than 1'];
        yield 'expression in trans' => ['{% trans %}{{ name }}{% endtrans %}', 'A message inside a trans tag must be a simple text'];
    }

    public function testMissingTemplate(): void
    {
        $this->expectException(LoaderError::class);
        $this->render('{% sw_import "@Storefront/no.twig" as m %}');
    }

    public function testTemplateThatUsesItself(): void
    {
        $twig = $this->environment(['@Theme/blocks.twig' => '{% sw_use "@Storefront/blocks.twig" %}']);

        $this->expectException(RuntimeError::class);
        $twig->render('@Theme/blocks.twig');
    }

    public function testTransNeedsTheFilter(): void
    {
        $twig = new Environment(new ArrayLoader(['t' => '{% trans %}a{% endtrans %}']));

        $this->expectException(SyntaxError::class);
        $this->expectExceptionMessage('Unknown "trans" filter');
        $twig->render('t');
    }

    public function testFeatureCallRunsTheBodyWhenTheProgramDoes(): void
    {
        $flags = [];
        $twig = $this->environment([
            't' => '{% set a = 1 %}[{% sw_silent_feature_call "OLD" %}{{ name }}{% set a = 2 %}{% endsw_silent_feature_call %}]{{ a }}',
        ], ['silent_feature_call' => static function (string $flag, \Closure $body) use (&$flags): void {
            $flags[] = $flag;
            if (\count($flags) === 1) {
                $body();
            }
        }]);

        $this->assertSame('[Ada]2', $twig->render('t', ['name' => 'Ada']));
        $this->assertSame('[]1', $twig->render('t', ['name' => 'Ada']));
        $this->assertSame(['OLD', 'OLD'], $flags);
    }

    public function testFeatureCallKeepsTheFlowOfTheTemplate(): void
    {
        $call = static fn (string $body): string => '{% sw_silent_feature_call "OLD" %}' . $body . '{% endsw_silent_feature_call %}';
        $twig = $this->environment([
            'break' => '{% for i in [1, 2] %}{{ i }}' . $call('{% break %}') . '{% endfor %}|',
            'return' => '{% macro f() %}' . $call('{% return 5 %}') . 'x{% endmacro %}{{ _self.f() + 1 }}',
            'parent' => '{% extends "@Theme/box.twig" %}{% block body %}' . $call('({{ parent() }})') . '{% endblock %}',
            'nested' => $call('a' . $call('b') . 'c'),
        ], ['silent_feature_call' => static fn (string $flag, \Closure $body) => $body()]);

        $this->assertSame('1|', $twig->render('break'));
        $this->assertSame('6', $twig->render('return'));
        $this->assertSame('theme[(t)]', $twig->render('parent', ['text' => 't']));
        $this->assertSame('abc', $twig->render('nested'));
    }

    public function testFeatureCallPassesErrorsOn(): void
    {
        $isDone = false;
        $twig = $this->environment([
            't' => "\n{% sw_silent_feature_call 'OLD' %}{{ fail|map(x => x) }}{% endsw_silent_feature_call %}",
        ], ['silent_feature_call' => static function (string $flag, \Closure $body) use (&$isDone): void {
            try {
                $body();
            } finally {
                $isDone = true;
            }
        }]);

        try {
            $twig->render('t', ['fail' => 1]);
            $this->fail('No error');
        } catch (RuntimeError $error) {
            $this->assertSame(2, $error->getTemplateLine());
        }
        $this->assertTrue($isDone);
    }

    public function testFeatureCallBodyEndsWithItsTag(): void
    {
        $kept = null;
        $twig = $this->environment([
            't' => 'a{% sw_silent_feature_call "OLD" %}b{% endsw_silent_feature_call %}c',
        ], ['silent_feature_call' => static function (string $flag, \Closure $body) use (&$kept): void {
            $kept = $body;
        }]);
        $this->assertSame('ac', $twig->render('t'));

        $this->assertInstanceOf(\Closure::class, $kept);
        $this->expectExceptionMessage('can only run while the program handles the tag');
        $kept();
    }

    public function testFeatureCallNeedsTheOption(): void
    {
        $this->expectException(RuntimeError::class);
        $this->expectExceptionMessage('silent_feature_call');
        $this->render('{% sw_silent_feature_call "OLD" %}{% endsw_silent_feature_call %}');
    }

    public function testSandboxKnowsTheTags(): void
    {
        $policy = new SecurityPolicy(allowedTags: ['for', 'if']);
        $twig = $this->environment(['t' => '{% for i in [1] %}{% continue %}{% endfor %}'], ['sandbox' => $policy]);

        $this->expectException(SecurityError::class);
        $this->expectExceptionMessage('continue');
        $twig->render('t');
    }

    private function render(string $template): string
    {
        return $this->environment(['t' => $template])->render('t', [
            'list' => [1, 2, 3, 4],
            'map' => ['x' => 1, 'y' => 2],
            'name' => 'Ada',
            'vars' => ['%name%' => 'Bob'],
        ]);
    }

    /**
     * @param array<string, string> $templates
     * @param array<string, mixed> $options
     */
    private function environment(array $templates, array $options = []): Environment
    {
        $twig = new Environment(new ArrayLoader($templates + self::TEMPLATES), $options + [
            'template_hierarchy' => ['Storefront', 'Theme'],
        ]);
        $twig->addFilter(new TwigFilter('trans', static function (
            string $message,
            array $arguments = [],
            ?string $domain = null,
            ?string $locale = null,
            ?int $count = null,
        ): string {
            if ($count !== null) {
                $arguments['%count%'] = $count;
            }

            return strtr($message, array_map(strval(...), $arguments)) . "|$domain|$locale";
        }));

        return $twig;
    }
}
