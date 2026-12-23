<?php

declare(strict_types=1);

namespace Shopware\PHPExtension\Tests\Twig;

use PHPUnit\Framework\TestCase;
use Shopware\PHPExtension\Twig\Environment;
use Shopware\PHPExtension\Twig\Error\LoaderError;
use Shopware\PHPExtension\Twig\Loader\ArrayLoader;

final class SwIncludeTest extends TestCase
{
    public function testConstantNameSelectsLaterNamespace(): void
    {
        $twig = $this->environment([
            '@Storefront/storefront/box.html.twig' => 'storefront-box',
            '@Theme/storefront/box.html.twig' => 'theme-box',
            '@Plugin/storefront/use-box.html.twig' => "{% sw_include '@Storefront/storefront/box.html.twig' %}",
            '@Plugin/storefront/plain-include.html.twig' => "{% include '@Storefront/storefront/box.html.twig' %}",
        ]);

        $this->assertSame('theme-box', $twig->render('@Plugin/storefront/use-box.html.twig'));
        $this->assertSame('storefront-box', $twig->render('@Plugin/storefront/plain-include.html.twig'));
    }

    public function testOriginalNameWhenNoOverrideExists(): void
    {
        $twig = $this->environment([
            '@Storefront/storefront/only-store.html.twig' => 'only-store',
            '@Plugin/storefront/use-only.html.twig' => "{% sw_include '@Storefront/storefront/only-store.html.twig' %}",
        ]);

        $this->assertSame('only-store', $twig->render('@Plugin/storefront/use-only.html.twig'));
    }

    public function testIgnoreMissingRendersEmpty(): void
    {
        $twig = $this->environment([
            '@Plugin/storefront/miss.html.twig' => "{% sw_include '@Storefront/storefront/missing.html.twig' ignore missing %}OK",
        ]);

        $this->assertSame('OK', $twig->render('@Plugin/storefront/miss.html.twig'));
    }

    public function testWithAndOnly(): void
    {
        $twig = $this->environment([
            '@Storefront/storefront/echo.html.twig' => '{{ name }}|{{ extra }}',
            '@Theme/storefront/echo.html.twig' => 'theme-{{ name }}|{{ extra }}',
            '@Plugin/storefront/only.html.twig' => "{% sw_include '@Storefront/storefront/echo.html.twig' with { name: 'Ada' } only %}",
            '@Plugin/storefront/with.html.twig' => "{% sw_include '@Storefront/storefront/echo.html.twig' with { name: 'Ada' } %}",
        ]);
        $context = ['name' => 'Zoe', 'extra' => 'OUT'];

        $this->assertSame('theme-Ada|', $twig->render('@Plugin/storefront/only.html.twig', $context));
        $this->assertSame('theme-Ada|OUT', $twig->render('@Plugin/storefront/with.html.twig', $context));
    }

    public function testRuntimeNameExpression(): void
    {
        $twig = $this->environment([
            '@Storefront/storefront/box.html.twig' => 'storefront-box',
            '@Theme/storefront/box.html.twig' => 'theme-box',
            '@Plugin/storefront/dynamic.html.twig' => "{% set n = '@Storefront/storefront/box.html.twig' %}{% sw_include n %}",
        ]);

        $this->assertSame('theme-box', $twig->render('@Plugin/storefront/dynamic.html.twig'));
    }

    public function testFunctionForOneName(): void
    {
        $twig = $this->environment([
            '@Storefront/storefront/box.html.twig' => 'storefront-box',
            '@Theme/storefront/box.html.twig' => 'theme-box',
            '@Storefront/storefront/echo.html.twig' => '{{ name }}|{{ extra }}',
            '@Theme/storefront/echo.html.twig' => 'theme-{{ name }}|{{ extra }}',
            '@Plugin/storefront/fn.html.twig' => "{{ sw_include('@Storefront/storefront/box.html.twig') }}",
            '@Plugin/storefront/ctx.html.twig' => "{{ sw_include('@Storefront/storefront/echo.html.twig', { name: 'Ada' }, false) }}",
            '@Plugin/storefront/fn-miss.html.twig' => "{{ sw_include('@Storefront/storefront/missing.html.twig', ignore_missing=true) }}X",
        ]);

        $this->assertSame('theme-box', $twig->render('@Plugin/storefront/fn.html.twig'));
        $this->assertSame('theme-Ada|', $twig->render('@Plugin/storefront/ctx.html.twig', ['extra' => 'OUT', 'name' => 'Zoe']));
        $this->assertSame('X', $twig->render('@Plugin/storefront/fn-miss.html.twig'));
    }

    public function testFunctionForAListOfNames(): void
    {
        $twig = $this->environment([
            '@Storefront/storefront/box.html.twig' => 'storefront-box',
            '@Theme/storefront/box.html.twig' => 'theme-box',
            '@Storefront/storefront/only-store.html.twig' => 'only-store',
            '@Plugin/storefront/list.html.twig' => "{{ sw_include(['@Storefront/storefront/box.html.twig', '@Storefront/storefront/only-store.html.twig']) }}",
        ]);

        $this->assertSame('theme-box', $twig->render('@Plugin/storefront/list.html.twig'));
    }

    public function testMissingNameWithoutIgnoreFails(): void
    {
        $twig = $this->environment([
            '@Plugin/storefront/bad.html.twig' => "{% sw_include '@Storefront/storefront/missing.html.twig' %}",
        ]);

        $this->expectException(LoaderError::class);
        $twig->render('@Plugin/storefront/bad.html.twig');
    }

    /**
     * @param array<string, string> $templates
     * @param list<string> $hierarchy
     */
    private function environment(array $templates, array $hierarchy = ['Storefront', 'Theme']): Environment
    {
        return new Environment(new ArrayLoader($templates), [
            'autoescape' => false,
            'template_hierarchy' => $hierarchy,
        ]);
    }
}
