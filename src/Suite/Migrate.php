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
        $groups = [];
        $skipped = [];

        foreach (self::phptFiles($phptDir) as $phpt) {
            $relative = \substr($phpt, \strlen($phptDir) + 1);

            try {
                [$key, $config, $code] = $this->convert($phpt, $defaultConfig);
            } catch (\DomainException $e) {
                $skipped[$e->getMessage()][] = $relative;

                continue;
            }

            $groups[$key] ??= ['config' => $config, 'fixtures' => []];
            $groups[$key]['fixtures'][$relative] = $code;
        }

        $used = [];
        $suites = [];
        $migrated = 0;
        $failures = [];

        $targets = [];

        // every suite's config is built before anything is written: one that cannot be built leaves
        // nothing behind, so the migration can run again once it is fixed
        foreach ($groups as $key => $group) {
            $dir = $this->suiteDirectory($suiteDir, $key, $group['config'], $used);

            if ($dir === null) {
                $skipped[\sprintf('%s/psalm.xml exists and is unreadable or not the config these fixtures ran with', $suiteDir)] = \array_keys($group['fixtures']);

                continue;
            }

            $used[$dir] = true;
            $targets[$key] = [$dir, $this->suiteConfig($group['config'], $dir)];
        }

        foreach ($targets as $key => [$dir, $config]) {
            $group = $groups[$key];
            $createdConfig = !\file_exists($dir . '/psalm.xml');

            // the config may have appeared or changed since the directory was chosen (another group
            // wrote it through another path to the same directory, or someone else did)
            if (!$createdConfig && @\file_get_contents($dir . '/psalm.xml') !== $config) {
                $skipped[\sprintf('%s/psalm.xml changed after migrate chose it and is not the config these fixtures ran with', $dir)] = \array_keys($group['fixtures']);

                continue;
            }

            if ($createdConfig && ((!\is_dir($dir) && !@\mkdir($dir, 0777, true) && !\is_dir($dir)) || @\file_put_contents($dir . '/psalm.xml', $config) !== \strlen($config))) {
                $failures[] = \sprintf('Failed to write %s/psalm.xml, so its %d fixtures were not written.', $dir, \count($group['fixtures']));

                continue;
            }

            $written = 0;

            foreach ($group['fixtures'] as $relative => $code) {
                $target = $dir . '/fixtures/' . \substr($relative, 0, -5) . '.php';
                $directory = \dirname($target);

                if (\file_exists($target)) {
                    $skipped['the target fixture already exists'][] = $relative;
                } elseif ((!\is_dir($directory) && !@\mkdir($directory, 0777, true) && !\is_dir($directory)) || @\file_put_contents($target, $code) !== \strlen($code)) {
                    $skipped['the fixture could not be written'][] = $relative;
                } else {
                    ++$written;
                }
            }

            if ($written === 0) {
                if ($createdConfig) {
                    @\unlink($dir . '/psalm.xml');
                }

                continue;
            }

            $migrated += $written;
            $suites[] = $dir;
        }

        \ksort($skipped);
        $report = \sprintf("Migrated %d fixtures into %d suites: %s\n", $migrated, \count($suites), \implode(', ', $suites));

        foreach ($skipped as $reason => $files) {
            $report .= \sprintf("Not migrated, %s (%d):\n  %s\n", $reason, \count($files), \implode("\n  ", $files));
        }

        \fwrite($this->out, $report . \implode('', \array_map(static fn(string $failure): string => $failure . "\n", $failures)));

        return $failures === [] ? 0 : 1;
    }

    /**
     * The suite directory of one --ARGS-- group: SUITE_DIR for fixtures without --ARGS--, else
     * SUITE_DIR-<config name>, numbered from 2 when another group or another config has it. A config
     * on disk that cannot be read counts as another config. Null when SUITE_DIR already holds one.
     *
     * @param array<string, true> $used
     */
    private function suiteDirectory(string $suiteDir, string $key, string $config, array $used): ?string
    {
        $base = $key === '' ? $suiteDir : $suiteDir . '-' . \strtolower(\trim((string) \preg_replace('/[^A-Za-z0-9]+/', '-', \basename($config, '.xml')), '-'));

        for ($n = 1; ; ++$n) {
            $dir = $n === 1 ? $base : $base . '-' . $n;
            $existing = \file_exists($dir . '/psalm.xml') ? @\file_get_contents($dir . '/psalm.xml') : null;

            if (!isset($used[$dir]) && ($existing === null || $existing === $this->suiteConfig($config, $dir))) {
                return $dir;
            }

            if ($key === '') {
                return null;
            }
        }
    }

    /**
     * @return array{string, string, string} the --ARGS-- group, the config the fixture ran with and the fixture's code
     * @throws \DomainException naming what cannot be represented
     */
    private function convert(string $phpt, string $defaultConfig): array
    {
        $raw = @\file_get_contents($phpt);

        if ($raw === false) {
            throw new \DomainException('the .phpt cannot be read');
        }

        try {
            $sections = PhptParser::parseSource($raw, $phpt);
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

        foreach (self::issueLines($expectation) as [$type, $line, $message]) {
            if ($line === '%d') {
                throw new \DomainException('an issue line given as a format specifier');
            }

            $text = isset($sections['EXPECT']) ? SourceIndex::markerText($message) : self::longestLiteral($message);
            $markers[(int) $line - $firstLine + 1][] = [$type, $text === '' ? null : $text];
        }

        [$key, $config] = $this->config($sections['ARGS'][0] ?? '', $defaultConfig);

        return [$key, $config, self::placeMarkers($code . "\n", $markers)];
    }

    /**
     * The issues of an expectation as 0.4 printed them: `Type on line N: message`, where a message
     * Psalm reports over several lines continues on the lines after it, up to the next issue. Its
     * bytes stay as written (blank lines, trailing spaces): 0.4 compared them.
     *
     * @return list<array{string, string, string}> type, line (digits or %d) and message, its lines joined by "\n"
     * @throws \DomainException
     */
    private static function issueLines(string $expectation): array
    {
        $issues = [];
        /** @var ?array{string, string, string} $last */
        $last = null;

        foreach (\explode("\n", $expectation) as $line) {
            if (\preg_match('/^(\w+) on line (\d+|%d): (.*)$/', $line, $match) === 1) {
                if ($last !== null) {
                    $issues[] = $last;
                }

                $last = [$match[1], $match[2], $match[3]];
            } elseif ($last !== null) {
                $last[2] .= "\n" . $line;
            } elseif (\trim($line) !== '') {
                throw new \DomainException('expected output that is not an issue line');
            }
        }

        return $last === null ? $issues : [...$issues, $last];
    }

    /**
     * @return array{string, string} the group key (the --ARGS-- words) and the config they name
     */
    private function config(string $arguments, string $defaultConfig): array
    {
        try {
            $tokens = ArgumentTokenizer::tokenize($arguments);
        } catch (\InvalidArgumentException $e) {
            throw new \DomainException('--ARGS-- does not parse: ' . $e->getMessage());
        }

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

        return [\implode("\0", $tokens), $config];
    }

    /**
     * A lone marker trails its line when the line ends in code; several markers, or a line ending
     * in a `//` comment, stack on their own lines above it, which needs the line to start with code.
     *
     * Every placement is checked by reading the result back: each marker must apply to the line it
     * was written for, so nothing lands in inline HTML or a string.
     *
     * @param array<int, list<array{string, ?string}>> $markers line => [issue type, text]
     * @throws \DomainException
     */
    private static function placeMarkers(string $code, array $markers): string
    {
        $lines = \explode("\n", $code);
        $layout = self::layout($code);
        \ksort($markers);
        $expected = [];
        $inserted = 0;

        foreach ($markers as $line => $directives) {
            if (!isset($layout[$line])) {
                throw new \DomainException('an expected issue outside the --FILE-- code');
            }

            [$trails, $starts] = $layout[$line];

            $texts = \array_map(static fn(array $directive): string => '// error: ' . $directive[0] . ($directive[1] === null ? '' : ' "' . $directive[1] . '"'), $directives);

            if (\count($directives) === 1 && $trails) {
                $lines[$line - 1] .= ' ' . $texts[0];
            } elseif ($starts) {
                $indent = \substr($lines[$line - 1], 0, \strspn($lines[$line - 1], " \t"));
                $lines[$line - 1] = \implode("\n", [...\array_map(static fn(string $text): string => $indent . $text, $texts), $lines[$line - 1]]);
                $inserted += \count($directives);
            } else {
                throw new \DomainException('an expected issue on a line no marker can address (inside a string, a comment or inline HTML)');
            }

            foreach ($directives as [$type, $text]) {
                $expected[] = ($line + $inserted) . ' ' . $type . ' ' . (string) $text;
            }
        }

        $result = \implode("\n", $lines);
        $index = SourceIndex::fromContents($result);
        $actual = \array_map(static fn(array $marker): string => $marker['line'] . ' ' . $marker['type'] . ' ' . (string) $marker['text'], $index->markers);
        \sort($expected);
        \sort($actual);

        if ($index->malformed !== [] || $actual !== $expected) {
            throw new \DomainException('an expected issue on a line no marker can address (inside a string, a comment or inline HTML)');
        }

        return $result;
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
        return !\in_array($id, [\T_WHITESPACE, \T_COMMENT, \T_DOC_COMMENT, \T_INLINE_HTML, \T_OPEN_TAG, \T_OPEN_TAG_WITH_ECHO, \T_CLOSE_TAG], true);
    }

    /**
     * The longest literal part of an EXPECTF message, between format specifiers: raw `%r...%r`
     * sections first, as PHPUnit pairs them (across lines too), then `%%` and the other specifiers.
     */
    private static function longestLiteral(string $format): string
    {
        $parts = [];

        foreach (\preg_split('/%r.*?%r/s', $format) ?: [] as $chunk) {
            foreach (\preg_split('/%[a-zA-Z]/', \str_replace('%%', "\0", $chunk)) ?: [] as $part) {
                $parts[] = SourceIndex::markerText(\str_replace("\0", '%', $part));
            }
        }

        \usort($parts, static fn(string $a, string $b): int => \strlen($b) <=> \strlen($a));

        return $parts[0] ?? '';
    }

    private function suiteConfig(string $config, string $suiteDir): string
    {
        // the suite's config lives elsewhere, where relative includes would not resolve; Psalm reads paths
        // in included elements from the config's directory, so they are rebased with the rest below
        try {
            $dom = ConfigCopy::expand($config);
        } catch (\RuntimeException $e) {
            throw new \RuntimeException(\sprintf('%s %s.', $config, $e->getMessage()), 0, $e);
        }

        $root = $dom->documentElement ?? throw new \LogicException('an expanded document has a root');
        // With resolveFromConfigFile off Psalm read the config's paths from the directory 0.4 ran
        // in; the suite's config resolves every path from its own directory.
        // Psalm reads a boolean attribute as true only for "true" and "1".
        $from = $root->hasAttribute('resolveFromConfigFile') && !\in_array($root->getAttribute('resolveFromConfigFile'), ['true', '1'], true) ? $this->cwd : \dirname($config);
        $root->removeAttribute('resolveFromConfigFile');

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

        // an XML schema location is a URI relative to the document, whatever resolveFromConfigFile says
        $instance = 'http://www.w3.org/2001/XMLSchema-instance';

        if ($root->hasAttributeNS($instance, 'schemaLocation')) {
            $pairs = \preg_split('/\s+/', \trim($root->getAttributeNS($instance, 'schemaLocation'))) ?: [];

            foreach ($pairs as $i => $part) {
                if ($i % 2 === 1 && \preg_match('~^[a-z][a-z0-9+.-]*:~i', $part) !== 1) {
                    // a URI reference: its path, decoded, is a file path; a query or fragment stays as it is
                    [$path, $suffix] = \preg_match('/^([^?#]*)(.*)$/s', $part, $match) === 1 ? [$match[1], $match[2]] : [$part, ''];
                    $rebased = self::rebase(\rawurldecode($path), \dirname($config), $suiteDir);
                    $pairs[$i] = \implode('/', \array_map('rawurlencode', \explode('/', $rebased))) . $suffix;
                }
            }

            $root->setAttributeNS($instance, 'xsi:schemaLocation', \implode(' ', $pairs));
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

        $target = \explode('/', \rtrim(self::canonical($from . '/' . $path), '/'));
        $base = \explode('/', \rtrim(self::canonical($to), '/'));
        $common = 0;

        while (isset($target[$common], $base[$common]) && $target[$common] === $base[$common]) {
            ++$common;
        }

        return \str_repeat('../', \count($base) - $common) . \implode('/', \array_slice($target, $common));
    }

    /**
     * The real path of $path, also when it does not exist yet: the real path of its nearest existing
     * ancestor (symlinks resolved), with the rest of the path appended, `.` and `..` resolved.
     */
    private static function canonical(string $path): string
    {
        $tail = [];
        $real = \realpath($path);

        while ($real === false) {
            $parent = \dirname($path);

            if ($parent === $path) {
                return $path;
            }

            \array_unshift($tail, \basename($path));
            $path = $parent;
            $real = \realpath($path);
        }

        $segments = \explode('/', \rtrim($real, '/'));

        foreach ($tail as $segment) {
            if ($segment === '..') {
                \count($segments) > 1 && \array_pop($segments);
            } elseif ($segment !== '.' && $segment !== '') {
                $segments[] = $segment;
            }
        }

        return \implode('/', $segments);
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
