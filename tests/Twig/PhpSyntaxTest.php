<?php

declare(strict_types=1);

namespace Shopware\PHPExtension\Tests\Twig;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Shopware\PHPExtension\Twig\Environment;
use Shopware\PHPExtension\Twig\Error\RuntimeError;
use Shopware\PHPExtension\Twig\Loader\ArrayLoader;
use Shopware\PHPExtension\Twig\Sandbox\SecurityError;
use Shopware\PHPExtension\Twig\Sandbox\SecurityPolicy;
use Shopware\PHPExtension\Twig\TwigFilter;
use Shopware\PHPExtension\Twig\TwigFunction;
use Shopware\PHPExtension\Twig\TwigTest;

final class PhpSyntaxTest extends TestCase
{
    #[DataProvider('operators')]
    public function testOperators(string $expression, bool $expected): void
    {
        $this->assertSame($expected ? 'yes' : 'no', $this->render("{{ ($expression) ? 'yes' : 'no' }}"));
    }

    /**
     * @return iterable<array{string, bool}>
     */
    public static function operators(): iterable
    {
        yield ['true && true', true];
        yield ['1&&0', false];
        yield ['false || true', true];
        yield ['false||false', false];
        yield ['true || false && false', true];
        yield ['not false && false', false];
        yield ['1 === 1 && 1 !== "1"', true];
        yield ['"a"|upper || false', true];
        // The right side is not evaluated.
        yield ['true || fail()', true];
        yield ['false && fail()', false];
    }

    /**
     * @param list<string> $expected
     */
    #[DataProvider('values')]
    public function testTypes(mixed $value, array $expected): void
    {
        $names = ['array', 'bool', 'boolean', 'callable', 'float', 'int', 'integer', 'object', 'scalar', 'string', 'true', 'false'];
        $template = implode('', array_map(static fn (string $name): string => "{{ value is $name ? '$name ' }}", $names));

        $this->assertSame($expected, explode(' ', trim($this->render($template, ['value' => $value]))));
    }

    /**
     * @return iterable<array{mixed, list<string>}>
     */
    public static function values(): iterable
    {
        yield [[1], ['array']];
        yield [true, ['bool', 'boolean', 'scalar', 'true']];
        yield [false, ['bool', 'boolean', 'scalar', 'false']];
        yield [1.5, ['float', 'scalar']];
        yield [1, ['int', 'integer', 'scalar']];
        yield ['text', ['scalar', 'string']];
        yield ['trim', ['callable', 'scalar', 'string']];
        yield [static fn (): int => 1, ['callable', 'object']];
        yield [new \stdClass(), ['object']];
        yield [null, ['']];
    }

    public function testCasts(): void
    {
        $this->assertSame('12 yes', $this->render('{{ "12abc"|intval }} {{ "5"|intval === 5 ? "yes" }}'));
        $this->assertSame('1.5 yes', $this->render('{{ "1.5"|floatval }} {{ "1.5"|floatval === 1.5 ? "yes" }}'));
        $this->assertSame('yes', $this->render('{{ 5.7|strval === "5.7" ? "yes" }}'));
        $this->assertSame('yes', $this->render('{{ 1|boolval === true ? "yes" }}'));
        $this->assertSame('8', $this->render('{% macro seven() %}7{% endmacro %}{{ _self.seven()|intval + 1 }}'));
    }

    public function testCastOfAnArrayFails(): void
    {
        $this->expectException(RuntimeError::class);
        $this->expectExceptionMessage('Non-scalar value given to intval/floatval/strval/boolval filter, array given');
        $this->render('{{ [1]|intval }}');
    }

    public function testHashes(): void
    {
        $this->assertSame(md5('a'), $this->render('{{ "a"|md5 }}'));
        $this->assertSame(hash('sha256', '{"a":1}'), $this->render('{{ {a: 1}|sha256 }}'));

        $this->expectException(RuntimeError::class);
        $this->expectExceptionMessage('The md5 filter expects a string or array as input, int given');
        $this->render('{{ 5|md5 }}');
    }

    public function testVersionCompare(): void
    {
        $this->assertSame('-1', $this->render('{{ version_compare("6.5.0", "6.6.0") }}'));
        $this->assertSame('yes', $this->render('{{ version_compare("6.5.0", "6.6.0", "<") ? "yes" : "no" }}'));
    }

    public function testRegisteredOnesWin(): void
    {
        $twig = new Environment(new ArrayLoader(['t' => '{{ 1|json_encode }} {{ 1|intval }} {{ 1 is string ? "yes" : "no" }}']));
        $twig->addFilter(new TwigFilter('json_encode', static fn (mixed $value): string => 'own'));
        $twig->addFilter(new TwigFilter('intval', static fn (mixed $value): string => 'own'));
        $twig->addTest(new TwigTest('string', static fn (mixed $value): bool => true));

        $this->assertSame('own own yes', $twig->render('t'));
    }

    #[DataProvider('denied')]
    public function testSandbox(string $template, string $message): void
    {
        $value = new class {
            public function __toString(): string
            {
                return '5';
            }
        };
        $twig = new Environment(new ArrayLoader(['t' => $template]), [
            'sandbox' => new SecurityPolicy(allowedFilters: ['escape', 'intval', 'strval']),
        ]);
        $this->assertSame('5', $twig->createTemplate('{{ "5"|intval }}')->render());

        $this->expectException(SecurityError::class);
        $this->expectExceptionMessage($message);
        $twig->render('t', ['value' => $value]);
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function denied(): iterable
    {
        yield 'filter' => ['{{ "a"|md5 }}', 'md5'];
        yield 'function' => ['{{ version_compare("1", "2") }}', 'version_compare'];
        yield 'text of an object' => ['{{ value|intval }}', '__tostring'];
        yield 'text of an object as string' => ['{{ value|strval }}', '__tostring'];
    }

    /**
     * @param array<string, mixed> $context
     */
    private function render(string $template, array $context = []): string
    {
        $twig = new Environment(new ArrayLoader(['t' => $template]));
        $twig->addFunction(new TwigFunction('fail', static fn () => throw new \LogicException('Not lazy')));

        return $twig->render('t', $context);
    }
}
