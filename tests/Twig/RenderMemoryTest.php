<?php

declare(strict_types=1);

namespace Shopware\PHPExtension\Tests\Twig;

use PHPUnit\Framework\TestCase;
use Shopware\PHPExtension\Twig\Environment;
use Shopware\PHPExtension\Twig\Loader\ArrayLoader;
use Shopware\PHPExtension\Twig\TwigFunction;

final class RenderMemoryTest extends TestCase
{
    public function testTemplateCanRenderItselfThroughAFunction(): void
    {
        $twig = new Environment(new ArrayLoader([
            't' => '{% for i in 1..3 %}{% set s = "x" ~ i ~ n %}[{{ s }}{{ n > 0 ? again(n - 1)|raw : "" }}{{ s }}]{% endfor %}',
        ]));
        $twig->addFunction(new TwigFunction('again', static fn (int $n): string => $twig->render('t', ['n' => $n])));

        $expected = static function (int $n) use (&$expected): string {
            $out = '';
            foreach ([1, 2, 3] as $i) {
                $out .= "[x{$i}{$n}" . ($n > 0 ? $expected($n - 1) : '') . "x{$i}{$n}]";
            }

            return $out;
        };

        for ($i = 0; $i < 5; $i++) {
            self::assertSame($expected(3), $twig->render('t', ['n' => 3]));
        }
    }

    public function testRepeatedRendersDoNotGrowTheProcess(): void
    {
        if (!is_readable('/proc/self/status')) {
            self::markTestSkipped('needs /proc');
        }
        $rss = static function (): int {
            preg_match('/VmRSS:\s+(\d+)/', (string) file_get_contents('/proc/self/status'), $m);

            return (int) $m[1];
        };
        $rows = array_fill(0, 200, ['a' => 1, 'b' => ['c' => 2]]);
        $twig = new Environment(new ArrayLoader(['t' => '{{ rows|length }}']));
        for ($i = 0; $i < 50; $i++) {
            $twig->render('t', ['rows' => $rows]);
        }
        $before = $rss();
        for ($i = 0; $i < 1000; $i++) {
            $twig->render('t', ['rows' => $rows]);
        }
        // Leaking the nested context lists costs about 56 MB here.
        self::assertLessThan(8 * 1024, $rss() - $before);
    }

    public function testSortIsStableForLongLists(): void
    {
        $rows = [];
        for ($i = 0; $i < 100; $i++) {
            $rows[] = ['i' => $i, 'k' => ($i * 7) % 5];
        }
        $twig = new Environment(new ArrayLoader([
            't' => '{% for r in rows|sort((a, b) => a.k <=> b.k) %}{{ r.k }}:{{ r.i }} {% endfor %}',
        ]));
        usort($rows, static fn (array $a, array $b): int => $a['k'] <=> $b['k']);
        $expected = implode('', array_map(static fn (array $r): string => "{$r['k']}:{$r['i']} ", $rows));

        self::assertSame($expected, $twig->render('t', ['rows' => array_values(array_map(
            static fn (int $i): array => ['i' => $i, 'k' => ($i * 7) % 5],
            range(0, 99),
        ))]));
    }

    public function testConcatDoesNotChangeEarlierStrings(): void
    {
        $twig = new Environment(new ArrayLoader([
            't' => '{% set a = "x" ~ n %}{% set b = a ~ "y" %}{% set c = a ~ "zz" %}{% set d = b ~ b %}{{ a }} {{ b }} {{ c }} {{ d }}',
        ]));

        self::assertSame('x1 x1y x1zz x1yx1y', $twig->render('t', ['n' => 1]));
    }

    public function testAnEmptyLiteralContextIsNotShared(): void
    {
        // PHP keeps literal arrays immutable and does not count references to them.
        $twig = new Environment(new ArrayLoader([
            't' => '{% set foo = "outer" %}{% with {foo: "inner"} %}{{ foo }}{% endwith %} {{ foo }}',
        ]));

        self::assertSame('inner outer', $twig->render('t', []));
        self::assertSame('inner outer', $twig->render('t', []));
    }

    public function testRunawayRecursionIsAnError(): void
    {
        $twig = new Environment(new ArrayLoader(['t' => '{{ again() }}', 'ok' => 'fine']));
        $twig->addFunction(new TwigFunction('again', static fn (): string => $twig->render('t')));

        try {
            $twig->render('t');
            self::fail('Expected an error.');
        } catch (\Shopware\PHPExtension\Twig\Error\RuntimeError $e) {
            self::assertStringContainsString('nested', $e->getMessage());
        }
        self::assertSame('fine', $twig->render('ok'));
    }
}
