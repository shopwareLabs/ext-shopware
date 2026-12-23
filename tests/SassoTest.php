<?php

declare(strict_types=1);

namespace Shopware\PHPExtension\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Shopware\PHPExtension\Sasso\CompileResult;
use Shopware\PHPExtension\Sasso\OutputStyle;
use Shopware\PHPExtension\Sasso\Sasso;
use Shopware\PHPExtension\Sasso\SassoException;
use Shopware\PHPExtension\Sasso\Syntax;

class SassoTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/sasso-test-' . bin2hex(random_bytes(8));
        mkdir($this->dir);
    }

    protected function tearDown(): void
    {
        $files = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($this->dir, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($files as $file) {
            $file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname());
        }
        rmdir($this->dir);
    }

    public function testCompileString(): void
    {
        $result = (new Sasso())->compileString('$c: red; .a { .b { color: $c; } }');

        $this->assertInstanceOf(CompileResult::class, $result);
        $this->assertSame(".a .b {\n  color: red;\n}", $result->css);
        $this->assertNull($result->sourceMap);
        $this->assertSame([], $result->loadedFiles);
        $this->assertSame([], $result->warnings);
        $this->assertSame([], $result->debugMessages);
    }

    public function testCompressedStyle(): void
    {
        $sasso = new Sasso(style: OutputStyle::Compressed);

        $this->assertSame('.a{color:red}', $sasso->compileString('.a { color: red; }')->css);
    }

    /**
     * @return iterable<string, array{Syntax, string}>
     */
    public static function syntaxProvider(): iterable
    {
        yield 'scss' => [Syntax::Scss, '.a { color: red; }'];
        yield 'sass' => [Syntax::Sass, ".a\n  color: red\n"];
        yield 'css' => [Syntax::Css, '.a { color: red; }'];
    }

    #[DataProvider('syntaxProvider')]
    public function testSyntax(Syntax $syntax, string $source): void
    {
        $this->assertSame(".a {\n  color: red;\n}", (new Sasso())->compileString($source, $syntax)->css);
    }

    public function testCssSyntaxRejectsSassFeatures(): void
    {
        $this->expectException(SassoException::class);

        (new Sasso())->compileString('$a: red; .a { color: $a; }', Syntax::Css);
    }

    public function testCompileFileReportsLoadedFiles(): void
    {
        $entry = $this->write('entry.scss', '@use "colors"; @use "nested"; .a { color: colors.$c; }');
        $partial = $this->write('_colors.scss', '$c: blue;');
        $index = $this->write('nested/_index.sass', ".n\n  top: 0\n");

        $result = (new Sasso())->compileFile($entry);

        $this->assertSame(".n {\n  top: 0;\n}\n\n.a {\n  color: blue;\n}", $result->css);
        $this->assertSame([$entry, $partial, $index], $result->loadedFiles);
    }

    public function testCompileFileDetectsSyntaxByExtension(): void
    {
        $entry = $this->write('entry.sass', ".a\n  color: red\n");

        $this->assertSame(".a {\n  color: red;\n}", (new Sasso())->compileFile($entry)->css);
    }

    public function testCompileFileWithMissingFile(): void
    {
        $this->expectException(SassoException::class);
        $this->expectExceptionMessage($this->dir . '/missing.scss');

        (new Sasso())->compileFile($this->dir . '/missing.scss');
    }

    public function testLoadPathsAreSearchedInOrder(): void
    {
        $this->write('one/_a.scss', '.from { path: one; }');
        $this->write('two/_a.scss', '.from { path: two; }');
        $this->write('two/_b.scss', '.b { path: two; }');

        $sasso = new Sasso(loadPaths: [$this->dir . '/one', $this->dir . '/two']);
        $css = $sasso->compileString('@use "a"; @use "b";')->css;

        $this->assertStringContainsString('path: one', $css);
        $this->assertStringNotContainsString(".from {\n  path: two", $css);
        $this->assertStringContainsString('.b', $css);
    }

    public function testCompileStringResolvesRelativeToPath(): void
    {
        $this->write('_part.scss', '.part { top: 0; }');

        $result = (new Sasso())->compileString('@use "part";', path: $this->dir . '/virtual.scss');

        $this->assertSame(".part {\n  top: 0;\n}", $result->css);
    }

    public function testCompileStringWithoutPathDoesNotReadWorkingDirectory(): void
    {
        $this->write('_part.scss', '.part { top: 0; }');
        $previous = getcwd();
        chdir($this->dir);

        try {
            foreach ([false, true] as $sourceMap) {
                try {
                    (new Sasso(sourceMap: $sourceMap))->compileString('@use "part";');
                    $this->fail('Expected an exception');
                } catch (SassoException $e) {
                    $this->assertSame("Can't find stylesheet to import.", $e->sassMessage);
                }
            }
        } finally {
            chdir($previous);
        }
    }

    public function testImporterReceivesUrlAndContainingFile(): void
    {
        $entry = $this->write('entry.scss', '@use "~vendor/a";');
        $a = $this->write('vendor/_a.scss', '@use "~vendor/b"; @use "local";');
        $this->write('vendor/_b.scss', '.b { top: 0; }');
        $this->write('vendor/_local.scss', '.local { top: 0; }');

        $calls = [];
        $sasso = new Sasso(importer: function (string $url, ?string $containingFile) use (&$calls): ?string {
            $calls[] = [$url, $containingFile];

            return str_starts_with($url, '~') ? $this->dir . '/' . substr($url, 1) : null;
        });

        $css = $sasso->compileFile($entry)->css;

        $this->assertStringContainsString('.b {', $css);
        $this->assertStringContainsString('.local {', $css);
        $this->assertSame([['~vendor/a', $entry], ['~vendor/b', $a]], $calls);
    }

    public function testImporterReceivesNullWithoutContainingFile(): void
    {
        $this->write('_a.scss', '.a { top: 0; }');

        foreach ([false, true] as $sourceMap) {
            $containing = [];
            $sasso = new Sasso(sourceMap: $sourceMap, importer: function (string $url, ?string $file) use (&$containing): string {
                $containing[] = $file;

                return $this->dir . '/a';
            });
            $sasso->compileString('@use "x";');

            $this->assertSame([null], $containing);
        }
    }

    public function testImporterTakesPrecedenceOverLoadPathsAndCanFallThrough(): void
    {
        $this->write('load/_a.scss', '.a { from: load-path; }');
        $this->write('load/_b.scss', '.b { from: load-path; }');
        $this->write('override/_a.scss', '.a { from: importer; }');

        $sasso = new Sasso(
            loadPaths: [$this->dir . '/load'],
            importer: fn (string $url): ?string => $url === 'a' ? $this->dir . '/override/a' : null,
        );

        $this->assertSame(
            ".a {\n  from: importer;\n}\n\n.b {\n  from: load-path;\n}",
            $sasso->compileString('@use "a"; @use "b";')->css,
        );
    }

    public function testImporterReturningMissingFile(): void
    {
        $this->expectException(SassoException::class);
        $this->expectExceptionMessage('The importer returned "/does/not/exist" for "a", but it does not exist');

        (new Sasso(importer: fn () => '/does/not/exist'))->compileString('@use "a";');
    }

    public function testImporterReturningInvalidType(): void
    {
        $this->expectException(SassoException::class);
        $this->expectExceptionMessage('The importer must return a string or null');

        (new Sasso(importer: fn () => 42))->compileString('@use "a";');
    }

    public function testImporterExceptionIsPropagated(): void
    {
        $exception = new \DomainException('from importer', 42);
        $sasso = new Sasso(importer: fn () => throw $exception);

        try {
            $sasso->compileString('@use "a";');
            $this->fail('Expected an exception');
        } catch (\DomainException $e) {
            $this->assertSame($exception, $e);
        }

        $this->assertSame(".a {\n  top: 0;\n}", $sasso->compileString('.a { top: 0; }')->css);
    }

    public function testImporterCanUseTheSameCompiler(): void
    {
        $sasso = null;
        $sasso = new Sasso(importer: function () use (&$sasso): string {
            return $this->write('_generated.scss', $sasso->compileString('.g { top: 1px + 1px; }')->css);
        });

        $this->assertSame(".g {\n  top: 2px;\n}", $sasso->compileString('@use "generated";')->css);
    }

    public function testImporterMustBeCallable(): void
    {
        $this->expectException(\TypeError::class);

        /** @phpstan-ignore-next-line */
        new Sasso(importer: 'not a function');
    }

    public function testFatalErrorInImporterEndsTheScript(): void
    {
        $script = $this->write('fatal.php', <<<'PHP'
            <?php
            use Shopware\PHPExtension\Sasso\Sasso;
            register_shutdown_function(function () {
                echo 'shutdown:', (new Sasso())->compileString('.a { top: 1px + 1px; }')->css;
            });
            (new Sasso(importer: function () { trigger_error('fatal', E_USER_ERROR); }))->compileString('@use "a";');
            echo 'unreachable';
            PHP);

        $output = $this->runScript($script);

        $this->assertStringContainsString('fatal', $output);
        $this->assertStringContainsString("shutdown:.a {\n  top: 2px;\n}", $output);
        $this->assertStringNotContainsString('unreachable', $output);
    }

    public function testOpenBasedirIsHonored(): void
    {
        $this->write('secret/_a.scss', '.secret { top: 0; }');
        $script = $this->write('allowed/run.php', <<<'PHP'
            <?php
            use Shopware\PHPExtension\Sasso\Sasso;
            $secret = dirname(__DIR__) . '/secret';
            foreach ([
                fn () => (new Sasso())->compileFile($secret . '/_a.scss'),
                fn () => (new Sasso(loadPaths: [$secret]))->compileString('@use "a";'),
            ] as $compile) {
                try {
                    echo $compile()->css;
                } catch (Shopware\PHPExtension\Sasso\SassoException $e) {
                    echo $e->sassMessage, "\n";
                }
            }
            PHP);

        $output = $this->runScript($script, ['open_basedir' => $this->dir . '/allowed']);

        $this->assertSame(2, substr_count($output, 'open_basedir restriction in effect'), $output);
        $this->assertStringNotContainsString('.secret', $output);
    }

    public function testExceptionContainsPosition(): void
    {
        try {
            (new Sasso())->compileString(".a {\n  color: \$missing;\n}", path: 'theme.scss');
            $this->fail('Expected an exception');
        } catch (SassoException $e) {
            $this->assertInstanceOf(\Exception::class, $e);
            $this->assertSame('Undefined variable.', $e->sassMessage);
            $this->assertSame(2, $e->sassLine);
            $this->assertSame(10, $e->sassColumn);
            $this->assertStringContainsString('Undefined variable.', $e->getMessage());
            $this->assertStringContainsString('theme.scss 2:10', $e->getMessage());
            $this->assertSame(__FILE__, $e->getFile());
        }
    }

    public function testEndlessRecursionIsReported(): void
    {
        $this->expectException(SassoException::class);

        (new Sasso())->compileString('@function f() { @return f(); } .a { b: f(); }');
    }

    public function testSourceMap(): void
    {
        $entry = $this->write('entry.scss', '.a { color: red; }');

        $map = json_decode((string) (new Sasso(sourceMap: true))->compileFile($entry)->sourceMap, true, flags: \JSON_THROW_ON_ERROR);
        $this->assertSame(3, $map['version']);
        $this->assertSame([$entry], $map['sources']);
        $this->assertNotSame('', $map['mappings']);
        $this->assertArrayNotHasKey('sourcesContent', $map);

        $sasso = new Sasso(sourceMap: true, sourceMapIncludeSources: true);
        $map = json_decode((string) $sasso->compileFile($entry)->sourceMap, true, flags: \JSON_THROW_ON_ERROR);
        $this->assertSame(['.a { color: red; }'], $map['sourcesContent']);
    }

    public function testMessagesAreCollected(): void
    {
        $result = (new Sasso())->compileString('@warn "careful"; @debug "value"; .a { top: 0; }');

        $this->assertCount(1, $result->warnings);
        $this->assertStringContainsString('careful', $result->warnings[0]);
        $this->assertCount(1, $result->debugMessages);
        $this->assertStringContainsString('value', $result->debugMessages[0]);
    }

    public function testDeprecationsCanBeSilenced(): void
    {
        $this->write('_a.scss', '.a { top: 0; }');
        $paths = [$this->dir];

        $this->assertNotSame([], (new Sasso(loadPaths: $paths))->compileString('@import "a";')->warnings);
        $this->assertSame([], (new Sasso(loadPaths: $paths, silenceDeprecations: ['import']))->compileString('@import "a";')->warnings);
    }

    public function testQuietDepsHidesDeprecationsOfDependencies(): void
    {
        $this->write('_dep.scss', '@import "inner";');
        $this->write('_inner.scss', '@import "leaf";');
        $this->write('_leaf.scss', '.leaf { top: 0; }');
        $importer = fn (string $url): string => $this->dir . '/' . $url;

        foreach ([['loadPaths' => [$this->dir]], ['importer' => $importer]] as $options) {
            $this->assertCount(2, (new Sasso(...$options))->compileString('@use "dep";')->warnings);
            $this->assertSame([], (new Sasso(...$options, quietDeps: true))->compileString('@use "dep";')->warnings);
            $this->assertCount(1, (new Sasso(...$options, quietDeps: true))->compileString('@import "leaf";')->warnings);
        }
    }

    public function testResultIsReadOnly(): void
    {
        $result = (new Sasso())->compileString('.a { top: 0; }');

        $this->expectException(\Throwable::class);
        $result->css = 'changed';
    }

    private function write(string $name, string $content): string
    {
        $path = $this->dir . '/' . $name;
        if (!is_dir(\dirname($path))) {
            mkdir(\dirname($path), recursive: true);
        }
        file_put_contents($path, $content);

        return $path;
    }

    /**
     * SHOPWARE_EXTENSION is set by the Makefile, as "php -dextension" does not apply to child processes
     *
     * @param array<string, string> $ini
     */
    private function runScript(string $script, array $ini = []): string
    {
        $command = [\PHP_BINARY];
        if ($extension = getenv('SHOPWARE_EXTENSION')) {
            $command[] = '-dextension=' . $extension;
        }
        foreach ($ini as $key => $value) {
            $command[] = '-d' . $key . '=' . $value;
        }
        $command[] = $script;

        return (string) shell_exec(implode(' ', array_map(escapeshellarg(...), $command)) . ' 2>&1');
    }
}
