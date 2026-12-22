<?php

declare(strict_types=1);

namespace AliesDev\PsalmTester\Suite;

use AliesDev\PsalmTester\ArgumentTokenizer;
use AliesDev\PsalmTester\PhptParser;

/**
 * Converts 0.4 .phpt fixtures into suite fixtures: --FILE-- becomes the fixture, each
 * `IssueType on line N: message` expectation a `// error:` marker on that line. Fixtures with
 * different --ARGS-- configs go to different suites; what cannot be represented is reported and
 * left out, never approximated.
 *
 * @internal
 */
final readonly class Migrate
{
    /** Arguments the suite runner passes itself. */
    private const IMPLIED_ARGUMENTS = ['--no-progress', '--no-diff', '--no-cache', '--threads=1'];

    /**
     * @param resource $out
     */
    public function __construct(
        private string $cwd,
        private mixed $out,
    ) {}

    /**
     * @throws \InvalidArgumentException
     */
    public function migrate(string $phptDir, string $suiteDir, string $defaultConfig): int
    {
        $phptDir = \realpath($this->absolute($phptDir));
        $defaultConfig = \realpath($this->absolute($defaultConfig));

        if ($phptDir === false || !\is_dir($phptDir)) {
            throw new \InvalidArgumentException('The .phpt directory does not exist.');
        }

        if ($defaultConfig === false) {
            throw new \InvalidArgumentException('The --config file does not exist.');
        }

        $suiteDir = \rtrim($this->absolute($suiteDir), '/');
        $suites = [];
        $skipped = [];
        $migrated = 0;

        foreach (self::phptFiles($phptDir) as $phpt) {
            $relative = \substr($phpt, \strlen($phptDir) + 1);

            try {
                [$config, $code] = $this->convert($phpt, $defaultConfig);
            } catch (\DomainException $e) {
                $skipped[$e->getMessage()][] = $relative;

                continue;
            }

            $suites[$config] ??= $config === $defaultConfig ? $suiteDir : $suiteDir . '-' . \strtolower((string) \preg_replace('/[^A-Za-z0-9]+/', '-', \basename($config, '.xml')));
            $target = $suites[$config] . '/fixtures/' . \substr($relative, 0, -5) . '.php';

            if (\file_exists($target)) {
                $skipped['the target fixture already exists'][] = $relative;

                continue;
            }

            @\mkdir(\dirname($target), 0777, true);
            \file_put_contents($target, $code);
            ++$migrated;
        }

        foreach ($suites as $config => $dir) {
            if (!\file_exists($dir . '/psalm.xml')) {
                \file_put_contents($dir . '/psalm.xml', self::suiteConfig($config, $dir));
            }
        }

        \ksort($skipped);
        $report = \sprintf("Migrated %d fixtures into %d suites: %s\n", $migrated, \count($suites), \implode(', ', $suites));

        foreach ($skipped as $reason => $files) {
            $report .= \sprintf("Not migrated, %s (%d):\n  %s\n", $reason, \count($files), \implode("\n  ", $files));
        }

        \fwrite($this->out, $report);

        return 0;
    }

    /**
     * @return array{string, string} the config the fixture ran with and the fixture's code
     * @throws \DomainException naming what cannot be represented
     */
    private function convert(string $phpt, string $defaultConfig): array
    {
        try {
            $sections = PhptParser::parseSource((string) \file_get_contents($phpt), $phpt);
        } catch (\InvalidArgumentException|\LogicException $e) {
            throw new \DomainException('the .phpt does not parse: ' . (string) \preg_replace('/ in \S+\.phpt/', '', $e->getMessage()));
        }

        foreach (['SKIPIF', 'XFAIL', 'CONFLICTS'] as $section) {
            if (isset($sections[$section])) {
                throw new \DomainException(\sprintf('--%s-- has no suite equivalent', $section));
            }
        }

        if (!isset($sections['FILE'])) {
            throw new \DomainException('no --FILE-- section');
        }

        [$code, $firstLine] = $sections['FILE'];
        $expectation = $sections['EXPECT'][0] ?? $sections['EXPECTF'][0] ?? null;

        if ($expectation === null) {
            throw new \DomainException('no --EXPECT-- or --EXPECTF-- section');
        }

        $markers = [];

        foreach (\explode("\n", $expectation) as $line) {
            if (\trim($line) === '') {
                continue;
            }

            if (\preg_match('/^(\w+) on line (\d+|%d): (.*)$/', $line, $match) !== 1) {
                throw new \DomainException('expected output that is not an issue line');
            }

            if ($match[2] === '%d') {
                throw new \DomainException('an issue line given as a format specifier');
            }

            $text = isset($sections['EXPECT']) ? SourceIndex::markerText($match[3]) : self::longestLiteral($match[3]);
            $markers[(int) $match[2] - $firstLine + 1][] = $match[1] . ($text === '' ? '' : ' "' . $text . '"');
        }

        return [$this->config($sections['ARGS'][0] ?? '', $defaultConfig), self::placeMarkers($code . "\n", $markers)];
    }

    private function config(string $arguments, string $defaultConfig): string
    {
        $tokens = ArgumentTokenizer::tokenize($arguments);
        $config = $defaultConfig;

        for ($i = 0, $count = \count($tokens); $i < $count; ++$i) {
            $token = $tokens[$i];

            if (\in_array($token, self::IMPLIED_ARGUMENTS, true)) {
                continue;
            }

            if (\preg_match('/^(?:--config=|-c)(.+)$/', $token, $match) === 1 || (\in_array($token, ['--config', '-c'], true) && isset($tokens[$i + 1]))) {
                $path = $match[1] ?? $tokens[++$i];
                $real = \realpath($this->absolute($path));
                $config = $real !== false ? $real : throw new \DomainException(\sprintf('--ARGS-- names a config that does not exist (%s)', $path));

                continue;
            }

            throw new \DomainException(\sprintf('--ARGS-- %s has no suite equivalent', $token));
        }

        return $config;
    }

    /**
     * A lone marker trails its line when the line ends in code; several markers, or a line ending
     * in a `//` comment, stack on their own lines above it, which needs the line to start with code.
     *
     * @param array<int, list<string>> $markers line => directives
     * @throws \DomainException
     */
    private static function placeMarkers(string $code, array $markers): string
    {
        $lines = \explode("\n", $code);
        $layout = self::layout($code);

        foreach ($markers as $line => $directives) {
            if (!isset($layout[$line])) {
                throw new \DomainException('an expected issue outside the --FILE-- code');
            }

            [$trails, $starts] = $layout[$line];

            if (\count($directives) === 1 && $trails) {
                $lines[$line - 1] .= ' // error: ' . $directives[0];
            } elseif ($starts) {
                $indent = \substr($lines[$line - 1], 0, \strspn($lines[$line - 1], " \t"));
                $lines[$line - 1] = \implode("\n", [...\array_map(static fn(string $directive): string => $indent . '// error: ' . $directive, $directives), $lines[$line - 1]]);
            } else {
                throw new \DomainException('an expected issue on a line no marker can address (inside a string or comment)');
            }
        }

        return \implode("\n", $lines);
    }

    /**
     * Per line: whether a trailing `//` comment there is a marker for it (the line ends in code,
     * outside strings and comments) and whether a marker line above applies to it (the line
     * starts with code).
     *
     * @return array<int, array{bool, bool}>
     */
    private static function layout(string $code): array
    {
        $tokens = [];
        $offset = 0;

        foreach (\token_get_all($code) as $token) {
            [$id, $text] = \is_array($token) ? [$token[0], $token[1]] : [null, $token];
            $tokens[] = ['id' => $id, 'text' => $text, 'offset' => $offset];
            $offset += \strlen($text);
        }

        $layout = [];
        $lineStart = 0;
        $k = 0;
        $count = \count($tokens);

        while (($newline = \strpos($code, "\n", $lineStart)) !== false) {
            while ($k + 1 < $count && $tokens[$k + 1]['offset'] <= $lineStart) {
                ++$k;
            }

            $atStart = $tokens[$k];
            $first = $atStart['id'] === \T_WHITESPACE ? $k + 1 : $k;
            $starts = ($atStart['offset'] === $lineStart || $atStart['id'] === \T_WHITESPACE)
                && isset($tokens[$first]) && $tokens[$first]['offset'] < $newline && self::isCode($tokens[$first]['id']);

            $m = $k;

            while ($m + 1 < $count && $tokens[$m + 1]['offset'] <= $newline) {
                ++$m;
            }

            $previous = $m > 0 ? $tokens[$m - 1] : null;
            $trails = $tokens[$m]['id'] === \T_WHITESPACE && $tokens[$m]['offset'] > $lineStart && $previous !== null
                && !\in_array($previous['id'], [\T_INLINE_HTML, \T_OPEN_TAG], true)
                && !($previous['id'] === \T_COMMENT && !\str_starts_with($previous['text'], '/*'));
            $layout[\count($layout) + 1] = [$trails, $starts];
            $lineStart = $newline + 1;
        }

        return $layout;
    }

    private static function isCode(?int $id): bool
    {
        return !\in_array($id, [\T_WHITESPACE, \T_COMMENT, \T_DOC_COMMENT, \T_INLINE_HTML, \T_OPEN_TAG], true);
    }

    /**
     * The longest literal part of an EXPECTF message, between format specifiers.
     */
    private static function longestLiteral(string $format): string
    {
        $parts = \preg_split('/%r.*?%r|%[a-zA-Z]/', \str_replace('%%', "\0", $format)) ?: [];
        $parts = \array_map(static fn(string $part): string => SourceIndex::markerText(\str_replace("\0", '%', $part)), $parts);
        \usort($parts, static fn(string $a, string $b): int => \strlen($b) <=> \strlen($a));

        return $parts[0] ?? '';
    }

    private static function suiteConfig(string $config, string $suiteDir): string
    {
        $dom = new \DOMDocument();
        $dom->preserveWhiteSpace = true;
        $dom->load($config);
        $root = $dom->documentElement ?? throw new \RuntimeException(\sprintf('%s has no root element.', $config));
        $from = \dirname($config);

        // 0.4 passed the fixtures as file arguments, where Psalm never looks for unused code; a suite
        // is analysed as a project, where Psalm 7 does unless the config says otherwise.
        if (!$root->hasAttribute('findUnusedCode')) {
            $root->setAttribute('findUnusedCode', 'false');
        }

        foreach (['autoloader', 'errorBaseline', 'cacheDirectory'] as $attribute) {
            if ($root->hasAttribute($attribute)) {
                $root->setAttribute($attribute, self::rebase($root->getAttribute($attribute), $from, $suiteDir));
            }
        }

        foreach (\iterator_to_array($root->getElementsByTagName('projectFiles')) as $projectFiles) {
            $projectFiles->parentNode?->removeChild($projectFiles);
        }

        foreach (['file' => 'name', 'directory' => 'name', 'plugin' => 'filename'] as $element => $attribute) {
            foreach ($root->getElementsByTagName($element) as $node) {
                if ($node->hasAttribute($attribute)) {
                    $node->setAttribute($attribute, self::rebase($node->getAttribute($attribute), $from, $suiteDir));
                }
            }
        }

        $projectFiles = $dom->createElementNS($root->namespaceURI ?? '', 'projectFiles');

        foreach (\is_dir($suiteDir . '/support') ? ['fixtures', 'support'] : ['fixtures'] as $name) {
            $directory = $dom->createElementNS($root->namespaceURI ?? '', 'directory');
            $directory->setAttribute('name', $name);
            $projectFiles->append("\n        ", $directory);
        }

        $projectFiles->append("\n    ");
        $root->append('    ', $projectFiles, "\n");

        return (string) $dom->saveXML();
    }

    private static function rebase(string $path, string $from, string $to): string
    {
        if ($path === '' || \str_starts_with($path, '/')) {
            return $path;
        }

        $target = \realpath($from . '/' . $path);
        $base = \realpath($to);
        $target = \explode('/', \rtrim($target === false ? $from . '/' . $path : $target, '/'));
        $base = \explode('/', $base === false ? $to : $base);
        $common = 0;

        while (isset($target[$common], $base[$common]) && $target[$common] === $base[$common]) {
            ++$common;
        }

        return \str_repeat('../', \count($base) - $common) . \implode('/', \array_slice($target, $common));
    }

    /**
     * @return list<string>
     */
    private static function phptFiles(string $dir): array
    {
        $files = [];

        /** @var \SplFileInfo $file */
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS)) as $file) {
            if ($file->isFile() && $file->getExtension() === 'phpt') {
                $files[] = $file->getPathname();
            }
        }

        \sort($files, \SORT_STRING);

        return $files;
    }

    private function absolute(string $path): string
    {
        return \str_starts_with($path, '/') ? $path : $this->cwd . '/' . $path;
    }
}
