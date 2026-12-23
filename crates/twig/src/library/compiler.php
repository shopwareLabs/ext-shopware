<?php

// Written by port-compiler.py, do not edit.
//
// The compiler of twig/twig. Only environments use it that have own tags,
// operators, node visitors or node classes, or that turn the native engine off.

/*
 * Copyright (c) 2009-present by the Twig Team.
 *
 * All rights reserved.
 *
 * Redistribution and use in source and binary forms, with or without modification,
 * are permitted provided that the following conditions are met:
 *
 *     * Redistributions of source code must retain the above copyright notice,
 *       this list of conditions and the following disclaimer.
 *     * Redistributions in binary form must reproduce the above copyright notice,
 *       this list of conditions and the following disclaimer in the documentation
 *       and/or other materials provided with the distribution.
 *     * Neither the name of Twig nor the names of its contributors
 *       may be used to endorse or promote products derived from this software
 *       without specific prior written permission.
 *
 * THIS SOFTWARE IS PROVIDED BY THE COPYRIGHT HOLDERS AND CONTRIBUTORS
 * "AS IS" AND ANY EXPRESS OR IMPLIED WARRANTIES, INCLUDING, BUT NOT
 * LIMITED TO, THE IMPLIED WARRANTIES OF MERCHANTABILITY AND FITNESS FOR
 * A PARTICULAR PURPOSE ARE DISCLAIMED. IN NO EVENT SHALL THE COPYRIGHT OWNER OR
 * CONTRIBUTORS BE LIABLE FOR ANY DIRECT, INDIRECT, INCIDENTAL, SPECIAL,
 * EXEMPLARY, OR CONSEQUENTIAL DAMAGES (INCLUDING, BUT NOT LIMITED TO,
 * PROCUREMENT OF SUBSTITUTE GOODS OR SERVICES; LOSS OF USE, DATA, OR
 * PROFITS; OR BUSINESS INTERRUPTION) HOWEVER CAUSED AND ON ANY THEORY OF
 * LIABILITY, WHETHER IN CONTRACT, STRICT LIABILITY, OR TORT (INCLUDING
 * NEGLIGENCE OR OTHERWISE) ARISING IN ANY WAY OUT OF THE USE OF THIS
 * SOFTWARE, EVEN IF ADVISED OF THE POSSIBILITY OF SUCH DAMAGE.
 */

namespace Shopware\PHPExtension\Twig {
    use Shopware\PHPExtension\Twig\Error\RuntimeError;

    final class BlockChain
    {
        /** @var list<Template|self> */
        private array $templates = [];

        /** @var list<Template|self> */
        private array $lineage = [];

        /** @var array<string, array{Template, string}> */
        private array $blocks = [];

        /** @var array<string, int|null> */
        private array $blockLines = [];

        /**
         * Whether the lineage can no longer move, making every further resolution pointless.
         */
        private bool $fixed = false;

        /**
         * @param iterable<string|TemplateWrapper|self> $templates Templates and nested chains ordered from highest to lowest precedence
         * @param array<string, mixed>                  $context   Default variables used to resolve dynamic parent expressions
         */
        public function __construct(
            private Environment $env,
            iterable $templates,
            private array $context = [],
        ) {
            foreach ($templates as $template) {
                if ($template instanceof self) {
                    if ($env !== $template->env) {
                        throw new \LogicException('A block chain cannot contain a block chain from a different Twig environment.');
                    }

                    $this->templates[] = $template;
                    continue;
                }

                if (\is_string($template)) {
                    $template = $env->load($template);
                }
                if (!$template instanceof TemplateWrapper) {
                    throw new \TypeError(\sprintf('Block chain templates must be strings, "%s" or "%s" instances, "%s" given.', TemplateWrapper::class, self::class, get_debug_type($template)));
                }

                if (!$template->isOwnedBy($env)) {
                    throw new \LogicException('A block chain cannot contain templates from different Twig environments.');
                }

                $this->templates[] = $template->unwrap($env);
            }

            if (!$this->templates) {
                throw new \InvalidArgumentException('A block chain requires at least one template.');
            }
        }

        /**
         * @param array<string, mixed> $context
         */
        public function hasBlock(string $name, array $context = []): bool
        {
            $blocks = $this->fixed ? $this->blocks : $this->resolveBlocks($context + $this->context + $this->env->getGlobals());

            return isset($blocks[$name]);
        }

        /**
         * @param array<string, mixed> $context
         *
         * @return string[]
         */
        public function getBlockNames(array $context = []): array
        {
            return array_keys($this->fixed ? $this->blocks : $this->resolveBlocks($context + $this->context + $this->env->getGlobals()));
        }

        /**
         * Returns the source of the template that defines a block and the line of its tag in that template.
         *
         * @param array<string, mixed> $context
         *
         * @return array{Source, int|null}
         */
        public function getBlockSource(string $name, array $context = []): array
        {
            $blocks = $this->fixed ? $this->blocks : $this->resolveBlocks($context + $this->context + $this->env->getGlobals());
            if (!isset($blocks[$name])) {
                $this->throwUnknownBlock($name);
            }

            [$template, $method] = $blocks[$name];

            // the method of a block directly follows the debug info of its tag
            return [$template->getSourceContext(), $this->blockLines[$template::class.'::'.$method] ??= $template->getTemplateLineForCodeLine((new \ReflectionMethod($template, $method))->getStartLine())];
        }

        /**
         * @param array<string, mixed> $context
         *
         * @return iterable<scalar|\Stringable|null>
         */
        public function streamBlock(string $name, array $context = []): iterable
        {
            $context += $this->context + $this->env->getGlobals();
            $blocks = $this->fixed ? $this->blocks : $this->resolveBlocks($context);
            if (!isset($blocks[$name])) {
                $this->throwUnknownBlock($name);
            }

            yield from $this->entryTemplate()->yieldBlock($name, $context, $blocks);
        }

        /**
         * @param array<string, mixed> $context
         */
        public function renderBlock(string $name, array $context = []): string
        {
            $context += $this->context + $this->env->getGlobals();
            $blocks = $this->fixed ? $this->blocks : $this->resolveBlocks($context);
            if (!isset($blocks[$name])) {
                $this->throwUnknownBlock($name);
            }

            return $this->entryTemplate()->renderBlock($name, $context, $blocks);
        }

        /**
         * @param array<string, mixed> $context
         */
        public function displayBlock(string $name, array $context = []): void
        {
            $context += $this->context + $this->env->getGlobals();
            $blocks = $this->fixed ? $this->blocks : $this->resolveBlocks($context);
            if (!isset($blocks[$name])) {
                $this->throwUnknownBlock($name);
            }

            $this->entryTemplate()->displayBlock($name, $context, $blocks);
        }

        /**
         * @param array<string, mixed> $context
         *
         * @return array<string, array{Template, string}>
         */
        private function resolveBlocks(array $context): array
        {
            [$lineage, $fixed] = $this->resolveLineage($context);

            $stale = $lineage !== $this->lineage;

            foreach ($lineage as $template) {
                if (!$template instanceof self) {
                    continue;
                }

                if (!$template->fixed) {
                    // a nested chain that can still move may resolve to other blocks on every call
                    $template->resolveBlocks($context + $template->context);
                    $stale = true;
                }

                $fixed = $fixed && $template->fixed;
            }

            $this->fixed = $fixed;

            if (!$stale) {
                return $this->blocks;
            }

            $blocks = [];
            foreach ($lineage as $template) {
                if ($template instanceof self) {
                    $blocks += $template->blocks;
                    continue;
                }

                foreach ($template->getBlocks() as $name => $block) {
                    $blocks[$name] ??= $block;
                }
            }

            $this->lineage = $lineage;

            return $this->blocks = $blocks;
        }

        /**
         * @param array<string, mixed> $context
         *
         * @return array{list<Template|self>, bool}
         */
        private function resolveLineage(array $context): array
        {
            $lineage = [];
            $fixed = true;

            foreach ($this->templates as $template) {
                if ($template instanceof self) {
                    $lineage[] = $template;
                    continue;
                }

                $seen = [];
                do {
                    if (isset($seen[$id = spl_object_id($template)])) {
                        throw new \LogicException(\sprintf('Circular template inheritance detected while building a block chain from "%s".', $template->getTemplateName()));
                    }
                    $seen[$id] = true;
                    $lineage[] = $template;

                    $parent = $template->getParent($context);
                    $fixed = $fixed && $template->hasFixedParent();

                    $template = $parent;
                } while (false !== $template);
            }

            return [$lineage, $fixed];
        }

        private function entryTemplate(): Template
        {
            return ($template = $this->templates[0]) instanceof self ? $template->entryTemplate() : $template;
        }

        private function throwUnknownBlock(string $name): never
        {
            throw new RuntimeError(\sprintf('Block "%s" on template "%s" does not exist.', $name, $this->entryTemplate()->getTemplateName()), -1, $this->entryTemplate()->getSourceContext());
        }
    }
}

namespace Shopware\PHPExtension\Twig\Cache {
    interface CacheInterface
    {
        /**
         * Generates a cache key for the given template class name.
         */
        public function generateKey(string $name, string $className): string;

        /**
         * Writes the compiled template to cache.
         *
         * @param string $content The template representation as a PHP class
         */
        public function write(string $key, string $content): void;

        /**
         * Loads a template from the cache.
         */
        public function load(string $key): void;

        /**
         * Returns the modification timestamp of a key.
         */
        public function getTimestamp(string $key): int;
    }
}

namespace Shopware\PHPExtension\Twig\Cache {
    final class ChainCache implements CacheInterface, RemovableCacheInterface
    {
        /**
         * @param iterable<CacheInterface> $caches The ordered list of caches used to store and fetch cached items
         */
        public function __construct(
            private iterable $caches,
        ) {
        }

        public function generateKey(string $name, string $className): string
        {
            return $className.'#'.$name;
        }

        public function write(string $key, string $content): void
        {
            $splitKey = $this->splitKey($key);

            foreach ($this->caches as $cache) {
                $cache->write($cache->generateKey(...$splitKey), $content);
            }
        }

        public function load(string $key): void
        {
            [$name, $className] = $this->splitKey($key);

            foreach ($this->caches as $cache) {
                $cache->load($cache->generateKey($name, $className));

                if (class_exists($className, false)) {
                    break;
                }
            }
        }

        public function getTimestamp(string $key): int
        {
            $splitKey = $this->splitKey($key);

            foreach ($this->caches as $cache) {
                if (0 < $timestamp = $cache->getTimestamp($cache->generateKey(...$splitKey))) {
                    return $timestamp;
                }
            }

            return 0;
        }

        public function remove(string $name, string $cls): void
        {
            foreach ($this->caches as $cache) {
                if ($cache instanceof RemovableCacheInterface) {
                    $cache->remove($name, $cls);
                }
            }
        }

        /**
         * @return string[]
         */
        private function splitKey(string $key): array
        {
            return array_reverse(explode('#', $key, 2));
        }
    }
}

namespace Shopware\PHPExtension\Twig\Cache {
    class FilesystemCache implements CacheInterface, RemovableCacheInterface
    {
        public const FORCE_BYTECODE_INVALIDATION = 1;

        private $directory;
        private $options;
        private bool $checkOpcache;

        public function __construct(string $directory, int $options = 0)
        {
            $this->directory = rtrim($directory, '\/').'/';
            $this->options = $options;
            // OPcache can still hold a compiled file removed from disk, which FORCE_BYTECODE_INVALIDATION wants compiled again.
            // Its API also warns on each call when restricted, and it checks the file anyway when it validates timestamps on each call.
            $this->checkOpcache = !($options & self::FORCE_BYTECODE_INVALIDATION)
                && \function_exists('opcache_is_script_cached')
                && !\ini_get('opcache.restrict_api')
                && (!filter_var(\ini_get('opcache.validate_timestamps'), \FILTER_VALIDATE_BOOLEAN) || \ini_get('opcache.revalidate_freq'));
        }

        public function generateKey(string $name, string $className): string
        {
            $hash = hash(\PHP_VERSION_ID < 80100 ? 'sha256' : 'xxh128', $className);

            return $this->directory.$hash[0].$hash[1].'/'.$hash.'.php';
        }

        public function load(string $key): void
        {
            if (($this->checkOpcache && opcache_is_script_cached($key)) || is_file($key)) {
                @include_once $key;
            }
        }

        public function write(string $key, string $content): void
        {
            $dir = \dirname($key);
            if (!is_dir($dir)) {
                if (false === @mkdir($dir, 0777, true)) {
                    clearstatcache(true, $dir);
                    if (!is_dir($dir)) {
                        throw new \RuntimeException(\sprintf('Unable to create the cache directory (%s).', $dir));
                    }
                }
            } elseif (!is_writable($dir)) {
                throw new \RuntimeException(\sprintf('Unable to write in the cache directory (%s).', $dir));
            }

            $tmpFile = tempnam($dir, basename($key));
            if (false !== @file_put_contents($tmpFile, $content) && @rename($tmpFile, $key)) {
                @chmod($key, 0666 & ~umask());

                if (self::FORCE_BYTECODE_INVALIDATION == ($this->options & self::FORCE_BYTECODE_INVALIDATION)) {
                    // Compile cached file into bytecode cache
                    if (\function_exists('opcache_invalidate') && filter_var(\ini_get('opcache.enable'), \FILTER_VALIDATE_BOOLEAN)) {
                        @opcache_invalidate($key, true);
                    } elseif (\function_exists('apc_compile_file')) {
                        apc_compile_file($key);
                    }
                }

                return;
            }

            throw new \RuntimeException(\sprintf('Failed to write cache file "%s".', $key));
        }

        public function remove(string $name, string $cls): void
        {
            $key = $this->generateKey($name, $cls);
            if (!@unlink($key) && file_exists($key)) {
                throw new \RuntimeException(\sprintf('Failed to delete cache file "%s".', $key));
            }
        }

        public function getTimestamp(string $key): int
        {
            if (!is_file($key)) {
                return 0;
            }

            return (int) @filemtime($key);
        }
    }
}

namespace Shopware\PHPExtension\Twig\Cache {
    final class NullCache implements CacheInterface, RemovableCacheInterface
    {
        public function generateKey(string $name, string $className): string
        {
            return '';
        }

        public function write(string $key, string $content): void
        {
        }

        public function load(string $key): void
        {
        }

        public function getTimestamp(string $key): int
        {
            return 0;
        }

        public function remove(string $name, string $cls): void
        {
        }
    }
}

namespace Shopware\PHPExtension\Twig\Cache {
    class ReadOnlyFilesystemCache extends FilesystemCache
    {
        public function write(string $key, string $content): void
        {
            // Do nothing with the content, it's a read-only filesystem.
        }
    }
}

namespace Shopware\PHPExtension\Twig\Cache {
    interface RemovableCacheInterface
    {
        public function remove(string $name, string $cls): void;
    }
}

namespace Shopware\PHPExtension\Twig {
    use Shopware\PHPExtension\Twig\Node\Node;

    class Compiler
    {
        private $lastLine;
        private $source;
        private $indentation;
        private $debugInfo = [];
        private $sourceOffset;
        private $sourceLine;
        private $varNameSalt = 0;
        private $didUseEcho = false;
        private $didUseEchoStack = [];

        public function __construct(
            private Environment $env,
        ) {
        }

        public function getEnvironment(): Environment
        {
            return $this->env;
        }

        public function getSource(): string
        {
            return $this->source;
        }

        /**
         * @return $this
         */
        public function reset(int $indentation = 0)
        {
            $this->lastLine = null;
            $this->source = '';
            $this->debugInfo = [];
            $this->sourceOffset = 0;
            // source code starts at 1 (as we then increment it when we encounter new lines)
            $this->sourceLine = 1;
            $this->indentation = $indentation;
            $this->varNameSalt = 0;

            return $this;
        }

        /**
         * @return $this
         */
        public function compile(Node $node, int $indentation = 0)
        {
            $this->reset($indentation);
            $this->didUseEchoStack[] = $this->didUseEcho;

            try {
                $this->didUseEcho = false;
                $node->compile($this);

                if ($this->didUseEcho) {
                    \Shopware\PHPExtension\Twig\Internal\Operations::deprecate('twig/twig', '3.9', 'Using "%s" is deprecated, use "yield" instead in "%s", then flag the class with #[\Shopware\PHPExtension\Twig\Attribute\YieldReady].', $this->didUseEcho, $node::class);
                }

                return $this;
            } finally {
                $this->didUseEcho = array_pop($this->didUseEchoStack);
            }
        }

        /**
         * @return $this
         */
        public function subcompile(Node $node, bool $raw = true)
        {
            if (!$raw) {
                $this->source .= str_repeat(' ', $this->indentation * 4);
            }

            $this->didUseEchoStack[] = $this->didUseEcho;

            try {
                $this->didUseEcho = false;
                $node->compile($this);

                if ($this->didUseEcho) {
                    \Shopware\PHPExtension\Twig\Internal\Operations::deprecate('twig/twig', '3.9', 'Using "%s" is deprecated, use "yield" instead in "%s", then flag the class with #[\Shopware\PHPExtension\Twig\Attribute\YieldReady].', $this->didUseEcho, $node::class);
                }

                return $this;
            } finally {
                $this->didUseEcho = array_pop($this->didUseEchoStack);
            }
        }

        /**
         * Adds a raw string to the compiled code.
         *
         * @return $this
         */
        public function raw(string $string)
        {
            $this->checkForEcho($string);
            $this->source .= $string;

            return $this;
        }

        /**
         * Writes a string to the compiled code by adding indentation.
         *
         * @return $this
         */
        public function write(...$strings)
        {
            foreach ($strings as $string) {
                $this->checkForEcho($string);
                $this->source .= str_repeat(' ', $this->indentation * 4).$string;
            }

            return $this;
        }

        /**
         * Adds a quoted string to the compiled code.
         *
         * @return $this
         */
        public function string(string $value)
        {
            // Single quotes are encoded as \x27 (not \') as a defense-in-depth measure:
            // it guarantees that the compiled output never contains a literal "'" derived
            // from user input, which prevents breaking out of a surrounding single-quoted
            // PHP context if a caller mistakenly concatenates the result into one.
            // \' is not a recognized escape sequence in PHP double-quoted strings (the
            // backslash would be kept literally), so \x27 is used instead.
            $this->source .= \sprintf('"%s"', str_replace("'", '\\x27', addcslashes($value, "\0\t\"\$\\")));

            return $this;
        }

        /**
         * Returns a PHP representation of a given value.
         *
         * @return $this
         */
        public function repr($value)
        {
            if (\is_int($value) || \is_float($value)) {
                // var_export() follows serialize_precision, -1 gives the shortest representation that reads back as the same float
                $precision = \is_float($value) ? ini_set('serialize_precision', '-1') : false;

                $this->raw(var_export($value, true));

                if (false !== $precision) {
                    ini_set('serialize_precision', $precision);
                }
            } elseif (null === $value) {
                $this->raw('null');
            } elseif (\is_bool($value)) {
                $this->raw($value ? 'true' : 'false');
            } elseif (\is_array($value)) {
                $this->raw('[');
                $first = true;
                foreach ($value as $key => $v) {
                    if (!$first) {
                        $this->raw(', ');
                    }
                    $first = false;
                    $this->repr($key);
                    $this->raw(' => ');
                    $this->repr($v);
                }
                $this->raw(']');
            } else {
                $this->string($value);
            }

            return $this;
        }

        /**
         * @return $this
         */
        public function addDebugInfo(Node $node)
        {
            if ($node->getTemplateLine() != $this->lastLine) {
                $this->write(\sprintf("// line %d\n", $node->getTemplateLine()));

                $this->sourceLine += substr_count($this->source, "\n", $this->sourceOffset);
                $this->sourceOffset = \strlen($this->source);
                $this->debugInfo[$this->sourceLine] = $node->getTemplateLine();

                $this->lastLine = $node->getTemplateLine();
            }

            return $this;
        }

        public function getDebugInfo(): array
        {
            ksort($this->debugInfo);

            return $this->debugInfo;
        }

        /**
         * @return $this
         */
        public function indent(int $step = 1)
        {
            $this->indentation += $step;

            return $this;
        }

        /**
         * @return $this
         *
         * @throws \LogicException When trying to outdent too much so the indentation would become negative
         */
        public function outdent(int $step = 1)
        {
            // can't outdent by more steps than the current indentation level
            if ($this->indentation < $step) {
                throw new \LogicException('Unable to call outdent() as the indentation would become negative.');
            }

            $this->indentation -= $step;

            return $this;
        }

        public function getVarName(): string
        {
            return \sprintf('_v%d', $this->varNameSalt++);
        }

        private function checkForEcho(string $string): void
        {
            if ($this->didUseEcho) {
                return;
            }

            $this->didUseEcho = preg_match('/^\s*+(echo|print)\b/', $string, $m) ? $m[1] : false;
        }
    }
}

namespace Shopware\PHPExtension\Twig {
    use Shopware\PHPExtension\Twig\Error\SyntaxError;
    use Shopware\PHPExtension\Twig\ExpressionParser\Infix\DotExpressionParser;
    use Shopware\PHPExtension\Twig\ExpressionParser\Infix\FilterExpressionParser;
    use Shopware\PHPExtension\Twig\ExpressionParser\Infix\SquareBracketExpressionParser;
    use Shopware\PHPExtension\Twig\Node\Expression\ArrayExpression;
    use Shopware\PHPExtension\Twig\Node\Expression\ConstantExpression;
    use Shopware\PHPExtension\Twig\Node\Expression\Unary\NegUnary;
    use Shopware\PHPExtension\Twig\Node\Expression\Unary\PosUnary;
    use Shopware\PHPExtension\Twig\Node\Expression\Unary\SpreadUnary;
    use Shopware\PHPExtension\Twig\Node\Expression\Variable\AssignContextVariable;
    use Shopware\PHPExtension\Twig\Node\Expression\Variable\ContextVariable;
    use Shopware\PHPExtension\Twig\Node\Node;
    use Shopware\PHPExtension\Twig\Node\Nodes;

    class ExpressionParser
    {
        /**
         * @deprecated since Twig 3.21
         */
        public const OPERATOR_LEFT = 1;
        /**
         * @deprecated since Twig 3.21
         */
        public const OPERATOR_RIGHT = 2;

        public function __construct(
            private Parser $parser,
            private Environment $env,
        ) {
            \Shopware\PHPExtension\Twig\Internal\Operations::deprecate('twig/twig', '3.21', 'Class "%s" is deprecated, use "Parser::parseExpression()" instead.', __CLASS__);
        }

        public function parseExpression($precedence = 0)
        {
            if (\func_num_args() > 1) {
                \Shopware\PHPExtension\Twig\Internal\Operations::deprecate('twig/twig', '3.15', 'Passing a second argument ($allowArrow) to "%s()" is deprecated.', __METHOD__);
            }

            \Shopware\PHPExtension\Twig\Internal\Operations::deprecate('twig/twig', '3.21', 'The "%s()" method is deprecated, use "Parser::parseExpression()" instead.', __METHOD__);

            return $this->parser->parseExpression((int) $precedence);
        }

        /**
         * @deprecated since Twig 3.21
         */
        public function parsePrimaryExpression()
        {
            \Shopware\PHPExtension\Twig\Internal\Operations::deprecate('twig/twig', '3.21', 'The "%s()" method is deprecated.', __METHOD__);

            return $this->parseExpression();
        }

        /**
         * @deprecated since Twig 3.21
         */
        public function parseStringExpression()
        {
            \Shopware\PHPExtension\Twig\Internal\Operations::deprecate('twig/twig', '3.21', 'The "%s()" method is deprecated.', __METHOD__);

            return $this->parseExpression();
        }

        /**
         * @deprecated since Twig 3.11, use parseExpression() instead
         */
        public function parseArrayExpression()
        {
            \Shopware\PHPExtension\Twig\Internal\Operations::deprecate('twig/twig', '3.11', 'Calling "%s()" is deprecated, use "parseExpression()" instead.', __METHOD__);

            return $this->parseExpression();
        }

        /**
         * @deprecated since Twig 3.21
         */
        public function parseSequenceExpression()
        {
            \Shopware\PHPExtension\Twig\Internal\Operations::deprecate('twig/twig', '3.21', 'The "%s()" method is deprecated.', __METHOD__);

            return $this->parseExpression();
        }

        /**
         * @deprecated since Twig 3.11, use parseExpression() instead
         */
        public function parseHashExpression()
        {
            \Shopware\PHPExtension\Twig\Internal\Operations::deprecate('twig/twig', '3.11', 'Calling "%s()" is deprecated, use "parseExpression()" instead.', __METHOD__);

            return $this->parseExpression();
        }

        /**
         * @deprecated since Twig 3.21
         */
        public function parseMappingExpression()
        {
            \Shopware\PHPExtension\Twig\Internal\Operations::deprecate('twig/twig', '3.21', 'The "%s()" method is deprecated.', __METHOD__);

            return $this->parseExpression();
        }

        /**
         * @deprecated since Twig 3.21
         */
        public function parsePostfixExpression($node)
        {
            \Shopware\PHPExtension\Twig\Internal\Operations::deprecate('twig/twig', '3.21', 'The "%s()" method is deprecated.', __METHOD__);

            while (true) {
                $token = $this->parser->getCurrentToken();
                if ($token->test(Token::PUNCTUATION_TYPE)) {
                    if ('.' == $token->getValue() || '[' == $token->getValue()) {
                        $node = $this->parseSubscriptExpression($node);
                    } elseif ('|' == $token->getValue()) {
                        $node = $this->parseFilterExpression($node);
                    } else {
                        break;
                    }
                } else {
                    break;
                }
            }

            return $node;
        }

        /**
         * @deprecated since Twig 3.21
         */
        public function parseSubscriptExpression($node)
        {
            \Shopware\PHPExtension\Twig\Internal\Operations::deprecate('twig/twig', '3.21', 'The "%s()" method is deprecated.', __METHOD__);

            $parsers = new \ReflectionProperty($this->parser, 'parsers');

            if ('.' === $this->parser->getStream()->next()->getValue()) {
                return $parsers->getValue($this->parser)->getByClass(DotExpressionParser::class)->parse($this->parser, $node, $this->parser->getCurrentToken());
            }

            return $parsers->getValue($this->parser)->getByClass(SquareBracketExpressionParser::class)->parse($this->parser, $node, $this->parser->getCurrentToken());
        }

        /**
         * @deprecated since Twig 3.21
         */
        public function parseFilterExpression($node)
        {
            \Shopware\PHPExtension\Twig\Internal\Operations::deprecate('twig/twig', '3.21', 'The "%s()" method is deprecated.', __METHOD__);

            $this->parser->getStream()->next();

            return $this->parseFilterExpressionRaw($node);
        }

        /**
         * @deprecated since Twig 3.21
         */
        public function parseFilterExpressionRaw($node)
        {
            \Shopware\PHPExtension\Twig\Internal\Operations::deprecate('twig/twig', '3.21', 'The "%s()" method is deprecated.', __METHOD__);

            $parsers = new \ReflectionProperty($this->parser, 'parsers');

            $op = $parsers->getValue($this->parser)->getByClass(FilterExpressionParser::class);
            while (true) {
                $node = $op->parse($this->parser, $node, $this->parser->getCurrentToken());
                if (!$this->parser->getStream()->test(Token::OPERATOR_TYPE, '|')) {
                    break;
                }
                $this->parser->getStream()->next();
            }

            return $node;
        }

        /**
         * Parses arguments.
         *
         * @return Node
         *
         * @throws SyntaxError
         *
         * @deprecated since Twig 3.19 Use Shopware\PHPExtension\Twig\ExpressionParser\Infix\ArgumentsTrait::parseNamedArguments() instead
         */
        public function parseArguments()
        {
            \Shopware\PHPExtension\Twig\Internal\Operations::deprecate('twig/twig', '3.19', \sprintf('The "%s()" method is deprecated, use "Shopware\PHPExtension\Twig\ExpressionParser\Infix\ArgumentsTrait::parseNamedArguments()" instead.', __METHOD__));

            $parsePrimaryExpression = new \ReflectionMethod($this->parser, 'parsePrimaryExpression');

            $namedArguments = false;
            $definition = false;
            if (\func_num_args() > 1) {
                $definition = func_get_arg(1);
            }
            if (\func_num_args() > 0) {
                \Shopware\PHPExtension\Twig\Internal\Operations::deprecate('twig/twig', '3.15', 'Passing arguments to "%s()" is deprecated.', __METHOD__);
                $namedArguments = func_get_arg(0);
            }

            $args = [];
            $stream = $this->parser->getStream();

            $stream->expect(Token::OPERATOR_TYPE, '(', 'A list of arguments must begin with an opening parenthesis');
            $hasSpread = false;
            while (!$stream->test(Token::PUNCTUATION_TYPE, ')')) {
                if ($args) {
                    $stream->expect(Token::PUNCTUATION_TYPE, ',', 'Arguments must be separated by a comma');

                    // if the comma above was a trailing comma, early exit the argument parse loop
                    if ($stream->test(Token::PUNCTUATION_TYPE, ')')) {
                        break;
                    }
                }

                if ($definition) {
                    $token = $stream->expect(Token::NAME_TYPE, null, 'An argument must be a name');
                    $value = new ContextVariable($token->getValue(), $this->parser->getCurrentToken()->getLine());
                } else {
                    if ($stream->nextIf(Token::SPREAD_TYPE)) {
                        $hasSpread = true;
                        $value = new SpreadUnary($this->parseExpression(), $stream->getCurrent()->getLine());
                    } elseif ($hasSpread) {
                        throw new SyntaxError('Normal arguments must be placed before argument unpacking.', $stream->getCurrent()->getLine(), $stream->getSourceContext());
                    } else {
                        $value = $this->parseExpression();
                    }
                }

                $name = null;
                if ($namedArguments && (($token = $stream->nextIf(Token::OPERATOR_TYPE, '=')) || (!$definition && $token = $stream->nextIf(Token::PUNCTUATION_TYPE, ':')))) {
                    if (!$value instanceof ContextVariable) {
                        throw new SyntaxError(\sprintf('A parameter name must be a string, "%s" given.', $value::class), $token->getLine(), $stream->getSourceContext());
                    }
                    $name = $value->getAttribute('name');

                    if ($definition) {
                        $value = $parsePrimaryExpression->invoke($this->parser);

                        if (!$this->checkConstantExpression($value)) {
                            throw new SyntaxError('A default value for an argument must be a constant (a boolean, a string, a number, a sequence, or a mapping).', $token->getLine(), $stream->getSourceContext());
                        }
                    } else {
                        $value = $this->parseExpression();
                    }
                }

                if ($definition) {
                    if (null === $name) {
                        $name = $value->getAttribute('name');
                        $value = new ConstantExpression(null, $this->parser->getCurrentToken()->getLine());
                        $value->setAttribute('is_implicit', true);
                    }
                    $args[$name] = $value;
                } else {
                    if (null === $name) {
                        $args[] = $value;
                    } else {
                        $args[$name] = $value;
                    }
                }
            }
            $stream->expect(Token::PUNCTUATION_TYPE, ')', 'A list of arguments must be closed by a parenthesis');

            return new Nodes($args);
        }

        /**
         * @deprecated since Twig 3.21, use "AbstractTokenParser::parseAssignmentExpression()" instead
         */
        public function parseAssignmentExpression()
        {
            \Shopware\PHPExtension\Twig\Internal\Operations::deprecate('twig/twig', '3.21', 'The "%s()" method is deprecated, use "AbstractTokenParser::parseAssignmentExpression()" instead.', __METHOD__);

            $stream = $this->parser->getStream();
            $targets = [];
            while (true) {
                $token = $this->parser->getCurrentToken();
                if ($stream->test(Token::OPERATOR_TYPE) && preg_match(Lexer::REGEX_NAME, $token->getValue())) {
                    // in this context, string operators are variable names
                    $this->parser->getStream()->next();
                } else {
                    $stream->expect(Token::NAME_TYPE, null, 'Only variables can be assigned to');
                }
                $targets[] = new AssignContextVariable($token->getValue(), $token->getLine());

                if (!$stream->nextIf(Token::PUNCTUATION_TYPE, ',')) {
                    break;
                }
            }

            return new Nodes($targets);
        }

        /**
         * @deprecated since Twig 3.21
         */
        public function parseMultitargetExpression()
        {
            \Shopware\PHPExtension\Twig\Internal\Operations::deprecate('twig/twig', '3.21', 'The "%s()" method is deprecated.', __METHOD__);

            $targets = [];
            while (true) {
                $targets[] = $this->parseExpression();
                if (!$this->parser->getStream()->nextIf(Token::PUNCTUATION_TYPE, ',')) {
                    break;
                }
            }

            return new Nodes($targets);
        }

        // checks that the node only contains "constant" elements
        // to be removed in 4.0
        private function checkConstantExpression(Node $node): bool
        {
            if (!($node instanceof ConstantExpression || $node instanceof ArrayExpression
                || $node instanceof NegUnary || $node instanceof PosUnary
            )) {
                return false;
            }

            foreach ($node as $n) {
                if (!$this->checkConstantExpression($n)) {
                    return false;
                }
            }

            return true;
        }

        /**
         * @deprecated since Twig 3.19 Use Shopware\PHPExtension\Twig\ExpressionParser\Infix\ArgumentsTrait::parseNamedArguments() instead
         */
        public function parseOnlyArguments()
        {
            \Shopware\PHPExtension\Twig\Internal\Operations::deprecate('twig/twig', '3.19', \sprintf('The "%s()" method is deprecated, use "Shopware\PHPExtension\Twig\ExpressionParser\Infix\ArgumentsTrait::parseNamedArguments()" instead.', __METHOD__));

            return $this->parseArguments();
        }
    }
}

namespace Shopware\PHPExtension\Twig\ExpressionParser {
    abstract class AbstractExpressionParser implements ExpressionParserInterface
    {
        public function __toString(): string
        {
            return \sprintf('%s(%s)', ExpressionParserType::getType($this)->value, $this->getName());
        }

        public function getPrecedenceChange(): ?PrecedenceChange
        {
            return null;
        }

        public function getAliases(): array
        {
            return [];
        }

        public function getOperatorTokens(): array
        {
            return [$this->getName(), ...$this->getAliases()];
        }
    }
}

namespace Shopware\PHPExtension\Twig\ExpressionParser {
    interface ExpressionParserDescriptionInterface
    {
        public function getDescription(): string;
    }
}

namespace Shopware\PHPExtension\Twig\ExpressionParser {
    interface ExpressionParserInterface
    {
        public function __toString(): string;

        public function getName(): string;

        public function getPrecedence(): int;

        public function getPrecedenceChange(): ?PrecedenceChange;

        /**
         * @return array<string>
         */
        public function getAliases(): array;
    }
}

namespace Shopware\PHPExtension\Twig\ExpressionParser {
    enum ExpressionParserType: string
    {
        case Prefix = 'prefix';
        case Infix = 'infix';

        public static function getType(object $object): ExpressionParserType
        {
            if ($object instanceof PrefixExpressionParserInterface) {
                return self::Prefix;
            }
            if ($object instanceof InfixExpressionParserInterface) {
                return self::Infix;
            }

            throw new \InvalidArgumentException(\sprintf('Unsupported expression parser type: %s', $object::class));
        }
    }
}

namespace Shopware\PHPExtension\Twig\ExpressionParser {
    final class ExpressionParsers implements \IteratorAggregate
    {
        /**
         * @var array<class-string<ExpressionParserInterface>, array<string, ExpressionParserInterface>>
         */
        private array $parsersByName = [];

        /**
         * @var array<class-string<ExpressionParserInterface>, ExpressionParserInterface>
         */
        private array $parsersByClass = [];

        /**
         * @var \WeakMap<ExpressionParserInterface, array<ExpressionParserInterface>>|null
         */
        private ?\WeakMap $precedenceChanges = null;

        /**
         * @param array<ExpressionParserInterface> $parsers
         */
        public function __construct(array $parsers = [])
        {
            $this->add($parsers);
        }

        /**
         * @param array<ExpressionParserInterface> $parsers
         *
         * @return $this
         */
        public function add(array $parsers): static
        {
            foreach ($parsers as $parser) {
                if ($parser->getPrecedence() > 512 || $parser->getPrecedence() < 0) {
                    \Shopware\PHPExtension\Twig\Internal\Operations::deprecate('twig/twig', '3.21', 'Precedence for "%s" must be between 0 and 512, got %d.', $parser->getName(), $parser->getPrecedence());
                    // throw new \InvalidArgumentException(\sprintf('Precedence for "%s" must be between 0 and 512, got %d.', $parser->getName(), $parser->getPrecedence()));
                }
                $interface = $parser instanceof PrefixExpressionParserInterface ? PrefixExpressionParserInterface::class : InfixExpressionParserInterface::class;
                $this->parsersByClass[$parser::class] = $parser;
                foreach (self::getOperatorTokensFor($parser) as $token) {
                    $this->parsersByName[$interface][$token] = $parser;
                }
            }

            return $this;
        }

        /**
         * @template T of ExpressionParserInterface
         *
         * @param class-string<T> $class
         *
         * @return T|null
         */
        public function getByClass(string $class): ?ExpressionParserInterface
        {
            return $this->parsersByClass[$class] ?? null;
        }

        /**
         * @template T of ExpressionParserInterface
         *
         * @param class-string<T> $interface
         *
         * @return T|null
         */
        public function getByName(string $interface, string $name): ?ExpressionParserInterface
        {
            return $this->parsersByName[$interface][$name] ?? null;
        }

        public function getIterator(): \Traversable
        {
            $seen = [];
            foreach ($this->parsersByName as $parsers) {
                foreach ($parsers as $parser) {
                    $id = spl_object_id($parser);
                    if (!isset($seen[$id])) {
                        $seen[$id] = true;
                        yield $parser;
                    }
                }
            }
            foreach ($this->parsersByClass as $parser) {
                $id = spl_object_id($parser);
                if (!isset($seen[$id])) {
                    $seen[$id] = true;
                    yield $parser;
                }
            }
        }

        /**
         * @internal
         *
         * @return \WeakMap<ExpressionParserInterface, array<ExpressionParserInterface>>
         */
        public function getPrecedenceChanges(): \WeakMap
        {
            if (null === $this->precedenceChanges) {
                $this->precedenceChanges = new \WeakMap();
                foreach ($this as $ep) {
                    if (!$ep->getPrecedenceChange()) {
                        continue;
                    }
                    $min = min($ep->getPrecedenceChange()->getNewPrecedence(), $ep->getPrecedence());
                    $max = max($ep->getPrecedenceChange()->getNewPrecedence(), $ep->getPrecedence());
                    foreach ($this as $e) {
                        if ($e->getPrecedence() > $min && $e->getPrecedence() < $max) {
                            if (!isset($this->precedenceChanges[$e])) {
                                $this->precedenceChanges[$e] = [];
                            }
                            $this->precedenceChanges[$e][] = $ep;
                        }
                    }
                }
            }

            return $this->precedenceChanges;
        }

        /**
         * @internal
         *
         * @return array<string>
         */
        public static function getOperatorTokensFor(ExpressionParserInterface $parser): array
        {
            if (method_exists($parser, 'getOperatorTokens')) {
                return $parser->getOperatorTokens();
            }

            \Shopware\PHPExtension\Twig\Internal\Operations::deprecate('twig/twig', '3.24', 'Not implementing the "getOperatorTokens()" method in "%s" is deprecated. This method will be part of the "%s" interface in 4.0.', $parser::class, ExpressionParserInterface::class);

            return [$parser->getName(), ...$parser->getAliases()];
        }
    }
}

namespace Shopware\PHPExtension\Twig\ExpressionParser\Infix {
    use Shopware\PHPExtension\Twig\Error\SyntaxError;
    use Shopware\PHPExtension\Twig\Node\Expression\ArrayExpression;
    use Shopware\PHPExtension\Twig\Node\Expression\Binary\SetBinary;
    use Shopware\PHPExtension\Twig\Node\Expression\ConstantExpression;
    use Shopware\PHPExtension\Twig\Node\Expression\Unary\SpreadUnary;
    use Shopware\PHPExtension\Twig\Node\Expression\Variable\ContextVariable;
    use Shopware\PHPExtension\Twig\Node\Expression\Variable\LocalVariable;
    use Shopware\PHPExtension\Twig\Node\Nodes;
    use Shopware\PHPExtension\Twig\Parser;
    use Shopware\PHPExtension\Twig\Token;

    trait ArgumentsTrait
    {
        private function parseCallableArguments(Parser $parser, int $line, bool $parseOpenParenthesis = true, bool $preserveNames = false): ArrayExpression
        {
            $arguments = new ArrayExpression([], $line);
            foreach ($this->parseNamedArguments($parser, $parseOpenParenthesis) as $k => $n) {
                $arguments->addElement($n, \is_int($k) || !$preserveNames ? new LocalVariable($k, $line) : new ConstantExpression($k, $line));
            }

            return $arguments;
        }

        private function parseNamedArguments(Parser $parser, bool $parseOpenParenthesis = true): Nodes
        {
            $args = [];
            $stream = $parser->getStream();
            if ($parseOpenParenthesis) {
                $stream->expect(Token::OPERATOR_TYPE, '(', 'A list of arguments must begin with an opening parenthesis');
            }
            $hasSpread = false;
            while (!$stream->test(Token::PUNCTUATION_TYPE, ')')) {
                if ($args) {
                    $stream->expect(Token::PUNCTUATION_TYPE, ',', 'Arguments must be separated by a comma');

                    // if the comma above was a trailing comma, early exit the argument parse loop
                    if ($stream->test(Token::PUNCTUATION_TYPE, ')')) {
                        break;
                    }
                }

                if ($token = $stream->nextIf(Token::OPERATOR_TYPE, '...')) {
                    $value = new SpreadUnary($parser->parseExpression(), $token->getLine());
                    $hasSpread = true;
                } else {
                    $value = $parser->parseExpression();
                    if ($hasSpread) {
                        throw new SyntaxError('Normal arguments must be placed before argument unpacking.', $stream->getCurrent()->getLine(), $stream->getSourceContext());
                    }
                }

                $name = null;
                if ($value instanceof SetBinary) {
                    $name = $value->getNode('left')->getAttribute('name');
                    $value = $value->getNode('right');
                } elseif (($token = $stream->nextIf(Token::OPERATOR_TYPE, '=')) || ($token = $stream->nextIf(Token::PUNCTUATION_TYPE, ':'))) {
                    if (!$value instanceof ContextVariable) {
                        throw new SyntaxError(\sprintf('A parameter name must be a string, "%s" given.', $value::class), $token->getLine(), $stream->getSourceContext());
                    }
                    $name = $value->getAttribute('name');
                    $value = $parser->parseExpression();
                }

                if (null === $name) {
                    $args[] = $value;
                } else {
                    $args[$name] = $value;
                }
            }
            $stream->expect(Token::PUNCTUATION_TYPE, ')', 'A list of arguments must be closed by a parenthesis');

            return new Nodes($args);
        }
    }
}

namespace Shopware\PHPExtension\Twig\ExpressionParser\Infix {
    use Shopware\PHPExtension\Twig\ExpressionParser\AbstractExpressionParser;
    use Shopware\PHPExtension\Twig\ExpressionParser\ExpressionParserDescriptionInterface;
    use Shopware\PHPExtension\Twig\ExpressionParser\InfixAssociativity;
    use Shopware\PHPExtension\Twig\ExpressionParser\InfixExpressionParserInterface;
    use Shopware\PHPExtension\Twig\Node\Expression\AbstractExpression;
    use Shopware\PHPExtension\Twig\Node\Expression\ArrowFunctionExpression;
    use Shopware\PHPExtension\Twig\Parser;
    use Shopware\PHPExtension\Twig\Token;

    final class ArrowExpressionParser extends AbstractExpressionParser implements InfixExpressionParserInterface, ExpressionParserDescriptionInterface
    {
        public function parse(Parser $parser, AbstractExpression $expr, Token $token): AbstractExpression
        {
            // As the expression of the arrow function is independent from the current precedence, we want a precedence of 0
            return new ArrowFunctionExpression($parser->parseExpression(), $expr, $token->getLine());
        }

        public function getName(): string
        {
            return '=>';
        }

        public function getDescription(): string
        {
            return 'Arrow function (x => expr)';
        }

        public function getPrecedence(): int
        {
            return 250;
        }

        public function getAssociativity(): InfixAssociativity
        {
            return InfixAssociativity::Left;
        }
    }
}

namespace Shopware\PHPExtension\Twig\ExpressionParser\Infix {
    use Shopware\PHPExtension\Twig\Error\SyntaxError;
    use Shopware\PHPExtension\Twig\ExpressionParser\InfixAssociativity;
    use Shopware\PHPExtension\Twig\Node\Expression\AbstractExpression;
    use Shopware\PHPExtension\Twig\Node\Expression\ArrayExpression;
    use Shopware\PHPExtension\Twig\Node\Expression\Binary\AbstractBinary;
    use Shopware\PHPExtension\Twig\Node\Expression\Binary\ObjectDestructuringSetBinary;
    use Shopware\PHPExtension\Twig\Node\Expression\Binary\SequenceDestructuringSetBinary;
    use Shopware\PHPExtension\Twig\Node\Expression\Binary\SetBinary;
    use Shopware\PHPExtension\Twig\Node\Expression\EmptyExpression;
    use Shopware\PHPExtension\Twig\Node\Expression\Variable\AssignContextVariable;
    use Shopware\PHPExtension\Twig\Node\Expression\Variable\ContextVariable;
    use Shopware\PHPExtension\Twig\Parser;
    use Shopware\PHPExtension\Twig\Token;

    class AssignmentExpressionParser extends BinaryOperatorExpressionParser
    {
        public function __construct(
            string $name,
        ) {
            parent::__construct(SetBinary::class, $name, 0, InfixAssociativity::Right);
        }

        /**
         * @return AbstractBinary
         */
        public function parse(Parser $parser, AbstractExpression $left, Token $token): AbstractExpression
        {
            if (!$left instanceof ContextVariable && !$left instanceof ArrayExpression) {
                throw new SyntaxError(\sprintf('Cannot assign to "%s", only variables can be assigned.', $left::class), $token->getLine(), $parser->getStream()->getSourceContext());
            }
            $right = $parser->parseExpression(InfixAssociativity::Left === $this->getAssociativity() ? $this->getPrecedence() + 1 : $this->getPrecedence());
            $right = match ($this->getName()) {
                '=' => $right,
                default => throw new \LogicException(\sprintf('Unknown operator: %s.', $this->getName())),
            };

            if ($left instanceof ArrayExpression) {
                $pairs = $left->getKeyValuePairs();
                $isSequence = $left->isSequence();
                if (!$pairs || ($isSequence && !array_filter($pairs, static fn (array $pair): bool => !$pair['value'] instanceof EmptyExpression))) {
                    throw new SyntaxError('Cannot destructure to an empty list of variables.', $token->getLine(), $parser->getStream()->getSourceContext());
                }

                foreach ($pairs as $i => $pair) {
                    if ($pair['value'] instanceof ContextVariable && !$pair['value'] instanceof AssignContextVariable) {
                        $left->setNode(2 * $i + 1, new AssignContextVariable($pair['value']->getAttribute('name'), $pair['value']->getTemplateLine()));
                    }
                }

                if ($isSequence) {
                    return new SequenceDestructuringSetBinary($left, $right, $token->getLine());
                }

                return new ObjectDestructuringSetBinary($left, $right, $token->getLine());
            }

            return new SetBinary($left, $right, $token->getLine());
        }

        public function getDescription(): string
        {
            return 'Assignment operator';
        }
    }
}

namespace Shopware\PHPExtension\Twig\ExpressionParser\Infix {
    use Shopware\PHPExtension\Twig\ExpressionParser\AbstractExpressionParser;
    use Shopware\PHPExtension\Twig\ExpressionParser\ExpressionParserDescriptionInterface;
    use Shopware\PHPExtension\Twig\ExpressionParser\InfixAssociativity;
    use Shopware\PHPExtension\Twig\ExpressionParser\InfixExpressionParserInterface;
    use Shopware\PHPExtension\Twig\ExpressionParser\PrecedenceChange;
    use Shopware\PHPExtension\Twig\Node\Expression\AbstractExpression;
    use Shopware\PHPExtension\Twig\Node\Expression\Binary\AbstractBinary;
    use Shopware\PHPExtension\Twig\Parser;
    use Shopware\PHPExtension\Twig\Token;

    class BinaryOperatorExpressionParser extends AbstractExpressionParser implements InfixExpressionParserInterface, ExpressionParserDescriptionInterface
    {
        public function __construct(
            /** @var class-string<AbstractBinary> */
            private string $nodeClass,
            private string $name,
            private int $precedence,
            private InfixAssociativity $associativity = InfixAssociativity::Left,
            private ?PrecedenceChange $precedenceChange = null,
            private ?string $description = null,
            private array $aliases = [],
        ) {
        }

        /**
         * @return AbstractBinary
         */
        public function parse(Parser $parser, AbstractExpression $left, Token $token): AbstractExpression
        {
            $right = $parser->parseExpression(InfixAssociativity::Left === $this->getAssociativity() ? $this->getPrecedence() + 1 : $this->getPrecedence());

            return new ($this->nodeClass)($left, $right, $token->getLine());
        }

        public function getAssociativity(): InfixAssociativity
        {
            return $this->associativity;
        }

        public function getName(): string
        {
            return $this->name;
        }

        public function getDescription(): string
        {
            return $this->description ?? '';
        }

        public function getPrecedence(): int
        {
            return $this->precedence;
        }

        public function getPrecedenceChange(): ?PrecedenceChange
        {
            return $this->precedenceChange;
        }

        public function getAliases(): array
        {
            return $this->aliases;
        }
    }
}

namespace Shopware\PHPExtension\Twig\ExpressionParser\Infix {
    use Shopware\PHPExtension\Twig\ExpressionParser\AbstractExpressionParser;
    use Shopware\PHPExtension\Twig\ExpressionParser\ExpressionParserDescriptionInterface;
    use Shopware\PHPExtension\Twig\ExpressionParser\InfixAssociativity;
    use Shopware\PHPExtension\Twig\ExpressionParser\InfixExpressionParserInterface;
    use Shopware\PHPExtension\Twig\Node\Expression\AbstractExpression;
    use Shopware\PHPExtension\Twig\Node\Expression\ConstantExpression;
    use Shopware\PHPExtension\Twig\Node\Expression\Ternary\ConditionalTernary;
    use Shopware\PHPExtension\Twig\Parser;
    use Shopware\PHPExtension\Twig\Token;

    final class ConditionalTernaryExpressionParser extends AbstractExpressionParser implements InfixExpressionParserInterface, ExpressionParserDescriptionInterface
    {
        public function parse(Parser $parser, AbstractExpression $left, Token $token): AbstractExpression
        {
            $then = $parser->parseExpression($this->getPrecedence());
            if ($parser->getStream()->nextIf(Token::PUNCTUATION_TYPE, ':')) {
                // Ternary operator (expr ? expr2 : expr3)
                $else = $parser->parseExpression($this->getPrecedence());
            } else {
                // Ternary without else (expr ? expr2)
                $else = new ConstantExpression('', $token->getLine());
            }

            return new ConditionalTernary($left, $then, $else, $token->getLine());
        }

        public function getName(): string
        {
            return '?';
        }

        public function getDescription(): string
        {
            return 'Conditional operator (a ? b : c)';
        }

        public function getPrecedence(): int
        {
            return 0;
        }

        public function getAssociativity(): InfixAssociativity
        {
            return InfixAssociativity::Left;
        }
    }
}

namespace Shopware\PHPExtension\Twig\ExpressionParser\Infix {
    use Shopware\PHPExtension\Twig\Error\SyntaxError;
    use Shopware\PHPExtension\Twig\ExpressionParser\AbstractExpressionParser;
    use Shopware\PHPExtension\Twig\ExpressionParser\ExpressionParserDescriptionInterface;
    use Shopware\PHPExtension\Twig\ExpressionParser\InfixAssociativity;
    use Shopware\PHPExtension\Twig\ExpressionParser\InfixExpressionParserInterface;
    use Shopware\PHPExtension\Twig\Lexer;
    use Shopware\PHPExtension\Twig\Node\Expression\AbstractExpression;
    use Shopware\PHPExtension\Twig\Node\Expression\ArrayExpression;
    use Shopware\PHPExtension\Twig\Node\Expression\ConstantExpression;
    use Shopware\PHPExtension\Twig\Node\Expression\GetAttrExpression;
    use Shopware\PHPExtension\Twig\Node\Expression\MacroReferenceExpression;
    use Shopware\PHPExtension\Twig\Node\Expression\NameExpression;
    use Shopware\PHPExtension\Twig\Node\Expression\Variable\MacroVariable;
    use Shopware\PHPExtension\Twig\Parser;
    use Shopware\PHPExtension\Twig\Template;
    use Shopware\PHPExtension\Twig\Token;

    final class DotExpressionParser extends AbstractExpressionParser implements InfixExpressionParserInterface, ExpressionParserDescriptionInterface
    {
        use ArgumentsTrait;

        public function parse(Parser $parser, AbstractExpression $expr, Token $token): AbstractExpression
        {
            $nullSafe = '?.' === $token->getValue();
            $stream = $parser->getStream();
            $token = $stream->getCurrent();
            $lineno = $token->getLine();
            $arguments = new ArrayExpression([], $lineno);
            $type = Template::ANY_CALL;

            if ($stream->nextIf(Token::OPERATOR_TYPE, '(')) {
                $attribute = $parser->parseExpression();
                $stream->expect(Token::PUNCTUATION_TYPE, ')');
            } else {
                $token = $stream->next();
                if (
                    $token->test(Token::NAME_TYPE)
                    || $token->test(Token::NUMBER_TYPE)
                    || ($token->test(Token::OPERATOR_TYPE) && preg_match(Lexer::REGEX_NAME, $token->getValue()))
                ) {
                    $attribute = new ConstantExpression($token->getValue(), $token->getLine());
                } else {
                    throw new SyntaxError(\sprintf('Expected name or number, got value "%s" of type "%s".', $token->getValue(), $token->toEnglish()), $token->getLine(), $stream->getSourceContext());
                }
            }

            $isMacroTarget = $expr instanceof NameExpression
                && (
                    null !== $parser->getImportedSymbol('template', $expr->getAttribute('name'))
                    || '_self' === $expr->getAttribute('name')
                );

            if ($stream->test(Token::OPERATOR_TYPE, '(')) {
                $type = Template::METHOD_CALL;
                $arguments = $this->parseCallableArguments($parser, $token->getLine(), preserveNames: $isMacroTarget);
            }

            if ($isMacroTarget) {
                $name = $attribute instanceof ConstantExpression ? (string) $attribute->getAttribute('value') : $attribute;
                $node = new MacroReferenceExpression(new MacroVariable($expr->getAttribute('name'), $expr->getTemplateLine()), $name, $arguments, $expr->getTemplateLine());
                $node->setHasCallParentheses(Template::METHOD_CALL === $type);

                return $node;
            }

            return new GetAttrExpression($expr, $attribute, $arguments, $type, $lineno, $nullSafe);
        }

        public function getName(): string
        {
            return '.';
        }

        public function getAliases(): array
        {
            return ['?.'];
        }

        public function getDescription(): string
        {
            return 'Get an attribute on a variable';
        }

        public function getPrecedence(): int
        {
            return 512;
        }

        public function getAssociativity(): InfixAssociativity
        {
            return InfixAssociativity::Left;
        }
    }
}

namespace Shopware\PHPExtension\Twig\ExpressionParser\Infix {
    use Shopware\PHPExtension\Twig\Attribute\FirstClassTwigCallableReady;
    use Shopware\PHPExtension\Twig\ExpressionParser\AbstractExpressionParser;
    use Shopware\PHPExtension\Twig\ExpressionParser\ExpressionParserDescriptionInterface;
    use Shopware\PHPExtension\Twig\ExpressionParser\InfixAssociativity;
    use Shopware\PHPExtension\Twig\ExpressionParser\InfixExpressionParserInterface;
    use Shopware\PHPExtension\Twig\ExpressionParser\PrecedenceChange;
    use Shopware\PHPExtension\Twig\Node\EmptyNode;
    use Shopware\PHPExtension\Twig\Node\Expression\AbstractExpression;
    use Shopware\PHPExtension\Twig\Node\Expression\ConstantExpression;
    use Shopware\PHPExtension\Twig\Parser;
    use Shopware\PHPExtension\Twig\Token;

    final class FilterExpressionParser extends AbstractExpressionParser implements InfixExpressionParserInterface, ExpressionParserDescriptionInterface
    {
        use ArgumentsTrait;

        private $readyNodes = [];

        public function parse(Parser $parser, AbstractExpression $expr, Token $token): AbstractExpression
        {
            $stream = $parser->getStream();
            $token = $stream->expect(Token::NAME_TYPE);
            $line = $token->getLine();

            if (!$stream->test(Token::OPERATOR_TYPE, '(')) {
                $arguments = new EmptyNode();
            } else {
                $arguments = $this->parseNamedArguments($parser);
            }

            $filter = $parser->getFilter($token->getValue(), $line);

            $ready = true;
            if (!isset($this->readyNodes[$class = $filter->getNodeClass()])) {
                $this->readyNodes[$class] = (bool) (new \ReflectionClass($class))->getConstructor()->getAttributes(FirstClassTwigCallableReady::class);
            }

            if (!$ready = $this->readyNodes[$class]) {
                \Shopware\PHPExtension\Twig\Internal\Operations::deprecate('twig/twig', '3.12', 'Twig node "%s" is not marked as ready for passing a "TwigFilter" in the constructor instead of its name; please update your code and then add #[FirstClassTwigCallableReady] attribute to the constructor.', $class);
            }

            return new $class($expr, $ready ? $filter : new ConstantExpression($filter->getName(), $line), $arguments, $line);
        }

        public function getName(): string
        {
            return '|';
        }

        public function getDescription(): string
        {
            return 'Twig filter call';
        }

        public function getPrecedence(): int
        {
            return 512;
        }

        public function getPrecedenceChange(): ?PrecedenceChange
        {
            return new PrecedenceChange('twig/twig', '3.21', 300);
        }

        public function getAssociativity(): InfixAssociativity
        {
            return InfixAssociativity::Left;
        }
    }
}

namespace Shopware\PHPExtension\Twig\ExpressionParser\Infix {
    use Shopware\PHPExtension\Twig\Attribute\FirstClassTwigCallableReady;
    use Shopware\PHPExtension\Twig\Error\SyntaxError;
    use Shopware\PHPExtension\Twig\ExpressionParser\AbstractExpressionParser;
    use Shopware\PHPExtension\Twig\ExpressionParser\ExpressionParserDescriptionInterface;
    use Shopware\PHPExtension\Twig\ExpressionParser\InfixAssociativity;
    use Shopware\PHPExtension\Twig\ExpressionParser\InfixExpressionParserInterface;
    use Shopware\PHPExtension\Twig\Node\EmptyNode;
    use Shopware\PHPExtension\Twig\Node\Expression\AbstractExpression;
    use Shopware\PHPExtension\Twig\Node\Expression\MacroReferenceExpression;
    use Shopware\PHPExtension\Twig\Node\Expression\NameExpression;
    use Shopware\PHPExtension\Twig\Parser;
    use Shopware\PHPExtension\Twig\Token;

    final class FunctionExpressionParser extends AbstractExpressionParser implements InfixExpressionParserInterface, ExpressionParserDescriptionInterface
    {
        use ArgumentsTrait;

        private $readyNodes = [];

        public function parse(Parser $parser, AbstractExpression $expr, Token $token): AbstractExpression
        {
            $line = $token->getLine();
            if (!$expr instanceof NameExpression) {
                throw new SyntaxError('Function name must be an identifier.', $line, $parser->getStream()->getSourceContext());
            }

            $name = $expr->getAttribute('name');

            // A bare call to a macro imported via "from" is syntactically a function call;
            // it is resolved through the "function" imported symbol registered by
            // FromTokenParser, which maps the local alias to the macro name and the
            // template it comes from.
            if (null !== $alias = $parser->getImportedSymbol('function', $name)) {
                $arguments = $this->parseCallableArguments($parser, $line, false, true);
                $node = new MacroReferenceExpression($alias['node']->getNode('var'), $alias['name'], $arguments, $line);
                $node->setHasCallParentheses(true);

                return $node;
            }

            $args = $this->parseNamedArguments($parser, false);

            $function = $parser->getFunction($name, $line);

            if ($function->getParserCallable()) {
                $fakeNode = new EmptyNode($line);
                $fakeNode->setSourceContext($parser->getStream()->getSourceContext());

                $node = ($function->getParserCallable())($parser, $fakeNode, $args, $line);
                // remember the original function name so the sandbox can enforce
                // the `allowedFunctions` allow-list even though the parser callable
                // returned a specialized node (e.g. `parent`, `block`, `attribute`).
                $node->setAttribute('sandboxed_function_name', $name);
                $node->setAttribute('sandboxed_function', $function);

                return $node;
            }

            if (!isset($this->readyNodes[$class = $function->getNodeClass()])) {
                $this->readyNodes[$class] = (bool) (new \ReflectionClass($class))->getConstructor()->getAttributes(FirstClassTwigCallableReady::class);
            }

            if (!$ready = $this->readyNodes[$class]) {
                \Shopware\PHPExtension\Twig\Internal\Operations::deprecate('twig/twig', '3.12', 'Twig node "%s" is not marked as ready for passing a "TwigFunction" in the constructor instead of its name; please update your code and then add #[FirstClassTwigCallableReady] attribute to the constructor.', $class);
            }

            return new $class($ready ? $function : $function->getName(), $args, $line);
        }

        public function getName(): string
        {
            return '(';
        }

        public function getDescription(): string
        {
            return 'Twig function call';
        }

        public function getPrecedence(): int
        {
            return 512;
        }

        public function getAssociativity(): InfixAssociativity
        {
            return InfixAssociativity::Left;
        }
    }
}

namespace Shopware\PHPExtension\Twig\ExpressionParser\Infix {
    use Shopware\PHPExtension\Twig\Attribute\FirstClassTwigCallableReady;
    use Shopware\PHPExtension\Twig\ExpressionParser\AbstractExpressionParser;
    use Shopware\PHPExtension\Twig\ExpressionParser\ExpressionParserDescriptionInterface;
    use Shopware\PHPExtension\Twig\ExpressionParser\InfixAssociativity;
    use Shopware\PHPExtension\Twig\ExpressionParser\InfixExpressionParserInterface;
    use Shopware\PHPExtension\Twig\Node\Expression\AbstractExpression;
    use Shopware\PHPExtension\Twig\Node\Expression\ArrayExpression;
    use Shopware\PHPExtension\Twig\Node\Expression\MacroReferenceExpression;
    use Shopware\PHPExtension\Twig\Node\Expression\NameExpression;
    use Shopware\PHPExtension\Twig\Node\Nodes;
    use Shopware\PHPExtension\Twig\Parser;
    use Shopware\PHPExtension\Twig\Token;
    use Shopware\PHPExtension\Twig\TwigTest;

    class IsExpressionParser extends AbstractExpressionParser implements InfixExpressionParserInterface, ExpressionParserDescriptionInterface
    {
        use ArgumentsTrait;

        private $readyNodes = [];

        public function parse(Parser $parser, AbstractExpression $expr, Token $token): AbstractExpression
        {
            $stream = $parser->getStream();
            $test = $parser->getTest($token->getLine());

            $arguments = null;
            if ($stream->test(Token::OPERATOR_TYPE, '(')) {
                $arguments = $this->parseNamedArguments($parser);
            } elseif ($test->hasOneMandatoryArgument()) {
                $arguments = new Nodes([0 => $parser->parseExpression($this->getPrecedence())]);
            }

            if ('defined' === $test->getName()) {
                if ($expr instanceof NameExpression && null !== $alias = $parser->getImportedSymbol('function', $expr->getAttribute('name'))) {
                    $expr = new MacroReferenceExpression($alias['node']->getNode('var'), $alias['name'], new ArrayExpression([], $expr->getTemplateLine()), $expr->getTemplateLine());
                    $expr->setHasCallParentheses(false);
                }

                if ($expr instanceof MacroReferenceExpression && $expr->hasCallParentheses()) {
                    \Shopware\PHPExtension\Twig\Internal\Operations::deprecate('twig/twig', '3.29', 'Using parentheses when testing a macro with the "defined" test is deprecated and will throw a SyntaxError in Twig 4.0; remove the parentheses after the macro name in "%s" at line %d.', $stream->getSourceContext()->getName(), $expr->getTemplateLine());
                }
            }

            $ready = $test instanceof TwigTest;
            if (!isset($this->readyNodes[$class = $test->getNodeClass()])) {
                $this->readyNodes[$class] = (bool) (new \ReflectionClass($class))->getConstructor()->getAttributes(FirstClassTwigCallableReady::class);
            }

            if (!$ready = $this->readyNodes[$class]) {
                \Shopware\PHPExtension\Twig\Internal\Operations::deprecate('twig/twig', '3.12', 'Twig node "%s" is not marked as ready for passing a "TwigTest" in the constructor instead of its name; please update your code and then add #[FirstClassTwigCallableReady] attribute to the constructor.', $class);
            }

            return new $class($expr, $ready ? $test : $test->getName(), $arguments, $stream->getCurrent()->getLine());
        }

        public function getPrecedence(): int
        {
            return 100;
        }

        public function getName(): string
        {
            return 'is';
        }

        public function getDescription(): string
        {
            return 'Twig tests';
        }

        public function getAssociativity(): InfixAssociativity
        {
            return InfixAssociativity::Left;
        }
    }
}

namespace Shopware\PHPExtension\Twig\ExpressionParser\Infix {
    use Shopware\PHPExtension\Twig\Node\Expression\AbstractExpression;
    use Shopware\PHPExtension\Twig\Node\Expression\Unary\NotUnary;
    use Shopware\PHPExtension\Twig\Parser;
    use Shopware\PHPExtension\Twig\Token;

    final class IsNotExpressionParser extends IsExpressionParser
    {
        public function parse(Parser $parser, AbstractExpression $expr, Token $token): AbstractExpression
        {
            return new NotUnary(parent::parse($parser, $expr, $token), $token->getLine());
        }

        public function getName(): string
        {
            return 'is not';
        }
    }
}

namespace Shopware\PHPExtension\Twig\ExpressionParser\Infix {
    use Shopware\PHPExtension\Twig\ExpressionParser\AbstractExpressionParser;
    use Shopware\PHPExtension\Twig\ExpressionParser\ExpressionParserDescriptionInterface;
    use Shopware\PHPExtension\Twig\ExpressionParser\InfixAssociativity;
    use Shopware\PHPExtension\Twig\ExpressionParser\InfixExpressionParserInterface;
    use Shopware\PHPExtension\Twig\Node\Expression\AbstractExpression;
    use Shopware\PHPExtension\Twig\Node\Expression\ArrayExpression;
    use Shopware\PHPExtension\Twig\Node\Expression\ConstantExpression;
    use Shopware\PHPExtension\Twig\Node\Expression\GetAttrExpression;
    use Shopware\PHPExtension\Twig\Node\Nodes;
    use Shopware\PHPExtension\Twig\Parser;
    use Shopware\PHPExtension\Twig\Template;
    use Shopware\PHPExtension\Twig\Token;

    final class SquareBracketExpressionParser extends AbstractExpressionParser implements InfixExpressionParserInterface, ExpressionParserDescriptionInterface
    {
        public function parse(Parser $parser, AbstractExpression $expr, Token $token): AbstractExpression
        {
            $stream = $parser->getStream();
            $lineno = $token->getLine();
            $arguments = new ArrayExpression([], $lineno);

            // slice?
            $slice = false;
            if ($stream->test(Token::PUNCTUATION_TYPE, ':')) {
                $slice = true;
                $attribute = new ConstantExpression(0, $token->getLine());
            } else {
                $attribute = $parser->parseExpression();
            }

            if ($stream->nextIf(Token::PUNCTUATION_TYPE, ':')) {
                $slice = true;
            }

            if ($slice) {
                if ($stream->test(Token::PUNCTUATION_TYPE, ']')) {
                    $length = new ConstantExpression(null, $token->getLine());
                } else {
                    $length = $parser->parseExpression();
                }

                $filter = $parser->getFilter('slice', $token->getLine());
                $arguments = new Nodes([$attribute, $length]);
                $filter = new ($filter->getNodeClass())($expr, $filter, $arguments, $token->getLine());

                $stream->expect(Token::PUNCTUATION_TYPE, ']');

                return $filter;
            }

            $stream->expect(Token::PUNCTUATION_TYPE, ']');

            return new GetAttrExpression($expr, $attribute, $arguments, Template::ARRAY_CALL, $lineno);
        }

        public function getName(): string
        {
            return '[';
        }

        public function getDescription(): string
        {
            return 'Array access';
        }

        public function getPrecedence(): int
        {
            return 512;
        }

        public function getAssociativity(): InfixAssociativity
        {
            return InfixAssociativity::Left;
        }
    }
}

namespace Shopware\PHPExtension\Twig\ExpressionParser {
    enum InfixAssociativity
    {
        case Left;
        case Right;
    }
}

namespace Shopware\PHPExtension\Twig\ExpressionParser {
    use Shopware\PHPExtension\Twig\Error\SyntaxError;
    use Shopware\PHPExtension\Twig\Node\Expression\AbstractExpression;
    use Shopware\PHPExtension\Twig\Parser;
    use Shopware\PHPExtension\Twig\Token;

    interface InfixExpressionParserInterface extends ExpressionParserInterface
    {
        /**
         * @throws SyntaxError
         */
        public function parse(Parser $parser, AbstractExpression $left, Token $token): AbstractExpression;

        public function getAssociativity(): InfixAssociativity;
    }
}

namespace Shopware\PHPExtension\Twig\ExpressionParser {
    class PrecedenceChange
    {
        public function __construct(
            private string $package,
            private string $version,
            private int $newPrecedence,
        ) {
        }

        public function getPackage(): string
        {
            return $this->package;
        }

        public function getVersion(): string
        {
            return $this->version;
        }

        public function getNewPrecedence(): int
        {
            return $this->newPrecedence;
        }
    }
}

namespace Shopware\PHPExtension\Twig\ExpressionParser\Prefix {
    use Shopware\PHPExtension\Twig\Error\SyntaxError;
    use Shopware\PHPExtension\Twig\ExpressionParser\AbstractExpressionParser;
    use Shopware\PHPExtension\Twig\ExpressionParser\ExpressionParserDescriptionInterface;
    use Shopware\PHPExtension\Twig\ExpressionParser\PrefixExpressionParserInterface;
    use Shopware\PHPExtension\Twig\Node\Expression\AbstractExpression;
    use Shopware\PHPExtension\Twig\Node\Expression\ListExpression;
    use Shopware\PHPExtension\Twig\Node\Expression\Variable\AssignContextVariable;
    use Shopware\PHPExtension\Twig\Node\Expression\Variable\ContextVariable;
    use Shopware\PHPExtension\Twig\Parser;
    use Shopware\PHPExtension\Twig\Token;

    final class GroupingExpressionParser extends AbstractExpressionParser implements PrefixExpressionParserInterface, ExpressionParserDescriptionInterface
    {
        public function parse(Parser $parser, Token $token): AbstractExpression
        {
            $stream = $parser->getStream();
            $expr = $parser->parseExpression($this->getPrecedence());

            if ($stream->nextIf(Token::PUNCTUATION_TYPE, ')')) {
                if (!$stream->test(Token::OPERATOR_TYPE, '=>')) {
                    return $expr->setExplicitParentheses();
                }

                return new ListExpression([self::toAssignContextVariable($expr)], $token->getLine());
            }

            // determine if we are parsing an arrow function arguments
            if (!$stream->test(Token::PUNCTUATION_TYPE, ',')) {
                $stream->expect(Token::PUNCTUATION_TYPE, ')', 'An opened parenthesis is not properly closed');
            }

            $names = [$expr];
            while (true) {
                if ($stream->nextIf(Token::PUNCTUATION_TYPE, ')')) {
                    break;
                }
                $stream->expect(Token::PUNCTUATION_TYPE, ',');
                $token = $stream->expect(Token::NAME_TYPE);
                $names[] = new ContextVariable($token->getValue(), $token->getLine());
            }

            if (!$stream->test(Token::OPERATOR_TYPE, '=>')) {
                throw new SyntaxError('A list of variables must be followed by an arrow.', $stream->getCurrent()->getLine(), $stream->getSourceContext());
            }

            return new ListExpression(array_map(self::toAssignContextVariable(...), $names), $token->getLine());
        }

        private static function toAssignContextVariable(AbstractExpression $expr): AssignContextVariable
        {
            if (!$expr instanceof ContextVariable) {
                throw new SyntaxError('A list must only contain variables.', $expr->getTemplateLine(), $expr->getSourceContext());
            }

            return $expr instanceof AssignContextVariable ? $expr : new AssignContextVariable($expr->getAttribute('name'), $expr->getTemplateLine());
        }

        public function getName(): string
        {
            return '(';
        }

        public function getDescription(): string
        {
            return 'Explicit group expression (a)';
        }

        public function getPrecedence(): int
        {
            return 0;
        }
    }
}

namespace Shopware\PHPExtension\Twig\ExpressionParser\Prefix {
    use Shopware\PHPExtension\Twig\Error\SyntaxError;
    use Shopware\PHPExtension\Twig\ExpressionParser\AbstractExpressionParser;
    use Shopware\PHPExtension\Twig\ExpressionParser\ExpressionParserDescriptionInterface;
    use Shopware\PHPExtension\Twig\ExpressionParser\PrefixExpressionParserInterface;
    use Shopware\PHPExtension\Twig\Lexer;
    use Shopware\PHPExtension\Twig\Node\Expression\AbstractExpression;
    use Shopware\PHPExtension\Twig\Node\Expression\ArrayExpression;
    use Shopware\PHPExtension\Twig\Node\Expression\Binary\ConcatBinary;
    use Shopware\PHPExtension\Twig\Node\Expression\ConstantExpression;
    use Shopware\PHPExtension\Twig\Node\Expression\EmptyExpression;
    use Shopware\PHPExtension\Twig\Node\Expression\Unary\SpreadUnary;
    use Shopware\PHPExtension\Twig\Node\Expression\Variable\ContextVariable;
    use Shopware\PHPExtension\Twig\Parser;
    use Shopware\PHPExtension\Twig\Token;

    final class LiteralExpressionParser extends AbstractExpressionParser implements PrefixExpressionParserInterface, ExpressionParserDescriptionInterface
    {
        public function parse(Parser $parser, Token $token): AbstractExpression
        {
            $stream = $parser->getStream();
            switch (true) {
                case $token->test(Token::NAME_TYPE):
                    $stream->next();
                    switch ($token->getValue()) {
                        case 'true':
                        case 'TRUE':
                            return new ConstantExpression(true, $token->getLine());

                        case 'false':
                        case 'FALSE':
                            return new ConstantExpression(false, $token->getLine());

                        case 'none':
                        case 'NONE':
                        case 'null':
                        case 'NULL':
                            return new ConstantExpression(null, $token->getLine());

                        default:
                            return new ContextVariable($token->getValue(), $token->getLine());
                    }

                    // no break
                case $token->test(Token::NUMBER_TYPE):
                    $stream->next();

                    return new ConstantExpression($token->getValue(), $token->getLine());

                case $token->test(Token::STRING_TYPE):
                case $token->test(Token::INTERPOLATION_START_TYPE):
                    return $this->parseStringExpression($parser);

                case $token->test(Token::PUNCTUATION_TYPE):
                    // In 4.0, we should always return the node or throw an error for default
                    if ($node = match ($token->getValue()) {
                        '{' => $this->parseMappingExpression($parser),
                        default => null,
                    }) {
                        return $node;
                    }

                    // no break
                case $token->test(Token::OPERATOR_TYPE):
                    if ('[' === $token->getValue()) {
                        return $this->parseSequenceExpression($parser);
                    }

                    if (preg_match(Lexer::REGEX_NAME, $token->getValue(), $matches) && $matches[0] == $token->getValue()) {
                        // in this context, string operators are variable names
                        $stream->next();

                        return new ContextVariable($token->getValue(), $token->getLine());
                    }

                    // no break
                default:
                    throw new SyntaxError(\sprintf('Unexpected token "%s" of value "%s".', $token->toEnglish(), $token->getValue()), $token->getLine(), $stream->getSourceContext());
            }
        }

        public function getName(): string
        {
            return 'literal';
        }

        public function getOperatorTokens(): array
        {
            return [];
        }

        public function getDescription(): string
        {
            return 'A literal value (boolean, string, number, sequence, mapping, ...)';
        }

        public function getPrecedence(): int
        {
            // not used
            return 0;
        }

        private function parseStringExpression(Parser $parser)
        {
            $stream = $parser->getStream();

            $nodes = [];
            // a string cannot be followed by another string in a single expression
            $nextCanBeString = true;
            while (true) {
                if ($nextCanBeString && $token = $stream->nextIf(Token::STRING_TYPE)) {
                    $nodes[] = new ConstantExpression($token->getValue(), $token->getLine());
                    $nextCanBeString = false;
                } elseif ($stream->nextIf(Token::INTERPOLATION_START_TYPE)) {
                    $nodes[] = $parser->parseExpression();
                    $stream->expect(Token::INTERPOLATION_END_TYPE);
                    $nextCanBeString = true;
                } else {
                    break;
                }
            }

            $expr = array_shift($nodes);
            foreach ($nodes as $node) {
                $expr = new ConcatBinary($expr, $node, $node->getTemplateLine());
            }

            return $expr;
        }

        private function parseSequenceExpression(Parser $parser)
        {
            $stream = $parser->getStream();
            $stream->expect(Token::OPERATOR_TYPE, '[', 'A sequence element was expected');

            $node = new ArrayExpression([], $stream->getCurrent()->getLine());
            $first = true;
            while (!$stream->test(Token::PUNCTUATION_TYPE, ']')) {
                if (!$first) {
                    $stream->expect(Token::PUNCTUATION_TYPE, ',', 'A sequence element must be followed by a comma');

                    // trailing ,?
                    if ($stream->test(Token::PUNCTUATION_TYPE, ']')) {
                        break;
                    }
                }
                $first = false;

                // Check for empty slots (comma with no expression)
                if ($stream->test(Token::PUNCTUATION_TYPE, ',')) {
                    $node->addElement(new EmptyExpression($stream->getCurrent()->getLine()));
                } elseif ($token = $stream->nextIf(Token::OPERATOR_TYPE, '...')) {
                    $node->addElement(new SpreadUnary($parser->parseExpression(), $token->getLine()));
                } else {
                    $node->addElement($parser->parseExpression());
                }
            }
            $stream->expect(Token::PUNCTUATION_TYPE, ']', 'An opened sequence is not properly closed');

            return $node;
        }

        private function parseMappingExpression(Parser $parser)
        {
            $stream = $parser->getStream();
            $stream->expect(Token::PUNCTUATION_TYPE, '{', 'A mapping element was expected');

            $node = new ArrayExpression([], $stream->getCurrent()->getLine());
            $first = true;
            while (!$stream->test(Token::PUNCTUATION_TYPE, '}')) {
                if (!$first) {
                    $stream->expect(Token::PUNCTUATION_TYPE, ',', 'A mapping value must be followed by a comma');

                    // trailing ,?
                    if ($stream->test(Token::PUNCTUATION_TYPE, '}')) {
                        break;
                    }
                }
                $first = false;

                if ($token = $stream->nextIf(Token::OPERATOR_TYPE, '...')) {
                    $node->addElement(new SpreadUnary($parser->parseExpression(), $token->getLine()));

                    continue;
                }

                // a mapping key can be:
                //
                //  * a number -- 12
                //  * a string -- 'a'
                //  * a name, which is equivalent to a string -- a
                //  * an expression, which must be enclosed in parentheses -- (1 + 2)
                if ($token = $stream->nextIf(Token::NAME_TYPE)) {
                    $key = new ConstantExpression($token->getValue(), $token->getLine());

                    // {a} is a shortcut for {a:a}
                    if ($stream->test(Token::PUNCTUATION_TYPE, [',', '}'])) {
                        $value = new ContextVariable($key->getAttribute('value'), $key->getTemplateLine());
                        $node->addElement($value, $key);
                        continue;
                    }
                } elseif (($token = $stream->nextIf(Token::STRING_TYPE)) || $token = $stream->nextIf(Token::NUMBER_TYPE)) {
                    $key = new ConstantExpression($token->getValue(), $token->getLine());
                } elseif ($stream->test(Token::OPERATOR_TYPE, '(')) {
                    $key = $parser->parseExpression();
                } else {
                    $current = $stream->getCurrent();

                    throw new SyntaxError(\sprintf('A mapping key must be a quoted string, a number, a name, or an expression enclosed in parentheses (unexpected token "%s" of value "%s".', $current->toEnglish(), $current->getValue()), $current->getLine(), $stream->getSourceContext());
                }

                $stream->expect(Token::PUNCTUATION_TYPE, ':', 'A mapping key must be followed by a colon (:)');
                $value = $parser->parseExpression();

                $node->addElement($value, $key);
            }
            $stream->expect(Token::PUNCTUATION_TYPE, '}', 'An opened mapping is not properly closed');

            return $node;
        }
    }
}

namespace Shopware\PHPExtension\Twig\ExpressionParser\Prefix {
    use Shopware\PHPExtension\Twig\Error\SyntaxError;
    use Shopware\PHPExtension\Twig\ExpressionParser\AbstractExpressionParser;
    use Shopware\PHPExtension\Twig\ExpressionParser\ExpressionParserDescriptionInterface;
    use Shopware\PHPExtension\Twig\ExpressionParser\PrefixExpressionParserInterface;
    use Shopware\PHPExtension\Twig\Node\Expression\AbstractExpression;
    use Shopware\PHPExtension\Twig\Parser;
    use Shopware\PHPExtension\Twig\Token;

    final class SpreadExpressionParser extends AbstractExpressionParser implements PrefixExpressionParserInterface, ExpressionParserDescriptionInterface
    {
        public function parse(Parser $parser, Token $token): AbstractExpression
        {
            throw new SyntaxError('The spread operator can only be used on sequence elements, mapping elements, and call arguments.', $token->getLine(), $parser->getStream()->getSourceContext());
        }

        public function getName(): string
        {
            return '...';
        }

        public function getDescription(): string
        {
            return 'Spread operator';
        }

        public function getPrecedence(): int
        {
            return 512;
        }
    }
}

namespace Shopware\PHPExtension\Twig\ExpressionParser\Prefix {
    use Shopware\PHPExtension\Twig\ExpressionParser\AbstractExpressionParser;
    use Shopware\PHPExtension\Twig\ExpressionParser\ExpressionParserDescriptionInterface;
    use Shopware\PHPExtension\Twig\ExpressionParser\PrecedenceChange;
    use Shopware\PHPExtension\Twig\ExpressionParser\PrefixExpressionParserInterface;
    use Shopware\PHPExtension\Twig\Node\Expression\AbstractExpression;
    use Shopware\PHPExtension\Twig\Node\Expression\Unary\AbstractUnary;
    use Shopware\PHPExtension\Twig\Parser;
    use Shopware\PHPExtension\Twig\Token;

    final class UnaryOperatorExpressionParser extends AbstractExpressionParser implements PrefixExpressionParserInterface, ExpressionParserDescriptionInterface
    {
        public function __construct(
            /** @var class-string<AbstractUnary> */
            private string $nodeClass,
            private string $name,
            private int $precedence,
            private ?PrecedenceChange $precedenceChange = null,
            private ?string $description = null,
            private array $aliases = [],
            private ?int $operandPrecedence = null,
        ) {
        }

        /**
         * @return AbstractUnary
         */
        public function parse(Parser $parser, Token $token): AbstractExpression
        {
            return new ($this->nodeClass)($parser->parseExpression($this->operandPrecedence ?? $this->precedence), $token->getLine());
        }

        public function getName(): string
        {
            return $this->name;
        }

        public function getDescription(): string
        {
            return $this->description ?? '';
        }

        public function getPrecedence(): int
        {
            return $this->precedence;
        }

        public function getPrecedenceChange(): ?PrecedenceChange
        {
            return $this->precedenceChange;
        }

        public function getAliases(): array
        {
            return $this->aliases;
        }
    }
}

namespace Shopware\PHPExtension\Twig\ExpressionParser {
    use Shopware\PHPExtension\Twig\Error\SyntaxError;
    use Shopware\PHPExtension\Twig\Node\Expression\AbstractExpression;
    use Shopware\PHPExtension\Twig\Parser;
    use Shopware\PHPExtension\Twig\Token;

    interface PrefixExpressionParserInterface extends ExpressionParserInterface
    {
        /**
         * @throws SyntaxError
         */
        public function parse(Parser $parser, Token $token): AbstractExpression;
    }
}

namespace Shopware\PHPExtension\Twig\Extension {
    use Shopware\PHPExtension\Twig\NodeVisitor\NodeVisitorInterface;
    use Shopware\PHPExtension\Twig\TokenParser\TokenParserInterface;
    use Shopware\PHPExtension\Twig\TwigFilter;
    use Shopware\PHPExtension\Twig\TwigFunction;
    use Shopware\PHPExtension\Twig\TwigTest;

    final class StagingExtension extends AbstractExtension
    {
        private $functions = [];
        private $filters = [];
        private $visitors = [];
        private $tokenParsers = [];
        private $tests = [];

        public function addFunction(TwigFunction $function): void
        {
            if (isset($this->functions[$function->getName()])) {
                throw new \LogicException(\sprintf('Function "%s" is already registered.', $function->getName()));
            }

            $this->functions[$function->getName()] = $function;
        }

        public function getFunctions(): array
        {
            return $this->functions;
        }

        public function addFilter(TwigFilter $filter): void
        {
            if (isset($this->filters[$filter->getName()])) {
                throw new \LogicException(\sprintf('Filter "%s" is already registered.', $filter->getName()));
            }

            $this->filters[$filter->getName()] = $filter;
        }

        public function getFilters(): array
        {
            return $this->filters;
        }

        public function addNodeVisitor(NodeVisitorInterface $visitor): void
        {
            $this->visitors[] = $visitor;
        }

        public function getNodeVisitors(): array
        {
            return $this->visitors;
        }

        public function addTokenParser(TokenParserInterface $parser): void
        {
            if (isset($this->tokenParsers[$parser->getTag()])) {
                throw new \LogicException(\sprintf('Tag "%s" is already registered.', $parser->getTag()));
            }

            $this->tokenParsers[$parser->getTag()] = $parser;
        }

        public function getTokenParsers(): array
        {
            return $this->tokenParsers;
        }

        public function addTest(TwigTest $test): void
        {
            if (isset($this->tests[$test->getName()])) {
                throw new \LogicException(\sprintf('Test "%s" is already registered.', $test->getName()));
            }

            $this->tests[$test->getName()] = $test;
        }

        public function getTests(): array
        {
            return $this->tests;
        }
    }
}

namespace Shopware\PHPExtension\Twig {
    use Shopware\PHPExtension\Twig\Error\SyntaxError;
    use Shopware\PHPExtension\Twig\ExpressionParser\ExpressionParsers;

    class Lexer
    {
        private $isInitialized = false;

        private $tokens;
        private $code;
        private $cursor;
        private $lineno;
        private $end;
        private $state;
        private $states;
        private $brackets;
        private $env;
        private $source;
        private $options;
        private $regexes;
        private $position;
        private $positions;
        private $currentVarBlockLine;
        /** @var list<string> */
        private array $documentation = [];
        private array $openingBrackets = ['{', '(', '['];
        private array $closingBrackets = ['}', ')', ']'];

        public const STATE_DATA = 0;
        public const STATE_BLOCK = 1;
        public const STATE_VAR = 2;
        public const STATE_STRING = 3;
        public const STATE_INTERPOLATION = 4;

        public const REGEX_NAME = '/[a-zA-Z_\x7f-\xff][a-zA-Z0-9_\x7f-\xff]*/A';
        public const REGEX_STRING = '/"([^#"\\\\]*(?:\\\\.[^#"\\\\]*)*)"|\'([^\'\\\\]*(?:\\\\.[^\'\\\\]*)*)\'/As';

        public const REGEX_NUMBER = '/(?(DEFINE)
            (?<LNUM>[0-9]+(_[0-9]+)*)               # Integers (with underscores)   123_456
            (?<FRAC>\.(?&LNUM))                     # Fractional part               .456
            (?<EXPONENT>[eE][+-]?(?&LNUM))          # Exponent part                 E+10
            (?<DNUM>(?&LNUM)(?:(?&FRAC))?)          # Decimal number                123_456.456
        )(?:(?&DNUM)(?:(?&EXPONENT))?)              #                               123_456.456E+10
        /Ax';

        public const REGEX_DQ_STRING_DELIM = '/"/A';
        public const REGEX_DQ_STRING_PART = '/[^#"\\\\]*(?:(?:\\\\.|#(?!\{))[^#"\\\\]*)*/As';
        public const REGEX_INLINE_COMMENT = '/#[^\n]*/A';
        public const PUNCTUATION = '()[]{}?:.,|';

        private const REGEX_RAW_INLINE_COMMENT = '/#[^\r\n]*/A';

        private const SPECIAL_CHARS = [
            'f' => "\f",
            'n' => "\n",
            'r' => "\r",
            't' => "\t",
            'v' => "\v",
        ];

        public function __construct(Environment $env, array $options = [])
        {
            $this->env = $env;

            $this->options = array_merge([
                'tag_comment' => ['{#', '#}'],
                'tag_block' => ['{%', '%}'],
                'tag_variable' => ['{{', '}}'],
                'whitespace_trim' => '-',
                'whitespace_line_trim' => '~',
                'whitespace_line_chars' => ' \t\0\x0B',
                'interpolation' => ['#{', '}'],
            ], $options);
        }

        private function initialize(): void
        {
            if ($this->isInitialized) {
                return;
            }

            // when the comment closing tag starts with "#" (as "#}" does), the empty comment ("{##}")
            // starts like a documentation comment ("{##"); make sure it keeps lexing as a comment
            $emptyCommentLookahead = str_starts_with($this->options['tag_comment'][1], '#') ? '(?!'.preg_quote(substr($this->options['tag_comment'][1], 1), '#').')' : '';

            // when PHP 7.3 is the min version, we will be able to remove the '#' part in preg_quote as it's part of the default
            $this->regexes = [
                // }}
                'lex_var' => '{
                    \s*
                    (?:'.
                        preg_quote($this->options['whitespace_trim'].$this->options['tag_variable'][1], '#').'\s*'. // -}}\s*
                        '|'.
                        preg_quote($this->options['whitespace_line_trim'].$this->options['tag_variable'][1], '#').'['.$this->options['whitespace_line_chars'].']*'. // ~}}[ \t\0\x0B]*
                        '|'.
                        preg_quote($this->options['tag_variable'][1], '#'). // }}
                    ')
                }Ax',

                // %}
                'lex_block' => '{
                    \s*
                    (?:'.
                        preg_quote($this->options['whitespace_trim'].$this->options['tag_block'][1], '#').'\s*\n?'. // -%}\s*\n?
                        '|'.
                        preg_quote($this->options['whitespace_line_trim'].$this->options['tag_block'][1], '#').'['.$this->options['whitespace_line_chars'].']*'. // ~%}[ \t\0\x0B]*
                        '|'.
                        preg_quote($this->options['tag_block'][1], '#').'(?:\r\n?|\n)?'. // %}(?:\r\n?|\n)?
                    ')
                }Ax',

                // {% endverbatim %}
                'lex_raw_data' => '{'.
                    preg_quote($this->options['tag_block'][0], '#'). // {%
                    '('.
                        $this->options['whitespace_trim']. // -
                        '|'.
                        $this->options['whitespace_line_trim']. // ~
                    ')?\s*endverbatim\s*'.
                    '(?:'.
                        preg_quote($this->options['whitespace_trim'].$this->options['tag_block'][1], '#').'\s*'. // -%}
                        '|'.
                        preg_quote($this->options['whitespace_line_trim'].$this->options['tag_block'][1], '#').'['.$this->options['whitespace_line_chars'].']*'. // ~%}[ \t\0\x0B]*
                        '|'.
                        preg_quote($this->options['tag_block'][1], '#'). // %}
                    ')
                }sx',

                'operator' => $this->getOperatorRegex(),

                // #}
                'lex_comment' => '{
                    (?:'.
                        preg_quote($this->options['whitespace_trim'].$this->options['tag_comment'][1], '#').'\s*\n?'. // -#}\s*\n?
                        '|'.
                        preg_quote($this->options['whitespace_line_trim'].$this->options['tag_comment'][1], '#').'['.$this->options['whitespace_line_chars'].']*'. // ~#}[ \t\0\x0B]*
                        '|'.
                        preg_quote($this->options['tag_comment'][1], '#').'(?:\r\n?|\n)?'. // #}(?:\r\n?|\n)?
                    ')
                }sx',

                // #} or ##}
                'lex_documentation_comment' => '{
                    (?:'.
                        preg_quote($this->options['whitespace_trim'].'#'.$this->options['tag_comment'][1], '#').'\s*\n?'. // -##}\s*\n?
                        '|'.
                        preg_quote($this->options['whitespace_line_trim'].'#'.$this->options['tag_comment'][1], '#').'['.$this->options['whitespace_line_chars'].']*'. // ~##}[ \t\0\x0B]*
                        '|'.
                        preg_quote($this->options['whitespace_trim'].$this->options['tag_comment'][1], '#').'\s*\n?'. // -#}\s*\n?
                        '|'.
                        preg_quote($this->options['whitespace_line_trim'].$this->options['tag_comment'][1], '#').'['.$this->options['whitespace_line_chars'].']*'. // ~#}[ \t\0\x0B]*
                        '|'.
                        preg_quote($this->options['tag_comment'][1], '#').'(?:\r\n?|\n)?'. // #}(?:\r\n?|\n)?
                    ')
                }sx',

                // verbatim %}
                'lex_block_raw' => '{
                    \s*verbatim\s*
                    (?:'.
                        preg_quote($this->options['whitespace_trim'].$this->options['tag_block'][1], '#').'\s*'. // -%}\s*
                        '|'.
                        preg_quote($this->options['whitespace_line_trim'].$this->options['tag_block'][1], '#').'['.$this->options['whitespace_line_chars'].']*'. // ~%}[ \t\0\x0B]*
                        '|'.
                        preg_quote($this->options['tag_block'][1], '#'). // %}
                    ')
                }Asx',

                'lex_block_line' => '{\s*line\s+(\d+)\s*'.preg_quote($this->options['tag_block'][1], '#').'}As',

                // {{ or {% or {#
                'lex_tokens_start' => '{
                    ('.
                        preg_quote($this->options['tag_variable'][0], '#'). // {{
                        '|'.
                        preg_quote($this->options['tag_block'][0], '#'). // {%
                        '|'.
                        preg_quote($this->options['tag_comment'][0].'#', '#').$emptyCommentLookahead. // {## (but not the empty comment {##})
                        '|'.
                        preg_quote($this->options['tag_comment'][0], '#'). // {#
                    ')('.
                        preg_quote($this->options['whitespace_trim'], '#'). // -
                        '|'.
                        preg_quote($this->options['whitespace_line_trim'], '#'). // ~
                    ')?
                }sx',
                'interpolation_start' => '{'.preg_quote($this->options['interpolation'][0], '#').'\s*}A',
                'interpolation_end' => '{\s*'.preg_quote($this->options['interpolation'][1], '#').'}A',
            ];

            $this->isInitialized = true;
        }

        public function tokenize(Source $source): TokenStream
        {
            $this->initialize();

            $this->source = $source;
            $this->code = $source->getCode();
            $this->cursor = 0;
            $this->lineno = 1;
            $this->end = \strlen($this->code);
            $this->tokens = [];
            $this->state = self::STATE_DATA;
            $this->states = [];
            $this->brackets = [];
            $this->position = -1;
            $this->documentation = [];

            // find all token starts in one go
            preg_match_all($this->regexes['lex_tokens_start'], $this->code, $matches, \PREG_OFFSET_CAPTURE);
            $this->positions = $matches;

            while ($this->cursor < $this->end) {
                // dispatch to the lexing functions depending
                // on the current state
                switch ($this->state) {
                    case self::STATE_DATA:
                        $this->lexData();
                        break;

                    case self::STATE_BLOCK:
                        $this->lexBlock();
                        break;

                    case self::STATE_VAR:
                        $this->lexVar();
                        break;

                    case self::STATE_STRING:
                        $this->lexString();
                        break;

                    case self::STATE_INTERPOLATION:
                        $this->lexInterpolation();
                        break;
                }
            }

            $this->pushToken(Token::EOF_TYPE);

            if ($this->brackets) {
                [$expect, $lineno] = array_pop($this->brackets);
                throw new SyntaxError(\sprintf('Unclosed "%s".', $expect), $lineno, $this->source);
            }

            return new TokenStream($this->tokens, $this->source);
        }

        private function lexData(): void
        {
            // if no matches are left we return the rest of the template as simple text token
            if ($this->position == \count($this->positions[0]) - 1) {
                $text = substr($this->code, $this->cursor);
                $this->pushToken(Token::TEXT_TYPE, $this->normalizeNewlines($text));
                $this->moveCursor($text);

                return;
            }

            // Find the first token after the current cursor
            $position = $this->positions[0][++$this->position];
            while ($position[1] < $this->cursor) {
                if ($this->position == \count($this->positions[0]) - 1) {
                    return;
                }
                $position = $this->positions[0][++$this->position];
            }

            // push the template text first
            $text = $textContent = substr($this->code, $this->cursor, $position[1] - $this->cursor);

            // trim?
            if (isset($this->positions[2][$this->position][0])) {
                if ($this->options['whitespace_trim'] === $this->positions[2][$this->position][0]) {
                    // whitespace_trim detected ({%-, {{- or {#-)
                    $text = rtrim($text);
                } elseif ($this->options['whitespace_line_trim'] === $this->positions[2][$this->position][0]) {
                    // whitespace_line_trim detected ({%~, {{~ or {#~)
                    // don't trim \r and \n
                    $text = rtrim($text, " \t\0\x0B");
                }
            }
            $this->pushToken(Token::TEXT_TYPE, $this->normalizeNewlines($text));
            $this->moveCursor($textContent);

            switch ($this->positions[1][$this->position][0]) {
                case $this->options['tag_comment'][0].'#':
                    $this->moveCursor($position[0]);
                    $this->lexComment(true);
                    break;

                case $this->options['tag_comment'][0]:
                    $this->moveCursor($position[0]);
                    $this->lexComment();
                    break;

                case $this->options['tag_block'][0]:
                    $lineno = $this->lineno;
                    $cursor = $this->cursor;
                    $this->moveCursor($position[0]);

                    // raw data?
                    if (preg_match($this->regexes['lex_block_raw'], $this->code, $match, 0, $this->cursor)) {
                        $this->documentation = [];
                        $this->moveCursor($match[0]);
                        $this->lexRawData();
                    // {% line \d+ %}
                    } elseif (preg_match($this->regexes['lex_block_line'], $this->code, $match, 0, $this->cursor)) {
                        $this->documentation = [];
                        $this->moveCursor($match[0]);
                        $this->lineno = (int) $match[1];
                    } else {
                        $this->pushToken(Token::BLOCK_START_TYPE, '', $cursor, $lineno);
                        $this->pushState(self::STATE_BLOCK);
                        $this->currentVarBlockLine = $this->lineno;
                    }
                    break;

                case $this->options['tag_variable'][0]:
                    $lineno = $this->lineno;
                    $cursor = $this->cursor;
                    $this->moveCursor($position[0]);
                    $this->pushToken(Token::VAR_START_TYPE, '', $cursor, $lineno);
                    $this->pushState(self::STATE_VAR);
                    $this->currentVarBlockLine = $this->lineno;
                    break;
            }
        }

        private function lexBlock(): void
        {
            if (!$this->brackets && preg_match($this->regexes['lex_block'], $this->code, $match, 0, $this->cursor)) {
                $this->pushClosingToken(Token::BLOCK_END_TYPE, $match[0]);
                $this->popState();
            } else {
                $this->lexExpression();
            }
        }

        private function lexVar(): void
        {
            if (!$this->brackets && preg_match($this->regexes['lex_var'], $this->code, $match, 0, $this->cursor)) {
                $this->pushClosingToken(Token::VAR_END_TYPE, $match[0]);
                $this->popState();
            } else {
                $this->lexExpression();
            }
        }

        private function lexExpression(): void
        {
            // whitespace
            if (preg_match('/\s+/A', $this->code, $match, 0, $this->cursor)) {
                $this->moveCursor($match[0]);

                if ($this->cursor >= $this->end) {
                    throw new SyntaxError(\sprintf('Unclosed "%s".', self::STATE_BLOCK === $this->state ? 'block' : 'variable'), $this->currentVarBlockLine, $this->source);
                }
            }

            // operators
            if (preg_match($this->regexes['operator'], $this->code, $match, 0, $this->cursor)) {
                $operator = preg_replace('/\s+/', ' ', $match[0]);
                if (\in_array($operator, $this->openingBrackets, true)) {
                    $this->checkBrackets($operator);
                }
                $this->pushToken(Token::OPERATOR_TYPE, $operator);
                $this->moveCursor($match[0]);
            }
            // names
            elseif (preg_match(self::REGEX_NAME, $this->code, $match, 0, $this->cursor)) {
                $this->pushToken(Token::NAME_TYPE, $match[0]);
                $this->moveCursor($match[0]);
            }
            // numbers
            elseif (preg_match(self::REGEX_NUMBER, $this->code, $match, 0, $this->cursor)) {
                $this->pushToken(Token::NUMBER_TYPE, 0 + str_replace('_', '', $match[0]));
                $this->moveCursor($match[0]);
            }
            // punctuation
            elseif (str_contains(self::PUNCTUATION, $this->code[$this->cursor])) {
                $this->checkBrackets($this->code[$this->cursor]);
                $this->pushToken(Token::PUNCTUATION_TYPE, $this->code[$this->cursor]);
                $this->moveCursor($this->code[$this->cursor]);
            }
            // strings
            elseif (preg_match(self::REGEX_STRING, $this->code, $match, 0, $this->cursor)) {
                $this->pushToken(Token::STRING_TYPE, $this->stripcslashes($this->normalizeNewlines(substr($match[0], 1, -1)), substr($match[0], 0, 1)));
                $this->moveCursor($match[0]);
            }
            // opening double quoted string
            elseif (preg_match(self::REGEX_DQ_STRING_DELIM, $this->code, $match, 0, $this->cursor)) {
                $this->brackets[] = ['"', $this->lineno];
                $this->pushState(self::STATE_STRING);
                $this->moveCursor($match[0]);
            }
            // inline comment
            elseif (preg_match(self::REGEX_RAW_INLINE_COMMENT, $this->code, $match, 0, $this->cursor)) {
                if (str_starts_with($match[0], '##')) {
                    $this->addDocumentation(substr($match[0], 2));
                }
                $this->moveCursor($match[0]);
            }
            // unlexable
            else {
                throw new SyntaxError(\sprintf('Unexpected character "%s".', $this->code[$this->cursor]), $this->lineno, $this->source, columnno: $this->source->getColumn($this->cursor));
            }
        }

        private function stripcslashes(string $str, string $quoteType): string
        {
            $result = '';
            $length = \strlen($str);

            $i = 0;
            while ($i < $length) {
                if (false === $pos = strpos($str, '\\', $i)) {
                    $result .= substr($str, $i);
                    break;
                }

                $result .= substr($str, $i, $pos - $i);
                $i = $pos + 1;

                if ($i >= $length) {
                    $result .= '\\';
                    break;
                }

                $nextChar = $str[$i];

                if (isset(self::SPECIAL_CHARS[$nextChar])) {
                    $result .= self::SPECIAL_CHARS[$nextChar];
                } elseif ('\\' === $nextChar) {
                    $result .= $nextChar;
                } elseif ("'" === $nextChar || '"' === $nextChar) {
                    if ($nextChar !== $quoteType) {
                        \Shopware\PHPExtension\Twig\Internal\Operations::deprecate('twig/twig', '3.12', 'Character "%s" should not be escaped; the "\" character is ignored in Twig 3 but will not be in Twig 4. Please remove the extra "\" character at position %d in "%s" at line %d.', $nextChar, $i + 1, $this->source->getName(), $this->lineno);
                    }
                    $result .= $nextChar;
                } elseif ('#' === $nextChar && $i + 1 < $length && '{' === $str[$i + 1]) {
                    $result .= '#{';
                    ++$i;
                } elseif ('x' === $nextChar && $i + 1 < $length && ctype_xdigit($str[$i + 1])) {
                    $hex = $str[++$i];
                    if ($i + 1 < $length && ctype_xdigit($str[$i + 1])) {
                        $hex .= $str[++$i];
                    }
                    $result .= \chr(hexdec($hex));
                } elseif (ctype_digit($nextChar) && $nextChar < '8') {
                    $octal = $nextChar;
                    while ($i + 1 < $length && ctype_digit($str[$i + 1]) && $str[$i + 1] < '8' && \strlen($octal) < 3) {
                        $octal .= $str[++$i];
                    }
                    $result .= \chr(octdec($octal) % 256);
                } else {
                    \Shopware\PHPExtension\Twig\Internal\Operations::deprecate('twig/twig', '3.12', 'Character "%s" should not be escaped; the "\" character is ignored in Twig 3 but will not be in Twig 4. Please remove the extra "\" character at position %d in "%s" at line %d.', $nextChar, $i + 1, $this->source->getName(), $this->lineno);
                    $result .= $nextChar;
                }

                ++$i;
            }

            return $result;
        }

        private function lexRawData(): void
        {
            if (!preg_match($this->regexes['lex_raw_data'], $this->code, $match, \PREG_OFFSET_CAPTURE, $this->cursor)) {
                throw new SyntaxError('Unexpected end of file: Unclosed "verbatim" block.', $this->lineno, $this->source);
            }

            $offset = $this->cursor;
            $text = substr($this->code, $this->cursor, $match[0][1] - $this->cursor);
            $this->moveCursor($text.$match[0][0]);

            // trim?
            if (isset($match[1][0])) {
                if ($this->options['whitespace_trim'] === $match[1][0]) {
                    // whitespace_trim detected ({%-, {{- or {#-)
                    $text = rtrim($text);
                } else {
                    // whitespace_line_trim detected ({%~, {{~ or {#~)
                    // don't trim \r and \n
                    $text = rtrim($text, " \t\0\x0B");
                }
            }

            $this->pushToken(Token::TEXT_TYPE, $this->normalizeNewlines($text), $offset);
        }

        private function lexComment(bool $isDocumentation = false): void
        {
            $regex = $isDocumentation ? 'lex_documentation_comment' : 'lex_comment';
            if (!preg_match($this->regexes[$regex], $this->code, $match, \PREG_OFFSET_CAPTURE, $this->cursor)) {
                throw new SyntaxError('Unclosed comment.', $this->lineno, $this->source);
            }

            $comment = substr($this->code, $this->cursor, $match[0][1] - $this->cursor);
            if ($isDocumentation) {
                $documentation = $comment;
                // support a symmetric "##}" closing marker
                if (str_ends_with($documentation, '#')) {
                    $documentation = substr($documentation, 0, -1);
                }
                $this->addDocumentation($documentation);
            }

            $this->moveCursor($comment.$match[0][0]);
        }

        private function lexString(): void
        {
            if (preg_match($this->regexes['interpolation_start'], $this->code, $match, 0, $this->cursor)) {
                $this->brackets[] = [$this->options['interpolation'][0], $this->lineno];
                $this->pushToken(Token::INTERPOLATION_START_TYPE);
                $this->moveCursor($match[0]);
                $this->pushState(self::STATE_INTERPOLATION);
            } elseif (preg_match(self::REGEX_DQ_STRING_PART, $this->code, $match, 0, $this->cursor) && '' !== $match[0]) {
                $this->pushToken(Token::STRING_TYPE, $this->stripcslashes($this->normalizeNewlines($match[0]), '"'));
                $this->moveCursor($match[0]);
            } elseif (preg_match(self::REGEX_DQ_STRING_DELIM, $this->code, $match, 0, $this->cursor)) {
                [$expect, $lineno] = array_pop($this->brackets);
                if ('"' != $this->code[$this->cursor]) {
                    throw new SyntaxError(\sprintf('Unclosed "%s".', $expect), $lineno, $this->source);
                }

                $this->popState();
                $this->moveCursor($match[0]);
            } else {
                // unlexable
                throw new SyntaxError(\sprintf('Unexpected character "%s".', $this->code[$this->cursor]), $this->lineno, $this->source, columnno: $this->source->getColumn($this->cursor));
            }
        }

        private function lexInterpolation(): void
        {
            $bracket = end($this->brackets);
            if ($this->options['interpolation'][0] === $bracket[0] && preg_match($this->regexes['interpolation_end'], $this->code, $match, 0, $this->cursor)) {
                array_pop($this->brackets);
                $this->pushClosingToken(Token::INTERPOLATION_END_TYPE, $match[0]);
                $this->popState();
            } else {
                $this->lexExpression();
            }
        }

        private function pushToken($type, $value = '', ?int $offset = null, ?int $lineno = null): void
        {
            // do not push empty text tokens
            if (Token::TEXT_TYPE === $type && '' === $value) {
                return;
            }

            // by default the token starts at the current cursor; callers that
            // emit a token after consuming it must pass an explicit offset
            $documentation = null;
            if ($this->documentation && (Token::TEXT_TYPE !== $type || '' !== trim($value))) {
                $documentation = implode("\n", $this->documentation);
                $this->documentation = [];
            }

            $this->tokens[] = new Token($type, $value, $lineno ?? $this->lineno, $offset ?? $this->cursor, $documentation);
        }

        private function addDocumentation(string $documentation): void
        {
            if ('' !== $documentation = trim($this->normalizeNewlines($documentation))) {
                $this->documentation[] = $documentation;
            }
        }

        private function moveCursor($text): void
        {
            $this->cursor += \strlen($text);
            // count "\r\n" and "\r" as a single newline without allocating a
            // normalized copy when the chunk has no carriage return (common case)
            $this->lineno += str_contains($text, "\r") ? substr_count($this->normalizeNewlines($text), "\n") : substr_count($text, "\n");
        }

        private function normalizeNewlines(string $text): string
        {
            return str_replace(["\r\n", "\r"], "\n", $text);
        }

        private function pushClosingToken(int $type, string $match): void
        {
            $leadingWhitespaceLength = \strlen($match) - \strlen(ltrim($match));
            if ($leadingWhitespaceLength) {
                $this->moveCursor(substr($match, 0, $leadingWhitespaceLength));
            }

            $this->pushToken($type);
            $this->moveCursor(substr($match, $leadingWhitespaceLength));
        }

        private function getOperatorRegex(): string
        {
            $expressionParsers = [];
            foreach ($this->env->getExpressionParsers() as $expressionParser) {
                $expressionParsers[] = ExpressionParsers::getOperatorTokensFor($expressionParser);
            }

            $expressionParsers = array_merge(...$expressionParsers);
            $expressionParsers = array_combine($expressionParsers, array_map('strlen', $expressionParsers));
            arsort($expressionParsers);

            $regex = [];
            foreach ($expressionParsers as $expressionParser => $length) {
                // an operator that ends with a character must be followed by
                // a whitespace, a parenthesis, an opening map [ or sequence {
                $r = preg_quote($expressionParser, '/');
                if (ctype_alpha($expressionParser[$length - 1])) {
                    $r .= '(?=[\s()\[{])';
                }

                // an operator that begins with a character must not have a dot or pipe before
                if (ctype_alpha($expressionParser[0])) {
                    $r = '(?<![\.\|]\s|.[\.\|])'.$r;
                }

                // an operator with a space can be any amount of whitespaces
                $r = preg_replace('/\s+/', '\s+', $r);

                $regex[] = $r;
            }

            return '/'.implode('|', $regex).'/A';
        }

        private function pushState($state): void
        {
            $this->states[] = $this->state;
            $this->state = $state;
        }

        private function popState(): void
        {
            if (0 === \count($this->states)) {
                throw new \LogicException('Cannot pop state without a previous state.');
            }

            $this->state = array_pop($this->states);
        }

        private function checkBrackets(string $code): void
        {
            // opening bracket
            if (\in_array($code, $this->openingBrackets, true)) {
                $this->brackets[] = [$code, $this->lineno];
            } elseif (\in_array($code, $this->closingBrackets, true)) {
                // closing bracket
                if (!$this->brackets) {
                    throw new SyntaxError(\sprintf('Unexpected "%s".', $code), $this->lineno, $this->source, columnno: $this->source->getColumn($this->cursor));
                }

                [$expect, $lineno] = array_pop($this->brackets);
                if ($code !== str_replace($this->openingBrackets, $this->closingBrackets, $expect)) {
                    throw new SyntaxError(\sprintf('Unclosed "%s".', $expect), $lineno, $this->source);
                }
            }
        }

        /** @internal What the native engine uses. */
        public function getOptions(): array
        {
            $options = $this->options;
            foreach (['tag_comment', 'tag_block', 'tag_variable', 'interpolation'] as $name) {
                foreach ([0, 1] as $side) {
                    if ('' === (string) ($options[$name][$side] ?? '')) {
                        throw new \LogicException(sprintf('The option "%s" of the lexer needs two texts that are not empty.', $name));
                    }
                }
            }
            foreach (['whitespace_trim', 'whitespace_line_trim'] as $name) {
                if ('' === (string) $options[$name]) {
                    throw new \LogicException(sprintf('The option "%s" of the lexer must not be empty.', $name));
                }
            }
            // It is written like the inside of `[...]` in a regular expression.
            $all = implode('', array_map(chr(...), range(0, 255)));
            $options['whitespace_line_chars'] = preg_replace('{[^'.$options['whitespace_line_chars'].']}s', '', $all);

            return $options;
        }
    }
}

namespace Shopware\PHPExtension\Twig {
    use Shopware\PHPExtension\Twig\Error\RuntimeError;
    use Shopware\PHPExtension\Twig\Node\Expression\MacroReferenceExpression;

    final class MacroNamespace
    {
        /**
         * @param array<string, TwigMacro> $macros
         */
        public function __construct(
            private Template $template,
            private array $macros,
        ) {
        }

        public function has(string $name, array $context): bool
        {
            if (null !== $declaration = $this->findDeclaredName($name, $context)) {
                [$declaredName, $templateName] = $declaration;
                if ($declaredName !== $name) {
                    \Shopware\PHPExtension\Twig\Internal\Operations::deprecate('twig/twig', '3.29', 'Testing whether the macro "%s" (defined in template "%s") is defined as "%s" is deprecated; macro names will be case-sensitive in Twig 4.0 and this test will return false.', $declaredName, $templateName, $name);
                }

                return true;
            }

            if (!str_starts_with($name, 'macro_') || null === $this->findDeclaredName($bareName = substr($name, \strlen('macro_')), $context)) {
                return false;
            }

            \Shopware\PHPExtension\Twig\Internal\Operations::deprecate('twig/twig', '3.29', 'Testing whether the macro "%s" is defined via the "macro_"-prefixed name "%s" is deprecated; pass the bare macro name to "%s" instead.', $bareName, $name, MacroReferenceExpression::class);

            return true;
        }

        /**
         * @param array<int|string, mixed> $arguments
         */
        public function call(string $name, array $arguments, array $context, int $line, Source $source): string|Markup
        {
            if (null !== $macro = $this->getDeclared($name)) {
                return $macro->callLegacy($arguments, $source, $line);
            }

            if (null === $macro = $this->getParent($context)?->resolve($name, $context)) {
                if (!str_starts_with($name, 'macro_') || null === $macro = $this->resolve($bareName = substr($name, \strlen('macro_')), $context)) {
                    throw new RuntimeError(\sprintf('Macro "%s" is not defined in template "%s".', $name, $this->template->getTemplateName()), $line, $source);
                }

                \Shopware\PHPExtension\Twig\Internal\Operations::deprecate('twig/twig', '3.29', 'Calling the macro "%s" via the "macro_"-prefixed name "%s" is deprecated; pass the bare macro name to "%s" instead.', $bareName, $name, MacroReferenceExpression::class);
            }

            return $macro->callLegacy($arguments, $source, $line);
        }

        /**
         * @return array{string, string}|null
         */
        private function findDeclaredName(string $name, array $context): ?array
        {
            $namespace = $this;
            while (true) {
                if (isset($namespace->macros[$name])) {
                    return [$name, $namespace->template->getTemplateName()];
                }
                foreach ($namespace->macros as $declaredName => $macro) {
                    if (0 === strcasecmp($declaredName, $name)) {
                        return [$declaredName, $namespace->template->getTemplateName()];
                    }
                }

                if (null === $namespace = $namespace->getParent($context)) {
                    return null;
                }
            }
        }

        private function getDeclared(string $name): ?TwigMacro
        {
            if (isset($this->macros[$name])) {
                $this->template->ensureSecurityChecked();

                return $this->macros[$name];
            }

            foreach ($this->macros as $declaredName => $macro) {
                if (0 === strcasecmp($declaredName, $name)) {
                    \Shopware\PHPExtension\Twig\Internal\Operations::deprecate('twig/twig', '3.29', 'Calling the macro "%s" (defined in template "%s") as "%s" is deprecated; macro names will be case-sensitive in Twig 4.0.', $declaredName, $this->template->getTemplateName(), $name);

                    $this->template->ensureSecurityChecked();

                    return $macro;
                }
            }

            return null;
        }

        private function resolve(string $name, array $context): ?TwigMacro
        {
            $namespace = $this;
            while (true) {
                if (null !== $macro = $namespace->getDeclared($name)) {
                    return $macro;
                }

                if (null === $namespace = $namespace->getParent($context)) {
                    return null;
                }
            }
        }

        private function getParent(array $context): ?self
        {
            if (!$parent = $this->template->getParent($context)) {
                return null;
            }

            return $parent->unwrap()->getMacroNamespace();
        }
    }
}

namespace Shopware\PHPExtension\Twig\Node {
    use Shopware\PHPExtension\Twig\Attribute\YieldReady;
    use Shopware\PHPExtension\Twig\Compiler;

    #[YieldReady]
    class AutoEscapeNode extends Node
    {
        public function __construct($value, Node $body, int $lineno)
        {
            parent::__construct(['body' => $body], ['value' => $value], $lineno);
        }

        public function compile(Compiler $compiler): void
        {
            $compiler->subcompile($this->getNode('body'));
        }
    }
}

namespace Shopware\PHPExtension\Twig\Node {
    use Shopware\PHPExtension\Twig\Attribute\YieldReady;
    use Shopware\PHPExtension\Twig\Compiler;

    #[YieldReady]
    class BlockNode extends Node
    {
        public function __construct(string $name, Node $body, int $lineno)
        {
            parent::__construct(['body' => $body], ['name' => $name], $lineno);
        }

        public function compile(Compiler $compiler): void
        {
            $compiler
                ->addDebugInfo($this)
                ->write("/**\n")
                ->write(" * @return iterable<null|scalar|\Stringable>\n")
                ->write(" */\n")
                ->write(\sprintf("public function block_%s(array \$context, array \$blocks = []): iterable\n", $this->getAttribute('name')), "{\n")
                ->indent()
                ->write("\$macros = \$this->macros;\n")
            ;

            $compiler
                ->subcompile($this->getNode('body'))
                ->write("return; yield;\n")
                ->outdent()
                ->write("}\n\n")
            ;
        }
    }
}

namespace Shopware\PHPExtension\Twig\Node {
    use Shopware\PHPExtension\Twig\Attribute\YieldReady;
    use Shopware\PHPExtension\Twig\Compiler;

    #[YieldReady]
    class BlockReferenceNode extends Node implements NodeOutputInterface
    {
        public function __construct(string $name, int $lineno)
        {
            parent::__construct([], ['name' => $name], $lineno);
        }

        public function compile(Compiler $compiler): void
        {
            $compiler
                ->addDebugInfo($this)
                ->write(\sprintf("yield from \$this->unwrap()->yieldBlock('%s', \$context, \$blocks);\n", $this->getAttribute('name')))
            ;
        }
    }
}

namespace Shopware\PHPExtension\Twig\Node {
    use Shopware\PHPExtension\Twig\Attribute\YieldReady;

    #[YieldReady]
    class BodyNode extends Node
    {
    }
}

namespace Shopware\PHPExtension\Twig\Node {
    use Shopware\PHPExtension\Twig\Attribute\YieldReady;
    use Shopware\PHPExtension\Twig\Compiler;

    #[YieldReady]
    class CaptureNode extends Node
    {
        public function __construct(Node $body, int $lineno)
        {
            parent::__construct(['body' => $body], ['raw' => false], $lineno);
        }

        public function compile(Compiler $compiler): void
        {
            $useYield = $compiler->getEnvironment()->useYield();

            if (!$this->getAttribute('raw')) {
                $compiler->raw("('' === \$tmp = ");
            }
            $compiler
                ->raw($useYield ? "implode('', iterator_to_array(" : '\\Shopware\\PHPExtension\\Twig\\Internal\\Php\\CoreExtension::captureOutput(')
                ->raw("(function () use (&\$context, \$macros, \$blocks) {\n")
                ->indent()
                ->subcompile($this->getNode('body'))
                ->write("return; yield;\n")
                ->outdent()
                ->write('})()')
            ;
            if ($useYield) {
                $compiler->raw(', false))');
            } else {
                $compiler->raw(')');
            }
            if (!$this->getAttribute('raw')) {
                $compiler->raw(") ? '' : new Markup(\$tmp, \$this->env->getCharset());");
            } else {
                $compiler->raw(';');
            }
        }
    }
}

namespace Shopware\PHPExtension\Twig\Node {
    use Shopware\PHPExtension\Twig\Attribute\YieldReady;
    use Shopware\PHPExtension\Twig\Compiler;

    #[YieldReady]
    class CheckSecurityCallNode extends Node
    {
        /**
         * @return void
         */
        public function compile(Compiler $compiler)
        {
            $compiler
                ->write("\$this->sandbox = \$env->getExtension(SandboxExtension::class)->getChecker();\n")
            ;
        }
    }
}

namespace Shopware\PHPExtension\Twig\Node {
    use Shopware\PHPExtension\Twig\Attribute\YieldReady;
    use Shopware\PHPExtension\Twig\Compiler;

    #[YieldReady]
    class CheckSecurityNode extends Node
    {
        private $usedFilters;
        private $usedTags;
        private $usedFunctions;
        private $usedTests;

        /**
         * @param array<string, int> $usedFilters
         * @param array<string, int> $usedTags
         * @param array<string, int> $usedFunctions
         * @param array<string, int> $usedTests
         */
        public function __construct(array $usedFilters, array $usedTags, array $usedFunctions, array $usedTests = [])
        {
            if (\func_num_args() < 4) {
                \Shopware\PHPExtension\Twig\Internal\Operations::deprecate('twig/twig', '3.28', 'Not passing the "$usedTests" argument to "%s::__construct()" is deprecated; it will be required in 4.0.', static::class);
            }

            $this->usedFilters = $usedFilters;
            $this->usedTags = $usedTags;
            $this->usedFunctions = $usedFunctions;
            $this->usedTests = $usedTests;

            parent::__construct();
        }

        public function compile(Compiler $compiler): void
        {
            if (isset($this->usedTags['use'])) {
                $compiler
                    ->write("\n")
                    ->write("protected function checkTraitsAllowed(): void\n")
                    ->write("{\n")
                    ->indent()
                    ->write("if (!\$this->sandbox->isSandboxed(\$this->source)) {\n")
                    ->indent()
                    ->write("return;\n")
                    ->outdent()
                    ->write("}\n\n")
                    ->write("try {\n")
                    ->indent()
                    ->write("\$this->sandbox->checkSecurity(['use'], [], [], [], \$this->source);\n")
                    ->outdent()
                    ->write("} catch (SecurityNotAllowedTagError \$e) {\n")
                    ->indent()
                    ->write('$e->setTemplateLine(')->repr($this->usedTags['use'])->raw(");\n\n")
                    ->write("throw \$e;\n")
                    ->outdent()
                    ->write("}\n")
                    ->outdent()
                    ->write("}\n")
                ;
            }

            $compiler
                ->write("\n")
                ->write("public function ensureSecurityChecked(): void\n")
                ->write("{\n")
                ->indent()
                ->write("if (\$this->sandbox->isSandboxed(\$this->source)) {\n")
                ->indent()
                ->write("\$this->checkSecurity();\n")
                ->outdent()
                ->write("}\n")
                ->outdent()
                ->write("}\n")
                ->write("\n")
                ->write("public function checkSecurity()\n")
                ->write("{\n")
                ->indent()
                ->write('static $tags = ')->repr(array_filter($this->usedTags))->raw(";\n")
                ->write('static $filters = ')->repr(array_filter($this->usedFilters))->raw(";\n")
                ->write('static $functions = ')->repr(array_filter($this->usedFunctions))->raw(";\n")
                ->write('static $tests = ')->repr(array_filter($this->usedTests))->raw(";\n\n")
                ->write("try {\n")
                ->indent()
                ->write("\$this->sandbox->checkSecurity(\n")
                ->indent()
                ->write('')->repr(array_keys($this->usedTags))->raw(",\n")
                ->write('')->repr(array_keys($this->usedFilters))->raw(",\n")
                ->write('')->repr(array_keys($this->usedFunctions))->raw(",\n")
                ->write('')->repr(array_keys($this->usedTests))->raw(",\n")
                ->write("\$this->source\n")
                ->outdent()
                ->write(");\n")
                ->outdent()
                ->write("} catch (SecurityError \$e) {\n")
                ->indent()
                ->write("if (\$e instanceof SecurityNotAllowedTagError && isset(\$tags[\$e->getTagName()])) {\n")
                ->indent()
                ->write("\$e->setTemplateLine(\$tags[\$e->getTagName()]);\n")
                ->outdent()
                ->write("} elseif (\$e instanceof SecurityNotAllowedFilterError && isset(\$filters[\$e->getFilterName()])) {\n")
                ->indent()
                ->write("\$e->setTemplateLine(\$filters[\$e->getFilterName()]);\n")
                ->outdent()
                ->write("} elseif (\$e instanceof SecurityNotAllowedFunctionError && isset(\$functions[\$e->getFunctionName()])) {\n")
                ->indent()
                ->write("\$e->setTemplateLine(\$functions[\$e->getFunctionName()]);\n")
                ->outdent()
                ->write("} elseif (\$e instanceof SecurityNotAllowedTestError && isset(\$tests[\$e->getTestName()])) {\n")
                ->indent()
                ->write("\$e->setTemplateLine(\$tests[\$e->getTestName()]);\n")
                ->outdent()
                ->write("}\n\n")
                ->write("throw \$e;\n")
                ->outdent()
                ->write("}\n\n")
                ->outdent()
                ->write("}\n")
            ;
        }
    }
}

namespace Shopware\PHPExtension\Twig\Node {
    use Shopware\PHPExtension\Twig\Attribute\YieldReady;
    use Shopware\PHPExtension\Twig\Compiler;
    use Shopware\PHPExtension\Twig\Node\Expression\AbstractExpression;

    #[YieldReady]
    class CheckToStringNode extends AbstractExpression
    {
        public function __construct(AbstractExpression $expr, bool $spread = false)
        {
            parent::__construct(['expr' => $expr], ['spread' => $spread], $expr->getTemplateLine());
        }

        public function compile(Compiler $compiler): void
        {
            $expr = $this->getNode('expr');
            $method = $this->getAttribute('spread') ? 'ensureSpreadAllowed' : 'ensureToStringAllowed';
            $compiler
                ->raw('$this->sandbox->'.$method.'(')
                ->subcompile($expr)
                ->raw(', ')
                ->repr($expr->getTemplateLine())
                ->raw(', $this->source)')
            ;
        }
    }
}

namespace Shopware\PHPExtension\Twig\Node {
    use Shopware\PHPExtension\Twig\Node\Expression\OperatorEscapeInterface;

    interface CoercesChildrenToStringInterface
    {
        /**
         * Returns the names of the child nodes that will be coerced to
         * string when this node is evaluated.
         *
         * @return string[]
         */
        public function getStringCoercedChildNames(): array;
    }
}

namespace Shopware\PHPExtension\Twig\Node {
    use Shopware\PHPExtension\Twig\Attribute\YieldReady;

    #[YieldReady]
    class ConfigNode extends Node
    {
        public function __construct(int $lineno)
        {
            parent::__construct([], [], $lineno);
        }
    }
}

namespace Shopware\PHPExtension\Twig\Node {
    use Shopware\PHPExtension\Twig\Attribute\YieldReady;
    use Shopware\PHPExtension\Twig\Compiler;
    use Shopware\PHPExtension\Twig\Node\Expression\AbstractExpression;

    #[YieldReady]
    class DeprecatedNode extends Node implements CoercesChildrenToStringInterface
    {
        public function __construct(AbstractExpression $expr, int $lineno)
        {
            parent::__construct(['expr' => $expr], [], $lineno);
        }

        public function compile(Compiler $compiler): void
        {
            $compiler->addDebugInfo($this);

            $compiler->write('\Shopware\PHPExtension\Twig\Internal\Operations::deprecate(');
            if ($this->hasNode('package')) {
                $compiler->subcompile($this->getNode('package'));
            } else {
                $compiler->raw("''");
            }
            $compiler->raw(', ');
            if ($this->hasNode('version')) {
                $compiler->subcompile($this->getNode('version'));
            } else {
                $compiler->raw("''");
            }
            $compiler
                ->raw(', sprintf(')
                ->string(\sprintf('%%s in "%%s" at line %d.', $this->getTemplateLine()))
                ->raw(', ')
                ->subcompile($this->getNode('expr'))
                ->raw(', ')
                ->string($this->getTemplateName())
                ->raw("));\n")
            ;
        }

        public function getStringCoercedChildNames(): array
        {
            // the message is formatted by `sprintf()`, and `package` / `version` are typed `string` on \Shopware\PHPExtension\Twig\Internal\Operations::deprecate()
            $names = ['expr'];
            if ($this->hasNode('package')) {
                $names[] = 'package';
            }
            if ($this->hasNode('version')) {
                $names[] = 'version';
            }

            return $names;
        }
    }
}

namespace Shopware\PHPExtension\Twig\Node {
    use Shopware\PHPExtension\Twig\Attribute\YieldReady;
    use Shopware\PHPExtension\Twig\Compiler;
    use Shopware\PHPExtension\Twig\Node\Expression\AbstractExpression;

    #[YieldReady]
    class DoNode extends Node
    {
        public function __construct(AbstractExpression $expr, int $lineno)
        {
            parent::__construct(['expr' => $expr], [], $lineno);
        }

        public function compile(Compiler $compiler): void
        {
            $compiler
                ->addDebugInfo($this)
                ->write('')
                ->subcompile($this->getNode('expr'))
                ->raw(";\n")
            ;
        }
    }
}

namespace Shopware\PHPExtension\Twig\Node {
    use Shopware\PHPExtension\Twig\Attribute\YieldReady;
    use Shopware\PHPExtension\Twig\Compiler;
    use Shopware\PHPExtension\Twig\Node\Expression\AbstractExpression;
    use Shopware\PHPExtension\Twig\Node\Expression\ConstantExpression;

    #[YieldReady]
    class EmbedNode extends IncludeNode
    {
        // we don't inject the module to avoid node visitors to traverse it twice (as it will be already visited in the main module)
        public function __construct(string $name, int $index, ?AbstractExpression $variables, bool $only, bool $ignoreMissing, int $lineno)
        {
            parent::__construct(new ConstantExpression('not_used', $lineno), $variables, $only, $ignoreMissing, $lineno);

            $this->setAttribute('name', $name);
            $this->setAttribute('index', $index);
        }

        protected function addGetTemplate(Compiler $compiler, string $template = ''): void
        {
            $compiler
                ->raw('$this->load(')
                ->string($this->getAttribute('name'))
                ->raw(', ')
                ->repr($this->getTemplateLine())
                ->raw(', ')
                ->repr($this->getAttribute('index'))
                ->raw(')')
            ;
            if ($this->getAttribute('ignore_missing')) {
                $compiler
                    ->raw(";\n")
                    ->write(\sprintf("\$%s->getParent(\$context);\n", $template))
                ;
            }
        }
    }
}

namespace Shopware\PHPExtension\Twig\Node {
    use Shopware\PHPExtension\Twig\Attribute\YieldReady;

    #[YieldReady]
    final class EmptyNode extends Node
    {
        public function __construct(int $lineno = 0)
        {
            parent::__construct([], [], $lineno);
        }

        public function setNode(string $name, Node $node): void
        {
            throw new \LogicException('EmptyNode cannot have children.');
        }
    }
}

namespace Shopware\PHPExtension\Twig\Node\Expression {
    use Shopware\PHPExtension\Twig\Node\Node;

    abstract class AbstractExpression extends Node
    {
        public function isGenerator(): bool
        {
            return $this->hasAttribute('is_generator') && $this->getAttribute('is_generator');
        }

        /**
         * @return static
         */
        public function setExplicitParentheses(): self
        {
            $this->setAttribute('with_parentheses', true);

            return $this;
        }

        public function hasExplicitParentheses(): bool
        {
            return $this->hasAttribute('with_parentheses') && $this->getAttribute('with_parentheses');
        }
    }
}

namespace Shopware\PHPExtension\Twig\Node\Expression {
    use Shopware\PHPExtension\Twig\Compiler;
    use Shopware\PHPExtension\Twig\Error\SyntaxError;
    use Shopware\PHPExtension\Twig\Node\CoercesChildrenToStringInterface;
    use Shopware\PHPExtension\Twig\Node\Expression\Unary\SpreadUnary;
    use Shopware\PHPExtension\Twig\Node\Expression\Unary\StringCastUnary;

    class ArrayExpression extends AbstractExpression implements SupportDefinedTestInterface, ReturnArrayInterface, CoercesChildrenToStringInterface
    {
        use SupportDefinedTestTrait;

        private $index;

        public function __construct(array $elements, int $lineno)
        {
            parent::__construct($elements, [], $lineno);

            $this->index = -1;
            foreach ($this->getKeyValuePairs() as $pair) {
                if ($pair['key'] instanceof ConstantExpression && ctype_digit((string) $pair['key']->getAttribute('value')) && $pair['key']->getAttribute('value') > $this->index) {
                    $this->index = $pair['key']->getAttribute('value');
                }
            }
        }

        public function getKeyValuePairs(): array
        {
            $pairs = [];
            foreach (array_chunk($this->nodes, 2) as $pair) {
                $pairs[] = [
                    'key' => $pair[0],
                    'value' => $pair[1],
                ];
            }

            return $pairs;
        }

        public function hasElement(AbstractExpression $key): bool
        {
            foreach ($this->getKeyValuePairs() as $pair) {
                // we compare the string representation of the keys
                // to avoid comparing the line numbers which are not relevant here.
                if ((string) $key === (string) $pair['key']) {
                    return true;
                }
            }

            return false;
        }

        /**
         * Checks if the array is a sequence (keys are sequential integers starting from 0).
         *
         * @internal
         */
        public function isSequence(): bool
        {
            foreach ($this->getKeyValuePairs() as $i => $pair) {
                $key = $pair['key'];
                if ($key instanceof TempNameExpression) {
                    $keyValue = $key->getAttribute('name');
                } elseif ($key instanceof ConstantExpression) {
                    $keyValue = $key->getAttribute('value');
                } else {
                    return false;
                }

                if ($keyValue !== $i) {
                    return false;
                }
            }

            return true;
        }

        public function addElement(AbstractExpression $value, ?AbstractExpression $key = null): void
        {
            if (null === $key) {
                $key = new ConstantExpression(++$this->index, $value->getTemplateLine());
            }

            array_push($this->nodes, $key, $value);
        }

        public function getStringCoercedChildNames(): array
        {
            // dynamic mapping keys (computed at runtime) are coerced to string;
            // static keys (constants or sequence indexes) are emitted as PHP
            // literals by compile() and never trigger a __toString() call
            $names = [];
            foreach (array_chunk($this->nodes, 2) as $i => $pair) {
                $key = $pair[0];
                if ($key instanceof ConstantExpression || $key instanceof TempNameExpression) {
                    continue;
                }

                $names[] = (string) ($i * 2);
            }

            return $names;
        }

        public function compile(Compiler $compiler): void
        {
            if ($this->definedTest) {
                $compiler->repr(true);

                return;
            }

            // Check for empty expressions which are only allowed in destructuring
            foreach ($this->getKeyValuePairs() as $pair) {
                if ($pair['value'] instanceof EmptyExpression) {
                    throw new SyntaxError('Empty array elements are only allowed in destructuring assignments.', $pair['value']->getTemplateLine(), $this->getSourceContext());
                }
            }

            $compiler->raw('[');
            $isSequence = true;
            foreach ($this->getKeyValuePairs() as $i => $pair) {
                if (0 !== $i) {
                    $compiler->raw(', ');
                }

                $key = null;
                if ($pair['key'] instanceof TempNameExpression) {
                    $key = $pair['key']->getAttribute('name');
                    $pair['key'] = new ConstantExpression($key, $pair['key']->getTemplateLine());
                } elseif ($pair['key'] instanceof ConstantExpression) {
                    $key = $pair['key']->getAttribute('value');
                } else {
                    // dynamic key: cast to string so PHP accepts it as an array offset
                    // (the sandbox visitor has already wrapped it with a __toString policy check)
                    $pair['key'] = new StringCastUnary($pair['key'], $pair['key']->getTemplateLine());
                }

                if ($key !== $i) {
                    $isSequence = false;
                }

                if (!$isSequence && !$pair['value'] instanceof SpreadUnary) {
                    $compiler
                        ->subcompile($pair['key'])
                        ->raw(' => ')
                    ;
                }

                $compiler->subcompile($pair['value']);
            }
            $compiler->raw(']');
        }
    }
}

namespace Shopware\PHPExtension\Twig\Node\Expression {
    use Shopware\PHPExtension\Twig\Compiler;
    use Shopware\PHPExtension\Twig\Error\SyntaxError;
    use Shopware\PHPExtension\Twig\Node\Expression\Variable\AssignContextVariable;
    use Shopware\PHPExtension\Twig\Node\Expression\Variable\ContextVariable;
    use Shopware\PHPExtension\Twig\Node\Node;

    class ArrowFunctionExpression extends AbstractExpression
    {
        public function __construct(AbstractExpression $expr, Node $names, $lineno)
        {
            if ($names instanceof ContextVariable) {
                $names = new ListExpression([new AssignContextVariable($names->getAttribute('name'), $names->getTemplateLine())], $lineno);
            }

            if (!$names instanceof ListExpression) {
                throw new SyntaxError('The arrow function argument must be a list of variables or a single variable.', $names->getTemplateLine(), $names->getSourceContext());
            }

            parent::__construct(['expr' => $expr, 'names' => $names], [], $lineno);
        }

        public function compile(Compiler $compiler): void
        {
            $compiler
                ->addDebugInfo($this)
                ->raw('function (')
                ->subcompile($this->getNode('names'))
                ->raw(') use ($context, $macros) { ')
            ;
            foreach ($this->getNode('names') as $name) {
                $compiler
                    ->raw('$context["')
                    ->raw($name->getAttribute('name'))
                    ->raw('"] = $__')
                    ->raw($name->getAttribute('name'))
                    ->raw('__; ')
                ;
            }
            $compiler
                ->raw('return ')
                ->subcompile($this->getNode('expr'))
                ->raw('; }')
            ;
        }
    }
}

namespace Shopware\PHPExtension\Twig\Node\Expression {
    use Shopware\PHPExtension\Twig\Compiler;
    use Shopware\PHPExtension\Twig\Error\SyntaxError;
    use Shopware\PHPExtension\Twig\Node\Expression\Variable\AssignContextVariable;
    use Shopware\PHPExtension\Twig\Node\Expression\Variable\ContextVariable;

    class AssignNameExpression extends ContextVariable
    {
        public function __construct(string $name, int $lineno)
        {
            if (self::class === static::class) {
                \Shopware\PHPExtension\Twig\Internal\Operations::deprecate('twig/twig', '3.15', 'The "%s" class is deprecated, use "%s" instead.', self::class, AssignContextVariable::class);
            }

            // All names supported by ExpressionParser::parsePrimaryExpression() should be excluded
            if (\in_array(strtolower($name), ['true', 'false', 'none', 'null'], true)) {
                throw new SyntaxError(\sprintf('You cannot assign a value to "%s".', $name), $lineno);
            }

            parent::__construct($name, $lineno);
        }

        public function compile(Compiler $compiler): void
        {
            $compiler
                ->raw('$context[')
                ->string($this->getAttribute('name'))
                ->raw(']')
            ;
        }
    }
}

namespace Shopware\PHPExtension\Twig\Node\Expression\Binary {
    use Shopware\PHPExtension\Twig\Compiler;
    use Shopware\PHPExtension\Twig\Node\Expression\AbstractExpression;
    use Shopware\PHPExtension\Twig\Node\Node;

    abstract class AbstractBinary extends AbstractExpression implements BinaryInterface
    {
        /**
         * @param AbstractExpression $left
         * @param AbstractExpression $right
         */
        public function __construct(Node $left, Node $right, int $lineno)
        {
            if (!$left instanceof AbstractExpression) {
                \Shopware\PHPExtension\Twig\Internal\Operations::deprecate('twig/twig', '3.15', 'Not passing a "%s" instance to the "left" argument of "%s" is deprecated ("%s" given).', AbstractExpression::class, static::class, $left::class);
            }
            if (!$right instanceof AbstractExpression) {
                \Shopware\PHPExtension\Twig\Internal\Operations::deprecate('twig/twig', '3.15', 'Not passing a "%s" instance to the "right" argument of "%s" is deprecated ("%s" given).', AbstractExpression::class, static::class, $right::class);
            }

            parent::__construct(['left' => $left, 'right' => $right], [], $lineno);
        }

        public function compile(Compiler $compiler): void
        {
            $compiler
                ->raw('(')
                ->subcompile($this->getNode('left'))
                ->raw(' ')
            ;
            $this->operator($compiler);
            $compiler
                ->raw(' ')
                ->subcompile($this->getNode('right'))
                ->raw(')')
            ;
        }

        abstract public function operator(Compiler $compiler): Compiler;
    }
}

namespace Shopware\PHPExtension\Twig\Node\Expression\Binary {
    use Shopware\PHPExtension\Twig\Compiler;
    use Shopware\PHPExtension\Twig\Node\Expression\ReturnNumberInterface;

    class AddBinary extends AbstractBinary implements ReturnNumberInterface
    {
        public function operator(Compiler $compiler): Compiler
        {
            return $compiler->raw('+');
        }
    }
}

namespace Shopware\PHPExtension\Twig\Node\Expression\Binary {
    use Shopware\PHPExtension\Twig\Compiler;
    use Shopware\PHPExtension\Twig\Node\Expression\ReturnBoolInterface;
    use Shopware\PHPExtension\Twig\Node\Expression\Test\TrueTest;
    use Shopware\PHPExtension\Twig\Node\Node;

    class AndBinary extends AbstractBinary implements ReturnBoolInterface
    {
        public function __construct(Node $left, Node $right, int $lineno)
        {
            parent::__construct(TrueTest::wrap($left), TrueTest::wrap($right), $lineno);
        }

        public function operator(Compiler $compiler): Compiler
        {
            return $compiler->raw('&&');
        }
    }
}

namespace Shopware\PHPExtension\Twig\Node\Expression\Binary {
    use Shopware\PHPExtension\Twig\Node\Expression\AbstractExpression;

    interface BinaryInterface
    {
        public function __construct(AbstractExpression $left, AbstractExpression $right, int $lineno);
    }
}

namespace Shopware\PHPExtension\Twig\Node\Expression\Binary {
    use Shopware\PHPExtension\Twig\Compiler;
    use Shopware\PHPExtension\Twig\Node\Expression\ReturnNumberInterface;

    class BitwiseAndBinary extends AbstractBinary implements ReturnNumberInterface
    {
        public function operator(Compiler $compiler): Compiler
        {
            return $compiler->raw('&');
        }
    }
}

namespace Shopware\PHPExtension\Twig\Node\Expression\Binary {
    use Shopware\PHPExtension\Twig\Compiler;
    use Shopware\PHPExtension\Twig\Node\Expression\ReturnNumberInterface;

    class BitwiseOrBinary extends AbstractBinary implements ReturnNumberInterface
    {
        public function operator(Compiler $compiler): Compiler
        {
            return $compiler->raw('|');
        }
    }
}

namespace Shopware\PHPExtension\Twig\Node\Expression\Binary {
    use Shopware\PHPExtension\Twig\Compiler;
    use Shopware\PHPExtension\Twig\Node\Expression\ReturnNumberInterface;

    class BitwiseXorBinary extends AbstractBinary implements ReturnNumberInterface
    {
        public function operator(Compiler $compiler): Compiler
        {
            return $compiler->raw('^');
        }
    }
}

namespace Shopware\PHPExtension\Twig\Node\Expression\Binary {
    use Shopware\PHPExtension\Twig\Compiler;
    use Shopware\PHPExtension\Twig\Node\CoercesChildrenToStringInterface;
    use Shopware\PHPExtension\Twig\Node\Expression\ReturnStringInterface;

    class ConcatBinary extends AbstractBinary implements ReturnStringInterface, CoercesChildrenToStringInterface
    {
        public function operator(Compiler $compiler): Compiler
        {
            return $compiler->raw('.');
        }

        public function getStringCoercedChildNames(): array
        {
            return ['left', 'right'];
        }
    }
}

namespace Shopware\PHPExtension\Twig\Node\Expression\Binary {
    use Shopware\PHPExtension\Twig\Compiler;
    use Shopware\PHPExtension\Twig\Node\Expression\ReturnNumberInterface;

    class DivBinary extends AbstractBinary implements ReturnNumberInterface
    {
        public function operator(Compiler $compiler): Compiler
        {
            return $compiler->raw('/');
        }
    }
}

namespace Shopware\PHPExtension\Twig\Node\Expression\Binary {
    use Shopware\PHPExtension\Twig\Compiler;
    use Shopware\PHPExtension\Twig\Node\Expression\AbstractExpression;
    use Shopware\PHPExtension\Twig\Node\Expression\CoalescedValueExpression;
    use Shopware\PHPExtension\Twig\Node\Expression\GetAttrExpression;
    use Shopware\PHPExtension\Twig\Node\Expression\OperatorEscapeInterface;
    use Shopware\PHPExtension\Twig\Node\Expression\Test\TrueTest;
    use Shopware\PHPExtension\Twig\Node\Expression\Variable\LocalVariable;
    use Shopware\PHPExtension\Twig\Node\Node;

    final class ElvisBinary extends AbstractBinary implements OperatorEscapeInterface
    {
        /**
         * @param AbstractExpression $left
         * @param AbstractExpression $right
         */
        public function __construct(Node $left, Node $right, int $lineno)
        {
            parent::__construct($left, $right, $lineno);

            if (GetAttrExpression::class === $left::class) {
                $leftLine = $left->getTemplateLine();
                $variable = new LocalVariable(null, $leftLine);
                $this->setNode('test', TrueTest::wrap(new CoalescedValueExpression($variable, $leftLine, $left)));
                $this->setNode('left', new CoalescedValueExpression($variable, $leftLine));

                return;
            }

            $this->setNode('test', TrueTest::wrap(clone $left));
            $left->setAttribute('always_defined', true);
        }

        public function compile(Compiler $compiler): void
        {
            $compiler
                ->raw('((')
                ->subcompile($this->getNode('test'))
                ->raw(') ? (')
                ->subcompile($this->getNode('left'))
                ->raw(') : (')
                ->subcompile($this->getNode('right'))
                ->raw('))')
            ;
        }

        public function operator(Compiler $compiler): Compiler
        {
            return $compiler->raw('?:');
        }

        public function getOperandNamesToEscape(): array
        {
            return ['left', 'right'];
        }
    }
}

namespace Shopware\PHPExtension\Twig\Node\Expression\Binary {
    use Shopware\PHPExtension\Twig\Compiler;
    use Shopware\PHPExtension\Twig\Node\Expression\ReturnBoolInterface;

    class EndsWithBinary extends AbstractBinary implements ReturnBoolInterface
    {
        public function compile(Compiler $compiler): void
        {
            $left = $compiler->getVarName();
            $right = $compiler->getVarName();
            $compiler
                ->raw(\sprintf('(is_string($%s = ', $left))
                ->subcompile($this->getNode('left'))
                ->raw(\sprintf(') && is_string($%s = ', $right))
                ->subcompile($this->getNode('right'))
                ->raw(\sprintf(') && str_ends_with($%1$s, $%2$s))', $left, $right))
            ;
        }

        public function operator(Compiler $compiler): Compiler
        {
            return $compiler->raw('');
        }
    }
}

namespace Shopware\PHPExtension\Twig\Node\Expression\Binary {
    use Shopware\PHPExtension\Twig\Compiler;
    use Shopware\PHPExtension\Twig\Node\CoercesChildrenToStringInterface;
    use Shopware\PHPExtension\Twig\Node\Expression\ReturnBoolInterface;

    class EqualBinary extends AbstractBinary implements ReturnBoolInterface, CoercesChildrenToStringInterface
    {
        public function compile(Compiler $compiler): void
        {
            if (\PHP_VERSION_ID >= 80000) {
                parent::compile($compiler);

                return;
            }

            $compiler
                ->raw('(0 === CoreExtension::compare(')
                ->subcompile($this->getNode('left'))
                ->raw(', ')
                ->subcompile($this->getNode('right'))
                ->raw('))')
            ;
        }

        public function operator(Compiler $compiler): Compiler
        {
            return $compiler->raw('==');
        }

        public function getStringCoercedChildNames(): array
        {
            return ['left', 'right'];
        }
    }
}

namespace Shopware\PHPExtension\Twig\Node\Expression\Binary {
    use Shopware\PHPExtension\Twig\Compiler;
    use Shopware\PHPExtension\Twig\Node\Expression\ReturnNumberInterface;

    class FloorDivBinary extends AbstractBinary implements ReturnNumberInterface
    {
        public function compile(Compiler $compiler): void
        {
            $compiler->raw('(int) floor(');
            parent::compile($compiler);
            $compiler->raw(')');
        }

        public function operator(Compiler $compiler): Compiler
        {
            return $compiler->raw('/');
        }
    }
}

namespace Shopware\PHPExtension\Twig\Node\Expression\Binary {
    use Shopware\PHPExtension\Twig\Compiler;
    use Shopware\PHPExtension\Twig\Node\CoercesChildrenToStringInterface;
    use Shopware\PHPExtension\Twig\Node\Expression\ReturnBoolInterface;

    class GreaterBinary extends AbstractBinary implements ReturnBoolInterface, CoercesChildrenToStringInterface
    {
        public function compile(Compiler $compiler): void
        {
            if (\PHP_VERSION_ID >= 80000) {
                parent::compile($compiler);

                return;
            }

            $compiler
                ->raw('(1 === CoreExtension::compare(')
                ->subcompile($this->getNode('left'))
                ->raw(', ')
                ->subcompile($this->getNode('right'))
                ->raw('))')
            ;
        }

        public function operator(Compiler $compiler): Compiler
        {
            return $compiler->raw('>');
        }

        public function getStringCoercedChildNames(): array
        {
            return ['left', 'right'];
        }
    }
}

namespace Shopware\PHPExtension\Twig\Node\Expression\Binary {
    use Shopware\PHPExtension\Twig\Compiler;
    use Shopware\PHPExtension\Twig\Node\CoercesChildrenToStringInterface;
    use Shopware\PHPExtension\Twig\Node\Expression\ReturnBoolInterface;

    class GreaterEqualBinary extends AbstractBinary implements ReturnBoolInterface, CoercesChildrenToStringInterface
    {
        public function compile(Compiler $compiler): void
        {
            if (\PHP_VERSION_ID >= 80000) {
                parent::compile($compiler);

                return;
            }

            $compiler
                ->raw('(0 <= CoreExtension::compare(')
                ->subcompile($this->getNode('left'))
                ->raw(', ')
                ->subcompile($this->getNode('right'))
                ->raw('))')
            ;
        }

        public function operator(Compiler $compiler): Compiler
        {
            return $compiler->raw('>=');
        }

        public function getStringCoercedChildNames(): array
        {
            return ['left', 'right'];
        }
    }
}

namespace Shopware\PHPExtension\Twig\Node\Expression\Binary {
    use Shopware\PHPExtension\Twig\Compiler;
    use Shopware\PHPExtension\Twig\Node\Expression\ReturnBoolInterface;

    class HasEveryBinary extends AbstractBinary implements ReturnBoolInterface
    {
        public function compile(Compiler $compiler): void
        {
            $compiler
                ->raw('CoreExtension::arrayEvery($this->env, ')
                ->subcompile($this->getNode('left'))
                ->raw(', ')
                ->subcompile($this->getNode('right'))
                ->raw(', $this->env->hasExtension(\Shopware\PHPExtension\Twig\Extension\SandboxExtension::class) && $this->env->getExtension(\Shopware\PHPExtension\Twig\Extension\SandboxExtension::class)->getChecker()->isSandboxed($this->source))')
            ;
        }

        public function operator(Compiler $compiler): Compiler
        {
            return $compiler->raw('');
        }
    }
}

namespace Shopware\PHPExtension\Twig\Node\Expression\Binary {
    use Shopware\PHPExtension\Twig\Compiler;
    use Shopware\PHPExtension\Twig\Node\Expression\ReturnBoolInterface;

    class HasSomeBinary extends AbstractBinary implements ReturnBoolInterface
    {
        public function compile(Compiler $compiler): void
        {
            $compiler
                ->raw('CoreExtension::arraySome($this->env, ')
                ->subcompile($this->getNode('left'))
                ->raw(', ')
                ->subcompile($this->getNode('right'))
                ->raw(', $this->env->hasExtension(\Shopware\PHPExtension\Twig\Extension\SandboxExtension::class) && $this->env->getExtension(\Shopware\PHPExtension\Twig\Extension\SandboxExtension::class)->getChecker()->isSandboxed($this->source))')
            ;
        }

        public function operator(Compiler $compiler): Compiler
        {
            return $compiler->raw('');
        }
    }
}

namespace Shopware\PHPExtension\Twig\Node\Expression\Binary {
    use Shopware\PHPExtension\Twig\Compiler;
    use Shopware\PHPExtension\Twig\Node\CoercesChildrenToStringInterface;
    use Shopware\PHPExtension\Twig\Node\Expression\ReturnBoolInterface;

    class InBinary extends AbstractBinary implements ReturnBoolInterface, CoercesChildrenToStringInterface
    {
        public function compile(Compiler $compiler): void
        {
            $compiler
                ->raw('CoreExtension::inFilter(')
                ->subcompile($this->getNode('left'))
                ->raw(', ')
                ->subcompile($this->getNode('right'))
                ->raw(')')
            ;
        }

        public function operator(Compiler $compiler): Compiler
        {
            return $compiler->raw('in');
        }

        public function getStringCoercedChildNames(): array
        {
            return ['left', 'right'];
        }
    }
}

namespace Shopware\PHPExtension\Twig\Node\Expression\Binary {
    use Shopware\PHPExtension\Twig\Compiler;
    use Shopware\PHPExtension\Twig\Node\CoercesChildrenToStringInterface;
    use Shopware\PHPExtension\Twig\Node\Expression\ReturnBoolInterface;

    class LessBinary extends AbstractBinary implements ReturnBoolInterface, CoercesChildrenToStringInterface
    {
        public function compile(Compiler $compiler): void
        {
            if (\PHP_VERSION_ID >= 80000) {
                parent::compile($compiler);

                return;
            }

            $compiler
                ->raw('(-1 === CoreExtension::compare(')
                ->subcompile($this->getNode('left'))
                ->raw(', ')
                ->subcompile($this->getNode('right'))
                ->raw('))')
            ;
        }

        public function operator(Compiler $compiler): Compiler
        {
            return $compiler->raw('<');
        }

        public function getStringCoercedChildNames(): array
        {
            return ['left', 'right'];
        }
    }
}

namespace Shopware\PHPExtension\Twig\Node\Expression\Binary {
    use Shopware\PHPExtension\Twig\Compiler;
    use Shopware\PHPExtension\Twig\Node\CoercesChildrenToStringInterface;
    use Shopware\PHPExtension\Twig\Node\Expression\ReturnBoolInterface;

    class LessEqualBinary extends AbstractBinary implements ReturnBoolInterface, CoercesChildrenToStringInterface
    {
        public function compile(Compiler $compiler): void
        {
            if (\PHP_VERSION_ID >= 80000) {
                parent::compile($compiler);

                return;
            }

            $compiler
                ->raw('(0 >= CoreExtension::compare(')
                ->subcompile($this->getNode('left'))
                ->raw(', ')
                ->subcompile($this->getNode('right'))
                ->raw('))')
            ;
        }

        public function operator(Compiler $compiler): Compiler
        {
            return $compiler->raw('<=');
        }

        public function getStringCoercedChildNames(): array
        {
            return ['left', 'right'];
        }
    }
}

namespace Shopware\PHPExtension\Twig\Node\Expression\Binary {
    use Shopware\PHPExtension\Twig\Compiler;
    use Shopware\PHPExtension\Twig\Error\SyntaxError;
    use Shopware\PHPExtension\Twig\Node\CoercesChildrenToStringInterface;
    use Shopware\PHPExtension\Twig\Node\Expression\AbstractExpression;
    use Shopware\PHPExtension\Twig\Node\Expression\ConstantExpression;
    use Shopware\PHPExtension\Twig\Node\Expression\ReturnBoolInterface;
    use Shopware\PHPExtension\Twig\Node\Node;

    class MatchesBinary extends AbstractBinary implements ReturnBoolInterface, CoercesChildrenToStringInterface
    {
        public function __construct(Node $left, Node $right, int $lineno)
        {
            if (!$left instanceof AbstractExpression) {
                \Shopware\PHPExtension\Twig\Internal\Operations::deprecate('twig/twig', '3.24', 'Passing a "%s" instance to "%s()" first argument is deprecated, pass an "AbstractExpression" instance instead.', $left::class, __METHOD__);
            }
            if (!$right instanceof AbstractExpression) {
                \Shopware\PHPExtension\Twig\Internal\Operations::deprecate('twig/twig', '3.24', 'Passing a "%s" instance to "%s()" second argument is deprecated, pass an "AbstractExpression" instance instead.', $right::class, __METHOD__);
            }

            if ($right instanceof ConstantExpression) {
                $regexp = $right->getAttribute('value');
                set_error_handler(static fn ($t, $m) => throw new SyntaxError(\sprintf('Regexp "%s" passed to "matches" is not valid: %s.', $regexp, substr($m, 14)), $lineno));
                try {
                    preg_match($regexp, '');
                } finally {
                    restore_error_handler();
                }
            }

            parent::__construct($left, $right, $lineno);
        }

        public function compile(Compiler $compiler): void
        {
            $compiler
                ->raw('CoreExtension::matches(')
                ->subcompile($this->getNode('right'))
                ->raw(', ')
                ->subcompile($this->getNode('left'))
                ->raw(')')
            ;
        }

        public function operator(Compiler $compiler): Compiler
        {
            return $compiler->raw('');
        }

        public function getStringCoercedChildNames(): array
        {
            return ['left', 'right'];
        }
    }
}

namespace Shopware\PHPExtension\Twig\Node\Expression\Binary {
    use Shopware\PHPExtension\Twig\Compiler;
    use Shopware\PHPExtension\Twig\Node\Expression\ReturnNumberInterface;

    class ModBinary extends AbstractBinary implements ReturnNumberInterface
    {
        public function operator(Compiler $compiler): Compiler
        {
            return $compiler->raw('%');
        }
    }
}

namespace Shopware\PHPExtension\Twig\Node\Expression\Binary {
    use Shopware\PHPExtension\Twig\Compiler;
    use Shopware\PHPExtension\Twig\Node\Expression\ReturnNumberInterface;

    class MulBinary extends AbstractBinary implements ReturnNumberInterface
    {
        public function operator(Compiler $compiler): Compiler
        {
            return $compiler->raw('*');
        }
    }
}

namespace Shopware\PHPExtension\Twig\Node\Expression\Binary {
    use Shopware\PHPExtension\Twig\Compiler;
    use Shopware\PHPExtension\Twig\Node\CoercesChildrenToStringInterface;
    use Shopware\PHPExtension\Twig\Node\Expression\ReturnBoolInterface;

    class NotEqualBinary extends AbstractBinary implements ReturnBoolInterface, CoercesChildrenToStringInterface
    {
        public function compile(Compiler $compiler): void
        {
            if (\PHP_VERSION_ID >= 80000) {
                parent::compile($compiler);

                return;
            }

            $compiler
                ->raw('(0 !== CoreExtension::compare(')
                ->subcompile($this->getNode('left'))
                ->raw(', ')
                ->subcompile($this->getNode('right'))
                ->raw('))')
            ;
        }

        public function operator(Compiler $compiler): Compiler
        {
            return $compiler->raw('!=');
        }

        public function getStringCoercedChildNames(): array
        {
            return ['left', 'right'];
        }
    }
}

namespace Shopware\PHPExtension\Twig\Node\Expression\Binary {
    use Shopware\PHPExtension\Twig\Compiler;
    use Shopware\PHPExtension\Twig\Node\CoercesChildrenToStringInterface;
    use Shopware\PHPExtension\Twig\Node\Expression\ReturnBoolInterface;

    class NotInBinary extends AbstractBinary implements ReturnBoolInterface, CoercesChildrenToStringInterface
    {
        public function compile(Compiler $compiler): void
        {
            $compiler
                ->raw('!CoreExtension::inFilter(')
                ->subcompile($this->getNode('left'))
                ->raw(', ')
                ->subcompile($this->getNode('right'))
                ->raw(')')
            ;
        }

        public function operator(Compiler $compiler): Compiler
        {
            return $compiler->raw('not in');
        }

        public function getStringCoercedChildNames(): array
        {
            return ['left', 'right'];
        }
    }
}

namespace Shopware\PHPExtension\Twig\Node\Expression\Binary {
    use Shopware\PHPExtension\Twig\Compiler;
    use Shopware\PHPExtension\Twig\Node\Expression\ReturnBoolInterface;

    class NotSameAsBinary extends AbstractBinary implements ReturnBoolInterface
    {
        public function operator(Compiler $compiler): Compiler
        {
            return $compiler->raw('!==');
        }
    }
}

namespace Shopware\PHPExtension\Twig\Node\Expression\Binary {
    use Shopware\PHPExtension\Twig\Compiler;
    use Shopware\PHPExtension\Twig\Node\EmptyNode;
    use Shopware\PHPExtension\Twig\Node\Expression\AbstractExpression;
    use Shopware\PHPExtension\Twig\Node\Expression\BlockReferenceExpression;
    use Shopware\PHPExtension\Twig\Node\Expression\CoalescedValueExpression;
    use Shopware\PHPExtension\Twig\Node\Expression\GetAttrExpression;
    use Shopware\PHPExtension\Twig\Node\Expression\OperatorEscapeInterface;
    use Shopware\PHPExtension\Twig\Node\Expression\Test\DefinedTest;
    use Shopware\PHPExtension\Twig\Node\Expression\Test\NullTest;
    use Shopware\PHPExtension\Twig\Node\Expression\Unary\NotUnary;
    use Shopware\PHPExtension\Twig\Node\Expression\Variable\LocalVariable;
    use Shopware\PHPExtension\Twig\Node\Node;
    use Shopware\PHPExtension\Twig\TwigTest;

    final class NullCoalesceBinary extends AbstractBinary implements OperatorEscapeInterface
    {
        /**
         * @param AbstractExpression $left
         * @param AbstractExpression $right
         */
        public function __construct(Node $left, Node $right, int $lineno)
        {
            parent::__construct($left, $right, $lineno);

            $leftLine = $left->getTemplateLine();
            $test = new DefinedTest(clone $left, new TwigTest('defined', null, ['always_allowed_in_sandbox' => true]), new EmptyNode(), $leftLine);
            $left->setAttribute('always_defined', true);

            $value = $left;
            if (GetAttrExpression::class === $left::class) {
                $variable = new LocalVariable(null, $leftLine);
                $value = new CoalescedValueExpression($variable, $leftLine, $left);
                $this->setNode('left', new CoalescedValueExpression($variable, $leftLine));
            }

            // for "block()", we don't need the null test as the return value is always a string
            if (!$left instanceof BlockReferenceExpression) {
                $test = new AndBinary(
                    $test,
                    new NotUnary(new NullTest($value, new TwigTest('null', null, ['always_allowed_in_sandbox' => true]), new EmptyNode(), $leftLine), $leftLine),
                    $leftLine,
                );
            }

            $this->setNode('test', $test);
        }

        public function compile(Compiler $compiler): void
        {
            $compiler
                ->raw('((')
                ->subcompile($this->getNode('test'))
                ->raw(') ? (')
                ->subcompile($this->getNode('left'))
                ->raw(') : (')
                ->subcompile($this->getNode('right'))
                ->raw('))')
            ;
        }

        public function operator(Compiler $compiler): Compiler
        {
            return $compiler->raw('??');
        }

        public function getOperandNamesToEscape(): array
        {
            return ['left', 'right'];
        }
    }
}

namespace Shopware\PHPExtension\Twig\Node\Expression\Binary {
    use Shopware\PHPExtension\Twig\Compiler;
    use Shopware\PHPExtension\Twig\Error\SyntaxError;
    use Shopware\PHPExtension\Twig\Extension\SandboxExtension;
    use Shopware\PHPExtension\Twig\Node\Expression\AbstractExpression;
    use Shopware\PHPExtension\Twig\Node\Expression\ArrayExpression;
    use Shopware\PHPExtension\Twig\Node\Expression\Variable\AssignContextVariable;
    use Shopware\PHPExtension\Twig\Node\Node;

    class ObjectDestructuringSetBinary extends AbstractBinary
    {
        /** @var list<array{property: string, variable: string}> */
        private array $mappings = [];

        /**
         * @param ArrayExpression    $left  The array expression containing object/mapping destructuring properties
         * @param AbstractExpression $right The expression providing values for assignment
         */
        public function __construct(Node $left, Node $right, int $lineno)
        {
            if (!$left instanceof ArrayExpression) {
                throw new \LogicException('Left side must be ArrayExpression for object/mapping destructuring.');
            }
            foreach ($left->getKeyValuePairs() as $pair) {
                if (!$pair['value'] instanceof AssignContextVariable) {
                    throw new SyntaxError(\sprintf('Cannot assign to "%s", only variables can be assigned in object/mapping destructuring.', $pair['value']::class), $lineno);
                }

                $this->mappings[] = [
                    'property' => $pair['key']->getAttribute('value'),
                    'variable' => $pair['value']->getAttribute('name'),
                ];
            }

            parent::__construct($left, $right, $lineno);
        }

        public function compile(Compiler $compiler): void
        {
            $compiler->addDebugInfo($this);
            $var = '$'.$compiler->getVarName();
            $compiler->raw('[[');
            foreach ($this->mappings as $i => $mapping) {
                if ($i) {
                    $compiler->raw(', ');
                }
                $compiler->raw('$context[')->repr($mapping['variable'])->raw(']');
            }
            $compiler->raw('] = [');
            foreach ($this->mappings as $i => $mapping) {
                if ($i) {
                    $compiler->raw(', ');
                }
                $compiler->raw('CoreExtension::getAttribute($this->env, $this->source, ');
                if (0 === $i) {
                    $compiler->raw('('.$var.' = ')->subcompile($this->getNode('right'))->raw(')');
                } else {
                    $compiler->raw($var);
                }
                $compiler->raw(', ')->repr($mapping['property'])->raw(', [], \\Shopware\\PHPExtension\\Twig\\Template::ANY_CALL, false, false, ')->repr($compiler->getEnvironment()->hasExtension(SandboxExtension::class))->raw(', ')->repr($this->getNode('right')->getTemplateLine())->raw(')');
            }
            $compiler->raw('], '.$var.' = null][0]');
        }

        public function operator(Compiler $compiler): Compiler
        {
            return $compiler->raw('=');
        }
    }
}

namespace Shopware\PHPExtension\Twig\Node\Expression\Binary {
    use Shopware\PHPExtension\Twig\Compiler;
    use Shopware\PHPExtension\Twig\Node\Expression\ReturnBoolInterface;
    use Shopware\PHPExtension\Twig\Node\Expression\Test\TrueTest;
    use Shopware\PHPExtension\Twig\Node\Node;

    class OrBinary extends AbstractBinary implements ReturnBoolInterface
    {
        public function __construct(Node $left, Node $right, int $lineno)
        {
            parent::__construct(TrueTest::wrap($left), TrueTest::wrap($right), $lineno);
        }

        public function operator(Compiler $compiler): Compiler
        {
            return $compiler->raw('||');
        }
    }
}

namespace Shopware\PHPExtension\Twig\Node\Expression\Binary {
    use Shopware\PHPExtension\Twig\Compiler;
    use Shopware\PHPExtension\Twig\Node\Expression\ReturnNumberInterface;

    class PowerBinary extends AbstractBinary implements ReturnNumberInterface
    {
        public function operator(Compiler $compiler): Compiler
        {
            return $compiler->raw('**');
        }
    }
}

namespace Shopware\PHPExtension\Twig\Node\Expression\Binary {
    use Shopware\PHPExtension\Twig\Compiler;
    use Shopware\PHPExtension\Twig\Node\CoercesChildrenToStringInterface;
    use Shopware\PHPExtension\Twig\Node\Expression\ReturnArrayInterface;

    class RangeBinary extends AbstractBinary implements ReturnArrayInterface, CoercesChildrenToStringInterface
    {
        public function compile(Compiler $compiler): void
        {
            $compiler
                ->raw('range(')
                ->subcompile($this->getNode('left'))
                ->raw(', ')
                ->subcompile($this->getNode('right'))
                ->raw(')')
            ;
        }

        public function operator(Compiler $compiler): Compiler
        {
            return $compiler->raw('..');
        }

        public function getStringCoercedChildNames(): array
        {
            return ['left', 'right'];
        }
    }
}

namespace Shopware\PHPExtension\Twig\Node\Expression\Binary {
    use Shopware\PHPExtension\Twig\Compiler;
    use Shopware\PHPExtension\Twig\Node\Expression\ReturnBoolInterface;

    class SameAsBinary extends AbstractBinary implements ReturnBoolInterface
    {
        public function operator(Compiler $compiler): Compiler
        {
            return $compiler->raw('===');
        }
    }
}

namespace Shopware\PHPExtension\Twig\Node\Expression\Binary {
    use Shopware\PHPExtension\Twig\Compiler;
    use Shopware\PHPExtension\Twig\Error\SyntaxError;
    use Shopware\PHPExtension\Twig\Node\Expression\AbstractExpression;
    use Shopware\PHPExtension\Twig\Node\Expression\ArrayExpression;
    use Shopware\PHPExtension\Twig\Node\Expression\EmptyExpression;
    use Shopware\PHPExtension\Twig\Node\Expression\Variable\AssignContextVariable;
    use Shopware\PHPExtension\Twig\Node\Node;

    class SequenceDestructuringSetBinary extends AbstractBinary
    {
        private array $variables = [];

        /**
         * @param ArrayExpression    $left  The array expression containing variables to assign to
         * @param AbstractExpression $right The expression providing values for assignment
         */
        public function __construct(Node $left, Node $right, int $lineno)
        {
            foreach ($left->getKeyValuePairs() as $pair) {
                if ($pair['value'] instanceof EmptyExpression) {
                    $this->variables[] = null;
                } elseif ($pair['value'] instanceof AssignContextVariable) {
                    $this->variables[] = $pair['value']->getAttribute('name');
                } else {
                    throw new SyntaxError(\sprintf('Cannot assign to "%s", only variables can be assigned in sequence destructuring.', $pair['value']::class), $lineno);
                }
            }

            parent::__construct($left, $right, $lineno);
        }

        public function compile(Compiler $compiler): void
        {
            $compiler->addDebugInfo($this);
            $var = '$'.$compiler->getVarName();
            $compiler
                ->raw('[(('.$var.' = ')
                ->subcompile($this->getNode('right'))
                ->raw(') instanceof \Traversable ? CoreExtension::destructureSequence($context, ')
                ->repr($this->variables)
                ->raw(', '.$var.') : ([')
            ;
            foreach ($this->variables as $i => $name) {
                if ($i) {
                    $compiler->raw(', ');
                }
                if (null !== $name) {
                    $compiler->raw('$context[')->repr($name)->raw(']');
                }
            }
            $compiler
                ->raw('] = array_pad('.$var.', ')
                ->repr(\count($this->variables))
                ->raw(', null))), '.$var.' = null][0]')
            ;
        }

        public function operator(Compiler $compiler): Compiler
        {
            return $compiler->raw('=');
        }
    }
}

namespace Shopware\PHPExtension\Twig\Node\Expression\Binary {
    use Shopware\PHPExtension\Twig\Compiler;
    use Shopware\PHPExtension\Twig\Node\Expression\AbstractExpression;
    use Shopware\PHPExtension\Twig\Node\Expression\Variable\AssignContextVariable;
    use Shopware\PHPExtension\Twig\Node\Expression\Variable\ContextVariable;
    use Shopware\PHPExtension\Twig\Node\Node;

    class SetBinary extends AbstractBinary
    {
        /**
         * @param ContextVariable    $left
         * @param AbstractExpression $right
         */
        public function __construct(Node $left, Node $right, int $lineno)
        {
            $name = $left->getAttribute('name');
            if (!\is_string($name)) {
                throw new \LogicException('The "name" attribute must be a string.');
            }
            $left = new AssignContextVariable($name, $left->getTemplateLine());

            parent::__construct($left, $right, $lineno);
        }

        public function operator(Compiler $compiler): Compiler
        {
            return $compiler->raw('=');
        }
    }
}

namespace Shopware\PHPExtension\Twig\Node\Expression\Binary {
    use Shopware\PHPExtension\Twig\Compiler;
    use Shopware\PHPExtension\Twig\Node\CoercesChildrenToStringInterface;
    use Shopware\PHPExtension\Twig\Node\Expression\ReturnNumberInterface;

    class SpaceshipBinary extends AbstractBinary implements ReturnNumberInterface, CoercesChildrenToStringInterface
    {
        public function operator(Compiler $compiler): Compiler
        {
            return $compiler->raw('<=>');
        }

        public function getStringCoercedChildNames(): array
        {
            return ['left', 'right'];
        }
    }
}

namespace Shopware\PHPExtension\Twig\Node\Expression\Binary {
    use Shopware\PHPExtension\Twig\Compiler;
    use Shopware\PHPExtension\Twig\Node\Expression\ReturnBoolInterface;

    class StartsWithBinary extends AbstractBinary implements ReturnBoolInterface
    {
        public function compile(Compiler $compiler): void
        {
            $left = $compiler->getVarName();
            $right = $compiler->getVarName();
            $compiler
                ->raw(\sprintf('(is_string($%s = ', $left))
                ->subcompile($this->getNode('left'))
                ->raw(\sprintf(') && is_string($%s = ', $right))
                ->subcompile($this->getNode('right'))
                ->raw(\sprintf(') && str_starts_with($%1$s, $%2$s))', $left, $right))
            ;
        }

        public function operator(Compiler $compiler): Compiler
        {
            return $compiler->raw('');
        }
    }
}

namespace Shopware\PHPExtension\Twig\Node\Expression\Binary {
    use Shopware\PHPExtension\Twig\Compiler;
    use Shopware\PHPExtension\Twig\Node\Expression\ReturnNumberInterface;

    class SubBinary extends AbstractBinary implements ReturnNumberInterface
    {
        public function operator(Compiler $compiler): Compiler
        {
            return $compiler->raw('-');
        }
    }
}

namespace Shopware\PHPExtension\Twig\Node\Expression\Binary {
    use Shopware\PHPExtension\Twig\Compiler;
    use Shopware\PHPExtension\Twig\Node\Expression\ReturnBoolInterface;
    use Shopware\PHPExtension\Twig\Node\Expression\Test\TrueTest;
    use Shopware\PHPExtension\Twig\Node\Node;

    class XorBinary extends AbstractBinary implements ReturnBoolInterface
    {
        public function __construct(Node $left, Node $right, int $lineno)
        {
            parent::__construct(TrueTest::wrap($left), TrueTest::wrap($right), $lineno);
        }

        public function operator(Compiler $compiler): Compiler
        {
            return $compiler->raw('xor');
        }
    }
}

namespace Shopware\PHPExtension\Twig\Node\Expression {
    use Shopware\PHPExtension\Twig\Compiler;
    use Shopware\PHPExtension\Twig\Node\CoercesChildrenToStringInterface;
    use Shopware\PHPExtension\Twig\Node\Node;

    class BlockReferenceExpression extends AbstractExpression implements SupportDefinedTestInterface, CoercesChildrenToStringInterface
    {
        use SupportDefinedTestDeprecationTrait;
        use SupportDefinedTestTrait;

        /**
         * @param AbstractExpression $name
         */
        public function __construct(Node $name, ?Node $template, int $lineno)
        {
            if (!$name instanceof AbstractExpression) {
                \Shopware\PHPExtension\Twig\Internal\Operations::deprecate('twig/twig', '3.15', 'Not passing a "%s" instance to the "node" argument of "%s" is deprecated ("%s" given).', AbstractExpression::class, static::class, $name::class);
            }

            $nodes = ['name' => $name];
            if (null !== $template) {
                $nodes['template'] = $template;
            }

            parent::__construct($nodes, ['output' => false], $lineno);
        }

        public function compile(Compiler $compiler): void
        {
            if ($this->definedTest) {
                $this->compileTemplateCall($compiler, 'hasBlock');
            } else {
                if ($this->getAttribute('output')) {
                    $compiler->addDebugInfo($this);

                    $compiler->write('yield from ');
                    $this
                        ->compileTemplateCall($compiler, 'yieldBlock')
                        ->raw(";\n");
                } else {
                    $this->compileTemplateCall($compiler, 'renderBlock');
                }
            }
        }

        public function getStringCoercedChildNames(): array
        {
            // the template expression is resolved through the loader, which coerces it to a string
            return $this->hasNode('template') ? ['template'] : [];
        }

        private function compileTemplateCall(Compiler $compiler, string $method): Compiler
        {
            if (!$this->hasNode('template')) {
                $compiler->write('$this');
            } else {
                $compiler
                    ->write('$this->load(')
                    ->subcompile($this->getNode('template'))
                    ->raw(', ')
                    ->repr($this->getTemplateLine())
                    ->raw(')')
                ;
            }

            $compiler->raw(\sprintf('->unwrap()->%s', $method));

            return $this->compileBlockArguments($compiler);
        }

        private function compileBlockArguments(Compiler $compiler): Compiler
        {
            $compiler
                ->raw('(')
                ->subcompile($this->getNode('name'))
                ->raw(', $context');

            if (!$this->hasNode('template')) {
                $compiler->raw(', $blocks');
            }

            return $compiler->raw(')');
        }
    }
}

namespace Shopware\PHPExtension\Twig\Node\Expression {
    use Shopware\PHPExtension\Twig\Compiler;
    use Shopware\PHPExtension\Twig\Error\SyntaxError;
    use Shopware\PHPExtension\Twig\Extension\ExtensionInterface;
    use Shopware\PHPExtension\Twig\Node\Node;
    use Shopware\PHPExtension\Twig\TwigCallableInterface;
    use Shopware\PHPExtension\Twig\TwigFilter;
    use Shopware\PHPExtension\Twig\TwigFunction;
    use Shopware\PHPExtension\Twig\TwigTest;
    use Shopware\PHPExtension\Twig\Util\CallableArgumentsExtractor;
    use Shopware\PHPExtension\Twig\Util\ReflectionCallable;

    abstract class CallExpression extends AbstractExpression
    {
        private $reflector;

        /**
         * @return void
         */
        protected function compileCallable(Compiler $compiler)
        {
            $twigCallable = $this->getTwigCallable();
            $callable = $twigCallable->getCallable();

            if (\is_string($callable) && !str_contains($callable, '::')) {
                $compiler->raw($callable);
            } else {
                $rc = $this->reflectCallable($twigCallable);
                $r = $rc->getReflector();
                $callable = $rc->getCallable();

                if (\is_string($callable)) {
                    $compiler->raw($callable);
                } elseif (\is_array($callable) && \is_string($callable[0])) {
                    if (!$r instanceof \ReflectionMethod || $r->isStatic()) {
                        $compiler->raw(\sprintf('%s::%s', $callable[0], $callable[1]));
                    } else {
                        $compiler->raw(\sprintf('$this->env->getRuntime(\'%s\')->%s', $callable[0], $callable[1]));
                    }
                } elseif (\is_array($callable) && $callable[0] instanceof ExtensionInterface) {
                    $class = \get_class($callable[0]);
                    if (!$compiler->getEnvironment()->hasExtension($class)) {
                        // Compile a non-optimized call to trigger a \Shopware\PHPExtension\Twig\Error\RuntimeError, which cannot be a compile-time error
                        $compiler->raw(\sprintf('$this->env->getExtension(\'%s\')', $class));
                    } else {
                        $compiler->raw(\sprintf('$this->extensions[\'%s\']', ltrim($class, '\\')));
                    }

                    $compiler->raw(\sprintf('->%s', $callable[1]));
                } else {
                    $compiler->raw(\sprintf('$this->env->get%s(\'%s\')->getCallable()', ucfirst($this->getAttribute('type')), $twigCallable->getDynamicName()));
                }
            }

            $this->compileArguments($compiler);
        }

        protected function compileArguments(Compiler $compiler, $isArray = false): void
        {
            if (\func_num_args() >= 2) {
                \Shopware\PHPExtension\Twig\Internal\Operations::deprecate('twig/twig', '3.11', 'Passing a second argument to "%s()" is deprecated.', __METHOD__);
            }

            $compiler->raw($isArray ? '[' : '(');

            $first = true;

            $twigCallable = $this->getAttribute('twig_callable');

            if ($twigCallable->needsCharset()) {
                $compiler->raw('$this->env->getCharset()');
                $first = false;
            }

            if ($twigCallable->needsEnvironment()) {
                if (!$first) {
                    $compiler->raw(', ');
                }
                $compiler->raw('$this->env');
                $first = false;
            }

            if ($twigCallable->needsContext()) {
                if (!$first) {
                    $compiler->raw(', ');
                }
                $compiler->raw('$context');
                $first = false;
            }

            if (self::needsIsSandboxed($twigCallable)) {
                if (!$first) {
                    $compiler->raw(', ');
                }
                $compiler->raw('$this->env->hasExtension(\Shopware\PHPExtension\Twig\Extension\SandboxExtension::class) && $this->env->getExtension(\Shopware\PHPExtension\Twig\Extension\SandboxExtension::class)->getChecker()->isSandboxed($this->source)');
                $first = false;
            }

            foreach ($twigCallable->getArguments() as $argument) {
                if (!$first) {
                    $compiler->raw(', ');
                }
                $compiler->string($argument);
                $first = false;
            }

            if ($this->hasNode('node')) {
                if (!$first) {
                    $compiler->raw(', ');
                }
                $compiler->subcompile($this->getNode('node'));
                $first = false;
            }

            if ($this->hasNode('arguments')) {
                $arguments = (new CallableArgumentsExtractor($this, $this->getAttribute('twig_callable')))->extractArguments($this->getNode('arguments'));
                foreach ($arguments as $node) {
                    if (!$first) {
                        $compiler->raw(', ');
                    }
                    $compiler->subcompile($node);
                    $first = false;
                }
            }

            $compiler->raw($isArray ? ']' : ')');
        }

        /**
         * @deprecated since Twig 3.12, use Shopware\PHPExtension\Twig\Util\CallableArgumentsExtractor::getArguments() instead
         */
        protected function getArguments($callable, $arguments)
        {
            \Shopware\PHPExtension\Twig\Internal\Operations::deprecate('twig/twig', '3.12', 'The "%s()" method is deprecated, use Shopware\PHPExtension\Twig\Util\CallableArgumentsExtractor::getArguments() instead.', __METHOD__);

            $callType = $this->getAttribute('type');
            $callName = $this->getAttribute('name');

            $parameters = [];
            $named = false;
            foreach ($arguments as $name => $node) {
                if (!\is_int($name)) {
                    $named = true;
                    $name = $this->normalizeName($name);
                } elseif ($named) {
                    throw new SyntaxError(\sprintf('Positional arguments cannot be used after named arguments for %s "%s".', $callType, $callName), $this->getTemplateLine(), $this->getSourceContext());
                }

                $parameters[$name] = $node;
            }

            $isVariadic = $this->getAttribute('twig_callable')->isVariadic();
            if (!$named && !$isVariadic) {
                return $parameters;
            }

            if (!$callable) {
                if ($named) {
                    $message = \sprintf('Named arguments are not supported for %s "%s".', $callType, $callName);
                } else {
                    $message = \sprintf('Arbitrary positional arguments are not supported for %s "%s".', $callType, $callName);
                }

                throw new \LogicException($message);
            }

            [$callableParameters, $isPhpVariadic] = $this->getCallableParameters($callable, $isVariadic);
            $arguments = [];
            $names = [];
            $missingArguments = [];
            $optionalArguments = [];
            $pos = 0;
            foreach ($callableParameters as $callableParameter) {
                $name = $this->normalizeName($callableParameter->name);
                if (\PHP_VERSION_ID >= 80000 && 'range' === $callable) {
                    if ('start' === $name) {
                        $name = 'low';
                    } elseif ('end' === $name) {
                        $name = 'high';
                    }
                }

                $names[] = $name;

                if (\array_key_exists($name, $parameters)) {
                    if (\array_key_exists($pos, $parameters)) {
                        throw new SyntaxError(\sprintf('Argument "%s" is defined twice for %s "%s".', $name, $callType, $callName), $this->getTemplateLine(), $this->getSourceContext());
                    }

                    if (\count($missingArguments)) {
                        throw new SyntaxError(\sprintf(
                            'Argument "%s" could not be assigned for %s "%s(%s)" because it is mapped to an internal PHP function which cannot determine default value for optional argument%s "%s".',
                            $name, $callType, $callName, implode(', ', $names), \count($missingArguments) > 1 ? 's' : '', implode('", "', $missingArguments)
                        ), $this->getTemplateLine(), $this->getSourceContext());
                    }

                    $arguments = array_merge($arguments, $optionalArguments);
                    $arguments[] = $parameters[$name];
                    unset($parameters[$name]);
                    $optionalArguments = [];
                } elseif (\array_key_exists($pos, $parameters)) {
                    $arguments = array_merge($arguments, $optionalArguments);
                    $arguments[] = $parameters[$pos];
                    unset($parameters[$pos]);
                    $optionalArguments = [];
                    ++$pos;
                } elseif ($callableParameter->isDefaultValueAvailable()) {
                    $optionalArguments[] = new ConstantExpression($callableParameter->getDefaultValue(), -1);
                } elseif ($callableParameter->isOptional()) {
                    if (!$parameters) {
                        break;
                    }
                    $missingArguments[] = $name;
                } else {
                    throw new SyntaxError(\sprintf('Value for argument "%s" is required for %s "%s".', $name, $callType, $callName), $this->getTemplateLine(), $this->getSourceContext());
                }
            }

            if ($isVariadic) {
                $arbitraryArguments = $isPhpVariadic ? new VariadicExpression([], -1) : new ArrayExpression([], -1);
                foreach ($parameters as $key => $value) {
                    if (\is_int($key)) {
                        $arbitraryArguments->addElement($value);
                    } else {
                        $arbitraryArguments->addElement($value, new ConstantExpression($key, -1));
                    }
                    unset($parameters[$key]);
                }

                if ($arbitraryArguments->count()) {
                    $arguments = array_merge($arguments, $optionalArguments);
                    $arguments[] = $arbitraryArguments;
                }
            }

            if ($parameters) {
                $unknownParameter = null;
                foreach ($parameters as $parameter) {
                    if ($parameter instanceof Node) {
                        $unknownParameter = $parameter;
                        break;
                    }
                }

                throw new SyntaxError(
                    \sprintf(
                        'Unknown argument%s "%s" for %s "%s(%s)".',
                        \count($parameters) > 1 ? 's' : '', implode('", "', array_keys($parameters)), $callType, $callName, implode(', ', $names)
                    ),
                    $unknownParameter ? $unknownParameter->getTemplateLine() : $this->getTemplateLine(),
                    $unknownParameter ? $unknownParameter->getSourceContext() : $this->getSourceContext()
                );
            }

            return $arguments;
        }

        /**
         * @deprecated since Twig 3.12
         */
        protected function normalizeName(string $name): string
        {
            \Shopware\PHPExtension\Twig\Internal\Operations::deprecate('twig/twig', '3.12', 'The "%s()" method is deprecated.', __METHOD__);

            return strtolower(preg_replace(['/([A-Z]+)([A-Z][a-z])/', '/([a-z\d])([A-Z])/'], ['\\1_\\2', '\\1_\\2'], $name));
        }

        // To be removed in 4.0
        private function getCallableParameters($callable, bool $isVariadic): array
        {
            $twigCallable = $this->getAttribute('twig_callable');
            $rc = $this->reflectCallable($twigCallable);
            $callableName = $rc->getName();

            $parameters = $rc->getTwigParameters($this->hasNode('node'));

            $isPhpVariadic = false;
            if ($isVariadic) {
                $argument = end($parameters);
                $isArray = $argument && $argument->hasType() && $argument->getType() instanceof \ReflectionNamedType && 'array' === $argument->getType()->getName();
                if ($isArray && $argument->isDefaultValueAvailable() && [] === $argument->getDefaultValue()) {
                    array_pop($parameters);
                } elseif ($argument && $argument->isVariadic()) {
                    array_pop($parameters);
                    $isPhpVariadic = true;
                } else {
                    throw new \LogicException(\sprintf('The last parameter of "%s" for %s "%s" must be an array with default value, eg. "array $arg = []".', $callableName, $this->getAttribute('type'), $twigCallable->getName()));
                }
            }

            return [$parameters, $isPhpVariadic];
        }

        private function reflectCallable(TwigCallableInterface $callable): ReflectionCallable
        {
            if (!$this->reflector) {
                $this->reflector = new ReflectionCallable($callable);
            }

            return $this->reflector;
        }

        /**
         * @internal
         *
         * To be removed in 4.0 and replaced by $twigCallable->needsIsSandboxed().
         */
        public static function needsIsSandboxed(TwigCallableInterface $twigCallable): bool
        {
            if (method_exists($twigCallable, 'needsIsSandboxed')) {
                return $twigCallable->needsIsSandboxed();
            }

            \Shopware\PHPExtension\Twig\Internal\Operations::deprecate('twig/twig', '3.25', 'Not implementing the "needsIsSandboxed()" method in "%s" is deprecated. This method will be part of the "%s" interface in 4.0.', $twigCallable::class, TwigCallableInterface::class);

            return false;
        }

        /**
         * Overrides the Twig callable based on attributes (as potentially, attributes changed between the creation and the compilation of the node).
         *
         * To be removed in 4.0 and replace by $this->getAttribute('twig_callable').
         */
        private function getTwigCallable(): TwigCallableInterface
        {
            $current = $this->getAttribute('twig_callable');

            $this->setAttribute('twig_callable', match ($this->getAttribute('type')) {
                'test' => (new TwigTest(
                    $this->getAttribute('name'),
                    $this->hasAttribute('callable') ? $this->getAttribute('callable') : $current->getCallable(),
                    [
                        'needs_is_sandboxed' => $this->hasAttribute('needs_is_sandboxed') ? $this->getAttribute('needs_is_sandboxed') : self::needsIsSandboxed($current),
                        'is_variadic' => $this->hasAttribute('is_variadic') ? $this->getAttribute('is_variadic') : $current->isVariadic(),
                    ],
                ))->withDynamicArguments($this->getAttribute('name'), $this->hasAttribute('dynamic_name') ? $this->getAttribute('dynamic_name') : $current->getDynamicName(), $this->hasAttribute('arguments') ? $this->getAttribute('arguments') : $current->getArguments()),
                'function' => (new TwigFunction(
                    $this->hasAttribute('name') ? $this->getAttribute('name') : $current->getName(),
                    $this->hasAttribute('callable') ? $this->getAttribute('callable') : $current->getCallable(),
                    [
                        'needs_environment' => $this->hasAttribute('needs_environment') ? $this->getAttribute('needs_environment') : $current->needsEnvironment(),
                        'needs_context' => $this->hasAttribute('needs_context') ? $this->getAttribute('needs_context') : $current->needsContext(),
                        'needs_charset' => $this->hasAttribute('needs_charset') ? $this->getAttribute('needs_charset') : $current->needsCharset(),
                        'needs_is_sandboxed' => $this->hasAttribute('needs_is_sandboxed') ? $this->getAttribute('needs_is_sandboxed') : self::needsIsSandboxed($current),
                        'is_variadic' => $this->hasAttribute('is_variadic') ? $this->getAttribute('is_variadic') : $current->isVariadic(),
                    ],
                ))->withDynamicArguments($this->getAttribute('name'), $this->hasAttribute('dynamic_name') ? $this->getAttribute('dynamic_name') : $current->getDynamicName(), $this->hasAttribute('arguments') ? $this->getAttribute('arguments') : $current->getArguments()),
                'filter' => (new TwigFilter(
                    $this->getAttribute('name'),
                    $this->hasAttribute('callable') ? $this->getAttribute('callable') : $current->getCallable(),
                    [
                        'needs_environment' => $this->hasAttribute('needs_environment') ? $this->getAttribute('needs_environment') : $current->needsEnvironment(),
                        'needs_context' => $this->hasAttribute('needs_context') ? $this->getAttribute('needs_context') : $current->needsContext(),
                        'needs_charset' => $this->hasAttribute('needs_charset') ? $this->getAttribute('needs_charset') : $current->needsCharset(),
                        'needs_is_sandboxed' => $this->hasAttribute('needs_is_sandboxed') ? $this->getAttribute('needs_is_sandboxed') : self::needsIsSandboxed($current),
                        'is_variadic' => $this->hasAttribute('is_variadic') ? $this->getAttribute('is_variadic') : $current->isVariadic(),
                    ],
                ))->withDynamicArguments($this->getAttribute('name'), $this->hasAttribute('dynamic_name') ? $this->getAttribute('dynamic_name') : $current->getDynamicName(), $this->hasAttribute('arguments') ? $this->getAttribute('arguments') : $current->getArguments()),
            });

            return $this->getAttribute('twig_callable');
        }
    }
}

namespace Shopware\PHPExtension\Twig\Node\Expression {
    use Shopware\PHPExtension\Twig\Compiler;
    use Shopware\PHPExtension\Twig\Node\Expression\Variable\LocalVariable;

    final class CoalescedValueExpression extends AbstractExpression
    {
        // Keep the variable shared between the write and read when the AST is cloned
        public function __construct(private LocalVariable $variable, int $lineno, ?AbstractExpression $value = null)
        {
            parent::__construct(null === $value ? [] : ['value' => $value], [], $lineno);
        }

        public function compile(Compiler $compiler): void
        {
            if (!$this->hasNode('value')) {
                // Release the value so it is not kept until the end of the template method
                $compiler
                    ->raw('[')
                    ->subcompile($this->variable)
                    ->raw(', ')
                    ->subcompile($this->variable)
                    ->raw(' = null][0]');

                return;
            }

            $this->variable->setAttribute('name', $compiler->getVarName());
            $compiler
                ->raw('(')
                ->subcompile($this->variable)
                ->raw(' = ')
                ->subcompile($this->getNode('value'))
                ->raw(')');
        }
    }
}

namespace Shopware\PHPExtension\Twig\Node\Expression {
    use Shopware\PHPExtension\Twig\Compiler;
    use Shopware\PHPExtension\Twig\Node\Expression\Ternary\ConditionalTernary;

    class ConditionalExpression extends AbstractExpression implements OperatorEscapeInterface
    {
        public function __construct(AbstractExpression $expr1, AbstractExpression $expr2, AbstractExpression $expr3, int $lineno)
        {
            \Shopware\PHPExtension\Twig\Internal\Operations::deprecate('twig/twig', '3.17', \sprintf('"%s" is deprecated; use "%s" instead.', __CLASS__, ConditionalTernary::class));

            parent::__construct(['expr1' => $expr1, 'expr2' => $expr2, 'expr3' => $expr3], [], $lineno);
        }

        public function compile(Compiler $compiler): void
        {
            // Ternary with no then uses Elvis operator
            if ($this->getNode('expr1') === $this->getNode('expr2')) {
                $compiler
                    ->raw('((')
                    ->subcompile($this->getNode('expr1'))
                    ->raw(') ?: (')
                    ->subcompile($this->getNode('expr3'))
                    ->raw('))');
            } else {
                $compiler
                    ->raw('((')
                    ->subcompile($this->getNode('expr1'))
                    ->raw(') ? (')
                    ->subcompile($this->getNode('expr2'))
                    ->raw(') : (')
                    ->subcompile($this->getNode('expr3'))
                    ->raw('))');
            }
        }

        public function getOperandNamesToEscape(): array
        {
            return ['expr2', 'expr3'];
        }
    }
}

namespace Shopware\PHPExtension\Twig\Node\Expression {
    use Shopware\PHPExtension\Twig\Compiler;

    class ConstantExpression extends AbstractExpression implements SupportDefinedTestInterface, ReturnPrimitiveTypeInterface
    {
        use SupportDefinedTestTrait;

        public function __construct($value, int $lineno)
        {
            parent::__construct([], ['value' => $value], $lineno);
        }

        public function compile(Compiler $compiler): void
        {
            $compiler->repr($this->definedTest ? true : $this->getAttribute('value'));
        }
    }
}

namespace Shopware\PHPExtension\Twig\Node\Expression {
    use Shopware\PHPExtension\Twig\Compiler;

    final class EmptyExpression extends AbstractExpression
    {
        public function __construct(int $lineno)
        {
            parent::__construct([], [], $lineno);
        }

        public function compile(Compiler $compiler): void
        {
        }
    }
}

namespace Shopware\PHPExtension\Twig\Node\Expression\Filter {
    use Shopware\PHPExtension\Twig\Attribute\FirstClassTwigCallableReady;
    use Shopware\PHPExtension\Twig\Compiler;
    use Shopware\PHPExtension\Twig\Internal\Php\CoreExtension;
    use Shopware\PHPExtension\Twig\Node\EmptyNode;
    use Shopware\PHPExtension\Twig\Node\Expression\AbstractExpression;
    use Shopware\PHPExtension\Twig\Node\Expression\ConstantExpression;
    use Shopware\PHPExtension\Twig\Node\Expression\FilterExpression;
    use Shopware\PHPExtension\Twig\Node\Expression\GetAttrExpression;
    use Shopware\PHPExtension\Twig\Node\Expression\Ternary\ConditionalTernary;
    use Shopware\PHPExtension\Twig\Node\Expression\Test\DefinedTest;
    use Shopware\PHPExtension\Twig\Node\Expression\Variable\ContextVariable;
    use Shopware\PHPExtension\Twig\Node\Node;
    use Shopware\PHPExtension\Twig\TwigFilter;
    use Shopware\PHPExtension\Twig\TwigTest;

    class DefaultFilter extends FilterExpression
    {
        /**
         * @param AbstractExpression $node
         */
        #[FirstClassTwigCallableReady]
        public function __construct(Node $node, TwigFilter|ConstantExpression $filter, Node $arguments, int $lineno)
        {
            if (!$node instanceof AbstractExpression) {
                \Shopware\PHPExtension\Twig\Internal\Operations::deprecate('twig/twig', '3.15', 'Not passing a "%s" instance to the "node" argument of "%s" is deprecated ("%s" given).', AbstractExpression::class, static::class, $node::class);
            }

            if ($filter instanceof TwigFilter) {
                $name = $filter->getName();
                $default = new FilterExpression($node, $filter, $arguments, $node->getTemplateLine());
            } else {
                $name = $filter->getAttribute('value');
                $default = new FilterExpression($node, new TwigFilter('default', [CoreExtension::class, 'default']), $arguments, $node->getTemplateLine());
            }

            if ('default' === $name && ($node instanceof ContextVariable || $node instanceof GetAttrExpression)) {
                $test = new DefinedTest(clone $node, new TwigTest('defined', null, ['always_allowed_in_sandbox' => true]), new EmptyNode(), $node->getTemplateLine());
                $false = \count($arguments) ? clone $arguments->getNode('0') : new ConstantExpression('', $node->getTemplateLine());

                $node = new ConditionalTernary($test, $default, $false, $node->getTemplateLine());
            } else {
                $node = $default;
            }

            parent::__construct($node, $filter, $arguments, $lineno);
        }

        public function compile(Compiler $compiler): void
        {
            $compiler->subcompile($this->getNode('node'));
        }
    }
}

namespace Shopware\PHPExtension\Twig\Node\Expression\Filter {
    use Shopware\PHPExtension\Twig\Attribute\FirstClassTwigCallableReady;
    use Shopware\PHPExtension\Twig\Compiler;
    use Shopware\PHPExtension\Twig\Node\Expression\AbstractExpression;
    use Shopware\PHPExtension\Twig\Node\Expression\ConstantExpression;
    use Shopware\PHPExtension\Twig\Node\Expression\FilterExpression;
    use Shopware\PHPExtension\Twig\Node\Node;
    use Shopware\PHPExtension\Twig\TwigFilter;

    final class EscapeFilter extends FilterExpression
    {
        /**
         * @param AbstractExpression $node
         */
        #[FirstClassTwigCallableReady]
        public function __construct(Node $node, TwigFilter|ConstantExpression $filter, Node $arguments, int $lineno)
        {
            parent::__construct($node, $filter, $arguments, $lineno);

            $this->setAttribute('template_escaper', false);
        }

        protected function compileCallable(Compiler $compiler): void
        {
            if (!$this->getAttribute('template_escaper')) {
                parent::compileCallable($compiler);

                return;
            }

            $compiler->raw('$this->escaper->escape');
            $this->compileArguments($compiler);
        }
    }
}

namespace Shopware\PHPExtension\Twig\Node\Expression\Filter {
    use Shopware\PHPExtension\Twig\Attribute\FirstClassTwigCallableReady;
    use Shopware\PHPExtension\Twig\Compiler;
    use Shopware\PHPExtension\Twig\Node\EmptyNode;
    use Shopware\PHPExtension\Twig\Node\Expression\AbstractExpression;
    use Shopware\PHPExtension\Twig\Node\Expression\ConstantExpression;
    use Shopware\PHPExtension\Twig\Node\Expression\FilterExpression;
    use Shopware\PHPExtension\Twig\Node\Node;
    use Shopware\PHPExtension\Twig\TwigFilter;

    class RawFilter extends FilterExpression
    {
        /**
         * @param AbstractExpression $node
         */
        #[FirstClassTwigCallableReady]
        public function __construct(Node $node, TwigFilter|ConstantExpression|null $filter = null, ?Node $arguments = null, int $lineno = 0)
        {
            if (!$node instanceof AbstractExpression) {
                \Shopware\PHPExtension\Twig\Internal\Operations::deprecate('twig/twig', '3.15', 'Not passing a "%s" instance to the "node" argument of "%s" is deprecated ("%s" given).', AbstractExpression::class, static::class, $node::class);
            }

            parent::__construct($node, $filter ?: new TwigFilter('raw', null, ['is_safe' => ['all']]), $arguments ?: new EmptyNode(), $lineno ?: $node->getTemplateLine());
        }

        public function compile(Compiler $compiler): void
        {
            $compiler->subcompile($this->getNode('node'));
        }
    }
}

namespace Shopware\PHPExtension\Twig\Node\Expression {
    use Shopware\PHPExtension\Twig\Attribute\FirstClassTwigCallableReady;
    use Shopware\PHPExtension\Twig\Compiler;
    use Shopware\PHPExtension\Twig\Node\CoercesChildrenToStringInterface;
    use Shopware\PHPExtension\Twig\Node\NameDeprecation;
    use Shopware\PHPExtension\Twig\Node\Node;
    use Shopware\PHPExtension\Twig\TwigFilter;

    class FilterExpression extends CallExpression implements CoercesChildrenToStringInterface
    {
        /**
         * @param AbstractExpression $node
         */
        #[FirstClassTwigCallableReady]
        public function __construct(Node $node, TwigFilter|ConstantExpression $filter, Node $arguments, int $lineno)
        {
            if (!$node instanceof AbstractExpression) {
                \Shopware\PHPExtension\Twig\Internal\Operations::deprecate('twig/twig', '3.15', 'Not passing a "%s" instance to the "node" argument of "%s" is deprecated ("%s" given).', AbstractExpression::class, static::class, $node::class);
            }

            if ($filter instanceof TwigFilter) {
                $name = $filter->getName();
                $filterName = new ConstantExpression($name, $lineno);
            } else {
                $name = $filter->getAttribute('value');
                $filterName = $filter;
                \Shopware\PHPExtension\Twig\Internal\Operations::deprecate('twig/twig', '3.12', 'Not passing an instance of "TwigFilter" when creating a "%s" filter of type "%s" is deprecated.', $name, static::class);
            }

            parent::__construct(['node' => $node, 'filter' => $filterName, 'arguments' => $arguments], ['name' => $name, 'type' => 'filter'], $lineno);

            if ($filter instanceof TwigFilter) {
                $this->setAttribute('twig_callable', $filter);
            }

            $this->deprecateNode('filter', new NameDeprecation('twig/twig', '3.12'));

            $this->deprecateAttribute('needs_charset', new NameDeprecation('twig/twig', '3.12'));
            $this->deprecateAttribute('needs_environment', new NameDeprecation('twig/twig', '3.12'));
            $this->deprecateAttribute('needs_context', new NameDeprecation('twig/twig', '3.12'));
            $this->deprecateAttribute('arguments', new NameDeprecation('twig/twig', '3.12'));
            $this->deprecateAttribute('callable', new NameDeprecation('twig/twig', '3.12'));
            $this->deprecateAttribute('is_variadic', new NameDeprecation('twig/twig', '3.12'));
            $this->deprecateAttribute('dynamic_name', new NameDeprecation('twig/twig', '3.12'));
        }

        public function compile(Compiler $compiler): void
        {
            $name = $this->getNode('filter', false)->getAttribute('value');
            if ($name !== $this->getAttribute('name')) {
                \Shopware\PHPExtension\Twig\Internal\Operations::deprecate('twig/twig', '3.11', 'Changing the value of a "filter" node in a NodeVisitor class is not supported anymore.');
                $this->removeAttribute('twig_callable');
            }
            if ('raw' === $name) {
                \Shopware\PHPExtension\Twig\Internal\Operations::deprecate('twig/twig', '3.11', 'Creating the "raw" filter via "FilterExpression" is deprecated; use "RawFilter" instead.');

                $compiler->subcompile($this->getNode('node'));

                return;
            }

            if (!$this->hasAttribute('twig_callable')) {
                $this->setAttribute('twig_callable', $compiler->getEnvironment()->getFilter($name));
            }

            $this->compileCallable($compiler);
        }

        public function getStringCoercedChildNames(): array
        {
            // a filter may coerce its input and arguments to string (e.g. `upper`, `replace`)
            return ['node', 'arguments'];
        }
    }
}

namespace Shopware\PHPExtension\Twig\Node\Expression {
    use Shopware\PHPExtension\Twig\Attribute\FirstClassTwigCallableReady;
    use Shopware\PHPExtension\Twig\Compiler;
    use Shopware\PHPExtension\Twig\Node\CoercesChildrenToStringInterface;
    use Shopware\PHPExtension\Twig\Node\NameDeprecation;
    use Shopware\PHPExtension\Twig\Node\Node;
    use Shopware\PHPExtension\Twig\TwigFunction;

    class FunctionExpression extends CallExpression implements SupportDefinedTestInterface, CoercesChildrenToStringInterface
    {
        use SupportDefinedTestDeprecationTrait;
        use SupportDefinedTestTrait;

        #[FirstClassTwigCallableReady]
        public function __construct(TwigFunction|string $function, Node $arguments, int $lineno)
        {
            if ($function instanceof TwigFunction) {
                $name = $function->getName();
            } else {
                $name = $function;
                \Shopware\PHPExtension\Twig\Internal\Operations::deprecate('twig/twig', '3.12', 'Not passing an instance of "TwigFunction" when creating a "%s" function of type "%s" is deprecated.', $name, static::class);
            }

            parent::__construct(['arguments' => $arguments], ['name' => $name, 'type' => 'function'], $lineno);

            if ($function instanceof TwigFunction) {
                $this->setAttribute('twig_callable', $function);
            }

            $this->deprecateAttribute('needs_charset', new NameDeprecation('twig/twig', '3.12'));
            $this->deprecateAttribute('needs_environment', new NameDeprecation('twig/twig', '3.12'));
            $this->deprecateAttribute('needs_context', new NameDeprecation('twig/twig', '3.12'));
            $this->deprecateAttribute('arguments', new NameDeprecation('twig/twig', '3.12'));
            $this->deprecateAttribute('callable', new NameDeprecation('twig/twig', '3.12'));
            $this->deprecateAttribute('is_variadic', new NameDeprecation('twig/twig', '3.12'));
            $this->deprecateAttribute('dynamic_name', new NameDeprecation('twig/twig', '3.12'));
        }

        public function enableDefinedTest(): void
        {
            if ('constant' === $this->getAttribute('name')) {
                $this->definedTest = true;
            }
        }

        /**
         * @return void
         */
        public function compile(Compiler $compiler)
        {
            $name = $this->getAttribute('name');
            if ($this->hasAttribute('twig_callable')) {
                $name = $this->getAttribute('twig_callable')->getName();
                if ($name !== $this->getAttribute('name')) {
                    \Shopware\PHPExtension\Twig\Internal\Operations::deprecate('twig/twig', '3.12', 'Changing the value of a "function" node in a NodeVisitor class is not supported anymore.');
                    $this->removeAttribute('twig_callable');
                }
            }

            if (!$this->hasAttribute('twig_callable')) {
                $this->setAttribute('twig_callable', $compiler->getEnvironment()->getFunction($name));
            }

            if ('constant' === $name && $this->isDefinedTestEnabled()) {
                $this->getNode('arguments')->setNode('checkDefined', new ConstantExpression(true, $this->getTemplateLine()));
            }

            $this->compileCallable($compiler);
        }

        public function getStringCoercedChildNames(): array
        {
            // a function may coerce its arguments to string (the host PHP code is opaque to Twig)
            return ['arguments'];
        }
    }
}

namespace Shopware\PHPExtension\Twig\Node\Expression\FunctionNode {
    use Shopware\PHPExtension\Twig\Compiler;
    use Shopware\PHPExtension\Twig\Error\SyntaxError;
    use Shopware\PHPExtension\Twig\Node\Expression\ConstantExpression;
    use Shopware\PHPExtension\Twig\Node\Expression\FunctionExpression;

    class EnumCasesFunction extends FunctionExpression
    {
        public function compile(Compiler $compiler): void
        {
            $arguments = $this->getNode('arguments');
            if ($arguments->hasNode('enum')) {
                $firstArgument = $arguments->getNode('enum');
            } elseif ($arguments->hasNode('0')) {
                $firstArgument = $arguments->getNode('0');
            } else {
                $firstArgument = null;
            }

            if (!$firstArgument instanceof ConstantExpression || 1 !== \count($arguments)) {
                parent::compile($compiler);

                return;
            }

            $value = $firstArgument->getAttribute('value');

            if (!\is_string($value)) {
                throw new SyntaxError('The first argument of the "enum_cases" function must be a string.', $this->getTemplateLine(), $this->getSourceContext());
            }

            if (!enum_exists($value)) {
                throw new SyntaxError(\sprintf('The first argument of the "enum_cases" function must be the name of an enum, "%s" given.', $value), $this->getTemplateLine(), $this->getSourceContext());
            }

            $compiler->raw(\sprintf('%s::cases()', $value));
        }
    }
}

namespace Shopware\PHPExtension\Twig\Node\Expression\FunctionNode {
    use Shopware\PHPExtension\Twig\Compiler;
    use Shopware\PHPExtension\Twig\Error\SyntaxError;
    use Shopware\PHPExtension\Twig\Node\Expression\ConstantExpression;
    use Shopware\PHPExtension\Twig\Node\Expression\FunctionExpression;

    class EnumFunction extends FunctionExpression
    {
        public function compile(Compiler $compiler): void
        {
            $arguments = $this->getNode('arguments');
            if ($arguments->hasNode('enum')) {
                $firstArgument = $arguments->getNode('enum');
            } elseif ($arguments->hasNode('0')) {
                $firstArgument = $arguments->getNode('0');
            } else {
                $firstArgument = null;
            }

            if (!$firstArgument instanceof ConstantExpression || 1 !== \count($arguments)) {
                parent::compile($compiler);

                return;
            }

            $value = $firstArgument->getAttribute('value');

            if (!\is_string($value)) {
                throw new SyntaxError('The first argument of the "enum" function must be a string.', $this->getTemplateLine(), $this->getSourceContext());
            }

            if (!enum_exists($value)) {
                throw new SyntaxError(\sprintf('The first argument of the "enum" function must be the name of an enum, "%s" given.', $value), $this->getTemplateLine(), $this->getSourceContext());
            }

            if (!$cases = $value::cases()) {
                throw new SyntaxError(\sprintf('The first argument of the "enum" function must be a non-empty enum, "%s" given.', $value), $this->getTemplateLine(), $this->getSourceContext());
            }

            $compiler->raw(\sprintf('%s::%s', $value, $cases[0]->name));
        }
    }
}

namespace Shopware\PHPExtension\Twig\Node\Expression\FunctionNode {
    use Shopware\PHPExtension\Twig\Compiler;
    use Shopware\PHPExtension\Twig\Error\SyntaxError;
    use Shopware\PHPExtension\Twig\Node\Expression\ConstantExpression;
    use Shopware\PHPExtension\Twig\Node\Expression\FunctionExpression;
    use Shopware\PHPExtension\Twig\Node\Node;

    final class RenderSandboxedFunction extends FunctionExpression
    {
        public function compile(Compiler $compiler): void
        {
            $arguments = $this->getNode('arguments');
            $outputStrategyName = self::getOutputStrategyName($arguments);
            if (null === $outputStrategyName) {
                throw new SyntaxError('Value for argument "output_strategy" is required for function "render_sandboxed".', $this->getTemplateLine(), $this->getSourceContext());
            }

            $outputStrategy = $arguments->getNode($outputStrategyName);
            if (!$outputStrategy instanceof ConstantExpression) {
                throw new SyntaxError('The "output_strategy" argument of the "render_sandboxed" function must be a non-empty literal string other than "all".', $outputStrategy->getTemplateLine(), $outputStrategy->getSourceContext());
            }

            $strategy = $outputStrategy->getAttribute('value');
            if (!\is_string($strategy) || '' === $strategy || 'all' === $strategy) {
                throw new SyntaxError('The "output_strategy" argument of the "render_sandboxed" function must be a non-empty literal string other than "all".', $outputStrategy->getTemplateLine(), $outputStrategy->getSourceContext());
            }

            $runtimeArguments = clone $arguments;
            $runtimeArguments->removeNode($outputStrategyName);
            $this->setNode('arguments', $runtimeArguments);
            try {
                parent::compile($compiler);
            } finally {
                $this->setNode('arguments', $arguments);
            }
        }

        /**
         * @internal
         *
         * @return string[]
         */
        public static function getSafe(Node $arguments): array
        {
            $name = self::getOutputStrategyName($arguments);
            if (null === $name) {
                return [];
            }

            $outputStrategy = $arguments->getNode($name);
            if (!$outputStrategy instanceof ConstantExpression) {
                return [];
            }

            $outputStrategy = $outputStrategy->getAttribute('value');

            return \is_string($outputStrategy) && '' !== $outputStrategy && 'all' !== $outputStrategy ? [$outputStrategy] : [];
        }

        private static function getOutputStrategyName(Node $arguments): string|int|null
        {
            foreach ($arguments as $name => $argument) {
                if (2 === $name || (\is_string($name) && 'outputstrategy' === strtolower(str_replace('_', '', $name)))) {
                    return $name;
                }
            }

            return null;
        }
    }
}

namespace Shopware\PHPExtension\Twig\Node\Expression {
    use Shopware\PHPExtension\Twig\Compiler;
    use Shopware\PHPExtension\Twig\Extension\SandboxExtension;
    use Shopware\PHPExtension\Twig\Node\CoercesChildrenToStringInterface;
    use Shopware\PHPExtension\Twig\Node\Expression\Variable\ContextVariable;
    use Shopware\PHPExtension\Twig\Template;

    class GetAttrExpression extends AbstractExpression implements SupportDefinedTestInterface, CoercesChildrenToStringInterface
    {
        use SupportDefinedTestDeprecationTrait;
        use SupportDefinedTestTrait;

        /**
         * @param ArrayExpression|NameExpression|null $arguments
         */
        public function __construct(AbstractExpression $node, AbstractExpression $attribute, ?AbstractExpression $arguments, string $type, int $lineno, bool $nullSafe = false)
        {
            $nodes = ['node' => $node, 'attribute' => $attribute];
            if (null !== $arguments) {
                $nodes['arguments'] = $arguments;
            }

            if ($arguments && !$arguments instanceof ArrayExpression && !$arguments instanceof ContextVariable) {
                \Shopware\PHPExtension\Twig\Internal\Operations::deprecate('twig/twig', '3.15', \sprintf('Not passing a "%s" instance as the "arguments" argument of the "%s" constructor is deprecated ("%s" given).', ArrayExpression::class, static::class, $arguments::class));
            }

            parent::__construct($nodes, ['type' => $type, 'ignore_strict_check' => false, 'optimizable' => !$nullSafe, 'null_safe' => $nullSafe, 'is_short_circuited' => false, 'var_name' => null], $lineno);
        }

        public function enableDefinedTest(): void
        {
            $this->definedTest = true;
            $this->changeIgnoreStrictCheck($this);
        }

        public function compile(Compiler $compiler): void
        {
            $env = $compiler->getEnvironment();
            $arrayAccessSandbox = false;
            $nullSafe = $this->getAttribute('null_safe');

            // optimize array calls
            if (
                $this->getAttribute('optimizable')
                && (!$env->isStrictVariables() || $this->getAttribute('ignore_strict_check'))
                && !$this->definedTest
                && Template::ARRAY_CALL === $this->getAttribute('type')
            ) {
                $var = '$'.$compiler->getVarName();
                $compiler
                    ->raw('(('.$var.' = ')
                    ->subcompile($this->getNode('node'))
                    ->raw(') && is_array(')
                    ->raw($var)
                ;

                if (!$env->hasExtension(SandboxExtension::class)) {
                    $compiler
                        ->raw(') || ')
                        ->raw($var)
                        ->raw(' instanceof ArrayAccess ? (')
                        ->raw($var)
                        ->raw('[')
                    ;
                    $this->compileArrayKey($compiler, $var);
                    $compiler->raw('] ?? null) : null)');

                    return;
                }

                $arrayAccessSandbox = true;

                $compiler
                    ->raw(') || ')
                    ->raw($var)
                    ->raw(' instanceof ArrayAccess && in_array(')
                    ->raw($var.'::class')
                    ->raw(', CoreExtension::ARRAY_LIKE_CLASSES, true) ? (')
                    ->raw($var)
                    ->raw('[')
                ;
                $this->compileArrayKey($compiler, $var);
                $compiler->raw('] ?? null) : ');
            }

            if ($this->getAttribute('ignore_strict_check')) {
                $this->getNode('node')->setAttribute('ignore_strict_check', true);
            }

            if (null === $nullSafeNode = $nullSafe ? $this : null) {
                $node = $this->getNode('node');
                while ($node instanceof self) {
                    if ($node->getAttribute('null_safe')) {
                        $nullSafeNode = $node;
                        break;
                    }
                    $node = $node->getNode('node');
                }
            }

            $isShortCircuited = false;
            if (null !== $nullSafeNode && !$nullSafeNode->isShortCircuited()) {
                $compiler
                    ->raw('((null === ('.$nullSafeNode->getVarName($compiler).' = ')
                    ->subcompile($nullSafeNode->getNode('node'))
                    ->raw(')) ? null : ');

                $nullSafeNode->markAsShortCircuited();
                $isShortCircuited = true;
            }

            $compiler->raw('CoreExtension::getAttribute($this->env, $this->source, ');

            if ($nullSafe) {
                $compiler->raw($this->getVarName($compiler));
            } else {
                $compiler->subcompile($this->getNode('node'));
            }

            $compiler
                ->raw(', ')
                ->subcompile($this->getNode('attribute'))
            ;

            if ($this->hasNode('arguments')) {
                $compiler->raw(', ')->subcompile($this->getNode('arguments'));
            } else {
                $compiler->raw(', []');
            }

            $compiler->raw(', ')
                ->repr($this->getAttribute('type'))
                ->raw(', ')->repr($this->definedTest)
                ->raw(', ')->repr($this->getAttribute('ignore_strict_check'))
                ->raw(', ')->repr($env->hasExtension(SandboxExtension::class))
                ->raw(', ')->repr($this->getNode('node')->getTemplateLine())
                ->raw(')')
            ;

            if ($arrayAccessSandbox) {
                $compiler->raw(')');
            }

            if ($isShortCircuited) {
                $compiler->raw(')');
            }
        }

        public function getStringCoercedChildNames(): array
        {
            $names = [];

            // the host PHP method may coerce any argument to string
            if ($this->hasNode('arguments')) {
                $names[] = 'arguments';
            }

            // compileArrayKey() may coerce a Stringable key; expose it so the sandbox checks __toString()
            if (Template::ARRAY_CALL === $this->getAttribute('type')) {
                $names[] = 'attribute';
            }

            return $names;
        }

        /**
         * Normalizes a Stringable array key so optimized access matches getAttribute():
         * arrays and known string-keyed ArrayAccess implementations receive a string,
         * while object-key implementations receive the object unchanged.
         */
        private function compileArrayKey(Compiler $compiler, string $var): void
        {
            $attribute = $this->getNode('attribute');

            if ($attribute instanceof ConstantExpression) {
                $compiler->subcompile($attribute);

                return;
            }

            $key = '$'.$compiler->getVarName();
            $compiler
                ->raw('(('.$key.' = ')
                ->subcompile($attribute)
                ->raw(') instanceof \Stringable && (is_array('.$var.') || '.$var.' instanceof \ArrayObject || '.$var.' instanceof \ArrayIterator) ? (string) '.$key.' : '.$key.')')
            ;
        }

        private function changeIgnoreStrictCheck(self $node): void
        {
            $node->setAttribute('optimizable', false);
            $node->setAttribute('ignore_strict_check', true);

            if ($node->getNode('node') instanceof self) {
                $this->changeIgnoreStrictCheck($node->getNode('node'));
            }
        }

        private function markAsShortCircuited(): void
        {
            $this->setAttribute('is_short_circuited', true);
        }

        private function isShortCircuited(): bool
        {
            return $this->getAttribute('is_short_circuited');
        }

        private function getVarName(Compiler $compiler): string
        {
            if (null === $this->getAttribute('var_name')) {
                $this->setAttribute('var_name', $compiler->getVarName());
            }

            return '$'.$this->getAttribute('var_name');
        }
    }
}

namespace Shopware\PHPExtension\Twig\Node\Expression {
    use Shopware\PHPExtension\Twig\Compiler;
    use Shopware\PHPExtension\Twig\Node\Node;

    final class InlinePrint extends AbstractExpression
    {
        /**
         * @param AbstractExpression $node
         */
        public function __construct(Node $node, int $lineno)
        {
            \Shopware\PHPExtension\Twig\Internal\Operations::deprecate('twig/twig', '3.16', \sprintf('The "%s" class is deprecated with no replacement.', static::class));

            parent::__construct(['node' => $node], [], $lineno);
        }

        public function compile(Compiler $compiler): void
        {
            $compiler
                ->raw('yield ')
                ->subcompile($this->getNode('node'))
            ;
        }
    }
}

namespace Shopware\PHPExtension\Twig\Node\Expression {
    use Shopware\PHPExtension\Twig\Compiler;
    use Shopware\PHPExtension\Twig\Node\Expression\Variable\AssignContextVariable;

    class ListExpression extends AbstractExpression
    {
        /**
         * @param array<AssignContextVariable> $items
         */
        public function __construct(array $items, int $lineno)
        {
            parent::__construct($items, [], $lineno);
        }

        public function compile(Compiler $compiler): void
        {
            foreach ($this as $i => $name) {
                if ($i) {
                    $compiler->raw(', ');
                }

                $compiler
                    ->raw('$__')
                    ->raw($name->getAttribute('name'))
                    ->raw('__')
                ;
            }
        }
    }
}

namespace Shopware\PHPExtension\Twig\Node\Expression {
    use Shopware\PHPExtension\Twig\Compiler;
    use Shopware\PHPExtension\Twig\Node\CoercesChildrenToStringInterface;
    use Shopware\PHPExtension\Twig\Node\Expression\Variable\MacroVariable;

    class MacroReferenceExpression extends AbstractExpression implements SupportDefinedTestInterface, CoercesChildrenToStringInterface
    {
        use SupportDefinedTestDeprecationTrait;
        use SupportDefinedTestTrait;

        private bool $hasCallParentheses = true;

        /**
         * @param string|AbstractExpression $name The bare macro name (a static identifier) or, for a dynamic
         *                                        call, an expression resolving to the macro name
         */
        public function __construct(MacroVariable $template, string|AbstractExpression $name, AbstractExpression $arguments, int $lineno)
        {
            $nodes = ['template' => $template, 'arguments' => $arguments];
            $attributes = ['name' => null];

            if (\is_string($name)) {
                $attributes['name'] = $name;
            } else {
                $nodes['name'] = $name;
            }

            parent::__construct($nodes, $attributes, $lineno);
        }

        /**
         * @internal
         */
        public function setHasCallParentheses(bool $hasCallParentheses): void
        {
            $this->hasCallParentheses = $hasCallParentheses;
        }

        /**
         * @internal
         */
        public function hasCallParentheses(): bool
        {
            return $this->hasCallParentheses;
        }

        public function __clone()
        {
            // The template node must not be deep-cloned because its name is
            // lazily generated during compilation and must stay in sync with
            // the AssignMacroVariable that populates the $macros array.
            $template = $this->nodes['template'];
            parent::__clone();
            $this->nodes['template'] = $template;
        }

        public function compile(Compiler $compiler): void
        {
            $compiler->subcompile($this->getNode('template'));

            if ($this->definedTest) {
                $compiler->raw('->has(');
                $this->compileName($compiler);
                $compiler->raw(', $context)');

                return;
            }

            $compiler->raw('->call(');
            $this->compileName($compiler);
            $compiler
                ->raw(', ')
                ->subcompile($this->getNode('arguments'))
                ->raw(', $context, ')
                ->repr($this->getTemplateLine())
                ->raw(', $this->source)')
            ;
        }

        public function getStringCoercedChildNames(): array
        {
            // Dynamic macro names are string-coerced at runtime.
            return $this->hasNode('name') ? ['name'] : [];
        }

        private function compileName(Compiler $compiler): void
        {
            // A dynamic macro name is resolved at runtime from a context value and
            // string-coerced before the registry lookup.
            if ($this->hasNode('name')) {
                $compiler->raw('(string) ')->subcompile($this->getNode('name'));
            } else {
                $compiler->repr($this->getAttribute('name'));
            }
        }
    }
}

namespace Shopware\PHPExtension\Twig\Node\Expression {
    use Shopware\PHPExtension\Twig\Compiler;
    use Shopware\PHPExtension\Twig\Node\Expression\Variable\ContextVariable;

    class MethodCallExpression extends AbstractExpression implements SupportDefinedTestInterface
    {
        use SupportDefinedTestDeprecationTrait;
        use SupportDefinedTestTrait;

        public function __construct(AbstractExpression $node, string $method, ArrayExpression $arguments, int $lineno)
        {
            \Shopware\PHPExtension\Twig\Internal\Operations::deprecate('twig/twig', '3.15', 'The "%s" class is deprecated, use "%s" instead.', __CLASS__, MacroReferenceExpression::class);

            parent::__construct(['node' => $node, 'arguments' => $arguments], ['method' => $method, 'safe' => false], $lineno);

            if ($node instanceof ContextVariable) {
                $node->setAttribute('always_defined', true);
            }
        }

        public function compile(Compiler $compiler): void
        {
            if ($this->definedTest) {
                $compiler
                    ->raw('$macros[')
                    ->repr($this->getNode('node')->getAttribute('name'))
                    ->raw(']->has(')
                    ->repr(substr($this->getAttribute('method'), \strlen('macro_')))
                    ->raw(', $context)')
                ;

                return;
            }

            $compiler
                ->raw('$macros[')
                ->repr($this->getNode('node')->getAttribute('name'))
                ->raw(']->call(')
                ->repr(substr($this->getAttribute('method'), \strlen('macro_')))
                ->raw(', ')
                ->subcompile($this->getNode('arguments'))
                ->raw(', $context, ')
                ->repr($this->getTemplateLine())
                ->raw(', $this->getSourceContext())');
        }
    }
}

namespace Shopware\PHPExtension\Twig\Node\Expression {
    use Shopware\PHPExtension\Twig\Compiler;
    use Shopware\PHPExtension\Twig\Node\Expression\Variable\ContextVariable;

    class NameExpression extends AbstractExpression implements SupportDefinedTestInterface
    {
        use SupportDefinedTestDeprecationTrait;
        use SupportDefinedTestTrait;

        private $specialVars = [
            '_self' => '$this->getTemplateName()',
            '_context' => '$context',
            '_charset' => '$this->env->getCharset()',
        ];

        public function __construct(string $name, int $lineno)
        {
            if (self::class === static::class) {
                \Shopware\PHPExtension\Twig\Internal\Operations::deprecate('twig/twig', '3.15', 'The "%s" class is deprecated, use "%s" instead.', self::class, ContextVariable::class);
            }

            parent::__construct([], ['name' => $name, 'ignore_strict_check' => false, 'always_defined' => false], $lineno);
        }

        public function compile(Compiler $compiler): void
        {
            $name = $this->getAttribute('name');

            $compiler->addDebugInfo($this);

            if ($this->definedTest) {
                if (isset($this->specialVars[$name]) || $this->getAttribute('always_defined')) {
                    $compiler->repr(true);
                } elseif (\PHP_VERSION_ID >= 70400) {
                    $compiler
                        ->raw('array_key_exists(')
                        ->string($name)
                        ->raw(', $context)')
                    ;
                } else {
                    $compiler
                        ->raw('(isset($context[')
                        ->string($name)
                        ->raw(']) || array_key_exists(')
                        ->string($name)
                        ->raw(', $context))')
                    ;
                }
            } elseif (isset($this->specialVars[$name])) {
                $compiler->raw($this->specialVars[$name]);
            } elseif ($this->getAttribute('always_defined')) {
                $compiler
                    ->raw('$context[')
                    ->string($name)
                    ->raw(']')
                ;
            } else {
                if ($this->getAttribute('ignore_strict_check') || !$compiler->getEnvironment()->isStrictVariables()) {
                    $compiler
                        ->raw('($context[')
                        ->string($name)
                        ->raw('] ?? null)')
                    ;
                } else {
                    $compiler
                        ->raw('(isset($context[')
                        ->string($name)
                        ->raw(']) || array_key_exists(')
                        ->string($name)
                        ->raw(', $context) ? $context[')
                        ->string($name)
                        ->raw('] : (function () { throw new RuntimeError(\'Variable ')
                        ->string($name)
                        ->raw(' does not exist.\', ')
                        ->repr($this->lineno)
                        ->raw(', $this->source); })()')
                        ->raw(')')
                    ;
                }
            }
        }

        /**
         * @deprecated since Twig 3.11 (to be removed in 4.0)
         */
        public function isSpecial()
        {
            \Shopware\PHPExtension\Twig\Internal\Operations::deprecate('twig/twig', '3.11', 'The "%s()" method is deprecated and will be removed in Twig 4.0.', __METHOD__);

            return isset($this->specialVars[$this->getAttribute('name')]);
        }

        /**
         * @deprecated since Twig 3.11 (to be removed in 4.0)
         */
        public function isSimple()
        {
            \Shopware\PHPExtension\Twig\Internal\Operations::deprecate('twig/twig', '3.11', 'The "%s()" method is deprecated and will be removed in Twig 4.0.', __METHOD__);

            return !isset($this->specialVars[$this->getAttribute('name')]) && !$this->definedTest;
        }
    }
}

namespace Shopware\PHPExtension\Twig\Node\Expression {
    use Shopware\PHPExtension\Twig\Compiler;
    use Shopware\PHPExtension\Twig\Node\EmptyNode;
    use Shopware\PHPExtension\Twig\Node\Expression\Binary\AndBinary;
    use Shopware\PHPExtension\Twig\Node\Expression\Binary\NullCoalesceBinary;
    use Shopware\PHPExtension\Twig\Node\Expression\Test\DefinedTest;
    use Shopware\PHPExtension\Twig\Node\Expression\Test\NullTest;
    use Shopware\PHPExtension\Twig\Node\Expression\Unary\NotUnary;
    use Shopware\PHPExtension\Twig\Node\Expression\Variable\ContextVariable;
    use Shopware\PHPExtension\Twig\Node\Node;
    use Shopware\PHPExtension\Twig\TwigTest;

    class NullCoalesceExpression extends ConditionalExpression
    {
        /**
         * @param AbstractExpression $left
         * @param AbstractExpression $right
         */
        public function __construct(Node $left, Node $right, int $lineno)
        {
            \Shopware\PHPExtension\Twig\Internal\Operations::deprecate('twig/twig', '3.17', \sprintf('"%s" is deprecated; use "%s" instead.', __CLASS__, NullCoalesceBinary::class));

            if (!$left instanceof AbstractExpression) {
                \Shopware\PHPExtension\Twig\Internal\Operations::deprecate('twig/twig', '3.15', 'Not passing a "%s" instance to the "left" argument of "%s" is deprecated ("%s" given).', AbstractExpression::class, static::class, $left::class);
            }
            if (!$right instanceof AbstractExpression) {
                \Shopware\PHPExtension\Twig\Internal\Operations::deprecate('twig/twig', '3.15', 'Not passing a "%s" instance to the "right" argument of "%s" is deprecated ("%s" given).', AbstractExpression::class, static::class, $right::class);
            }

            $test = new DefinedTest(clone $left, new TwigTest('defined', null, ['always_allowed_in_sandbox' => true]), new EmptyNode(), $left->getTemplateLine());
            // for "block()", we don't need the null test as the return value is always a string
            if (!$left instanceof BlockReferenceExpression) {
                $test = new AndBinary(
                    $test,
                    new NotUnary(new NullTest($left, new TwigTest('null', null, ['always_allowed_in_sandbox' => true]), new EmptyNode(), $left->getTemplateLine()), $left->getTemplateLine()),
                    $left->getTemplateLine()
                );
            }

            parent::__construct($test, $left, $right, $lineno);
        }

        public function compile(Compiler $compiler): void
        {
            /*
             * This optimizes only one case. PHP 7 also supports more complex expressions
             * that can return null. So, for instance, if log is defined, log("foo") ?? "..." works,
             * but log($a["foo"]) ?? "..." does not if $a["foo"] is not defined. More advanced
             * cases might be implemented as an optimizer node visitor, but has not been done
             * as benefits are probably not worth the added complexity.
             */
            if ($this->getNode('expr2') instanceof ContextVariable) {
                $this->getNode('expr2')->setAttribute('always_defined', true);
                $compiler
                    ->raw('((')
                    ->subcompile($this->getNode('expr2'))
                    ->raw(') ?? (')
                    ->subcompile($this->getNode('expr3'))
                    ->raw('))')
                ;
            } else {
                parent::compile($compiler);
            }
        }
    }
}

namespace Shopware\PHPExtension\Twig\Node\Expression {
    interface OperatorEscapeInterface
    {
        /**
         * @return string[]
         */
        public function getOperandNamesToEscape(): array;
    }
}

namespace Shopware\PHPExtension\Twig\Node\Expression {
    use Shopware\PHPExtension\Twig\Compiler;

    class ParentExpression extends AbstractExpression
    {
        public function __construct(string $name, int $lineno)
        {
            parent::__construct([], ['output' => false, 'name' => $name], $lineno);
        }

        public function compile(Compiler $compiler): void
        {
            if ($this->getAttribute('output')) {
                $compiler
                    ->addDebugInfo($this)
                    ->write('yield from $this->yieldParentBlock(')
                    ->string($this->getAttribute('name'))
                    ->raw(", \$context, \$blocks);\n")
                ;
            } else {
                $compiler
                    ->raw('$this->renderParentBlock(')
                    ->string($this->getAttribute('name'))
                    ->raw(', $context, $blocks)')
                ;
            }
        }
    }
}

namespace Shopware\PHPExtension\Twig\Node\Expression {
    interface ReturnArrayInterface extends ReturnPrimitiveTypeInterface
    {
    }
}

namespace Shopware\PHPExtension\Twig\Node\Expression {
    interface ReturnBoolInterface extends ReturnPrimitiveTypeInterface
    {
    }
}

namespace Shopware\PHPExtension\Twig\Node\Expression {
    interface ReturnNumberInterface extends ReturnPrimitiveTypeInterface
    {
    }
}

namespace Shopware\PHPExtension\Twig\Node\Expression {
    interface ReturnPrimitiveTypeInterface
    {
    }
}

namespace Shopware\PHPExtension\Twig\Node\Expression {
    interface ReturnStringInterface extends ReturnPrimitiveTypeInterface
    {
    }
}

namespace Shopware\PHPExtension\Twig\Node\Expression {
    trait SupportDefinedTestDeprecationTrait
    {
        public function getAttribute($name, $default = null)
        {
            if ('is_defined_test' === $name) {
                \Shopware\PHPExtension\Twig\Internal\Operations::deprecate('twig/twig', '3.21', 'The "is_defined_test" attribute is deprecated, call "isDefinedTestEnabled()" instead.');

                return $this->isDefinedTestEnabled();
            }

            return parent::getAttribute($name, $default);
        }

        public function setAttribute(string $name, $value): void
        {
            if ('is_defined_test' === $name) {
                \Shopware\PHPExtension\Twig\Internal\Operations::deprecate('twig/twig', '3.21', 'The "is_defined_test" attribute is deprecated, call "enableDefinedTest()" instead.');

                $this->definedTest = (bool) $value;
            } else {
                parent::setAttribute($name, $value);
            }
        }
    }
}

namespace Shopware\PHPExtension\Twig\Node\Expression {
    interface SupportDefinedTestInterface
    {
        public function enableDefinedTest(): void;

        public function isDefinedTestEnabled(): bool;
    }
}

namespace Shopware\PHPExtension\Twig\Node\Expression {
    trait SupportDefinedTestTrait
    {
        private bool $definedTest = false;

        public function enableDefinedTest(): void
        {
            $this->definedTest = true;
        }

        public function isDefinedTestEnabled(): bool
        {
            return $this->definedTest;
        }
    }
}

namespace Shopware\PHPExtension\Twig\Node\Expression {
    use Shopware\PHPExtension\Twig\Compiler;
    use Shopware\PHPExtension\Twig\Error\SyntaxError;

    class TempNameExpression extends AbstractExpression
    {
        // 4.0: re-evaluate "varargs" here once the implicit macro varargs bucket is removed
        // (see MacroNode::VARARGS_NAME); the other names map to compiled variables ($context,
        // $macros, $blocks, $this) and must stay.
        public const RESERVED_NAMES = ['varargs', 'context', 'macros', 'blocks', 'this'];

        // Prefix applied to reserved names so their compiled PHP variables cannot clash
        // with the internal ones ($varargs, $context, $macros, $blocks, $this)
        public const RESERVED_NAME_PREFIX = "\u{035C}";

        public function __construct(string|int|null $name, int $lineno)
        {
            // All names supported by ExpressionParser::parsePrimaryExpression() should be excluded
            if ($name && \in_array(strtolower($name), ['true', 'false', 'none', 'null'], true)) {
                throw new SyntaxError(\sprintf('You cannot assign a value to "%s".', $name), $lineno);
            }

            if (self::class === static::class) {
                \Shopware\PHPExtension\Twig\Internal\Operations::deprecate('twig/twig', '3.15', 'The "%s" class is deprecated.', self::class);
            }

            if (null !== $name && (\is_int($name) || ctype_digit($name))) {
                $name = (int) $name;
            } elseif (\in_array($name, self::RESERVED_NAMES, true)) {
                $name = self::RESERVED_NAME_PREFIX.$name;
            }

            parent::__construct([], ['name' => $name], $lineno);
        }

        public function compile(Compiler $compiler): void
        {
            if (null === $this->getAttribute('name')) {
                $this->setAttribute('name', $compiler->getVarName());
            }

            $compiler->raw('$'.$this->getAttribute('name'));
        }
    }
}

namespace Shopware\PHPExtension\Twig\Node\Expression\Ternary {
    use Shopware\PHPExtension\Twig\Compiler;
    use Shopware\PHPExtension\Twig\Node\Expression\AbstractExpression;
    use Shopware\PHPExtension\Twig\Node\Expression\OperatorEscapeInterface;
    use Shopware\PHPExtension\Twig\Node\Expression\Test\TrueTest;

    final class ConditionalTernary extends AbstractExpression implements OperatorEscapeInterface
    {
        public function __construct(AbstractExpression $test, AbstractExpression $left, AbstractExpression $right, int $lineno)
        {
            parent::__construct(['test' => TrueTest::wrap($test), 'left' => $left, 'right' => $right], [], $lineno);
        }

        public function compile(Compiler $compiler): void
        {
            $compiler
                ->raw('((')
                ->subcompile($this->getNode('test'))
                ->raw(') ? (')
                ->subcompile($this->getNode('left'))
                ->raw(') : (')
                ->subcompile($this->getNode('right'))
                ->raw('))')
            ;
        }

        public function getOperandNamesToEscape(): array
        {
            return ['left', 'right'];
        }
    }
}

namespace Shopware\PHPExtension\Twig\Node\Expression\Test {
    use Shopware\PHPExtension\Twig\Compiler;
    use Shopware\PHPExtension\Twig\Node\Expression\TestExpression;

    class ConstantTest extends TestExpression
    {
        public function compile(Compiler $compiler): void
        {
            $compiler
                ->raw('(')
                ->subcompile($this->getNode('node'))
                ->raw(' === constant(')
            ;

            if ($this->getNode('arguments')->hasNode('1')) {
                $compiler
                    ->raw('get_class(')
                    ->subcompile($this->getNode('arguments')->getNode('1'))
                    ->raw(')."::".')
                ;
            }

            $compiler
                ->subcompile($this->getNode('arguments')->getNode('0'))
                ->raw('))')
            ;
        }

        public function getStringCoercedChildNames(): array
        {
            return ['arguments'];
        }
    }
}

namespace Shopware\PHPExtension\Twig\Node\Expression\Test {
    use Shopware\PHPExtension\Twig\Attribute\FirstClassTwigCallableReady;
    use Shopware\PHPExtension\Twig\Compiler;
    use Shopware\PHPExtension\Twig\Error\SyntaxError;
    use Shopware\PHPExtension\Twig\Node\Expression\AbstractExpression;
    use Shopware\PHPExtension\Twig\Node\Expression\SupportDefinedTestInterface;
    use Shopware\PHPExtension\Twig\Node\Expression\TestExpression;
    use Shopware\PHPExtension\Twig\Node\Node;
    use Shopware\PHPExtension\Twig\TwigTest;

    class DefinedTest extends TestExpression
    {
        /**
         * @param AbstractExpression $node
         */
        #[FirstClassTwigCallableReady]
        public function __construct(Node $node, TwigTest|string $name, ?Node $arguments, int $lineno)
        {
            if (!$node instanceof AbstractExpression) {
                \Shopware\PHPExtension\Twig\Internal\Operations::deprecate('twig/twig', '3.15', 'Not passing a "%s" instance to the "node" argument of "%s" is deprecated ("%s" given).', AbstractExpression::class, static::class, $node::class);
            }

            if (!$node instanceof SupportDefinedTestInterface) {
                throw new SyntaxError('The "defined" test only works with simple variables.', $lineno);
            }

            $node->enableDefinedTest();

            if (\is_string($name) && 'defined' !== $name) {
                \Shopware\PHPExtension\Twig\Internal\Operations::deprecate('twig/twig', '3.12', 'Creating a "DefinedTest" instance with a test name that is not "defined" is deprecated.');
            }

            parent::__construct($node, $name, $arguments, $lineno);
        }

        public function compile(Compiler $compiler): void
        {
            $compiler->subcompile($this->getNode('node'));
        }

        public function getStringCoercedChildNames(): array
        {
            // the `defined` test does not coerce its node to string (it only inspects existence)
            return [];
        }
    }
}

namespace Shopware\PHPExtension\Twig\Node\Expression\Test {
    use Shopware\PHPExtension\Twig\Compiler;
    use Shopware\PHPExtension\Twig\Node\Expression\TestExpression;

    class DivisiblebyTest extends TestExpression
    {
        public function compile(Compiler $compiler): void
        {
            $compiler
                ->raw('(0 == ')
                ->subcompile($this->getNode('node'))
                ->raw(' % ')
                ->subcompile($this->getNode('arguments')->getNode('0'))
                ->raw(')')
            ;
        }

        public function getStringCoercedChildNames(): array
        {
            // PHP `%` rejects Stringable with a TypeError, no coercion
            return [];
        }
    }
}

namespace Shopware\PHPExtension\Twig\Node\Expression\Test {
    use Shopware\PHPExtension\Twig\Compiler;
    use Shopware\PHPExtension\Twig\Node\Expression\TestExpression;

    class EvenTest extends TestExpression
    {
        public function compile(Compiler $compiler): void
        {
            $compiler
                ->raw('(')
                ->subcompile($this->getNode('node'))
                ->raw(' % 2 == 0')
                ->raw(')')
            ;
        }

        public function getStringCoercedChildNames(): array
        {
            // PHP `%` rejects Stringable with a TypeError, no coercion
            return [];
        }
    }
}

namespace Shopware\PHPExtension\Twig\Node\Expression\Test {
    use Shopware\PHPExtension\Twig\Node\Expression\TestExpression;

    final class NonStringCoercingInputTest extends TestExpression
    {
        public function getStringCoercedChildNames(): array
        {
            return $this->hasNode('arguments') ? ['arguments'] : [];
        }
    }
}

namespace Shopware\PHPExtension\Twig\Node\Expression\Test {
    use Shopware\PHPExtension\Twig\Compiler;
    use Shopware\PHPExtension\Twig\Node\Expression\TestExpression;

    class NullTest extends TestExpression
    {
        public function compile(Compiler $compiler): void
        {
            $compiler
                ->raw('(null === ')
                ->subcompile($this->getNode('node'))
                ->raw(')')
            ;
        }

        public function getStringCoercedChildNames(): array
        {
            // `=== null` is strict, no coercion
            return [];
        }
    }
}

namespace Shopware\PHPExtension\Twig\Node\Expression\Test {
    use Shopware\PHPExtension\Twig\Compiler;
    use Shopware\PHPExtension\Twig\Node\Expression\TestExpression;

    class OddTest extends TestExpression
    {
        public function compile(Compiler $compiler): void
        {
            $compiler
                ->raw('(')
                ->subcompile($this->getNode('node'))
                ->raw(' % 2 != 0')
                ->raw(')')
            ;
        }

        public function getStringCoercedChildNames(): array
        {
            // PHP `%` rejects Stringable with a TypeError, no coercion
            return [];
        }
    }
}

namespace Shopware\PHPExtension\Twig\Node\Expression\Test {
    use Shopware\PHPExtension\Twig\Compiler;
    use Shopware\PHPExtension\Twig\Node\Expression\TestExpression;

    final class SameAsFalseTest extends TestExpression
    {
        public function compile(Compiler $compiler): void
        {
            $compiler
                ->raw('(false === ')
                ->subcompile($this->getNode('node'))
                ->raw(')')
            ;
        }

        public function getStringCoercedChildNames(): array
        {
            // `=== false` is strict, no coercion
            return [];
        }
    }
}

namespace Shopware\PHPExtension\Twig\Node\Expression\Test {
    use Shopware\PHPExtension\Twig\Compiler;
    use Shopware\PHPExtension\Twig\Node\Expression\TestExpression;

    final class SameAsTrueTest extends TestExpression
    {
        public function compile(Compiler $compiler): void
        {
            $compiler
                ->raw('(true === ')
                ->subcompile($this->getNode('node'))
                ->raw(')')
            ;
        }

        public function getStringCoercedChildNames(): array
        {
            // `=== true` is strict, no coercion
            return [];
        }
    }
}

namespace Shopware\PHPExtension\Twig\Node\Expression\Test {
    use Shopware\PHPExtension\Twig\Compiler;
    use Shopware\PHPExtension\Twig\Node\Expression\TestExpression;

    class SameasTest extends TestExpression
    {
        public function compile(Compiler $compiler): void
        {
            $compiler
                ->raw('(')
                ->subcompile($this->getNode('node'))
                ->raw(' === ')
                ->subcompile($this->getNode('arguments')->getNode('0'))
                ->raw(')')
            ;
        }

        public function getStringCoercedChildNames(): array
        {
            // `===` is strict, no coercion
            return [];
        }
    }
}

namespace Shopware\PHPExtension\Twig\Node\Expression\Test {
    use Shopware\PHPExtension\Twig\Compiler;
    use Shopware\PHPExtension\Twig\Node\Expression\ReturnPrimitiveTypeInterface;
    use Shopware\PHPExtension\Twig\Node\Expression\TestExpression;
    use Shopware\PHPExtension\Twig\Node\Node;
    use Shopware\PHPExtension\Twig\TwigTest;

    class TrueTest extends TestExpression
    {
        public static function wrap(Node $node): Node
        {
            if ($node instanceof ReturnPrimitiveTypeInterface) {
                return $node;
            }

            return new self($node, new TwigTest('true', null, ['always_allowed_in_sandbox' => true]), null, $node->getTemplateLine());
        }

        public function compile(Compiler $compiler): void
        {
            $compiler
                ->raw('(($tmp = ')
                ->subcompile($this->getNode('node'))
                ->raw(') && $tmp instanceof Markup ? (string) $tmp : $tmp)')
            ;
        }

        public function getStringCoercedChildNames(): array
        {
            // the `(string)` cast only fires for Markup instances, whose __toString is always allowed
            return [];
        }
    }
}

namespace Shopware\PHPExtension\Twig\Node\Expression {
    use Shopware\PHPExtension\Twig\Attribute\FirstClassTwigCallableReady;
    use Shopware\PHPExtension\Twig\Compiler;
    use Shopware\PHPExtension\Twig\Node\CoercesChildrenToStringInterface;
    use Shopware\PHPExtension\Twig\Node\NameDeprecation;
    use Shopware\PHPExtension\Twig\Node\Node;
    use Shopware\PHPExtension\Twig\TwigTest;

    class TestExpression extends CallExpression implements ReturnBoolInterface, CoercesChildrenToStringInterface
    {
        #[FirstClassTwigCallableReady]
        /**
         * @param AbstractExpression $node
         */
        public function __construct(Node $node, string|TwigTest $test, ?Node $arguments, int $lineno)
        {
            if (!$node instanceof AbstractExpression) {
                \Shopware\PHPExtension\Twig\Internal\Operations::deprecate('twig/twig', '3.15', 'Not passing a "%s" instance to the "node" argument of "%s" is deprecated ("%s" given).', AbstractExpression::class, static::class, $node::class);
            }

            $nodes = ['node' => $node];
            if (null !== $arguments) {
                $nodes['arguments'] = $arguments;
            }

            if ($test instanceof TwigTest) {
                $name = $test->getName();
            } else {
                $name = $test;
                \Shopware\PHPExtension\Twig\Internal\Operations::deprecate('twig/twig', '3.12', 'Not passing an instance of "TwigTest" when creating a "%s" test of type "%s" is deprecated.', $name, static::class);
            }

            parent::__construct($nodes, ['name' => $name, 'type' => 'test'], $lineno);

            if ($test instanceof TwigTest) {
                $this->setAttribute('twig_callable', $test);
            }

            $this->deprecateAttribute('arguments', new NameDeprecation('twig/twig', '3.12'));
            $this->deprecateAttribute('callable', new NameDeprecation('twig/twig', '3.12'));
            $this->deprecateAttribute('is_variadic', new NameDeprecation('twig/twig', '3.12'));
            $this->deprecateAttribute('dynamic_name', new NameDeprecation('twig/twig', '3.12'));
        }

        public function compile(Compiler $compiler): void
        {
            $name = $this->getAttribute('name');
            if ($this->hasAttribute('twig_callable')) {
                $name = $this->getAttribute('twig_callable')->getName();
                if ($name !== $this->getAttribute('name')) {
                    \Shopware\PHPExtension\Twig\Internal\Operations::deprecate('twig/twig', '3.12', 'Changing the value of a "test" node in a NodeVisitor class is not supported anymore.');
                    $this->removeAttribute('twig_callable');
                }
            }

            if (!$this->hasAttribute('twig_callable')) {
                $this->setAttribute('twig_callable', $compiler->getEnvironment()->getTest($this->getAttribute('name')));
            }

            $this->compileCallable($compiler);
        }

        public function getStringCoercedChildNames(): array
        {
            // Custom node classes must declare their own coercion behavior.
            $names = self::class === $this::class ? ['node'] : [];

            // a test may coerce its arguments to string (the host PHP code is opaque to Twig)
            if ($this->hasNode('arguments')) {
                $names[] = 'arguments';
            }

            return $names;
        }
    }
}

namespace Shopware\PHPExtension\Twig\Node\Expression\Unary {
    use Shopware\PHPExtension\Twig\Compiler;
    use Shopware\PHPExtension\Twig\Node\Expression\AbstractExpression;
    use Shopware\PHPExtension\Twig\Node\Node;

    abstract class AbstractUnary extends AbstractExpression implements UnaryInterface
    {
        /**
         * @param AbstractExpression $node
         */
        public function __construct(Node $node, int $lineno)
        {
            if (!$node instanceof AbstractExpression) {
                \Shopware\PHPExtension\Twig\Internal\Operations::deprecate('twig/twig', '3.15', 'Not passing a "%s" instance argument to "%s" is deprecated ("%s" given).', AbstractExpression::class, static::class, $node::class);
            }

            parent::__construct(['node' => $node], ['with_parentheses' => false], $lineno);
        }

        public function compile(Compiler $compiler): void
        {
            if ($this->hasExplicitParentheses()) {
                $compiler->raw('(');
            } else {
                $compiler->raw(' ');
            }
            $this->operator($compiler);
            $compiler->subcompile($this->getNode('node'));
            if ($this->hasExplicitParentheses()) {
                $compiler->raw(')');
            }
        }

        abstract public function operator(Compiler $compiler): Compiler;
    }
}

namespace Shopware\PHPExtension\Twig\Node\Expression\Unary {
    use Shopware\PHPExtension\Twig\Compiler;

    class NegUnary extends AbstractUnary
    {
        public function operator(Compiler $compiler): Compiler
        {
            return $compiler->raw('-');
        }
    }
}

namespace Shopware\PHPExtension\Twig\Node\Expression\Unary {
    use Shopware\PHPExtension\Twig\Compiler;
    use Shopware\PHPExtension\Twig\Node\Expression\ReturnBoolInterface;
    use Shopware\PHPExtension\Twig\Node\Expression\Test\TrueTest;
    use Shopware\PHPExtension\Twig\Node\Node;

    class NotUnary extends AbstractUnary implements ReturnBoolInterface
    {
        public function __construct(Node $node, int $lineno)
        {
            parent::__construct(TrueTest::wrap($node), $lineno);
        }

        public function operator(Compiler $compiler): Compiler
        {
            return $compiler->raw('!');
        }
    }
}

namespace Shopware\PHPExtension\Twig\Node\Expression\Unary {
    use Shopware\PHPExtension\Twig\Compiler;

    class PosUnary extends AbstractUnary
    {
        public function operator(Compiler $compiler): Compiler
        {
            return $compiler->raw('+');
        }
    }
}

namespace Shopware\PHPExtension\Twig\Node\Expression\Unary {
    use Shopware\PHPExtension\Twig\Compiler;

    final class SpreadUnary extends AbstractUnary
    {
        public function operator(Compiler $compiler): Compiler
        {
            return $compiler->raw('...');
        }
    }
}

namespace Shopware\PHPExtension\Twig\Node\Expression\Unary {
    use Shopware\PHPExtension\Twig\Compiler;

    final class StringCastUnary extends AbstractUnary
    {
        public function operator(Compiler $compiler): Compiler
        {
            return $compiler->raw('(string)');
        }
    }
}

namespace Shopware\PHPExtension\Twig\Node\Expression\Unary {
    use Shopware\PHPExtension\Twig\Node\Expression\AbstractExpression;

    interface UnaryInterface
    {
        public function __construct(AbstractExpression $node, int $lineno);
    }
}

namespace Shopware\PHPExtension\Twig\Node\Expression\Variable {
    use Shopware\PHPExtension\Twig\Node\Expression\AssignNameExpression;

    final class AssignContextVariable extends AssignNameExpression
    {
    }
}

namespace Shopware\PHPExtension\Twig\Node\Expression\Variable {
    use Shopware\PHPExtension\Twig\Compiler;
    use Shopware\PHPExtension\Twig\Node\Expression\AbstractExpression;

    class AssignMacroVariable extends AbstractExpression
    {
        public function __construct(MacroVariable $var, bool $global = true)
        {
            parent::__construct(['var' => $var], ['global' => $global], $var->getTemplateLine());
        }

        public function compile(Compiler $compiler): void
        {
            /** @var MacroVariable $var */
            $var = $this->nodes['var'];

            $compiler
                ->addDebugInfo($this)
                ->write('$macros[')
                ->string($var->getName($compiler))
                ->raw('] = ')
            ;

            if ($this->getAttribute('global')) {
                $compiler
                    ->raw('$this->macros[')
                    ->string($var->getName($compiler))
                    ->raw('] = ')
                ;
            }
        }
    }
}

namespace Shopware\PHPExtension\Twig\Node\Expression\Variable {
    final class AssignTemplateVariable extends AssignMacroVariable
    {
        public function __construct(TemplateVariable $var, bool $global = true)
        {
            \Shopware\PHPExtension\Twig\Internal\Operations::deprecate('twig/twig', '3.29', 'The "%s" class is deprecated, use "%s" instead.', self::class, AssignMacroVariable::class);

            parent::__construct($var, $global);
        }
    }
}

namespace Shopware\PHPExtension\Twig\Node\Expression\Variable {
    use Shopware\PHPExtension\Twig\Node\Expression\NameExpression;

    class ContextVariable extends NameExpression
    {
    }
}

namespace Shopware\PHPExtension\Twig\Node\Expression\Variable {
    use Shopware\PHPExtension\Twig\Node\Expression\TempNameExpression;

    final class LocalVariable extends TempNameExpression
    {
    }
}

namespace Shopware\PHPExtension\Twig\Node\Expression\Variable {
    use Shopware\PHPExtension\Twig\Compiler;
    use Shopware\PHPExtension\Twig\Node\Expression\TempNameExpression;

    class MacroVariable extends TempNameExpression
    {
        public function getName(Compiler $compiler): string
        {
            if (null === $this->getAttribute('name')) {
                $this->setAttribute('name', $compiler->getVarName());
            }

            return $this->getAttribute('name');
        }

        public function compile(Compiler $compiler): void
        {
            $name = $this->getName($compiler);

            if ('_self' === $name) {
                $compiler->raw('$this->getMacroNamespace()');
            } else {
                $compiler
                    ->raw('($macros[')
                    ->string($name)
                    ->raw('] ?? $this->throwUninitializedMacroNamespace(')
                    ->repr($this->getTemplateLine())
                    ->raw('))')
                ;
            }
        }
    }
}

namespace Shopware\PHPExtension\Twig\Node\Expression\Variable {
    class TemplateVariable extends MacroVariable
    {
        public function __construct(string|int|null $name, int $lineno)
        {
            if (self::class === static::class) {
                \Shopware\PHPExtension\Twig\Internal\Operations::deprecate('twig/twig', '3.29', 'The "%s" class is deprecated, use "%s" instead.', self::class, MacroVariable::class);
            }

            parent::__construct($name, $lineno);
        }
    }
}

namespace Shopware\PHPExtension\Twig\Node\Expression {
    use Shopware\PHPExtension\Twig\Compiler;

    class VariadicExpression extends ArrayExpression
    {
        public function compile(Compiler $compiler): void
        {
            $compiler->raw('...');

            parent::compile($compiler);
        }
    }
}

namespace Shopware\PHPExtension\Twig\Node {
    use Shopware\PHPExtension\Twig\Attribute\YieldReady;
    use Shopware\PHPExtension\Twig\Compiler;

    #[YieldReady]
    class FlushNode extends Node
    {
        public function __construct(int $lineno)
        {
            parent::__construct([], [], $lineno);
        }

        public function compile(Compiler $compiler): void
        {
            $compiler->addDebugInfo($this);

            if ($compiler->getEnvironment()->useYield()) {
                $compiler->write("yield '';\n");
            }

            $compiler->write("flush();\n");
        }
    }
}

namespace Shopware\PHPExtension\Twig\Node {
    use Shopware\PHPExtension\Twig\Attribute\YieldReady;
    use Shopware\PHPExtension\Twig\Compiler;

    #[YieldReady]
    class ForElseNode extends Node
    {
        public function __construct(Node $body, int $lineno)
        {
            parent::__construct(['body' => $body], [], $lineno);
        }

        public function compile(Compiler $compiler): void
        {
            $compiler
                ->addDebugInfo($this)
                ->write("if (!\$context['_iterated']) {\n")
                ->indent()
                ->subcompile($this->getNode('body'))
                ->outdent()
                ->write("}\n")
            ;
        }
    }
}

namespace Shopware\PHPExtension\Twig\Node {
    use Shopware\PHPExtension\Twig\Attribute\YieldReady;
    use Shopware\PHPExtension\Twig\Compiler;

    #[YieldReady]
    class ForLoopNode extends Node
    {
        public function __construct(int $lineno)
        {
            parent::__construct([], ['with_loop' => false, 'ifexpr' => false, 'else' => false], $lineno);
        }

        public function compile(Compiler $compiler): void
        {
            if ($this->getAttribute('else')) {
                $compiler->write("\$context['_iterated'] = true;\n");
            }

            if ($this->getAttribute('with_loop')) {
                $compiler
                    ->write("++\$context['loop']['index0'];\n")
                    ->write("++\$context['loop']['index'];\n")
                    ->write("\$context['loop']['first'] = false;\n")
                    ->write("if (isset(\$context['loop']['revindex0'], \$context['loop']['revindex'])) {\n")
                    ->indent()
                    ->write("--\$context['loop']['revindex0'];\n")
                    ->write("--\$context['loop']['revindex'];\n")
                    ->write("\$context['loop']['last'] = 0 === \$context['loop']['revindex0'];\n")
                    ->outdent()
                    ->write("}\n")
                ;
            }
        }
    }
}

namespace Shopware\PHPExtension\Twig\Node {
    use Shopware\PHPExtension\Twig\Attribute\YieldReady;
    use Shopware\PHPExtension\Twig\Compiler;
    use Shopware\PHPExtension\Twig\Node\Expression\AbstractExpression;
    use Shopware\PHPExtension\Twig\Node\Expression\Variable\AssignContextVariable;

    #[YieldReady]
    class ForNode extends Node
    {
        private $loop;

        public function __construct(AssignContextVariable $keyTarget, AssignContextVariable $valueTarget, AbstractExpression $seq, ?Node $ifexpr, Node $body, ?Node $else, int $lineno)
        {
            $body = new Nodes([$body, $this->loop = new ForLoopNode($lineno)]);

            if (null !== $ifexpr) {
                \Shopware\PHPExtension\Twig\Internal\Operations::deprecate('twig/twig', '3.19', \sprintf('Passing not-null to the "ifexpr" argument of the "%s" constructor is deprecated.', static::class));
            }

            if (null !== $else && !$else instanceof ForElseNode) {
                \Shopware\PHPExtension\Twig\Internal\Operations::deprecate('twig/twig', '3.19', \sprintf('Not passing an instance of "%s" to the "else" argument of the "%s" constructor is deprecated.', ForElseNode::class, static::class));

                $else = new ForElseNode($else, $else->getTemplateLine());
            }

            $nodes = ['key_target' => $keyTarget, 'value_target' => $valueTarget, 'seq' => $seq, 'body' => $body];
            if (null !== $else) {
                $nodes['else'] = $else;
            }

            parent::__construct($nodes, ['with_loop' => true], $lineno);
        }

        public function compile(Compiler $compiler): void
        {
            $compiler
                ->addDebugInfo($this)
                ->write("\$context['_parent'] = \$context;\n")
                ->write("\$context['_seq'] = CoreExtension::ensureTraversable(")
                ->subcompile($this->getNode('seq'))
                ->raw(");\n")
            ;

            if ($this->hasNode('else')) {
                $compiler->write("\$context['_iterated'] = false;\n");
            }

            if ($this->getAttribute('with_loop')) {
                $compiler
                    ->write("\$context['loop'] = [\n")
                    ->write("  'parent' => \$context['_parent'],\n")
                    ->write("  'index0' => 0,\n")
                    ->write("  'index'  => 1,\n")
                    ->write("  'first'  => true,\n")
                    ->write("];\n")
                    ->write("if (is_array(\$context['_seq']) || (is_object(\$context['_seq']) && \$context['_seq'] instanceof \Countable)) {\n")
                    ->indent()
                    ->write("\$length = count(\$context['_seq']);\n")
                    ->write("\$context['loop']['revindex0'] = \$length - 1;\n")
                    ->write("\$context['loop']['revindex'] = \$length;\n")
                    ->write("\$context['loop']['length'] = \$length;\n")
                    ->write("\$context['loop']['last'] = 1 === \$length;\n")
                    ->outdent()
                    ->write("}\n")
                ;
            }

            $this->loop->setAttribute('else', $this->hasNode('else'));
            $this->loop->setAttribute('with_loop', $this->getAttribute('with_loop'));

            $compiler
                ->write("foreach (\$context['_seq'] as ")
                ->subcompile($this->getNode('key_target'))
                ->raw(' => ')
                ->subcompile($this->getNode('value_target'))
                ->raw(") {\n")
                ->indent()
                ->subcompile($this->getNode('body'))
                ->outdent()
                ->write("}\n")
            ;

            if ($this->hasNode('else')) {
                $compiler->subcompile($this->getNode('else'));
            }

            $compiler->write("\$_parent = \$context['_parent'];\n");

            // remove some "private" loop variables (needed for nested loops)
            $compiler->write('unset($context[\'_seq\'], $context[\''.$this->getNode('key_target')->getAttribute('name').'\'], $context[\''.$this->getNode('value_target')->getAttribute('name').'\'], $context[\'_parent\']');
            if ($this->hasNode('else')) {
                $compiler->raw(', $context[\'_iterated\']');
            }
            if ($this->getAttribute('with_loop')) {
                $compiler->raw(', $context[\'loop\']');
            }
            $compiler->raw(");\n");

            // keep the values set in the inner context for variables defined in the outer context
            $compiler
                ->write("\$context = array_intersect_key(\$context, \$_parent);\n")
                ->write("\$context += \$_parent;\n")
            ;
        }
    }
}

namespace Shopware\PHPExtension\Twig\Node {
    use Shopware\PHPExtension\Twig\Attribute\YieldReady;
    use Shopware\PHPExtension\Twig\Compiler;
    use Shopware\PHPExtension\Twig\Node\Expression\Test\TrueTest;

    #[YieldReady]
    class IfNode extends Node
    {
        public function __construct(Node $tests, ?Node $else, int $lineno)
        {
            for ($i = 0, $count = \count($tests); $i < $count; $i += 2) {
                $tests->setNode($i, TrueTest::wrap($tests->getNode((string) $i)));
            }
            $nodes = ['tests' => $tests];
            if (null !== $else) {
                $nodes['else'] = $else;
            }

            parent::__construct($nodes, [], $lineno);
        }

        public function compile(Compiler $compiler): void
        {
            $compiler->addDebugInfo($this);
            for ($i = 0, $count = \count($this->getNode('tests')); $i < $count; $i += 2) {
                if ($i > 0) {
                    $compiler
                        ->outdent()
                        ->write('} elseif (')
                    ;
                } else {
                    $compiler
                        ->write('if (')
                    ;
                }

                $compiler
                    ->subcompile($this->getNode('tests')->getNode((string) $i))
                    ->raw(") {\n")
                    ->indent()
                ;
                // The node might not exists if the content is empty
                if ($this->getNode('tests')->hasNode((string) ($i + 1))) {
                    $compiler->subcompile($this->getNode('tests')->getNode((string) ($i + 1)));
                }
            }

            if ($this->hasNode('else')) {
                $compiler
                    ->outdent()
                    ->write("} else {\n")
                    ->indent()
                    ->subcompile($this->getNode('else'))
                ;
            }

            $compiler
                ->outdent()
                ->write("}\n");
        }
    }
}

namespace Shopware\PHPExtension\Twig\Node {
    use Shopware\PHPExtension\Twig\Attribute\YieldReady;
    use Shopware\PHPExtension\Twig\Compiler;
    use Shopware\PHPExtension\Twig\Node\Expression\AbstractExpression;
    use Shopware\PHPExtension\Twig\Node\Expression\Variable\AssignMacroVariable;
    use Shopware\PHPExtension\Twig\Node\Expression\Variable\ContextVariable;
    use Shopware\PHPExtension\Twig\Node\Expression\Variable\MacroVariable;

    #[YieldReady]
    class ImportNode extends Node implements CoercesChildrenToStringInterface
    {
        public function __construct(AbstractExpression $expr, AbstractExpression|AssignMacroVariable $var, int $lineno)
        {
            if (\func_num_args() > 3) {
                \Shopware\PHPExtension\Twig\Internal\Operations::deprecate('twig/twig', '3.15', \sprintf('Passing more than 3 arguments to "%s()" is deprecated.', __METHOD__));
            }

            if (!$var instanceof AssignMacroVariable) {
                \Shopware\PHPExtension\Twig\Internal\Operations::deprecate('twig/twig', '3.15', \sprintf('Passing a "%s" instance as the second argument of "%s" is deprecated, pass a "%s" instead.', $var::class, __CLASS__, AssignMacroVariable::class));

                $var = new AssignMacroVariable(new MacroVariable($var->getAttribute('name'), $lineno));
            }

            parent::__construct(['expr' => $expr, 'var' => $var], [], $lineno);
        }

        public function compile(Compiler $compiler): void
        {
            $compiler->subcompile($this->getNode('var'));

            if ($this->getNode('expr') instanceof ContextVariable && '_self' === $this->getNode('expr')->getAttribute('name')) {
                $compiler->raw('$this->getMacroNamespace()');
            } else {
                $compiler
                    ->raw('$this->load(')
                    ->subcompile($this->getNode('expr'))
                    ->raw(', ')
                    ->repr($this->getTemplateLine())
                    ->raw(')->unwrap()->getMacroNamespace()')
                ;
            }

            $compiler->raw(";\n");
        }

        public function getStringCoercedChildNames(): array
        {
            // the loader resolves the template-name expression by coercing it to a string
            return ['expr'];
        }
    }
}

namespace Shopware\PHPExtension\Twig\Node {
    use Shopware\PHPExtension\Twig\Attribute\YieldReady;
    use Shopware\PHPExtension\Twig\Compiler;
    use Shopware\PHPExtension\Twig\Node\Expression\AbstractExpression;

    #[YieldReady]
    class IncludeNode extends Node implements NodeOutputInterface, CoercesChildrenToStringInterface
    {
        public function __construct(AbstractExpression $expr, ?AbstractExpression $variables, bool $only, bool $ignoreMissing, int $lineno)
        {
            $nodes = ['expr' => $expr];
            if (null !== $variables) {
                $nodes['variables'] = $variables;
            }

            parent::__construct($nodes, ['only' => $only, 'ignore_missing' => $ignoreMissing], $lineno);
        }

        public function compile(Compiler $compiler): void
        {
            $compiler->addDebugInfo($this);

            if ($this->getAttribute('ignore_missing')) {
                $template = $compiler->getVarName();

                $compiler
                    ->write("try {\n")
                    ->indent()
                    ->write(\sprintf('$%s = ', $template))
                ;

                $this->addGetTemplate($compiler, $template);

                $compiler
                    ->raw(";\n")
                    ->outdent()
                    ->write("} catch (LoaderError \$e) {\n")
                    ->indent()
                    ->write("// ignore missing template\n")
                    ->write(\sprintf("\$$template = null;\n", $template))
                    ->outdent()
                    ->write("}\n")
                    ->write(\sprintf("if ($%s) {\n", $template))
                    ->indent()
                ;

                $compiler->write(\sprintf('yield from $%s->unwrap()->yield(', $template));

                $this->addTemplateArguments($compiler);
                $compiler
                    ->raw(");\n")
                    ->outdent()
                    ->write("}\n")
                ;
            } else {
                $compiler->write('yield from ');
                $this->addGetTemplate($compiler);
                $compiler->raw('->unwrap()->yield(');
                $this->addTemplateArguments($compiler);
                $compiler->raw(");\n");
            }
        }

        /**
         * @return void
         */
        protected function addGetTemplate(Compiler $compiler/* , string $template = '' */)
        {
            $compiler
                ->raw('$this->load(')
                ->subcompile($this->getNode('expr'))
                ->raw(', ')
                ->repr($this->getTemplateLine())
                ->raw(')')
            ;
        }

        /**
         * @return void
         */
        protected function addTemplateArguments(Compiler $compiler)
        {
            if (!$this->hasNode('variables')) {
                $compiler->raw(false === $this->getAttribute('only') ? '$context' : '[]');
            } elseif (false === $this->getAttribute('only')) {
                $compiler
                    ->raw('CoreExtension::merge($context, ')
                    ->subcompile($this->getNode('variables'))
                    ->raw(')')
                ;
            } else {
                $compiler->raw('CoreExtension::toArray(');
                $compiler->subcompile($this->getNode('variables'));
                $compiler->raw(')');
            }
        }

        public function getStringCoercedChildNames(): array
        {
            // the loader resolves the template-name expression by coercing it to a string
            return ['expr'];
        }
    }
}

namespace Shopware\PHPExtension\Twig\Node {
    use Shopware\PHPExtension\Twig\Attribute\YieldReady;

    #[YieldReady]
    final class MacroDeclarationNode extends ConfigNode
    {
        public function __construct(string $name, int $lineno)
        {
            parent::__construct($lineno);

            $this->setAttribute('name', $name);
        }
    }
}

namespace Shopware\PHPExtension\Twig\Node {
    use Shopware\PHPExtension\Twig\Attribute\YieldReady;
    use Shopware\PHPExtension\Twig\Compiler;
    use Shopware\PHPExtension\Twig\Error\SyntaxError;
    use Shopware\PHPExtension\Twig\Node\Expression\ArrayExpression;
    use Shopware\PHPExtension\Twig\Node\Expression\TempNameExpression;
    use Shopware\PHPExtension\Twig\Node\Expression\Variable\LocalVariable;
    use Shopware\PHPExtension\Twig\TwigMacro;

    #[YieldReady]
    class MacroNode extends Node
    {
        // 4.0: "varargs" is only the implicit, deprecated extra-arguments bucket. Once the
        // implicit bucket is removed, this constant and the reserved-name guard in the
        // constructor go away (a regular argument may then be named "varargs"); only an
        // explicit "...name" variadic remains.
        public const VARARGS_NAME = 'varargs';

        /**
         * @param BodyNode        $body
         * @param ArrayExpression $arguments
         */
        public function __construct(string $name, Node $body, Node $arguments, int $lineno, ?string $variadicName = null)
        {
            if (!$body instanceof BodyNode) {
                \Shopware\PHPExtension\Twig\Internal\Operations::deprecate('twig/twig', '3.12', \sprintf('Not passing a "%s" instance as the "body" argument of the "%s" constructor is deprecated ("%s" given).', BodyNode::class, static::class, $body::class));
            }

            if (!$arguments instanceof ArrayExpression) {
                \Shopware\PHPExtension\Twig\Internal\Operations::deprecate('twig/twig', '3.15', \sprintf('Not passing a "%s" instance as the "arguments" argument of the "%s" constructor is deprecated ("%s" given).', ArrayExpression::class, static::class, $arguments::class));

                $args = new ArrayExpression([], $arguments->getTemplateLine());
                foreach ($arguments as $n => $default) {
                    $args->addElement($default, new LocalVariable($n, $default->getTemplateLine()));
                }
                $arguments = $args;
            }

            $seen = [];
            foreach ($arguments->getKeyValuePairs() as $pair) {
                $argName = $pair['key']->getAttribute('name');
                if (TempNameExpression::RESERVED_NAME_PREFIX.self::VARARGS_NAME === $argName) {
                    throw new SyntaxError(\sprintf('The argument "%s" in macro "%s" cannot be defined because the variable "%s" is reserved for arbitrary arguments.', self::VARARGS_NAME, $name, self::VARARGS_NAME), $pair['value']->getTemplateLine(), $pair['value']->getSourceContext());
                }
                if (null !== $variadicName && $variadicName === $this->stripReservedPrefix($argName)) {
                    throw new SyntaxError(\sprintf('The variadic argument "%s" in macro "%s" cannot have the same name as another argument.', $variadicName, $name), $pair['value']->getTemplateLine(), $pair['value']->getSourceContext());
                }
                if (isset($seen[$argName])) {
                    throw new SyntaxError(\sprintf('Argument "%s" is defined twice for macro "%s".', $this->stripReservedPrefix($argName), $name), $pair['value']->getTemplateLine(), $pair['value']->getSourceContext());
                }
                $seen[$argName] = true;
            }

            parent::__construct(['body' => $body, 'arguments' => $arguments], ['name' => $name, 'variadic_name' => $variadicName], $lineno);
        }

        public function compile(Compiler $compiler): void
        {
            // 4.0 cleanup: only an explicitly declared variadic ("...name") gets a trailing
            // "...$bucket" parameter and a context entry; a non-variadic macro must NOT emit
            // "...$varargs" anymore (so extra arguments raise an error), and the implicit
            // "varargs" context entry and VARARGS_NAME handling below go away.
            $variadicName = $this->getAttribute('variadic_name');
            if (null === $variadicName) {
                // Legacy implicit "varargs" bucket: to be removed in 4.0.
                $bucketName = self::VARARGS_NAME;
                $bucketVar = self::VARARGS_NAME;
            } else {
                $bucketName = $variadicName;
                $bucketVar = \in_array($variadicName, TempNameExpression::RESERVED_NAMES, true) ? TempNameExpression::RESERVED_NAME_PREFIX.$variadicName : $variadicName;
            }

            /** @var ArrayExpression $arguments */
            $arguments = $this->getNode('arguments');

            $compiler
                ->raw('new \\'.TwigMacro::class.'(')
                ->string($this->getAttribute('name'))
                ->raw(', function (')
            ;

            foreach ($arguments->getKeyValuePairs() as $pair) {
                $compiler
                    ->subcompile($pair['key'])
                    ->raw(' = ')
                    ->subcompile($pair['value'])
                    ->raw(', ')
                ;
            }

            $compiler
                ->raw('...$'.$bucketVar)
                ->raw("): string|Markup {\n")
                ->indent()
                ->addDebugInfo($this)
                ->write("\$macros = \$this->macros;\n")
                ->write("\$context = [\n")
                ->indent()
            ;

            foreach ($arguments->getKeyValuePairs() as $pair) {
                $var = $this->stripReservedPrefix($pair['key']->getAttribute('name'));
                $compiler
                    ->write('')
                    ->string($var)
                    ->raw(' => ')
                    ->subcompile($pair['key'])
                    ->raw(",\n")
                ;
            }

            $node = new CaptureNode($this->getNode('body'), $this->getNode('body')->lineno);

            $compiler
                ->write('')
                ->string($bucketName)
                ->raw(' => ')
                ->raw('$'.$bucketVar.",\n")
                ->outdent()
                ->write("] + \$this->env->getGlobals();\n\n")
                ->write("\$blocks = [];\n\n")
                ->write("try {\n")
                ->indent()
                ->write('return ')
                ->subcompile($node)
                ->raw("\n")
                ->outdent()
                ->write(\sprintf("} catch (\\Throwable \$%s) {\n", $exception = $compiler->getVarName()))
                ->indent()
                ->write(\sprintf("\$this->handleException(\$%s);\n", $exception))
                ->outdent()
                ->write("}\n")
                ->outdent()
                ->write('}, ')
            ;

            $signature = [];
            foreach ($arguments->getKeyValuePairs() as $pair) {
                $default = $pair['value'];
                $signature[$this->stripReservedPrefix($pair['key']->getAttribute('name'))] = !($default->hasAttribute('is_implicit') && $default->getAttribute('is_implicit'));
            }

            $compiler
                ->repr($signature)
                ->raw(', '.(null !== $variadicName ? 'true' : 'false').')')
            ;
        }

        private function stripReservedPrefix(string $name): string
        {
            return str_starts_with($name, TempNameExpression::RESERVED_NAME_PREFIX) ? substr($name, \strlen(TempNameExpression::RESERVED_NAME_PREFIX)) : $name;
        }
    }
}

namespace Shopware\PHPExtension\Twig\Node {
    use Shopware\PHPExtension\Twig\Attribute\YieldReady;
    use Shopware\PHPExtension\Twig\Compiler;

    #[YieldReady]
    final class MacrosNode extends Node
    {
        /**
         * @param array<string, MacroNode> $macros
         */
        public function __construct(array $macros = [])
        {
            foreach ($macros as $name => $macro) {
                if (!$macro instanceof MacroNode) {
                    throw new \InvalidArgumentException(\sprintf('Using "%s" for the macro "%s" of "%s" is not supported. You must pass a "%s" instance.', get_debug_type($macro), $name, static::class, MacroNode::class));
                }
            }

            parent::__construct($macros);
        }

        public function setNode(string $name, Node $node): void
        {
            if (!$node instanceof MacroNode) {
                throw new \LogicException(\sprintf('A "%s" can only contain "%s" nodes; replacing the macro "%s" with a "%s" node is not supported.', static::class, MacroNode::class, $name, get_debug_type($node)));
            }

            parent::setNode($name, $node);
        }

        public function compile(Compiler $compiler): void
        {
            if (!\count($this)) {
                return;
            }

            $compiler
                ->write("protected function loadDeclaredMacros(): array\n", "{\n")
                ->indent()
                ->write("return [\n")
                ->indent()
            ;

            /** @var MacroNode $macro */
            foreach ($this as $macro) {
                $compiler
                    ->write('')
                    ->string($macro->getAttribute('name'))
                    ->raw(' => ')
                ;
                $compiler->subcompile($macro);
                $compiler->raw(",\n");
            }

            $compiler
                ->outdent()
                ->write("];\n")
                ->outdent()
                ->write("}\n\n")
            ;
        }
    }
}

namespace Shopware\PHPExtension\Twig\Node {
    use Shopware\PHPExtension\Twig\Attribute\YieldReady;
    use Shopware\PHPExtension\Twig\Compiler;
    use Shopware\PHPExtension\Twig\Node\Expression\AbstractExpression;
    use Shopware\PHPExtension\Twig\Node\Expression\ConstantExpression;
    use Shopware\PHPExtension\Twig\Node\Expression\Variable\AssignMacroVariable;
    use Shopware\PHPExtension\Twig\Source;

    #[YieldReady]
    final class ModuleNode extends Node implements CoercesChildrenToStringInterface
    {
        /**
         * @param BodyNode   $body
         * @param MacrosNode $macros
         */
        public function __construct(Node $body, ?AbstractExpression $parent, Node $blocks, Node $macros, Node $traits, $embeddedTemplates, Source $source)
        {
            if (!$body instanceof BodyNode) {
                \Shopware\PHPExtension\Twig\Internal\Operations::deprecate('twig/twig', '3.12', \sprintf('Not passing a "%s" instance as the "body" argument of the "%s" constructor is deprecated.', BodyNode::class, static::class));
            }
            if (!$macros instanceof MacrosNode) {
                \Shopware\PHPExtension\Twig\Internal\Operations::deprecate('twig/twig', '3.29', \sprintf('Not passing a "%s" instance as the "macros" argument of the "%s" constructor is deprecated.', MacrosNode::class, static::class));

                $macros = new MacrosNode(iterator_to_array($macros));
            }
            if (!$embeddedTemplates instanceof Node) {
                \Shopware\PHPExtension\Twig\Internal\Operations::deprecate('twig/twig', '3.21', \sprintf('Not passing a "%s" instance as the "embedded_templates" argument of the "%s" constructor is deprecated.', Node::class, static::class));

                if (null !== $embeddedTemplates) {
                    $embeddedTemplates = new Nodes($embeddedTemplates);
                } else {
                    $embeddedTemplates = new EmptyNode();
                }
            }

            $nodes = [
                'body' => $body,
                'blocks' => $blocks,
                'macros' => $macros,
                'traits' => $traits,
                'display_start' => new Nodes(),
                'display_end' => new Nodes(),
                'constructor_start' => new Nodes(),
                'constructor_end' => new Nodes(),
                'class_end' => new Nodes(),
            ];
            if (null !== $parent) {
                $nodes['parent'] = $parent;
            }

            // embedded templates are set as attributes so that they are only visited once by the visitors
            parent::__construct($nodes, [
                'index' => null,
                'embedded_templates' => $embeddedTemplates,
                'strategy' => false,
                'escaper' => false,
            ], 1);

            // populate the template name of all node children
            $this->setSourceContext($source);
        }

        public function setIndex($index): void
        {
            $this->setAttribute('index', $index);
        }

        public function compile(Compiler $compiler): void
        {
            $this->compileTemplate($compiler);

            foreach ($this->getAttribute('embedded_templates') as $template) {
                $compiler->subcompile($template);
            }
        }

        public function getStringCoercedChildNames(): array
        {
            // the parent expression is resolved through the loader, which coerces it to a string
            return $this->hasNode('parent') ? ['parent'] : [];
        }

        protected function compileTemplate(Compiler $compiler): void
        {
            if (!$this->getAttribute('index')) {
                $compiler->write('<?php');
            }

            $this->compileClassHeader($compiler);

            $this->compileConstructor($compiler);

            $this->compileGetParent($compiler);

            $this->compileDisplay($compiler);

            $compiler->subcompile($this->getNode('blocks'));

            $this->compileMacros($compiler);

            $this->compileGetTemplateName($compiler);

            $this->compileIsTraitable($compiler);

            $this->compileGetDefaultEscapeStrategy($compiler);

            $this->compileDebugInfo($compiler);

            $this->compileGetSourceContext($compiler);

            $this->compileClassFooter($compiler);
        }

        protected function compileGetParent(Compiler $compiler): void
        {
            if (!$this->hasNode('parent')) {
                return;
            }
            $parent = $this->getNode('parent');

            $compiler
                ->write("protected function doGetParent(array \$context): bool|string|Template|TemplateWrapper\n", "{\n")
                ->indent()
            ;

            if (!$parent instanceof ConstantExpression) {
                // a dynamic parent can call macros, directly or from an arrow function
                $compiler->write("\$macros = \$this->macros;\n");
            }

            $compiler
                ->addDebugInfo($parent)
                ->write('return ')
            ;

            if ($parent instanceof ConstantExpression) {
                // a constant parent never depends on the context, so resolve it once
                $compiler->raw('$this->parent ??= ');
            }

            $compiler
                ->raw('$this->load(')
                ->subcompile($parent)
                ->raw(', ')
                ->repr($parent->getTemplateLine())
                ->raw(')')
            ;

            $compiler
                ->raw(";\n")
                ->outdent()
                ->write("}\n\n")
            ;
        }

        protected function compileClassHeader(Compiler $compiler): void
        {
            $compiler
                ->write("\n\n")
            ;
            if (!$this->getAttribute('index')) {
                $compiler
                    ->write("use Shopware\PHPExtension\Twig\Environment;\n")
                    ->write("use Shopware\PHPExtension\Twig\Error\LoaderError;\n")
                    ->write("use Shopware\PHPExtension\Twig\Error\RuntimeError;\n")
                    ->write("use Shopware\PHPExtension\Twig\Internal\Php\CoreExtension;\n")
                    ->write("use Shopware\PHPExtension\Twig\Extension\SandboxExtension;\n")
                    ->write("use Shopware\PHPExtension\Twig\MacroNamespace;\n")
                    ->write("use Shopware\PHPExtension\Twig\Markup;\n")
                    ->write("use Shopware\PHPExtension\Twig\Sandbox\SecurityError;\n")
                    ->write("use Shopware\PHPExtension\Twig\Sandbox\SecurityNotAllowedTagError;\n")
                    ->write("use Shopware\PHPExtension\Twig\Sandbox\SecurityNotAllowedFilterError;\n")
                    ->write("use Shopware\PHPExtension\Twig\Sandbox\SecurityNotAllowedFunctionError;\n")
                    ->write("use Shopware\PHPExtension\Twig\Sandbox\SecurityNotAllowedTestError;\n")
                    ->write("use Shopware\PHPExtension\Twig\Source;\n")
                    ->write("use Shopware\PHPExtension\Twig\Template;\n")
                    ->write("use Shopware\PHPExtension\Twig\TemplateWrapper;\n")
                    ->write("\n")
                ;
            }
            $compiler
                // if the template name contains */, add a blank to avoid a PHP parse error
                ->write('/* '.str_replace('*/', '* /', $this->getSourceContext()->getName())." */\n")
                ->write('class '.$compiler->getEnvironment()->getTemplateClass($this->getSourceContext()->getName(), $this->getAttribute('index')))
                ->raw(" extends Template\n")
                ->write("{\n")
                ->indent()
                ->write("private Source \$source;\n")
                ->write("/**\n")
                ->write(" * @var array<string, MacroNamespace>\n")
                ->write(" */\n")
                ->write("private array \$macros = [];\n")
            ;

            if ($this->importsMacros($this->getNode('body'))) {
                $compiler->write("private int \$activeRenders = 0;\n");
            }

            if ($this->getAttribute('escaper')) {
                $compiler->write("private \\Shopware\\PHPExtension\\Twig\\Runtime\\EscaperRuntime \$escaper;\n");
            }

            $compiler->raw("\n");
        }

        protected function compileConstructor(Compiler $compiler): void
        {
            $compiler
                ->write("public function __construct(Environment \$env)\n", "{\n")
                ->indent()
                ->subcompile($this->getNode('constructor_start'))
                ->write("parent::__construct(\$env);\n\n")
                ->write("\$this->source = \$this->getSourceContext();\n\n")
            ;

            if ($this->getAttribute('escaper')) {
                $compiler->write("\$this->escaper = \$env->getRuntime('Shopware\\PHPExtension\\Twig\\Runtime\\EscaperRuntime');\n\n");
            }

            // parent
            if (!$this->hasNode('parent')) {
                $compiler->write("\$this->parent = false;\n\n");
            }

            $countTraits = \count($this->getNode('traits'));
            if ($countTraits) {
                $compiler->write("\$this->ensureTraitsAllowed();\n\n");

                foreach ($this->getNode('traits') as $i => $trait) {
                    $node = $trait->getNode('template');

                    $compiler
                        ->addDebugInfo($node)
                        ->write(\sprintf('$_trait_%s = $this->load(', $i))
                        ->subcompile($node)
                        ->raw(', ')
                        ->repr($node->getTemplateLine())
                        ->raw(");\n")
                        ->write(\sprintf("if (!\$_trait_%s->unwrap()->isTraitable()) {\n", $i))
                        ->indent()
                        ->write("throw new RuntimeError('Template \"'.")
                        ->subcompile($trait->getNode('template'))
                        ->raw(".'\" cannot be used as a trait.', ")
                        ->repr($node->getTemplateLine())
                        ->raw(", \$this->source);\n")
                        ->outdent()
                        ->write("}\n")
                        ->write(\sprintf("\$_trait_%s_blocks = \$_trait_%s->unwrap()->getBlocks();\n\n", $i, $i))
                    ;

                    foreach ($trait->getNode('targets') as $key => $value) {
                        $compiler
                            ->write(\sprintf('if (!isset($_trait_%s_blocks[', $i))
                            ->string($key)
                            ->raw("])) {\n")
                            ->indent()
                            ->write("throw new RuntimeError(sprintf('Block \"%s\" is not defined in trait \"%s\".', ")
                            ->string($key)
                            ->raw(', ')
                            ->subcompile($trait->getNode('template'))
                            ->raw('), ')
                            ->repr($node->getTemplateLine())
                            ->raw(", \$this->source);\n")
                            ->outdent()
                            ->write("}\n\n")

                            ->write(\sprintf('$_trait_%s_blocks[', $i))
                            ->subcompile($value)
                            ->raw(\sprintf('] = $_trait_%s_blocks[', $i))
                            ->string($key)
                            ->raw(\sprintf(']; unset($_trait_%s_blocks[', $i))
                            ->string($key)
                            ->raw(']); $this->traitAliases[')
                            ->subcompile($value)
                            ->raw('] = ')
                            ->string($key)
                            ->raw(";\n\n")
                        ;
                    }
                }

                if ($countTraits > 1) {
                    $compiler
                        ->write("\$this->traits = array_merge(\n")
                        ->indent()
                    ;

                    for ($i = 0; $i < $countTraits; ++$i) {
                        $compiler
                            ->write(\sprintf('$_trait_%s_blocks'.($i == $countTraits - 1 ? '' : ',')."\n", $i))
                        ;
                    }

                    $compiler
                        ->outdent()
                        ->write(");\n\n")
                    ;
                } else {
                    $compiler
                        ->write("\$this->traits = \$_trait_0_blocks;\n\n")
                    ;
                }

                $compiler
                    ->write("\$this->blocks = array_merge(\n")
                    ->indent()
                    ->write("\$this->traits,\n")
                    ->write("[\n")
                ;
            } else {
                $compiler
                    ->write("\$this->blocks = [\n")
                ;
            }

            // blocks
            $compiler
                ->indent()
            ;

            foreach ($this->getNode('blocks') as $name => $node) {
                $compiler
                    ->write(\sprintf("'%s' => [\$this, 'block_%s'],\n", $name, $name))
                ;
            }

            if ($countTraits) {
                $compiler
                    ->outdent()
                    ->write("]\n")
                    ->outdent()
                    ->write(");\n")
                ;
            } else {
                $compiler
                    ->outdent()
                    ->write("];\n")
                ;
            }

            $compiler
                ->subcompile($this->getNode('constructor_end'))
                ->outdent()
                ->write("}\n\n")
            ;
        }

        protected function compileDisplay(Compiler $compiler): void
        {
            $compiler
                ->write("protected function doDisplay(array \$context, array \$blocks = []): iterable\n", "{\n")
                ->indent()
                ->write("\$macros = \$this->macros;\n")
            ;

            // reset the macros imported in the body when no render of the template is in progress anymore
            if ($importsMacros = $this->importsMacros($this->getNode('body'))) {
                $compiler
                    ->write("++\$this->activeRenders;\n")
                    ->write("try {\n")
                    ->indent()
                ;
            }

            $compiler
                ->subcompile($this->getNode('display_start'))
                ->subcompile($this->getNode('body'))
            ;

            if ($this->hasNode('parent')) {
                $parent = $this->getNode('parent');

                $compiler->addDebugInfo($parent);
                if ($parent instanceof ConstantExpression) {
                    $compiler
                        ->write('$this->parent = $this->load(')
                        ->subcompile($parent)
                        ->raw(', ')
                        ->repr($parent->getTemplateLine())
                        ->raw(");\n")
                    ;
                }
                $compiler->write('yield from ');

                if ($parent instanceof ConstantExpression) {
                    $compiler->raw('$this->parent');
                } else {
                    $compiler->raw('$this->getParent($context)');
                }
                $compiler->raw("->unwrap()->yield(\$context, array_merge(\$this->blocks, \$blocks));\n");
            }

            $compiler->subcompile($this->getNode('display_end'));

            if ($importsMacros) {
                $compiler
                    ->outdent()
                    ->write("} finally {\n")
                    ->indent()
                    ->write("if (!--\$this->activeRenders) {\n")
                    ->indent()
                    ->write("\$this->macros = [];\n")
                    ->outdent()
                    ->write("}\n")
                    ->outdent()
                    ->write("}\n")
                ;
            }

            if (!$this->hasNode('parent')) {
                $compiler->write("return; yield;\n");
            }

            $compiler
                ->outdent()
                ->write("}\n\n")
            ;
        }

        protected function compileClassFooter(Compiler $compiler): void
        {
            $compiler
                ->subcompile($this->getNode('class_end'))
                ->outdent()
                ->write("}\n")
            ;
        }

        protected function compileMacros(Compiler $compiler): void
        {
            $compiler->subcompile($this->getNode('macros'));
        }

        protected function compileGetTemplateName(Compiler $compiler): void
        {
            $compiler
                ->write("/**\n")
                ->write(" * @codeCoverageIgnore\n")
                ->write(" */\n")
                ->write("public function getTemplateName(): string\n", "{\n")
                ->indent()
                ->write('return ')
                ->repr($this->getSourceContext()->getName())
                ->raw(";\n")
                ->outdent()
                ->write("}\n\n")
            ;
        }

        protected function compileIsTraitable(Compiler $compiler): void
        {
            // A template can be used as a trait if:
            //   * it has no parent
            //   * it has no macros
            //   * it has no body
            //
            // Put another way, a template can be used as a trait if it
            // only contains blocks and use statements.
            $traitable = !$this->hasNode('parent') && 0 === \count($this->getNode('macros'));
            if ($traitable) {
                if ($this->getNode('body') instanceof BodyNode) {
                    $nodes = $this->getNode('body')->getNode('0');
                } else {
                    $nodes = $this->getNode('body');
                }

                if (!\count($nodes)) {
                    $nodes = new Nodes([$nodes]);
                }

                foreach ($nodes as $node) {
                    if (!\count($node)) {
                        continue;
                    }

                    $traitable = false;
                    break;
                }
            }

            if ($traitable) {
                return;
            }

            $compiler
                ->write("/**\n")
                ->write(" * @codeCoverageIgnore\n")
                ->write(" */\n")
                ->write("public function isTraitable(): bool\n", "{\n")
                ->indent()
                ->write("return false;\n")
                ->outdent()
                ->write("}\n\n")
            ;
        }

        protected function compileGetDefaultEscapeStrategy(Compiler $compiler): void
        {
            if (false === $strategy = $this->getAttribute('strategy')) {
                return;
            }

            $compiler
                ->write("/**\n")
                ->write(" * @codeCoverageIgnore\n")
                ->write(" */\n")
                ->write("public function getDefaultEscapeStrategy(): string|false\n", "{\n")
                ->indent()
                ->write('return ')
                ->repr($strategy)
                ->raw(";\n")
                ->outdent()
                ->write("}\n\n")
            ;
        }

        protected function compileDebugInfo(Compiler $compiler): void
        {
            $compiler
                ->write("/**\n")
                ->write(" * @codeCoverageIgnore\n")
                ->write(" */\n")
                ->write("public function getDebugInfo(): array\n", "{\n")
                ->indent()
                ->write(\sprintf("return %s;\n", str_replace("\n", '', var_export(array_reverse($compiler->getDebugInfo(), true), true))))
                ->outdent()
                ->write("}\n\n")
            ;
        }

        protected function compileGetSourceContext(Compiler $compiler): void
        {
            // outside debug mode, the loader resolves the path when needed so that the compiled code does not depend on where the project is
            $lazyPath = !$compiler->getEnvironment()->isDebug() && '' !== $this->getSourceContext()->getPath();

            $compiler
                ->write("public function getSourceContext(): Source\n", "{\n")
                ->indent()
                ->write($lazyPath ? 'return Source::createWithLazyPath(' : 'return new Source(')
                ->string($compiler->getEnvironment()->isDebug() ? $this->getSourceContext()->getCode() : '')
                ->raw(', ')
                ->string($this->getSourceContext()->getName())
                ->raw(', ')
            ;

            if ($lazyPath) {
                $compiler->raw('$this->getSourcePath(...)');
            } else {
                $compiler->string($this->getSourceContext()->getPath());
            }

            $compiler
                ->raw(");\n")
                ->outdent()
                ->write("}\n")
            ;
        }

        private function importsMacros(Node $node): bool
        {
            if ($node instanceof AssignMacroVariable && $node->getAttribute('global')) {
                return true;
            }

            foreach ($node as $child) {
                if ($this->importsMacros($child)) {
                    return true;
                }
            }

            return false;
        }
    }
}

namespace Shopware\PHPExtension\Twig\Node {
    class NameDeprecation
    {
        private $package;
        private $version;
        private $newName;

        public function __construct(string $package = '', string $version = '', string $newName = '')
        {
            $this->package = $package;
            $this->version = $version;
            $this->newName = $newName;
        }

        public function getPackage(): string
        {
            return $this->package;
        }

        public function getVersion(): string
        {
            return $this->version;
        }

        public function getNewName(): string
        {
            return $this->newName;
        }
    }
}

namespace Shopware\PHPExtension\Twig\Node {
    use Shopware\PHPExtension\Twig\Attribute\YieldReady;
    use Shopware\PHPExtension\Twig\Compiler;
    use Shopware\PHPExtension\Twig\Source;

    #[YieldReady]
    class Node implements \Countable, \IteratorAggregate
    {
        /**
         * @var array<string|int, Node>
         */
        protected $nodes;
        protected $attributes;
        protected $lineno;
        protected $tag;

        private $sourceContext;
        private ?string $documentation = null;
        /** @var array<string, NameDeprecation> */
        private $nodeNameDeprecations = [];
        /** @var array<string, NameDeprecation> */
        private $attributeNameDeprecations = [];

        /**
         * @param array<string|int, Node> $nodes      An array of named nodes
         * @param array                   $attributes An array of attributes (should not be nodes)
         * @param int                     $lineno     The line number
         */
        public function __construct(array $nodes = [], array $attributes = [], int $lineno = 0)
        {
            if (self::class === static::class) {
                \Shopware\PHPExtension\Twig\Internal\Operations::deprecate('twig/twig', '3.15', \sprintf('Instantiating "%s" directly is deprecated; the class will become abstract in 4.0.', self::class));
            }

            foreach ($nodes as $name => $node) {
                if (!$node instanceof self) {
                    throw new \InvalidArgumentException(\sprintf('Using "%s" for the value of node "%s" of "%s" is not supported. You must pass a \Shopware\PHPExtension\Twig\Node\Node instance.', get_debug_type($node), $name, static::class));
                }
            }
            $this->nodes = $nodes;
            $this->attributes = $attributes;
            $this->lineno = $lineno;

            if (\func_num_args() > 3) {
                \Shopware\PHPExtension\Twig\Internal\Operations::deprecate('twig/twig', '3.12', \sprintf('The "tag" constructor argument of the "%s" class is deprecated and ignored (check which TokenParser class set it to "%s"), the tag is now automatically set by the Parser when needed.', static::class, func_get_arg(3) ?: 'null'));
            }
        }

        public function __toString(): string
        {
            $repr = static::class;

            if ($this->tag) {
                $repr .= \sprintf("\n  tag: %s", $this->tag);
            }

            if (null !== $this->documentation) {
                $repr .= \sprintf("\n  documentation: %s", str_replace("\n", '\\n', $this->documentation));
            }

            $attributes = [];
            foreach ($this->attributes as $name => $value) {
                if (\is_callable($value)) {
                    $v = '\Closure';
                } elseif ($value instanceof \Stringable) {
                    $v = (string) $value;
                } else {
                    $v = str_replace("\n", '', var_export($value, true));
                }
                $attributes[] = \sprintf('%s: %s', $name, $v);
            }

            if ($attributes) {
                $repr .= \sprintf("\n  attributes:\n    %s", implode("\n    ", $attributes));
            }

            if (\count($this->nodes)) {
                $repr .= "\n  nodes:";
                foreach ($this->nodes as $name => $node) {
                    $len = \strlen($name) + 6;
                    $noderepr = [];
                    foreach (explode("\n", (string) $node) as $line) {
                        $noderepr[] = str_repeat(' ', $len).$line;
                    }

                    $repr .= \sprintf("\n    %s: %s", $name, ltrim(implode("\n", $noderepr)));
                }
            }

            return $repr;
        }

        public function __clone()
        {
            foreach ($this->nodes as $name => $node) {
                $this->nodes[$name] = clone $node;
            }
        }

        /**
         * @return void
         */
        public function compile(Compiler $compiler)
        {
            foreach ($this->nodes as $node) {
                $compiler->subcompile($node);
            }
        }

        public function getTemplateLine(): int
        {
            return $this->lineno;
        }

        public function getNodeTag(): ?string
        {
            return $this->tag;
        }

        public function getDocumentation(): ?string
        {
            return $this->documentation;
        }

        /**
         * @internal
         */
        public function setDocumentation(?string $documentation): void
        {
            $this->documentation = $documentation;
        }

        /**
         * @internal
         */
        public function setNodeTag(string $tag): void
        {
            if ($this->tag) {
                throw new \LogicException('The tag of a node can only be set once.');
            }

            $this->tag = $tag;
        }

        public function hasAttribute(string $name): bool
        {
            return \array_key_exists($name, $this->attributes);
        }

        public function getAttribute(string $name)
        {
            if (!\array_key_exists($name, $this->attributes)) {
                throw new \LogicException(\sprintf('Attribute "%s" does not exist for Node "%s".', $name, static::class));
            }

            $triggerDeprecation = \func_num_args() > 1 ? func_get_arg(1) : true;
            if ($triggerDeprecation && isset($this->attributeNameDeprecations[$name])) {
                $dep = $this->attributeNameDeprecations[$name];
                if ($dep->getNewName()) {
                    \Shopware\PHPExtension\Twig\Internal\Operations::deprecate($dep->getPackage(), $dep->getVersion(), 'Getting attribute "%s" on a "%s" class is deprecated, get the "%s" attribute instead.', $name, static::class, $dep->getNewName());
                } else {
                    \Shopware\PHPExtension\Twig\Internal\Operations::deprecate($dep->getPackage(), $dep->getVersion(), 'Getting attribute "%s" on a "%s" class is deprecated.', $name, static::class);
                }
            }

            return $this->attributes[$name];
        }

        public function setAttribute(string $name, $value): void
        {
            $triggerDeprecation = \func_num_args() > 2 ? func_get_arg(2) : true;
            if ($triggerDeprecation && isset($this->attributeNameDeprecations[$name])) {
                $dep = $this->attributeNameDeprecations[$name];
                if ($dep->getNewName()) {
                    \Shopware\PHPExtension\Twig\Internal\Operations::deprecate($dep->getPackage(), $dep->getVersion(), 'Setting attribute "%s" on a "%s" class is deprecated, set the "%s" attribute instead.', $name, static::class, $dep->getNewName());
                } else {
                    \Shopware\PHPExtension\Twig\Internal\Operations::deprecate($dep->getPackage(), $dep->getVersion(), 'Setting attribute "%s" on a "%s" class is deprecated.', $name, static::class);
                }
            }

            $this->attributes[$name] = $value;
        }

        public function deprecateAttribute(string $name, NameDeprecation $dep): void
        {
            $this->attributeNameDeprecations[$name] = $dep;
        }

        public function removeAttribute(string $name): void
        {
            unset($this->attributes[$name]);
        }

        /**
         * @param string|int $name
         */
        public function hasNode(string $name): bool
        {
            return isset($this->nodes[$name]);
        }

        /**
         * @param string|int $name
         */
        public function getNode(string $name): self
        {
            if (!isset($this->nodes[$name])) {
                throw new \LogicException(\sprintf('Node "%s" does not exist for Node "%s".', $name, static::class));
            }

            $triggerDeprecation = \func_num_args() > 1 ? func_get_arg(1) : true;
            if ($triggerDeprecation && isset($this->nodeNameDeprecations[$name])) {
                $dep = $this->nodeNameDeprecations[$name];
                if ($dep->getNewName()) {
                    \Shopware\PHPExtension\Twig\Internal\Operations::deprecate($dep->getPackage(), $dep->getVersion(), 'Getting node "%s" on a "%s" class is deprecated, get the "%s" node instead.', $name, static::class, $dep->getNewName());
                } else {
                    \Shopware\PHPExtension\Twig\Internal\Operations::deprecate($dep->getPackage(), $dep->getVersion(), 'Getting node "%s" on a "%s" class is deprecated.', $name, static::class);
                }
            }

            return $this->nodes[$name];
        }

        /**
         * @param string|int $name
         */
        public function setNode(string $name, self $node): void
        {
            $triggerDeprecation = \func_num_args() > 2 ? func_get_arg(2) : true;
            if ($triggerDeprecation && isset($this->nodeNameDeprecations[$name])) {
                $dep = $this->nodeNameDeprecations[$name];
                if ($dep->getNewName()) {
                    \Shopware\PHPExtension\Twig\Internal\Operations::deprecate($dep->getPackage(), $dep->getVersion(), 'Setting node "%s" on a "%s" class is deprecated, set the "%s" node instead.', $name, static::class, $dep->getNewName());
                } else {
                    \Shopware\PHPExtension\Twig\Internal\Operations::deprecate($dep->getPackage(), $dep->getVersion(), 'Setting node "%s" on a "%s" class is deprecated.', $name, static::class);
                }
            }

            if (null !== $this->sourceContext) {
                $node->setSourceContext($this->sourceContext);
            }
            $this->nodes[$name] = $node;
        }

        /**
         * @param string|int $name
         */
        public function removeNode(string $name): void
        {
            unset($this->nodes[$name]);
        }

        /**
         * @param string|int $name
         */
        public function deprecateNode(string $name, NameDeprecation $dep): void
        {
            $this->nodeNameDeprecations[$name] = $dep;
        }

        /**
         * @return int
         */
        #[\ReturnTypeWillChange]
        public function count()
        {
            return \count($this->nodes);
        }

        public function getIterator(): \Traversable
        {
            return new \ArrayIterator($this->nodes);
        }

        /**
         * @internal
         *
         * @return array<string|int, Node>
         */
        public function getNodes(): array
        {
            return $this->nodes;
        }

        public function getTemplateName(): ?string
        {
            return $this->sourceContext ? $this->sourceContext->getName() : null;
        }

        public function setSourceContext(Source $source): void
        {
            $this->sourceContext = $source;
            foreach ($this->nodes as $node) {
                $node->setSourceContext($source);
            }
        }

        public function getSourceContext(): ?Source
        {
            return $this->sourceContext;
        }

        /** @internal Describes a part of a template that the native engine compiles. */
        public static function describe(string $class, array $nodes, array $attributes, int $lineno): self
        {
            $node = (new \ReflectionClass($class))->newInstanceWithoutConstructor();
            $node->nodes = $nodes;
            $node->attributes = $attributes;
            $node->lineno = $lineno;

            return $node;
        }
    }
}

namespace Shopware\PHPExtension\Twig\Node {
    interface NodeCaptureInterface
    {
    }
}

namespace Shopware\PHPExtension\Twig\Node {
    use Shopware\PHPExtension\Twig\Token;

    final class NodeDocumentation
    {
        public static function add(Node $node, Token ...$tokens): void
        {
            $documentation = [];
            foreach ($tokens as $token) {
                if (null !== $comment = $token->getDocumentation()) {
                    $documentation[] = $comment;
                }
            }
            if (null !== $comment = $node->getDocumentation()) {
                $documentation[] = $comment;
            }

            if ($documentation) {
                $node->setDocumentation(implode("\n", $documentation));
            }
        }

        public static function move(Node $source, Node $target): void
        {
            if (null !== $documentation = $source->getDocumentation()) {
                self::prepend($target, $documentation);
                $source->setDocumentation(null);
            }
        }

        private static function prepend(Node $node, string $documentation): void
        {
            if (null !== $currentDocumentation = $node->getDocumentation()) {
                $documentation .= "\n".$currentDocumentation;
            }

            $node->setDocumentation($documentation);
        }
    }
}

namespace Shopware\PHPExtension\Twig\Node {
    interface NodeOutputInterface
    {
    }
}

namespace Shopware\PHPExtension\Twig\Node {
    use Shopware\PHPExtension\Twig\Attribute\YieldReady;

    #[YieldReady]
    final class Nodes extends Node
    {
        public function __construct(array $nodes = [], int $lineno = 0)
        {
            parent::__construct($nodes, [], $lineno);
        }
    }
}

namespace Shopware\PHPExtension\Twig\Node {
    use Shopware\PHPExtension\Twig\Attribute\YieldReady;
    use Shopware\PHPExtension\Twig\Compiler;
    use Shopware\PHPExtension\Twig\Node\Expression\AbstractExpression;
    use Shopware\PHPExtension\Twig\Node\Expression\ConstantExpression;
    use Shopware\PHPExtension\Twig\Node\Expression\ReturnStringInterface;

    #[YieldReady]
    class PrintNode extends Node implements NodeOutputInterface, CoercesChildrenToStringInterface
    {
        public function __construct(AbstractExpression $expr, int $lineno)
        {
            parent::__construct(['expr' => $expr], [], $lineno);
        }

        public function compile(Compiler $compiler): void
        {
            /** @var AbstractExpression */
            $expr = $this->getNode('expr');

            $compiler->addDebugInfo($this);

            if ($expr->isGenerator()) {
                $compiler->write('yield from ');
            } else {
                $compiler->write('yield ');
                if (!$this->isString($expr)) {
                    $compiler->raw('(string) ');
                }
            }

            $compiler
                ->subcompile($expr)
                ->raw(";\n")
            ;
        }

        public function getStringCoercedChildNames(): array
        {
            return ['expr'];
        }

        private function isString(AbstractExpression $expr): bool
        {
            if ($expr instanceof ReturnStringInterface) {
                return true;
            }

            return $expr instanceof ConstantExpression && !$expr->isDefinedTestEnabled() && \is_string($expr->getAttribute('value'));
        }
    }
}

namespace Shopware\PHPExtension\Twig\Node {
    use Shopware\PHPExtension\Twig\Attribute\YieldReady;
    use Shopware\PHPExtension\Twig\Compiler;

    #[YieldReady]
    class SandboxNode extends Node
    {
        public function __construct(Node $body, int $lineno)
        {
            parent::__construct(['body' => $body], [], $lineno);
        }

        public function compile(Compiler $compiler): void
        {
            $compiler
                ->addDebugInfo($this)
                ->write("\$this->sandbox->enterSandbox();\n")
                ->write("try {\n")
                ->indent()
                ->subcompile($this->getNode('body'))
                ->outdent()
                ->write("} finally {\n")
                ->indent()
                ->write("\$this->sandbox->leaveSandbox();\n")
                ->outdent()
                ->write("}\n")
            ;
        }
    }
}

namespace Shopware\PHPExtension\Twig\Node {
    use Shopware\PHPExtension\Twig\Attribute\YieldReady;
    use Shopware\PHPExtension\Twig\Compiler;
    use Shopware\PHPExtension\Twig\Node\Expression\ConstantExpression;

    #[YieldReady]
    class SetNode extends Node implements NodeCaptureInterface
    {
        public function __construct(bool $capture, Node $names, Node $values, int $lineno)
        {
            /*
             * Optimizes the node when capture is used for a large block of text.
             *
             * {% set foo %}foo{% endset %} is compiled to $context['foo'] = new Shopware\PHPExtension\Twig\Markup("foo");
             */
            $safe = false;
            if ($capture) {
                $safe = true;
                // Node::class === get_class($values) should be removed in Twig 4.0
                if (($values instanceof Nodes || Node::class === $values::class) && !\count($values)) {
                    $values = new ConstantExpression('', $values->getTemplateLine());
                    $capture = false;
                } elseif ($values instanceof TextNode) {
                    $values = new ConstantExpression($values->getAttribute('data'), $values->getTemplateLine());
                    $capture = false;
                } elseif ($values instanceof PrintNode && $values->getNode('expr') instanceof ConstantExpression) {
                    $values = $values->getNode('expr');
                    $capture = false;
                } else {
                    $values = new CaptureNode($values, $values->getTemplateLine());
                }
            }

            parent::__construct(['names' => $names, 'values' => $values], ['capture' => $capture, 'safe' => $safe], $lineno);
        }

        public function compile(Compiler $compiler): void
        {
            $compiler->addDebugInfo($this);

            if (\count($this->getNode('names')) > 1) {
                $compiler->write('[');
                foreach ($this->getNode('names') as $idx => $node) {
                    if ($idx) {
                        $compiler->raw(', ');
                    }

                    $compiler->subcompile($node);
                }
                $compiler->raw(']');
            } else {
                $compiler->subcompile($this->getNode('names'), false);
            }
            $compiler->raw(' = ');

            if ($this->getAttribute('capture')) {
                $compiler->subcompile($this->getNode('values'));
            } else {
                if (\count($this->getNode('names')) > 1) {
                    $compiler->write('[');
                    foreach ($this->getNode('values') as $idx => $value) {
                        if ($idx) {
                            $compiler->raw(', ');
                        }

                        $compiler->subcompile($value);
                    }
                    $compiler->raw(']');
                } else {
                    if ($this->getAttribute('safe')) {
                        if ($this->getNode('values') instanceof ConstantExpression) {
                            if ('' === $this->getNode('values')->getAttribute('value')) {
                                $compiler->raw('""');
                            } else {
                                $compiler
                                    ->raw('new Markup(')
                                    ->subcompile($this->getNode('values'))
                                    ->raw(', $this->env->getCharset())')
                                ;
                            }
                        } else {
                            $compiler
                                ->raw("('' === \$tmp = ")
                                ->subcompile($this->getNode('values'))
                                ->raw(") ? '' : new Markup(\$tmp, \$this->env->getCharset())")
                            ;
                        }
                    } else {
                        $compiler->subcompile($this->getNode('values'));
                    }
                }

                $compiler->raw(';');
            }

            $compiler->raw("\n");
        }
    }
}

namespace Shopware\PHPExtension\Twig\Node {
    use Shopware\PHPExtension\Twig\Attribute\YieldReady;
    use Shopware\PHPExtension\Twig\Compiler;

    #[YieldReady]
    class TextNode extends Node implements NodeOutputInterface
    {
        public function __construct(string $data, int $lineno)
        {
            parent::__construct([], ['data' => $data], $lineno);
        }

        public function compile(Compiler $compiler): void
        {
            if ($this->hasAttribute('is_output_suppressed') && $this->getAttribute('is_output_suppressed')) {
                return;
            }

            $compiler->addDebugInfo($this);

            $compiler
                ->write('yield ')
                ->string($this->getAttribute('data'))
                ->raw(";\n")
            ;
        }

        public function isBlank(): bool
        {
            if (ctype_space($this->getAttribute('data'))) {
                return true;
            }

            if (str_contains((string) $this, \chr(0xEF).\chr(0xBB).\chr(0xBF))) {
                $t = substr($this->getAttribute('data'), 3);
                if ('' === $t || ctype_space($t)) {
                    return true;
                }
            }

            return false;
        }
    }
}

namespace Shopware\PHPExtension\Twig\Node {
    use Shopware\PHPExtension\Twig\Attribute\YieldReady;

    #[YieldReady]
    final class TypeNode extends Node
    {
        /**
         * @internal
         */
        public function __construct(string $name, string $type, bool $optional, int $lineno)
        {
            parent::__construct([], ['name' => $name, 'type' => $type, 'optional' => $optional], $lineno);
        }
    }
}

namespace Shopware\PHPExtension\Twig\Node {
    use Shopware\PHPExtension\Twig\Attribute\YieldReady;
    use Shopware\PHPExtension\Twig\Compiler;

    #[YieldReady]
    class TypesNode extends Node
    {
        /**
         * @param array<string, array{type: string, optional: bool}> $types
         */
        public function __construct(array $types, int $lineno)
        {
            $nodes = [];
            foreach ($types as $name => $type) {
                $nodes[$name] = new TypeNode($name, $type['type'], $type['optional'], $lineno);
            }

            parent::__construct($nodes, ['mapping' => $types], $lineno);
        }

        /**
         * @return void
         */
        public function compile(Compiler $compiler)
        {
            // Don't compile anything.
        }
    }
}

namespace Shopware\PHPExtension\Twig\Node {
    use Shopware\PHPExtension\Twig\Attribute\YieldReady;
    use Shopware\PHPExtension\Twig\Compiler;

    #[YieldReady]
    class WithNode extends Node
    {
        public function __construct(Node $body, ?Node $variables, bool $only, int $lineno)
        {
            $nodes = ['body' => $body];
            if (null !== $variables) {
                $nodes['variables'] = $variables;
            }

            parent::__construct($nodes, ['only' => $only], $lineno);
        }

        public function compile(Compiler $compiler): void
        {
            $compiler->addDebugInfo($this);

            $parentContextName = $compiler->getVarName();

            $compiler->write(\sprintf("\$%s = \$context;\n", $parentContextName));

            if ($this->hasNode('variables')) {
                $node = $this->getNode('variables');
                $varsName = $compiler->getVarName();
                $compiler
                    ->write(\sprintf('$%s = ', $varsName))
                    ->subcompile($node)
                    ->raw(";\n")
                    ->write(\sprintf("if (!is_iterable(\$%s)) {\n", $varsName))
                    ->indent()
                    ->write("throw new RuntimeError('Variables passed to the \"with\" tag must be a mapping.', ")
                    ->repr($node->getTemplateLine())
                    ->raw(", \$this->getSourceContext());\n")
                    ->outdent()
                    ->write("}\n")
                    ->write(\sprintf("\$%s = CoreExtension::toArray(\$%s);\n", $varsName, $varsName))
                ;

                if ($this->getAttribute('only')) {
                    $compiler->write("\$context = [];\n");
                }

                // two statements: adding the globals in place copies the context once instead of twice
                $compiler
                    ->write(\sprintf("\$context = \$%s + \$context;\n", $varsName))
                    ->write("\$context += \$this->env->getGlobals();\n")
                ;
            }

            $compiler
                ->subcompile($this->getNode('body'))
                ->write(\sprintf("\$context = \$%s;\n", $parentContextName))
            ;
        }
    }
}

namespace Shopware\PHPExtension\Twig {
    use Shopware\PHPExtension\Twig\Node\Node;
    use Shopware\PHPExtension\Twig\NodeVisitor\NodeVisitorInterface;

    final class NodeTraverser
    {
        private $env;
        private $visitors = [];

        /**
         * @param NodeVisitorInterface[] $visitors
         */
        public function __construct(Environment $env, array $visitors = [])
        {
            $this->env = $env;
            foreach ($visitors as $visitor) {
                $this->addVisitor($visitor);
            }
        }

        public function addVisitor(NodeVisitorInterface $visitor): void
        {
            $this->visitors[$visitor->getPriority()][] = $visitor;
        }

        /**
         * Traverses a node and calls the registered visitors.
         */
        public function traverse(Node $node): Node
        {
            ksort($this->visitors);
            foreach ($this->visitors as $visitors) {
                foreach ($visitors as $visitor) {
                    $node = $this->traverseForVisitor($visitor, $node);
                }
            }

            return $node;
        }

        private function traverseForVisitor(NodeVisitorInterface $visitor, Node $node): ?Node
        {
            $node = $visitor->enterNode($node, $this->env);

            foreach ($node->getNodes() as $k => $n) {
                if (null !== $m = $this->traverseForVisitor($visitor, $n)) {
                    if ($m !== $n) {
                        $node->setNode($k, $m);
                    }
                } else {
                    $node->removeNode($k);
                }
            }

            return $visitor->leaveNode($node, $this->env);
        }
    }
}

namespace Shopware\PHPExtension\Twig\NodeVisitor {
    use Shopware\PHPExtension\Twig\Environment;
    use Shopware\PHPExtension\Twig\Node\Node;

    abstract class AbstractNodeVisitor implements NodeVisitorInterface
    {
        final public function enterNode(Node $node, Environment $env): Node
        {
            return $this->doEnterNode($node, $env);
        }

        final public function leaveNode(Node $node, Environment $env): ?Node
        {
            return $this->doLeaveNode($node, $env);
        }

        /**
         * Called before child nodes are visited.
         *
         * @return Node The modified node
         */
        abstract protected function doEnterNode(Node $node, Environment $env);

        /**
         * Called after child nodes are visited.
         *
         * @return Node|null The modified node or null if the node must be removed
         */
        abstract protected function doLeaveNode(Node $node, Environment $env);
    }
}

namespace Shopware\PHPExtension\Twig\NodeVisitor {
    use Shopware\PHPExtension\Twig\Environment;
    use Shopware\PHPExtension\Twig\Error\SyntaxError;
    use Shopware\PHPExtension\Twig\Node\BlockNode;
    use Shopware\PHPExtension\Twig\Node\BlockReferenceNode;
    use Shopware\PHPExtension\Twig\Node\ConfigNode;
    use Shopware\PHPExtension\Twig\Node\Expression\MacroReferenceExpression;
    use Shopware\PHPExtension\Twig\Node\MacroNode;
    use Shopware\PHPExtension\Twig\Node\ModuleNode;
    use Shopware\PHPExtension\Twig\Node\Node;
    use Shopware\PHPExtension\Twig\Node\NodeCaptureInterface;
    use Shopware\PHPExtension\Twig\Node\NodeOutputInterface;
    use Shopware\PHPExtension\Twig\Node\Nodes;
    use Shopware\PHPExtension\Twig\Node\TextNode;

    final class CorrectnessNodeVisitor implements NodeVisitorInterface
    {
        private ?\WeakMap $rootNodes = null;
        /**
         * @var array<string, true>
         */
        private array $reportedMacroCallSites = [];
        /**
         * Stack of the output-wrapping tags ("if", "for", "set", ...) currently open;
         * the top one is the nearest tag a "block" definition would be nested under.
         *
         * @var list<Node>
         */
        private array $tagStack = [];
        private bool $hasParent = false;
        private int $blockDepth = 0;
        private int $macroDepth = 0;
        private int $capturingNodeDepth = 0;
        private bool $hasExtends = false;

        public function enterNode(Node $node, Environment $env): Node
        {
            if ($node instanceof ModuleNode) {
                $this->enterModule($node);

                return $node;
            }

            $this->enterScope($node);

            if ($node instanceof ConfigNode) {
                $this->checkConfigTag($node);
            }

            if ($node instanceof MacroReferenceExpression) {
                $this->checkMacroCallParentheses($node);
            }

            if ($node instanceof BlockReferenceNode) {
                $this->checkBlockDefinitionNesting($node);
            }

            return $node;
        }

        public function leaveNode(Node $node, Environment $env): Node
        {
            if ($node instanceof ModuleNode) {
                $this->resetState();

                return $node;
            }

            $this->leaveScope($node);

            return $node;
        }

        public function getPriority(): int
        {
            return -255;
        }

        private function enterModule(ModuleNode $node): void
        {
            $this->resetState();
            $this->rootNodes = new \WeakMap();
            $this->hasParent = $node->hasNode('parent');

            foreach ($this->getRootNodes($node) as $n) {
                if ($this->hasParent && !$this->isEmptyOutputNode($n)) {
                    throw new SyntaxError('A template that extends another one cannot include content outside Twig blocks. Did you forget to put the content inside a {% block %} tag?', $n->getTemplateLine(), $n->getSourceContext());
                }
                $this->rootNodes[$n] = true;
            }
        }

        private function resetState(): void
        {
            $this->rootNodes = null;
            $this->reportedMacroCallSites = [];
            $this->tagStack = [];
            $this->hasParent = false;
            $this->blockDepth = 0;
            $this->macroDepth = 0;
            $this->capturingNodeDepth = 0;
            $this->hasExtends = false;
        }

        /**
         * @return iterable<Node>
         */
        private function getRootNodes(ModuleNode $node): iterable
        {
            $body = $node->getNode('body')->getNode('0');

            // Parser::subparse() does not wrap the parsed nodes when there is only one,
            // so $body can be a single "real" node instead of a Nodes container; in that
            // case it is the only root node and must not be iterated over its children.
            return $body instanceof Nodes || Node::class === $body::class ? $body : [$body];
        }

        private function enterScope(Node $node): void
        {
            if ($node instanceof NodeCaptureInterface) {
                ++$this->capturingNodeDepth;
            }

            if ($node instanceof BlockNode) {
                ++$this->blockDepth;
            } elseif ($node instanceof MacroNode) {
                ++$this->macroDepth;
            } elseif ($node->getNodeTag() && !$node instanceof BlockReferenceNode) {
                $this->tagStack[] = $node;
            }
        }

        private function leaveScope(Node $node): void
        {
            if ($node instanceof NodeCaptureInterface) {
                --$this->capturingNodeDepth;
            }

            if ($node instanceof BlockNode) {
                --$this->blockDepth;
            } elseif ($node instanceof MacroNode) {
                --$this->macroDepth;
            } elseif ($node->getNodeTag() && !$node instanceof BlockReferenceNode) {
                array_pop($this->tagStack);
            }
        }

        private function checkMacroCallParentheses(MacroReferenceExpression $node): void
        {
            if ($node->hasCallParentheses() || $node->isDefinedTestEnabled()) {
                return;
            }

            $sourceName = $node->getSourceContext()->getName();
            $line = $node->getTemplateLine();
            // A dynamic macro name is only known at runtime.
            $name = $node->getAttribute('name');

            // A single call site can be visited more than once: "??" reuses its left node,
            // while "?:" and the "default" filter put a clone of it in the compiled tree.
            $callSite = $sourceName."\0".$line."\0".$name;
            if (isset($this->reportedMacroCallSites[$callSite])) {
                return;
            }
            $this->reportedMacroCallSites[$callSite] = true;

            if (null === $name) {
                \Shopware\PHPExtension\Twig\Internal\Operations::deprecate('twig/twig', '3.29', 'Omitting parentheses when calling a macro is deprecated and will throw a SyntaxError in Twig 4.0; add parentheses after the macro name in "%s" at line %d.', $sourceName, $line);
            } else {
                \Shopware\PHPExtension\Twig\Internal\Operations::deprecate('twig/twig', '3.29', 'Omitting parentheses when calling the macro "%s" is deprecated and will throw a SyntaxError in Twig 4.0; add parentheses after the macro name in "%s" at line %d.', $name, $sourceName, $line);
            }
        }

        private function checkConfigTag(ConfigNode $node): void
        {
            if ('extends' === $node->getNodeTag()) {
                $this->checkExtendsTag($node);
            }

            if (!isset($this->rootNodes[$node])) {
                \Shopware\PHPExtension\Twig\Internal\Operations::deprecate('twig/twig', '3.28', 'Using the "%s" tag outside the root of a template is deprecated in %s at line %d.', $node->getNodeTag(), $node->getSourceContext()->getName(), $node->getTemplateLine());
            }
        }

        private function checkExtendsTag(ConfigNode $node): void
        {
            // "extends" inside a "block" or a "macro" has always been a hard error; keep it
            if ($this->blockDepth) {
                throw new SyntaxError('Cannot use "extend" in a block.', $node->getTemplateLine(), $node->getSourceContext());
            }
            if ($this->macroDepth) {
                throw new SyntaxError('Cannot use "extend" in a macro.', $node->getTemplateLine(), $node->getSourceContext());
            }
            if ($this->hasExtends) {
                throw new SyntaxError('Multiple extends tags are forbidden.', $node->getTemplateLine(), $node->getSourceContext());
            }

            $this->hasExtends = true;
        }

        private function checkBlockDefinitionNesting(BlockReferenceNode $node): void
        {
            // A "block" definition nested under an output-wrapping tag is registered globally
            // regardless of that tag, so the nesting is misleading. This only matters at the root
            // of a child template's body: once inside a block, a macro, an output capture, or in
            // a standalone template, the block is rendered in place and behaves like any other.
            if (!$this->hasParent || $this->blockDepth || $this->macroDepth || $this->capturingNodeDepth || !$this->tagStack) {
                return;
            }

            $tag = $this->tagStack[array_key_last($this->tagStack)];
            throw new SyntaxError(\sprintf('A "block" tag cannot be under a "%s" tag (line %d).', $tag->getNodeTag(), $tag->getTemplateLine()), $node->getTemplateLine(), $node->getSourceContext());
        }

        /**
         * Returns true if the node never outputs anything or if the output is empty.
         */
        private function isEmptyOutputNode(Node $node): bool
        {
            if ($node instanceof NodeCaptureInterface) {
                // a "block" tag in such a node will serve as a block definition AND be displayed in place as well
                return true;
            }

            // Can the text be considered "empty" (only whitespace)?
            if ($node instanceof TextNode) {
                return $node->isBlank();
            }

            if (!$node instanceof BlockReferenceNode && $node instanceof NodeOutputInterface) {
                return false;
            }

            foreach ($node as $n) {
                if (!$this->isEmptyOutputNode($n)) {
                    return false;
                }
            }

            return true;
        }
    }
}

namespace Shopware\PHPExtension\Twig\NodeVisitor {
    use Shopware\PHPExtension\Twig\Environment;
    use Shopware\PHPExtension\Twig\Extension\EscaperExtension;
    use Shopware\PHPExtension\Twig\Node\AutoEscapeNode;
    use Shopware\PHPExtension\Twig\Node\BlockNode;
    use Shopware\PHPExtension\Twig\Node\BlockReferenceNode;
    use Shopware\PHPExtension\Twig\Node\Expression\AbstractExpression;
    use Shopware\PHPExtension\Twig\Node\Expression\ConstantExpression;
    use Shopware\PHPExtension\Twig\Node\Expression\Filter\EscapeFilter;
    use Shopware\PHPExtension\Twig\Node\Expression\FilterExpression;
    use Shopware\PHPExtension\Twig\Node\Expression\OperatorEscapeInterface;
    use Shopware\PHPExtension\Twig\Node\MacroNode;
    use Shopware\PHPExtension\Twig\Node\ModuleNode;
    use Shopware\PHPExtension\Twig\Node\Node;
    use Shopware\PHPExtension\Twig\Node\Nodes;
    use Shopware\PHPExtension\Twig\Node\PrintNode;
    use Shopware\PHPExtension\Twig\NodeTraverser;

    final class EscaperNodeVisitor implements NodeVisitorInterface
    {
        private $statusStack = [];
        private $blocks = [];
        private $safeAnalysis;
        private $traverser;
        private $defaultStrategy = false;
        private bool $usesEscaper = false;

        public function __construct()
        {
            $this->safeAnalysis = new SafeAnalysisNodeVisitor();
        }

        public function enterNode(Node $node, Environment $env): Node
        {
            if ($node instanceof ModuleNode) {
                $this->defaultStrategy = false;
                if ($env->hasExtension(EscaperExtension::class) && $defaultStrategy = $env->getExtension(EscaperExtension::class)->getDefaultStrategy($node->getTemplateName())) {
                    $this->defaultStrategy = $defaultStrategy;
                }
                $node->setAttribute('strategy', \is_string($this->defaultStrategy) ? $this->defaultStrategy : false);
                $this->blocks = [];
                $this->statusStack = $node->hasAttribute('autoescape') ? [$node->getAttribute('autoescape')] : [];
                $this->usesEscaper = false;
            } elseif ($node instanceof AutoEscapeNode) {
                $this->statusStack[] = $node->getAttribute('value');
            } elseif ($node instanceof BlockNode) {
                $this->statusStack[] = $this->blocks[$node->getAttribute('name')] ?? ($node->hasAttribute('autoescape') ? $node->getAttribute('autoescape') : $this->needEscaping());
            } elseif ($node instanceof MacroNode) {
                $this->statusStack[] = $node->hasAttribute('autoescape') ? $node->getAttribute('autoescape') : $this->needEscaping();
            }

            return $node;
        }

        public function leaveNode(Node $node, Environment $env): ?Node
        {
            if ($node instanceof ModuleNode) {
                $node->setAttribute('escaper', $this->usesEscaper);
                $this->defaultStrategy = false;
                $this->blocks = [];
            } elseif ($node instanceof FilterExpression) {
                if ($node instanceof EscapeFilter) {
                    $this->useTemplateEscaper($node);
                }

                return $this->preEscapeFilterNode($node, $env);
            } elseif ($node instanceof PrintNode && false !== $type = $this->needEscaping()) {
                $expression = $node->getNode('expr');
                if ($expression instanceof OperatorEscapeInterface) {
                    $this->escapeConditional($expression, $env, $type);
                } else {
                    $node->setNode('expr', $this->escapeExpression($expression, $env, $type));
                }

                return $node;
            }

            if ($node instanceof AutoEscapeNode || $node instanceof BlockNode || $node instanceof MacroNode) {
                array_pop($this->statusStack);
            } elseif ($node instanceof BlockReferenceNode) {
                $this->blocks[$node->getAttribute('name')] = $this->needEscaping();
            }

            return $node;
        }

        /**
         * @param AbstractExpression&OperatorEscapeInterface $expression
         */
        private function escapeConditional($expression, Environment $env, string $type): void
        {
            foreach ($expression->getOperandNamesToEscape() as $name) {
                /** @var AbstractExpression $operand */
                $operand = $expression->getNode($name);
                if ($operand instanceof OperatorEscapeInterface) {
                    $this->escapeConditional($operand, $env, $type);
                } else {
                    $expression->setNode($name, $this->escapeExpression($operand, $env, $type));
                }
            }
        }

        private function escapeExpression(AbstractExpression $expression, Environment $env, string $type): AbstractExpression
        {
            return $this->isSafeFor($type, $expression, $env) ? $expression : $this->getEscaperFilter($env, $type, $expression);
        }

        private function preEscapeFilterNode(FilterExpression $filter, Environment $env): FilterExpression
        {
            if ($filter->hasAttribute('twig_callable')) {
                $type = $filter->getAttribute('twig_callable')->getPreEscape();
            } else {
                // legacy
                $name = $filter->getNode('filter', false)->getAttribute('value');
                $type = $env->getFilter($name)->getPreEscape();
            }

            if (null === $type) {
                return $filter;
            }

            /** @var AbstractExpression $node */
            $node = $filter->getNode('node');
            if ($this->isSafeFor($type, $node, $env)) {
                return $filter;
            }

            $filter->setNode('node', $this->getEscaperFilter($env, $type, $node));

            return $filter;
        }

        private function isSafeFor(string $type, AbstractExpression $expression, Environment $env): bool
        {
            $safe = $this->safeAnalysis->getSafe($expression);

            if (!$safe) {
                if (null === $this->traverser) {
                    $this->traverser = new NodeTraverser($env, [$this->safeAnalysis]);
                }

                $this->traverser->traverse($expression);
                $safe = $this->safeAnalysis->getSafe($expression);
            }

            return \in_array($type, $safe, true) || \in_array('all', $safe, true);
        }

        /**
         * @return string|false
         */
        private function needEscaping(): string|bool
        {
            if (\count($this->statusStack)) {
                return $this->statusStack[\count($this->statusStack) - 1];
            }

            return $this->defaultStrategy ?: false;
        }

        private function getEscaperFilter(Environment $env, string $type, AbstractExpression $node): FilterExpression
        {
            $line = $node->getTemplateLine();
            $filter = $env->getFilter('escape');
            $args = new Nodes([new ConstantExpression($type, $line), new ConstantExpression(null, $line), new ConstantExpression(true, $line)]);
            $class = $filter->getNodeClass();
            $expression = new $class($node, $filter, $args, $line);

            if ($expression instanceof EscapeFilter) {
                $this->useTemplateEscaper($expression);
            }

            return $expression;
        }

        private function useTemplateEscaper(EscapeFilter $filter): void
        {
            $filter->setAttribute('template_escaper', true);
            $this->usesEscaper = true;
        }

        public function getPriority(): int
        {
            return 0;
        }
    }
}

namespace Shopware\PHPExtension\Twig\NodeVisitor {
    use Shopware\PHPExtension\Twig\Environment;
    use Shopware\PHPExtension\Twig\Node\Node;

    interface NodeVisitorInterface
    {
        /**
         * Called before child nodes are visited.
         *
         * @return Node The modified node
         */
        public function enterNode(Node $node, Environment $env): Node;

        /**
         * Called after child nodes are visited.
         *
         * @return Node|null The modified node or null if the node must be removed
         */
        public function leaveNode(Node $node, Environment $env): ?Node;

        /**
         * Returns the priority for this visitor.
         *
         * Priority should be between -10 and 10 (0 is the default).
         *
         * @return int The priority level
         */
        public function getPriority();
    }
}

namespace Shopware\PHPExtension\Twig\NodeVisitor {
    use Shopware\PHPExtension\Twig\Environment;
    use Shopware\PHPExtension\Twig\Node\BlockReferenceNode;
    use Shopware\PHPExtension\Twig\Node\Expression\AssignNameExpression;
    use Shopware\PHPExtension\Twig\Node\Expression\BlockReferenceExpression;
    use Shopware\PHPExtension\Twig\Node\Expression\ConstantExpression;
    use Shopware\PHPExtension\Twig\Node\Expression\FunctionExpression;
    use Shopware\PHPExtension\Twig\Node\Expression\GetAttrExpression;
    use Shopware\PHPExtension\Twig\Node\Expression\ParentExpression;
    use Shopware\PHPExtension\Twig\Node\Expression\Variable\ContextVariable;
    use Shopware\PHPExtension\Twig\Node\ForNode;
    use Shopware\PHPExtension\Twig\Node\IncludeNode;
    use Shopware\PHPExtension\Twig\Node\Node;
    use Shopware\PHPExtension\Twig\Node\PrintNode;
    use Shopware\PHPExtension\Twig\Node\TextNode;
    use Shopware\PHPExtension\Twig\Node\WithNode;

    final class OptimizerNodeVisitor implements NodeVisitorInterface
    {
        public const OPTIMIZE_ALL = -1;
        public const OPTIMIZE_NONE = 0;
        public const OPTIMIZE_FOR = 2;
        public const OPTIMIZE_RAW_FILTER = 4;
        public const OPTIMIZE_TEXT_NODES = 8;

        private $loops = [];
        private $loopsTargets = [];
        /** @var list<array{Node, list<ForNode>, list<string>}> */
        private array $suspendedScopes = [];
        /** @var list<Node> */
        private array $isolatedBodies = [];

        /**
         * @param int $optimizers The optimizer mode
         */
        public function __construct(
            private int $optimizers = -1,
        ) {
            if ($optimizers > (self::OPTIMIZE_FOR | self::OPTIMIZE_RAW_FILTER | self::OPTIMIZE_TEXT_NODES)) {
                throw new \InvalidArgumentException(\sprintf('Optimizer mode "%s" is not valid.', $optimizers));
            }

            if (-1 !== $optimizers && self::OPTIMIZE_RAW_FILTER === (self::OPTIMIZE_RAW_FILTER & $optimizers)) {
                \Shopware\PHPExtension\Twig\Internal\Operations::deprecate('twig/twig', '3.11', 'The "Shopware\PHPExtension\Twig\NodeVisitor\OptimizerNodeVisitor::OPTIMIZE_RAW_FILTER" option is deprecated and does nothing.');
            }

            if (-1 !== $optimizers && self::OPTIMIZE_TEXT_NODES === (self::OPTIMIZE_TEXT_NODES & $optimizers)) {
                \Shopware\PHPExtension\Twig\Internal\Operations::deprecate('twig/twig', '3.12', 'The "Shopware\PHPExtension\Twig\NodeVisitor\OptimizerNodeVisitor::OPTIMIZE_TEXT_NODES" option is deprecated and does nothing.');
            }
        }

        public function enterNode(Node $node, Environment $env): Node
        {
            if (self::OPTIMIZE_FOR === (self::OPTIMIZE_FOR & $this->optimizers)) {
                $this->enterOptimizeFor($node);
            }

            return $node;
        }

        public function leaveNode(Node $node, Environment $env): ?Node
        {
            if (self::OPTIMIZE_FOR === (self::OPTIMIZE_FOR & $this->optimizers)) {
                $this->leaveOptimizeFor($node);
            }

            $node = $this->optimizePrintNode($node);

            return $node;
        }

        /**
         * Optimizes print nodes.
         *
         * It replaces:
         *
         *   * "echo $this->render(Parent)Block()" with "$this->display(Parent)Block()"
         */
        private function optimizePrintNode(Node $node): Node
        {
            if (!$node instanceof PrintNode) {
                return $node;
            }

            $exprNode = $node->getNode('expr');

            if ($exprNode instanceof ConstantExpression && \is_string($exprNode->getAttribute('value'))) {
                return new TextNode($exprNode->getAttribute('value'), $exprNode->getTemplateLine());
            }

            if (
                $exprNode instanceof BlockReferenceExpression
                || $exprNode instanceof ParentExpression
            ) {
                $exprNode->setAttribute('output', true);

                return $exprNode;
            }

            return $node;
        }

        /**
         * Optimizes "for" tag by removing the "loop" variable creation whenever possible.
         */
        private function enterOptimizeFor(Node $node): void
        {
            // the body of a "with" tag with "only" has no access to the loops around it
            if ($this->isolatedBodies && $node === $this->isolatedBodies[0]) {
                array_shift($this->isolatedBodies);
                $this->suspendScope($node, [], []);
            }

            if ($node instanceof WithNode && $node->getAttribute('only') && $node->hasNode('variables')) {
                array_unshift($this->isolatedBodies, $node->getNode('body'));
            }

            if ($node instanceof ForNode) {
                // disable the loop variable by default
                $node->setAttribute('with_loop', false);
                array_unshift($this->loops, $node);
                array_unshift($this->loopsTargets, $node->getNode('value_target')->getAttribute('name'));
                array_unshift($this->loopsTargets, $node->getNode('key_target')->getAttribute('name'));

                return;
            }

            if ($this->loops && $node === $this->loops[0]->getNode('seq')) {
                // the sequence of a loop is evaluated in the scope enclosing the loop
                $this->suspendScope($node, \array_slice($this->loops, 1), \array_slice($this->loopsTargets, 2));
            } elseif ($this->loops && $this->loops[0]->hasNode('else') && $node === $this->loops[0]->getNode('else')) {
                // the targets of a loop are not defined in its "else" clause
                $this->suspendScope($node, $this->loops, \array_slice($this->loopsTargets, 2));
            }

            if (!$this->loops) {
                // we are outside a loop
                return;
            }

            // when do we need to add the loop variable back?

            // the loop variable is referenced for the current loop
            if ($node instanceof ContextVariable && 'loop' === $node->getAttribute('name')) {
                $node->setAttribute('always_defined', true);
                $this->addLoopToCurrent();
            }

            // the loop variables can be read from the whole context
            elseif ($node instanceof ContextVariable
                && '_context' === $node->getAttribute('name')
                && !$node instanceof AssignNameExpression
                && !$node->isDefinedTestEnabled()
            ) {
                $this->addLoopToAll();
            }

            // optimize access to loop targets
            elseif ($node instanceof ContextVariable && \in_array($node->getAttribute('name'), $this->loopsTargets, true)) {
                $node->setAttribute('always_defined', true);
            }

            // block reference
            elseif ($node instanceof BlockReferenceNode || $node instanceof BlockReferenceExpression) {
                $this->addLoopToAll();
            }

            // include without the only attribute
            elseif ($node instanceof IncludeNode && !$node->getAttribute('only')) {
                $this->addLoopToAll();
            }

            // include function without the with_context=false parameter
            elseif ($node instanceof FunctionExpression
                && 'include' === $node->getAttribute('name')
                && (!$node->getNode('arguments')->hasNode('with_context')
                     || !$node->getNode('arguments')->getNode('with_context') instanceof ConstantExpression
                     || false !== $node->getNode('arguments')->getNode('with_context')->getAttribute('value')
                )
            ) {
                $this->addLoopToAll();
            } elseif ($node instanceof ParentExpression) {
                $this->addLoopToAll();
            }

            // the loop variable is referenced via an attribute
            elseif ($node instanceof GetAttrExpression
                && (!$node->getNode('attribute') instanceof ConstantExpression
                    || 'parent' === $node->getNode('attribute')->getAttribute('value')
                )
                && (true === $this->loops[0]->getAttribute('with_loop')
                 || ($node->getNode('node') instanceof ContextVariable
                     && 'loop' === $node->getNode('node')->getAttribute('name')
                 )
                )
            ) {
                $this->addLoopToAll();
            }
        }

        /**
         * Optimizes "for" tag by removing the "loop" variable creation whenever possible.
         */
        private function leaveOptimizeFor(Node $node): void
        {
            if ($node instanceof ForNode) {
                array_shift($this->loops);
                array_shift($this->loopsTargets);
                array_shift($this->loopsTargets);
            }

            if ($this->suspendedScopes && $node === $this->suspendedScopes[0][0]) {
                [, $this->loops, $this->loopsTargets] = array_shift($this->suspendedScopes);
            }
        }

        /**
         * Replaces the loops and their targets until the given node is left.
         *
         * @param list<ForNode> $loops
         * @param list<string>  $loopsTargets
         */
        private function suspendScope(Node $node, array $loops, array $loopsTargets): void
        {
            array_unshift($this->suspendedScopes, [$node, $this->loops, $this->loopsTargets]);
            $this->loops = $loops;
            $this->loopsTargets = $loopsTargets;
        }

        private function addLoopToCurrent(): void
        {
            $this->loops[0]->setAttribute('with_loop', true);
        }

        private function addLoopToAll(): void
        {
            foreach ($this->loops as $loop) {
                $loop->setAttribute('with_loop', true);
            }
        }

        public function getPriority(): int
        {
            return 255;
        }
    }
}

namespace Shopware\PHPExtension\Twig\NodeVisitor {
    use Shopware\PHPExtension\Twig\Environment;
    use Shopware\PHPExtension\Twig\Node\Expression\BlockReferenceExpression;
    use Shopware\PHPExtension\Twig\Node\Expression\ConstantExpression;
    use Shopware\PHPExtension\Twig\Node\Expression\FilterExpression;
    use Shopware\PHPExtension\Twig\Node\Expression\FunctionExpression;
    use Shopware\PHPExtension\Twig\Node\Expression\MacroReferenceExpression;
    use Shopware\PHPExtension\Twig\Node\Expression\MethodCallExpression;
    use Shopware\PHPExtension\Twig\Node\Expression\OperatorEscapeInterface;
    use Shopware\PHPExtension\Twig\Node\Expression\ParentExpression;
    use Shopware\PHPExtension\Twig\Node\Node;

    final class SafeAnalysisNodeVisitor implements NodeVisitorInterface
    {
        /**
         * @var \WeakMap<Node, array>
         */
        private \WeakMap $data;

        public function __construct()
        {
            $this->data = new \WeakMap();
        }

        /**
         * @return array
         */
        public function getSafe(Node $node)
        {
            $safe = $this->data[$node] ?? [];

            if (\in_array('html_attr', $safe, true)) {
                $safe[] = 'html';
                $safe[] = 'html_attr_relaxed';
            }

            if (\in_array('html_attr_relaxed', $safe, true)) {
                $safe[] = 'html';
            }

            return $safe;
        }

        private function setSafe(Node $node, array $safe): void
        {
            $this->data[$node] = $safe;
        }

        public function enterNode(Node $node, Environment $env): Node
        {
            return $node;
        }

        public function leaveNode(Node $node, Environment $env): ?Node
        {
            if ($node instanceof ConstantExpression) {
                // constants are marked safe for all
                $this->setSafe($node, ['all']);
            } elseif ($node instanceof BlockReferenceExpression) {
                // blocks are safe by definition
                $this->setSafe($node, ['all']);
            } elseif ($node instanceof ParentExpression) {
                // parent block is safe by definition
                $this->setSafe($node, ['all']);
            } elseif ($node instanceof OperatorEscapeInterface) {
                // intersect safeness of operands
                $operands = $node->getOperandNamesToEscape();
                if (2 < \count($operands)) {
                    throw new \LogicException(\sprintf('Operators with more than 2 operands are not supported yet, got %d.', \count($operands)));
                } elseif (2 === \count($operands)) {
                    $safe = $this->intersectSafe($this->getSafe($node->getNode($operands[0])), $this->getSafe($node->getNode($operands[1])));
                    $this->setSafe($node, $safe);
                }
            } elseif ($node instanceof FilterExpression) {
                // filter expression is safe when the filter is safe
                if ($node->hasAttribute('twig_callable')) {
                    $filter = $node->getAttribute('twig_callable');
                } else {
                    // legacy
                    $filter = $env->getFilter($node->getAttribute('name'));
                }

                if ($filter) {
                    $safe = $filter->getSafe($node->getNode('arguments'));
                    if (null === $safe) {
                        \Shopware\PHPExtension\Twig\Internal\Operations::deprecate('twig/twig', '3.16', 'The "%s::getSafe()" method should not return "null" anymore, return "[]" instead.', $filter::class);
                        $safe = [];
                    }

                    if (!$safe) {
                        $safe = $this->intersectSafe($this->getSafe($node->getNode('node')), $filter->getPreservesSafety());
                    }
                    $this->setSafe($node, $safe);
                }
            } elseif ($node instanceof FunctionExpression) {
                // function expression is safe when the function is safe
                if ($node->hasAttribute('twig_callable')) {
                    $function = $node->getAttribute('twig_callable');
                } else {
                    // legacy
                    $function = $env->getFunction($node->getAttribute('name'));
                }

                if ($function) {
                    $safe = $function->getSafe($node->getNode('arguments'));
                    if (null === $safe) {
                        \Shopware\PHPExtension\Twig\Internal\Operations::deprecate('twig/twig', '3.16', 'The "%s::getSafe()" method should not return "null" anymore, return "[]" instead.', $function::class);
                        $safe = [];
                    }
                    $this->setSafe($node, $safe);
                }
            } elseif ($node instanceof MethodCallExpression || $node instanceof MacroReferenceExpression) {
                // all macro calls are safe
                $this->setSafe($node, ['all']);
            }

            return $node;
        }

        private function intersectSafe(array $a, array $b): array
        {
            if (!$a || !$b) {
                return [];
            }

            if (\in_array('all', $a, true)) {
                return $b;
            }

            if (\in_array('all', $b, true)) {
                return $a;
            }

            return array_intersect($a, $b);
        }

        public function getPriority(): int
        {
            return 0;
        }
    }
}

namespace Shopware\PHPExtension\Twig\NodeVisitor {
    use Shopware\PHPExtension\Twig\Environment;
    use Shopware\PHPExtension\Twig\Node\CheckSecurityCallNode;
    use Shopware\PHPExtension\Twig\Node\CheckSecurityNode;
    use Shopware\PHPExtension\Twig\Node\CheckToStringNode;
    use Shopware\PHPExtension\Twig\Node\CoercesChildrenToStringInterface;
    use Shopware\PHPExtension\Twig\Node\Expression\ArrayExpression;
    use Shopware\PHPExtension\Twig\Node\Expression\Binary\AbstractBinary;
    use Shopware\PHPExtension\Twig\Node\Expression\Binary\ObjectDestructuringSetBinary;
    use Shopware\PHPExtension\Twig\Node\Expression\Binary\RangeBinary;
    use Shopware\PHPExtension\Twig\Node\Expression\Binary\SequenceDestructuringSetBinary;
    use Shopware\PHPExtension\Twig\Node\Expression\Binary\SetBinary;
    use Shopware\PHPExtension\Twig\Node\Expression\CoalescedValueExpression;
    use Shopware\PHPExtension\Twig\Node\Expression\FilterExpression;
    use Shopware\PHPExtension\Twig\Node\Expression\FunctionExpression;
    use Shopware\PHPExtension\Twig\Node\Expression\GetAttrExpression;
    use Shopware\PHPExtension\Twig\Node\Expression\OperatorEscapeInterface;
    use Shopware\PHPExtension\Twig\Node\Expression\ReturnBoolInterface;
    use Shopware\PHPExtension\Twig\Node\Expression\ReturnStringInterface;
    use Shopware\PHPExtension\Twig\Node\Expression\TestExpression;
    use Shopware\PHPExtension\Twig\Node\Expression\Unary\AbstractUnary;
    use Shopware\PHPExtension\Twig\Node\Expression\Unary\SpreadUnary;
    use Shopware\PHPExtension\Twig\Node\Expression\Variable\ContextVariable;
    use Shopware\PHPExtension\Twig\Node\ModuleNode;
    use Shopware\PHPExtension\Twig\Node\Node;
    use Shopware\PHPExtension\Twig\Node\Nodes;
    use Shopware\PHPExtension\Twig\TokenParser\TokenParserInterface;
    use Shopware\PHPExtension\Twig\TwigCallableInterface;
    use Shopware\PHPExtension\Twig\Util\CallableParameters;

    final class SandboxNodeVisitor implements NodeVisitorInterface
    {
        private $inAModule = false;
        /** @var array<string, int> */
        private $tags;
        /** @var array<string, int> */
        private $filters;
        /** @var array<string, int> */
        private $functions;
        /** @var array<string, int> */
        private $tests;

        public function enterNode(Node $node, Environment $env): Node
        {
            if ($node instanceof ModuleNode) {
                $this->inAModule = true;
                $this->tags = [];
                $this->filters = [];
                $this->functions = [];
                $this->tests = [];
            } elseif ($this->inAModule) {
                // look for tags
                if ($node->getNodeTag() && !isset($this->tags[$node->getNodeTag()]) && !$this->isTagAlwaysAllowedInSandbox($env, $node->getNodeTag())) {
                    $this->tags[$node->getNodeTag()] = $node->getTemplateLine();
                }

                // look for filters
                if ($node instanceof FilterExpression && !isset($this->filters[$name = $node->getAttribute('name')]) && !$this->isFilterAlwaysAllowedInSandbox($env, $node)) {
                    $this->filters[$name] = $node->getTemplateLine();
                }

                // look for functions
                if ($node instanceof FunctionExpression && !isset($this->functions[$name = $node->getAttribute('name')]) && !$this->isFunctionAlwaysAllowedInSandbox($env, $node)) {
                    $this->functions[$name] = $node->getTemplateLine();
                }

                // look for tests
                if ($node instanceof TestExpression && !isset($this->tests[$name = $node->getAttribute('name')]) && !$this->isTestAlwaysAllowedInSandbox($env, $node)) {
                    $this->tests[$name] = $node->getTemplateLine();
                }

                // look for functions whose parser callable replaced the FunctionExpression
                // with a specialized node (e.g. `parent`, `block`, `attribute`); the
                // original function name was stashed by FunctionExpressionParser.
                if ($node->hasAttribute('sandboxed_function_name')) {
                    $name = $node->getAttribute('sandboxed_function_name');
                    if (!isset($this->functions[$name]) && !$this->isSandboxedFunctionAlwaysAllowedInSandbox($env, $node, $name)) {
                        $this->functions[$name] = $node->getTemplateLine();
                    }
                }

                // the .. operator is equivalent to the range() function
                if ($node instanceof RangeBinary && !isset($this->functions['range']) && !$this->isFunctionNameAlwaysAllowedInSandbox($env, 'range')) {
                    $this->functions['range'] = $node->getTemplateLine();
                }
            }

            // wrap children that the node itself will string-coerce at runtime;
            // applies to ModuleNode (`parent` slot for {% extends %}) too
            if ($this->inAModule && $node instanceof CoercesChildrenToStringInterface) {
                $params = CallableParameters::fromNode($node, $env);
                foreach ($node->getStringCoercedChildNames() as $childName) {
                    // For Filter/Function/Test calls, consult the PHP callable
                    // signature: skip wrapping arguments whose param type cannot
                    // implicitly string-coerce (e.g. `int`, a `final` value object).
                    if (null !== $params && 'arguments' === $childName) {
                        $this->wrapArguments($node, $params);

                        continue;
                    }
                    if (null !== $params && 'node' === $childName && ($node instanceof FilterExpression || $node instanceof TestExpression)) {
                        // The filter's or test's input value maps to the first PHP parameter.
                        if (isset($params[0]) && CallableParameters::isStringCoercionSafe($params[0]->getType(), $params[0]->getDeclaringClass())) {
                            continue;
                        }
                    }
                    $this->wrapNode($node, $childName);
                }
            }

            return $node;
        }

        public function leaveNode(Node $node, Environment $env): ?Node
        {
            if ($node instanceof ModuleNode) {
                $this->inAModule = false;

                $node->setNode('constructor_start', new Nodes([new CheckSecurityCallNode(), $node->getNode('constructor_start')]));
                $node->setNode('class_end', new Nodes([new CheckSecurityNode($this->filters, $this->tags, $this->functions, $this->tests), $node->getNode('class_end')]));
            }

            return $node;
        }

        /**
         * Wraps each entry in the `arguments` slot only when the corresponding
         * PHP parameter type can implicitly string-coerce.
         *
         * @param list<\ReflectionParameter> $params parameters relative to the
         *                                           first template argument (for
         *                                           filters and tests: starting
         *                                           after the `node`/input
         *                                           parameter)
         */
        private function wrapArguments(Node $node, array $params): void
        {
            $arguments = $node->getNode('arguments');
            if (!$arguments instanceof Nodes && !$arguments instanceof ArrayExpression) {
                $this->wrapNode($node, 'arguments');

                return;
            }

            // Filters and tests pass their input value (`node`) as the first PHP
            // param, so their template arguments start at offset 1.
            $positional = \array_slice($params, $node->hasNode('node') ? 1 : 0);
            $variadic = null;
            $byName = [];
            foreach ($positional as $p) {
                if ($p->isVariadic()) {
                    $variadic = $p;
                    break;
                }
                $byName[$this->normalizeName($p->getName())] ??= $p;
            }

            $positionalIdx = 0;
            foreach ($arguments as $key => $argument) {
                if (\is_int($key) && $argument instanceof SpreadUnary) {
                    // A spread can fill any parameter from its position on, so the
                    // check is skipped only when all of them have a safe type.
                    $remaining = \array_slice($positional, $positionalIdx);
                    $safe = [] !== $remaining;
                    foreach ($remaining as $param) {
                        if (!CallableParameters::isStringCoercionSafe($param->getType(), $param->getDeclaringClass())) {
                            $safe = false;
                            break;
                        }
                    }
                    if (!$safe) {
                        $this->wrapNode($arguments, (string) $key);
                    }
                    $positionalIdx = \count($positional);

                    continue;
                }

                if (\is_int($key)) {
                    $param = $positional[$positionalIdx] ?? $variadic;
                    if (null !== $param && !$param->isVariadic()) {
                        ++$positionalIdx;
                    }
                } else {
                    $param = $byName[$this->normalizeName($key)] ?? $variadic;
                }

                if (null !== $param && CallableParameters::isStringCoercionSafe($param->getType(), $param->getDeclaringClass())) {
                    continue;
                }
                $this->wrapNode($arguments, (string) $key);
            }
        }

        private function normalizeName(string $name): string
        {
            return strtolower(str_replace('_', '', $name));
        }

        private function wrapNode(Node $node, string $name): void
        {
            $expr = $node->getNode($name);
            // `_self` is internal: it compiles to `$this->getTemplateName()` and is always a string
            if ($expr instanceof ContextVariable && '_self' === $expr->getAttribute('name')) {
                return;
            }
            if (($expr instanceof ContextVariable || $expr instanceof GetAttrExpression || $expr instanceof CoalescedValueExpression) && !$expr->isGenerator()) {
                $node->setNode($name, new CheckToStringNode($expr));
            } elseif ($expr instanceof SpreadUnary) {
                $expr->setNode('node', new CheckToStringNode($expr->getNode('node'), true));
            } elseif ($expr instanceof ArrayExpression || $expr instanceof Nodes) {
                foreach ($expr as $name => $_) {
                    $this->wrapNode($expr, $name);
                }
            } elseif ($expr instanceof OperatorEscapeInterface) {
                foreach ($expr->getOperandNamesToEscape() as $operandName) {
                    $this->wrapNode($expr, $operandName);
                }
            } elseif ($expr instanceof FilterExpression || $expr instanceof FunctionExpression || $expr instanceof TestExpression || $expr instanceof SetBinary || $expr instanceof SequenceDestructuringSetBinary || $expr instanceof ObjectDestructuringSetBinary) {
                $node->setNode($name, new CheckToStringNode($expr));
            } elseif (($expr instanceof AbstractBinary || $expr instanceof AbstractUnary) && !$expr instanceof ReturnBoolInterface && !$expr instanceof ReturnStringInterface) {
                // the result of an operator can hold its operands, like the arrays of an array union
                $node->setNode($name, new CheckToStringNode($expr));
            }
        }

        private function isTagAlwaysAllowedInSandbox(Environment $env, string $name): bool
        {
            if (null === $parser = $env->getTokenParser($name)) {
                return false;
            }

            return self::isAlwaysAllowedInSandbox($parser);
        }

        private function isFilterAlwaysAllowedInSandbox(Environment $env, FilterExpression $node): bool
        {
            if ($node->hasAttribute('twig_callable')) {
                $filter = $node->getAttribute('twig_callable');
            } elseif (null === $filter = $env->getFilter($node->getAttribute('name'))) {
                return false;
            }

            return self::isAlwaysAllowedInSandbox($filter);
        }

        private function isFunctionAlwaysAllowedInSandbox(Environment $env, FunctionExpression $node): bool
        {
            if ($node->hasAttribute('twig_callable')) {
                $function = $node->getAttribute('twig_callable');
            } elseif (null === $function = $env->getFunction($node->getAttribute('name'))) {
                return false;
            }

            return self::isAlwaysAllowedInSandbox($function);
        }

        private function isTestAlwaysAllowedInSandbox(Environment $env, TestExpression $node): bool
        {
            if ($node->hasAttribute('twig_callable')) {
                $test = $node->getAttribute('twig_callable');
            } elseif (null === $test = $env->getTest($node->getAttribute('name'))) {
                return false;
            }

            return self::isAlwaysAllowedInSandbox($test);
        }

        private function isSandboxedFunctionAlwaysAllowedInSandbox(Environment $env, Node $node, string $name): bool
        {
            if ($node->hasAttribute('sandboxed_function')) {
                $function = $node->getAttribute('sandboxed_function');
            } elseif (null === $function = $env->getFunction($name)) {
                return false;
            }

            return self::isAlwaysAllowedInSandbox($function);
        }

        private function isFunctionNameAlwaysAllowedInSandbox(Environment $env, string $name): bool
        {
            if (null === $function = $env->getFunction($name)) {
                return false;
            }

            return self::isAlwaysAllowedInSandbox($function);
        }

        /**
         * @param TwigCallableInterface|TokenParserInterface $subject
         */
        private static function isAlwaysAllowedInSandbox($subject): bool
        {
            if (method_exists($subject, 'isAlwaysAllowedInSandbox')) {
                return $subject->isAlwaysAllowedInSandbox();
            }

            $interface = $subject instanceof TokenParserInterface ? TokenParserInterface::class : TwigCallableInterface::class;
            \Shopware\PHPExtension\Twig\Internal\Operations::deprecate('twig/twig', '3.28', 'Not implementing the "isAlwaysAllowedInSandbox()" method in "%s" is deprecated. This method will be part of the "%s" interface in 4.0.', $subject::class, $interface);

            return false;
        }

        public function getPriority(): int
        {
            return 0;
        }
    }
}

namespace Shopware\PHPExtension\Twig\NodeVisitor {
    use Shopware\PHPExtension\Twig\Attribute\YieldReady;
    use Shopware\PHPExtension\Twig\Environment;
    use Shopware\PHPExtension\Twig\Node\Expression\AbstractExpression;
    use Shopware\PHPExtension\Twig\Node\Node;

    final class YieldNotReadyNodeVisitor implements NodeVisitorInterface
    {
        private $yieldReadyNodes = [];

        public function __construct(
            private bool $useYield,
        ) {
        }

        public function enterNode(Node $node, Environment $env): Node
        {
            $class = $node::class;

            if ($node instanceof AbstractExpression || isset($this->yieldReadyNodes[$class])) {
                return $node;
            }

            if (!$this->yieldReadyNodes[$class] = (bool) (new \ReflectionClass($class))->getAttributes(YieldReady::class)) {
                if ($this->useYield) {
                    throw new \LogicException(\sprintf('You cannot enable the "use_yield" option of Twig as node "%s" is not marked as ready for it; please make it ready and then flag it with the #[\Shopware\PHPExtension\Twig\Attribute\YieldReady] attribute.', $class));
                }

                \Shopware\PHPExtension\Twig\Internal\Operations::deprecate('twig/twig', '3.9', 'Twig node "%s" is not marked as ready for using "yield" instead of "echo"; please make it ready and then flag it with the #[\Shopware\PHPExtension\Twig\Attribute\YieldReady] attribute.', $class);
            }

            return $node;
        }

        public function leaveNode(Node $node, Environment $env): ?Node
        {
            return $node;
        }

        public function getPriority(): int
        {
            return 255;
        }
    }
}

namespace Shopware\PHPExtension\Twig {
    use Shopware\PHPExtension\Twig\ExpressionParser\PrecedenceChange;

    class OperatorPrecedenceChange extends PrecedenceChange
    {
        public function __construct(
            private string $package,
            private string $version,
            private int $newPrecedence,
        ) {
            \Shopware\PHPExtension\Twig\Internal\Operations::deprecate('twig/twig', '3.21', 'The "%s" class is deprecated since Twig 3.21. Use "%s" instead.', self::class, PrecedenceChange::class);

            parent::__construct($package, $version, $newPrecedence);
        }
    }
}

namespace Shopware\PHPExtension\Twig {
    use Shopware\PHPExtension\Twig\Error\SyntaxError;
    use Shopware\PHPExtension\Twig\ExpressionParser\ExpressionParserInterface;
    use Shopware\PHPExtension\Twig\ExpressionParser\ExpressionParsers;
    use Shopware\PHPExtension\Twig\ExpressionParser\ExpressionParserType;
    use Shopware\PHPExtension\Twig\ExpressionParser\InfixExpressionParserInterface;
    use Shopware\PHPExtension\Twig\ExpressionParser\Prefix\LiteralExpressionParser;
    use Shopware\PHPExtension\Twig\ExpressionParser\PrefixExpressionParserInterface;
    use Shopware\PHPExtension\Twig\Node\BlockNode;
    use Shopware\PHPExtension\Twig\Node\BlockReferenceNode;
    use Shopware\PHPExtension\Twig\Node\BodyNode;
    use Shopware\PHPExtension\Twig\Node\EmptyNode;
    use Shopware\PHPExtension\Twig\Node\Expression\AbstractExpression;
    use Shopware\PHPExtension\Twig\Node\Expression\Variable\AssignMacroVariable;
    use Shopware\PHPExtension\Twig\Node\Expression\Variable\MacroVariable;
    use Shopware\PHPExtension\Twig\Node\MacroNode;
    use Shopware\PHPExtension\Twig\Node\MacrosNode;
    use Shopware\PHPExtension\Twig\Node\ModuleNode;
    use Shopware\PHPExtension\Twig\Node\Node;
    use Shopware\PHPExtension\Twig\Node\NodeCaptureInterface;
    use Shopware\PHPExtension\Twig\Node\NodeDocumentation;
    use Shopware\PHPExtension\Twig\Node\Nodes;
    use Shopware\PHPExtension\Twig\Node\PrintNode;
    use Shopware\PHPExtension\Twig\Node\TextNode;
    use Shopware\PHPExtension\Twig\TokenParser\TokenParserInterface;
    use Shopware\PHPExtension\Twig\Util\ReflectionCallable;

    class Parser
    {
        private $stack = [];
        private ?\WeakMap $expressionRefs = null;
        private $stream;
        private $parent;
        private $visitors;
        private $expressionParser;
        private $blocks;
        private $blockStack;
        /** @var list<Node|null> */
        private array $documentationTargets = [];
        private $macros;
        private $importedSymbols;
        private $traits;
        private $embeddedTemplates = [];
        private int $lastEmbedIndex = 0;
        private $varNameSalt = 0;
        private $ignoreUnknownTwigCallables = false;
        private ?AbstractExpression $embeddedTemplateParent = null;
        private array $autoescapeStack = [];
        private ExpressionParsers $parsers;

        public function __construct(
            private Environment $env,
        ) {
            $this->parsers = $env->getExpressionParsers();
        }

        public function getEnvironment(): Environment
        {
            return $this->env;
        }

        public function getVarName(): string
        {
            \Shopware\PHPExtension\Twig\Internal\Operations::deprecate('twig/twig', '3.15', 'The "%s()" method is deprecated.', __METHOD__);

            return \sprintf('__internal_parse_%d', $this->varNameSalt++);
        }

        /**
         * @throws SyntaxError
         */
        public function parse(TokenStream $stream, $test = null, bool $dropNeedle = false): ModuleNode
        {
            $embeddedTemplateParent = $this->embeddedTemplateParent;
            $this->embeddedTemplateParent = null;

            // reset on root parse() calls only, so the counter spans nested/reentrant parses
            if (!$this->stack) {
                $this->lastEmbedIndex = 0;
            }

            $vars = get_object_vars($this);
            unset($vars['stack'], $vars['env'], $vars['handlers'], $vars['visitors'], $vars['expressionParser'], $vars['reservedMacroNames'], $vars['lastEmbedIndex'], $vars['varNameSalt']);
            $this->stack[] = $vars;

            // templates embedded in the current one are parsed from the same stream and keep the enclosing autoescape strategy
            if ($stream !== $this->stream) {
                $this->autoescapeStack = [];
            }

            // node visitors
            if (null === $this->visitors) {
                $this->visitors = $this->env->getNodeVisitors();
            }

            $this->stream = $stream;
            $this->parent = null;
            $this->blocks = [];
            $this->documentationTargets = [];
            $this->macros = [];
            $this->traits = [];
            $this->blockStack = [];
            $this->importedSymbols = [[]];
            $this->embeddedTemplates = [];
            $this->expressionRefs = new \WeakMap();

            try {
                $body = $this->subparse($test, $dropNeedle);
            } catch (SyntaxError $e) {
                if (!$e->getSourceContext()) {
                    $e->setSourceContext($this->stream->getSourceContext());
                }

                if (!$e->getTemplateLine()) {
                    $e->setTemplateLine($this->getCurrentToken()->getLine());
                }

                throw $e;
            } finally {
                $this->expressionRefs = null;
            }

            if ($embeddedTemplateParent) {
                $this->parent = $embeddedTemplateParent;
            }

            if ($this->parent) {
                $body = $this->cleanupBodyForChildTemplates($body);
            }

            $node = new ModuleNode(
                new BodyNode([$body]),
                $this->parent,
                $this->blocks ? new Nodes($this->blocks) : new EmptyNode(),
                new MacrosNode($this->macros),
                $this->traits ? new Nodes($this->traits) : new EmptyNode(),
                $this->embeddedTemplates ? new Nodes($this->embeddedTemplates) : new EmptyNode(),
                $stream->getSourceContext(),
            );

            if ($this->autoescapeStack) {
                $node->setAttribute('autoescape', end($this->autoescapeStack));
            }

            $traverser = new NodeTraverser($this->env, $this->visitors);

            /**
             * @var ModuleNode $node
             */
            $node = $traverser->traverse($node);

            // restore previous stack so previous parse() call can resume working
            foreach (array_pop($this->stack) as $key => $val) {
                $this->$key = $val;
            }

            return $node;
        }

        /**
         * @internal
         */
        public function parseEmbeddedTemplate(TokenStream $stream, AbstractExpression $parent, callable $test): ModuleNode
        {
            $previousEmbeddedTemplateParent = $this->embeddedTemplateParent;
            $this->embeddedTemplateParent = $parent;

            try {
                return $this->parse($stream, $test, true);
            } finally {
                $this->embeddedTemplateParent = $previousEmbeddedTemplateParent;
            }
        }

        /**
         * @param string|false $strategy
         *
         * @internal
         */
        public function pushAutoescapeStrategy($strategy): void
        {
            $this->autoescapeStack[] = $strategy;
        }

        /**
         * @internal
         */
        public function popAutoescapeStrategy(): void
        {
            array_pop($this->autoescapeStack);
        }

        public function shouldIgnoreUnknownTwigCallables(): bool
        {
            return $this->ignoreUnknownTwigCallables;
        }

        /**
         * Parses a discarded part of the template: what it registers (parent, blocks, macros, ...) is discarded as well.
         */
        public function subparseIgnoreUnknownTwigCallables($test, bool $dropNeedle = false): void
        {
            $previous = $this->ignoreUnknownTwigCallables;
            $state = [$this->parent, $this->blocks, $this->documentationTargets, $this->macros, $this->importedSymbols, $this->traits, $this->embeddedTemplates];
            $this->ignoreUnknownTwigCallables = true;
            try {
                $this->subparse($test, $dropNeedle);
            } finally {
                $this->ignoreUnknownTwigCallables = $previous;
                [$this->parent, $this->blocks, $this->documentationTargets, $this->macros, $this->importedSymbols, $this->traits, $this->embeddedTemplates] = $state;
            }
        }

        /**
         * @throws SyntaxError
         */
        public function subparse($test, bool $dropNeedle = false): Node
        {
            $lineno = $this->getCurrentToken()->getLine();
            $rv = [];
            while (!$this->stream->isEOF()) {
                switch (true) {
                    case $this->stream->getCurrent()->test(Token::TEXT_TYPE):
                        $token = $this->stream->next();
                        $rv[] = new TextNode($token->getValue(), $token->getLine());
                        break;

                    case $this->stream->getCurrent()->test(Token::VAR_START_TYPE):
                        $token = $this->stream->next();
                        $expr = $this->parseExpression();
                        $this->stream->expect(Token::VAR_END_TYPE);
                        $node = new PrintNode($expr, $token->getLine());
                        NodeDocumentation::add($node, $token);
                        $rv[] = $node;
                        break;

                    case $this->stream->getCurrent()->test(Token::BLOCK_START_TYPE):
                        $startToken = $this->stream->next();
                        $token = $this->getCurrentToken();

                        if (!$token->test(Token::NAME_TYPE)) {
                            throw new SyntaxError('A block must start with a tag name.', $token->getLine(), $this->stream->getSourceContext());
                        }

                        if (null !== $test && $test($token)) {
                            if ($dropNeedle) {
                                $this->stream->next();
                            }

                            if (1 === \count($rv)) {
                                return $rv[0];
                            }

                            return new Nodes($rv, $lineno);
                        }

                        if (!$subparser = $this->env->getTokenParser($token->getValue())) {
                            if (null !== $test) {
                                $e = new SyntaxError(\sprintf('Unexpected "%s" tag', $token->getValue()), $token->getLine(), $this->stream->getSourceContext());

                                $callable = (new ReflectionCallable(new TwigTest('decision', $test)))->getCallable();
                                if (\is_array($callable) && $callable[0] instanceof TokenParserInterface) {
                                    $e->appendMessage(\sprintf(' (expecting closing tag for the "%s" tag defined near line %s).', $callable[0]->getTag(), $lineno));
                                }
                            } else {
                                $e = new SyntaxError(\sprintf('Unknown "%s" tag.', $token->getValue()), $token->getLine(), $this->stream->getSourceContext());
                                $e->addSuggestions($token->getValue(), array_keys($this->env->getTokenParsers()));
                            }

                            throw $e;
                        }

                        $this->stream->next();

                        $subparser->setParser($this);
                        $documentationTargetIndex = \count($this->documentationTargets);
                        $this->documentationTargets[] = null;
                        try {
                            $node = $subparser->parse($token);
                            $documentationTarget = $this->documentationTargets[$documentationTargetIndex];
                        } finally {
                            array_pop($this->documentationTargets);
                        }
                        if (!$node) {
                            \Shopware\PHPExtension\Twig\Internal\Operations::deprecate('twig/twig', '3.12', 'Returning "null" from "%s" is deprecated and forbidden by "TokenParserInterface".', $subparser::class);
                        } else {
                            $node->setNodeTag($subparser->getTag());
                            NodeDocumentation::add($node, $startToken);
                            if (null !== $documentationTarget && $node !== $documentationTarget) {
                                NodeDocumentation::move($node, $documentationTarget);
                            }
                            $rv[] = $node;
                        }
                        break;

                    default:
                        throw new SyntaxError('The lexer or the parser ended up in an unsupported state.', $this->getCurrentToken()->getLine(), $this->stream->getSourceContext());
                }
            }

            if (1 === \count($rv)) {
                return $rv[0];
            }

            return new Nodes($rv, $lineno);
        }

        public function getBlockStack(): array
        {
            \Shopware\PHPExtension\Twig\Internal\Operations::deprecate('twig/twig', '3.12', 'Method "%s()" is deprecated.', __METHOD__);

            return $this->blockStack;
        }

        /**
         * @return string|null
         */
        public function peekBlockStack()
        {
            return $this->blockStack[\count($this->blockStack) - 1] ?? null;
        }

        public function popBlockStack(): void
        {
            array_pop($this->blockStack);
        }

        public function pushBlockStack($name): void
        {
            $this->blockStack[] = $name;
        }

        public function hasBlock(string $name): bool
        {
            \Shopware\PHPExtension\Twig\Internal\Operations::deprecate('twig/twig', '3.12', 'Method "%s()" is deprecated.', __METHOD__);

            return isset($this->blocks[$name]);
        }

        public function getBlock(string $name): Node
        {
            \Shopware\PHPExtension\Twig\Internal\Operations::deprecate('twig/twig', '3.12', 'Method "%s()" is deprecated.', __METHOD__);

            return $this->blocks[$name];
        }

        public function setBlock(string $name, BlockNode $value): void
        {
            if (isset($this->blocks[$name])) {
                throw new SyntaxError(\sprintf("The block '%s' has already been defined line %d.", $name, $this->blocks[$name]->getTemplateLine()), $this->getCurrentToken()->getLine(), $this->blocks[$name]->getSourceContext());
            }

            if ($this->autoescapeStack) {
                $value->setAttribute('autoescape', end($this->autoescapeStack));
            }

            $this->blocks[$name] = new BodyNode([$value], [], $value->getTemplateLine());
        }

        public function hasMacro(string $name): bool
        {
            \Shopware\PHPExtension\Twig\Internal\Operations::deprecate('twig/twig', '3.12', 'Method "%s()" is deprecated.', __METHOD__);

            return isset($this->macros[$name]);
        }

        public function setDocumentationTarget(Node $node): void
        {
            if (null === $index = array_key_last($this->documentationTargets)) {
                throw new \LogicException('A documentation target can only be set while parsing a tag.');
            }
            if (null !== $this->documentationTargets[$index]) {
                throw new \LogicException('The documentation target for a tag can only be set once.');
            }

            $this->documentationTargets[$index] = $node;
        }

        public function setMacro(string $name, MacroNode $node): void
        {
            if (isset($this->macros[$name])) {
                \Shopware\PHPExtension\Twig\Internal\Operations::deprecate('twig/twig', '3.29', 'Defining the macro "%s" more than once in "%s" is deprecated and will throw a SyntaxError in Twig 4.0 (previous definition at line %d, new definition at line %d). The last definition is used in Twig 3.', $name, $this->stream->getSourceContext()->getName(), $this->macros[$name]->getTemplateLine(), $node->getTemplateLine());
            }

            if ($this->autoescapeStack) {
                $node->setAttribute('autoescape', end($this->autoescapeStack));
            }

            $this->macros[$name] = $node;
        }

        public function addTrait($trait): void
        {
            $this->traits[] = $trait;
        }

        public function hasTraits(): bool
        {
            \Shopware\PHPExtension\Twig\Internal\Operations::deprecate('twig/twig', '3.12', 'Method "%s()" is deprecated.', __METHOD__);

            return \count($this->traits) > 0;
        }

        /**
         * @return void
         */
        public function embedTemplate(ModuleNode $template)
        {
            $template->setIndex(++$this->lastEmbedIndex);

            $this->embeddedTemplates[] = $template;
        }

        public function addImportedSymbol(string $type, string $alias, ?string $name = null, AbstractExpression|AssignMacroVariable|null $internalRef = null): void
        {
            if ($internalRef && !$internalRef instanceof AssignMacroVariable) {
                \Shopware\PHPExtension\Twig\Internal\Operations::deprecate('twig/twig', '3.15', 'Not passing a "%s" instance as an internal reference is deprecated ("%s" given).', __METHOD__, AssignMacroVariable::class, $internalRef::class);

                $internalRef = new AssignMacroVariable(new MacroVariable($internalRef->getAttribute('name'), $internalRef->getTemplateLine()), $internalRef->getAttribute('global'));
            }

            $this->importedSymbols[0][$type][$alias] = ['name' => $name, 'node' => $internalRef];
        }

        /**
         * @return array{name: string, node: AssignMacroVariable|null}|null
         */
        public function getImportedSymbol(string $type, string $alias)
        {
            // if the symbol does not exist in the current scope (0), try in the main/global scope (last index)
            return $this->importedSymbols[0][$type][$alias] ?? ($this->importedSymbols[\count($this->importedSymbols) - 1][$type][$alias] ?? null);
        }

        public function isMainScope(): bool
        {
            return 1 === \count($this->importedSymbols);
        }

        public function pushLocalScope(): void
        {
            array_unshift($this->importedSymbols, []);
        }

        public function popLocalScope(): void
        {
            array_shift($this->importedSymbols);
        }

        /**
         * @deprecated since Twig 3.21
         */
        public function getExpressionParser(): ExpressionParser
        {
            \Shopware\PHPExtension\Twig\Internal\Operations::deprecate('twig/twig', '3.21', 'Method "%s()" is deprecated, use "parseExpression()" instead.', __METHOD__);

            if (null === $this->expressionParser) {
                $this->expressionParser = new ExpressionParser($this, $this->env);
            }

            return $this->expressionParser;
        }

        public function parseExpression(int $precedence = 0): AbstractExpression
        {
            $token = $this->getCurrentToken();
            if ($token->test(Token::OPERATOR_TYPE) && $ep = $this->parsers->getByName(PrefixExpressionParserInterface::class, $token->getValue())) {
                $this->getStream()->next();
                $expr = $ep->parse($this, $token);
                $this->checkPrecedenceDeprecations($ep, $expr);
            } else {
                $expr = $this->parsers->getByClass(LiteralExpressionParser::class)->parse($this, $token);
            }

            $token = $this->getCurrentToken();
            while ($token->test(Token::OPERATOR_TYPE) && ($ep = $this->parsers->getByName(InfixExpressionParserInterface::class, $token->getValue())) && $ep->getPrecedence() >= $precedence) {
                $this->getStream()->next();
                $expr = $ep->parse($this, $expr, $token);
                $this->checkPrecedenceDeprecations($ep, $expr);
                $token = $this->getCurrentToken();
            }

            return $expr;
        }

        public function getParent(): ?Node
        {
            \Shopware\PHPExtension\Twig\Internal\Operations::deprecate('twig/twig', '3.12', 'Method "%s()" is deprecated.', __METHOD__);

            return $this->parent;
        }

        /**
         * @return bool
         */
        public function hasInheritance()
        {
            return $this->parent || 0 < \count($this->traits);
        }

        public function setParent(?Node $parent, bool $throwOnMultiple = true): void
        {
            if (null === $parent) {
                \Shopware\PHPExtension\Twig\Internal\Operations::deprecate('twig/twig', '3.12', 'Passing "null" to "%s()" is deprecated.', __METHOD__);
            }

            if (null !== $parent && !$parent instanceof AbstractExpression) {
                \Shopware\PHPExtension\Twig\Internal\Operations::deprecate('twig/twig', '3.24', 'Passing a "%s" instance to "%s()" is deprecated, pass an "AbstractExpression" instance instead.', $parent::class, __METHOD__);
            }

            if (null !== $this->parent) {
                if (!$throwOnMultiple) {
                    return;
                }

                throw new SyntaxError('Multiple extends tags are forbidden.', $parent->getTemplateLine(), $parent->getSourceContext());
            }

            $this->parent = $parent;
        }

        public function getStream(): TokenStream
        {
            return $this->stream;
        }

        public function getCurrentToken(): Token
        {
            return $this->stream->getCurrent();
        }

        public function getFunction(string $name, int $line): TwigFunction
        {
            try {
                $function = $this->env->getFunction($name);
            } catch (SyntaxError $e) {
                if (!$this->shouldIgnoreUnknownTwigCallables()) {
                    throw $e;
                }

                $function = null;
            }

            if (!$function) {
                if ($this->shouldIgnoreUnknownTwigCallables()) {
                    return new TwigFunction($name, static fn () => '');
                }
                $e = new SyntaxError(\sprintf('Unknown "%s" function.', $name), $line, $this->stream->getSourceContext());
                $e->addSuggestions($name, array_keys($this->env->getFunctions()));

                throw $e;
            }

            if ($function->isDeprecated()) {
                $src = $this->stream->getSourceContext();
                $function->triggerDeprecation($src->getPath() ?: $src->getName(), $line);
            }

            return $function;
        }

        public function getFilter(string $name, int $line): TwigFilter
        {
            try {
                $filter = $this->env->getFilter($name);
            } catch (SyntaxError $e) {
                if (!$this->shouldIgnoreUnknownTwigCallables()) {
                    throw $e;
                }

                $filter = null;
            }
            if (!$filter) {
                if ($this->shouldIgnoreUnknownTwigCallables()) {
                    return new TwigFilter($name, static fn () => '');
                }
                $e = new SyntaxError(\sprintf('Unknown "%s" filter.', $name), $line, $this->stream->getSourceContext());
                $e->addSuggestions($name, array_keys($this->env->getFilters()));

                throw $e;
            }

            if ($filter->isDeprecated()) {
                $src = $this->stream->getSourceContext();
                $filter->triggerDeprecation($src->getPath() ?: $src->getName(), $line);
            }

            return $filter;
        }

        public function getTest(int $line): TwigTest
        {
            $name = $this->stream->expect(Token::NAME_TYPE)->getValue();

            if ($this->stream->test(Token::NAME_TYPE)) {
                // try 2-words tests
                $name = $name.' '.$this->getCurrentToken()->getValue();

                try {
                    $test = $this->env->getTest($name);
                } catch (SyntaxError $e) {
                    if (!$this->shouldIgnoreUnknownTwigCallables()) {
                        throw $e;
                    }

                    $test = null;
                }
                $this->stream->next();
            } else {
                try {
                    $test = $this->env->getTest($name);
                } catch (SyntaxError $e) {
                    if (!$this->shouldIgnoreUnknownTwigCallables()) {
                        throw $e;
                    }

                    $test = null;
                }
            }

            if (!$test) {
                if ($this->shouldIgnoreUnknownTwigCallables()) {
                    return new TwigTest($name, static fn () => '');
                }
                $e = new SyntaxError(\sprintf('Unknown "%s" test.', $name), $line, $this->stream->getSourceContext());
                $e->addSuggestions($name, array_keys($this->env->getTests()));

                throw $e;
            }

            if ($test->isDeprecated()) {
                $src = $this->stream->getSourceContext();
                $test->triggerDeprecation($src->getPath() ?: $src->getName(), $this->stream->getCurrent()->getLine());
            }

            return $test;
        }

        private function cleanupBodyForChildTemplates(Node $body): Node
        {
            if ($body instanceof BlockReferenceNode) {
                return new EmptyNode();
            }
            if ($body instanceof TextNode && $body->isBlank()) {
                return new EmptyNode();
            }
            if (!$body instanceof Nodes && Node::class !== $body::class) {
                // a single root node (see CorrectnessNodeVisitor::getRootNodes())
                $this->suppressNestedBlankTextNodes($body);

                return $body;
            }

            foreach ($body as $k => $node) {
                if ($node instanceof BlockReferenceNode) {
                    // as it has a parent, the block reference won't be used
                    $body->removeNode($k);
                } elseif ($node instanceof TextNode && $node->isBlank()) {
                    // remove nodes considered as "empty"
                    $body->removeNode($k);
                } else {
                    $this->suppressNestedBlankTextNodes($node);
                }
            }

            return $body;
        }

        private function suppressNestedBlankTextNodes(Node $node): void
        {
            if ($node instanceof NodeCaptureInterface || $node instanceof BlockReferenceNode) {
                return;
            }

            foreach ($node as $n) {
                if ($n instanceof TextNode && $n->isBlank()) {
                    $n->setAttribute('is_output_suppressed', true);
                } else {
                    $this->suppressNestedBlankTextNodes($n);
                }
            }
        }

        private function checkPrecedenceDeprecations(ExpressionParserInterface $expressionParser, AbstractExpression $expr): void
        {
            $this->expressionRefs[$expr] = $expressionParser;
            $precedenceChanges = $this->parsers->getPrecedenceChanges();

            // Check that the all nodes that are between the 2 precedences have explicit parentheses
            if (!isset($precedenceChanges[$expressionParser])) {
                return;
            }

            if ($expr->hasExplicitParentheses()) {
                return;
            }

            if ($expressionParser instanceof PrefixExpressionParserInterface) {
                /** @var AbstractExpression $node */
                $node = $expr->getNode('node');
                foreach ($precedenceChanges as $ep => $changes) {
                    if (!\in_array($expressionParser, $changes, true)) {
                        continue;
                    }
                    if (isset($this->expressionRefs[$node]) && $ep === $this->expressionRefs[$node]) {
                        $change = $expressionParser->getPrecedenceChange();
                        \Shopware\PHPExtension\Twig\Internal\Operations::deprecate($change->getPackage(), $change->getVersion(), \sprintf('As the "%s" %s operator will change its precedence in the next major version, add explicit parentheses to avoid behavior change in "%s" at line %d.', $expressionParser->getName(), ExpressionParserType::getType($expressionParser)->value, $this->getStream()->getSourceContext()->getName(), $node->getTemplateLine()));
                    }
                }
            }

            foreach ($precedenceChanges[$expressionParser] as $ep) {
                foreach ($expr as $node) {
                    /** @var AbstractExpression $node */
                    if (isset($this->expressionRefs[$node]) && $ep === $this->expressionRefs[$node] && !$node->hasExplicitParentheses()) {
                        $change = $ep->getPrecedenceChange();
                        \Shopware\PHPExtension\Twig\Internal\Operations::deprecate($change->getPackage(), $change->getVersion(), \sprintf('As the "%s" %s operator will change its precedence in the next major version, add explicit parentheses to avoid behavior change in "%s" at line %d.', $ep->getName(), ExpressionParserType::getType($ep)->value, $this->getStream()->getSourceContext()->getName(), $node->getTemplateLine()));
                    }
                }
            }
        }
    }
}

namespace Shopware\PHPExtension\Twig\Profiler\Node {
    use Shopware\PHPExtension\Twig\Attribute\YieldReady;
    use Shopware\PHPExtension\Twig\Compiler;
    use Shopware\PHPExtension\Twig\Node\Node;

    #[YieldReady]
    class EnterProfileNode extends Node
    {
        public function __construct(string $extensionName, string $type, string $name, string $varName)
        {
            parent::__construct([], ['extension_name' => $extensionName, 'name' => $name, 'type' => $type, 'var_name' => $varName]);
        }

        public function compile(Compiler $compiler): void
        {
            $compiler
                ->write(\sprintf('$%s = $this->extensions[', $this->getAttribute('var_name')))
                ->repr($this->getAttribute('extension_name'))
                ->raw("];\n")
                ->write(\sprintf('$%s->enter($%s = new \Shopware\PHPExtension\Twig\Profiler\Profile($this->getTemplateName(), ', $this->getAttribute('var_name'), $this->getAttribute('var_name').'_prof'))
                ->repr($this->getAttribute('type'))
                ->raw(', ')
                ->repr($this->getAttribute('name'))
                ->raw("));\n\n")
            ;
        }
    }
}

namespace Shopware\PHPExtension\Twig\Profiler\Node {
    use Shopware\PHPExtension\Twig\Attribute\YieldReady;
    use Shopware\PHPExtension\Twig\Compiler;
    use Shopware\PHPExtension\Twig\Node\Node;

    #[YieldReady]
    class LeaveProfileNode extends Node
    {
        public function __construct(string $varName)
        {
            parent::__construct([], ['var_name' => $varName]);
        }

        public function compile(Compiler $compiler): void
        {
            $compiler
                ->write("\n")
                ->write(\sprintf("\$%s->leave(\$%s);\n\n", $this->getAttribute('var_name'), $this->getAttribute('var_name').'_prof'))
            ;
        }
    }
}

namespace Shopware\PHPExtension\Twig\Profiler\NodeVisitor {
    use Shopware\PHPExtension\Twig\Environment;
    use Shopware\PHPExtension\Twig\Node\BlockNode;
    use Shopware\PHPExtension\Twig\Node\BodyNode;
    use Shopware\PHPExtension\Twig\Node\MacroNode;
    use Shopware\PHPExtension\Twig\Node\ModuleNode;
    use Shopware\PHPExtension\Twig\Node\Node;
    use Shopware\PHPExtension\Twig\Node\Nodes;
    use Shopware\PHPExtension\Twig\NodeVisitor\NodeVisitorInterface;
    use Shopware\PHPExtension\Twig\Profiler\Node\EnterProfileNode;
    use Shopware\PHPExtension\Twig\Profiler\Node\LeaveProfileNode;
    use Shopware\PHPExtension\Twig\Profiler\Profile;

    final class ProfilerNodeVisitor implements NodeVisitorInterface
    {
        private $varName;

        public function __construct(
            private string $extensionName,
        ) {
            $this->varName = \sprintf('__internal_%s', hash(\PHP_VERSION_ID < 80100 ? 'sha256' : 'xxh128', $extensionName));
        }

        public function enterNode(Node $node, Environment $env): Node
        {
            return $node;
        }

        public function leaveNode(Node $node, Environment $env): ?Node
        {
            if ($node instanceof ModuleNode) {
                $node->setNode('display_start', new Nodes([new EnterProfileNode($this->extensionName, Profile::TEMPLATE, $node->getTemplateName(), $this->varName), $node->getNode('display_start')]));
                $node->setNode('display_end', new Nodes([new LeaveProfileNode($this->varName), $node->getNode('display_end')]));
            } elseif ($node instanceof BlockNode) {
                $node->setNode('body', new BodyNode([
                    new EnterProfileNode($this->extensionName, Profile::BLOCK, $node->getAttribute('name'), $this->varName),
                    $node->getNode('body'),
                    new LeaveProfileNode($this->varName),
                ]));
            } elseif ($node instanceof MacroNode) {
                $node->setNode('body', new BodyNode([
                    new EnterProfileNode($this->extensionName, Profile::MACRO, $node->getAttribute('name'), $this->varName),
                    $node->getNode('body'),
                    new LeaveProfileNode($this->varName),
                ]));
            }

            return $node;
        }

        public function getPriority(): int
        {
            return 0;
        }
    }
}

namespace Shopware\PHPExtension\Twig\Sandbox {
    use Shopware\PHPExtension\Twig\Source;

    final class SecurityChecker
    {
        private bool $sandboxed = false;
        private int $sandboxDepth = 0;

        public function __construct(
            private SecurityPolicyInterface $policy,
            private bool $sandboxedGlobally = false,
            private ?SourcePolicyInterface $sourcePolicy = null,
        ) {
        }

        /**
         * Toggles the sandbox mode for the deprecated SandboxExtension::enableSandbox()
         * and SandboxExtension::disableSandbox() methods.
         *
         * To be removed in 4.0 together with the $sandboxed state: a sandbox
         * environment is permanently sandboxed.
         */
        public function setSandboxed(bool $sandboxed): void
        {
            $this->sandboxed = $sandboxed;
        }

        /**
         * Enters a section sandboxed by the deprecated "sandbox" tag or "sandboxed"
         * argument of the "include" function.
         *
         * Sections are counted, so that a render leaving its section doesn't disable
         * the sandbox for other renders that run interleaved, for example in fibers.
         *
         * To be removed in 4.0 together with the legacy stateful mechanisms.
         */
        public function enterSandbox(): void
        {
            ++$this->sandboxDepth;
            $this->state?->open(true);
        }

        /**
         * Leaves a section entered with enterSandbox().
         *
         * To be removed in 4.0 together with the legacy stateful mechanisms.
         */
        public function leaveSandbox(): void
        {
            --$this->sandboxDepth;
            $this->state?->open(false);
        }

        public function isSandboxed(?Source $source = null): bool
        {
            return $this->state?->isOn() || $this->sandboxedGlobally || $this->sandboxed || 0 < $this->sandboxDepth || $this->isSourceSandboxed($source);
        }

        /**
         * To be removed in 4.0: only the deprecated SandboxExtension::isSandboxedGlobally() uses it.
         */
        public function isSandboxedGlobally(): bool
        {
            return $this->sandboxedGlobally;
        }

        /**
         * To be removed in 4.0 together with the deprecated SourcePolicyInterface.
         */
        private function isSourceSandboxed(?Source $source): bool
        {
            if (null === $source || null === $this->sourcePolicy) {
                return false;
            }

            return $this->sourcePolicy->enableSandbox($source);
        }

        /**
         * To be removed in 4.0: a sandbox policy is fixed at construction.
         */
        public function setSecurityPolicy(SecurityPolicyInterface $policy): void
        {
            $this->policy = $policy;
        }

        public function getSecurityPolicy(): SecurityPolicyInterface
        {
            return $this->policy;
        }

        /**
         * $source can only be null when called through the deprecated
         * SandboxExtension::checkSecurity() method; type it Source in 4.0.
         */
        public function checkSecurity(array $tags, array $filters, array $functions, array $tests, ?Source $source): void
        {
            if (!$this->isSandboxed($source)) {
                return;
            }

            try {
                if ((new \ReflectionMethod($this->policy, 'checkSecurity'))->getNumberOfParameters() >= 4) {
                    $this->policy->checkSecurity($tags, $filters, $functions, $tests);

                    return;
                }

                \Shopware\PHPExtension\Twig\Internal\Operations::deprecate('twig/twig', '3.28', 'The "%s::checkSecurity()" method will take a 4th "array $tests" argument in 4.0; not declaring it is deprecated.', $this->policy::class);

                $this->policy->checkSecurity($tags, $filters, $functions);
            } catch (SecurityError $e) {
                $e->setSourceContext($source);

                throw $e;
            }
        }

        public function checkMethodAllowed(mixed $obj, mixed $method, int $lineno = -1, ?Source $source = null): void
        {
            if ($this->isSandboxed($source)) {
                try {
                    $this->policy->checkMethodAllowed($obj, $method);
                } catch (SecurityNotAllowedMethodError $e) {
                    $e->setSourceContext($source);
                    $e->setTemplateLine($lineno);

                    throw $e;
                }
            }
        }

        public function checkPropertyAllowed(mixed $obj, mixed $property, int $lineno = -1, ?Source $source = null): void
        {
            if ($this->isSandboxed($source)) {
                try {
                    $this->policy->checkPropertyAllowed($obj, $property);
                } catch (SecurityNotAllowedPropertyError $e) {
                    $e->setSourceContext($source);
                    $e->setTemplateLine($lineno);

                    throw $e;
                }
            }
        }

        /**
         * @throws SecurityNotAllowedMethodError
         */
        public function ensureToStringAllowed(mixed $obj, int $lineno = -1, ?Source $source = null): mixed
        {
            return $this->doEnsureToStringAllowed($obj, $lineno, $source, new \SplObjectStorage());
        }

        /**
         * Materializes a spread operand and runs the policy on every element.
         *
         * @throws SecurityNotAllowedMethodError
         */
        public function ensureSpreadAllowed(iterable $obj, int $lineno = -1, ?Source $source = null): array
        {
            $seen = new \SplObjectStorage();
            if ($obj instanceof \Traversable) {
                $seen[$obj] = true;
                $obj = [...$obj];
            }

            $this->ensureToStringAllowedForArray($obj, $lineno, $source, $seen);

            return $obj;
        }

        private function doEnsureToStringAllowed(mixed $obj, int $lineno, ?Source $source, \SplObjectStorage $seen): mixed
        {
            if (\is_array($obj)) {
                $this->ensureToStringAllowedForArray($obj, $lineno, $source, $seen);

                return $obj;
            }

            if (!$this->isSandboxed($source)) {
                return $obj;
            }

            if ($obj instanceof \Stringable) {
                try {
                    $this->policy->checkMethodAllowed($obj, '__toString');
                } catch (SecurityNotAllowedMethodError $e) {
                    $e->setSourceContext($source);
                    $e->setTemplateLine($lineno);

                    throw $e;
                }
            }

            // Elements yielded by a Traversable may be string-coerced downstream
            // (e.g. by `join`/`replace`), bypassing the policy. Check them now.
            if ($obj instanceof \Traversable) {
                if (isset($seen[$obj])) {
                    return $obj;
                }
                $seen[$obj] = true;

                // IteratorAggregate::getIterator() is idempotent, so we can walk
                // the elements and return the original object: host code typed
                // against a specific class (e.g. FormView) keeps working.
                if ($obj instanceof \IteratorAggregate) {
                    foreach ($obj as $v) {
                        $this->doEnsureToStringAllowed($v, $lineno, $source, $seen);
                    }

                    return $obj;
                }

                // Single-pass Iterator/Generator: materialize to validate.
                $keys = $values = [];
                foreach ($obj as $key => $value) {
                    $keys[] = $key;
                    $values[] = $value;
                }
                $this->ensureToStringAllowedForArray($values, $lineno, $source, $seen);

                if (!$obj instanceof \Stringable) {
                    return self::replay($keys, $values);
                }
            }

            return $obj;
        }

        /**
         * Returns the items as an array, or as a rewindable iterator when an array cannot hold all of them with their keys.
         */
        private static function replay(array $keys, array $values): iterable
        {
            $array = [];
            foreach ($keys as $i => $key) {
                if (!\is_int($key) && !\is_string($key)) {
                    break;
                }
                $array[$key] = $values[$i];
            }

            if (\count($array) === \count($values)) {
                return $array;
            }

            return new class($keys, $values) implements \Iterator {
                private int $position = 0;

                public function __construct(
                    private array $keys,
                    private array $values,
                ) {
                }

                public function current(): mixed
                {
                    return $this->values[$this->position];
                }

                public function key(): mixed
                {
                    return $this->keys[$this->position];
                }

                public function next(): void
                {
                    ++$this->position;
                }

                public function rewind(): void
                {
                    $this->position = 0;
                }

                public function valid(): bool
                {
                    return $this->position < \count($this->keys);
                }
            };
        }

        private function ensureToStringAllowedForArray(array $obj, int $lineno, ?Source $source, \SplObjectStorage $seen, array &$stack = []): void
        {
            foreach ($obj as $k => $v) {
                if (!$v) {
                    continue;
                }

                if (!\is_array($v)) {
                    $this->doEnsureToStringAllowed($v, $lineno, $source, $seen);
                    continue;
                }

                if ($r = \ReflectionReference::fromArrayElement($obj, $k)) {
                    if (isset($stack[$r->getId()])) {
                        continue;
                    }

                    $stack[$r->getId()] = true;
                }

                $this->ensureToStringAllowedForArray($v, $lineno, $source, $seen, $stack);
            }
        }

        private ?\Shopware\PHPExtension\Twig\Internal\SandboxState $state = null;

        /** @internal The native engine and the templates compiled to PHP have one sandbox. */
        public function share(\Shopware\PHPExtension\Twig\Internal\SandboxState $state): void
        {
            $this->state = $state;
        }
    }
}

namespace Shopware\PHPExtension\Twig {
    use Shopware\PHPExtension\Twig\Error\Error;
    use Shopware\PHPExtension\Twig\Error\RuntimeError;
    use Shopware\PHPExtension\Twig\Loader\LoaderInterface;

    abstract class Template
    {
        public const ANY_CALL = 'any';
        public const ARRAY_CALL = 'array';
        public const METHOD_CALL = 'method';

        protected $parent;
        protected $parents = [];
        protected $blocks = [];
        protected $traits = [];
        protected $traitAliases = [];
        protected $extensions = [];
        protected $sandbox;

        private $useYield;
        private ?MacroNamespace $macroNamespace = null;
        private ?LoaderInterface $loader = null;
        private ?string $sourcePath = null;

        public function __construct(
            protected Environment $env,
        ) {
            $this->useYield = $env->useYield();
            $this->extensions = $env->getExtensions();
            $this->loader = $env->getLoader();
        }

        /**
         * Returns the template name.
         */
        abstract public function getTemplateName(): string;

        /**
         * Returns debug information about the template.
         *
         * @return array<int, int> Debug information
         */
        abstract public function getDebugInfo(): array;

        /**
         * Returns information about the original template source code.
         */
        abstract public function getSourceContext(): Source;

        /**
         * Returns the path of the template source as resolved by the loader the template was instantiated with.
         */
        protected function getSourcePath(): string
        {
            try {
                return $this->sourcePath ??= $this->loader?->getSourceContext($this->getTemplateName())->getPath() ?? '';
            } catch (\Throwable) {
                // the path is needed when an error is reported: a failing loader must not replace that error
                return $this->sourcePath = '';
            }
        }

        /**
         * Returns the escaping strategy the template body was compiled with.
         *
         * This describes the template's own source, not its output: `autoescape`,
         * `escape`, and anything rendered by a parent, embedded, or included
         * template can use another strategy.
         *
         * @return string|false The strategy name or false when the template is not autoescaped
         */
        public function getDefaultEscapeStrategy(): string|false
        {
            return false;
        }

        /**
         * Returns the parent template.
         *
         * This method is for internal use only and should never be called
         * directly.
         *
         * @return self|false The parent template or false if there is no parent
         */
        public function getParent(array $context): self|false
        {
            if (null !== $this->parent) {
                return $this->parent;
            }

            // The compiled doGetParent() may evaluate user expressions (filters,
            // functions, method calls) when the parent name is dynamic. Make sure
            // the sandbox security check runs first so those expressions cannot
            // bypass the allow-list when getParent() is reached before the first
            // ensureSecurityChecked() call on this template (e.g. via a macro call
            // resolved against a parent, or yieldBlock() into a pre-warmed instance).
            $this->ensureSecurityChecked();

            try {
                $parent = $this->doGetParent($context);
            } catch (\Throwable $e) {
                $this->handleException($e);
            }

            if (!$parent) {
                return false;
            }

            if ($parent instanceof TemplateWrapper) {
                $parent = $this->load($parent, -1);
            }
            if ($parent instanceof self) {
                return $this->parents[$parent->getSourceContext()->getName()] = $parent;
            }

            if (!isset($this->parents[$parent])) {
                $this->parents[$parent] = $this->load($parent, -1);
            }

            return $this->parents[$parent];
        }

        protected function doGetParent(array $context): bool|string|self|TemplateWrapper
        {
            return false;
        }

        public function isTraitable(): bool
        {
            return true;
        }

        /**
         * Displays a parent block.
         *
         * This method is for internal use only and should never be called
         * directly.
         *
         * @param string $name    The block name to display from the parent
         * @param array  $context The context
         * @param array  $blocks  The current set of blocks
         */
        public function displayParentBlock($name, array $context, array $blocks = []): void
        {
            foreach ($this->yieldParentBlock($name, $context, $blocks) as $data) {
                echo $data;
            }
        }

        /**
         * Displays a block.
         *
         * This method is for internal use only and should never be called
         * directly.
         *
         * @param string $name      The block name to display
         * @param array  $context   The context
         * @param array  $blocks    The current set of blocks
         * @param bool   $useBlocks Whether to use the current set of blocks
         */
        public function displayBlock($name, array $context, array $blocks = [], $useBlocks = true, ?self $templateContext = null): void
        {
            foreach ($this->yieldBlock($name, $context, $blocks, $useBlocks, $templateContext) as $data) {
                echo $data;
            }
        }

        /**
         * Renders a parent block.
         *
         * This method is for internal use only and should never be called
         * directly.
         *
         * @param string $name    The block name to render from the parent
         * @param array  $context The context
         * @param array  $blocks  The current set of blocks
         *
         * @return string The rendered block
         */
        public function renderParentBlock($name, array $context, array $blocks = []): string
        {
            if (!$this->useYield) {
                $level = ob_get_level();
                if ($this->env->isDebug()) {
                    ob_start();
                } else {
                    ob_start(static function () { return ''; });
                }
                try {
                    $this->displayParentBlock($name, $context, $blocks);
                } catch (\Throwable $e) {
                    while (ob_get_level() > $level) {
                        ob_end_clean();
                    }

                    throw $e;
                }

                return ob_get_clean();
            }

            $content = '';
            foreach ($this->yieldParentBlock($name, $context, $blocks) as $data) {
                $content .= $data;
            }

            return $content;
        }

        /**
         * Renders a block.
         *
         * This method is for internal use only and should never be called
         * directly.
         *
         * @param string $name      The block name to render
         * @param array  $context   The context
         * @param array  $blocks    The current set of blocks
         * @param bool   $useBlocks Whether to use the current set of blocks
         *
         * @return string The rendered block
         */
        public function renderBlock($name, array $context, array $blocks = [], $useBlocks = true): string
        {
            if (!$this->useYield) {
                $level = ob_get_level();
                if ($this->env->isDebug()) {
                    ob_start();
                } else {
                    ob_start(static function () { return ''; });
                }
                try {
                    $this->displayBlock($name, $context, $blocks, $useBlocks);
                } catch (\Throwable $e) {
                    while (ob_get_level() > $level) {
                        ob_end_clean();
                    }

                    throw $e;
                }

                return ob_get_clean();
            }

            $content = '';
            foreach ($this->yieldBlock($name, $context, $blocks, $useBlocks) as $data) {
                $content .= $data;
            }

            return $content;
        }

        /**
         * Returns whether a block exists or not in the current context of the template.
         *
         * This method checks blocks defined in the current template
         * or defined in "used" traits or defined in parent templates.
         *
         * @param string $name    The block name
         * @param array  $context The context
         * @param array  $blocks  The current set of blocks
         *
         * @return bool true if the block exists, false otherwise
         */
        public function hasBlock($name, array $context, array $blocks = []): bool
        {
            if (isset($blocks[$name])) {
                return $blocks[$name][0] instanceof self;
            }

            if (isset($this->blocks[$name])) {
                return true;
            }

            if ($parent = $this->getParent($context)) {
                return $parent->hasBlock($name, $context);
            }

            return false;
        }

        /**
         * Returns all block names in the current context of the template.
         *
         * This method checks blocks defined in the current template
         * or defined in "used" traits or defined in parent templates.
         *
         * @param array $context The context
         * @param array $blocks  The current set of blocks
         *
         * @return array<string> An array of block names
         */
        public function getBlockNames(array $context, array $blocks = []): array
        {
            $names = array_merge(array_keys($blocks), array_keys($this->blocks));

            if ($parent = $this->getParent($context)) {
                $names = array_merge($names, $parent->getBlockNames($context));
            }

            return array_unique($names);
        }

        /**
         * @param string|TemplateWrapper|array<string|TemplateWrapper> $template
         */
        protected function load(string|TemplateWrapper|array $template, int $line, ?int $index = null): self
        {
            try {
                if (\is_array($template)) {
                    return $this->env->resolveTemplate($template)->unwrap($this->env);
                }

                if ($template instanceof TemplateWrapper) {
                    return $template->unwrap($this->env);
                }

                if ($template === $this->getTemplateName()) {
                    $class = static::class;
                    if (false !== $pos = strrpos($class, '___', -1)) {
                        $class = substr($class, 0, $pos);
                    }
                } else {
                    $class = $this->env->getTemplateClass($template);
                }

                return $this->env->loadTemplate($class, $template, $index);
            } catch (Error $e) {
                if (!$e->getSourceContext()) {
                    $e->setSourceContext($this->getSourceContext());
                }

                if ($e->getTemplateLine() > 0) {
                    throw $e;
                }

                if (-1 === $line) {
                    $e->guess();
                } else {
                    $e->setTemplateLine($line);
                }

                throw $e;
            }
        }

        /**
         * @param string|TemplateWrapper|array<string|TemplateWrapper> $template
         *
         * @deprecated since Twig 3.21 and will be removed in 4.0. Use Template::load() instead.
         */
        protected function loadTemplate($template, $templateName = null, ?int $line = null, ?int $index = null): self|TemplateWrapper
        {
            \Shopware\PHPExtension\Twig\Internal\Operations::deprecate('twig/twig', '3.21', 'The "%s" method is deprecated.', __METHOD__);

            if (null === $line) {
                $line = -1;
            }

            if ($template instanceof self) {
                return $template;
            }

            return $this->load($template, $line, $index);
        }

        /**
         * @internal
         *
         * @return $this
         */
        public function unwrap(): self
        {
            return $this;
        }

        /**
         * @internal
         */
        public function isOwnedBy(Environment $env): bool
        {
            return $this->env === $env;
        }

        /**
         * Returns the template line of the code compiled at the given PHP line.
         *
         * @internal
         */
        public function getTemplateLineForCodeLine(int $codeLine): ?int
        {
            foreach ($this->getDebugInfo() as $debugLine => $templateLine) {
                if ($debugLine <= $codeLine) {
                    return $templateLine;
                }
            }

            return null;
        }

        /**
         * Returns whether getParent() has stopped depending on the context, which
         * only ever happens for a template with no parent or with a constant one.
         */
        public function hasFixedParent(): bool
        {
            return null !== $this->parent;
        }

        /**
         * Returns all blocks.
         *
         * This method is for internal use only and should never be called
         * directly.
         *
         * @return array An array of blocks
         */
        public function getBlocks(): array
        {
            return $this->blocks;
        }

        public function display(array $context, array $blocks = []): void
        {
            foreach ($this->yield($context, $blocks) as $data) {
                echo $data;
            }
        }

        public function render(array $context): string
        {
            if (!$this->useYield) {
                $level = ob_get_level();
                if ($this->env->isDebug()) {
                    ob_start();
                } else {
                    ob_start(static function () { return ''; });
                }
                try {
                    $this->display($context);
                } catch (\Throwable $e) {
                    while (ob_get_level() > $level) {
                        ob_end_clean();
                    }

                    throw $e;
                }

                return ob_get_clean();
            }

            $content = '';
            foreach ($this->yield($context) as $data) {
                $content .= $data;
            }

            return $content;
        }

        /**
         * @return iterable<scalar|\Stringable|null>
         */
        public function yield(array $context, array $blocks = []): iterable
        {
            $context += $this->env->getGlobals();
            $blocks = array_merge($this->blocks, $blocks);

            try {
                $this->ensureSecurityChecked();
                yield from $this->doDisplay($context, $blocks);
            } catch (\Throwable $e) {
                $this->handleException($e);
            }
        }

        /**
         * @return iterable<scalar|\Stringable|null>
         */
        public function yieldBlock($name, array $context, array $blocks = [], $useBlocks = true, ?self $templateContext = null): iterable
        {
            if ($useBlocks && isset($blocks[$name])) {
                $template = $blocks[$name][0];
                $block = $blocks[$name][1];
            } elseif (isset($this->blocks[$name])) {
                $template = $this->blocks[$name][0];
                $block = $this->blocks[$name][1];
                // expose this template's own blocks so nested block() calls resolve against them when the block is rendered directly (e.g. block(name, template))
                $blocks = array_merge($this->blocks, $blocks);
            } else {
                $template = null;
                $block = null;
            }

            // avoid RCEs when sandbox is enabled
            if (null !== $template && !$template instanceof self) {
                throw new \LogicException('A block must be a method on a \Shopware\PHPExtension\Twig\Template instance.');
            }

            if (null !== $template) {
                try {
                    $template->ensureSecurityChecked();
                    yield from $template->$block($context, $blocks);
                } catch (\Throwable $e) {
                    $template->handleException($e);
                }
            } elseif ($parent = $this->getParent($context)) {
                yield from $parent->unwrap()->yieldBlock($name, $context, array_merge($this->blocks, $blocks), false, $templateContext ?? $this);
            } elseif (isset($blocks[$name])) {
                throw new RuntimeError(\sprintf('Block "%s" should not call parent() in "%s" as the block does not exist in the parent template "%s".', $name, $blocks[$name][0]->getTemplateName(), $this->getTemplateName()), -1, $blocks[$name][0]->getSourceContext());
            } else {
                throw new RuntimeError(\sprintf('Block "%s" on template "%s" does not exist.', $name, $this->getTemplateName()), -1, ($templateContext ?? $this)->getSourceContext());
            }
        }

        /**
         * Yields a parent block.
         *
         * This method is for internal use only and should never be called
         * directly.
         *
         * @param string $name    The block name to display from the parent
         * @param array  $context The context
         * @param array  $blocks  The current set of blocks
         *
         * @return iterable<scalar|\Stringable|null>
         */
        public function yieldParentBlock($name, array $context, array $blocks = []): iterable
        {
            if (isset($this->traits[$name])) {
                yield from $this->traits[$name][0]->yieldBlock($this->traitAliases[$name] ?? $name, $context, $blocks, false);
            } elseif ($parent = $this->getParent($context)) {
                yield from $parent->unwrap()->yieldBlock($name, $context, $blocks, false);
            } else {
                throw new RuntimeError(\sprintf('The template has no parent and no traits defining the "%s" block.', $name), -1, $this->getSourceContext());
            }
        }

        /**
         * @internal
         */
        public function getMacroNamespace(): MacroNamespace
        {
            return $this->macroNamespace ??= new MacroNamespace($this, $this->loadDeclaredMacros());
        }

        /**
         * @return array<string, TwigMacro>
         */
        protected function loadDeclaredMacros(): array
        {
            return [];
        }

        /**
         * Runs the sandbox security check against the current sandbox state.
         *
         * @internal
         */
        public function ensureSecurityChecked(): void
        {
        }

        /**
         * Checks the "use" tag against the sandbox policy.
         *
         * The constructor resolves "use" traits eagerly, which reaches the loader,
         * so that tag alone is checked here; the rest of the policy still runs at
         * render time.
         *
         * @internal
         */
        public function ensureTraitsAllowed(): void
        {
            try {
                $this->checkTraitsAllowed();
            } catch (\Throwable $e) {
                $this->handleException($e);
            }
        }

        /**
         * @internal
         */
        protected function checkTraitsAllowed(): void
        {
        }

        /**
         * @internal
         */
        protected function throwUninitializedMacroNamespace(int $line): never
        {
            throw new RuntimeError(\sprintf('Macros imported in the body of template "%s" are not available because the body was not rendered; move the "import" or "from" tag inside the block or the macro that uses it.', $this->getTemplateName()), $line, $this->getSourceContext());
        }

        /**
         * Auto-generated method to display the template with the given context.
         *
         * @param array $context An array of parameters to pass to the template
         * @param array $blocks  An array of blocks to pass to the template
         *
         * @return iterable<scalar|\Stringable|null>
         */
        abstract protected function doDisplay(array $context, array $blocks = []): iterable;

        /**
         * @internal
         */
        protected function handleException(\Throwable $error): never
        {
            if ($error instanceof Error) {
                if (!$error->getSourceContext()) {
                    $error->setSourceContext($this->getSourceContext());
                }
                if (-1 === $error->getTemplateLine()) {
                    $error->guess();
                }

                throw $error;
            }

            $error = new RuntimeError(\sprintf('An exception has been thrown during the rendering of a template ("%s").', $error->getMessage()), -1, $this->getSourceContext(), $error);
            $error->guess();

            throw $error;
        }
    }
}

namespace Shopware\PHPExtension\Twig\Test {
    use PHPUnit\Framework\Attributes\DataProvider;
    use PHPUnit\Framework\Attributes\Group;
    use PHPUnit\Framework\TestCase;
    use Shopware\PHPExtension\Twig\Environment;
    use Shopware\PHPExtension\Twig\Error\Error;
    use Shopware\PHPExtension\Twig\Extension\ExtensionInterface;
    use Shopware\PHPExtension\Twig\Loader\ArrayLoader;
    use Shopware\PHPExtension\Twig\RuntimeLoader\RuntimeLoaderInterface;
    use Shopware\PHPExtension\Twig\TokenParser\TokenParserInterface;
    use Shopware\PHPExtension\Twig\TwigFilter;
    use Shopware\PHPExtension\Twig\TwigFunction;
    use Shopware\PHPExtension\Twig\TwigTest;

    abstract class IntegrationTestCase extends TestCase
    {
        /**
         * @deprecated since Twig 3.13, use getFixturesDirectory() instead.
         *
         * @return string
         */
        protected function getFixturesDir()
        {
            throw new \BadMethodCallException('Not implemented.');
        }

        protected static function getFixturesDirectory(): string
        {
            throw new \BadMethodCallException('Not implemented.');
        }

        /**
         * @return RuntimeLoaderInterface[]
         */
        protected function getRuntimeLoaders()
        {
            return [];
        }

        /**
         * @return ExtensionInterface[]
         */
        protected function getExtensions()
        {
            return [];
        }

        /**
         * @return TwigFilter[]
         */
        protected function getTwigFilters()
        {
            return [];
        }

        /**
         * @return TwigFunction[]
         */
        protected function getTwigFunctions()
        {
            return [];
        }

        /**
         * @return TwigTest[]
         */
        protected function getTwigTests()
        {
            return [];
        }

        /**
         * @return array<callable(string): (TwigFilter|false)>
         */
        protected function getUndefinedFilterCallbacks(): array
        {
            return [];
        }

        /**
         * @return array<callable(string): (TwigFunction|false)>
         */
        protected function getUndefinedFunctionCallbacks(): array
        {
            return [];
        }

        /**
         * @return array<callable(string): (TwigTest|false)>
         */
        protected function getUndefinedTestCallbacks(): array
        {
            return [];
        }

        /**
         * @return array<callable(string): (TokenParserInterface|false)>
         */
        protected function getUndefinedTokenParserCallbacks(): array
        {
            return [];
        }

        /**
         * The annotation feeds PHPUnit < 10; the attribute feeds PHPUnit >= 10 and must point to a static provider, as PHPUnit >= 11 rejects non-static ones.
         *
         * @dataProvider getTests
         *
         * @return void
         */
        #[DataProvider('provideTests')]
        public function testIntegration($file, $message, $condition, $templates, $exception, $outputs, $deprecation = '')
        {
            $this->doIntegrationTest($file, $message, $condition, $templates, $exception, $outputs, $deprecation);
        }

        /**
         * @dataProvider getLegacyTests
         *
         * @group legacy
         *
         * @return void
         */
        #[DataProvider('provideLegacyTests'), Group('legacy')]
        public function testLegacyIntegration($file, $message, $condition, $templates, $exception, $outputs, $deprecation = '')
        {
            $this->doIntegrationTest($file, $message, $condition, $templates, $exception, $outputs, $deprecation);
        }

        final public static function provideTests(): iterable
        {
            return self::assembleTests(false, static::getFixturesDirectory());
        }

        final public static function provideLegacyTests(): iterable
        {
            return self::assembleTests(true, static::getFixturesDirectory());
        }

        /**
         * @return iterable
         *
         * @final since Twig 3.13
         */
        public function getTests($name, $legacyTests = false)
        {
            try {
                $fixturesDir = static::getFixturesDirectory();
            } catch (\BadMethodCallException) {
                \Shopware\PHPExtension\Twig\Internal\Operations::deprecate('twig/twig', '3.13', 'Not overriding "%s::getFixturesDirectory()" in "%s" is deprecated. This method will be abstract in 4.0.', self::class, static::class);
                $fixturesDir = $this->getFixturesDir();
            }

            return self::assembleTests($legacyTests, $fixturesDir);
        }

        private static function assembleTests(bool $legacyTests, string $fixturesDir): array
        {
            $fixturesDir = realpath($fixturesDir);
            $tests = [];

            foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($fixturesDir), \RecursiveIteratorIterator::LEAVES_ONLY) as $file) {
                if (!preg_match('/\.test$/', $file)) {
                    continue;
                }

                if ($legacyTests xor str_contains($file->getRealpath(), '.legacy.test')) {
                    continue;
                }

                $test = file_get_contents($file->getRealpath());

                if (preg_match('/--TEST--\s*(.*?)\s*(?:--CONDITION--\s*(.*))?\s*(?:--DEPRECATION--\s*(.*?))?\s*((?:--TEMPLATE(?:\(.*?\))?--(?:.*?))+)\s*(?:--DATA--\s*(.*))?\s*--EXCEPTION--\s*(.*)/sx', $test, $match)) {
                    $message = $match[1];
                    $condition = $match[2];
                    $deprecation = $match[3];
                    $templates = self::parseTemplates($match[4]);
                    $exception = $match[6];
                    $outputs = [[null, $match[5], null, '']];
                } elseif (preg_match('/--TEST--\s*(.*?)\s*(?:--CONDITION--\s*(.*))?\s*(?:--DEPRECATION--\s*(.*?))?\s*((?:--TEMPLATE(?:\(.*?\))?--(?:.*?))+)--DATA--.*?--EXPECT--.*/s', $test, $match)) {
                    $message = $match[1];
                    $condition = $match[2];
                    $deprecation = $match[3];
                    $templates = self::parseTemplates($match[4]);
                    $exception = false;
                    preg_match_all('/--DATA--(.*?)(?:--CONFIG--(.*?))?--EXPECT--(.*?)(?=\-\-DATA\-\-|$)/s', $test, $outputs, \PREG_SET_ORDER);
                } else {
                    throw new \InvalidArgumentException(\sprintf('Test "%s" is not valid.', str_replace($fixturesDir.'/', '', $file)));
                }

                $tests[str_replace($fixturesDir.'/', '', $file)] = [str_replace($fixturesDir.'/', '', $file), $message, $condition, $templates, $exception, $outputs, $deprecation];
            }

            if ($legacyTests && !$tests) {
                // add a dummy test to avoid a PHPUnit message
                return [['not', '-', '', [], '', []]];
            }

            return $tests;
        }

        /**
         * @final since Twig 3.13
         *
         * @return iterable
         */
        public function getLegacyTests()
        {
            return $this->getTests('testLegacyIntegration', true);
        }

        /**
         * @return void
         */
        protected function doIntegrationTest($file, $message, $condition, $templateSources, $exception, $outputs, $deprecation = '')
        {
            if (!$outputs) {
                // dummy test added by assembleTests() when there is no (legacy) test to run
                $this->expectNotToPerformAssertions();

                return;
            }

            if ($condition) {
                $ret = '';
                eval('$ret = '.$condition.';');
                if (!$ret) {
                    $this->markTestSkipped($condition);
                }
            }

            foreach ($outputs as $i => $match) {
                $config = array_merge([
                    'cache' => false,
                    'strict_variables' => true,
                ], $match[2] ? eval($match[2].';') : []);
                // make sure that template are always compiled even if they are the same (useful when testing with more than one data/expect sections)
                foreach ($templateSources as $name => $template) {
                    $templateSources[$name] = $template.str_repeat(' ', $i);
                }
                $loader = new ArrayLoader($templateSources);
                $twig = new Environment($loader, $config);
                $twig->addGlobal('global', 'global');
                foreach ($this->getRuntimeLoaders() as $runtimeLoader) {
                    $twig->addRuntimeLoader($runtimeLoader);
                }

                foreach ($this->getExtensions() as $extension) {
                    $twig->addExtension($extension);
                }

                foreach ($this->getTwigFilters() as $filter) {
                    $twig->addFilter($filter);
                }

                foreach ($this->getTwigTests() as $test) {
                    $twig->addTest($test);
                }

                foreach ($this->getTwigFunctions() as $function) {
                    $twig->addFunction($function);
                }

                foreach ($this->getUndefinedFilterCallbacks() as $callback) {
                    $twig->registerUndefinedFilterCallback($callback);
                }

                foreach ($this->getUndefinedFunctionCallbacks() as $callback) {
                    $twig->registerUndefinedFunctionCallback($callback);
                }

                foreach ($this->getUndefinedTestCallbacks() as $callback) {
                    $twig->registerUndefinedTestCallback($callback);
                }

                foreach ($this->getUndefinedTokenParserCallbacks() as $callback) {
                    $twig->registerUndefinedTokenParserCallback($callback);
                }

                $deprecations = [];
                $templates = [];
                try {
                    $prevHandler = set_error_handler(static function ($type, $msg, $file, $line, $context = []) use (&$deprecations, &$prevHandler) {
                        if (\E_USER_DEPRECATED === $type) {
                            $deprecations[] = $msg;

                            return true;
                        }

                        return $prevHandler ? $prevHandler($type, $msg, $file, $line, $context) : false;
                    });

                    foreach (array_keys($templateSources) as $templateName) {
                        $templates[$templateName] = $twig->load($templateName);
                    }
                } catch (\Exception $e) {
                    if (false !== $exception) {
                        $message = $e->getMessage();
                        $this->assertSame(trim($exception), trim(\sprintf('%s: %s', $e::class, $message)));
                        $last = substr($message, \strlen($message) - 1);
                        $this->assertTrue('.' === $last || '?' === $last, 'Exception message must end with a dot or a question mark.');

                        return;
                    }

                    throw new Error(\sprintf('%s: %s', $e::class, $e->getMessage()), -1, null, $e);
                } finally {
                    restore_error_handler();
                }

                $template = $templates['index.twig'];
                $captureRenderDeprecations = '' !== $deprecation;

                try {
                    if ($captureRenderDeprecations) {
                        $prevHandler = set_error_handler(static function ($type, $msg, $file, $line, $context = []) use (&$deprecations, &$prevHandler) {
                            if (\E_USER_DEPRECATED === $type) {
                                $deprecations[] = $msg;

                                return true;
                            }

                            return $prevHandler ? $prevHandler($type, $msg, $file, $line, $context) : false;
                        });
                    }

                    $output = trim($template->render(eval($match[1].';')), "\n ");
                } catch (\Exception $e) {
                    if (false !== $exception) {
                        $this->assertStringMatchesFormat(trim($exception), trim(\sprintf('%s: %s', $e::class, $e->getMessage())));

                        return;
                    }

                    $e = new Error(\sprintf('%s: %s', $e::class, $e->getMessage()), -1, null, $e);

                    $output = trim(\sprintf('%s: %s', $e::class, $e->getMessage()));
                } finally {
                    if ($captureRenderDeprecations) {
                        restore_error_handler();
                    }
                }

                if (false !== $exception) {
                    [$class] = explode(':', $exception);
                    $constraintClass = class_exists('PHPUnit\Framework\Constraint\Exception') ? 'PHPUnit\Framework\Constraint\Exception' : 'PHPUnit_Framework_Constraint_Exception';
                    $this->assertThat(null, new $constraintClass($class));
                }

                $expected = trim($match[3], "\n ");

                if ($expected !== $output) {
                    printf("Compiled templates that failed on case %d:\n", $i + 1);

                    foreach (array_keys($templateSources) as $name) {
                        echo "Template: $name\n";
                        echo $twig->compile($twig->parse($twig->tokenize($twig->getLoader()->getSourceContext($name))));
                    }
                }
                $this->assertEquals($expected, $output, $message.' (in '.$file.')');

                $this->assertSame($deprecation, implode("\n", $deprecations));
            }
        }

        /**
         * @return array<string, string>
         */
        protected static function parseTemplates($test)
        {
            $templates = [];
            preg_match_all('/--TEMPLATE(?:\((.*?)\))?--(.*?)(?=\-\-TEMPLATE|$)/s', $test, $matches, \PREG_SET_ORDER);
            foreach ($matches as $match) {
                $templates[$match[1] ?: 'index.twig'] = $match[2];
            }

            return $templates;
        }
    }
}

namespace Shopware\PHPExtension\Twig\Test {
    use PHPUnit\Framework\Attributes\BeforeClass;
    use PHPUnit\Framework\Attributes\DataProvider;
    use PHPUnit\Framework\TestCase;
    use Shopware\PHPExtension\Twig\Compiler;
    use Shopware\PHPExtension\Twig\Environment;
    use Shopware\PHPExtension\Twig\Loader\ArrayLoader;
    use Shopware\PHPExtension\Twig\Node\Node;

    abstract class NodeTestCase extends TestCase
    {
        /**
         * @var Environment
         */
        private $currentEnv;

        /**
         * @return iterable<array{0: Node, 1: string, 2?: Environment|null, 3?: bool}>
         */
        public function getTests()
        {
            return [];
        }

        /**
         * @return iterable<array{0: Node, 1: string, 2?: Environment|null, 3?: bool}>
         */
        public static function provideTests(): iterable
        {
            \Shopware\PHPExtension\Twig\Internal\Operations::deprecate('twig/twig', '3.13', 'Not implementing "%s()" in "%s" is deprecated. This method will be abstract in 4.0.', __METHOD__, static::class);

            return [];
        }

        /**
         * The non-static "getTests" is intentionally not mirrored as an attribute: PHPUnit >= 11 rejects non-static providers, so PHPUnit >= 10 relies on the static "provideTests" instead.
         *
         * @dataProvider getTests
         * @dataProvider provideTests
         *
         * @return void
         */
        #[DataProvider('provideTests')]
        public function testCompile($node, $source, $environment = null, $isPattern = false)
        {
            $this->assertNodeCompilation($source, $node, $environment, $isPattern);
        }

        /**
         * @return void
         */
        public function assertNodeCompilation($source, Node $node, ?Environment $environment = null, $isPattern = false)
        {
            $compiler = $this->getCompiler($environment);
            $compiler->compile($node);

            if ($isPattern) {
                $this->assertStringMatchesFormat($source, trim($compiler->getSource()));
            } else {
                $this->assertEquals($source, trim($compiler->getSource()));
            }
        }

        /**
         * @return Compiler
         */
        protected function getCompiler(?Environment $environment = null)
        {
            return new Compiler($environment ?? $this->getEnvironment());
        }

        /**
         * @return Environment
         *
         * @final since Twig 3.13
         */
        protected function getEnvironment()
        {
            return $this->currentEnv ??= static::createEnvironment();
        }

        protected static function createEnvironment(): Environment
        {
            return new Environment(new ArrayLoader());
        }

        /**
         * @return string
         *
         * @deprecated since Twig 3.13, use createVariableGetter() instead.
         */
        protected function getVariableGetter($name, $line = false)
        {
            \Shopware\PHPExtension\Twig\Internal\Operations::deprecate('twig/twig', '3.13', 'Method "%s()" is deprecated, use "createVariableGetter()" instead.', __METHOD__);

            return self::createVariableGetter($name, $line);
        }

        final protected static function createVariableGetter(string $name, bool $line = false): string
        {
            $line = $line > 0 ? "// line $line\n" : '';

            return \sprintf('%s($context["%s"] ?? null)', $line, $name);
        }

        /**
         * @return string
         *
         * @deprecated since Twig 3.13, use createAttributeGetter() instead.
         */
        protected function getAttributeGetter()
        {
            \Shopware\PHPExtension\Twig\Internal\Operations::deprecate('twig/twig', '3.13', 'Method "%s()" is deprecated, use "createAttributeGetter()" instead.', __METHOD__);

            return self::createAttributeGetter();
        }

        final protected static function createAttributeGetter(): string
        {
            return 'CoreExtension::getAttribute($this->env, $this->source, ';
        }

        /** @beforeClass */
        #[BeforeClass]
        final public static function checkDataProvider(): void
        {
            $r = new \ReflectionMethod(static::class, 'getTests');
            if (self::class !== $r->getDeclaringClass()->getName()) {
                \Shopware\PHPExtension\Twig\Internal\Operations::deprecate('twig/twig', '3.13', 'Implementing "%s::getTests()" in "%s" is deprecated, implement "provideTests()" instead.', self::class, static::class);
            }
        }
    }
}

namespace Shopware\PHPExtension\Twig {
    final class Token
    {
        public const EOF_TYPE = -1;
        public const TEXT_TYPE = 0;
        public const BLOCK_START_TYPE = 1;
        public const VAR_START_TYPE = 2;
        public const BLOCK_END_TYPE = 3;
        public const VAR_END_TYPE = 4;
        public const NAME_TYPE = 5;
        public const NUMBER_TYPE = 6;
        public const STRING_TYPE = 7;
        public const OPERATOR_TYPE = 8;
        public const PUNCTUATION_TYPE = 9;
        public const INTERPOLATION_START_TYPE = 10;
        public const INTERPOLATION_END_TYPE = 11;
        /**
         * @deprecated since Twig 3.21, "arrow" is now an operator
         */
        public const ARROW_TYPE = 12;
        /**
         * @deprecated since Twig 3.21, "spread" is now an operator
         */
        public const SPREAD_TYPE = 13;

        /**
         * @param non-negative-int|null $offset
         */
        public function __construct(
            private int $type,
            private $value,
            private int $lineno,
            private ?int $offset = null,
            private ?string $documentation = null,
        ) {
            if (self::ARROW_TYPE === $type) {
                \Shopware\PHPExtension\Twig\Internal\Operations::deprecate('twig/twig', '3.21', 'The "%s" token type is deprecated, "arrow" is now an operator.', self::ARROW_TYPE);
            }
            if (self::SPREAD_TYPE === $type) {
                \Shopware\PHPExtension\Twig\Internal\Operations::deprecate('twig/twig', '3.21', 'The "%s" token type is deprecated, "spread" is now an operator.', self::SPREAD_TYPE);
            }
        }

        public function __toString(): string
        {
            return \sprintf('%s(%s)', self::typeToString($this->type, true), $this->value);
        }

        /**
         * Tests the current token for a type and/or a value.
         *
         * Parameters may be:
         *  * just type
         *  * type and value (or array of possible values)
         *  * just value (or array of possible values) (NAME_TYPE is used as type)
         *
         * @param array|string|int  $type   The type to test
         * @param array|string|null $values The token value
         */
        public function test($type, $values = null): bool
        {
            if (null === $values && !\is_int($type)) {
                $values = $type;
                $type = self::NAME_TYPE;
            }

            if (self::ARROW_TYPE === $type) {
                \Shopware\PHPExtension\Twig\Internal\Operations::deprecate('twig/twig', '3.21', 'The "%s" token type is deprecated, "arrow" is now an operator.', self::typeToEnglish(self::ARROW_TYPE));

                return self::OPERATOR_TYPE === $this->type && '=>' === $this->value;
            }
            if (self::SPREAD_TYPE === $type) {
                \Shopware\PHPExtension\Twig\Internal\Operations::deprecate('twig/twig', '3.21', 'The "%s" token type is deprecated, "spread" is now an operator.', self::typeToEnglish(self::SPREAD_TYPE));

                return self::OPERATOR_TYPE === $this->type && '...' === $this->value;
            }

            $typeMatches = $this->type === $type;
            if ($typeMatches && self::PUNCTUATION_TYPE === $type && \in_array($this->value, ['(', '[', '|', '.', '?', '?:'], true) && $values) {
                foreach ((array) $values as $value) {
                    if (\in_array($value, ['(', '[', '|', '.', '?', '?:'], true)) {
                        \Shopware\PHPExtension\Twig\Internal\Operations::deprecate('twig/twig', '3.21', 'The "%s" token is now an "%s" token instead of a "%s" one.', $this->value, self::typeToEnglish(self::OPERATOR_TYPE), $this->toEnglish());

                        break;
                    }
                }
            }
            if (!$typeMatches) {
                if (self::OPERATOR_TYPE === $type && self::PUNCTUATION_TYPE === $this->type) {
                    if ($values) {
                        foreach ((array) $values as $value) {
                            if (\in_array($value, ['(', '[', '|', '.', '?', '?:'], true)) {
                                $typeMatches = true;

                                break;
                            }
                        }
                    } else {
                        $typeMatches = true;
                    }
                }
            }

            return $typeMatches && (
                null === $values
                || (\is_array($values) && \in_array($this->value, $values, true))
                || $this->value == $values
            );
        }

        public function getLine(): int
        {
            return $this->lineno;
        }

        /**
         * Returns the 0-based byte offset of the token in the source code.
         *
         * Returns null for tokens that are not tied to a source position (e.g.
         * tokens synthesized by a token parser).
         *
         * @return non-negative-int|null
         */
        public function getOffset(): ?int
        {
            return $this->offset;
        }

        public function getDocumentation(): ?string
        {
            return $this->documentation;
        }

        /**
         * @deprecated since Twig 3.19
         */
        public function getType(): int
        {
            \Shopware\PHPExtension\Twig\Internal\Operations::deprecate('twig/twig', '3.19', \sprintf('The "%s()" method is deprecated.', __METHOD__));

            return $this->type;
        }

        public function getValue()
        {
            return $this->value;
        }

        public function toEnglish(): string
        {
            return self::typeToEnglish($this->type);
        }

        public static function typeToString(int $type, bool $short = false): string
        {
            switch ($type) {
                case self::EOF_TYPE:
                    $name = 'EOF_TYPE';
                    break;
                case self::TEXT_TYPE:
                    $name = 'TEXT_TYPE';
                    break;
                case self::BLOCK_START_TYPE:
                    $name = 'BLOCK_START_TYPE';
                    break;
                case self::VAR_START_TYPE:
                    $name = 'VAR_START_TYPE';
                    break;
                case self::BLOCK_END_TYPE:
                    $name = 'BLOCK_END_TYPE';
                    break;
                case self::VAR_END_TYPE:
                    $name = 'VAR_END_TYPE';
                    break;
                case self::NAME_TYPE:
                    $name = 'NAME_TYPE';
                    break;
                case self::NUMBER_TYPE:
                    $name = 'NUMBER_TYPE';
                    break;
                case self::STRING_TYPE:
                    $name = 'STRING_TYPE';
                    break;
                case self::OPERATOR_TYPE:
                    $name = 'OPERATOR_TYPE';
                    break;
                case self::PUNCTUATION_TYPE:
                    $name = 'PUNCTUATION_TYPE';
                    break;
                case self::INTERPOLATION_START_TYPE:
                    $name = 'INTERPOLATION_START_TYPE';
                    break;
                case self::INTERPOLATION_END_TYPE:
                    $name = 'INTERPOLATION_END_TYPE';
                    break;
                case self::ARROW_TYPE:
                    $name = 'ARROW_TYPE';
                    break;
                case self::SPREAD_TYPE:
                    $name = 'SPREAD_TYPE';
                    break;
                default:
                    throw new \LogicException(\sprintf('Token of type "%s" does not exist.', $type));
            }

            return $short ? $name : 'Shopware\PHPExtension\Twig\Token::'.$name;
        }

        public static function typeToEnglish(int $type): string
        {
            switch ($type) {
                case self::EOF_TYPE:
                    return 'end of template';
                case self::TEXT_TYPE:
                    return 'text';
                case self::BLOCK_START_TYPE:
                    return 'begin of statement block';
                case self::VAR_START_TYPE:
                    return 'begin of print statement';
                case self::BLOCK_END_TYPE:
                    return 'end of statement block';
                case self::VAR_END_TYPE:
                    return 'end of print statement';
                case self::NAME_TYPE:
                    return 'name';
                case self::NUMBER_TYPE:
                    return 'number';
                case self::STRING_TYPE:
                    return 'string';
                case self::OPERATOR_TYPE:
                    return 'operator';
                case self::PUNCTUATION_TYPE:
                    return 'punctuation';
                case self::INTERPOLATION_START_TYPE:
                    return 'begin of string interpolation';
                case self::INTERPOLATION_END_TYPE:
                    return 'end of string interpolation';
                case self::ARROW_TYPE:
                    return 'arrow function';
                case self::SPREAD_TYPE:
                    return 'spread operator';
                default:
                    throw new \LogicException(\sprintf('Token of type "%s" does not exist.', $type));
            }
        }
    }
}

namespace Shopware\PHPExtension\Twig\TokenParser {
    use Shopware\PHPExtension\Twig\Lexer;
    use Shopware\PHPExtension\Twig\Node\Expression\Variable\AssignContextVariable;
    use Shopware\PHPExtension\Twig\Node\NodeDocumentation;
    use Shopware\PHPExtension\Twig\Node\Nodes;
    use Shopware\PHPExtension\Twig\Parser;
    use Shopware\PHPExtension\Twig\Token;

    abstract class AbstractTokenParser implements TokenParserInterface
    {
        /**
         * @var Parser
         */
        protected $parser;

        public function setParser(Parser $parser): void
        {
            $this->parser = $parser;
        }

        public function isAlwaysAllowedInSandbox(): bool
        {
            return false;
        }

        /**
         * Parses an assignment expression like "a, b".
         */
        protected function parseAssignmentExpression(): Nodes
        {
            $stream = $this->parser->getStream();
            $targets = [];
            while (true) {
                $token = $stream->getCurrent();
                if ($stream->test(Token::OPERATOR_TYPE) && preg_match(Lexer::REGEX_NAME, $token->getValue())) {
                    // in this context, string operators are variable names
                    $stream->next();
                } else {
                    $stream->expect(Token::NAME_TYPE, null, 'Only variables can be assigned to');
                }
                $target = new AssignContextVariable($token->getValue(), $token->getLine());
                NodeDocumentation::add($target, $token);
                $targets[] = $target;

                if (!$stream->nextIf(Token::PUNCTUATION_TYPE, ',')) {
                    break;
                }
            }

            return new Nodes($targets);
        }
    }
}

namespace Shopware\PHPExtension\Twig\TokenParser {
    use Shopware\PHPExtension\Twig\ExpressionParser\Infix\FilterExpressionParser;
    use Shopware\PHPExtension\Twig\Node\Expression\Variable\LocalVariable;
    use Shopware\PHPExtension\Twig\Node\Node;
    use Shopware\PHPExtension\Twig\Node\Nodes;
    use Shopware\PHPExtension\Twig\Node\PrintNode;
    use Shopware\PHPExtension\Twig\Node\SetNode;
    use Shopware\PHPExtension\Twig\Token;

    final class ApplyTokenParser extends AbstractTokenParser
    {
        public function parse(Token $token): Node
        {
            $lineno = $token->getLine();
            $ref = new LocalVariable(null, $lineno);
            $filter = $ref;
            $op = $this->parser->getEnvironment()->getExpressionParsers()->getByClass(FilterExpressionParser::class);
            while (true) {
                $filter = $op->parse($this->parser, $filter, $this->parser->getCurrentToken());
                if (!$this->parser->getStream()->test(Token::OPERATOR_TYPE, '|')) {
                    break;
                }
                $this->parser->getStream()->next();
            }

            $this->parser->getStream()->expect(Token::BLOCK_END_TYPE);
            $body = $this->parser->subparse([$this, 'decideApplyEnd'], true);
            $this->parser->getStream()->expect(Token::BLOCK_END_TYPE);

            return new Nodes([
                new SetNode(true, $ref, $body, $lineno),
                new PrintNode($filter, $lineno),
            ], $lineno);
        }

        public function decideApplyEnd(Token $token): bool
        {
            return $token->test('endapply');
        }

        public function getTag(): string
        {
            return 'apply';
        }
    }
}

namespace Shopware\PHPExtension\Twig\TokenParser {
    use Shopware\PHPExtension\Twig\Error\SyntaxError;
    use Shopware\PHPExtension\Twig\Node\AutoEscapeNode;
    use Shopware\PHPExtension\Twig\Node\Expression\ConstantExpression;
    use Shopware\PHPExtension\Twig\Node\Node;
    use Shopware\PHPExtension\Twig\Token;

    final class AutoEscapeTokenParser extends AbstractTokenParser
    {
        public function parse(Token $token): Node
        {
            $lineno = $token->getLine();
            $stream = $this->parser->getStream();

            if ($stream->test(Token::BLOCK_END_TYPE)) {
                $value = 'html';
            } else {
                $expr = $this->parser->parseExpression();
                if (!$expr instanceof ConstantExpression) {
                    throw new SyntaxError('An escaping strategy must be a string or false.', $stream->getCurrent()->getLine(), $stream->getSourceContext());
                }
                $value = $expr->getAttribute('value');
            }

            $stream->expect(Token::BLOCK_END_TYPE);
            $this->parser->pushAutoescapeStrategy($value);
            try {
                $body = $this->parser->subparse([$this, 'decideBlockEnd'], true);
            } finally {
                $this->parser->popAutoescapeStrategy();
            }
            $stream->expect(Token::BLOCK_END_TYPE);

            return new AutoEscapeNode($value, $body, $lineno);
        }

        public function decideBlockEnd(Token $token): bool
        {
            return $token->test('endautoescape');
        }

        public function getTag(): string
        {
            return 'autoescape';
        }
    }
}

namespace Shopware\PHPExtension\Twig\TokenParser {
    use Shopware\PHPExtension\Twig\Error\SyntaxError;
    use Shopware\PHPExtension\Twig\Node\BlockNode;
    use Shopware\PHPExtension\Twig\Node\BlockReferenceNode;
    use Shopware\PHPExtension\Twig\Node\EmptyNode;
    use Shopware\PHPExtension\Twig\Node\Node;
    use Shopware\PHPExtension\Twig\Node\Nodes;
    use Shopware\PHPExtension\Twig\Node\PrintNode;
    use Shopware\PHPExtension\Twig\Token;

    final class BlockTokenParser extends AbstractTokenParser
    {
        public function parse(Token $token): Node
        {
            $lineno = $token->getLine();
            $stream = $this->parser->getStream();
            $name = $stream->expect(Token::NAME_TYPE)->getValue();
            $this->parser->setBlock($name, $block = new BlockNode($name, new EmptyNode(), $lineno));
            $this->parser->setDocumentationTarget($block);
            $this->parser->pushLocalScope();
            $this->parser->pushBlockStack($name);

            if ($stream->nextIf(Token::BLOCK_END_TYPE)) {
                $body = $this->parser->subparse([$this, 'decideBlockEnd'], true);
                if ($token = $stream->nextIf(Token::NAME_TYPE)) {
                    $value = $token->getValue();

                    if ($value != $name) {
                        throw new SyntaxError(\sprintf('Expected endblock for block "%s" (but "%s" given).', $name, $value), $stream->getCurrent()->getLine(), $stream->getSourceContext());
                    }
                }
            } else {
                $body = new Nodes([
                    new PrintNode($this->parser->parseExpression(), $lineno),
                ]);
            }
            $stream->expect(Token::BLOCK_END_TYPE);

            $block->setNode('body', $body);
            $this->parser->popBlockStack();
            $this->parser->popLocalScope();

            return new BlockReferenceNode($name, $lineno);
        }

        public function decideBlockEnd(Token $token): bool
        {
            return $token->test('endblock');
        }

        public function getTag(): string
        {
            return 'block';
        }
    }
}

namespace Shopware\PHPExtension\Twig\TokenParser {
    use Shopware\PHPExtension\Twig\Error\SyntaxError;
    use Shopware\PHPExtension\Twig\Node\DeprecatedNode;
    use Shopware\PHPExtension\Twig\Node\Node;
    use Shopware\PHPExtension\Twig\Token;

    final class DeprecatedTokenParser extends AbstractTokenParser
    {
        public function parse(Token $token): Node
        {
            $stream = $this->parser->getStream();
            $expr = $this->parser->parseExpression();
            $node = new DeprecatedNode($expr, $token->getLine());

            while ($stream->test(Token::NAME_TYPE)) {
                $k = $stream->getCurrent()->getValue();
                $stream->next();
                $stream->expect(Token::OPERATOR_TYPE, '=');

                switch ($k) {
                    case 'package':
                        $node->setNode('package', $this->parser->parseExpression());
                        break;
                    case 'version':
                        $node->setNode('version', $this->parser->parseExpression());
                        break;
                    default:
                        throw new SyntaxError(\sprintf('Unknown "%s" option.', $k), $stream->getCurrent()->getLine(), $stream->getSourceContext());
                }
            }

            $stream->expect(Token::BLOCK_END_TYPE);

            return $node;
        }

        public function getTag(): string
        {
            return 'deprecated';
        }
    }
}

namespace Shopware\PHPExtension\Twig\TokenParser {
    use Shopware\PHPExtension\Twig\Node\DoNode;
    use Shopware\PHPExtension\Twig\Node\Node;
    use Shopware\PHPExtension\Twig\Token;

    final class DoTokenParser extends AbstractTokenParser
    {
        public function parse(Token $token): Node
        {
            $expr = $this->parser->parseExpression();

            $this->parser->getStream()->expect(Token::BLOCK_END_TYPE);

            return new DoNode($expr, $token->getLine());
        }

        public function getTag(): string
        {
            return 'do';
        }
    }
}

namespace Shopware\PHPExtension\Twig\TokenParser {
    use Shopware\PHPExtension\Twig\Node\EmbedNode;
    use Shopware\PHPExtension\Twig\Node\Node;
    use Shopware\PHPExtension\Twig\Token;

    final class EmbedTokenParser extends IncludeTokenParser
    {
        public function parse(Token $token): Node
        {
            $stream = $this->parser->getStream();

            $parent = $this->parser->parseExpression();

            [$variables, $only, $ignoreMissing] = $this->parseArguments();

            // inject a fake parent to make the parent() function work
            $stream->injectTokens([
                new Token(Token::BLOCK_START_TYPE, '', $token->getLine()),
                new Token(Token::NAME_TYPE, 'extends', $token->getLine()),
                new Token(Token::STRING_TYPE, '__parent__', $token->getLine()),
                new Token(Token::BLOCK_END_TYPE, '', $token->getLine()),
            ]);

            $module = $this->parser->parseEmbeddedTemplate($stream, $parent, [$this, 'decideBlockEnd']);

            $this->parser->embedTemplate($module);

            $stream->expect(Token::BLOCK_END_TYPE);

            return new EmbedNode($module->getTemplateName(), $module->getAttribute('index'), $variables, $only, $ignoreMissing, $token->getLine());
        }

        public function decideBlockEnd(Token $token): bool
        {
            return $token->test('endembed');
        }

        public function getTag(): string
        {
            return 'embed';
        }
    }
}

namespace Shopware\PHPExtension\Twig\TokenParser {
    use Shopware\PHPExtension\Twig\Node\ConfigNode;
    use Shopware\PHPExtension\Twig\Node\Node;
    use Shopware\PHPExtension\Twig\Token;

    final class ExtendsTokenParser extends AbstractTokenParser
    {
        public function parse(Token $token): Node
        {
            $stream = $this->parser->getStream();
            $this->parser->setParent($this->parser->parseExpression(), false);
            $stream->expect(Token::BLOCK_END_TYPE);

            return new ConfigNode($token->getLine());
        }

        public function getTag(): string
        {
            return 'extends';
        }
    }
}

namespace Shopware\PHPExtension\Twig\TokenParser {
    use Shopware\PHPExtension\Twig\Node\FlushNode;
    use Shopware\PHPExtension\Twig\Node\Node;
    use Shopware\PHPExtension\Twig\Token;

    final class FlushTokenParser extends AbstractTokenParser
    {
        public function parse(Token $token): Node
        {
            $this->parser->getStream()->expect(Token::BLOCK_END_TYPE);

            return new FlushNode($token->getLine());
        }

        public function getTag(): string
        {
            return 'flush';
        }
    }
}

namespace Shopware\PHPExtension\Twig\TokenParser {
    use Shopware\PHPExtension\Twig\Node\Expression\Variable\AssignContextVariable;
    use Shopware\PHPExtension\Twig\Node\ForElseNode;
    use Shopware\PHPExtension\Twig\Node\ForNode;
    use Shopware\PHPExtension\Twig\Node\Node;
    use Shopware\PHPExtension\Twig\Token;

    final class ForTokenParser extends AbstractTokenParser
    {
        public function parse(Token $token): Node
        {
            $lineno = $token->getLine();
            $stream = $this->parser->getStream();
            $targets = $this->parseAssignmentExpression();
            $stream->expect(Token::OPERATOR_TYPE, 'in');
            $seq = $this->parser->parseExpression();

            $stream->expect(Token::BLOCK_END_TYPE);
            $body = $this->parser->subparse([$this, 'decideForFork']);
            if ('else' == $stream->next()->getValue()) {
                $elseLineno = $stream->getCurrent()->getLine();
                $stream->expect(Token::BLOCK_END_TYPE);
                $else = new ForElseNode($this->parser->subparse([$this, 'decideForEnd'], true), $elseLineno);
            } else {
                $else = null;
            }
            $stream->expect(Token::BLOCK_END_TYPE);

            if (\count($targets) > 1) {
                $keyTarget = $targets->getNode('0');
                $valueTarget = $targets->getNode('1');
            } else {
                $keyTarget = new AssignContextVariable('_key', $lineno);
                $valueTarget = $targets->getNode('0');
            }

            return new ForNode($keyTarget, $valueTarget, $seq, null, $body, $else, $lineno);
        }

        public function decideForFork(Token $token): bool
        {
            return $token->test(['else', 'endfor']);
        }

        public function decideForEnd(Token $token): bool
        {
            return $token->test('endfor');
        }

        public function getTag(): string
        {
            return 'for';
        }
    }
}

namespace Shopware\PHPExtension\Twig\TokenParser {
    use Shopware\PHPExtension\Twig\Node\Expression\Variable\AssignContextVariable;
    use Shopware\PHPExtension\Twig\Node\Expression\Variable\AssignMacroVariable;
    use Shopware\PHPExtension\Twig\Node\Expression\Variable\MacroVariable;
    use Shopware\PHPExtension\Twig\Node\ImportNode;
    use Shopware\PHPExtension\Twig\Node\Node;
    use Shopware\PHPExtension\Twig\Token;

    final class FromTokenParser extends AbstractTokenParser
    {
        public function parse(Token $token): Node
        {
            $macro = $this->parser->parseExpression();
            $stream = $this->parser->getStream();
            $stream->expect(Token::NAME_TYPE, 'import');

            $targets = [];
            while (true) {
                $name = $stream->expect(Token::NAME_TYPE)->getValue();

                if ($stream->nextIf('as')) {
                    $alias = new AssignContextVariable($stream->expect(Token::NAME_TYPE)->getValue(), $token->getLine());
                } else {
                    $alias = new AssignContextVariable($name, $token->getLine());
                }

                $targets[$name] = $alias;

                if (!$stream->nextIf(Token::PUNCTUATION_TYPE, ',')) {
                    break;
                }
            }

            $stream->expect(Token::BLOCK_END_TYPE);

            $internalRef = new AssignMacroVariable(new MacroVariable(null, $token->getLine()), $this->parser->isMainScope());
            $node = new ImportNode($macro, $internalRef, $token->getLine());

            // Each alias is registered as a "function" imported symbol mapping the local name
            // to the macro name and the internal macro variable: a bare call like "my_macro()"
            // is syntactically a function call, so FunctionExpressionParser resolves it through
            // this symbol into a MacroReferenceExpression. From there, "from" and "import" calls
            // share the same runtime path (MacroNamespace::call()).
            foreach ($targets as $name => $alias) {
                $this->parser->addImportedSymbol('function', $alias->getAttribute('name'), $name, $internalRef);
            }

            return $node;
        }

        public function getTag(): string
        {
            return 'from';
        }
    }
}

namespace Shopware\PHPExtension\Twig\TokenParser {
    use Shopware\PHPExtension\Twig\Error\SyntaxError;
    use Shopware\PHPExtension\Twig\Node\EmptyNode;
    use Shopware\PHPExtension\Twig\Node\Node;
    use Shopware\PHPExtension\Twig\Node\Nodes;
    use Shopware\PHPExtension\Twig\Token;

    final class GuardTokenParser extends AbstractTokenParser
    {
        public function parse(Token $token): Node
        {
            $stream = $this->parser->getStream();
            $typeToken = $stream->expect(Token::NAME_TYPE);
            if (!\in_array($typeToken->getValue(), ['function', 'filter', 'test'], true)) {
                throw new SyntaxError(\sprintf('Supported guard types are function, filter and test, "%s" given.', $typeToken->getValue()), $typeToken->getLine(), $stream->getSourceContext());
            }
            $method = 'get'.$typeToken->getValue();

            $nameToken = $stream->expect(Token::NAME_TYPE);
            $name = $nameToken->getValue();
            if ('test' === $typeToken->getValue() && $stream->test(Token::NAME_TYPE)) {
                // try 2-words tests
                $name .= ' '.$stream->getCurrent()->getValue();
                $stream->next();
            }

            try {
                $exists = null !== $this->parser->getEnvironment()->$method($name);
            } catch (SyntaxError) {
                $exists = false;
            }

            $stream->expect(Token::BLOCK_END_TYPE);
            if ($exists) {
                $body = $this->parser->subparse([$this, 'decideGuardFork']);
            } else {
                $body = new EmptyNode();
                $this->parser->subparseIgnoreUnknownTwigCallables([$this, 'decideGuardFork']);
            }
            $else = new EmptyNode();
            if ('else' === $stream->next()->getValue()) {
                $stream->expect(Token::BLOCK_END_TYPE);
                if ($exists) {
                    $this->parser->subparseIgnoreUnknownTwigCallables([$this, 'decideGuardEnd'], true);
                } else {
                    $else = $this->parser->subparse([$this, 'decideGuardEnd'], true);
                }
            }
            $stream->expect(Token::BLOCK_END_TYPE);

            return new Nodes([$exists ? $body : $else], $token->getLine());
        }

        public function decideGuardFork(Token $token): bool
        {
            return $token->test(['else', 'endguard']);
        }

        public function decideGuardEnd(Token $token): bool
        {
            return $token->test(['endguard']);
        }

        public function getTag(): string
        {
            return 'guard';
        }
    }
}

namespace Shopware\PHPExtension\Twig\TokenParser {
    use Shopware\PHPExtension\Twig\Error\SyntaxError;
    use Shopware\PHPExtension\Twig\Node\IfNode;
    use Shopware\PHPExtension\Twig\Node\Node;
    use Shopware\PHPExtension\Twig\Node\Nodes;
    use Shopware\PHPExtension\Twig\Token;

    final class IfTokenParser extends AbstractTokenParser
    {
        public function parse(Token $token): Node
        {
            $lineno = $token->getLine();
            $expr = $this->parser->parseExpression();
            $stream = $this->parser->getStream();
            $stream->expect(Token::BLOCK_END_TYPE);
            $body = $this->parser->subparse([$this, 'decideIfFork']);
            $tests = [$expr, $body];
            $else = null;

            $end = false;
            while (!$end) {
                switch ($stream->next()->getValue()) {
                    case 'else':
                        $stream->expect(Token::BLOCK_END_TYPE);
                        $else = $this->parser->subparse([$this, 'decideIfEnd']);
                        break;

                    case 'elseif':
                        $expr = $this->parser->parseExpression();
                        $stream->expect(Token::BLOCK_END_TYPE);
                        $body = $this->parser->subparse([$this, 'decideIfFork']);
                        $tests[] = $expr;
                        $tests[] = $body;
                        break;

                    case 'endif':
                        $end = true;
                        break;

                    default:
                        throw new SyntaxError(\sprintf('Unexpected end of template. Twig was looking for the following tags "else", "elseif", or "endif" to close the "if" block started at line %d).', $lineno), $stream->getCurrent()->getLine(), $stream->getSourceContext());
                }
            }

            $stream->expect(Token::BLOCK_END_TYPE);

            return new IfNode(new Nodes($tests), $else, $lineno);
        }

        public function decideIfFork(Token $token): bool
        {
            return $token->test(['elseif', 'else', 'endif']);
        }

        public function decideIfEnd(Token $token): bool
        {
            return $token->test(['endif']);
        }

        public function getTag(): string
        {
            return 'if';
        }
    }
}

namespace Shopware\PHPExtension\Twig\TokenParser {
    use Shopware\PHPExtension\Twig\Node\Expression\Variable\AssignMacroVariable;
    use Shopware\PHPExtension\Twig\Node\Expression\Variable\MacroVariable;
    use Shopware\PHPExtension\Twig\Node\ImportNode;
    use Shopware\PHPExtension\Twig\Node\Node;
    use Shopware\PHPExtension\Twig\Token;

    final class ImportTokenParser extends AbstractTokenParser
    {
        public function parse(Token $token): Node
        {
            $macro = $this->parser->parseExpression();
            $this->parser->getStream()->expect(Token::NAME_TYPE, 'as');
            $name = $this->parser->getStream()->expect(Token::NAME_TYPE)->getValue();
            $var = new AssignMacroVariable(new MacroVariable($name, $token->getLine()), $this->parser->isMainScope());
            $this->parser->getStream()->expect(Token::BLOCK_END_TYPE);
            $this->parser->addImportedSymbol('template', $name);

            return new ImportNode($macro, $var, $token->getLine());
        }

        public function getTag(): string
        {
            return 'import';
        }
    }
}

namespace Shopware\PHPExtension\Twig\TokenParser {
    use Shopware\PHPExtension\Twig\Node\Expression\AbstractExpression;
    use Shopware\PHPExtension\Twig\Node\IncludeNode;
    use Shopware\PHPExtension\Twig\Node\Node;
    use Shopware\PHPExtension\Twig\Token;

    class IncludeTokenParser extends AbstractTokenParser
    {
        public function parse(Token $token): Node
        {
            $expr = $this->parser->parseExpression();

            [$variables, $only, $ignoreMissing] = $this->parseArguments();

            return new IncludeNode($expr, $variables, $only, $ignoreMissing, $token->getLine());
        }

        /**
         * @return array{0: ?AbstractExpression, 1: bool, 2: bool}
         */
        protected function parseArguments()
        {
            $stream = $this->parser->getStream();

            $ignoreMissing = false;
            if ($stream->nextIf(Token::NAME_TYPE, 'ignore')) {
                $stream->expect(Token::NAME_TYPE, 'missing');

                $ignoreMissing = true;
            }

            $variables = null;
            if ($stream->nextIf(Token::NAME_TYPE, 'with')) {
                $variables = $this->parser->parseExpression();
            }

            $only = false;
            if ($stream->nextIf(Token::NAME_TYPE, 'only')) {
                $only = true;
            }

            $stream->expect(Token::BLOCK_END_TYPE);

            return [$variables, $only, $ignoreMissing];
        }

        public function getTag(): string
        {
            return 'include';
        }
    }
}

namespace Shopware\PHPExtension\Twig\TokenParser {
    use Shopware\PHPExtension\Twig\Error\SyntaxError;
    use Shopware\PHPExtension\Twig\Node\BodyNode;
    use Shopware\PHPExtension\Twig\Node\Expression\ArrayExpression;
    use Shopware\PHPExtension\Twig\Node\Expression\ConstantExpression;
    use Shopware\PHPExtension\Twig\Node\Expression\TempNameExpression;
    use Shopware\PHPExtension\Twig\Node\Expression\Unary\NegUnary;
    use Shopware\PHPExtension\Twig\Node\Expression\Unary\PosUnary;
    use Shopware\PHPExtension\Twig\Node\Expression\Variable\LocalVariable;
    use Shopware\PHPExtension\Twig\Node\MacroDeclarationNode;
    use Shopware\PHPExtension\Twig\Node\MacroNode;
    use Shopware\PHPExtension\Twig\Node\Node;
    use Shopware\PHPExtension\Twig\Node\NodeDocumentation;
    use Shopware\PHPExtension\Twig\Token;

    final class MacroTokenParser extends AbstractTokenParser
    {
        public function parse(Token $token): Node
        {
            $lineno = $token->getLine();
            $stream = $this->parser->getStream();
            $name = $stream->expect(Token::NAME_TYPE)->getValue();
            [$arguments, $variadicName] = $this->parseDefinition($name);

            $stream->expect(Token::BLOCK_END_TYPE);
            $this->parser->pushLocalScope();
            $body = $this->parser->subparse([$this, 'decideBlockEnd'], true);
            if ($token = $stream->nextIf(Token::NAME_TYPE)) {
                $value = $token->getValue();

                if ($value != $name) {
                    throw new SyntaxError(\sprintf('Expected endmacro for macro "%s" (but "%s" given).', $name, $value), $stream->getCurrent()->getLine(), $stream->getSourceContext());
                }
            }
            $this->parser->popLocalScope();
            $stream->expect(Token::BLOCK_END_TYPE);

            $this->parser->setMacro($name, $macro = new MacroNode($name, new BodyNode([$body]), $arguments, $lineno, $variadicName));
            $this->parser->setDocumentationTarget($macro);

            return new MacroDeclarationNode($name, $lineno);
        }

        public function decideBlockEnd(Token $token): bool
        {
            return $token->test('endmacro');
        }

        public function getTag(): string
        {
            return 'macro';
        }

        /**
         * @return array{ArrayExpression, string|null}
         */
        private function parseDefinition(string $macroName): array
        {
            $arguments = new ArrayExpression([], $this->parser->getCurrentToken()->getLine());
            $variadicName = null;
            $stream = $this->parser->getStream();
            $stream->expect(Token::OPERATOR_TYPE, '(', 'A list of arguments must begin with an opening parenthesis');
            while (!$stream->test(Token::PUNCTUATION_TYPE, ')')) {
                if (\count($arguments)) {
                    $stream->expect(Token::PUNCTUATION_TYPE, ',', 'Arguments must be separated by a comma');

                    // if the comma above was a trailing comma, early exit the argument parse loop
                    if ($stream->test(Token::PUNCTUATION_TYPE, ')')) {
                        break;
                    }
                }

                if ($stream->nextIf(Token::OPERATOR_TYPE, '...')) {
                    $token = $stream->expect(Token::NAME_TYPE, null, 'A variadic argument must be a name');
                    $variadicName = (new LocalVariable($token->getValue(), $token->getLine()))->getAttribute('name');
                    if (str_starts_with($variadicName, TempNameExpression::RESERVED_NAME_PREFIX)) {
                        $variadicName = substr($variadicName, \strlen(TempNameExpression::RESERVED_NAME_PREFIX));
                    }
                    if ($stream->test(Token::OPERATOR_TYPE, '=')) {
                        throw new SyntaxError(\sprintf('The variadic argument "%s" in macro "%s" cannot have a default value.', $variadicName, $macroName), $token->getLine(), $stream->getSourceContext());
                    }
                    if ($stream->nextIf(Token::PUNCTUATION_TYPE, ',') && !$stream->test(Token::PUNCTUATION_TYPE, ')')) {
                        throw new SyntaxError(\sprintf('The variadic argument "%s" in macro "%s" must be the last one.', $variadicName, $macroName), $token->getLine(), $stream->getSourceContext());
                    }

                    break;
                }

                $token = $stream->expect(Token::NAME_TYPE, null, 'An argument must be a name');
                $name = new LocalVariable($token->getValue(), $token->getLine());
                NodeDocumentation::add($name, $token);
                if ($token = $stream->nextIf(Token::OPERATOR_TYPE, '=')) {
                    $default = $this->parser->parseExpression();
                } else {
                    $default = new ConstantExpression(null, $this->parser->getCurrentToken()->getLine());
                    $default->setAttribute('is_implicit', true);
                }

                if (!$this->checkConstantExpression($default)) {
                    throw new SyntaxError('A default value for an argument must be a constant (a boolean, a string, a number, a sequence, or a mapping).', $token->getLine(), $stream->getSourceContext());
                }
                $arguments->addElement($default, $name);
            }
            $stream->expect(Token::PUNCTUATION_TYPE, ')', 'A list of arguments must be closed by a parenthesis');

            return [$arguments, $variadicName];
        }

        // checks that the node only contains "constant" elements
        private function checkConstantExpression(Node $node): bool
        {
            if (!($node instanceof ConstantExpression || $node instanceof ArrayExpression
                || $node instanceof NegUnary || $node instanceof PosUnary
            )) {
                return false;
            }

            foreach ($node as $n) {
                if (!$this->checkConstantExpression($n)) {
                    return false;
                }
            }

            return true;
        }
    }
}

namespace Shopware\PHPExtension\Twig\TokenParser {
    use Shopware\PHPExtension\Twig\Error\SyntaxError;
    use Shopware\PHPExtension\Twig\Node\IncludeNode;
    use Shopware\PHPExtension\Twig\Node\Node;
    use Shopware\PHPExtension\Twig\Node\SandboxNode;
    use Shopware\PHPExtension\Twig\Node\TextNode;
    use Shopware\PHPExtension\Twig\Token;

    final class SandboxTokenParser extends AbstractTokenParser
    {
        public function parse(Token $token): Node
        {
            $stream = $this->parser->getStream();
            \Shopware\PHPExtension\Twig\Internal\Operations::deprecate('twig/twig', '3.15', \sprintf('The "sandbox" tag is deprecated in "%s" at line %d.', $stream->getSourceContext()->getName(), $token->getLine()));

            $stream->expect(Token::BLOCK_END_TYPE);
            $body = $this->parser->subparse([$this, 'decideBlockEnd'], true);
            $stream->expect(Token::BLOCK_END_TYPE);

            // in a sandbox tag, only include tags are allowed
            if ($body instanceof IncludeNode) {
                $body->setAttribute('sandboxed', true);
            } else {
                foreach ($body as $node) {
                    if ($node instanceof TextNode && ctype_space($node->getAttribute('data'))) {
                        continue;
                    }

                    if (!$node instanceof IncludeNode) {
                        throw new SyntaxError('Only "include" tags are allowed within a "sandbox" section.', $node->getTemplateLine(), $stream->getSourceContext());
                    }

                    $node->setAttribute('sandboxed', true);
                }
            }

            return new SandboxNode($body, $token->getLine());
        }

        public function decideBlockEnd(Token $token): bool
        {
            return $token->test('endsandbox');
        }

        public function getTag(): string
        {
            return 'sandbox';
        }
    }
}

namespace Shopware\PHPExtension\Twig\TokenParser {
    use Shopware\PHPExtension\Twig\Error\SyntaxError;
    use Shopware\PHPExtension\Twig\Node\Node;
    use Shopware\PHPExtension\Twig\Node\Nodes;
    use Shopware\PHPExtension\Twig\Node\SetNode;
    use Shopware\PHPExtension\Twig\Token;

    final class SetTokenParser extends AbstractTokenParser
    {
        public function parse(Token $token): Node
        {
            $lineno = $token->getLine();
            $stream = $this->parser->getStream();
            $names = $this->parseAssignmentExpression();

            $capture = false;
            if ($stream->nextIf(Token::OPERATOR_TYPE, '=')) {
                $values = $this->parseMultitargetExpression();

                $stream->expect(Token::BLOCK_END_TYPE);

                if (\count($names) !== \count($values)) {
                    throw new SyntaxError('When using set, you must have the same number of variables and assignments.', $stream->getCurrent()->getLine(), $stream->getSourceContext());
                }
            } else {
                $capture = true;

                if (\count($names) > 1) {
                    throw new SyntaxError('When using set with a block, you cannot have a multi-target.', $stream->getCurrent()->getLine(), $stream->getSourceContext());
                }

                $stream->expect(Token::BLOCK_END_TYPE);

                $values = $this->parser->subparse([$this, 'decideBlockEnd'], true);
                $stream->expect(Token::BLOCK_END_TYPE);
            }

            return new SetNode($capture, $names, $values, $lineno);
        }

        public function decideBlockEnd(Token $token): bool
        {
            return $token->test('endset');
        }

        public function getTag(): string
        {
            return 'set';
        }

        private function parseMultitargetExpression(): Nodes
        {
            $targets = [];
            while (true) {
                $targets[] = $this->parser->parseExpression();
                if (!$this->parser->getStream()->nextIf(Token::PUNCTUATION_TYPE, ',')) {
                    break;
                }
            }

            return new Nodes($targets);
        }
    }
}

namespace Shopware\PHPExtension\Twig\TokenParser {
    use Shopware\PHPExtension\Twig\Error\SyntaxError;
    use Shopware\PHPExtension\Twig\Node\Node;
    use Shopware\PHPExtension\Twig\Parser;
    use Shopware\PHPExtension\Twig\Token;

    interface TokenParserInterface
    {
        /**
         * Sets the parser associated with this token parser.
         */
        public function setParser(Parser $parser): void;

        /**
         * Parses a token and returns a node.
         *
         * @return Node
         *
         * @throws SyntaxError
         */
        public function parse(Token $token);

        /**
         * Gets the tag name associated with this token parser.
         *
         * @return string
         */
        public function getTag();
    }
}

namespace Shopware\PHPExtension\Twig\TokenParser {
    use Shopware\PHPExtension\Twig\Error\SyntaxError;
    use Shopware\PHPExtension\Twig\Node\Node;
    use Shopware\PHPExtension\Twig\Node\NodeDocumentation;
    use Shopware\PHPExtension\Twig\Node\TypeNode;
    use Shopware\PHPExtension\Twig\Node\TypesNode;
    use Shopware\PHPExtension\Twig\Token;
    use Shopware\PHPExtension\Twig\TokenStream;

    final class TypesTokenParser extends AbstractTokenParser
    {
        public function parse(Token $token): Node
        {
            $stream = $this->parser->getStream();
            [$types, $nodes] = $this->parseSimpleMappingExpression($stream);
            $stream->expect(Token::BLOCK_END_TYPE);

            $node = new TypesNode($types, $token->getLine());
            foreach ($nodes as $name => $type) {
                $node->setNode($name, $type);
            }

            return $node;
        }

        /**
         * @return array{array<string, array{type: string, optional: bool}>, array<string, TypeNode>}
         *
         * @throws SyntaxError
         */
        private function parseSimpleMappingExpression(TokenStream $stream): array
        {
            $enclosed = null !== $stream->nextIf(Token::PUNCTUATION_TYPE, '{');
            $types = [];
            $nodes = [];
            $first = true;
            while (!($stream->test(Token::PUNCTUATION_TYPE, '}') || $stream->test(Token::BLOCK_END_TYPE))) {
                if (!$first) {
                    $stream->expect(Token::PUNCTUATION_TYPE, ',', 'A type string must be followed by a comma');

                    // trailing ,?
                    if ($stream->test(Token::PUNCTUATION_TYPE, '}') || $stream->test(Token::BLOCK_END_TYPE)) {
                        break;
                    }
                }
                $first = false;

                $nameToken = $stream->expect(Token::NAME_TYPE);

                if ($stream->nextIf(Token::OPERATOR_TYPE, '?:')) {
                    $isOptional = true;
                } else {
                    $isOptional = null !== $stream->nextIf(Token::OPERATOR_TYPE, '?');
                    $stream->expect(Token::PUNCTUATION_TYPE, ':', 'A type name must be followed by a colon (:)');
                }

                $valueToken = $stream->expect(Token::STRING_TYPE);

                $types[$nameToken->getValue()] = [
                    'type' => $valueToken->getValue(),
                    'optional' => $isOptional,
                ];
                $node = new TypeNode($nameToken->getValue(), $valueToken->getValue(), $isOptional, $nameToken->getLine());
                NodeDocumentation::add($node, $nameToken);
                $nodes[$nameToken->getValue()] = $node;
            }

            if ($enclosed) {
                $stream->expect(Token::PUNCTUATION_TYPE, '}', 'An opened mapping is not properly closed');
            }

            return [$types, $nodes];
        }

        public function getTag(): string
        {
            return 'types';
        }
    }
}

namespace Shopware\PHPExtension\Twig\TokenParser {
    use Shopware\PHPExtension\Twig\Error\SyntaxError;
    use Shopware\PHPExtension\Twig\Node\ConfigNode;
    use Shopware\PHPExtension\Twig\Node\Expression\ConstantExpression;
    use Shopware\PHPExtension\Twig\Node\Node;
    use Shopware\PHPExtension\Twig\Node\Nodes;
    use Shopware\PHPExtension\Twig\Token;

    final class UseTokenParser extends AbstractTokenParser
    {
        public function parse(Token $token): Node
        {
            $template = $this->parser->parseExpression();
            $stream = $this->parser->getStream();

            if (!$template instanceof ConstantExpression) {
                throw new SyntaxError('The template references in a "use" statement must be a string.', $stream->getCurrent()->getLine(), $stream->getSourceContext());
            }

            $targets = [];
            if ($stream->nextIf('with')) {
                while (true) {
                    $name = $stream->expect(Token::NAME_TYPE)->getValue();

                    $alias = $name;
                    if ($stream->nextIf('as')) {
                        $alias = $stream->expect(Token::NAME_TYPE)->getValue();
                    }

                    $targets[$name] = new ConstantExpression($alias, -1);

                    if (!$stream->nextIf(Token::PUNCTUATION_TYPE, ',')) {
                        break;
                    }
                }
            }

            $stream->expect(Token::BLOCK_END_TYPE);

            $this->parser->addTrait(new Nodes(['template' => $template, 'targets' => new Nodes($targets)]));

            return new ConfigNode($token->getLine());
        }

        public function getTag(): string
        {
            return 'use';
        }
    }
}

namespace Shopware\PHPExtension\Twig\TokenParser {
    use Shopware\PHPExtension\Twig\Node\Node;
    use Shopware\PHPExtension\Twig\Node\WithNode;
    use Shopware\PHPExtension\Twig\Token;

    final class WithTokenParser extends AbstractTokenParser
    {
        public function parse(Token $token): Node
        {
            $stream = $this->parser->getStream();

            $variables = null;
            $only = false;
            if (!$stream->test(Token::BLOCK_END_TYPE)) {
                $variables = $this->parser->parseExpression();
                $only = (bool) $stream->nextIf(Token::NAME_TYPE, 'only');
            }

            $stream->expect(Token::BLOCK_END_TYPE);

            $body = $this->parser->subparse([$this, 'decideWithEnd'], true);

            $stream->expect(Token::BLOCK_END_TYPE);

            return new WithNode($body, $variables, $only, $token->getLine());
        }

        public function decideWithEnd(Token $token): bool
        {
            return $token->test('endwith');
        }

        public function getTag(): string
        {
            return 'with';
        }
    }
}

namespace Shopware\PHPExtension\Twig {
    use Shopware\PHPExtension\Twig\Error\SyntaxError;

    final class TokenStream
    {
        private $current = 0;

        public function __construct(
            private array $tokens,
            private ?Source $source = null,
        ) {
            if (null === $this->source) {
                \Shopware\PHPExtension\Twig\Internal\Operations::deprecate('twig/twig', '3.16', \sprintf('Not passing a "%s" object to "%s" constructor is deprecated.', Source::class, __CLASS__));

                $this->source = new Source('', '');
            }
        }

        public function __toString(): string
        {
            return implode("\n", $this->tokens);
        }

        public function injectTokens(array $tokens): void
        {
            $this->tokens = array_merge(\array_slice($this->tokens, 0, $this->current), $tokens, \array_slice($this->tokens, $this->current));
        }

        /**
         * Sets the pointer to the next token and returns the old one.
         */
        public function next(): Token
        {
            if (!isset($this->tokens[++$this->current])) {
                throw new SyntaxError('Unexpected end of template.', $this->tokens[$this->current - 1]->getLine(), $this->source);
            }

            return $this->tokens[$this->current - 1];
        }

        /**
         * Tests a token, sets the pointer to the next one and returns it or throws a syntax error.
         *
         * @return Token|null The next token if the condition is true, null otherwise
         */
        public function nextIf($primary, $secondary = null)
        {
            return $this->tokens[$this->current]->test($primary, $secondary) ? $this->next() : null;
        }

        /**
         * Tests a token and returns it or throws a syntax error.
         */
        public function expect($type, $value = null, ?string $message = null): Token
        {
            $token = $this->tokens[$this->current];
            if (!$token->test($type, $value)) {
                $line = $token->getLine();
                throw new SyntaxError(\sprintf('%sUnexpected token "%s"%s ("%s" expected%s).',
                    $message ? $message.'. ' : '',
                    $token->toEnglish(),
                    $token->getValue() ? \sprintf(' of value "%s"', $token->getValue()) : '',
                    Token::typeToEnglish($type), $value ? \sprintf(' with value "%s"', $value) : ''),
                    $line,
                    $this->source,
                    columnno: $this->source->getColumn($token->getOffset() ?? -1),
                );
            }
            $this->next();

            return $token;
        }

        /**
         * Looks at the next token.
         */
        public function look(int $number = 1): Token
        {
            if (!isset($this->tokens[$this->current + $number])) {
                throw new SyntaxError('Unexpected end of template.', $this->tokens[$this->current + $number - 1]->getLine(), $this->source);
            }

            return $this->tokens[$this->current + $number];
        }

        /**
         * Tests the current token.
         */
        public function test($primary, $secondary = null): bool
        {
            return $this->tokens[$this->current]->test($primary, $secondary);
        }

        /**
         * Checks if end of stream was reached.
         */
        public function isEOF(): bool
        {
            return $this->tokens[$this->current]->test(Token::EOF_TYPE);
        }

        public function getCurrent(): Token
        {
            return $this->tokens[$this->current];
        }

        public function getSourceContext(): Source
        {
            return $this->source;
        }
    }
}

namespace Shopware\PHPExtension\Twig {
    use Shopware\PHPExtension\Twig\Error\RuntimeError;
    use Shopware\PHPExtension\Twig\Node\Expression\TempNameExpression;

    final class TwigMacro
    {
        /**
         * @var array<string, int>
         */
        private array $argumentIndexes = [];

        /**
         * @var array<string, true>
         */
        private array $requiredNames = [];

        /**
         * Twig argument names that do not match their compiled closure parameter name
         * (reserved names get prefixed by the compiler). Only needed by callLegacy()'s
         * native binding; to be removed in 4.0 together with it.
         *
         * @var array<string, string>
         */
        private array $renamedArguments = [];

        private int $requiredCount = 0;

        /**
         * @param \Closure(mixed...): (string|Markup) $body      The compiled macro body, invoked with the bound arguments in definition order
         * @param array<string, bool>                 $arguments The declared argument names mapped to whether they have a default value, in definition order
         */
        public function __construct(
            private string $name,
            private \Closure $body,
            private array $arguments = [],
            private bool $variadic = false,
        ) {
            $i = 0;
            foreach ($arguments as $argName => $hasDefault) {
                $this->argumentIndexes[$argName] = $i;
                if (\in_array($argName, TempNameExpression::RESERVED_NAMES, true)) {
                    $this->renamedArguments[$argName] = TempNameExpression::RESERVED_NAME_PREFIX.$argName;
                }
                if (!$hasDefault) {
                    $this->requiredCount = $i + 1;
                    $this->requiredNames[$argName] = true;
                }
                ++$i;
            }
        }

        /**
         * Invokes the macro the way Twig 3.x always has (lenient argument handling),
         * while reporting the cases that will become errors in Twig 4.0.
         *
         * In 4.0, this becomes the strict call() method: the scan below already detects
         * every deprecated case, so triggerLegacyDeprecations() turns into upfront
         * throws and the rest stays as is.
         *
         * @param array<int|string, mixed> $arguments Positional arguments keyed by their integer position
         *                                            and named arguments keyed by their name
         * @param Source                   $source    The source of the template making the call, used to enrich errors
         * @param int                      $lineno    The line of the call in that template, used to enrich errors
         */
        public function callLegacy(array $arguments, Source $source, int $lineno): string|Markup
        {
            // Spreading the arguments as-is is equivalent to resolving them: PHP binds
            // them natively, maps the named ones onto their parameter, fills the
            // defaults, and collects the extra ones into the variadic bucket. Only the
            // cases where PHP would report its own error (with closure-centric wording)
            // are detected upfront and turned into Twig errors.
            if (array_is_list($arguments)) {
                $count = \count($arguments);
                if ($count < $this->requiredCount || (!$this->variadic && $count > \count($this->arguments))) {
                    $this->triggerLegacyDeprecations($arguments, $count, $source, $lineno);
                }

                return ($this->body)(...$arguments);
            }

            // Every declared argument is named: none can be missing, unknown, duplicated, or misordered.
            if (\count($arguments) === \count($this->arguments) && !array_diff_key($arguments, $this->argumentIndexes)) {
                return ($this->body)(...$this->renameArguments($arguments));
            }

            $positionalCount = 0;
            $namedRequired = 0;
            $sawNamed = false;
            $misordered = false;
            $duplicate = null;
            $hasUnknownNamed = false;
            foreach ($arguments as $key => $value) {
                if (\is_int($key)) {
                    $misordered = $misordered || $sawNamed;
                    ++$positionalCount;
                } else {
                    $sawNamed = true;
                    if (null === $i = $this->argumentIndexes[$key] ?? null) {
                        $hasUnknownNamed = true;
                    } else {
                        if (null === $duplicate && $i < $positionalCount) {
                            $duplicate = $key;
                        }
                        if (isset($this->requiredNames[$key])) {
                            ++$namedRequired;
                        }
                    }
                }
            }

            if ($misordered) {
                throw new RuntimeError(\sprintf('Positional arguments cannot be used after named arguments for macro "%s".', $this->name), $lineno, $source);
            }
            if (null !== $duplicate) {
                throw new RuntimeError(\sprintf('Argument "%s" is defined twice for macro "%s".', $duplicate, $this->name), $lineno, $source);
            }

            // For a fully named call, the coverage of the required arguments is exact; a
            // mixed call falls back to the precise (and slower) per-argument check.
            $mayMissRequired = 0 === $positionalCount
                ? $namedRequired < \count($this->requiredNames)
                : $positionalCount < $this->requiredCount;

            if ($mayMissRequired || (!$this->variadic && ($hasUnknownNamed || $positionalCount > \count($this->arguments)))) {
                $this->triggerLegacyDeprecations($arguments, $positionalCount, $source, $lineno);
            }

            return ($this->body)(...$this->renameArguments($arguments));
        }

        /**
         * @param array<int|string, mixed> $arguments
         *
         * @return array<int|string, mixed>
         */
        private function renameArguments(array $arguments): array
        {
            foreach ($this->renamedArguments as $name => $parameterName) {
                if (\array_key_exists($name, $arguments)) {
                    $arguments[$parameterName] = $arguments[$name];
                    unset($arguments[$name]);
                }
            }

            return $arguments;
        }

        /**
         * To be removed in 4.0 (these deprecated cases become hard errors).
         *
         * @param array<int|string, mixed> $arguments The full argument array; string keys are the named arguments
         */
        private function triggerLegacyDeprecations(array $arguments, int $positionalCount, Source $source, int $lineno): void
        {
            if ($positionalCount < $this->requiredCount) {
                foreach ($this->requiredNames as $argName => $required) {
                    if ($this->argumentIndexes[$argName] < $positionalCount || \array_key_exists($argName, $arguments)) {
                        continue;
                    }

                    \Shopware\PHPExtension\Twig\Internal\Operations::deprecate('twig/twig', '3.29', 'Not passing a value for the "%s" argument of macro "%s" is deprecated and the argument will be required in Twig 4.0; give it a default value in the macro definition or pass a value when calling it (in "%s" at line %d).', $argName, $this->name, $source->getName(), $lineno);
                }
            }

            if ($this->variadic) {
                return;
            }

            if ($positionalCount > \count($this->arguments)) {
                \Shopware\PHPExtension\Twig\Internal\Operations::deprecate('twig/twig', '3.29', 'Passing more arguments than the macro "%s" accepts is deprecated and will throw in Twig 4.0; declare a variadic argument ("...name") in the macro definition to accept extra arguments (in "%s" at line %d).', $this->name, $source->getName(), $lineno);
            }

            foreach ($arguments as $name => $value) {
                if (\is_string($name) && !isset($this->argumentIndexes[$name])) {
                    \Shopware\PHPExtension\Twig\Internal\Operations::deprecate('twig/twig', '3.29', 'Passing the unknown named argument "%s" to the macro "%s" is deprecated and will throw in Twig 4.0; declare a variadic argument ("...name") in the macro definition to accept it (in "%s" at line %d).', $name, $this->name, $source->getName(), $lineno);
                }
            }
        }
    }
}

namespace Shopware\PHPExtension\Twig\Util {
    use Shopware\PHPExtension\Twig\Error\SyntaxError;
    use Shopware\PHPExtension\Twig\Node\Expression\ArrayExpression;
    use Shopware\PHPExtension\Twig\Node\Expression\ConstantExpression;
    use Shopware\PHPExtension\Twig\Node\Expression\VariadicExpression;
    use Shopware\PHPExtension\Twig\Node\Node;
    use Shopware\PHPExtension\Twig\TwigCallableInterface;

    final class CallableArgumentsExtractor
    {
        private ReflectionCallable $rc;

        public function __construct(
            private Node $node,
            private TwigCallableInterface $twigCallable,
        ) {
            $this->rc = new ReflectionCallable($twigCallable);
        }

        /**
         * @return array<Node>
         */
        public function extractArguments(Node $arguments): array
        {
            $extractedArguments = [];
            $extractedArgumentNameMap = [];
            $named = false;
            foreach ($arguments as $name => $node) {
                if (!\is_int($name)) {
                    $named = true;
                } elseif ($named) {
                    throw new SyntaxError(\sprintf('Positional arguments cannot be used after named arguments for %s "%s".', $this->twigCallable->getType(), $this->twigCallable->getName()), $this->node->getTemplateLine(), $this->node->getSourceContext());
                }

                $extractedArguments[$normalizedName = $this->normalizeName($name)] = $node;
                $extractedArgumentNameMap[$normalizedName] = $name;
            }

            if (!$named && !$this->twigCallable->isVariadic()) {
                $min = $this->twigCallable->getMinimalNumberOfRequiredArguments();
                if (\count($extractedArguments) < $this->rc->getReflector()->getNumberOfRequiredParameters() - $min) {
                    $argName = $this->toSnakeCase($this->rc->getReflector()->getParameters()[$min + \count($extractedArguments)]->getName());

                    throw new SyntaxError(\sprintf('Value for argument "%s" is required for %s "%s".', $argName, $this->twigCallable->getType(), $this->twigCallable->getName()), $this->node->getTemplateLine(), $this->node->getSourceContext());
                }

                return $extractedArguments;
            }

            if (!$callable = $this->twigCallable->getCallable()) {
                if ($named) {
                    throw new SyntaxError(\sprintf('Named arguments are not supported for %s "%s".', $this->twigCallable->getType(), $this->twigCallable->getName()));
                }

                throw new SyntaxError(\sprintf('Arbitrary positional arguments are not supported for %s "%s".', $this->twigCallable->getType(), $this->twigCallable->getName()));
            }

            [$callableParameters, $isPhpVariadic] = $this->getCallableParameters();
            $arguments = [];
            $callableParameterNames = [];
            $missingArguments = [];
            $optionalArguments = [];
            $pos = 0;
            foreach ($callableParameters as $callableParameter) {
                $callableParameterName = $callableParameter->name;
                if (\PHP_VERSION_ID >= 80000 && 'range' === $callable) {
                    if ('start' === $callableParameterName) {
                        $callableParameterName = 'low';
                    } elseif ('end' === $callableParameterName) {
                        $callableParameterName = 'high';
                    }
                }

                $callableParameterNames[] = $callableParameterName;
                $normalizedCallableParameterName = $this->normalizeName($callableParameterName);

                if (\array_key_exists($normalizedCallableParameterName, $extractedArguments)) {
                    if (\array_key_exists($pos, $extractedArguments)) {
                        throw new SyntaxError(\sprintf('Argument "%s" is defined twice for %s "%s".', $callableParameterName, $this->twigCallable->getType(), $this->twigCallable->getName()), $this->node->getTemplateLine(), $this->node->getSourceContext());
                    }

                    if (\count($missingArguments)) {
                        throw new SyntaxError(\sprintf(
                            'Argument "%s" could not be assigned for %s "%s(%s)" because it is mapped to an internal PHP function which cannot determine default value for optional argument%s "%s".',
                            $callableParameterName, $this->twigCallable->getType(), $this->twigCallable->getName(), implode(', ', array_map([$this, 'toSnakeCase'], $callableParameterNames)), \count($missingArguments) > 1 ? 's' : '', implode('", "', $missingArguments)
                        ), $this->node->getTemplateLine(), $this->node->getSourceContext());
                    }

                    $arguments = array_merge($arguments, $optionalArguments);
                    $arguments[] = $extractedArguments[$normalizedCallableParameterName];
                    unset($extractedArguments[$normalizedCallableParameterName]);
                    $optionalArguments = [];
                } elseif (\array_key_exists($pos, $extractedArguments)) {
                    $arguments = array_merge($arguments, $optionalArguments);
                    $arguments[] = $extractedArguments[$pos];
                    unset($extractedArguments[$pos]);
                    $optionalArguments = [];
                    ++$pos;
                } elseif ($callableParameter->isDefaultValueAvailable()) {
                    $optionalArguments[] = new ConstantExpression($callableParameter->getDefaultValue(), $this->node->getTemplateLine());
                } elseif ($callableParameter->isOptional()) {
                    if (!$extractedArguments) {
                        break;
                    }

                    $missingArguments[] = $callableParameterName;
                } else {
                    throw new SyntaxError(\sprintf('Value for argument "%s" is required for %s "%s".', $this->toSnakeCase($callableParameterName), $this->twigCallable->getType(), $this->twigCallable->getName()), $this->node->getTemplateLine(), $this->node->getSourceContext());
                }
            }

            if ($this->twigCallable->isVariadic()) {
                $arbitraryArguments = $isPhpVariadic ? new VariadicExpression([], $this->node->getTemplateLine()) : new ArrayExpression([], $this->node->getTemplateLine());
                foreach ($extractedArguments as $key => $value) {
                    if (\is_int($key)) {
                        $arbitraryArguments->addElement($value);
                    } else {
                        $originalKey = $extractedArgumentNameMap[$key];
                        if ($originalKey !== $this->toSnakeCase($originalKey)) {
                            \Shopware\PHPExtension\Twig\Internal\Operations::deprecate('twig/twig', '3.15', \sprintf('Using "snake_case" for variadic arguments is required for a smooth upgrade with Twig 4.0; rename "%s" to "%s" in "%s" at line %d.', $originalKey, $this->toSnakeCase($originalKey), $this->node->getSourceContext()->getName(), $this->node->getTemplateLine()));
                        }
                        $arbitraryArguments->addElement($value, new ConstantExpression($this->toSnakeCase($originalKey), $this->node->getTemplateLine()));
                        // I Twig 4.0, don't convert the key:
                        // $arbitraryArguments->addElement($value, new ConstantExpression($originalKey, $this->node->getTemplateLine()));
                    }
                    unset($extractedArguments[$key]);
                }

                if ($arbitraryArguments->count()) {
                    $arguments = array_merge($arguments, $optionalArguments);
                    $arguments[] = $arbitraryArguments;
                }
            }

            if ($extractedArguments) {
                $unknownArgument = null;
                foreach ($extractedArguments as $extractedArgument) {
                    if ($extractedArgument instanceof Node) {
                        $unknownArgument = $extractedArgument;
                        break;
                    }
                }

                throw new SyntaxError(
                    \sprintf(
                        'Unknown argument%s "%s" for %s "%s(%s)".',
                        \count($extractedArguments) > 1 ? 's' : '', implode('", "', array_keys($extractedArguments)), $this->twigCallable->getType(), $this->twigCallable->getName(), implode(', ', array_map([$this, 'toSnakeCase'], $callableParameterNames))
                    ),
                    $unknownArgument ? $unknownArgument->getTemplateLine() : $this->node->getTemplateLine(),
                    $unknownArgument ? $unknownArgument->getSourceContext() : $this->node->getSourceContext()
                );
            }

            return $arguments;
        }

        private function normalizeName(string $name): string
        {
            return strtolower(str_replace('_', '', $name));
        }

        private function toSnakeCase(string $name): string
        {
            return strtolower(preg_replace(['/([A-Z]+)([A-Z][a-z])/', '/([a-z0-9])([A-Z])/'], '\1_\2', $name));
        }

        private function getCallableParameters(): array
        {
            $parameters = $this->rc->getTwigParameters($this->node->hasNode('node'));

            $isPhpVariadic = false;
            if ($this->twigCallable->isVariadic()) {
                $argument = end($parameters);
                $isArray = $argument && $argument->hasType() && $argument->getType() instanceof \ReflectionNamedType && 'array' === $argument->getType()->getName();
                if ($isArray && $argument->isDefaultValueAvailable() && [] === $argument->getDefaultValue()) {
                    array_pop($parameters);
                } elseif ($argument && $argument->isVariadic()) {
                    array_pop($parameters);
                    $isPhpVariadic = true;
                } else {
                    throw new SyntaxError(\sprintf('The last parameter of "%s" for %s "%s" must be an array with default value, eg. "array $arg = []".', $this->rc->getName(), $this->twigCallable->getType(), $this->twigCallable->getName()));
                }
            }

            return [$parameters, $isPhpVariadic];
        }
    }
}

namespace Shopware\PHPExtension\Twig\Util {
    use Shopware\PHPExtension\Twig\Environment;
    use Shopware\PHPExtension\Twig\Node\Expression\FilterExpression;
    use Shopware\PHPExtension\Twig\Node\Expression\FunctionExpression;
    use Shopware\PHPExtension\Twig\Node\Expression\TestExpression;
    use Shopware\PHPExtension\Twig\Node\Node;
    use Shopware\PHPExtension\Twig\TwigCallableInterface;

    final class CallableParameters
    {
        /**
         * Returns the PHP parameters of a Filter/Function/Test call mapped to its
         * template-level arguments.
         *
         * The parameters Twig injects automatically
         * (`needs_charset/environment/context/is_sandboxed`) and the bound
         * `arguments` are stripped. For a filter, the first returned parameter is
         * the filter's input value. Returns null when reflection fails or the node
         * is not a callable expression.
         *
         * @return list<\ReflectionParameter>|null
         */
        public static function fromNode(Node $node, Environment $env): ?array
        {
            if (!$node instanceof FilterExpression && !$node instanceof FunctionExpression && !$node instanceof TestExpression) {
                return null;
            }

            $callable = self::resolveTwigCallable($node, $env);
            if (null === $callable || null === $callable->getCallable()) {
                return null;
            }

            try {
                return (new ReflectionCallable($callable))->getTwigParameters();
            } catch (\LogicException) {
                return null;
            }
        }

        /**
         * Returns true when a PHP parameter type proves the value reaching it
         * cannot implicitly string-coerce (directly or by iterating it).
         *
         * Safe: `int`, `float`, `bool`, `null`, `false`, `true`, `void`, `never`,
         * enums, and `final` class types that are neither `Stringable` nor
         * `Traversable`.
         *
         * Unsafe: `string`, `array`, `iterable`, `mixed`, `object`,
         * untyped, interfaces, non-final classes, and any type that is
         * `Stringable` or `Traversable`. Interfaces and non-final classes are
         * open: a subtype could add `Stringable`/`Traversable` and reach the host
         * code, bypassing the `__toString` policy, so only a `final` class (enums
         * included) is closed enough.
         *
         * @param \ReflectionClass|null $scope resolves the relative types `self`/`parent`/`static` (which
         *                                     older PHP versions report verbatim instead of the declaring class)
         */
        public static function isStringCoercionSafe(?\ReflectionType $type, ?\ReflectionClass $scope = null): bool
        {
            if (null === $type) {
                return false;
            }

            // A union value is one of its members, so every member must be safe.
            if ($type instanceof \ReflectionUnionType) {
                foreach ($type->getTypes() as $t) {
                    if (!self::isStringCoercionSafe($t, $scope)) {
                        return false;
                    }
                }

                return true;
            }

            // An intersection value satisfies all its members at once. A safe
            // member is necessarily a final class, which pins the concrete class,
            // so the value is that non-coercible class whatever the other members.
            if ($type instanceof \ReflectionIntersectionType) {
                foreach ($type->getTypes() as $t) {
                    if (self::isStringCoercionSafe($t, $scope)) {
                        return true;
                    }
                }

                return false;
            }

            if (!$type instanceof \ReflectionNamedType) {
                return false;
            }

            $name = $type->getName();

            if ($type->isBuiltin()) {
                return match ($name) {
                    // `null` (e.g. as a union member) cannot have a __toString.
                    'null', 'int', 'float', 'bool', 'true', 'false', 'void', 'never' => true,
                    default => false, // string, array, iterable, object, mixed, callable
                };
            }

            // Resolve `self`/`parent`/`static` to the concrete class
            // `static` is treated like `self` since a `final` class cannot be subclassed anyway
            $class = match ($name) {
                'self', 'static' => $scope,
                'parent' => $scope ? ($scope->getParentClass() ?: null) : null,
                default => class_exists($name, false) ? new \ReflectionClass($name) : null,
            };

            // Interfaces and non-final classes are open: a subtype could add
            // Stringable/Traversable, so only a final non-coercible class is safe
            if (null === $class) {
                return false;
            }
            if (is_a($class->getName(), \Stringable::class, true) || is_a($class->getName(), \Traversable::class, true)) {
                return false;
            }

            return $class->isFinal();
        }

        private static function resolveTwigCallable(Node $node, Environment $env): ?TwigCallableInterface
        {
            if ($node->hasAttribute('twig_callable')) {
                return $node->getAttribute('twig_callable');
            }
            if (!$node->hasAttribute('name')) {
                return null;
            }
            $name = $node->getAttribute('name');
            try {
                return match (true) {
                    $node instanceof FilterExpression => $env->getFilter($name),
                    $node instanceof FunctionExpression => $env->getFunction($name),
                    $node instanceof TestExpression => $env->getTest($name),
                };
            } catch (\Throwable) {
                return null;
            }
        }
    }
}

namespace Shopware\PHPExtension\Twig\Util {
    use Shopware\PHPExtension\Twig\Node\Expression\CallExpression;
    use Shopware\PHPExtension\Twig\TwigCallableInterface;

    final class ReflectionCallable
    {
        private $reflector;
        private $callable;
        private $name;

        public function __construct(
            private TwigCallableInterface $twigCallable,
        ) {
            $callable = $twigCallable->getCallable();
            if (\is_string($callable) && false !== $pos = strpos($callable, '::')) {
                $callable = [substr($callable, 0, $pos), substr($callable, 2 + $pos)];
            }

            if (\is_array($callable) && method_exists($callable[0], $callable[1])) {
                $this->reflector = $r = new \ReflectionMethod($callable[0], $callable[1]);
                $this->callable = $callable;
                $this->name = $r->class.'::'.$r->name;

                return;
            }

            $checkVisibility = $callable instanceof \Closure;
            try {
                $closure = \Closure::fromCallable($callable);
            } catch (\TypeError $e) {
                throw new \LogicException(\sprintf('Callback for %s "%s" is not callable in the current scope.', $twigCallable->getType(), $twigCallable->getName()), 0, $e);
            }
            $this->reflector = $r = new \ReflectionFunction($closure);

            if (str_contains($r->name, '{closure')) {
                $this->callable = $callable;
                $this->name = 'Closure';

                return;
            }

            if ($object = $r->getClosureThis()) {
                $callable = [$object, $r->name];
                $this->name = get_debug_type($object).'::'.$r->name;
            } elseif (\PHP_VERSION_ID >= 80111 && $class = $r->getClosureCalledClass()) {
                $callable = [$class->name, $r->name];
                $this->name = $class->name.'::'.$r->name;
            } elseif (\PHP_VERSION_ID < 80111 && $class = $r->getClosureScopeClass()) {
                $callable = [\is_array($callable) ? $callable[0] : $class->name, $r->name];
                $this->name = (\is_array($callable) ? $callable[0] : $class->name).'::'.$r->name;
            } else {
                $callable = $this->name = $r->name;
            }

            if ($checkVisibility && \is_array($callable) && method_exists(...$callable) && !(new \ReflectionMethod(...$callable))->isPublic()) {
                $callable = $r->getClosure();
            }

            $this->callable = $callable;
        }

        public function getReflector(): \ReflectionFunctionAbstract
        {
            return $this->reflector;
        }

        /**
         * Returns the PHP parameters that map to the callable's template-level
         * arguments.
         *
         * The parameters Twig injects automatically (the piped input value when
         * $stripInput is true, then needs_charset/environment/context/is_sandboxed)
         * and the bound arguments are stripped.
         *
         * @return list<\ReflectionParameter>
         */
        public function getTwigParameters(bool $stripInput = false): array
        {
            $parameters = $this->reflector->getParameters();
            if ($stripInput) {
                array_shift($parameters);
            }
            if ($this->twigCallable->needsCharset()) {
                array_shift($parameters);
            }
            if ($this->twigCallable->needsEnvironment()) {
                array_shift($parameters);
            }
            if ($this->twigCallable->needsContext()) {
                array_shift($parameters);
            }
            if (CallExpression::needsIsSandboxed($this->twigCallable)) {
                array_shift($parameters);
            }
            foreach ($this->twigCallable->getArguments() as $argument) {
                array_shift($parameters);
            }

            return array_values($parameters);
        }

        /**
         * @return callable
         */
        public function getCallable()
        {
            return $this->callable;
        }

        public function getName(): string
        {
            return $this->name;
        }
    }
}

namespace Shopware\PHPExtension\Twig\Internal\Php {
    use Shopware\PHPExtension\Twig\DeprecatedCallableInfo;
    use Shopware\PHPExtension\Twig\Environment;
    use Shopware\PHPExtension\Twig\Error\LoaderError;
    use Shopware\PHPExtension\Twig\Error\RuntimeError;
    use Shopware\PHPExtension\Twig\Error\SyntaxError;
    use Shopware\PHPExtension\Twig\ExpressionParser\Infix\ArrowExpressionParser;
    use Shopware\PHPExtension\Twig\ExpressionParser\Infix\AssignmentExpressionParser;
    use Shopware\PHPExtension\Twig\ExpressionParser\Infix\BinaryOperatorExpressionParser;
    use Shopware\PHPExtension\Twig\ExpressionParser\Infix\ConditionalTernaryExpressionParser;
    use Shopware\PHPExtension\Twig\ExpressionParser\Infix\DotExpressionParser;
    use Shopware\PHPExtension\Twig\ExpressionParser\Infix\FilterExpressionParser;
    use Shopware\PHPExtension\Twig\ExpressionParser\Infix\FunctionExpressionParser;
    use Shopware\PHPExtension\Twig\ExpressionParser\Infix\IsExpressionParser;
    use Shopware\PHPExtension\Twig\ExpressionParser\Infix\IsNotExpressionParser;
    use Shopware\PHPExtension\Twig\ExpressionParser\Infix\SquareBracketExpressionParser;
    use Shopware\PHPExtension\Twig\ExpressionParser\InfixAssociativity;
    use Shopware\PHPExtension\Twig\ExpressionParser\PrecedenceChange;
    use Shopware\PHPExtension\Twig\ExpressionParser\Prefix\GroupingExpressionParser;
    use Shopware\PHPExtension\Twig\ExpressionParser\Prefix\LiteralExpressionParser;
    use Shopware\PHPExtension\Twig\ExpressionParser\Prefix\SpreadExpressionParser;
    use Shopware\PHPExtension\Twig\ExpressionParser\Prefix\UnaryOperatorExpressionParser;
    use Shopware\PHPExtension\Twig\MacroNamespace;
    use Shopware\PHPExtension\Twig\Markup;
    use Shopware\PHPExtension\Twig\Node\Expression\AbstractExpression;
    use Shopware\PHPExtension\Twig\Node\Expression\Binary\AddBinary;
    use Shopware\PHPExtension\Twig\Node\Expression\Binary\AndBinary;
    use Shopware\PHPExtension\Twig\Node\Expression\Binary\BitwiseAndBinary;
    use Shopware\PHPExtension\Twig\Node\Expression\Binary\BitwiseOrBinary;
    use Shopware\PHPExtension\Twig\Node\Expression\Binary\BitwiseXorBinary;
    use Shopware\PHPExtension\Twig\Node\Expression\Binary\ConcatBinary;
    use Shopware\PHPExtension\Twig\Node\Expression\Binary\DivBinary;
    use Shopware\PHPExtension\Twig\Node\Expression\Binary\ElvisBinary;
    use Shopware\PHPExtension\Twig\Node\Expression\Binary\EndsWithBinary;
    use Shopware\PHPExtension\Twig\Node\Expression\Binary\EqualBinary;
    use Shopware\PHPExtension\Twig\Node\Expression\Binary\FloorDivBinary;
    use Shopware\PHPExtension\Twig\Node\Expression\Binary\GreaterBinary;
    use Shopware\PHPExtension\Twig\Node\Expression\Binary\GreaterEqualBinary;
    use Shopware\PHPExtension\Twig\Node\Expression\Binary\HasEveryBinary;
    use Shopware\PHPExtension\Twig\Node\Expression\Binary\HasSomeBinary;
    use Shopware\PHPExtension\Twig\Node\Expression\Binary\InBinary;
    use Shopware\PHPExtension\Twig\Node\Expression\Binary\LessBinary;
    use Shopware\PHPExtension\Twig\Node\Expression\Binary\LessEqualBinary;
    use Shopware\PHPExtension\Twig\Node\Expression\Binary\MatchesBinary;
    use Shopware\PHPExtension\Twig\Node\Expression\Binary\ModBinary;
    use Shopware\PHPExtension\Twig\Node\Expression\Binary\MulBinary;
    use Shopware\PHPExtension\Twig\Node\Expression\Binary\NotEqualBinary;
    use Shopware\PHPExtension\Twig\Node\Expression\Binary\NotInBinary;
    use Shopware\PHPExtension\Twig\Node\Expression\Binary\NotSameAsBinary;
    use Shopware\PHPExtension\Twig\Node\Expression\Binary\NullCoalesceBinary;
    use Shopware\PHPExtension\Twig\Node\Expression\Binary\OrBinary;
    use Shopware\PHPExtension\Twig\Node\Expression\Binary\PowerBinary;
    use Shopware\PHPExtension\Twig\Node\Expression\Binary\RangeBinary;
    use Shopware\PHPExtension\Twig\Node\Expression\Binary\SameAsBinary;
    use Shopware\PHPExtension\Twig\Node\Expression\Binary\SpaceshipBinary;
    use Shopware\PHPExtension\Twig\Node\Expression\Binary\StartsWithBinary;
    use Shopware\PHPExtension\Twig\Node\Expression\Binary\SubBinary;
    use Shopware\PHPExtension\Twig\Node\Expression\Binary\XorBinary;
    use Shopware\PHPExtension\Twig\Node\Expression\BlockReferenceExpression;
    use Shopware\PHPExtension\Twig\Node\Expression\Filter\DefaultFilter;
    use Shopware\PHPExtension\Twig\Node\Expression\FunctionNode\EnumCasesFunction;
    use Shopware\PHPExtension\Twig\Node\Expression\FunctionNode\EnumFunction;
    use Shopware\PHPExtension\Twig\Node\Expression\GetAttrExpression;
    use Shopware\PHPExtension\Twig\Node\Expression\ParentExpression;
    use Shopware\PHPExtension\Twig\Node\Expression\Test\ConstantTest;
    use Shopware\PHPExtension\Twig\Node\Expression\Test\DefinedTest;
    use Shopware\PHPExtension\Twig\Node\Expression\Test\DivisiblebyTest;
    use Shopware\PHPExtension\Twig\Node\Expression\Test\EvenTest;
    use Shopware\PHPExtension\Twig\Node\Expression\Test\NonStringCoercingInputTest;
    use Shopware\PHPExtension\Twig\Node\Expression\Test\NullTest;
    use Shopware\PHPExtension\Twig\Node\Expression\Test\OddTest;
    use Shopware\PHPExtension\Twig\Node\Expression\Test\SameAsFalseTest;
    use Shopware\PHPExtension\Twig\Node\Expression\Test\SameasTest;
    use Shopware\PHPExtension\Twig\Node\Expression\Test\SameAsTrueTest;
    use Shopware\PHPExtension\Twig\Node\Expression\Unary\NegUnary;
    use Shopware\PHPExtension\Twig\Node\Expression\Unary\NotUnary;
    use Shopware\PHPExtension\Twig\Node\Expression\Unary\PosUnary;
    use Shopware\PHPExtension\Twig\Node\Node;
    use Shopware\PHPExtension\Twig\NodeVisitor\CorrectnessNodeVisitor;
    use Shopware\PHPExtension\Twig\Parser;
    use Shopware\PHPExtension\Twig\Sandbox\SecurityNotAllowedMethodError;
    use Shopware\PHPExtension\Twig\Sandbox\SecurityNotAllowedPropertyError;
    use Shopware\PHPExtension\Twig\Source;
    use Shopware\PHPExtension\Twig\Template;
    use Shopware\PHPExtension\Twig\TemplateWrapper;
    use Shopware\PHPExtension\Twig\TokenParser\ApplyTokenParser;
    use Shopware\PHPExtension\Twig\TokenParser\BlockTokenParser;
    use Shopware\PHPExtension\Twig\TokenParser\DeprecatedTokenParser;
    use Shopware\PHPExtension\Twig\TokenParser\DoTokenParser;
    use Shopware\PHPExtension\Twig\TokenParser\EmbedTokenParser;
    use Shopware\PHPExtension\Twig\TokenParser\ExtendsTokenParser;
    use Shopware\PHPExtension\Twig\TokenParser\FlushTokenParser;
    use Shopware\PHPExtension\Twig\TokenParser\ForTokenParser;
    use Shopware\PHPExtension\Twig\TokenParser\FromTokenParser;
    use Shopware\PHPExtension\Twig\TokenParser\GuardTokenParser;
    use Shopware\PHPExtension\Twig\TokenParser\IfTokenParser;
    use Shopware\PHPExtension\Twig\TokenParser\ImportTokenParser;
    use Shopware\PHPExtension\Twig\TokenParser\IncludeTokenParser;
    use Shopware\PHPExtension\Twig\TokenParser\MacroTokenParser;
    use Shopware\PHPExtension\Twig\TokenParser\SetTokenParser;
    use Shopware\PHPExtension\Twig\TokenParser\TypesTokenParser;
    use Shopware\PHPExtension\Twig\TokenParser\UseTokenParser;
    use Shopware\PHPExtension\Twig\TokenParser\WithTokenParser;
    use Shopware\PHPExtension\Twig\TwigFilter;
    use Shopware\PHPExtension\Twig\TwigFunction;
    use Shopware\PHPExtension\Twig\TwigTest;
    use Shopware\PHPExtension\Twig\Util\CallableArgumentsExtractor;
    use Shopware\PHPExtension\Twig\Extension\AbstractExtension;
    use Shopware\PHPExtension\Twig\Extension\SandboxExtension;
    use Shopware\PHPExtension\Twig\Extension\EscaperExtension;

    final class CoreExtension extends AbstractExtension
    {
        public const ARRAY_LIKE_CLASSES = [
            'ArrayIterator',
            'ArrayObject',
            'CachingIterator',
            'RecursiveArrayIterator',
            'RecursiveCachingIterator',
            'SplDoublyLinkedList',
            'SplFixedArray',
            'SplObjectStorage',
            'SplQueue',
            'SplStack',
            'WeakMap',
        ];

        private const DEFAULT_TRIM_CHARS = " \t\n\r\0\x0B";

        private $dateFormats = ['F j, Y H:i', '%d days'];
        private $numberFormat = [0, '.', ','];
        private $timezone;

        /**
         * Sets the default format to be used by the date filter.
         *
         * @param string|null $format             The default date format string
         * @param string|null $dateIntervalFormat The default date interval format string
         */
        public function setDateFormat($format = null, $dateIntervalFormat = null): void
        {
            if (null !== $format) {
                $this->dateFormats[0] = $format;
            }

            if (null !== $dateIntervalFormat) {
                $this->dateFormats[1] = $dateIntervalFormat;
            }
        }

        /**
         * Gets the default format to be used by the date filter.
         *
         * @return array The default date format string and the default date interval format string
         */
        public function getDateFormat()
        {
            return $this->dateFormats;
        }

        /**
         * Sets the default timezone to be used by the date filter.
         *
         * @param \DateTimeZone|string $timezone The default timezone string or a \DateTimeZone object
         */
        public function setTimezone($timezone): void
        {
            $this->timezone = $timezone instanceof \DateTimeZone ? $timezone : new \DateTimeZone($timezone);
        }

        /**
         * Gets the default timezone to be used by the date filter.
         *
         * @return \DateTimeZone The default timezone currently in use
         */
        public function getTimezone()
        {
            if (null === $this->timezone) {
                $this->timezone = new \DateTimeZone(date_default_timezone_get());
            }

            return $this->timezone;
        }

        /**
         * Sets the default format to be used by the number_format filter.
         *
         * @param int    $decimal      the number of decimal places to use
         * @param string $decimalPoint the character(s) to use for the decimal point
         * @param string $thousandSep  the character(s) to use for the thousands separator
         */
        public function setNumberFormat($decimal, $decimalPoint, $thousandSep): void
        {
            $this->numberFormat = [$decimal, $decimalPoint, $thousandSep];
        }

        /**
         * Get the default format used by the number_format filter.
         *
         * @return array The arguments for number_format()
         */
        public function getNumberFormat()
        {
            return $this->numberFormat;
        }

        public function getTokenParsers(): array
        {
            return [
                new ApplyTokenParser(),
                new ForTokenParser(),
                new IfTokenParser(),
                new ExtendsTokenParser(),
                new IncludeTokenParser(),
                new BlockTokenParser(),
                new UseTokenParser(),
                new MacroTokenParser(),
                new ImportTokenParser(),
                new FromTokenParser(),
                new SetTokenParser(),
                new TypesTokenParser(),
                new FlushTokenParser(),
                new DoTokenParser(),
                new EmbedTokenParser(),
                new WithTokenParser(),
                new DeprecatedTokenParser(),
                new GuardTokenParser(),
            ];
        }

        public function getFilters(): array
        {
            return [
                // formatting filters
                new TwigFilter('date', [$this, 'formatDate']),
                new TwigFilter('date_modify', [$this, 'modifyDate']),
                new TwigFilter('format', [self::class, 'sprintf']),
                new TwigFilter('replace', [self::class, 'replace']),
                new TwigFilter('number_format', [$this, 'formatNumber']),
                new TwigFilter('abs', 'abs'),
                new TwigFilter('round', [self::class, 'round']),

                // encoding
                new TwigFilter('url_encode', [self::class, 'urlencode']),
                new TwigFilter('json_encode', 'json_encode'),
                new TwigFilter('convert_encoding', [self::class, 'convertEncoding']),

                // string filters
                new TwigFilter('title', [self::class, 'titleCase'], ['needs_charset' => true]),
                new TwigFilter('capitalize', [self::class, 'capitalize'], ['needs_charset' => true]),
                new TwigFilter('upper', [self::class, 'upper'], ['needs_charset' => true]),
                new TwigFilter('lower', [self::class, 'lower'], ['needs_charset' => true]),
                new TwigFilter('striptags', [self::class, 'striptags']),
                new TwigFilter('trim', [self::class, 'trim']),
                new TwigFilter('nl2br', [self::class, 'nl2br'], ['pre_escape' => 'html', 'is_safe' => ['html']]),
                new TwigFilter('spaceless', [self::class, 'spaceless'], ['pre_escape' => 'html', 'is_safe' => ['html'], 'deprecation_info' => new DeprecatedCallableInfo('twig/twig', '3.12')]),

                // array helpers
                new TwigFilter('join', [self::class, 'join']),
                new TwigFilter('split', [self::class, 'split'], ['needs_charset' => true]),
                new TwigFilter('sort', [self::class, 'sort'], ['needs_environment' => true, 'needs_is_sandboxed' => true]),
                new TwigFilter('merge', [self::class, 'merge']),
                new TwigFilter('batch', [self::class, 'batch']),
                new TwigFilter('column', [self::class, 'column'], ['needs_environment' => true, 'needs_is_sandboxed' => true]),
                new TwigFilter('filter', [self::class, 'filter'], ['needs_environment' => true, 'needs_is_sandboxed' => true]),
                new TwigFilter('map', [self::class, 'map'], ['needs_environment' => true, 'needs_is_sandboxed' => true]),
                new TwigFilter('reduce', [self::class, 'reduce'], ['needs_environment' => true, 'needs_is_sandboxed' => true]),
                new TwigFilter('find', [self::class, 'find'], ['needs_environment' => true, 'needs_is_sandboxed' => true]),

                // string/array filters
                new TwigFilter('reverse', [self::class, 'reverse'], ['needs_charset' => true]),
                new TwigFilter('shuffle', [self::class, 'shuffle'], ['needs_charset' => true]),
                new TwigFilter('length', [self::class, 'length'], ['needs_charset' => true]),
                new TwigFilter('slice', [self::class, 'slice'], ['needs_charset' => true]),
                new TwigFilter('first', [self::class, 'first'], ['needs_charset' => true]),
                new TwigFilter('last', [self::class, 'last'], ['needs_charset' => true]),

                // iteration and runtime
                new TwigFilter('default', [self::class, 'default'], ['node_class' => DefaultFilter::class]),
                new TwigFilter('keys', [self::class, 'keys']),
                new TwigFilter('invoke', [self::class, 'invoke']),
            ];
        }

        public function getFunctions(): array
        {
            return [
                new TwigFunction('parent', null, ['parser_callable' => [self::class, 'parseParentFunction']]),
                new TwigFunction('block', null, ['parser_callable' => [self::class, 'parseBlockFunction']]),
                new TwigFunction('attribute', null, ['parser_callable' => [self::class, 'parseAttributeFunction']]),
                new TwigFunction('max', 'max'),
                new TwigFunction('min', 'min'),
                new TwigFunction('range', 'range'),
                new TwigFunction('constant', [self::class, 'constant']),
                new TwigFunction('cycle', [self::class, 'cycle']),
                new TwigFunction('random', [self::class, 'random'], ['needs_charset' => true]),
                new TwigFunction('date', [$this, 'convertDate']),
                new TwigFunction('include', [self::class, 'include'], ['needs_environment' => true, 'needs_context' => true, 'is_safe' => ['all']]),
                new TwigFunction('include_only', [self::class, 'includeOnly'], ['needs_environment' => true, 'is_safe' => ['all']]),
                new TwigFunction('source', [self::class, 'source'], ['needs_environment' => true, 'is_safe' => ['all']]),
                new TwigFunction('enum_cases', [self::class, 'enumCases'], ['node_class' => EnumCasesFunction::class]),
                new TwigFunction('enum', [self::class, 'enum'], ['node_class' => EnumFunction::class]),
            ];
        }

        public function getTests(): array
        {
            return [
                new TwigTest('even', null, ['node_class' => EvenTest::class, 'always_allowed_in_sandbox' => true]),
                new TwigTest('odd', null, ['node_class' => OddTest::class, 'always_allowed_in_sandbox' => true]),
                new TwigTest('defined', null, ['node_class' => DefinedTest::class, 'always_allowed_in_sandbox' => true]),
                new TwigTest('same as', null, ['node_class' => SameasTest::class, 'one_mandatory_argument' => true, 'always_allowed_in_sandbox' => true]),
                new TwigTest('none', null, ['node_class' => NullTest::class, 'always_allowed_in_sandbox' => true]),
                new TwigTest('null', null, ['node_class' => NullTest::class, 'always_allowed_in_sandbox' => true]),
                new TwigTest('divisible by', null, ['node_class' => DivisiblebyTest::class, 'one_mandatory_argument' => true, 'always_allowed_in_sandbox' => true]),
                new TwigTest('constant', null, ['node_class' => ConstantTest::class]),
                new TwigTest('empty', [self::class, 'testEmpty'], ['always_allowed_in_sandbox' => true]),
                new TwigTest('iterable', 'is_iterable', ['node_class' => NonStringCoercingInputTest::class, 'always_allowed_in_sandbox' => true]),
                new TwigTest('sequence', [self::class, 'testSequence'], ['node_class' => NonStringCoercingInputTest::class, 'always_allowed_in_sandbox' => true]),
                new TwigTest('mapping', [self::class, 'testMapping'], ['node_class' => NonStringCoercingInputTest::class, 'always_allowed_in_sandbox' => true]),
                new TwigTest('true', null, ['node_class' => SameAsTrueTest::class, 'always_allowed_in_sandbox' => true]),
                new TwigTest('false', null, ['node_class' => SameAsFalseTest::class, 'always_allowed_in_sandbox' => true]),
            ];
        }

        public function getNodeVisitors(): array
        {
            return [
                new CorrectnessNodeVisitor(),
            ];
        }

        public function getExpressionParsers(): array
        {
            return [
                // unary operators
                new UnaryOperatorExpressionParser(NotUnary::class, 'not', 50, new PrecedenceChange('twig/twig', '3.15', 70)),
                new SpreadExpressionParser(),
                new UnaryOperatorExpressionParser(NegUnary::class, '-', 500),
                new UnaryOperatorExpressionParser(PosUnary::class, '+', 500),

                // binary operators
                new BinaryOperatorExpressionParser(ElvisBinary::class, '?:', 5, InfixAssociativity::Right, description: 'Elvis operator (a ?: b)', aliases: ['? :']),
                new BinaryOperatorExpressionParser(NullCoalesceBinary::class, '??', 300, InfixAssociativity::Right, new PrecedenceChange('twig/twig', '3.15', 5), description: 'Null coalescing operator (a ?? b)'),
                new BinaryOperatorExpressionParser(OrBinary::class, 'or', 10),
                new BinaryOperatorExpressionParser(XorBinary::class, 'xor', 12),
                new BinaryOperatorExpressionParser(AndBinary::class, 'and', 15),
                new BinaryOperatorExpressionParser(BitwiseOrBinary::class, 'b-or', 16),
                new BinaryOperatorExpressionParser(BitwiseXorBinary::class, 'b-xor', 17),
                new BinaryOperatorExpressionParser(BitwiseAndBinary::class, 'b-and', 18),
                new BinaryOperatorExpressionParser(EqualBinary::class, '==', 20),
                new BinaryOperatorExpressionParser(NotEqualBinary::class, '!=', 20),
                new BinaryOperatorExpressionParser(SpaceshipBinary::class, '<=>', 20),
                new BinaryOperatorExpressionParser(LessBinary::class, '<', 20),
                new BinaryOperatorExpressionParser(GreaterBinary::class, '>', 20),
                new BinaryOperatorExpressionParser(GreaterEqualBinary::class, '>=', 20),
                new BinaryOperatorExpressionParser(LessEqualBinary::class, '<=', 20),
                new BinaryOperatorExpressionParser(NotInBinary::class, 'not in', 20),
                new BinaryOperatorExpressionParser(InBinary::class, 'in', 20),
                new BinaryOperatorExpressionParser(MatchesBinary::class, 'matches', 20),
                new BinaryOperatorExpressionParser(StartsWithBinary::class, 'starts with', 20),
                new BinaryOperatorExpressionParser(EndsWithBinary::class, 'ends with', 20),
                new BinaryOperatorExpressionParser(HasSomeBinary::class, 'has some', 20),
                new BinaryOperatorExpressionParser(HasEveryBinary::class, 'has every', 20),
                new BinaryOperatorExpressionParser(SameAsBinary::class, '===', 20),
                new BinaryOperatorExpressionParser(NotSameAsBinary::class, '!==', 20),
                new BinaryOperatorExpressionParser(RangeBinary::class, '..', 25),
                new BinaryOperatorExpressionParser(AddBinary::class, '+', 30),
                new BinaryOperatorExpressionParser(SubBinary::class, '-', 30),
                new BinaryOperatorExpressionParser(ConcatBinary::class, '~', 40, precedenceChange: new PrecedenceChange('twig/twig', '3.15', 27)),
                new BinaryOperatorExpressionParser(MulBinary::class, '*', 60),
                new BinaryOperatorExpressionParser(DivBinary::class, '/', 60),
                new BinaryOperatorExpressionParser(FloorDivBinary::class, '//', 60, description: 'Floor division'),
                new BinaryOperatorExpressionParser(ModBinary::class, '%', 60),
                new BinaryOperatorExpressionParser(PowerBinary::class, '**', 200, InfixAssociativity::Right, description: 'Exponentiation operator'),

                // ternary operator
                new ConditionalTernaryExpressionParser(),

                // assignment operator
                new AssignmentExpressionParser('='),

                // Twig callables
                new IsExpressionParser(),
                new IsNotExpressionParser(),
                new FilterExpressionParser(),
                new FunctionExpressionParser(),

                // get attribute operators
                new DotExpressionParser(),
                new SquareBracketExpressionParser(),

                // group expression
                new GroupingExpressionParser(),

                // arrow function
                new ArrowExpressionParser(),

                // all literals
                new LiteralExpressionParser(),
            ];
        }

        /**
         * Cycles over a sequence.
         *
         * @param array|\ArrayAccess $values   A non-empty sequence of values
         * @param int<0, max>        $position The position of the value to return in the cycle
         *
         * @return mixed The value at the given position in the sequence, wrapping around as needed
         *
         * @internal
         */
        public static function cycle($values, $position): mixed
        {
            if (!\is_array($values)) {
                if (!$values instanceof \ArrayAccess) {
                    throw new RuntimeError('The "cycle" function expects an array or "ArrayAccess" as first argument.');
                }

                if (!is_countable($values)) {
                    // To be uncommented in 4.0
                    // throw new RuntimeError('The "cycle" function expects a countable sequence as first argument.');

                    \Shopware\PHPExtension\Twig\Internal\Operations::deprecate('twig/twig', '3.12', 'Passing a non-countable sequence of values to "%s()" is deprecated.', 'Shopware\PHPExtension\Twig\Extension\\'.'CoreExtension::cycle');

                    $values = self::toArray($values, false);
                }
            }

            if (!$count = \count($values)) {
                throw new RuntimeError('The "cycle" function expects a non-empty sequence.');
            }

            return $values[$position % $count];
        }

        /**
         * Returns a random value depending on the supplied parameter type:
         * - a random item from a \Traversable or array
         * - a random character from a string
         * - a random integer between 0 and the integer parameter.
         *
         * @param \Traversable|array|int|float|string $values The values to pick a random item from
         * @param int|null                            $max    Maximum value used when $values is an int
         *
         * @return mixed A random value from the given sequence
         *
         * @throws RuntimeError when $values is an empty array (does not apply to an empty string which is returned as is)
         *
         * @internal
         */
        public static function random(string $charset, $values = null, $max = null)
        {
            if (null === $values) {
                return null === $max ? mt_rand() : mt_rand(0, (int) $max);
            }

            if (\is_int($values) || \is_float($values)) {
                if (null === $max) {
                    if ($values < 0) {
                        $max = 0;
                        $min = $values;
                    } else {
                        $max = $values;
                        $min = 0;
                    }
                } else {
                    $min = $values;
                }

                return mt_rand((int) $min, (int) $max);
            }

            if (\is_string($values)) {
                if ('' === $values) {
                    return '';
                }

                if ('UTF-8' !== $charset) {
                    $values = self::convertEncoding($values, 'UTF-8', $charset);
                }

                $values = self::splitIntoCharacters($values, 'random');

                if ('UTF-8' !== $charset) {
                    foreach ($values as $i => $value) {
                        $values[$i] = self::convertEncoding($value, $charset, 'UTF-8');
                    }
                }
            }

            if (!is_iterable($values)) {
                return $values;
            }

            $values = self::toArray($values, false);

            if (0 === \count($values)) {
                throw new RuntimeError('The "random" function cannot pick from an empty sequence or mapping.');
            }

            return $values[array_rand($values, 1)];
        }

        /**
         * Formats a date.
         *
         *   {{ post.published_at|date("m/d/Y") }}
         *
         * @param \DateTimeInterface|\DateInterval|string|int|float|null $date     A date, a timestamp or null to use the current time
         * @param string|null                                            $format   The target format, null to use the default
         * @param \DateTimeZone|string|false|null                        $timezone The target timezone, null to use the default, false to leave unchanged
         */
        public function formatDate($date, $format = null, $timezone = null): string
        {
            if (null === $format) {
                $formats = $this->getDateFormat();
                $format = $date instanceof \DateInterval ? $formats[1] : $formats[0];
            }

            if ($date instanceof \DateInterval) {
                return $date->format($format);
            }

            return $this->convertDate($date, $timezone)->format($format);
        }

        /**
         * Returns a new date object modified.
         *
         *   {{ post.published_at|date_modify("-1day")|date("m/d/Y") }}
         *
         * @param \DateTimeInterface|string|int|float|null $date     A date, a timestamp or null to use the current time
         * @param string                                   $modifier A modifier string
         *
         * @return \DateTime|\DateTimeImmutable
         *
         * @internal
         */
        public function modifyDate($date, $modifier)
        {
            return $this->convertDate($date, false)->modify($modifier);
        }

        /**
         * Returns a formatted string.
         *
         * @param string|null $format
         *
         * @internal
         */
        public static function sprintf($format, ...$values): string
        {
            return \sprintf($format ?? '', ...$values);
        }

        /**
         * @internal
         */
        public static function dateConverter(Environment $env, $date, $format = null, $timezone = null): string
        {
            return $env->getExtension(self::class)->formatDate($date, $format, $timezone);
        }

        /**
         * Converts an input to a \DateTime instance.
         *
         *    {% if date(user.created_at) < date('+2days') %}
         *      {# do something #}
         *    {% endif %}
         *
         * @param \DateTimeInterface|string|int|float|null $date     A date, a timestamp or null to use the current time
         * @param \DateTimeZone|string|false|null          $timezone The target timezone, null to use the default, false to leave unchanged
         *
         * @return \DateTime|\DateTimeImmutable
         */
        public function convertDate($date = null, $timezone = null)
        {
            // determine the timezone
            if (false !== $timezone) {
                if (null === $timezone) {
                    $timezone = $this->getTimezone();
                } elseif (!$timezone instanceof \DateTimeZone) {
                    $timezone = new \DateTimeZone($timezone);
                }
            }

            // immutable dates
            if ($date instanceof \DateTimeImmutable) {
                return false !== $timezone ? $date->setTimezone($timezone) : $date;
            }

            if ($date instanceof \DateTime) {
                $date = clone $date;
                if (false !== $timezone) {
                    $date->setTimezone($timezone);
                }

                return $date;
            }

            if (null === $date || 'now' === $date) {
                if (null === $date) {
                    $date = 'now';
                }

                return new \DateTime($date, false !== $timezone ? $timezone : $this->getTimezone());
            }

            $asString = (string) $date;
            if (\is_float($date) && is_finite($date)) {
                $date = new \DateTime('@'.number_format($date, 6, '.', ''));
            } elseif (ctype_digit($asString) || ('' !== $asString && '-' === $asString[0] && ctype_digit(substr($asString, 1)))) {
                $date = new \DateTime('@'.$date);
            } else {
                $date = new \DateTime($date);
            }

            if (false !== $timezone) {
                $date->setTimezone($timezone);
            }

            return $date;
        }

        /**
         * Replaces strings within a string.
         *
         * @param string|null        $str  String to replace in
         * @param array|\Traversable $from Replace values
         *
         * @internal
         */
        public static function replace($str, $from): string
        {
            if (!is_iterable($from)) {
                throw new RuntimeError(\sprintf('The "replace" filter expects a sequence or a mapping, got "%s".', get_debug_type($from)));
            }

            return strtr($str ?? '', self::toArray($from));
        }

        /**
         * Rounds a number.
         *
         * @param int|float|string|null   $value     The value to round
         * @param int|float               $precision The rounding precision
         * @param 'common'|'ceil'|'floor' $method    The method to use for rounding
         *
         * @return float The rounded number
         *
         * @internal
         */
        public static function round($value, $precision = 0, $method = 'common')
        {
            $value = (float) $value;

            if ('common' === $method) {
                return round($value, $precision);
            }

            if ('ceil' !== $method && 'floor' !== $method) {
                throw new RuntimeError('The "round" filter only supports the "common", "ceil", and "floor" methods.');
            }

            $rounded = $method($value * 10 ** $precision);

            // the multiplication can be slightly off, 19.99 * 100 gives 1998.9999999999998
            $next = 'floor' === $method ? $rounded + 1 : $rounded - 1;
            if ($next / 10 ** $precision === $value) {
                $rounded = $next;
            }

            return $rounded / 10 ** $precision;
        }

        /**
         * Formats a number.
         *
         * All of the formatting options can be left null, in that case the defaults will
         * be used. Supplying any of the parameters will override the defaults set in the
         * environment object.
         *
         * @param mixed       $number       A float/int/string of the number to format
         * @param int|null    $decimal      the number of decimal points to display
         * @param string|null $decimalPoint the character(s) to use for the decimal point
         * @param string|null $thousandSep  the character(s) to use for the thousands separator
         */
        public function formatNumber($number, $decimal = null, $decimalPoint = null, $thousandSep = null): string
        {
            $defaults = $this->getNumberFormat();
            if (null === $decimal) {
                $decimal = $defaults[0];
            }

            if (null === $decimalPoint) {
                $decimalPoint = $defaults[1];
            }

            if (null === $thousandSep) {
                $thousandSep = $defaults[2];
            }

            return number_format((float) $number, $decimal, $decimalPoint, $thousandSep);
        }

        /**
         * URL encodes (RFC 3986) a string as a path segment or an array as a query string.
         *
         * @param string|array|null $url A URL or an array of query parameters
         *
         * @internal
         */
        public static function urlencode($url): string
        {
            if (\is_array($url)) {
                return http_build_query($url, '', '&', \PHP_QUERY_RFC3986);
            }

            return rawurlencode($url ?? '');
        }

        /**
         * Merges any number of arrays or Traversable objects.
         *
         *  {% set items = { 'apple': 'fruit', 'orange': 'fruit' } %}
         *
         *  {% set items = items|merge({ 'peugeot': 'car' }, { 'banana': 'fruit' }) %}
         *
         *  {# items now contains { 'apple': 'fruit', 'orange': 'fruit', 'peugeot': 'car', 'banana': 'fruit' } #}
         *
         * @param array|\Traversable ...$arrays Any number of arrays or Traversable objects to merge
         *
         * @internal
         */
        public static function merge(...$arrays): array
        {
            $result = [];

            foreach ($arrays as $argNumber => $array) {
                if (!is_iterable($array)) {
                    throw new RuntimeError(\sprintf('The "merge" filter expects a sequence or a mapping, got "%s" for argument %d.', get_debug_type($array), $argNumber + 1));
                }

                $result = \is_array($array) ? array_merge($result, $array) : self::mergeTraversable($result, $array, 'merge');
            }

            return $result;
        }

        /**
         * Appends the items of a traversable like array_merge() without losing the ones yielded under repeated integer keys.
         */
        private static function mergeTraversable(array $result, \Traversable $traversable, string $filter): array
        {
            $deprecated = false;
            foreach ($traversable as $key => $value) {
                if (\is_string($key)) {
                    $key = array_key_first([$key => null]);
                } elseif (!\is_int($key)) {
                    if (!$deprecated) {
                        \Shopware\PHPExtension\Twig\Internal\Operations::deprecate('twig/twig', '3.32', 'Passing a traversable that yields a key of type "%s" to the "%s" filter is deprecated; only integer and string keys are supported in Twig 4.0.', get_debug_type($key), $filter);
                        $deprecated = true;
                    }

                    $key = match (true) {
                        null === $key => '',
                        \is_bool($key), \is_float($key) => 0,
                        default => $key,
                    };
                }

                if (\is_int($key)) {
                    $result[] = $value;
                } else {
                    $result[$key] = $value;
                }
            }

            return $result;
        }

        /**
         * Slices a variable.
         *
         * @param mixed $item         A variable
         * @param int   $start        Start of the slice
         * @param int   $length       Size of the slice
         * @param bool  $preserveKeys Whether to preserve key or not (when the input is an array)
         *
         * @return mixed The sliced variable
         *
         * @internal
         */
        public static function slice(string $charset, $item, $start, $length = null, $preserveKeys = false)
        {
            if ($item instanceof \Traversable) {
                while ($item instanceof \IteratorAggregate) {
                    $item = $item->getIterator();
                }

                if ($start >= 0 && $length >= 0 && $item instanceof \Iterator) {
                    try {
                        $iterator = new \LimitIterator($item, $start, $length ?? -1);
                        $limit = (int) ($length ?? -1);
                        if (0 === $limit) {
                            return [];
                        }

                        $result = [];
                        $i = 0;
                        foreach ($iterator as $key => $value) {
                            $result[$preserveKeys ? $key : $i] = $value;
                            // Letting the iterator advance would fetch one more item from the source.
                            if (++$i === $limit) {
                                break;
                            }
                        }

                        return $result;
                    } catch (\OutOfBoundsException $e) {
                        return [];
                    }
                }

                $item = iterator_to_array($item, $preserveKeys);
            }

            if (\is_array($item)) {
                return \array_slice($item, $start, $length, $preserveKeys);
            }

            return mb_substr((string) $item, $start, $length, $charset);
        }

        /**
         * Returns the first element of the item.
         *
         * @param mixed $item A variable
         *
         * @return mixed The first element of the item
         *
         * @internal
         */
        public static function first(string $charset, $item)
        {
            if (\is_array($item)) {
                if (!$item) {
                    return false;
                }

                return \PHP_VERSION_ID >= 80500 ? array_first($item) : $item[array_key_first($item)];
            }

            $elements = self::slice($charset, $item, 0, 1, false);

            return \is_string($elements) ? $elements : current($elements);
        }

        /**
         * Returns the last element of the item.
         *
         * @param mixed $item A variable
         *
         * @return mixed The last element of the item
         *
         * @internal
         */
        public static function last(string $charset, $item)
        {
            if (\is_array($item)) {
                if (!$item) {
                    return false;
                }

                return \PHP_VERSION_ID >= 80500 ? array_last($item) : $item[array_key_last($item)];
            }

            $elements = self::slice($charset, $item, -1, 1, false);

            return \is_string($elements) ? $elements : current($elements);
        }

        /**
         * Joins the values to a string.
         *
         * The separators between elements are empty strings per default, you can define them with the optional parameters.
         *
         *  {{ [1, 2, 3]|join(', ', ' and ') }}
         *  {# returns 1, 2 and 3 #}
         *
         *  {{ [1, 2, 3]|join('|') }}
         *  {# returns 1|2|3 #}
         *
         *  {{ [1, 2, 3]|join }}
         *  {# returns 123 #}
         *
         * @param iterable|array|string|float|int|bool|null $value An array
         * @param string                                    $glue  The separator
         * @param string|null                               $and   The separator for the last pair
         *
         * @internal
         */
        public static function join($value, $glue = '', $and = null): string
        {
            if (!is_iterable($value)) {
                $value = null === $value ? [] : [$value];
            }

            $value = self::toArray($value, false);

            if (0 === \count($value)) {
                return '';
            }

            if (null === $and || $and === $glue) {
                return implode($glue, $value);
            }

            if (1 === \count($value)) {
                return (string) $value[0];
            }

            return implode($glue, \array_slice($value, 0, -1)).$and.$value[\count($value) - 1];
        }

        /**
         * Splits the string into an array.
         *
         *  {{ "one,two,three"|split(',') }}
         *  {# returns [one, two, three] #}
         *
         *  {{ "one,two,three,four,five"|split(',', 3) }}
         *  {# returns [one, two, "three,four,five"] #}
         *
         *  {{ "123"|split('') }}
         *  {# returns [1, 2, 3] #}
         *
         *  {{ "aabbcc"|split('', 2) }}
         *  {# returns [aa, bb, cc] #}
         *
         * @param string|null $value     A string
         * @param string      $delimiter The delimiter
         * @param int|null    $limit     The limit
         *
         * @internal
         */
        public static function split(string $charset, $value, $delimiter, $limit = null): array
        {
            $value = $value ?? '';

            if ('' !== $delimiter) {
                return null === $limit ? explode($delimiter, $value) : explode($delimiter, $value, $limit);
            }

            if ($limit <= 1) {
                return self::splitIntoCharacters($value, 'split');
            }

            $length = mb_strlen($value, $charset);
            if ($length < $limit) {
                return [$value];
            }

            $r = [];
            for ($i = 0; $i < $length; $i += $limit) {
                $r[] = mb_substr($value, $i, $limit, $charset);
            }

            return $r;
        }

        /**
         * @internal
         */
        public static function default($value, $default = '')
        {
            if (self::testEmpty($value)) {
                return $default;
            }

            return $value;
        }

        /**
         * Returns the keys for the given array.
         *
         * It is useful when you want to iterate over the keys of an array:
         *
         *  {% for key in array|keys %}
         *      {# ... #}
         *  {% endfor %}
         *
         * @internal
         */
        public static function keys($array): array
        {
            if ($array instanceof \Traversable) {
                while ($array instanceof \IteratorAggregate) {
                    $array = $array->getIterator();
                }

                $keys = [];
                if ($array instanceof \Iterator) {
                    $array->rewind();
                    while ($array->valid()) {
                        $keys[] = $array->key();
                        $array->next();
                    }

                    return $keys;
                }

                foreach ($array as $key => $item) {
                    $keys[] = $key;
                }

                return $keys;
            }

            if (!\is_array($array)) {
                return [];
            }

            return array_keys($array);
        }

        /**
         * Invokes a callable.
         *
         * @internal
         */
        public static function invoke(\Closure $arrow, ...$arguments): mixed
        {
            return $arrow(...$arguments);
        }

        /**
         * Reverses a variable.
         *
         * @param array|\Traversable|string|null $item         An array, a \Traversable instance, or a string
         * @param bool                           $preserveKeys Whether to preserve key or not
         *
         * @return mixed The reversed input
         *
         * @internal
         */
        public static function reverse(string $charset, $item, $preserveKeys = false)
        {
            if ($item instanceof \Traversable) {
                return array_reverse($preserveKeys ? iterator_to_array($item) : self::mergeTraversable([], $item, 'reverse'), $preserveKeys);
            }

            if (\is_array($item)) {
                return array_reverse($item, $preserveKeys);
            }

            $string = (string) $item;

            if ('UTF-8' !== $charset) {
                $string = self::convertEncoding($string, 'UTF-8', $charset);
            }

            $string = implode('', array_reverse(self::splitIntoCharacters($string, 'reverse')));

            if ('UTF-8' !== $charset) {
                $string = self::convertEncoding($string, $charset, 'UTF-8');
            }

            return $string;
        }

        /**
         * Shuffles an array, a \Traversable instance, or a string.
         * The function does not preserve keys.
         *
         * @param array|\Traversable|string|null $item
         *
         * @internal
         */
        public static function shuffle(string $charset, $item)
        {
            if (\is_string($item)) {
                if ('UTF-8' !== $charset) {
                    $item = self::convertEncoding($item, 'UTF-8', $charset);
                }

                $item = self::splitIntoCharacters($item, 'shuffle');
                shuffle($item);
                $item = implode('', $item);

                if ('UTF-8' !== $charset) {
                    $item = self::convertEncoding($item, $charset, 'UTF-8');
                }

                return $item;
            }

            if (is_iterable($item)) {
                $item = self::toArray($item, false);
                shuffle($item);
            }

            return $item;
        }

        /**
         * Sorts an array.
         *
         * @param array|\Traversable $array
         * @param ?\Closure          $arrow
         *
         * @internal
         */
        public static function sort(Environment $env, bool $isSandboxed, $array, $arrow = null): array
        {
            if ($array instanceof \Traversable) {
                $array = iterator_to_array($array);
            } elseif (!\is_array($array)) {
                throw new RuntimeError(\sprintf('The "sort" filter expects a sequence or a mapping, got "%s".', get_debug_type($array)));
            }

            if (null !== $arrow) {
                self::checkArrow($isSandboxed, $arrow, 'sort', 'filter');

                uasort($array, $arrow);
            } else {
                asort($array);
            }

            return $array;
        }

        /**
         * @internal
         */
        public static function inFilter($value, $compare)
        {
            if ($value instanceof Markup) {
                $value = (string) $value;
            }
            if ($compare instanceof Markup) {
                $compare = (string) $compare;
            }

            if (\is_string($compare)) {
                if (\is_string($value) || \is_int($value) || \is_float($value)) {
                    return '' === $value || str_contains($compare, (string) $value);
                }

                return false;
            }

            if (!is_iterable($compare)) {
                return false;
            }

            if (\is_object($value) || \is_resource($value)) {
                if (!\is_array($compare)) {
                    foreach ($compare as $item) {
                        if ($item === $value) {
                            return true;
                        }
                    }

                    return false;
                }

                return \in_array($value, $compare, true);
            }

            foreach ($compare as $item) {
                if (0 === self::compare($value, $item)) {
                    return true;
                }
            }

            return false;
        }

        /**
         * Compares two values using a more strict version of the PHP non-strict comparison operator.
         *
         * @see https://wiki.php.net/rfc/string_to_number_comparison
         * @see https://wiki.php.net/rfc/trailing_whitespace_numerics
         *
         * @internal
         */
        public static function compare($a, $b)
        {
            // int <=> string
            if (\is_int($a) && \is_string($b)) {
                $bTrim = trim($b, " \t\n\r\v\f");
                if (!is_numeric($bTrim)) {
                    return (string) $a <=> $b;
                }
                if ((int) $bTrim == $bTrim) {
                    return $a <=> (int) $bTrim;
                }

                return (float) $a <=> (float) $bTrim;
            }
            if (\is_string($a) && \is_int($b)) {
                $aTrim = trim($a, " \t\n\r\v\f");
                if (!is_numeric($aTrim)) {
                    return $a <=> (string) $b;
                }
                if ((int) $aTrim == $aTrim) {
                    return (int) $aTrim <=> $b;
                }

                return (float) $aTrim <=> (float) $b;
            }

            // float <=> string
            if (\is_float($a) && \is_string($b)) {
                if (is_nan($a)) {
                    return 1;
                }
                $bTrim = trim($b, " \t\n\r\v\f");
                if (!is_numeric($bTrim)) {
                    return (string) $a <=> $b;
                }

                return $a <=> (float) $bTrim;
            }
            if (\is_string($a) && \is_float($b)) {
                if (is_nan($b)) {
                    return 1;
                }
                $aTrim = trim($a, " \t\n\r\v\f");
                if (!is_numeric($aTrim)) {
                    return $a <=> (string) $b;
                }

                return (float) $aTrim <=> $b;
            }

            // fallback to <=>
            return $a <=> $b;
        }

        /**
         * @throws RuntimeError When the regular expression cannot be evaluated
         *
         * @internal
         */
        public static function matches(string $regexp, ?string $str): int
        {
            set_error_handler(static function ($t, $m) use ($regexp) {
                throw new RuntimeError(\sprintf('Regexp "%s" passed to "matches" is not valid', $regexp).substr($m, 12));
            });
            try {
                if (false === $result = preg_match($regexp, $str ?? '')) {
                    throw new RuntimeError(\sprintf('Regexp "%s" passed to "matches" failed: %s.', $regexp, preg_last_error_msg()));
                }

                return $result;
            } finally {
                restore_error_handler();
            }
        }

        /**
         * Returns a trimmed string.
         *
         * @param string|\Stringable|null $string
         * @param string|null             $characterMask
         * @param string                  $side          left, right, or both
         *
         * @throws RuntimeError When an invalid trimming side is used
         *
         * @internal
         */
        public static function trim($string, $characterMask = null, $side = 'both'): string|\Stringable
        {
            if (null === $characterMask) {
                $characterMask = self::DEFAULT_TRIM_CHARS;
            }

            $trimmed = match ($side) {
                'both' => trim($string ?? '', $characterMask),
                'left' => ltrim($string ?? '', $characterMask),
                'right' => rtrim($string ?? '', $characterMask),
                default => throw new RuntimeError('Trimming side must be "left", "right" or "both".'),
            };

            // trimming a safe string with the default character mask keeps it as safe as it was
            return $string instanceof Markup && self::DEFAULT_TRIM_CHARS === $characterMask ? $string->withContent($trimmed) : $trimmed;
        }

        /**
         * Inserts HTML line breaks before all newlines in a string.
         *
         * @param string|null $string
         *
         * @internal
         */
        public static function nl2br($string): string
        {
            return nl2br($string ?? '');
        }

        /**
         * Removes whitespaces between HTML tags.
         *
         * @param string|null $content
         *
         * @internal
         */
        public static function spaceless($content): string
        {
            return trim(preg_replace('/>\s+</', '><', $content ?? ''));
        }

        /**
         * @param string|null $string
         * @param string      $to
         * @param string      $from
         *
         * @internal
         */
        public static function convertEncoding($string, $to, $from): string
        {
            if (!\function_exists('iconv')) {
                throw new RuntimeError('Unable to convert encoding: required function iconv() does not exist. You should install ext-iconv or symfony/polyfill-iconv.');
            }

            return iconv($from, $to, $string ?? '');
        }

        /**
         * Unicode version of str_split(), an empty string giving a single empty character.
         *
         * @return non-empty-list<string>
         *
         * @throws RuntimeError When the string cannot be split into characters
         */
        private static function splitIntoCharacters(string $string, string $name): array
        {
            if (false === preg_match_all('/./us', $string, $matches)) {
                throw new RuntimeError(\sprintf('Unable to split the string passed to "%s" into characters: %s.', $name, preg_last_error_msg()));
            }

            return $matches[0] ?: [''];
        }

        /**
         * Returns the length of a variable.
         *
         * @param mixed $thing A variable
         *
         * @internal
         */
        public static function length(string $charset, $thing): int
        {
            if (null === $thing) {
                return 0;
            }

            if (\is_scalar($thing)) {
                return mb_strlen($thing, $charset);
            }

            if ($thing instanceof \Countable || \is_array($thing) || $thing instanceof \SimpleXMLElement) {
                return \count($thing);
            }

            if ($thing instanceof \Traversable) {
                return iterator_count($thing);
            }

            if ($thing instanceof \Stringable) {
                return mb_strlen((string) $thing, $charset);
            }

            return 1;
        }

        /**
         * Converts a string to uppercase.
         *
         * @param string|null $string A string
         *
         * @internal
         */
        public static function upper(string $charset, $string): string
        {
            return mb_strtoupper($string ?? '', $charset);
        }

        /**
         * Converts a string to lowercase.
         *
         * @param string|null $string A string
         *
         * @internal
         */
        public static function lower(string $charset, $string): string
        {
            return mb_strtolower($string ?? '', $charset);
        }

        /**
         * Strips HTML and PHP tags from a string.
         *
         * @param string|null          $string
         * @param string[]|string|null $allowable_tags
         *
         * @internal
         */
        public static function striptags($string, $allowable_tags = null): string
        {
            return strip_tags($string ?? '', $allowable_tags);
        }

        /**
         * Returns a titlecased string.
         *
         * @param string|null $string A string
         *
         * @internal
         */
        public static function titleCase(string $charset, $string): string
        {
            return mb_convert_case($string ?? '', \MB_CASE_TITLE, $charset);
        }

        /**
         * Returns a capitalized string.
         *
         * @param string|null $string A string
         *
         * @internal
         */
        public static function capitalize(string $charset, $string): string
        {
            return mb_strtoupper(mb_substr($string ?? '', 0, 1, $charset), $charset).mb_strtolower(mb_substr($string ?? '', 1, null, $charset), $charset);
        }

        /**
         * @internal
         *
         * to be removed in 4.0
         */
        public static function callMacro(MacroNamespace $namespace, string $method, array $args, int $lineno, array $context, Source $source)
        {
            return $namespace->call(substr($method, \strlen('macro_')), $args, $context, $lineno, $source);
        }

        /**
         * @template TSequence
         *
         * @param TSequence $seq
         *
         * @return ($seq is iterable ? TSequence : array{})
         *
         * @internal
         */
        public static function ensureTraversable($seq)
        {
            if (is_iterable($seq)) {
                return $seq;
            }

            return [];
        }

        /**
         * @internal
         */
        public static function toArray($seq, $preserveKeys = true)
        {
            if ($seq instanceof \Traversable) {
                return iterator_to_array($seq, $preserveKeys);
            }

            if (!\is_array($seq)) {
                return $seq;
            }

            return $preserveKeys ? $seq : array_values($seq);
        }

        /**
         * @param list<string|null> $names
         *
         * @internal
         */
        public static function destructureSequence(array &$context, array $names, \Traversable $sequence): \Traversable
        {
            $count = \count($names);
            if (0 === $count) {
                return $sequence;
            }

            $i = 0;
            foreach ($sequence as $value) {
                $name = $names[$i];
                if (null !== $name) {
                    $context[$name] = $value;
                }
                if (++$i === $count) {
                    return $sequence;
                }
            }

            for (; $i < $count; ++$i) {
                $name = $names[$i];
                if (null !== $name) {
                    $context[$name] = null;
                }
            }

            return $sequence;
        }

        /**
         * Checks if a variable is empty.
         *
         *    {# evaluates to true if the foo variable is null, false, or the empty string #}
         *    {% if foo is empty %}
         *        {# ... #}
         *    {% endif %}
         *
         * @param mixed $value A variable
         *
         * @internal
         */
        public static function testEmpty($value): bool
        {
            if ($value instanceof \Countable) {
                return 0 === \count($value);
            }

            if ($value instanceof \Traversable) {
                // Stop at the first valid position so a generator can still be iterated.
                return 0 === iterator_apply($value, static fn () => false);
            }

            if ($value instanceof \Stringable) {
                return '' === (string) $value;
            }

            return '' === $value || false === $value || null === $value || [] === $value;
        }

        /**
         * Checks if a variable is a sequence.
         *
         *    {# evaluates to true if the foo variable is a sequence #}
         *    {% if foo is sequence %}
         *        {# ... #}
         *    {% endif %}
         *
         * @internal
         */
        public static function testSequence($value): bool
        {
            if ($value instanceof \ArrayObject) {
                $value = $value->getArrayCopy();
            }

            if ($value instanceof \Traversable) {
                $value = iterator_to_array($value);
            }

            return \is_array($value) && array_is_list($value);
        }

        /**
         * Checks if a variable is a mapping.
         *
         *    {# evaluates to true if the foo variable is a mapping #}
         *    {% if foo is mapping %}
         *        {# ... #}
         *    {% endif %}
         *
         * @internal
         */
        public static function testMapping($value): bool
        {
            if ($value instanceof \ArrayObject) {
                $value = $value->getArrayCopy();
            }

            if ($value instanceof \Traversable) {
                $value = iterator_to_array($value);
            }

            return (\is_array($value) && !array_is_list($value)) || \is_object($value);
        }

        /**
         * Renders a template.
         *
         * @param array                        $context
         * @param string|array|TemplateWrapper $template      The template to render or an array of templates to try consecutively
         * @param array                        $variables     The variables to pass to the template
         * @param bool                         $withContext
         * @param bool                         $ignoreMissing Whether to ignore missing templates or not
         * @param bool                         $sandboxed     Whether to sandbox the template or not
         *
         * @return string|Markup
         *
         * @internal
         */
        public static function include(Environment $env, $context, $template, $variables = [], $withContext = true, $ignoreMissing = false, $sandboxed = false)
        {
            if (\func_num_args() >= 7) {
                if ($sandboxed) {
                    \Shopware\PHPExtension\Twig\Internal\Operations::deprecate('twig/twig', '3.29', 'The "sandboxed" argument of the "include" function is deprecated, use the "render_sandboxed" function to render untrusted templates instead.');
                } else {
                    \Shopware\PHPExtension\Twig\Internal\Operations::deprecate('twig/twig', '3.29', 'The "sandboxed" argument of the "include" function is deprecated, remove the argument as "false" has no effect.');
                }
            }

            $sandbox = null;
            if ($withContext) {
                $variables = array_merge($context, $variables);
            }

            if ($sandboxed && $env->hasExtension(SandboxExtension::class)) {
                $sandbox = $env->getExtension(SandboxExtension::class)->getChecker();
                $sandbox->enterSandbox();
            }

            try {
                $loaded = null;
                try {
                    $loaded = $env->resolveTemplate($template);
                } catch (LoaderError $e) {
                    if (!$ignoreMissing) {
                        throw $e;
                    }

                    return '';
                }

                $rendered = $loaded->render($variables);

                return '' === $rendered ? '' : new Markup($rendered, $env->getCharset());
            } finally {
                $sandbox?->leaveSandbox();
            }
        }

        /**
         * Renders a template without giving it access to the current context.
         *
         * @param string|array<string|TemplateWrapper>|TemplateWrapper $template      The template to render or an array of templates to try consecutively
         * @param array<string, mixed>                                 $variables     The variables to pass to the template
         * @param bool                                                 $ignoreMissing Whether to ignore missing templates or not
         *
         * @return string|Markup
         *
         * @internal
         */
        public static function includeOnly(Environment $env, $template, array $variables = [], bool $ignoreMissing = false)
        {
            return self::include($env, [], $template, $variables, false, $ignoreMissing);
        }

        /**
         * Returns a template content without rendering it.
         *
         * @param string $name          The template name
         * @param bool   $ignoreMissing Whether to ignore missing templates or not
         *
         * @internal
         */
        public static function source(Environment $env, $name, $ignoreMissing = false): string
        {
            $loader = $env->getLoader();
            try {
                return $loader->getSourceContext($name)->getCode();
            } catch (LoaderError $e) {
                if (!$ignoreMissing) {
                    throw $e;
                }

                return '';
            }
        }

        /**
         * Returns the list of cases of the enum.
         *
         * @template T of \UnitEnum
         *
         * @param class-string<T> $enum
         *
         * @return list<T>
         *
         * @internal
         */
        public static function enumCases(string $enum): array
        {
            if (!enum_exists($enum)) {
                throw new RuntimeError(\sprintf('Enum "%s" does not exist.', $enum));
            }

            return $enum::cases();
        }

        /**
         * Provides the ability to access enums by their class names.
         *
         * @template T of \UnitEnum
         *
         * @param class-string<T> $enum
         *
         * @return T
         *
         * @internal
         */
        public static function enum(string $enum): \UnitEnum
        {
            if (!enum_exists($enum)) {
                throw new RuntimeError(\sprintf('"%s" is not an enum.', $enum));
            }

            if (!$cases = $enum::cases()) {
                throw new RuntimeError(\sprintf('"%s" is an empty enum.', $enum));
            }

            return $cases[0];
        }

        /**
         * Provides the ability to get constants from instances as well as class/global constants.
         *
         * @param string      $constant     The name of the constant
         * @param object|null $object       The object to get the constant from
         * @param bool        $checkDefined Whether to check if the constant is defined or not
         *
         * @return mixed Class constants can return many types like scalars, arrays, and
         *               objects depending on the PHP version (\BackedEnum, \UnitEnum, etc.)
         *               When $checkDefined is true, returns true when the constant is defined, false otherwise
         *
         * @internal
         */
        public static function constant($constant, $object = null, bool $checkDefined = false)
        {
            if (null !== $object) {
                if ('class' === $constant) {
                    return $checkDefined ? true : $object::class;
                }

                $constant = $object::class.'::'.$constant;
            }

            if (!\defined($constant)) {
                if ($checkDefined) {
                    return false;
                }

                if ('::class' === strtolower(substr($constant, -7))) {
                    throw new RuntimeError(\sprintf('You cannot use the Twig function "constant" to access "%s". You could provide an object and call constant("class", $object) or use the class name directly as a string.', $constant));
                }

                throw new RuntimeError(\sprintf('Constant "%s" is undefined.', $constant));
            }

            return $checkDefined ? true : \constant($constant);
        }

        /**
         * Batches item.
         *
         * @param array $items An array of items
         * @param int   $size  The size of the batch
         * @param mixed $fill  A value used to fill missing items
         *
         * @internal
         */
        public static function batch($items, $size, $fill = null, $preserveKeys = true): array
        {
            if (!is_iterable($items)) {
                throw new RuntimeError(\sprintf('The "batch" filter expects a sequence or a mapping, got "%s".', get_debug_type($items)));
            }

            $size = (int) ceil($size);

            $result = array_chunk(self::toArray($items, $preserveKeys), $size, $preserveKeys);

            if (null !== $fill && $result) {
                $last = \count($result) - 1;
                if ($fillCount = $size - \count($result[$last])) {
                    for ($i = 0; $i < $fillCount; ++$i) {
                        $result[$last][] = $fill;
                    }
                }
            }

            return $result;
        }

        /**
         * Returns the attribute value for a given array/object.
         *
         * @param mixed  $object            The object or array from where to get the item
         * @param mixed  $item              The item to get from the array or object
         * @param array  $arguments         An array of arguments to pass if the item is an object method
         * @param string $type              The type of attribute (@see \Shopware\PHPExtension\Twig\Template constants)
         * @param bool   $isDefinedTest     Whether this is only a defined check
         * @param bool   $ignoreStrictCheck Whether to ignore the strict attribute check or not
         * @param int    $lineno            The template line where the attribute was called
         *
         * @return mixed The attribute value, or a Boolean when $isDefinedTest is true, or null when the attribute is not set and $ignoreStrictCheck is true
         *
         * @throws RuntimeError if the attribute does not exist and Twig is running in strict mode and $isDefinedTest is false
         *
         * @internal
         */
        public static function getAttribute(Environment $env, Source $source, $object, $item, array $arguments = [], $type = Template::ANY_CALL, $isDefinedTest = false, $ignoreStrictCheck = false, $sandboxed = false, int $lineno = -1)
        {
            $propertyNotAllowedError = null;
            if ($sandboxed && $item instanceof \Stringable) {
                $env->getExtension(SandboxExtension::class)->getChecker()->ensureToStringAllowed($item, $lineno, $source);
            }

            // array
            if (Template::METHOD_CALL !== $type) {
                $arrayItem = \is_bool($item) || \is_float($item) ? (int) $item : $item;

                if ($arrayItem instanceof \Stringable && ($object instanceof \ArrayObject || $object instanceof \ArrayIterator)) {
                    $arrayItem = (string) $arrayItem;
                }

                if ($sandboxed && $object instanceof \ArrayAccess && !\in_array($object::class, self::ARRAY_LIKE_CLASSES, true)) {
                    try {
                        $env->getExtension(SandboxExtension::class)->getChecker()->checkPropertyAllowed($object, $arrayItem, $lineno, $source);
                    } catch (SecurityNotAllowedPropertyError $propertyNotAllowedError) {
                        // The methodCheck path expects $item to be a string; stringify it here
                        // to avoid PHP 8.1+ implicit float-to-int deprecations on downstream
                        // array key lookups (e.g. isset($cache[$class][$item])).
                        $item = (string) $item;
                        goto methodCheck;
                    }
                }

                if (match (true) {
                    \is_array($object) => \array_key_exists($arrayItem = (string) $arrayItem, $object),
                    $object instanceof \ArrayAccess => $object->offsetExists($arrayItem),
                    default => false,
                }) {
                    if ($isDefinedTest) {
                        return true;
                    }

                    return $object[$arrayItem];
                }

                if (Template::ARRAY_CALL === $type || !\is_object($object)) {
                    if ($isDefinedTest) {
                        return false;
                    }

                    if ($ignoreStrictCheck || !$env->isStrictVariables()) {
                        return;
                    }

                    if ($object instanceof \ArrayAccess) {
                        if (\is_object($arrayItem) || \is_array($arrayItem)) {
                            $message = \sprintf('Key of type "%s" does not exist in ArrayAccess-able object of class "%s".', get_debug_type($arrayItem), get_debug_type($object));
                        } else {
                            $message = \sprintf('Key "%s" does not exist in ArrayAccess-able object of class "%s".', $arrayItem, get_debug_type($object));
                        }
                    } elseif (\is_object($object)) {
                        $message = \sprintf('Impossible to access a key "%s" on an object of class "%s" that does not implement ArrayAccess interface.', $item, get_debug_type($object));
                    } elseif (\is_array($object)) {
                        if (!$object) {
                            $message = \sprintf('Key "%s" does not exist as the sequence/mapping is empty.', $arrayItem);
                        } else {
                            $message = \sprintf('Key "%s" for sequence/mapping with keys "%s" does not exist.', $arrayItem, implode(', ', array_keys($object)));
                        }
                    } elseif (Template::ARRAY_CALL === $type) {
                        if (null === $object) {
                            $message = \sprintf('Impossible to access a key ("%s") on a null variable.', $item);
                        } else {
                            $message = \sprintf('Impossible to access a key ("%s") on a %s variable ("%s").', $item, get_debug_type($object), $object);
                        }
                    } elseif (null === $object) {
                        $message = \sprintf('Impossible to access an attribute ("%s") on a null variable.', $item);
                    } else {
                        $message = \sprintf('Impossible to access an attribute ("%s") on a %s variable ("%s").', $item, get_debug_type($object), $object);
                    }

                    throw new RuntimeError($message, $lineno, $source);
                }
            }

            $item = (string) $item;

            if (!\is_object($object)) {
                if ($isDefinedTest) {
                    return false;
                }

                if ($ignoreStrictCheck || !$env->isStrictVariables()) {
                    return;
                }

                if (null === $object) {
                    $message = \sprintf('Impossible to invoke a method ("%s") on a null variable.', $item);
                } elseif (\is_array($object)) {
                    $message = \sprintf('Impossible to invoke a method ("%s") on a sequence/mapping.', $item);
                } else {
                    $message = \sprintf('Impossible to invoke a method ("%s") on a %s variable ("%s").', $item, get_debug_type($object), $object);
                }

                throw new RuntimeError($message, $lineno, $source);
            }

            if ($object instanceof Template) {
                throw new RuntimeError('Accessing \Shopware\PHPExtension\Twig\Template attributes is forbidden.', $lineno, $source);
            }

            // object property
            if (Template::METHOD_CALL !== $type) {
                if ($sandboxed) {
                    try {
                        $env->getExtension(SandboxExtension::class)->getChecker()->checkPropertyAllowed($object, $item, $lineno, $source);
                    } catch (SecurityNotAllowedPropertyError $propertyNotAllowedError) {
                        goto methodCheck;
                    }
                }

                static $propertyCheckers = [];

                $propertyChecker = $propertyCheckers[$object::class][$item] ??= self::getPropertyChecker($object::class, $item);

                if (false !== $propertyChecker
                    && (isset($object->$item) || ($propertyChecker instanceof \Closure && $propertyChecker($object, $item)))
                ) {
                    if ($isDefinedTest) {
                        return true;
                    }

                    return $object->$item;
                }

                if ($object instanceof \DateTimeInterface && \in_array($item, ['date', 'timezone', 'timezone_type'], true)) {
                    if ($isDefinedTest) {
                        return true;
                    }

                    return ((array) $object)[$item];
                }

                static $constants = [];

                if ($constants[$object::class][$item] ??= \defined($object::class.'::'.$item)) {
                    if ($isDefinedTest) {
                        return true;
                    }

                    return \constant($object::class.'::'.$item);
                }
            }

            methodCheck:

            static $cache = [];

            $class = $object::class;

            // object method
            // precedence: getXxx() > isXxx() > hasXxx()
            if (!isset($cache[$class])) {
                $methods = get_class_methods($object);
                if ($object instanceof \Closure) {
                    $methods[] = '__invoke';
                }
                sort($methods);
                $lcMethods = array_map('strtolower', $methods);
                $classCache = [];
                foreach ($methods as $i => $method) {
                    $classCache[$method] = $method;
                    $classCache[$lcName = $lcMethods[$i]] = $method;

                    if ('g' === $lcName[0] && str_starts_with($lcName, 'get')) {
                        $prefixLength = 3;
                        $lcName = substr($lcName, $prefixLength);
                    } elseif ('i' === $lcName[0] && str_starts_with($lcName, 'is')) {
                        $prefixLength = 2;
                        $lcName = substr($lcName, $prefixLength);
                    } elseif ('h' === $lcName[0] && str_starts_with($lcName, 'has')) {
                        $prefixLength = 3;
                        $lcName = substr($lcName, $prefixLength);
                        if (\in_array('is'.$lcName, $lcMethods, true)) {
                            continue;
                        }
                    } else {
                        continue;
                    }

                    // skip get(), is() and has() methods (in which case, $lcName is empty)
                    if ($lcName) {
                        // camelCase name (e.g. getFooBar() -> fooBar)
                        $name = $lcName[0].substr($method, $prefixLength + 1);

                        if (!isset($classCache[$name])) {
                            $classCache[$name] = $method;
                        }

                        if (!isset($classCache[$lcName])) {
                            $classCache[$lcName] = $method;
                        }
                    }
                }
                $cache[$class] = $classCache;
            }

            $call = false;
            if (isset($cache[$class][$item])) {
                $method = $cache[$class][$item];
            } elseif (isset($cache[$class][$lcItem = strtolower($item)])) {
                $method = $cache[$class][$lcItem];
            } elseif (isset($cache[$class]['__call'])) {
                $method = $item;
                $call = true;
            } else {
                if ($isDefinedTest) {
                    return false;
                }

                if ($propertyNotAllowedError) {
                    throw $propertyNotAllowedError;
                }

                if ($ignoreStrictCheck || !$env->isStrictVariables()) {
                    return;
                }

                throw new RuntimeError(\sprintf('Neither the property "%1$s" nor one of the methods "%1$s()", "get%1$s()", "is%1$s()", "has%1$s()" or "__call()" exist and have public access in class "%2$s".', $item, $class), $lineno, $source);
            }

            if ($sandboxed) {
                try {
                    $env->getExtension(SandboxExtension::class)->getChecker()->checkMethodAllowed($object, $method, $lineno, $source);
                } catch (SecurityNotAllowedMethodError $e) {
                    if ($isDefinedTest) {
                        return false;
                    }

                    if ($propertyNotAllowedError) {
                        throw $propertyNotAllowedError;
                    }

                    throw $e;
                }
            }

            if ($isDefinedTest) {
                return true;
            }

            // Some objects throw exceptions when they have __call, and the method we try
            // to call is not supported. If ignoreStrictCheck is true, we should return null.
            try {
                $ret = $object->$method(...$arguments);
            } catch (\BadMethodCallException $e) {
                if ($call && ($ignoreStrictCheck || !$env->isStrictVariables())) {
                    return;
                }
                throw $e;
            }

            return $ret;
        }

        /**
         * Returns the values from a single column in the input array.
         *
         * <pre>
         *  {% set items = [{ 'fruit' : 'apple'}, {'fruit' : 'orange' }] %}
         *
         *  {% set fruits = items|column('fruit') %}
         *
         *  {# fruits now contains ['apple', 'orange'] #}
         * </pre>
         *
         * @param array|\Traversable $array An array
         * @param int|string         $name  The column name
         * @param int|string|null    $index The column to use as the index/keys for the returned array
         *
         * @return array The array of values
         *
         * @internal
         */
        public static function column(Environment $env, bool $isSandboxed, $array, $name, $index = null): array
        {
            if (!is_iterable($array)) {
                throw new RuntimeError(\sprintf('The "column" filter expects a sequence or a mapping, got "%s".', get_debug_type($array)));
            }

            if ($array instanceof \Traversable) {
                $array = iterator_to_array($array, false);
            }

            if ($isSandboxed) {
                // The sandbox might be enabled via a SourcePolicyInterface, in which case the SandboxExtension
                // would not consider the sandbox active without the current Source: $isSandboxed is already
                // computed against the call-site source, so check the policy directly to honor that decision.
                $policy = $env->getExtension(SandboxExtension::class)->getChecker()->getSecurityPolicy();
                foreach ($array as $item) {
                    if (\is_object($item)) {
                        $policy->checkPropertyAllowed($item, (string) $name);
                        if (null !== $index) {
                            $policy->checkPropertyAllowed($item, (string) $index);
                        }
                    }
                }
            }

            return array_column($array, $name, $index);
        }

        /**
         * @param \Closure $arrow
         *
         * @internal
         */
        public static function filter(Environment $env, bool $isSandboxed, $array, $arrow)
        {
            if (!is_iterable($array)) {
                throw new RuntimeError(\sprintf('The "filter" filter expects a sequence/mapping or "Traversable", got "%s".', get_debug_type($array)));
            }

            self::checkArrow($isSandboxed, $arrow, 'filter', 'filter');

            if (\is_array($array)) {
                return array_filter($array, $arrow, \ARRAY_FILTER_USE_BOTH);
            }

            // the IteratorIterator wrapping is needed as some internal PHP classes are \Traversable but do not implement \Iterator
            return new \CallbackFilterIterator(new \IteratorIterator($array), $arrow);
        }

        /**
         * @param \Closure $arrow
         *
         * @internal
         */
        public static function find(Environment $env, bool $isSandboxed, $array, $arrow)
        {
            if (!is_iterable($array)) {
                throw new RuntimeError(\sprintf('The "find" filter expects a sequence or a mapping, got "%s".', get_debug_type($array)));
            }

            self::checkArrow($isSandboxed, $arrow, 'find', 'filter');

            foreach ($array as $k => $v) {
                if ($arrow($v, $k)) {
                    return $v;
                }
            }

            return null;
        }

        /**
         * @param \Closure $arrow
         *
         * @internal
         */
        public static function map(Environment $env, bool $isSandboxed, $array, $arrow)
        {
            if (!is_iterable($array)) {
                throw new RuntimeError(\sprintf('The "map" filter expects a sequence or a mapping, got "%s".', get_debug_type($array)));
            }

            self::checkArrow($isSandboxed, $arrow, 'map', 'filter');

            $r = [];
            foreach ($array as $k => $v) {
                $r[$k] = $arrow($v, $k);
            }

            return $r;
        }

        /**
         * @param \Closure $arrow
         *
         * @internal
         */
        public static function reduce(Environment $env, bool $isSandboxed, $array, $arrow, $initial = null)
        {
            if (!is_iterable($array)) {
                throw new RuntimeError(\sprintf('The "reduce" filter expects a sequence or a mapping, got "%s".', get_debug_type($array)));
            }

            self::checkArrow($isSandboxed, $arrow, 'reduce', 'filter');

            $accumulator = $initial;
            foreach ($array as $key => $value) {
                $accumulator = $arrow($accumulator, $value, $key);
            }

            return $accumulator;
        }

        /**
         * @param \Closure $arrow
         *
         * @internal
         */
        public static function arraySome(Environment $env, $array, $arrow, bool $isSandboxed = false)
        {
            if (!is_iterable($array)) {
                throw new RuntimeError(\sprintf('The "has some" test expects a sequence or a mapping, got "%s".', get_debug_type($array)));
            }

            self::checkArrow($isSandboxed, $arrow, 'has some', 'operator');

            foreach ($array as $k => $v) {
                if ($arrow($v, $k)) {
                    return true;
                }
            }

            return false;
        }

        /**
         * @param \Closure $arrow
         *
         * @internal
         */
        public static function arrayEvery(Environment $env, $array, $arrow, bool $isSandboxed = false)
        {
            if (!is_iterable($array)) {
                throw new RuntimeError(\sprintf('The "has every" test expects a sequence or a mapping, got "%s".', get_debug_type($array)));
            }

            self::checkArrow($isSandboxed, $arrow, 'has every', 'operator');

            foreach ($array as $k => $v) {
                if (!$arrow($v, $k)) {
                    return false;
                }
            }

            return true;
        }

        /**
         * @internal
         */
        public static function checkArrow(bool $isSandboxed, $arrow, $thing, $type): void
        {
            if ($arrow instanceof \Closure) {
                return;
            }

            if ($isSandboxed) {
                throw new RuntimeError(\sprintf('The callable passed to the "%s" %s must be a Closure in sandbox mode.', $thing, $type));
            }

            \Shopware\PHPExtension\Twig\Internal\Operations::deprecate('twig/twig', '3.15', 'Passing a callable that is not a PHP \Closure as an argument to the "%s" %s is deprecated.', $thing, $type);
        }

        /**
         * @internal to be removed in Twig 4
         */
        public static function captureOutput(iterable $body): string
        {
            $level = ob_get_level();
            ob_start();

            try {
                foreach ($body as $data) {
                    echo $data;
                }
            } catch (\Throwable $e) {
                while (ob_get_level() > $level) {
                    ob_end_clean();
                }

                throw $e;
            }

            return ob_get_clean();
        }

        /**
         * @internal
         */
        public static function parseParentFunction(Parser $parser, Node $fakeNode, $args, int $line): AbstractExpression
        {
            if (!$blockName = $parser->peekBlockStack()) {
                throw new SyntaxError('Calling the "parent" function outside of a block is forbidden.', $line, $parser->getStream()->getSourceContext());
            }

            if (!$parser->hasInheritance()) {
                throw new SyntaxError('Calling the "parent" function on a template that does not call "extends" or "use" is forbidden.', $line, $parser->getStream()->getSourceContext());
            }

            return new ParentExpression($blockName, $line);
        }

        /**
         * @internal
         */
        public static function parseBlockFunction(Parser $parser, Node $fakeNode, $args, int $line): AbstractExpression
        {
            $fakeFunction = new TwigFunction('block', static fn ($name, $template = null) => null);
            $args = (new CallableArgumentsExtractor($fakeNode, $fakeFunction))->extractArguments($args);

            return new BlockReferenceExpression($args[0], $args[1] ?? null, $line);
        }

        /**
         * @internal
         */
        public static function parseAttributeFunction(Parser $parser, Node $fakeNode, $args, int $line): AbstractExpression
        {
            $fakeFunction = new TwigFunction('attribute', static fn ($variable, $attribute, $arguments = null) => null);
            $args = (new CallableArgumentsExtractor($fakeNode, $fakeFunction))->extractArguments($args);

            /*
            Deprecation to uncomment sometimes during the lifetime of the 4.x branch
            $src = $parser->getStream()->getSourceContext();
            $dep = new DeprecatedCallableInfo('twig/twig', '3.15', 'The "attribute" function is deprecated, use the "." notation instead.');
            $dep->setName('attribute');
            $dep->setType('function');
            $dep->triggerDeprecation($src->getPath() ?: $src->getName(), $line);
            */

            return new GetAttrExpression($args[0], $args[1], $args[2] ?? null, Template::ANY_CALL, $line);
        }

        /**
         * @return \Closure|bool A closure checking that the property is initialized, true to only rely on isset(),
         *                       or false when the property cannot be read from outside the object
         */
        private static function getPropertyChecker(string $class, string $property): \Closure|bool
        {
            static $classReflectors = [];

            $class = $classReflectors[$class] ??= new \ReflectionClass($class);

            if (!$class->hasProperty($property)) {
                static $propertyExists;

                return $propertyExists ??= \Closure::fromCallable('property_exists');
            }

            $property = $class->getProperty($property);

            if (!$property->isPublic() || $property->isStatic()) {
                // isset() on an inaccessible property can only be true through __isset()
                return $class->hasMethod('__isset');
            }

            return static fn ($object) => $property->isInitialized($object);
        }
    }
}
