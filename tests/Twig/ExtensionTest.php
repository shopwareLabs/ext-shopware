<?php

declare(strict_types=1);

namespace Shopware\PHPExtension\Tests\Twig;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Shopware\PHPExtension\Twig\Environment;
use Shopware\PHPExtension\Twig\Error\RuntimeError;
use Shopware\PHPExtension\Twig\Error\SyntaxError;
use Shopware\PHPExtension\Twig\Extension\AbstractExtension;
use Shopware\PHPExtension\Twig\Extension\CoreExtension;
use Shopware\PHPExtension\Twig\Extension\EscaperExtension;
use Shopware\PHPExtension\Twig\Extension\GlobalsInterface;
use Shopware\PHPExtension\Twig\Loader\ArrayLoader;
use Shopware\PHPExtension\Twig\Markup;
use Shopware\PHPExtension\Twig\RuntimeLoader\FactoryRuntimeLoader;
use Shopware\PHPExtension\Twig\TwigFilter;
use Shopware\PHPExtension\Twig\TwigFunction;
use Shopware\PHPExtension\Twig\TwigTest;

final class PriceRuntime
{
    public static int $created = 0;

    public function __construct(private string $currency)
    {
        ++self::$created;
    }

    public function price(int|float $value, int $decimals = 2, string $prefix = ''): string
    {
        return $prefix.number_format($value, $decimals).' '.$this->currency;
    }
}

final class ShopExtension extends AbstractExtension implements GlobalsInterface
{
    public int $globals = 0;

    public function __construct(private string $name = 'Shop')
    {
    }

    public function getFilters(): array
    {
        return [
            new TwigFilter('price', [PriceRuntime::class, 'price']),
            new TwigFilter('shout', $this->shout(...)),
            new TwigFilter('bold', [$this, 'bold'], ['is_safe' => ['html'], 'pre_escape' => 'html']),
            new TwigFilter('wrap_*', static fn (string $with, string $value) => "$with($value)$with"),
            new TwigFilter('static', [self::class, 'join']),
            new TwigFilter('static_text', self::class.'::join'),
        ];
    }

    public function getFunctions(): array
    {
        return [
            new TwigFunction('all', static fn (Environment $env, array $context, string $key) => $env->getCharset().$context[$key], ['needs_environment' => true, 'needs_context' => true]),
            new TwigFunction('str_repeat', 'str_repeat'),
            new TwigFunction('shop_name', [$this, 'getName']),
        ];
    }

    public function getTests(): array
    {
        return [new TwigTest('cheap', static fn ($value, $limit = 10) => $value < $limit)];
    }

    public function getGlobals(): array
    {
        ++$this->globals;

        return ['shop' => $this->name, 'over' => 'extension'];
    }

    public function getName(): string
    {
        return $this->name;
    }

    public function shout(string $value, string $end = '!'): string
    {
        return strtoupper($value).$end;
    }

    public function bold(string $value): string
    {
        return "<b>$value</b>";
    }

    public static function join(string $value, string $by = '-'): string
    {
        return implode($by, str_split($value));
    }
}

final class ExtensionTest extends TestCase
{
    /** @param array<string, string> $templates */
    private static function twig(array $templates, array $options = []): Environment
    {
        $twig = new Environment(new ArrayLoader($templates), $options);
        $twig->addExtension(new ShopExtension());
        $twig->addRuntimeLoader(new FactoryRuntimeLoader([PriceRuntime::class => static fn () => new PriceRuntime('EUR')]));

        return $twig;
    }

    /** @return iterable<string, array{string, string}> */
    public static function calls(): iterable
    {
        yield 'runtime' => ['{{ 5|price }}', '5.00 EUR'];
        yield 'named argument of a runtime' => ['{{ 5|price(prefix: "~", decimals: 0) }}', '~5 EUR'];
        yield 'closure' => ['{{ "a"|shout }} {{ "a"|shout("?") }} {{ "a"|shout(end="#") }}', 'A! A? A#'];
        yield 'safe with pre_escape' => ['{{ html|bold }}{{ "<i>"|bold }}', '<b>&lt;i&gt;</b><b><i></b>'];
        yield 'dynamic name' => ['{{ "v"|wrap_x }}', 'x(v)x'];
        yield 'static method' => ['{{ "abc"|static }} {{ "abc"|static("+") }}', 'a-b-c a+b+c'];
        yield 'static method by name' => ['{{ "abc"|static_text }}', 'a-b-c'];
        yield 'environment and context' => ['{{ all("name") }}', 'UTF-8Ada'];
        yield 'PHP function' => ['{{ str_repeat("ab", 2) }} {{ str_repeat(times: 3, string: "x") }}', 'abab xxx'];
        yield 'method of the extension' => ['{{ shop_name() }}', 'Shop'];
        yield 'test' => ['{{ 5 is cheap ? "y" : "n" }}{{ 5 is not cheap(3) ? "y" : "n" }}', 'yy'];
        yield 'globals' => ['{{ shop }} {{ over }}', 'Shop extension'];
    }

    #[DataProvider('calls')]
    public function testCallables(string $template, string $expected): void
    {
        self::assertSame($expected, self::twig(['t' => $template])->render('t', ['name' => 'Ada', 'html' => '<i>']));
    }

    public function testARuntimeIsCreatedOnceAndOnlyWhenItIsUsed(): void
    {
        PriceRuntime::$created = 0;
        $twig = self::twig(['a' => 'a', 'b' => '{{ 1|price }}{{ 2|price }}']);
        $twig->render('a');
        self::assertSame(0, PriceRuntime::$created);
        $twig->render('b');
        $twig->render('b');
        self::assertSame(1, PriceRuntime::$created);
        self::assertSame($twig->getRuntime(PriceRuntime::class), $twig->getRuntime(PriceRuntime::class));

        $this->expectException(RuntimeError::class);
        $this->expectExceptionMessage('Unable to load the "Nope" runtime.');
        $twig->getRuntime('Nope');
    }

    public function testTwoEnvironmentsDoNotShareObjects(): void
    {
        $templates = ['t' => '{{ shop_name() }} {{ shop }} {{ 1|price }}'];
        $one = self::twig($templates);
        $two = new Environment(new ArrayLoader($templates));
        $two->addExtension(new ShopExtension('Other'));
        $two->addRuntimeLoader(new FactoryRuntimeLoader([PriceRuntime::class => static fn () => new PriceRuntime('USD')]));

        self::assertSame('Shop Shop 1.00 EUR', $one->render('t'));
        self::assertSame('Other Other 1.00 USD', $two->render('t'));
        self::assertSame('Shop Shop 1.00 EUR', $one->render('t'));
    }

    public function testExtensionsOfAnEnvironment(): void
    {
        $twig = self::twig([]);
        self::assertTrue($twig->hasExtension(ShopExtension::class));
        self::assertFalse($twig->hasExtension(PriceRuntime::class));
        self::assertInstanceOf(ShopExtension::class, $twig->getExtension(ShopExtension::class));
        self::assertArrayHasKey(CoreExtension::class, $twig->getExtensions());
        self::assertArrayHasKey('price', $twig->getFilters());
        self::assertSame('shop_name', $twig->getFunction('shop_name')->getName());
        self::assertNull($twig->getTest('nope'));

        $this->expectException(\LogicException::class);
        $twig->addExtension(new ShopExtension());
    }

    public function testGlobals(): void
    {
        $twig = self::twig(['t' => '{{ over }} {{ shop }} {{ late|default("-") }}{{ include("u") }}', 'u' => '{{ over }}']);
        $twig->addGlobal('over', 'environment');
        $twig->addGlobal('late', 1);
        self::assertSame('environment Shop 1environment', $twig->render('t'));
        self::assertSame('context Shop 1context', $twig->render('t', ['over' => 'context']));
        // A known global may change at any time, a new one may not appear.
        $twig->addGlobal('late', 2);
        self::assertSame('environment Shop 2environment', $twig->render('t'));
        self::assertSame(2, $twig->getGlobals()['late']);

        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('Unable to add global "new"');
        $twig->addGlobal('new', 1);
    }

    public function testCallbacksForUndefinedNames(): void
    {
        $twig = self::twig(['f' => '{{ "a"|missing }}', 'g' => '{{ gone("a") }}', 't' => '{{ 1 is odd_one ? "y" }}']);
        $twig->registerUndefinedFilterCallback(static fn ($name) => 'missing' === $name ? new TwigFilter($name, static fn ($v) => "[$v]") : false);
        $twig->registerUndefinedFunctionCallback(static fn ($name) => new TwigFunction($name, static fn ($v) => "<$v>", ['is_safe' => ['html']]));
        $twig->registerUndefinedTestCallback(static fn ($name) => new TwigTest($name, static fn ($v) => true));
        self::assertSame('[a]', $twig->render('f'));
        self::assertSame('<a>', $twig->render('g'));
        self::assertSame('y', $twig->render('t'));
    }

    public function testAnUnknownFilterIsASyntaxError(): void
    {
        $this->expectException(SyntaxError::class);
        $this->expectExceptionMessageMatches('/Unknown "nope" filter.* in "t" at line 2/');
        self::twig(['t' => "\n{{ 1|nope }}"])->render('t');
    }

    public function testAnExtensionReplacesABuiltInFilter(): void
    {
        $twig = new Environment(new ArrayLoader(['t' => '{{ "a"|upper }}{{ "B"|lower }}']));
        $twig->addExtension(new class extends AbstractExtension {
            public function getFilters(): array
            {
                return [new TwigFilter('upper', static fn ($v) => "up($v)")];
            }
        });
        self::assertSame('up(a)b', $twig->render('t'));
    }

    public function testTheEscapingStrategyCanChange(): void
    {
        $twig = self::twig(['a.html.twig' => '{{ v }}', 'a.js.twig' => '{{ v }}', 'a.txt.twig' => '{{ v }}'], ['autoescape' => 'name']);
        self::assertSame('&lt;', $twig->render('a.html.twig', ['v' => '<']));
        self::assertSame('\u003C', $twig->render('a.js.twig', ['v' => '<']));
        self::assertSame('<', $twig->render('a.txt.twig', ['v' => '<']));

        $escaper = $twig->getExtension(EscaperExtension::class);
        $escaper->setDefaultStrategy(false);
        self::assertSame('<', $twig->render('a.html.twig', ['v' => '<']));
        $escaper->setDefaultStrategy(static fn (string $name) => 'a.txt.twig' === $name ? 'url' : 'html');
        self::assertSame('&lt;', $twig->render('a.js.twig', ['v' => '<']));
        self::assertSame('%3C', $twig->render('a.txt.twig', ['v' => '<']));
    }

    public function testOptionsCanChange(): void
    {
        $twig = self::twig(['t' => '{{ nope }}']);
        self::assertSame('', $twig->render('t'));
        $twig->enableStrictVariables();
        self::assertTrue($twig->isStrictVariables());
        try {
            $twig->render('t');
            self::fail('There is no such variable');
        } catch (RuntimeError $e) {
            self::assertSame('Variable "nope" does not exist in "t" at line 1.', $e->getMessage());
            self::assertSame('Variable "nope" does not exist.', $e->getRawMessage());
            self::assertSame(1, $e->getTemplateLine());
            self::assertSame('t', $e->getSourceContext()->getName());
        }
        $twig->disableStrictVariables();
        self::assertSame('', $twig->render('t'));
        $twig->setLoader(new ArrayLoader(['t' => 'new']));
        self::assertSame('new', $twig->render('t'));
    }

    public function testAnExceptionOfPhpCodeBecomesTheCause(): void
    {
        $twig = self::twig(['t' => "\n\n{{ fails() }}"]);
        $twig->addFunction(new TwigFunction('fails', static fn () => throw new \DomainException('Broken')));
        try {
            $twig->render('t');
            self::fail('It must fail');
        } catch (RuntimeError $e) {
            self::assertSame('An exception has been thrown during the rendering of a template ("Broken") in "t" at line 3.', $e->getMessage());
            self::assertInstanceOf(\DomainException::class, $e->getPrevious());
        }
    }

    public function testASubclassCanOverrideMethods(): void
    {
        $twig = new class(new ArrayLoader(['t' => '{{ x }}'])) extends Environment {
            public array $log = [];

            public function render(mixed $name, array $context = []): string
            {
                $this->log[] = $name;

                return parent::render($name, $context + ['x' => 1]);
            }

            public function addGlobal(string $name, mixed $value): void
            {
                parent::addGlobal($name, "($value)");
            }

            public function isStrictVariables(): bool
            {
                return true;
            }
        };
        $twig->addGlobal('t', 2);
        self::assertSame('1', $twig->render('t'));
        self::assertSame('(2)', $twig->createTemplate('{{ t }}')->render());
        self::assertSame(['t'], $twig->log);
        self::assertTrue($twig->isStrictVariables());
    }

    public function testMarkupThatIsSafeForSomeStrategies(): void
    {
        $twig = self::twig(['html' => '{{ v }}', 'js' => '{% autoescape "js" %}{{ v }}{% endautoescape %}']);
        self::assertSame('<b>', $twig->render('html', ['v' => new Markup('<b>', 'UTF-8')]));
        $attribute = new Markup('<b>', 'UTF-8', ['html_attr']);
        self::assertSame('<b>', $twig->render('html', ['v' => $attribute]));
        self::assertSame('\u003Cb\u003E', $twig->render('js', ['v' => $attribute]));
        self::assertEquals($attribute, unserialize(serialize($attribute)));
        self::assertFalse(unserialize(serialize($attribute))->isSafeFor('js'));
    }

    public function testCapturedTextIsMarkupForPhpCode(): void
    {
        $twig = new Environment(new ArrayLoader([
            't' => '{% apply type %}a{% endapply %} {% apply type %}{% endapply %} {% apply upper|type %}a{% endapply %} {% set x %}a{% endset %}{{ x|type }}',
        ]));
        $twig->addFilter(new TwigFilter('type', get_debug_type(...)));
        self::assertSame('Shopware\PHPExtension\Twig\Markup string string Shopware\PHPExtension\Twig\Markup', $twig->render('t'));
    }

    public function testAWrapperKnowsItsTemplate(): void
    {
        $twig = self::twig(['base' => '{% block a %}A{% endblock %}{% block b %}B{% endblock %}', 't' => '{% extends "base" %}{% block a %}[{{ parent() }}]{% endblock %}{% block c %}{% endblock %}']);
        $template = $twig->load('t');
        $names = $template->getBlockNames();
        sort($names);
        self::assertSame(['a', 'b', 'c'], $names);
        self::assertTrue($template->hasBlock('b'));
        self::assertFalse($template->hasBlock('d'));
        self::assertSame('[A]', $template->renderBlock('a'));
        self::assertSame('t', $template->getTemplateName());
        self::assertSame('t', $template->getSourceContext()->getName());
        self::assertSame('[A]B', implode('', [...$template->stream()]));
        self::assertSame($template, $twig->load($template));
        self::assertSame('[A]B', $twig->resolveTemplate(['nope', 't'])->render());
        self::assertTrue($template->isOwnedBy($twig));
    }
}
