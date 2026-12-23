<?php

declare(strict_types=1);

namespace Shopware\PHPExtension\Tests\Twig;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Shopware\PHPExtension\Twig\Environment;
use Shopware\PHPExtension\Twig\Error\LoaderError;
use Shopware\PHPExtension\Twig\Loader\ChainLoader;
use Shopware\PHPExtension\Twig\Loader\ArrayLoader;
use Shopware\PHPExtension\Twig\Loader\FilesystemLoader;

/** The paths and namespaces of `FilesystemLoader`, as twig/twig has them. */
final class NamespaceTest extends TestCase
{
    private static string $root;

    public static function setUpBeforeClass(): void
    {
        self::$root = sys_get_temp_dir().'/twig-namespaces-'.bin2hex(random_bytes(6));
        foreach ([
            'main/index.twig' => 'main',
            'main/page.twig' => '{% extends "@Shop/base.twig" %}{% block a %}{{ include("@Shop/part.twig") }}{% endblock %}',
            'main/self.twig' => '{{ _self }}',
            'shop/base.twig' => '<{% block a %}{% endblock %}>',
            'shop/part.twig' => 'shop part',
            'theme/part.twig' => 'theme part',
            'theme/dir/x.twig' => 'x',
        ] as $file => $code) {
            @mkdir(\dirname(self::$root."/$file"), 0o777, true);
            file_put_contents(self::$root."/$file", $code);
        }
    }

    public static function tearDownAfterClass(): void
    {
        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(self::$root, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($files as $file) {
            $file->isDir() ? rmdir((string) $file) : unlink((string) $file);
        }
        rmdir(self::$root);
    }

    private static function loader(): FilesystemLoader
    {
        $loader = new FilesystemLoader(self::$root.'/main');
        $loader->addPath(self::$root.'/shop', 'Shop');

        return $loader;
    }

    public function testNamespaces(): void
    {
        $loader = self::loader();
        $twig = new Environment($loader);
        self::assertSame('main', $twig->render('index.twig'));
        self::assertSame('main', $twig->render('@__main__/index.twig'));
        self::assertSame('<shop part>', $twig->render('page.twig'));
        self::assertSame('self.twig', $twig->render('@__main__/self.twig'));
        self::assertTrue($loader->exists('@Shop/part.twig'));
        self::assertFalse($loader->exists('@Shop/index.twig'));
        self::assertFalse($loader->exists('@Other/index.twig'));
        self::assertSame(['__main__', 'Shop'], $loader->getNamespaces());
        self::assertSame([self::$root.'/main'], $loader->getPaths());
        self::assertSame([self::$root.'/shop'], $loader->getPaths('Shop'));
        self::assertSame([], $loader->getPaths('Other'));
        self::assertSame(self::$root.'/shop/part.twig', $loader->getSourceContext('@Shop/part.twig')->getPath());
        self::assertTrue($loader->isFresh('@Shop/part.twig', time() + 1));
    }

    public function testOrderOfPaths(): void
    {
        $loader = self::loader();
        $loader->addPath(self::$root.'/theme/', 'Shop');
        self::assertSame('shop part', (new Environment($loader))->render('@Shop/part.twig'));

        $loader = self::loader();
        $loader->prependPath(self::$root.'/theme', 'Shop');
        self::assertSame([self::$root.'/theme', self::$root.'/shop'], $loader->getPaths('Shop'));
        self::assertSame('<theme part>', (new Environment($loader))->render('page.twig'));

        $loader->setPaths([self::$root.'/shop', self::$root.'/theme'], 'Shop');
        self::assertSame('<shop part>', (new Environment($loader))->render('page.twig'));
        $loader->setPaths(self::$root.'/theme');
        self::assertSame('x', (new Environment($loader))->render('dir//x.twig'));

        $loader = new FilesystemLoader();
        $loader->prependPath(self::$root.'/theme', 'New');
        self::assertSame('theme part', (new Environment($loader))->render('@New/part.twig'));
    }

    public function testRootPath(): void
    {
        $loader = new FilesystemLoader(['main', 'theme'], self::$root);
        $loader->addPath('shop', 'Shop');
        self::assertSame('<shop part>', (new Environment($loader))->render('page.twig'));
        self::assertSame('theme part', (new Environment($loader))->render('part.twig'));
        self::assertSame(['main', 'theme'], $loader->getPaths());
        // Does not depend on where the application is.
        self::assertSame('shop/part.twig', $loader->getCacheKey('@Shop/part.twig'));
    }

    public function testChain(): void
    {
        $twig = new Environment(new ChainLoader([new ArrayLoader(['@Shop/part.twig' => 'array']), self::loader()]));
        self::assertSame('<array>', $twig->render('page.twig'));
    }

    /** @return iterable<string, array{\Closure(FilesystemLoader): mixed, string}> */
    public static function errors(): iterable
    {
        yield 'missing' => [static fn ($l) => $l->getSourceContext('@Shop/no.twig'), 'Unable to find template "@Shop/no.twig" (looked into: ROOT/shop).'];
        yield 'missing in main' => [static fn ($l) => $l->getSourceContext('no.twig'), 'Unable to find template "no.twig" (looked into: ROOT/main).'];
        yield 'unknown namespace' => [static fn ($l) => $l->getSourceContext('@No/a.twig'), 'There are no registered paths for namespace "No".'];
        yield 'malformed' => [static fn ($l) => $l->getSourceContext('@Shop'), 'Malformed namespaced template name "@Shop" (expecting "@namespace/template_name").'];
        yield 'outside' => [static fn ($l) => $l->getSourceContext('@Shop/../main/index.twig'), 'Looks like you try to load a template outside configured directories (@Shop/../main/index.twig).'];
        yield 'NUL' => [static fn ($l) => $l->getSourceContext("@Shop/a\0"), 'A template name cannot contain NUL bytes.'];
        yield 'missing directory' => [static fn ($l) => $l->addPath(self::$root.'/no', 'Shop'), 'The "ROOT/no" directory does not exist'];
        yield 'missing directory first' => [static fn ($l) => $l->prependPath(self::$root.'/no', 'Shop'), 'The "ROOT/no" directory does not exist'];
    }

    /** @param \Closure(FilesystemLoader): mixed $action */
    #[DataProvider('errors')]
    public function testErrors(\Closure $action, string $message): void
    {
        $this->expectException(LoaderError::class);
        $this->expectExceptionMessage(str_replace('ROOT', self::$root, $message));
        $action(self::loader());
    }
}
