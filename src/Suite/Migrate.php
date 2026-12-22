<?php

declare(strict_types=1);

namespace AliesDev\PsalmTester\Suite;

use AliesDev\PsalmTester\ArgumentTokenizer;
use AliesDev\PsalmTester\Phpt;
use AliesDev\PsalmTester\PhptParser;
use AliesDev\PsalmTester\PsalmTester;
use AliesDev\PsalmTester\Result;
use PHPUnit\Framework\Constraint\StringMatchesFormatDescription;

/**
 * Converts 0.4 .phpt fixtures into suite fixtures: --FILE-- becomes the fixture, each
 * `IssueType on line N: message` expectation a `// error:` marker on that line. Fixtures with
 * different --ARGS-- configs go to different suites; what cannot be represented is reported and
 * left out, never approximated.
 *
 * Two conversions need evidence from Psalm: an `on line %d` expectation takes the line of the issue
 * a run of the original fixture (0.4 mode) reports for it, and `@psalm-check-type` tags become
 * assertType() calls only when the migrated suite's run gives every converted call the verdict the
 * tag had in the original run (both pass).
 *
 * @internal
 * @psalm-import-type Check from CheckTypeConversion
 * @psalm-type Expected = array{type: string, line: ?int, pattern: string, text: ?string}
 * @psalm-type Parsed = array{phpt: string, key: string, config: string, code: string, firstLine: int, expected: list<Expected>, run: bool}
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
    public function migrate(string $phptDir, string $suiteDir, string $defaultConfig, string $psalm): int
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
        $parsed = [];

        foreach (self::phptFiles($phptDir) as $phpt) {
            $relative = \substr($phpt, \strlen($phptDir) + 1);

            try {
                $parsed[$relative] = $this->parse($phpt, $defaultConfig);
            } catch (\DomainException $e) {
                $skipped[$e->getMessage()][] = $relative;
            }
        }

        $results = $this->runOriginals($parsed, $defaultConfig, $psalm);
        /** @var array<string, list<Check>> $checks */
        $checks = [];

        foreach ($parsed as $relative => $fixture) {
            try {
                [$code, $fixtureChecks] = self::finish($fixture, $results[$relative] ?? null);
            } catch (\DomainException $e) {
                $skipped[$e->getMessage()][] = $relative;

                continue;
            }

            if ($fixtureChecks !== []) {
                $checks[$relative] = $fixtureChecks;
            }

            $groups[$fixture['key']] ??= ['config' => $fixture['config'], 'fixtures' => []];
            $groups[$fixture['key']]['fixtures'][$relative] = $code;
        }

        $used = [];
        $suites = [];
        $migrated = 0;
        $convertedCount = 0;
        $failures = [];

        foreach ($groups as $key => $group) {
            $dir = $this->suiteDirectory($suiteDir, $key, $group['config'], $used);

            if ($dir === null) {
                $skipped[\sprintf('%s/psalm.xml exists and is unreadable or not the config these fixtures ran with', $suiteDir)] = \array_keys($group['fixtures']);

                continue;
            }

            $used[$dir] = true;
            $written = [];

            foreach ($group['fixtures'] as $relative => $code) {
                $target = $dir . '/fixtures/' . \substr($relative, 0, -5) . '.php';
                $directory = \dirname($target);

                if (\file_exists($target)) {
                    $skipped['the target fixture already exists'][] = $relative;
                } elseif ((!\is_dir($directory) && !@\mkdir($directory, 0777, true) && !\is_dir($directory)) || @\file_put_contents($target, $code) !== \strlen($code)) {
                    $skipped['the fixture could not be written'][] = $relative;
                } else {
                    $written[$relative] = true;
                }
            }

            if ($written === []) {
                continue;
            }

            $config = $this->suiteConfig($group['config'], $dir);
            $newConfig = !\file_exists($dir . '/psalm.xml');

            if ($newConfig && @\file_put_contents($dir . '/psalm.xml', $config) !== \strlen($config)) {
                $failures[] = \sprintf('Failed to write %s/psalm.xml: its %d fixtures have no config.', $dir, \count($written));

                continue;
            }

            $converted = \array_intersect_key($checks, $written);
            $deleted = $this->verifyConversions($dir, $converted, $psalm, $skipped);
            $convertedCount += \count($converted) - $deleted;

            if ($deleted === \count($written)) {
                // every fixture went again: leave no empty suite behind
                if ($newConfig) {
                    @\unlink($dir . '/psalm.xml');
                    @\rmdir($dir);
                }

                continue;
            }

            $migrated += \count($written) - $deleted;
            $suites[] = $dir;
        }

        \ksort($skipped);
        $report = \sprintf("Migrated %d fixtures into %d suites: %s\n", $migrated, \count($suites), \implode(', ', $suites));
        $report .= \sprintf("Converted @psalm-check-type into assertType() in %d of them.\n", $convertedCount);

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
     * @return Parsed
     * @throws \DomainException naming what cannot be represented
     */
    private function parse(string $phpt, string $defaultConfig): array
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

        $expected = [];
        $run = \str_contains($code, CheckTypeConversion::TAG);

        foreach (\explode("\n", $expectation) as $line) {
            if (\trim($line) === '') {
                continue;
            }

            if (\preg_match('/^(\w+) on line (\d+|%d): (.*)$/', $line, $match) !== 1) {
                throw new \DomainException('expected output that is not an issue line');
            }

            $text = isset($sections['EXPECT']) ? SourceIndex::markerText($match[3]) : self::longestLiteral($match[3]);
            $run = $run || $match[2] === '%d';
            $expected[] = [
                'type' => $match[1],
                'line' => $match[2] === '%d' ? null : (int) $match[2],
                'pattern' => isset($sections['EXPECT']) ? \str_replace('%', '%%', $line) : $line,
                'text' => $text === '' ? null : $text,
            ];
        }

        [$key, $config] = $this->config($sections['ARGS'][0] ?? '', $defaultConfig);

        return ['phpt' => $phpt, 'key' => $key, 'config' => $config, 'code' => $code, 'firstLine' => $firstLine, 'expected' => $expected, 'run' => $run];
    }

    /**
     * Runs the originals that need evidence the way 0.4 ran them.
     *
     * @param array<string, Parsed> $parsed
     * @return array<string, Result>
     */
    private function runOriginals(array $parsed, string $defaultConfig, string $psalm): array
    {
        $phpts = [];

        foreach ($parsed as $relative => $fixture) {
            if ($fixture['run']) {
                $phpts[$relative] = Phpt::fromFile($fixture['phpt']);
            }
        }

        return $phpts === [] ? [] : PsalmTester::create()->withPsalm($psalm)->withConfig($defaultConfig)->withWorkingDirectory($this->cwd)->run($phpts);
    }

    /**
     * The fixture's code: `on line %d` expectations resolved from the original run, check-type tags
     * converted, markers placed.
     *
     * @param Parsed $fixture
     * @return array{string, list<Check>}
     * @throws \DomainException
     */
    private static function finish(array $fixture, ?Result $result): array
    {
        $code = $fixture['code'];
        $checks = [];

        if ($fixture['run'] && ($result === null || $result->outcome !== \AliesDev\PsalmTester\Outcome::Passed)) {
            throw new \DomainException('the original .phpt does not pass in 0.4 mode, so nothing can be taken from its run');
        }

        $issues = $result === null ? [] : $result->issues;

        if (\str_contains($code, CheckTypeConversion::TAG)) {
            [$code, $checks] = CheckTypeConversion::convert($code);

            foreach ($issues as $issue) {
                if ($issue->type === 'CheckType') {
                    throw new \DomainException('a @psalm-check-type the original expects to fail, which assertType() would turn into a failing fixture');
                }
            }
        }

        $markers = [];

        foreach ($fixture['expected'] as $i => $expected) {
            $line = $expected['line'];

            if ($line === null) {
                // A passing run matched its whole output against the expectation, issue i against line i.
                $candidate = $issues[$i] ?? null;
                $lines = $candidate !== null && \count($issues) === \count($fixture['expected']) && self::matches($expected['pattern'], $candidate)
                    ? [$candidate->line]
                    : \array_values(\array_unique(\array_map(
                        static fn(\AliesDev\PsalmTester\Issue $issue): int => $issue->line,
                        \array_filter($issues, static fn(\AliesDev\PsalmTester\Issue $issue): bool => self::matches($expected['pattern'], $issue)),
                    )));

                if (\count($lines) !== 1) {
                    throw new \DomainException(\sprintf('an issue `on line %%d` with %s candidate lines in the original run', $lines === [] ? 'no' : 'several'));
                }

                $line = $lines[0];
            }

            $markers[$line - $fixture['firstLine'] + 1][] = [$expected['type'], $expected['text']];
        }

        return [self::placeMarkers($code . "\n", $markers), $checks];
    }

    private static function matches(string $pattern, \AliesDev\PsalmTester\Issue $issue): bool
    {
        $line = \sprintf('%s on line %d: %s', $issue->type, $issue->line, $issue->message);

        return (new StringMatchesFormatDescription(\str_replace('on line %d:', 'on line ' . $issue->line . ':', $pattern)))->evaluate($line, '', true) === true;
    }

    /**
     * Runs the suite and keeps a converted fixture only if every converted call is witnessed with the
     * verdict `same`, as its tag passed in the original run, and every issue the original expected is
     * still reported (an assertType() call reads the variable, so `UnusedVariable` can go away); the
     * others are deleted again.
     *
     * @param array<string, list<Check>> $converted relative .phpt path => checks in call order
     * @param array<string, list<string>> $skipped
     * @param-out array<string, list<string>> $skipped
     * @return int how many fixtures were deleted
     */
    private function verifyConversions(string $dir, array $converted, string $psalm, array &$skipped): int
    {
        if ($converted === []) {
            return 0;
        }

        $suite = Suite::load($dir);
        $sources = $suite->snapshot();
        $evidence = (new PolyfillProducer($psalm, $this->cwd))->produce($suite);
        $files = (new Verifier($this->cwd))->verify($suite, $evidence, $sources, [])->files;
        $root = (string) \realpath($dir);
        $deleted = 0;

        foreach ($converted as $relative => $checks) {
            $file = (string) \realpath($dir . '/fixtures/' . \substr($relative, 0, -5) . '.php');
            $sites = SourceIndex::fromContents((string) \file_get_contents($file))->sites;
            $reason = null;

            if ($evidence->failure !== null) {
                $reason = 'converted @psalm-check-type could not be verified: the suite run proved nothing';
            }

            foreach ($checks as $i => $check) {
                $witnesses = isset($sites[$i]) ? $evidence->witnesses[$file][$sites[$i]['offset']] ?? [] : [];
                $verdicts = \array_unique(\array_column($witnesses, 'verdict'));

                if ($reason === null && $verdicts !== ['same']) {
                    $reason = match (true) {
                        $witnesses === [] => 'converted @psalm-check-type: the assertType() call was never analysed in the suite',
                        !$check['exact'] => 'non-exact @psalm-check-type: the strict assertType() gives another verdict',
                        default => 'converted @psalm-check-type-exact: assertType() gives another verdict in the suite run',
                    };
                }
            }

            foreach ($files[$file]->failures ?? [] as $failure) {
                if ($reason === null && \str_contains($failure, ', Psalm reported none here')) {
                    $reason = 'converted @psalm-check-type: an issue the original expected is no longer reported';
                }
            }

            if ($reason !== null) {
                @\unlink($file);

                $directory = \dirname($file);

                while (\strlen($directory) > \strlen($root) && @\rmdir($directory)) {
                    $directory = \dirname($directory);
                }

                $skipped[$reason][] = $relative;
                ++$deleted;
            }
        }

        return $deleted;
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
     * The longest literal part of an EXPECTF message, between format specifiers.
     */
    private static function longestLiteral(string $format): string
    {
        $parts = \preg_split('/%r.*?%r|%[a-zA-Z]/', \str_replace('%%', "\0", $format)) ?: [];
        $parts = \array_map(static fn(string $part): string => SourceIndex::markerText(\str_replace("\0", '%', $part)), $parts);
        \usort($parts, static fn(string $a, string $b): int => \strlen($b) <=> \strlen($a));

        return $parts[0] ?? '';
    }

    private function suiteConfig(string $config, string $suiteDir): string
    {
        $dom = new \DOMDocument();
        $dom->preserveWhiteSpace = true;
        $dom->load($config);
        $root = $dom->documentElement ?? throw new \RuntimeException(\sprintf('%s has no root element.', $config));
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

        // In the config's namespace; a config without one gets elements without one (no xmlns="").
        $element = static fn(string $name): \DOMElement => $root->namespaceURI === null ? $dom->createElement($name) : $dom->createElementNS($root->namespaceURI, $name);
        $projectFiles = $element('projectFiles');

        foreach (\is_dir($suiteDir . '/support') ? ['fixtures', 'support'] : ['fixtures'] as $name) {
            $directory = $element('directory');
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
