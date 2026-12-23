<?php

declare(strict_types=1);

namespace Shopware\PHPExtension\Tests\Twig;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Shopware\PHPExtension\Twig\Environment;
use Shopware\PHPExtension\Twig\Loader\ArrayLoader;
use Shopware\PHPExtension\Twig\TwigFilter;

/** The expected texts are those of twig/twig 3.32.1. */
final class EscapingTest extends TestCase
{
    /** @return iterable<string, array{string, string|false, string}> */
    public static function templates(): iterable
    {
        yield 'block in a tag' => ['{% autoescape "html" %}{% block a %}{{ v }}{% endblock %}{% endautoescape %}{{ v }}', false, '&lt;b&gt;<b>'];
        yield 'short block in a tag' => ['{% autoescape "html" %}{% block a v %}{% endautoescape %}', false, '&lt;b&gt;'];
        yield 'nested block in a tag' => ['{% autoescape "html" %}{% block a %}{% block b %}{{ v }}{% endblock %}{% endblock %}{% endautoescape %}', false, '&lt;b&gt;'];
        yield 'block in a tag without escaping' => ['{% autoescape false %}{% block a %}{{ v }}{% endblock %}{% endautoescape %}{% block b %}{{ v }}{% endblock %}', 'html', '<b>&lt;b&gt;'];
        yield 'macro in a tag' => ['{% autoescape "html" %}{% macro m(x) %}{{ x }}{% endmacro %}{% endautoescape %}{{ _self.m(v) }}', false, '&lt;b&gt;'];
        yield 'embed in a tag' => ['{% autoescape "html" %}{% embed "base" %}{% block a %}{{ v }}{% endblock %}{% endembed %}{% endautoescape %}', false, '[&lt;b&gt;]'];
        yield 'numbers in scripts' => ['{{ -1 }} {{ n }} {{ v }}', 'js', '-1 -1.5 \u003Cb\u003E'];
        yield 'numbers in styles' => ['{{ n }}', 'css', '-1.5'];
        yield 'pre_escape without escaping' => ['{{ v|nl2br }} {{ v|mark }}', false, '&lt;b&gt; *&lt;b&gt;*'];
    }

    #[DataProvider('templates')]
    public function testEscaping(string $template, string|false $autoescape, string $expected): void
    {
        $twig = new Environment(
            new ArrayLoader(['t' => $template, 'base' => '[{% block a %}{% endblock %}]']),
            ['autoescape' => $autoescape],
        );
        $twig->addFilter(new TwigFilter('mark', static fn (string $v): string => "*$v*", ['pre_escape' => 'html', 'is_safe' => ['html']]));

        self::assertSame($expected, $twig->render('t', ['v' => '<b>', 'n' => -1.5]));
    }

    public function testVariadicFilterNeedsAnArray(): void
    {
        $twig = new Environment(new ArrayLoader(['t' => '{{ "a"|old }}']));
        $twig->addFilter(new TwigFilter('old', 'strtoupper', ['is_variadic' => true]));
        $this->expectExceptionMessage('The last parameter of "strtoupper" for filter "old" must be an array with default value');
        $twig->render('t');
    }
}
