<?php

declare(strict_types=1);

namespace Shopware\PHPExtension\Tests\Twig;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Shopware\PHPExtension\Twig\Environment;
use Shopware\PHPExtension\Twig\Error\RuntimeError;
use Shopware\PHPExtension\Twig\Extension\SandboxExtension;
use Shopware\PHPExtension\Twig\Loader\ArrayLoader;
use Shopware\PHPExtension\Twig\Sandbox\SecurityError;
use Shopware\PHPExtension\Twig\Sandbox\SecurityNotAllowedFilterError;
use Shopware\PHPExtension\Twig\Sandbox\SecurityNotAllowedFunctionError;
use Shopware\PHPExtension\Twig\Sandbox\SecurityNotAllowedMethodError;
use Shopware\PHPExtension\Twig\Sandbox\SecurityNotAllowedPropertyError;
use Shopware\PHPExtension\Twig\Sandbox\SecurityNotAllowedTagError;
use Shopware\PHPExtension\Twig\Sandbox\SecurityPolicy;
use Shopware\PHPExtension\Twig\TwigFilter;
use Shopware\PHPExtension\Twig\TwigFunction;

final class Box
{
    public string $name = 'Ada';
    public string $secret = 'no';

    public function label(): string
    {
        return 'L';
    }

    public function hidden(): string
    {
        return 'no';
    }
}

final class SandboxTest extends TestCase
{
    public function testPolicyBlocksAFilterAndAllowsAnother(): void
    {
        $policy = new SecurityPolicy(['if'], ['upper'], [], [], [], []);
        $twig = new Environment(new ArrayLoader([
            'page.twig' => '{{ name|upper }}',
        ]), [
            'autoescape' => false,
            'sandbox' => new SandboxExtension($policy, true),
        ]);

        self::assertSame('AB', $twig->render('page.twig', ['name' => 'ab']));

        $blocked = new Environment(new ArrayLoader([
            'page.twig' => '{{ name|lower }}',
        ]), [
            'autoescape' => false,
            'sandbox' => $policy,
        ]);
        $this->expectException(SecurityNotAllowedFilterError::class);
        $blocked->render('page.twig', ['name' => 'ab']);
    }

    public function testMethodsAndPropertiesFollowThePolicy(): void
    {
        $box = new Box();
        $policy = new SecurityPolicy([], ['escape'], [Box::class => ['label']], [Box::class => ['name']]);
        $twig = new Environment(new ArrayLoader([
            'page.twig' => '{{ box.name }}{{ box.label() }}',
        ]), [
            'autoescape' => 'html',
            'sandbox' => ['policy' => $policy],
        ]);

        self::assertSame('AdaL', $twig->render('page.twig', ['box' => $box]));

        $secret = new Environment(new ArrayLoader([
            'page.twig' => '{{ box.secret }}',
        ]), [
            'autoescape' => false,
            'sandbox' => $policy,
        ]);
        $this->expectException(SecurityNotAllowedPropertyError::class);
        $secret->render('page.twig', ['box' => $box]);
    }

    public function testDisallowedMethodIsRejected(): void
    {
        $policy = new SecurityPolicy([], [], [Box::class => ['label']], []);
        $twig = new Environment(new ArrayLoader([
            'page.twig' => '{{ box.hidden() }}',
        ]), [
            'autoescape' => false,
            'sandbox' => $policy,
        ]);
        $this->expectException(SecurityNotAllowedMethodError::class);
        $twig->render('page.twig', ['box' => new Box()]);
    }

    public function testNestedStringCoercionChecksToString(): void
    {
        $label = new Label();
        $allowed = new SecurityPolicy([], ['join'], [Label::class => ['__tostring']]);
        $twig = new Environment(new ArrayLoader([
            'page.twig' => '{{ nested|join }}',
        ]), [
            'autoescape' => false,
            'sandbox' => $allowed,
        ]);
        // PHP warns about the conversion.
        self::assertSame('Array', @$twig->render('page.twig', ['nested' => [[$label]]]));

        $denied = new Environment(new ArrayLoader([
            'page.twig' => '{{ nested|join }}',
        ]), [
            'autoescape' => false,
            'sandbox' => new SecurityPolicy([], ['join']),
        ]);
        $this->expectException(SecurityNotAllowedMethodError::class);
        $denied->render('page.twig', ['nested' => [[$label]]]);
    }

    public function testSpreadChecksNestedToString(): void
    {
        $policy = new SecurityPolicy(['set']);
        $twig = new Environment(new ArrayLoader([
            'page.twig' => '{% set xs = [1, ...items] %}ok',
        ]), [
            'autoescape' => false,
            'sandbox' => $policy,
        ]);
        $this->expectException(SecurityNotAllowedMethodError::class);
        $twig->render('page.twig', ['items' => [new Label()]]);
    }

    private const TEMPLATES = [
        'part' => '<{{ user.name }}>',
        'title' => '{{ "x"|title }}',
        'blocks' => '{% block a %}{{ "x"|title }}{% endblock %}',
        'macros' => '{% macro m(x) %}{{ x }}{% endmacro %}',
        'layout' => '{% block a %}{% endblock %}{{ "x"|title }}',
    ];

    /** @return array<string, mixed> */
    private static function context(): array
    {
        return [
            'user' => new User(),
            'users' => [new User()],
            'lazy' => (static function () { yield new User(); })(),
            'numbers' => (static function () { yield 1; yield 2; })(),
            'row' => new Row(),
            'magic' => new Magic(),
            'callable' => 'strtoupper',
            'closure' => static fn ($x) => "[$x]",
        ];
    }

    private static function sandbox(string $template, ?SecurityPolicy $policy = null, bool $always = true, string|false $autoescape = false): Environment
    {
        $policy ??= new SecurityPolicy(
            ['if', 'for', 'set', 'include', 'block', 'import', 'extends', 'macro', 'sandbox', 'do', 'guard', 'with'],
            ['join', 'upper', 'default', 'map', 'sort', 'length', 'column', 'invoke', 'host', 'replace', 'keys', 'filter', 'slice'],
            [User::class => ['getEmail', 'greet'], Magic::class => ['allowed'], \ArrayObject::class => 'count'],
            [User::class => ['name'], Row::class => 'open'],
            ['include', 'host', 'range', 'render', 'attribute', 'nested'],
        );
        $twig = new Environment(new ArrayLoader(['page' => $template] + self::TEMPLATES), [
            'autoescape' => $autoescape,
            'sandbox' => new SandboxExtension($policy, $always),
        ]);
        $twig->addFunction(new TwigFunction('host', static fn ($x = null) => \is_object($x) ? $x::class : \gettype($x)));
        $twig->addFunction(new TwigFunction('nested', static fn () => $twig->render('part', self::context())));
        $twig->addFilter(new TwigFilter('host', static fn ($x, $y = null) => 'host'));

        return $twig;
    }

    /** @return iterable<string, array{string, string}> */
    public static function allowedTemplates(): iterable
    {
        yield 'property' => ['{{ user.name }}', 'Ada'];
        yield 'getter' => ['{{ user.email }}', 'ada@example.com'];
        yield 'method names ignore case' => ['{{ user.GREET() }}', 'hi'];
        yield 'attribute function' => ["{{ attribute(user, 'name') }}", 'Ada'];
        yield 'magic call' => ['{{ magic.allowed() }}', 'allowed'];
        yield 'array access' => ['{{ row.open }}{{ row["open"] }}', 'open value open value '];
        yield 'denied is not defined' => ['{{ user.password is defined ? "y" : "n" }}', 'n'];
        yield 'denied gives the default' => ['{{ user.password ?? "none" }}{{ user.password|default("none") }}', 'nonenone'];
        yield 'an object without text' => ['{{ user is same as(user) ? "same" }}{{ user ? "true" }}', 'sametrue'];
        yield 'a loop over objects' => ['{% for u in users %}{{ u.name }}{% endfor %}', 'Ada'];
        yield 'a generator is read once' => ["{{ numbers|join(',') }}", '1,2'];
        yield 'arrow functions' => ["{{ [3, 1]|sort((a, b) => a <=> b)|map(x => x + 1)|join(',') }}", '2,4'];
        yield 'a closure of the host' => ["{{ [1]|map(closure)|join }}", '[1]'];
        yield 'a branch of guard that does not apply' => ['{% guard function nope %}{{ nope()|title }}{% else %}ok{% endguard %}', 'ok'];
        yield 'an include' => ["{{ include('part') }}", '<Ada>'];
        yield 'a render by the host' => ['{{ nested() }}', '<Ada>'];
    }

    #[DataProvider('allowedTemplates')]
    public function testAllowed(string $template, string $expected): void
    {
        self::assertSame($expected, self::sandbox($template)->render('page', self::context()));
    }

    /** @return iterable<string, array{string, class-string}> */
    public static function deniedTemplates(): iterable
    {
        $property = SecurityNotAllowedPropertyError::class;
        $method = SecurityNotAllowedMethodError::class;
        $filter = SecurityNotAllowedFilterError::class;

        yield 'property' => ['{{ user.password }}', $property];
        yield 'property, subscript' => ['{{ row["closed"] }}', $property];
        yield 'property, offset' => ['{{ row.closed }}', $property];
        yield 'property, by a variable' => ["{% set key = 'password' %}{{ user.(key) }}", $property];
        yield 'property, attribute function' => ["{{ attribute(user, 'password') }}", $property];
        yield 'property, column' => ["{{ [magic]|column('password')|length }}", $property];
        yield 'property, constant' => ['{{ user.SECRET }}', $property];
        yield 'property, assignment' => ['{% do {password} = user %}{{ password }}', $property];
        yield 'method' => ['{{ user.delete() }}', $method];
        yield 'method, static' => ['{{ user.reset() }}', $method];
        yield 'method, attribute function' => ["{{ attribute(user, 'delete', [1]) }}", $property];
        yield 'method, magic call' => ['{{ magic.denied() }}', $method];

        foreach ([
            'print' => '{{ user }}',
            'concat' => "{{ 'a' ~ user }}",
            'interpolation' => '{{ "a#{user}" }}',
            'comparison' => "{{ user == 'x' }}",
            'in' => "{{ 'x' in users }}",
            'matches' => "{{ user matches '/x/' }}",
            'filter' => '{{ user|upper }}',
            'filter argument' => '{{ [1]|join(user) }}',
            'filter argument in an array' => "{{ 'a'|replace({a: user}) }}",
            'filter of the host' => '{{ user|host }}',
            'filter argument of the host' => '{{ 1|host(user) }}',
            'function argument' => '{{ host(user) }}',
            'named argument' => '{{ host(x = user) }}',
            'spread argument' => '{{ host(...users) }}',
            'method argument' => '{{ user.greet(user) }}',
            'nested array' => '{{ [[users]]|join }}',
            'generator' => '{{ lazy|join }}',
            'mapping key' => '{{ {(user): 1}|keys|join }}',
            'arrow result' => '{{ [1]|map(x => user)|join }}',
            'arrow body' => "{{ [1]|map(x => x ~ user)|join }}",
            'template name' => '{{ include(user) }}',
            'template name of a tag' => '{% include user %}',
            'empty' => '{{ user is empty }}',
            'default' => "{{ user|default('x') }}",
            'slice' => '{{ user[0:1] }}',
        ] as $name => $template) {
            yield "text, $name" => [$template, $method];
        }

        yield 'included template' => ["{{ include('title') }}", $filter];
        yield 'included template, tag' => ["{% include 'title' %}", $filter];
        yield 'parent template' => ["{% extends 'layout' %}", $filter];
        yield 'used template' => ["{% use 'blocks' %}{{ block('a') }}", $filter];
        yield 'block of another template' => ["{{ block('a', 'blocks') }}", $filter];
        yield 'text in a macro' => ["{% import 'macros' as m %}{{ m.m(user) }}", $method];
        yield 'operator of a function' => ['{{ 1..3|title }}', $filter];
        yield 'function' => ["{{ source('page') }}", SecurityNotAllowedFunctionError::class];
        yield 'tag' => ['{% flush %}', SecurityNotAllowedTagError::class];
        yield 'function name as callable' => ['{{ [1]|map(callable)|join }}', RuntimeError::class];
        yield 'function name to invoke' => ["{{ 'phpversion'|invoke }}", RuntimeError::class];
        yield 'function name after an operator' => ['{{ [1] has some callable }}', RuntimeError::class];
    }

    #[DataProvider('deniedTemplates')]
    public function testDenied(string $template, string $error): void
    {
        if (str_contains($template, 'attribute(')) {
        }
        try {
            $output = self::sandbox($template)->render('page', self::context());
            self::fail("It printed \"$output\"");
        } catch (\Shopware\PHPExtension\Twig\Error\Error $e) {
            self::assertSame($error, $e::class, $e->getMessage());
        }
        // The same template works where the sandbox is off.
        self::assertIsString(self::sandbox('{{ user }}', always: false)->render('page', self::context()));
    }

    public function testMessagesNameTheTemplateAndLine(): void
    {
        $this->expectExceptionMessage('Filter "title" is not allowed in "page" at line 2.');
        self::sandbox("a\n{{ 'x'|title }}")->render('page');
    }

    public function testEscapingNeedsTheFilter(): void
    {
        $this->expectException(SecurityNotAllowedFilterError::class);
        $this->expectExceptionMessage('Filter "escape" is not allowed');
        self::sandbox('{{ user.name }}', autoescape: 'html')->render('page', self::context());
    }

    public function testOnlyTheSectionIsSandboxed(): void
    {
        $twig = self::sandbox('{{ user }}{% sandbox %}{% include "part" %}{% endsandbox %}{{ include("part", sandboxed = true) }}{{ user }}', always: false);
        self::assertSame('Ada!<Ada><Ada>Ada!', $twig->render('page', self::context()));
    }

    /** @return iterable<array{string}> */
    public static function sections(): iterable
    {
        yield ['{% sandbox %}{% include "title" %}{% endsandbox %}'];
        yield ['{{ include("title", sandboxed = true) }}'];
        yield ['{% sandbox %}{% include user.password %}{% endsandbox %}'];
    }

    #[DataProvider('sections')]
    public function testASectionEndsAfterAnError(string $section): void
    {
        $twig = self::sandbox($section, always: false);
        for ($i = 0; $i < 2; ++$i) {
            try {
                $twig->render('page', self::context());
                self::fail('The section must fail');
            } catch (SecurityError) {
            }
            self::assertSame('X', $twig->render('title'));
        }
    }

    public function testTheTagNeedsAPolicy(): void
    {
        $twig = new Environment(new ArrayLoader(['page' => '{% sandbox %}{% include "x" %}{% endsandbox %}', 'x' => 'x']));
        $this->expectException(SecurityError::class);
        $twig->render('page');
    }

    public function testAnArrowFunctionStaysInTheSandbox(): void
    {
        $kept = null;
        $twig = new Environment(new ArrayLoader(['page' => '{{ include("inner", sandboxed = true) }}', 'inner' => '{{ keep(x => x.password) }}']), [
            'autoescape' => false,
            'sandbox' => new SandboxExtension(new SecurityPolicy([], [], [], [], ['keep']), false),
        ]);
        $twig->addFunction(new TwigFunction('keep', static function ($arrow) use (&$kept) {
            $kept = $arrow;
        }));
        $twig->render('page');
        self::assertIsCallable($kept);
        $this->expectException(SecurityNotAllowedPropertyError::class);
        $kept(new User());
    }

    public function testStrictPolicy(): void
    {
        $policy = new SecurityPolicy([], [], [], [], [], []);
        $template = "{{ 1 is odd }}{{ attribute({a: 1}, 'a') }}";
        self::assertSame('11', self::sandbox($template, $policy)->render('page'));

        $policy->setStrict(true);
        $this->expectException(SecurityNotAllowedFunctionError::class);
        self::sandbox($template, $policy)->render('page');
    }

    public function testArrayOption(): void
    {
        $loader = new ArrayLoader(['page' => '{{ "x"|upper }}{{ "x"|lower }}']);
        $twig = new Environment($loader, ['autoescape' => false, 'sandbox' => ['filters' => ['upper'], 'sandboxed' => false]]);
        self::assertSame('Xx', $twig->render('page'));

        $this->expectExceptionMessage('Filter "lower" is not allowed');
        (new Environment($loader, ['autoescape' => false, 'sandbox' => ['filters' => ['upper']]]))->render('page');
    }

    /** @return iterable<array{mixed}> */
    public static function invalidOptions(): iterable
    {
        yield [true];
        yield ['strict'];
        yield [new \stdClass()];
        yield [['policy' => new \stdClass()]];
        yield [null];
        yield [false];
    }

    #[DataProvider('invalidOptions')]
    public function testAnInvalidOptionIsNotIgnored(mixed $option): void
    {
        $this->expectException(RuntimeError::class);
        new Environment(new ArrayLoader([]), ['sandbox' => $option]);
    }
}

final class User
{
    public const SECRET = 'secret';
    public string $name = 'Ada';
    public string $password = 'secret';

    public function getEmail(): string
    {
        return 'ada@example.com';
    }

    public function greet(mixed $other = null): string
    {
        return 'hi';
    }

    public function delete(mixed $other = null): string
    {
        return 'deleted';
    }

    public static function reset(): string
    {
        return 'reset';
    }

    public function __toString(): string
    {
        return 'Ada!';
    }
}

final class Magic
{
    /** @param list<mixed> $args */
    public function __call(string $name, array $args): string
    {
        return $name;
    }
}

/** @implements \ArrayAccess<string, string> */
final class Row implements \ArrayAccess
{
    public function offsetExists(mixed $offset): bool
    {
        return true;
    }

    public function offsetGet(mixed $offset): string
    {
        return "$offset value ";
    }

    public function offsetSet(mixed $offset, mixed $value): void
    {
    }

    public function offsetUnset(mixed $offset): void
    {
    }
}

final class Label
{
    public function __toString(): string
    {
        return 'L';
    }
}
