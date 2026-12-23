<?php

declare(strict_types=1);

namespace Shopware\PHPExtension\Tests\Twig;

require_once __DIR__.'/Support.php';

use ArrayIterator;
use PHPUnit\Framework\TestCase;
use Traversable;
use Shopware\PHPExtension\Twig\Environment;
use Shopware\PHPExtension\Twig\Loader\ArrayLoader;

final class LanguageTest extends TestCase
{
    public function testTitleKnowsWords(): void
    {
        $title = static fn (string $text): string => (new Environment(new ArrayLoader(['t' => '{{ s|title }}']), ['autoescape' => false]))->render('t', ['s' => $text]);

        self::assertSame("Hello-World O'brien A.b", $title("hello-world O'BRIEN a.b"));
        self::assertSame('A_B 123Abc', $title('a_b 123abc'));
        self::assertSame('Final Ss Ας ǅ', $title('ﬁnal ß ΑΣ ǆ'));
    }

    public function testEnumIsDefined(): void
    {
        $twig = new Environment(new ArrayLoader(['t' => "{{ enum(name) is defined ? 'Y' : 'N' }}", 'no' => "{{ enum('Nope') is defined }}"]));
        self::assertSame('Y', $twig->render('t', ['name' => Answer::class]));
        $this->expectExceptionMessage('The first argument of the "enum" function must be the name of an enum, "Nope" given in "no" at line 1.');
        $twig->render('no');
    }

    public function testTheArgumentOfDefaultIsAlwaysNeeded(): void
    {
        $twig = new Environment(new ArrayLoader(['t' => "{{ 'x'|default(missing) }}"]), ['strict_variables' => true]);
        $this->expectException(\Shopware\PHPExtension\Twig\Error\RuntimeError::class);
        $twig->render('t');
    }

    public function testSpacelessAndNestedMacroAreDeprecated(): void
    {
        $hits = [];
        set_error_handler(static function (int $severity, string $error) use (&$hits): bool {
            if ($severity === E_USER_DEPRECATED) {
                $hits[] = $error;

                return true;
            }

            return false;
        });
        try {
            $twig = new Environment(new ArrayLoader([
                'page.twig' => "{{ '<b> </b>'|spaceless }}{% if true %}{% macro m() %}x{% endmacro %}{% endif %}",
            ]), ['autoescape' => false]);
            $out = $twig->render('page.twig');
        } finally {
            restore_error_handler();
        }

        self::assertSame('<b></b>', $out);
        self::assertCount(2, $hits);
        self::assertStringContainsString('Twig Filter "spaceless" is deprecated', $hits[0]);
        self::assertStringContainsString('Since twig/twig 3.12:', $hits[0]);
        self::assertStringContainsString('Using the "macro" tag outside the root', $hits[1]);
        self::assertStringContainsString('Since twig/twig 3.28:', $hits[1]);
    }

    public function testCycleOnNonCountableArrayAccessIsDeprecated(): void
    {
        $hits = [];
        set_error_handler(static function (int $severity, string $error) use (&$hits): bool {
            if ($severity === E_USER_DEPRECATED) {
                $hits[] = $error;

                return true;
            }

            return false;
        });
        try {
            $twig = new Environment(new ArrayLoader([
                'page.twig' => '{{ cycle(items, 1) }}',
            ]), ['autoescape' => false]);
            $out = $twig->render('page.twig', ['items' => new OpenList(['a', 'b', 'c'])]);
        } finally {
            restore_error_handler();
        }

        self::assertSame('b', $out);
        self::assertCount(1, $hits);
        self::assertStringContainsString('CoreExtension::cycle()', $hits[0]);
    }
}

/**
 * ArrayAccess without Countable. Twig 3.12 deprecates this as a cycle() sequence.
 */
final class OpenList implements \ArrayAccess, \IteratorAggregate
{
    /** @param list<string> $items */
    public function __construct(private array $items)
    {
    }

    public function getIterator(): Traversable
    {
        return new ArrayIterator($this->items);
    }

    public function offsetExists(mixed $offset): bool
    {
        return isset($this->items[$offset]);
    }

    public function offsetGet(mixed $offset): mixed
    {
        return $this->items[$offset];
    }

    public function offsetSet(mixed $offset, mixed $value): void
    {
        $this->items[$offset] = $value;
    }

    public function offsetUnset(mixed $offset): void
    {
        unset($this->items[$offset]);
    }
}

enum Answer
{
    case Yes;
}
