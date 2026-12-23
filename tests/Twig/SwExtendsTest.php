<?php

declare(strict_types=1);

namespace Shopware\PHPExtension\Tests\Twig;

use PHPUnit\Framework\TestCase;
use Shopware\PHPExtension\Twig\Environment;
use Shopware\PHPExtension\Twig\Loader\ArrayLoader;

final class SwExtendsTest extends TestCase
{
    public function testStringExtendsSelectsLaterNamespace(): void
    {
        $twig = $this->environment([
            '@Storefront/storefront/page.html.twig' => '{% block content %}STORE{% endblock %}',
            '@Theme/storefront/page.html.twig' => '{% block content %}THEME{% endblock %}',
            '@Plugin/storefront/child.html.twig' => "{% sw_extends '@Storefront/storefront/page.html.twig' %}{% block content %}{{ parent() }}+CHILD{% endblock %}",
        ]);

        $this->assertSame('THEME+CHILD', $twig->render('@Plugin/storefront/child.html.twig'));
    }

    public function testMappingExtendsSelectsLaterNamespace(): void
    {
        $twig = $this->environment([
            '@Storefront/storefront/page.html.twig' => '{% block content %}STORE{% endblock %}',
            '@Theme/storefront/page.html.twig' => '{% block content %}THEME{% endblock %}',
            '@Plugin/storefront/child.html.twig' => "{% sw_extends { template: '@Storefront/storefront/page.html.twig', scopes: ['default'] } %}{% block content %}{{ parent() }}+CHILD{% endblock %}",
        ]);

        $this->assertSame('THEME+CHILD', $twig->render('@Plugin/storefront/child.html.twig'));
    }

    public function testExtendingItsOwnPathSkipsItsNamespace(): void
    {
        $twig = $this->environment([
            '@Storefront/storefront/base.html.twig' => '{% block content %}STORE{% endblock %}',
            '@Theme/storefront/base.html.twig' => "{% sw_extends '@Storefront/storefront/base.html.twig' %}{% block content %}{{ parent() }}+THEME{% endblock %}",
        ]);

        $this->assertSame('STORE+THEME', $twig->render('@Theme/storefront/base.html.twig'));
    }

    public function testNonOverlappingScopesSkipTheBody(): void
    {
        $twig = $this->environment([
            '@Storefront/storefront/base.html.twig' => '{% block content %}STORE{% endblock %}',
            '@Theme/storefront/base.html.twig' => '{% block content %}THEME{% endblock %}',
            '@Plugin/storefront/skip.html.twig' => "{% sw_extends { template: '@Storefront/storefront/base.html.twig', scopes: ['other'] } %}SHOULD-NOT{% if %}",
        ], ['Storefront', 'Theme'], ['default']);

        $this->assertSame('THEME', $twig->render('@Plugin/storefront/skip.html.twig'));
    }

    public function testStringExtendsDefaultsToTheDefaultScope(): void
    {
        $twig = $this->environment([
            '@Storefront/storefront/page.html.twig' => '{% block content %}STORE{% endblock %}',
            '@Plugin/storefront/skip.html.twig' => "{% sw_extends '@Storefront/storefront/page.html.twig' %}NOPE",
        ], ['Storefront'], ['storefront']);

        $this->assertSame('STORE', $twig->render('@Plugin/storefront/skip.html.twig'));
    }

    public function testOverlappingScopesRenderTheChildBody(): void
    {
        $twig = $this->environment([
            '@Storefront/storefront/page.html.twig' => '{% block content %}STORE{% endblock %}',
            '@Theme/storefront/page.html.twig' => '{% block content %}THEME{% endblock %}',
            '@Plugin/storefront/child.html.twig' => "{% sw_extends { template: '@Storefront/storefront/page.html.twig', scopes: ['storefront'] } %}{% block content %}{{ parent() }}+OK{% endblock %}",
        ], ['Storefront', 'Theme'], ['storefront']);

        $this->assertSame('THEME+OK', $twig->render('@Plugin/storefront/child.html.twig'));
    }

    public function testStorefrontSourceRendersWhenScopesDoNotOverlap(): void
    {
        $twig = $this->environment([
            '@Theme/storefront/base.html.twig' => '{% block content %}THEME{% endblock %}',
            '@Storefront/storefront/base.html.twig' => "{% sw_extends { template: '@Storefront/storefront/base.html.twig', scopes: ['other'] } %}{% block content %}{{ parent() }}+SF{% endblock %}",
        ], ['Storefront', 'Theme'], ['default']);

        $this->assertSame('THEME+SF', $twig->render('@Storefront/storefront/base.html.twig'));
    }

    public function testSamePathExtendsUsesLaterFileWhenEarlierIsMissing(): void
    {
        $twig = $this->environment([
            '@Plugin/storefront/base.html.twig' => "{% sw_extends '@Storefront/storefront/base.html.twig' %}{% block content %}{{ parent() }}+PLUGIN{% endblock %}",
            '@Theme/storefront/base.html.twig' => '{% block content %}THEME{% endblock %}',
        ], ['Storefront', 'Plugin', 'Theme']);

        $this->assertSame('THEME+PLUGIN', $twig->render('@Plugin/storefront/base.html.twig'));
    }

    public function testSamePathExtendsWalksEarlierNamespaces(): void
    {
        $twig = $this->environment([
            '@Storefront/storefront/base.html.twig' => '{% block content %}STORE{% endblock %}',
            '@Plugin/storefront/base.html.twig' => "{% sw_extends '@Storefront/storefront/base.html.twig' %}{% block content %}{{ parent() }}+PLUGIN{% endblock %}",
            '@Theme/storefront/base.html.twig' => "{% sw_extends '@Storefront/storefront/base.html.twig' %}{% block content %}{{ parent() }}+THEME{% endblock %}",
            '@Caller/storefront/use.html.twig' => "{% sw_include '@Storefront/storefront/base.html.twig' %}",
        ], ['Storefront', 'Plugin', 'Theme']);

        $this->assertSame('STORE+PLUGIN+THEME', $twig->render('@Theme/storefront/base.html.twig'));
        $this->assertSame('STORE+PLUGIN+THEME', $twig->render('@Caller/storefront/use.html.twig'));
    }

    public function testMiddleExtendsDoesNotSelectALaterFullFile(): void
    {
        $twig = $this->environment([
            '@Storefront/storefront/base.html.twig' => '{% block content %}STORE{% endblock %}',
            '@Plugin/storefront/base.html.twig' => "{% sw_extends '@Storefront/storefront/base.html.twig' %}{% block content %}{{ parent() }}+PLUGIN{% endblock %}",
            '@Theme/storefront/base.html.twig' => '{% block content %}THEMEONLY{% endblock %}',
            '@Caller/storefront/use.html.twig' => "{% sw_include '@Storefront/storefront/base.html.twig' %}",
        ], ['Storefront', 'Plugin', 'Theme']);

        $this->assertSame('STORE+PLUGIN', $twig->render('@Plugin/storefront/base.html.twig'));
        $this->assertSame('THEMEONLY', $twig->render('@Caller/storefront/use.html.twig'));
    }

    /**
     * @param array<string, string> $templates
     * @param list<string> $hierarchy
     * @param list<string>|null $scopes
     */
    private function environment(array $templates, array $hierarchy = ['Storefront', 'Theme'], ?array $scopes = null): Environment
    {
        $options = [
            'autoescape' => false,
            'template_hierarchy' => $hierarchy,
        ];
        if ($scopes !== null) {
            $options['template_scopes'] = $scopes;
        }

        return new Environment(new ArrayLoader($templates), $options);
    }
}
