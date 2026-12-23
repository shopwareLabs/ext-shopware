<?php

declare(strict_types=1);

namespace Shopware\PHPExtension\Tests\Twig;

use PHPUnit\Framework\TestCase;
use Shopware\PHPExtension\Twig\Environment;
use Shopware\PHPExtension\Twig\Loader\ArrayLoader;

final class ReturnSwBlockTest extends TestCase
{
    public function testReturnKeepsPrefixAndDropsTheExpression(): void
    {
        $twig = new Environment(new ArrayLoader([
            'stop.twig' => 'BEFORE{% return %}AFTER',
            'expr.twig' => "BEFORE{% return 'NO' %}AFTER",
        ]), ['autoescape' => false]);

        $this->assertSame('BEFORE', $twig->render('stop.twig'));
        $this->assertSame('BEFORE', $twig->render('expr.twig'));
        $this->assertStringNotContainsString('NO', $twig->render('expr.twig'));
        $this->assertStringNotContainsString('AFTER', $twig->render('stop.twig'));

        $capture = new Environment(new ArrayLoader([
            'set.twig' => 'BEFORE{% set x %}M{% return %}N{% endset %}AFTER{{ x }}',
            'apply.twig' => 'BEFORE{% apply upper %}m{% return %}n{% endapply %}AFTER',
        ]), ['autoescape' => false]);
        $this->assertSame('BEFORE', $capture->render('set.twig'));
        $this->assertSame('BEFORE', $capture->render('apply.twig'));
    }

    public function testSwBlockChildReplacesParentAndParentStillRenders(): void
    {
        $twig = new Environment(new ArrayLoader([
            'base.twig' => '{% block box %}P{% endblock %}[{{ sw_block(\'box\') }}]',
            'child.twig' => '{% extends "base.twig" %}{% block box %}C{{ parent() }}{% endblock %}',
        ]), ['autoescape' => false]);

        $this->assertSame('CP[CP]', $twig->render('child.twig'));
    }

    public function testSwBlockTemplateArgumentSelectsLaterNamespace(): void
    {
        $twig = new Environment(new ArrayLoader([
            '@Storefront/storefront/box.html.twig' => '{% block title %}STORE{% endblock %}',
            '@Theme/storefront/box.html.twig' => '{% block title %}THEME{% endblock %}',
            '@Plugin/use.html.twig' => "{{ sw_block('title', '@Storefront/storefront/box.html.twig') }}",
        ]), [
            'autoescape' => false,
            'template_hierarchy' => ['Storefront', 'Theme'],
        ]);

        $this->assertSame('THEME', $twig->render('@Plugin/use.html.twig'));
    }

    public function testSwBlockDefinedDistinguishesAMissingBlock(): void
    {
        $twig = new Environment(new ArrayLoader([
            '@Storefront/storefront/box.html.twig' => '{% block title %}STORE{% endblock %}',
            '@Theme/storefront/box.html.twig' => '{% block title %}THEME{% endblock %}',
            'page.twig' => "{{ sw_block('title', '@Storefront/storefront/box.html.twig') is defined ? 'Y' : 'N' }}{{ sw_block('missing', '@Storefront/storefront/box.html.twig') is defined ? 'Y' : 'N' }}",
        ]), [
            'autoescape' => false,
            'template_hierarchy' => ['Storefront', 'Theme'],
        ]);

        $this->assertSame('YN', $twig->render('page.twig'));
    }
}
