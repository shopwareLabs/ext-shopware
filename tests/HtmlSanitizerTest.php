<?php

declare(strict_types=1);

namespace Shopware\PHPExtension\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Shopware\PHPExtension\HtmlSanitizer\HtmlSanitizer;

class HtmlSanitizerTest extends TestCase
{
    /**
     * @return iterable<array{string, string}>
     */
    public static function defaultsProvider(): iterable
    {
        yield 'empty' => ['', ''];
        yield 'text' => ['a < b & c', 'a &lt; b &amp; c'];
        yield 'attributes' => ['<p class=x onclick=y title=z>x', '<p title="z">x</p>'];
        yield 'scripts, styles and comments' => ['<script>x</script><style>x</style><!-- x -->y', 'y'];
        yield 'svg' => ['<svg><script>x</script></svg>', ''];
        yield 'iframe and form' => ['<iframe src=x></iframe><form><input></form>y', 'y'];
        yield 'target' => [
            '<a href="/x" target=_blank rel=ugc>y</a>',
            '<a href="/x" target="_blank" rel="ugc noreferrer noopener">y</a>',
        ];
        yield 'rel is not duplicated' => [
            '<a target=_blank rel="noopener ugc">y</a>',
            '<a target="_blank" rel="ugc noreferrer noopener">y</a>',
        ];
        yield 'named target' => ['<a href="/x" target=frame>y</a>', '<a href="/x">y</a>'];
        yield 'abbr is not a link' => ['<abbr title=x>y</abbr>', '<abbr title="x">y</abbr>'];
        yield 'special characters in attributes' => [
            '<a href="/?a=1&b=2" title="<a rel=&quot;x&quot;>">y</a><a href="/z">z</a>',
            '<a href="/?a=1&amp;b=2" title="&lt;a rel=&quot;x&quot;&gt;">y</a><a href="/z">z</a>',
        ];
        yield 'image' => ['<img src=x onerror=y>', '<img src="x">'];
        yield 'data image' => ['<img src=data:x>', '<img>'];
        yield 'nul byte' => ["\0<b>x", '<b>x</b>'];
        yield 'invalid utf-8' => ["a\xffb", "a\u{fffd}b"];
    }

    #[DataProvider('defaultsProvider')]
    public function testDefaults(string $html, string $expected): void
    {
        $this->assertSame($expected, (new HtmlSanitizer())->sanitize($html));
    }

    /**
     * @return iterable<array{string}>
     */
    public static function dangerousUrlProvider(): iterable
    {
        foreach ([
            'javascript:x',
            'java&#10;script:x',
            '&#1;javascript:x',
            ' javascript:x',
            'JavaScript:x',
            'javascript&colon;x',
            'data:text/html,x',
            'vbscript:x',
            'blob:x',
        ] as $url) {
            yield $url => [$url];
        }
    }

    #[DataProvider('dangerousUrlProvider')]
    public function testDangerousUrlsAreRemoved(string $url): void
    {
        $sanitizer = new HtmlSanitizer();

        $this->assertSame('<a>x</a>', $sanitizer->sanitize("<a href=\"$url\">x</a>"));
        $this->assertSame('<a>x</a>', $sanitizer->sanitize("<a href='$url'>x</a>"));
    }

    /**
     * @return iterable<array{string, string}>
     */
    public static function ownRulesProvider(): iterable
    {
        yield 'attributes' => [
            '<b class=x data-x=1 data-y=2 aria-x=3 role=x>x</b><i>y</i>',
            '<b class="x" data-x="1">x</b>y',
        ];
        yield 'rel replaces the own one' => [
            '<a href=https://x.y rel=me>x</a>',
            '<a href="https://x.y" rel="nofollow ugc">x</a>',
        ];
        yield 'relative and other schemes' => [
            '<b><a href=/x>x</a><a href=//x>x</a><a href=http://x>x</a></b>',
            '<b><a>x</a><a>x</a><a>x</a></b>',
        ];
        yield 'styles' => ['<b style="color:red;position:fixed">x</b>', '<b style="color:red">x</b>'];
        yield 'ids are unique' => [
            '<b id=x>x</b><b id=x>y</b><b id="a b">z</b>',
            '<b id="x">x</b><b>y</b><b>z</b>',
        ];
        yield 'urls of other attributes' => [
            '<video src=https://x.y poster=javascript:x></video>',
            '<video src="https://x.y"></video>',
        ];
    }

    #[DataProvider('ownRulesProvider')]
    public function testOwnRules(string $html, string $expected): void
    {
        $sanitizer = new HtmlSanitizer(
            tags: ['a', 'b', 'video'],
            attributes: [
                '*' => ['class', 'data-x', 'id', 'style'],
                'a' => ['href', 'rel'],
                'video' => ['src', 'poster'],
            ],
            schemes: ['https'],
            styles: ['color'],
            relative: false,
            rel: 'nofollow ugc',
        );

        $this->assertSame($expected, $sanitizer->sanitize($html));
        // Nothing is kept from the previous call
        $this->assertSame($expected, $sanitizer->sanitize($html));
    }

    public function testOnlyText(): void
    {
        $this->assertSame('a b &lt; c', (new HtmlSanitizer(tags: []))->sanitize('<p>a <b>b</b> < c<script>x</script>'));
    }

    public function testEmptyListsAllowNothing(): void
    {
        $sanitizer = new HtmlSanitizer(attributes: [], schemes: []);
        $this->assertSame('<a>x</a>', $sanitizer->sanitize('<a href="/x" title="y">x</a>'));

        $sanitizer = new HtmlSanitizer(schemes: []);
        $this->assertSame('<a href="/x">x</a><a>y</a>', $sanitizer->sanitize('<a href="/x">x</a><a href="https://y">y</a>'));
    }

    /**
     * @return iterable<array{array<string, mixed>, string}>
     */
    public static function invalidRulesProvider(): iterable
    {
        foreach (['script', 'style', 'svg', 'math', 'iframe', 'object', 'form', 'base', 'template', 'noscript', 'A', ''] as $tag) {
            yield "tag $tag" => [['tags' => [$tag]], "The tag \"$tag\" cannot be allowed"];
        }
        foreach (['onclick', 'srcdoc', 'action', 'formaction', 'src', 'href', 'srcset', 'data-', 'data-"', 'DATA-X', 'xlink:href'] as $name) {
            yield "attribute $name" => [['attributes' => ['b' => [$name]]], "The attribute \"$name\" cannot be allowed for \"b\""];
        }
        yield 'attribute for all tags' => [['attributes' => ['*' => ['onclick']]], 'The attribute "onclick" cannot be allowed for "*"'];
        foreach (['javascript', 'data', 'vbscript', 'blob', 'file', 'HTTP'] as $scheme) {
            yield "scheme $scheme" => [['schemes' => [$scheme]], "The scheme \"$scheme\" cannot be allowed"];
        }
        yield 'attribute of other tag' => [['tags' => ['b'], 'attributes' => ['a' => ['href']]], 'The tag "a" has attributes but is not allowed'];
        yield 'style' => [['styles' => ['position']], 'The style "position" cannot be allowed'];
        yield 'style attribute' => [['attributes' => ['*' => ['style']]], 'The attribute "style" needs a list of allowed styles'];
        yield 'rel' => [['rel' => 'x" y'], '"x" y" is not a list of link relations'];
        yield 'length' => [['length' => -1], 'The length must not be negative'];
    }

    /**
     * @param array<string, mixed> $rules
     */
    #[DataProvider('invalidRulesProvider')]
    public function testInvalidRules(array $rules, string $message): void
    {
        $this->expectException(\ValueError::class);
        $this->expectExceptionMessageIs($message);

        new HtmlSanitizer(...$rules);
    }

    /**
     * @return iterable<array{array<string, mixed>}>
     */
    public static function invalidTypesProvider(): iterable
    {
        yield 'tags' => [['tags' => [1]]];
        yield 'attributes without a tag' => [['attributes' => ['href']]];
    }

    /**
     * @param array<string, mixed> $rules
     */
    #[DataProvider('invalidTypesProvider')]
    public function testInvalidTypes(array $rules): void
    {
        $this->expectException(\TypeError::class);

        new HtmlSanitizer(...$rules);
    }

    /**
     * @return iterable<array{string, string}>
     */
    public static function limitsProvider(): iterable
    {
        yield 'length' => [str_repeat('x', 1_000_001), 'The HTML is longer than 1000000 bytes'];
        yield 'depth' => [str_repeat('<div>', 1000), 'The HTML has more than 256 elements inside of each other'];
        yield 'depth of tables' => [str_repeat('<table><td>', 300), 'The HTML has more than 256 elements inside of each other'];
    }

    #[DataProvider('limitsProvider')]
    public function testLimits(string $html, string $message): void
    {
        $this->expectException(\LengthException::class);
        $this->expectExceptionMessage($message);

        (new HtmlSanitizer())->sanitize($html);
    }

    public function testLongButFlatHtml(): void
    {
        $sanitizer = new HtmlSanitizer(length: 20_000);
        $html = str_repeat('<div>x</div>', 1000);

        $this->assertSame($html, $sanitizer->sanitize($html));
        $this->assertSame(str_repeat('<p>x</p>', 1000), $sanitizer->sanitize(str_repeat('<p>x', 1000)));
    }
}
