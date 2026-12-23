<?php

declare(strict_types=1);

namespace Shopware\PHPExtension\Tests\Twig;

use PHPUnit\Framework\TestCase;
use Shopware\PHPExtension\Twig\Environment;
use Shopware\PHPExtension\Twig\Error\RuntimeError;
use Shopware\PHPExtension\Twig\Error\SyntaxError;
use Shopware\PHPExtension\Twig\Loader\ArrayLoader;
use Shopware\PHPExtension\Twig\TwigFunction;

final class ErrorsNestedTest extends TestCase
{
    public function testIncludedTemplateSyntaxErrorNamesThatTemplate(): void
    {
        $twig = new Environment(new ArrayLoader([
            'ok.twig' => '{{ missing }}',
            'bad.twig' => '{% if %}',
            'use.twig' => "{% include 'bad.twig' %}",
        ]), [
            'autoescape' => false,
            'strict_variables' => true,
        ]);
        try {
            $twig->render('ok.twig');
            $this->fail('expected a runtime error');
        } catch (RuntimeError $e) {
            $this->assertStringContainsString('ok.twig', $e->getMessage());
        }
        try {
            $twig->render('use.twig');
            $this->fail('expected the included template to fail');
        } catch (SyntaxError $e) {
            $this->assertStringContainsString('bad.twig', $e->getMessage());
            $this->assertStringContainsString('line 1', $e->getMessage());
            $this->assertStringNotContainsString('ok.twig', $e->getMessage());
        }
    }

    public function testUnclosedTagsNameTheTemplateAndLine(): void
    {
        $twig = new Environment(new ArrayLoader([]), ['autoescape' => false]);
        foreach (['{{ name', '{% if true'] as $source) {
            try {
                $twig->createTemplate($source, 'page.twig');
                $this->fail('expected a syntax error');
            } catch (SyntaxError $e) {
                $this->assertMatchesRegularExpression('/ in "page\.twig \(string template \w+\)" at line 1/', $e->getMessage());
            }
        }
        try {
            $twig->createTemplate('{% block %}', 'page.twig');
            $this->fail('expected a syntax error');
        } catch (SyntaxError $e) {
            $this->assertStringContainsString('page.twig', $e->getMessage());
            $this->assertStringContainsString('line 1', $e->getMessage());
        }
    }

    public function testSyntaxErrorNamesTheTemplateAndLine(): void
    {
        $twig = new Environment(new ArrayLoader([]), ['autoescape' => false]);
        try {
            $twig->createTemplate("{% if %}\n", 'page.twig');
            $this->fail('expected a syntax error');
        } catch (SyntaxError $e) {
            $this->assertStringContainsString('page.twig', $e->getMessage());
            $this->assertStringContainsString('line 1', $e->getMessage());
        }
    }

    public function testRuntimeErrorNamesTheTemplateAndLine(): void
    {
        $twig = new Environment(new ArrayLoader([
            'page.twig' => "hello\n{{ missing }}",
        ]), [
            'autoescape' => false,
            'strict_variables' => true,
        ]);
        try {
            $twig->render('page.twig');
            $this->fail('expected a runtime error');
        } catch (RuntimeError $e) {
            $this->assertStringContainsString('page.twig', $e->getMessage());
            $this->assertStringContainsString('line 2', $e->getMessage());
        }
    }

    public function testNestedRenderReturnsInnerTextAndOuterContinues(): void
    {
        $twig = new Environment(new ArrayLoader([
            'outer.twig' => 'BEFORE{{ nest() }}{{ mark() }}AFTER',
            'inner.twig' => 'INNER',
        ]), ['autoescape' => false]);
        $twig->addFunction(new TwigFunction('nest', function (array $context) use ($twig) {
            if (($context['title'] ?? '') !== 'Ada') {
                return 'NOCTX';
            }

            return $twig->render('inner.twig');
        }, ['needs_context' => true]));
        $twig->addFunction(new TwigFunction('mark', function (array $context) {
            return $context['title'] ?? 'MISSING';
        }, ['needs_context' => true]));

        $this->assertSame('BEFOREINNERAdaAFTER', $twig->render('outer.twig', ['title' => 'Ada']));
    }
}
