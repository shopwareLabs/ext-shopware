<?php

declare(strict_types=1);

namespace Shopware\PHPExtension\Tests\Twig;

use PHPUnit\Framework\TestCase;

/** Compiled templates that stay in memory from one request to the next. */
final class CacheTest extends TestCase
{
    private const EXTENSION = <<<'PHP'
        <?php
        namespace App;
        final class Extension extends \Shopware\PHPExtension\Twig\Extension\AbstractExtension
        {
            public function getFilters(): array
            {
                return [
                    new \Shopware\PHPExtension\Twig\TwigFilter('mark', static fn ($v) => "<i>$v</i>", ['is_safe' => ['html']]),
                    new \Shopware\PHPExtension\Twig\TwigFilter('pair', [Runtime::class, 'pair']),
                ];
            }
        }
        PHP;

    private const RUNTIME = <<<'PHP'
        <?php
        namespace App;
        final class Runtime
        {
            public function pair($v, $a = 'A', $b = 'B') { return "$v-$a-$b"; }
        }
        PHP;

    /** @var resource */
    private $server;
    private int $port;
    private string $dir;
    /** @var array<string, string> */
    private array $headers = [];

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir().'/twig-cache-'.bin2hex(random_bytes(6));
        $this->app('one', ['page.twig' => '{% extends "base.twig" %}{% block body %}{% for k, v in items|filter(v => v is not iterable) %}{{ k ~ "=" ~ v }}{% endfor %} {{ "x"|mark }} {{ "x"|pair(b: 1) }} {{ {key: items.b.x}|json_encode|raw }}{% endblock %}', 'base.twig' => '<{% block body %}{% endblock %}>']);
        $this->start([]);
    }

    protected function tearDown(): void
    {
        proc_terminate($this->server);
        proc_close($this->server);
        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->dir, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($files as $file) {
            $file->isDir() ? rmdir((string) $file) : unlink((string) $file);
        }
        rmdir($this->dir);
    }

    /** @param list<string> $options */
    private function start(array $options): void
    {
        $socket = stream_socket_server('tcp://127.0.0.1:0');
        $this->port = (int) explode(':', stream_socket_get_name($socket, false))[1];
        fclose($socket);
        $extension = getenv('SHOPWARE_EXTENSION');
        self::assertIsString($extension, 'SHOPWARE_EXTENSION must be the path of the extension');
        $command = [\PHP_BINARY, "-dextension=$extension", '-dopcache.enable_cli=1', ...$options, '-S', "127.0.0.1:$this->port", __DIR__.'/server.php'];
        $log = ['file', "$this->dir/server.log", 'a'];
        $this->server = proc_open($command, [['file', '/dev/null', 'r'], $log, $log], $pipes, $this->dir);
        for ($i = 0; $i < 100 && !($client = @fsockopen('127.0.0.1', $this->port)); ++$i) {
            usleep(20_000);
        }
        self::assertIsResource($client, 'The server did not start');
        fclose($client);
    }

    /** @param array<string, string> $templates */
    private function app(string $name, array $templates, string $extension = self::EXTENSION, string $runtime = self::RUNTIME): void
    {
        @mkdir("$this->dir/$name/templates", recursive: true);
        file_put_contents("$this->dir/$name/Extension.php", $extension);
        file_put_contents("$this->dir/$name/Runtime.php", $runtime);
        foreach ($templates as $file => $source) {
            file_put_contents("$this->dir/$name/templates/$file", $source);
        }
    }

    private function get(string $app = 'one', string $query = ''): string
    {
        $context = stream_context_create(['http' => ['ignore_errors' => true]]);
        $response = fopen("http://127.0.0.1:$this->port/?app=$this->dir/$app&$query", 'r', false, $context);
        self::assertIsResource($response, (string) file_get_contents("$this->dir/server.log"));
        $body = stream_get_contents($response);
        $this->headers = [];
        foreach (stream_get_meta_data($response)['wrapper_data'] as $line) {
            [$key, $value] = explode(': ', $line, 2) + [1 => ''];
            $this->headers[$key] = $value;
        }

        return $body;
    }

    private const PAGE = '<a=&lt;1&gt; <i>x</i> x-A-1 {"key":2}>';

    public function testRequestsGiveTheSame(): void
    {
        for ($i = 0; $i < 20; ++$i) {
            self::assertSame(self::PAGE, $this->get());
        }
    }

    public function testAChangedTemplateIsUsed(): void
    {
        self::assertSame(self::PAGE, $this->get());
        $time = filemtime("$this->dir/one/templates/base.twig");
        file_put_contents("$this->dir/one/templates/base.twig", '[{% block body %}{% endblock %}]');
        // Not even the time of the file needs to change.
        touch("$this->dir/one/templates/base.twig", $time);
        self::assertSame('['.substr(self::PAGE, 1, -1).']', $this->get());
        self::assertSame('['.substr(self::PAGE, 1, -1).']', $this->get());
    }

    public function testAChangeThatKeepsTheSizeAndTimeIsUsed(): void
    {
        $file = "$this->dir/one/templates/base.twig";
        $time = filemtime($file);
        sleep(4); // Until the times of the file can tell versions apart.
        self::assertSame(self::PAGE, $this->get());
        self::assertSame(self::PAGE, $this->get());
        file_put_contents($file, '('.substr(file_get_contents($file), 1));
        touch($file, $time);
        self::assertSame('('.substr(self::PAGE, 1), $this->get());

        sleep(4);
        self::assertSame('('.substr(self::PAGE, 1), $this->get());
        file_put_contents("$file.new", '['.substr(file_get_contents($file), 1));
        touch("$file.new", $time);
        rename("$file.new", $file);
        self::assertSame('['.substr(self::PAGE, 1), $this->get());
    }

    public function testProgramsWithTheSameNamesAreKeptApart(): void
    {
        $page = file_get_contents("$this->dir/one/templates/page.twig");
        $this->app(
            'two',
            ['page.twig' => $page, 'base.twig' => '<{% block body %}{% endblock %}>'],
            str_replace(", ['is_safe' => ['html']]", '', self::EXTENSION),
            str_replace("\$a = 'A', \$b = 'B'", "\$b = 'B', \$a = 'A'", self::RUNTIME),
        );
        for ($i = 0; $i < 3; ++$i) {
            self::assertSame(self::PAGE, $this->get());
            self::assertSame('<a=&lt;1&gt; &lt;i&gt;x&lt;/i&gt; x-A-1 {"key":2}>', $this->get('two'));
        }
    }

    public function testAChangedRuntimeIsUsed(): void
    {
        self::assertSame(self::PAGE, $this->get());
        $this->app('one', [], runtime: str_replace('pair($v, $a', 'pair($v, $new = "N", $a', str_replace('"$v-', '"$v-$new-', self::RUNTIME)));
        touch("$this->dir/one/Runtime.php", time() + 10);
        sleep(2); // Until OPcache looks at the file again.
        self::assertSame(str_replace('x-A-1', 'x-N-A-1', self::PAGE), $this->get());
    }

    public function testAFatalErrorDoesNoHarm(): void
    {
        for ($i = 0; $i < 5; ++$i) {
            $this->get('one', 'fatal=1');
            self::assertSame(self::PAGE, $this->get());
        }
    }

    public function testErrorsAreReportedInEveryRequest(): void
    {
        file_put_contents("$this->dir/one/templates/bad.twig", '{{ 1|nope }}');
        for ($i = 0; $i < 3; ++$i) {
            self::assertStringStartsWith('Shopware\PHPExtension\Twig\Error\SyntaxError: Unknown "nope" filter', $this->get('one', 't=bad.twig'));
        }
    }

    public function testTheMemoryHasALimit(): void
    {
        proc_terminate($this->server);
        proc_close($this->server);
        $this->start(['-dshopware.twig_cache_size=2M']);
        $this->get('one', 'times=300');
        $before = null;
        for ($i = 0; $i < 30; ++$i) {
            self::assertSame(self::PAGE, $this->get('one', 'times=300'));
            $before ??= $i > 5 ? $this->headers['X-Memory'] : null;
        }
        self::assertLessThan(4_000, $this->headers['X-Memory'] - $before, 'KiB more than before');
    }
}
