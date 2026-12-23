<?php

declare(strict_types=1);

namespace Shopware\PHPExtension\Tests\Twig;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Shopware\PHPExtension\Twig\Cache\FilesystemCache;
use Shopware\PHPExtension\Twig\Compiler;
use Shopware\PHPExtension\Twig\Environment;
use Shopware\PHPExtension\Twig\Error\RuntimeError;
use Shopware\PHPExtension\Twig\Error\SyntaxError;
use Shopware\PHPExtension\Twig\ExpressionParser\Infix\BinaryOperatorExpressionParser;
use Shopware\PHPExtension\Twig\Extension\AbstractExtension;
use Shopware\PHPExtension\Twig\Extension\SandboxExtension;
use Shopware\PHPExtension\Twig\Loader\ArrayLoader;
use Shopware\PHPExtension\Twig\Loader\FilesystemLoader;
use Shopware\PHPExtension\Twig\Node\Expression\Binary\AbstractBinary;
use Shopware\PHPExtension\Twig\Node\Expression\ConstantExpression;
use Shopware\PHPExtension\Twig\Node\Expression\FunctionExpression;
use Shopware\PHPExtension\Twig\Node\ModuleNode;
use Shopware\PHPExtension\Twig\Node\Node;
use Shopware\PHPExtension\Twig\Node\TextNode;
use Shopware\PHPExtension\Twig\NodeVisitor\NodeVisitorInterface;
use Shopware\PHPExtension\Twig\Parser;
use Shopware\PHPExtension\Twig\Sandbox\SecurityNotAllowedFilterError;
use Shopware\PHPExtension\Twig\Sandbox\SecurityPolicy;
use Shopware\PHPExtension\Twig\Source;
use Shopware\PHPExtension\Twig\Template;
use Shopware\PHPExtension\Twig\TemplateWrapper;
use Shopware\PHPExtension\Twig\Token;
use Shopware\PHPExtension\Twig\TokenParser\AbstractTokenParser;
use Shopware\PHPExtension\Twig\TwigFilter;
use Shopware\PHPExtension\Twig\TwigFunction;

/**
 * What only templates that are compiled to PHP can do: own tags, operators, node
 * visitors and node classes. All of it works the same in twig/twig.
 */
final class CompilerTest extends TestCase
{
    private const TEMPLATES = [
        'base' => '<{% block body %}base{% endblock %}>',
        'part' => '{{ name|upper }}',
        'page' => '{% extends "base" %}{% macro b(x) %}*{{ x }}*{% endmacro %}{% block body %}{% shout %}{% for n in 1..2 %}{{ n }}{{ name }}{% endfor %}{% endshout %} {{ _self.b("&") }} {{ parent() }} {{ include("part") }}{% endblock %}',
    ];

    private static function env(array $templates, array $options = []): Environment
    {
        return new Environment(new ArrayLoader($templates), $options);
    }

    public function testATagOfAnExtension(): void
    {
        $twig = self::env(self::TEMPLATES);
        $twig->addExtension(new ShoutExtension());

        $this->assertSame('<1&LT;A&GT;2&LT;A&GT; *&amp;* base &lt;A&gt;>', $twig->render('page', ['name' => '<a>']));
        $this->assertSame('1X2X *&amp;* base X', $twig->load('page')->renderBlock('body', ['name' => 'x']));
        $this->assertSame(['body'], $twig->load('page')->getBlockNames());
        $this->assertSame('page', $twig->load('page')->getTemplateName());
        $this->assertSame('ab', implode('', iterator_to_array($twig->createTemplate('a{% block x %}b{% endblock %}')->stream(), false)));
    }

    public function testATagThatIsAddedDirectly(): void
    {
        $twig = self::env(['t' => '{% shout %}a{% endshout %}']);
        $twig->addTokenParser(new ShoutTokenParser());

        $this->assertInstanceOf(ShoutTokenParser::class, $twig->getTokenParser('shout'));
        $this->assertSame('A', $twig->render('t'));

        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('Unable to add a token parser as extensions have already been initialized.');
        $twig->addTokenParser(new ShoutTokenParser());
    }

    public function testATagOfACallback(): void
    {
        $twig = self::env(['t' => '{% shout %}a{% endshout %}', 'u' => "\n{% other %}"]);
        $twig->registerUndefinedTokenParserCallback(static fn (string $name) => 'shout' === $name ? new ShoutTokenParser() : false);

        $this->assertSame('A', $twig->render('t'));

        $this->expectException(SyntaxError::class);
        $this->expectExceptionMessage('Unknown "other" tag in "u" at line 2');
        $twig->render('u');
    }

    public function testANodeVisitor(): void
    {
        $twig = self::env(['t' => 'a{{ x }}b']);
        $twig->addNodeVisitor(new BracketVisitor());

        $this->assertSame('[a]&amp;[b]', $twig->render('t', ['x' => '&']));
    }

    public function testAnOperator(): void
    {
        $twig = self::env(['t' => '{{ 2 plus 3 * 2 }}']);
        $twig->addExtension(new PlusExtension());

        $this->assertSame('8', $twig->render('t'));
    }

    public function testANodeClass(): void
    {
        $twig = self::env(['t' => '{{ constant_time(1) }}']);
        $twig->addFunction(new TwigFunction('constant_time', null, ['node_class' => FixedExpression::class]));

        $this->assertSame('fixed', $twig->render('t'));
    }

    public function testAParserCallable(): void
    {
        $twig = self::env(['t' => '{{ line() }}|{{ "a"|upper }}']);
        $twig->addFunction(new TwigFunction('line', null, [
            'parser_callable' => static fn (Parser $parser, Node $node, Node $args, int $line) => new ConstantExpression('line '.$line, $line),
        ]));

        $this->assertSame('line 1|A', $twig->render('t'));
    }

    public function testACallbackMayGiveAParserCallable(): void
    {
        $twig = self::env(['t' => '{{ late() }}']);
        $twig->registerUndefinedFunctionCallback(static fn (string $name) => new TwigFunction($name, null, [
            'parser_callable' => static fn (Parser $parser, Node $node, Node $args, int $line) => new ConstantExpression($name, $line),
        ]));

        $this->assertSame('late', $twig->render('t'));
    }

    /** Only the callback knows that the templates need PHP, which can be after they have started. */
    public static function lateCallables(): iterable
    {
        $late = '{{ late() }}{{ v }}';
        $layout = '[{% block b %}{{ late() }}{% endblock %}]';
        yield 'include' => ["{% include 'i' %}", $late, 'fixedV'];
        yield 'include of a computed name' => ["{% for v in 1..2 %}{% include n ~ '' %}{% endfor %}", $late, 'fixed1fixed2'];
        yield 'function include' => ["{{ include(n ~ '', {v: '<'}) }}", $late, 'fixed&lt;'];
        yield 'extends' => ["{% extends 'i' %}{% block b %}{{ v }}{{ parent() }}{% endblock %}", $layout, '[Vfixed]'];
        yield 'extends a computed name' => ["{% extends n ~ '' %}{% block b %}{{ v }}{{ parent() }}{% endblock %}", $layout, '[Vfixed]'];
        yield 'embed' => ["a{% embed n ~ '' %}{% block b %}1{% embed n ~ '' %}{% block b %}{{ v }}{% endblock %}{% endembed %}{% endblock %}{% endembed %}", $layout, 'a[1[V]]'];
        yield 'embed that may be missing' => ["a{% embed n ~ '' ignore missing %}{% endembed %}", $layout, 'a[fixed]'];
        yield 'import' => ["{% import n ~ '' as m %}{{ m.f(v) }}{{ m.g is defined ? 1 : 0 }}", '{% macro f(a) %}{{ late() }}{{ a }}{% endmacro %}', 'fixedV0'];
        yield 'use' => ["{% use 'i' %}{{ block('b') }}", '{% block b %}{{ late() }}{% endblock %}', 'fixed'];
        yield 'block of a computed name' => ["{{ block('b', n ~ '') }}{{ block('c', n ~ '') is defined ? 1 : 0 }}", $layout, 'fixed0'];
    }

    private static function lateEnv(array $templates): Environment
    {
        $twig = self::env($templates);
        $twig->registerUndefinedFunctionCallback(static fn (string $name) => 'late' === $name ? new TwigFunction($name, null, ['node_class' => FixedExpression::class]) : false);

        return $twig;
    }

    #[DataProvider('lateCallables')]
    public function testACallbackMayGiveANodeClassAtAnyTime(string $template, string $other, string $expected): void
    {
        $context = ['n' => 'i', 'v' => 'V'];

        $this->assertSame($expected, self::lateEnv(['t' => $template, 'i' => $other])->render('t', $context));
        $this->assertSame($expected, implode('', iterator_to_array(self::lateEnv(['t' => $template, 'i' => $other])->load('t')->stream($context), false)));
        $this->assertSame($expected, self::lateEnv(['i' => $other])->createTemplate($template)->render($context));
    }

    /** The template of a sandbox stays in it, no matter which engine runs it. */
    public static function sandboxedTemplates(): iterable
    {
        yield 'include' => ["{% include n ~ '' %}", "{{ late() }}{{ 'a'|upper }}"];
        yield 'extends' => ["{% extends n ~ '' %}", "{{ late() }}{{ 'a'|upper }}"];
        yield 'embed' => ["{% embed n ~ '' %}{% endembed %}", "{{ late() }}{{ 'a'|upper }}"];
        yield 'macro' => ["{% import n ~ '' as m %}{{ m.f() }}", "{% macro f() %}{{ late() }}{{ 'a'|upper }}{% endmacro %}"];
        yield 'block' => ["{{ block('b', n ~ '') }}", "{% block b %}{{ late() }}{{ 'a'|upper }}{% endblock %}"];
        yield 'unwrap' => ['{{ unwrap() }}', "{{ 'a'|upper }}"];
    }

    #[DataProvider('sandboxedTemplates')]
    public function testASandboxHoldsForTemplatesCompiledToPhp(string $template, string $other): void
    {
        $twig = self::lateEnv(['t' => "{% sandbox %}{% include 's' %}{% endsandbox %}", 's' => $template, 'i' => $other, 'after' => "{{ 'a'|upper }}"]);
        $policy = new SecurityPolicy(['include', 'extends', 'embed', 'import', 'macro', 'block'], ['escape'], [], [], ['late', 'block', 'unwrap']);
        $twig->addExtension(new SandboxExtension($policy));
        $twig->addFunction(new TwigFunction('unwrap', static fn (): string => $twig->load('i')->unwrap()->render([])));
        set_error_handler(static fn (): bool => true, \E_USER_DEPRECATED);
        try {
            $twig->render('t', ['n' => 'i']);
            $this->fail('The filter "upper" is not allowed.');
        } catch (SecurityNotAllowedFilterError $error) {
            $this->assertSame('upper', $error->getFilterName());
        } finally {
            restore_error_handler();
        }

        // The section has ended, although it failed.
        $this->assertSame('A', $twig->render('after'));
    }

    public function testErrorsKnowTheLine(): void
    {
        $twig = self::env(['t' => "\n{% shout %}\n{{ 1 // 0 }}{% endshout %}"]);
        $twig->addExtension(new ShoutExtension());

        try {
            $twig->render('t');
            $this->fail();
        } catch (RuntimeError $error) {
            $this->assertSame(3, $error->getTemplateLine());
            $this->assertSame('t', $error->getSourceContext()->getName());
            $this->assertInstanceOf(\DivisionByZeroError::class, $error->getPrevious());
        }
    }

    public function testSettingsOfTheCoreExtensionAreShared(): void
    {
        $twig = self::env(['t' => '{% shout %}{{ 1234.5|number_format }} {{ date|date }}{% endshout %}']);
        $twig->addExtension(new ShoutExtension());
        $core = $twig->getExtension(\Shopware\PHPExtension\Twig\Extension\CoreExtension::class);
        $core->setNumberFormat(2, ',', '.');
        $core->setTimezone('Asia/Tokyo');
        $core->setDateFormat('H:i e');

        $this->assertSame('1.234,50 09:00 ASIA/TOKYO', $twig->render('t', ['date' => new \DateTime('2020-01-01 00:00 UTC')]));
    }

    public function testTheSandboxHoldsWithOwnTags(): void
    {
        $twig = self::env(['t' => '{% shout %}{{ "a"|upper }}{% endshout %}']);
        $twig->addExtension(new ShoutExtension());
        $twig->addExtension(new SandboxExtension(new SecurityPolicy(['shout']), true));

        $this->expectException(SecurityNotAllowedFilterError::class);
        $twig->render('t');
    }

    public function testTheStepsOfTheCompiler(): void
    {
        $twig = self::env(['t' => 'a{{ b }}']);
        $source = new Source('a{{ b }}', 't');
        $stream = $twig->tokenize($source);

        $this->assertSame(['TEXT_TYPE(a)', 'VAR_START_TYPE()', 'NAME_TYPE(b)', 'VAR_END_TYPE()', 'EOF_TYPE()'], explode("\n", (string) $stream));

        $module = $twig->parse($stream);
        $this->assertInstanceOf(ModuleNode::class, $module);
        $this->assertStringContainsString('class '.$twig->getTemplateClass('t').' extends Template', $twig->compile($module));
        $this->assertSame($twig->compileSource($source), $twig->compile($twig->parse($twig->tokenize($source))));
    }

    public function testDeprecationsAreReported(): void
    {
        $twig = self::env(['t' => "{% deprecated 'old' package='a/b' version='1.1' %}\n{% deprecated 'older' %}{% shout %}{{ 'a'|raw }}{% endshout %}"]);
        $twig->addExtension(new ShoutExtension());
        $messages = [];
        set_error_handler(static function (int $type, string $message) use (&$messages): bool {
            $messages[] = $message;

            return true;
        });
        try {
            $this->assertSame('A', $twig->render('t'));
        } finally {
            restore_error_handler();
        }

        $this->assertSame(['Since a/b 1.1: old in "t" at line 1.', 'older in "t" at line 2.'], $messages);
    }

    public function testAnOwnCompiler(): void
    {
        $twig = self::env(['t' => 'a']);
        $twig->setCompiler(new class($twig) extends Compiler {
            public function string(string $value): static
            {
                return parent::string('a' === $value ? 'own' : $value);
            }
        });

        $this->assertSame('own', $twig->render('t'));
    }

    public function testATemplateAsAnObject(): void
    {
        $twig = self::env(self::TEMPLATES);
        $template = $twig->load('part')->unwrap($twig);

        $this->assertInstanceOf(Template::class, $template);
        $this->assertInstanceOf($twig->getTemplateClass('part'), $template);
        $this->assertSame('A', $template->render(['name' => 'a']));
        $this->assertSame('B', (new TemplateWrapper($twig, $template))->render(['name' => 'b']));
        $this->assertSame('c!', $twig->createTemplate('{{ c }}!')->unwrap($twig)->render(['c' => 'c']));
    }

    public function testLoadGivesTheSameObject(): void
    {
        $twig = self::env(self::TEMPLATES);

        $this->assertSame($twig->load('part'), $twig->load('part'));
        $this->assertNotSame($twig->load('part'), $twig->load('base'));
    }

    public function testBuiltInFiltersAreListed(): void
    {
        $twig = self::env([]);

        $this->assertInstanceOf(TwigFilter::class, $twig->getFilter('upper'));
        $this->assertNull($twig->getFilter('nothing'));
        $this->assertArrayHasKey('escape', $twig->getFilters());
        $this->assertArrayHasKey('range', $twig->getFunctions());
        $this->assertArrayHasKey('even', $twig->getTests());
        $this->assertArrayHasKey('for', $twig->getTokenParsers());
    }

    public function testCompiledTemplatesAreWrittenToTheCache(): void
    {
        $dir = sys_get_temp_dir().'/twig-compiler-test-'.bin2hex(random_bytes(6));
        mkdir($dir);
        file_put_contents($dir.'/t.twig', '{% shout %}first{% endshout %}');
        try {
            foreach ([$dir.'/cache', new FilesystemCache($dir.'/cache')] as $cache) {
                $twig = new Environment(new FilesystemLoader($dir), ['cache' => $cache]);
                $twig->addExtension(new ShoutExtension());
                $this->assertSame('FIRST', $twig->render('t.twig'));
                $this->assertSame($cache, $twig->getCache());
                $this->assertCount(1, glob($dir.'/cache/*/*.php'));
            }
            $twig->removeCache('t.twig');
            $this->assertCount(0, glob($dir.'/cache/*/*.php'));
        } finally {
            array_map(unlink(...), glob($dir.'/cache/*/*.php'));
            array_map(rmdir(...), glob($dir.'/cache/*'));
            @rmdir($dir.'/cache');
            unlink($dir.'/t.twig');
            rmdir($dir);
        }
    }
}

final class ShoutExtension extends AbstractExtension
{
    public function getTokenParsers(): array
    {
        return [new ShoutTokenParser()];
    }
}

final class ShoutTokenParser extends AbstractTokenParser
{
    public function parse(Token $token): Node
    {
        $stream = $this->parser->getStream();
        $stream->expect(Token::BLOCK_END_TYPE);
        $body = $this->parser->subparse(static fn (Token $token) => $token->test('endshout'), true);
        $stream->expect(Token::BLOCK_END_TYPE);

        return new ShoutNode(['body' => $body], [], $token->getLine());
    }

    public function getTag(): string
    {
        return 'shout';
    }
}

#[\Shopware\PHPExtension\Twig\Attribute\YieldReady]
final class ShoutNode extends Node
{
    public function compile(Compiler $compiler): void
    {
        $compiler->addDebugInfo($this)
            ->write('$parts = (function () use (&$context, $macros, $blocks) {')->raw("\n")
            ->subcompile($this->getNode('body'))
            ->write("yield from [];\n})();\n")
            ->write("yield strtoupper(implode('', iterator_to_array(\$parts, false)));\n");
    }
}

final class BracketVisitor implements NodeVisitorInterface
{
    public function enterNode(Node $node, Environment $env): Node
    {
        return $node;
    }

    public function leaveNode(Node $node, Environment $env): ?Node
    {
        return $node instanceof TextNode ? new TextNode('['.$node->getAttribute('data').']', $node->getTemplateLine()) : $node;
    }

    public function getPriority(): int
    {
        return 0;
    }
}

final class PlusExtension extends AbstractExtension
{
    public function getExpressionParsers(): array
    {
        return [new BinaryOperatorExpressionParser(PlusBinary::class, 'plus', 30)];
    }
}

final class PlusBinary extends AbstractBinary
{
    public function operator(Compiler $compiler): Compiler
    {
        return $compiler->raw('+');
    }
}

final class FixedExpression extends FunctionExpression
{
    public function compile(Compiler $compiler): void
    {
        $compiler->string('fixed');
    }
}
