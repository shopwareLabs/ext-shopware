<?php

declare(strict_types=1);

namespace Shopware\PHPExtension\Tests\Twig;

use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;
use Shopware\PHPExtension\Twig\Environment;
use Shopware\PHPExtension\Twig\Loader\ArrayLoader;
use Shopware\PHPExtension\Twig\TwigFilter;
use Shopware\PHPExtension\Twig\TwigFunction;

final class NeedsContextTest extends TestCase
{
    #[TestDox('the context variable was visible')]
    public function testNeedsContextReceivesAssignedVariable(): void
    {
        $seen = null;
        $plainArg = null;
        $filterSeen = null;
        $filterValue = null;
        $twig = new Environment(new ArrayLoader([
            'page.twig' => "{% set title = 'Ada' %}{{ see() }}{{ plain(1) }}{{ 'X'|see_filter }}{{ 'ab'|plain_filter }}",
        ]), ['autoescape' => false]);
        $twig->addFunction(new TwigFunction('see', function ($context) use (&$seen) {
            $seen = is_array($context) ? ($context['title'] ?? null) : null;

            return 'OK';
        }, ['needs_context' => true]));
        $twig->addFunction(new TwigFunction('plain', function ($value) use (&$plainArg) {
            $plainArg = $value;

            return is_array($value) ? 'CONTEXT' : 'ARG'.$value;
        }));
        $twig->addFilter(new TwigFilter('see_filter', function ($context, $value) use (&$filterSeen) {
            $filterSeen = is_array($context) ? ($context['title'] ?? null) : null;

            return $value;
        }, ['needs_context' => true]));
        $twig->addFilter(new TwigFilter('plain_filter', function ($value) use (&$filterValue) {
            $filterValue = $value;

            return is_array($value) ? 'BAD' : strtoupper((string) $value);
        }));

        $this->assertSame('OKARG1XAB', $twig->render('page.twig'));
        $this->assertSame('Ada', $seen);
        $this->assertSame(1, $plainArg);
        $this->assertSame('Ada', $filterSeen);
        $this->assertSame('ab', $filterValue);
    }
}
