<?php

declare(strict_types=1);

namespace Shopware\PHPExtension\Tests\Twig;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Shopware\PHPExtension\Twig\Environment;
use Shopware\PHPExtension\Twig\Error\LoaderError;
use Shopware\PHPExtension\Twig\Loader\ArrayLoader;
use Shopware\PHPExtension\Twig\Loader\ChainLoader;
use Shopware\PHPExtension\Twig\Loader\FilesystemLoader;
use Shopware\PHPExtension\Twig\Loader\LoaderInterface;
use Shopware\PHPExtension\Twig\Source;

final class LoaderTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir().'/twig-loader-'.bin2hex(random_bytes(6));
        mkdir($this->dir.'/one/sub', recursive: true);
        mkdir($this->dir.'/two');
        file_put_contents($this->dir.'/secret.twig', 'secret');
        file_put_contents($this->dir.'/one/page.twig', 'one {{ include("sub/part.twig") }}');
        file_put_contents($this->dir.'/one/sub/part.twig', 'part {{ name }}');
        file_put_contents($this->dir.'/two/page.twig', 'two');
        file_put_contents($this->dir.'/two/only.twig', 'only');
    }

    protected function tearDown(): void
    {
        foreach (['secret.twig', 'one/page.twig', 'one/sub/part.twig', 'two/page.twig', 'two/only.twig'] as $file) {
            if (is_file("$this->dir/$file")) {
                unlink("$this->dir/$file");
            }
        }
        array_map('rmdir', ["$this->dir/one/sub", "$this->dir/one", "$this->dir/two", $this->dir]);
    }

    public function testFilesAreRenderedFromTheFirstDirectoryThatHasThem(): void
    {
        $loader = new FilesystemLoader([$this->dir.'/one/', $this->dir.'/two']);
        $twig = new Environment($loader);

        self::assertSame('one part &lt;', $twig->render('page.twig', ['name' => '<']));
        self::assertSame('only', $twig->render('only.twig'));
        self::assertSame('only', $twig->render('/only.twig'));
        self::assertSame('one part x', $twig->render('sub/../page.twig', ['name' => 'x']));
    }

    public function testAddPath(): void
    {
        $loader = new FilesystemLoader($this->dir.'/one');
        self::assertFalse($loader->exists('only.twig'));
        $loader->addPath($this->dir.'/two');
        self::assertTrue($loader->exists('only.twig'));
    }

    public function testSource(): void
    {
        $loader = new FilesystemLoader($this->dir.'/two');
        $source = $loader->getSourceContext('only.twig');

        self::assertSame('only', $source->getCode());
        self::assertSame('only.twig', $source->getName());
        self::assertSame($this->dir.'/two/only.twig', $source->getPath());
        self::assertSame(realpath($this->dir.'/two/only.twig'), $loader->getCacheKey('only.twig'));
        self::assertSame(realpath($this->dir.'/two/only.twig'), $loader->getCacheKey('only.twig'));
        self::assertTrue($loader->isFresh('only.twig', time() + 10));
        self::assertFalse($loader->isFresh('only.twig', time() - 1000));
    }

    /** @return iterable<array{string}> */
    public static function outsideNames(): iterable
    {
        yield ['../secret.twig'];
        yield ['/../secret.twig'];
        yield ['sub/../../secret.twig'];
        yield ['sub\\..\\..\\secret.twig'];
        yield ['nope/../../one/../secret.twig'];
        yield ["page.twig\0.png"];
        yield ['sub'];
        yield [''];
        yield ['missing.twig'];
    }

    #[DataProvider('outsideNames')]
    public function testOnlyFilesInsideOfTheDirectoryAreFound(string $name): void
    {
        $loader = new FilesystemLoader($this->dir.'/one');
        self::assertFalse($loader->exists($name));
        $this->expectException(LoaderError::class);
        $loader->getSourceContext($name);
    }

    public function testTheDirectoryMustExist(): void
    {
        $this->expectException(LoaderError::class);
        $this->expectExceptionMessage('directory does not exist');
        new FilesystemLoader([$this->dir.'/one', $this->dir.'/three']);
    }

    public function testChain(): void
    {
        $chain = new ChainLoader([new ArrayLoader(['a.twig' => 'array {{ include("only.twig") }}'])]);
        $chain->addLoader($files = new FilesystemLoader($this->dir.'/two'));
        $twig = new Environment($chain);

        self::assertSame('array only', $twig->render('a.twig'));
        self::assertSame($files, $chain->getLoaders()[1]);
        self::assertTrue($chain->exists('page.twig'));
        self::assertFalse($chain->exists('nope.twig'));
        self::assertSame($files->getCacheKey('only.twig'), $chain->getCacheKey('only.twig'));
        self::assertTrue($chain->isFresh('only.twig', time() + 10));

        $this->expectException(LoaderError::class);
        $this->expectExceptionMessage('Template "nope.twig" is not defined.');
        $twig->render('nope.twig');
    }

    public function testChainGoesOnWhenALoaderFails(): void
    {
        $liar = new class implements LoaderInterface {
            public function getSourceContext(string $name): Source
            {
                throw 'boom' === $name ? new \LogicException('boom') : new class('no') extends LoaderError {};
            }

            public function getCacheKey(string $name): string
            {
                return $this->getSourceContext($name)->getName();
            }

            public function isFresh(string $name, int $time): bool
            {
                return true;
            }

            public function exists(string $name): bool
            {
                return true;
            }
        };
        $chain = new ChainLoader([$liar, new ArrayLoader(['a' => 'A', 'boom' => 'B'])]);
        self::assertSame('A', (new Environment($chain))->render('a'));

        $this->expectException(\LogicException::class);
        (new Environment($chain))->render('boom');
    }
}
