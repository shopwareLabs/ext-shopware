<?php

declare(strict_types=1);

namespace Shopware\PHPExtension\Tests\Twig;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Shopware\PHPExtension\Twig\Environment;
use Shopware\PHPExtension\Twig\Extension\SandboxExtension;
use Shopware\PHPExtension\Twig\Loader\ArrayLoader;
use Shopware\PHPExtension\Twig\Sandbox\SecurityNotAllowedFilterError;
use Shopware\PHPExtension\Twig\Sandbox\SecurityPolicy;
use Shopware\PHPExtension\Twig\TwigFunction;

/** The choice between the native engine and templates that are compiled to PHP. */
final class NativeOptionTest extends TestCase
{
    public function testOnlyTheOptionChangesTheEngine(): void
    {
        $templates = ['t' => '{% for i in 1..3 %}{{ loop.index }}{{ x|e }}{% endfor %}'];
        $native = new Environment(new ArrayLoader($templates));
        $compiled = new Environment(new ArrayLoader($templates), ['native' => false]);

        $this->assertSame('1&amp;2&amp;3&amp;', $native->render('t', ['x' => '&']));
        $this->assertFalse(class_exists($native->getTemplateClass('t'), false));

        $this->assertSame('1&amp;2&amp;3&amp;', $compiled->render('t', ['x' => '&']));
        $this->assertTrue(class_exists($compiled->getTemplateClass('t'), false));
    }

    public static function sandboxes(): iterable
    {
        yield 'policy' => [static fn () => new SecurityPolicy()];
        yield 'extension' => [static fn () => new SandboxExtension(new SecurityPolicy(), true)];
        yield 'array' => [static fn () => ['filters' => ['lower']]];
        yield 'array with a policy' => [static fn () => ['policy' => new SecurityPolicy()]];
    }

    #[DataProvider('sandboxes')]
    public function testTheSandboxOptionHoldsForCompiledTemplates(\Closure $sandbox): void
    {
        $twig = new Environment(new ArrayLoader(['t' => '{{ "a"|upper }}']), ['native' => false, 'sandbox' => $sandbox()]);

        $this->expectException(SecurityNotAllowedFilterError::class);
        $twig->render('t');
    }

    #[DataProvider('sandboxes')]
    public function testTheSandboxOptionHoldsForStringTemplates(\Closure $sandbox): void
    {
        $twig = new Environment(new ArrayLoader([]), ['native' => false, 'sandbox' => $sandbox()]);

        $this->expectException(SecurityNotAllowedFilterError::class);
        $twig->createTemplate('{{ "a"|upper }}')->render();
    }

    #[DataProvider('sandboxes')]
    public function testTheSandboxOptionHoldsForUnwrappedTemplates(\Closure $sandbox): void
    {
        $twig = new Environment(new ArrayLoader(['t' => '{{ "a"|upper }}']), ['sandbox' => $sandbox()]);
        $template = $twig->load('t')->unwrap($twig);

        $this->expectException(SecurityNotAllowedFilterError::class);
        $template->render([]);
    }

    public function testASandboxThatIsOffStaysOff(): void
    {
        $twig = new Environment(new ArrayLoader(['t' => '{{ "a"|upper }}']), ['native' => false, 'sandbox' => ['sandboxed' => false]]);

        $this->assertSame('A', $twig->render('t'));
    }

    /** The option has a sandbox of its own, which templates compiled to PHP have to share. */
    public function testTheTagTurnsTheSandboxOnForUnwrappedTemplates(): void
    {
        $twig = new Environment(new ArrayLoader([
            't' => '{{ unwrap() }}{% sandbox %}{% include "s" %}{% endsandbox %}',
            's' => '{{ unwrap() }}',
            'i' => '{{ "a"|upper }}',
        ]), ['sandbox' => ['policy' => new SecurityPolicy([], ['escape'], [], [], ['unwrap']), 'sandboxed' => false]]);
        $twig->addFunction(new TwigFunction('unwrap', static fn (): string => $twig->load('i')->unwrap()->render([])));

        $this->assertSame('A', $twig->load('i')->unwrap()->render([]));
        $this->expectException(SecurityNotAllowedFilterError::class);
        $this->expectExceptionMessage('Filter "upper" is not allowed in "i" at line 1.');
        $twig->render('t');
    }
}
