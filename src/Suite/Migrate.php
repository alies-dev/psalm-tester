<?php

declare(strict_types=1);

namespace AliesDev\PsalmTester\Suite;

use AliesDev\PsalmTester\ArgumentTokenizer;
use AliesDev\PsalmTester\Issue;
use AliesDev\PsalmTester\Outcome;
use AliesDev\PsalmTester\Phpt;
use AliesDev\PsalmTester\PhptParser;
use AliesDev\PsalmTester\PsalmTester;
use AliesDev\PsalmTester\Result;
use PHPUnit\Exception as PHPUnitException;
use PHPUnit\Framework\Constraint\StringMatchesFormatDescription;

/**
 * Converts 0.4 .phpt fixtures into suite fixtures: --FILE-- becomes the fixture, each
 * `IssueType on line N: message` expectation a `// error:` marker on that line. Fixtures with
 * different --ARGS-- configs go to different suites; what cannot be represented is reported and
 * left out, never approximated.
 *
 * Two conversions need evidence from Psalm: an `on line %d` expectation takes the line of the one
 * issue of a run of the original fixture (0.4 mode) that matches it, and `@psalm-check-type` tags
 * become assertType() calls only when the migrated suite gives every call the verdict the tag had in
 * the original run (both pass) and the fixture no issue the unconverted fixture does not get.
 *
 * @internal
 * @psalm-import-type Check from CheckTypeConversion
 * @psalm-type Expected = array{type: string, line: ?int, message: string, text: ?string}
 * @psalm-type Parsed = array{phpt: string, key: string, config: string, taint: bool, code: string, firstLine: int, expected: list<Expected>, run: bool, directives: list<string>, unmet: ?string, absorbs: bool}
 * @psalm-type Fixture = array{code: string, converted: ?string, checks: list<Check>, unmet?: ?string, directives?: bool}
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
        $runtime = null;
        $groups = [];
        $skipped = [];
        $parsed = [];

        foreach (self::phptFiles($phptDir) as $phpt) {
            $relative = \substr($phpt, \strlen($phptDir) + 1);

            try {
                $parsed[$relative] = $this->parse($phpt, $defaultConfig, $runtime ??= self::runtime($psalm, $this->cwd));
            } catch (\DomainException $e) {
                $skipped[$e->getMessage()][] = $relative;
            }
        }

        [$results, $runFailure] = $this->runOriginals($parsed, $defaultConfig, $psalm);

        foreach ($parsed as $relative => $fixture) {
            try {
                $finished = self::finish($fixture, $results[$relative] ?? null, $runFailure);
            } catch (\DomainException $e) {
                $skipped[$e->getMessage()][] = $relative;

                continue;
            }

            $groups[$fixture['key']] ??= ['config' => $fixture['config'], 'taint' => $fixture['taint'], 'fixtures' => []];
            $finished['unmet'] = $fixture['unmet'];
            $finished['directives'] = $fixture['directives'] !== [];
            $groups[$fixture['key']]['fixtures'][$relative] = $finished;
        }

        $used = [];
        $suites = [];
        $migrated = 0;
        $convertedCount = 0;
        $requiring = 0;
        $skippedHere = 0;
        $generated = false;
        $ownHandler = [];
        $failures = [];

        $targets = [];

        // every suite's config is built before anything is written: one that cannot be built leaves
        // nothing behind, so the migration can run again once it is fixed
        foreach ($groups as $key => $group) {
            $dir = $this->suiteDirectory($suiteDir, $key, $group['config'], $group['taint'], $used);

            if ($dir === null) {
                $skipped[\sprintf('%s/psalm.xml exists and is unreadable or not the config these fixtures ran with', $suiteDir)] = \array_keys($group['fixtures']);

                continue;
            }

            $used[$dir] = true;
            $targets[$key] = [$dir, $this->suiteConfig($group['config'], $dir, $group['taint'])];
        }

        foreach ($targets as $key => [$dir, $config]) {
            $group = $groups[$key];
            $newConfig = !\file_exists($dir . '/psalm.xml');

            // the config may have appeared or changed since the directory was chosen (another group
            // wrote it through another path to the same directory, or someone else did)
            if (!$newConfig && @\file_get_contents($dir . '/psalm.xml') !== $config) {
                $skipped[\sprintf('%s/psalm.xml changed after migrate chose it and is not the config these fixtures ran with', $dir)] = \array_keys($group['fixtures']);

                continue;
            }

            if ($newConfig && ((!\is_dir($dir) && !@\mkdir($dir, 0777, true) && !\is_dir($dir)) || @\file_put_contents($dir . '/psalm.xml', $config) !== \strlen($config))) {
                $failures[] = \sprintf('Failed to write %s/psalm.xml, so its %d fixtures were not written.', $dir, \count($group['fixtures']));

                continue;
            }

            $written = [];

            foreach ($group['fixtures'] as $relative => $fixture) {
                $target = $dir . '/fixtures/' . \substr($relative, 0, -5) . '.php';
                $directory = \dirname($target);
                $code = $fixture['code'];

                if (\file_exists($target)) {
                    $skipped['the target fixture already exists'][] = $relative;
                } elseif ((!\is_dir($directory) && !@\mkdir($directory, 0777, true) && !\is_dir($directory)) || @\file_put_contents($target, $code) !== \strlen($code)) {
                    $skipped['the fixture could not be written'][] = $relative;
                } else {
                    $written[$relative] = true;
                }
            }

            $path = static fn(string $relative): string => $dir . '/fixtures/' . \substr($relative, 0, -5) . '.php';

            if ($written === []) {
                if ($newConfig) {
                    @\unlink($dir . '/psalm.xml');
                    @\rmdir($dir);
                }

                continue;
            }

            $converted = \array_filter(\array_intersect_key($group['fixtures'], $written), static fn(array $fixture): bool => $fixture['converted'] !== null);
            $notCounted = $this->verifyConversions($dir, $converted, \array_intersect_key($group['fixtures'], $written), $psalm, $skipped);
            $convertedCount += \count(\array_diff_key($converted, $notCounted));
            $migrated += \count($written) - \count($notCounted);

            if (\count($notCounted) === \count($written)) {
                // leave no empty suite behind, yet keep a config someone edited and any fixture left as it is
                $remaining = \array_filter(\array_keys($written), static fn(string $relative): bool => \file_exists($path($relative)));

                if ($newConfig && $remaining === [] && @\file_get_contents($dir . '/psalm.xml') === $config) {
                    @\unlink($dir . '/psalm.xml');
                    @\rmdir($dir);
                }

                continue;
            }

            foreach (\array_diff_key($written, $notCounted) as $relative => $_) {
                $requiring += $group['fixtures'][$relative]['directives'] ? 1 : 0;
                $skippedHere += $group['fixtures'][$relative]['unmet'] !== null ? 1 : 0;
            }

            $suites[] = $dir;
            $generated = $generated || $newConfig;

            if ($newConfig && self::classMustBeFinalHandler(self::configRoot($group['config'])) !== null) {
                $ownHandler[] = $dir;
            }
        }

        \ksort($skipped);
        \sort($suites);
        $report = \sprintf("Migrated %d fixtures into %d suites: %s\n", $migrated, \count($suites), \implode(', ', $suites));
        $report .= \sprintf("Converted @psalm-check-type into assertType() in %d of them.\n", $convertedCount);

        if ($requiring > 0) {
            $report .= \sprintf("Turned --SKIPIF-- into `requires` directives in %d of them; %d are skipped here.\n", $requiring, $skippedHere);
        }

        if ($generated) {
            $report .= "The psalm.xml files written suppress ClassMustBeFinal and set hideExternalErrors=\"true\", as 0.4's file arguments did; remove them to test either.\n";
        }

        if ($ownHandler !== []) {
            $report .= \sprintf("These keep the ClassMustBeFinal handler their config sets: %s\n", \implode(', ', $ownHandler));
        }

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
    private function suiteDirectory(string $suiteDir, string $key, string $config, bool $taint, array $used): ?string
    {
        $named = $key === '' || $key === '--taint-analysis' ? $suiteDir : $suiteDir . '-' . \strtolower(\trim((string) \preg_replace('/[^A-Za-z0-9]+/', '-', \basename($config, '.xml')), '-'));
        $base = $taint ? $named . '-taint' : $named;

        for ($n = 1; ; ++$n) {
            $dir = $n === 1 ? $base : $base . '-' . $n;
            $existing = \file_exists($dir . '/psalm.xml') ? @\file_get_contents($dir . '/psalm.xml') : null;

            if (!isset($used[$dir]) && ($existing === null || $existing === $this->suiteConfig($config, $dir, $taint))) {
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
    private function parse(string $phpt, string $defaultConfig, Requirements|string $runtime): array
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

        foreach (['XFAIL', 'CONFLICTS'] as $section) {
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

        // --SKIPIF-- becomes `requires` directives, when it reads as them
        if (isset($sections['SKIPIF']) && \is_string($runtime)) {
            throw new \DomainException('--SKIPIF-- cannot be read: ' . $runtime);
        }

        $directives = isset($sections['SKIPIF']) && !\is_string($runtime) ? SkipIfScript::directives($sections['SKIPIF'][0], $runtime->runtime, $this->cwd) : [];
        $index = SourceIndex::fromContents("<?php\n" . \implode('', \array_map(static fn(string $directive): string => '// psalm-tester: ' . $directive . "\n", $directives)));

        if ($index->malformed !== []) {
            throw new \DomainException('--SKIPIF-- gives a requirement a directive cannot hold: ' . $index->malformed[0]['problem']);
        }

        try {
            $unmet = \is_string($runtime) ? null : $runtime->unmet($index->requirements);
        } catch (\RuntimeException $e) {
            throw new \DomainException('--SKIPIF-- requirements cannot be answered: ' . $e->getMessage());
        }

        $expected = [];
        // Every --EXPECTF-- runs: a %a or %A can absorb issues, which only the issue count of a run shows.
        $run = isset($sections['EXPECTF']) || CheckTypeConversion::hasTag($code);

        foreach (self::issueLines($expectation) as [$type, $line, $message]) {
            $text = isset($sections['EXPECT']) ? SourceIndex::markerText($message) : self::longestLiteral($message);
            $run = $run || $line === '%d';
            $expected[] = [
                'type' => $type,
                'line' => $line === '%d' ? null : (int) $line,
                'message' => isset($sections['EXPECT']) ? \str_replace('%', '%%', $message) : $message,
                'text' => $text === '' ? null : $text,
            ];
        }

        if (isset($sections['EXPECTF'])) {
            try {
                (new StringMatchesFormatDescription($expectation))->evaluate('', '', true);
            } catch (PHPUnitException $e) {
                throw new \DomainException('the --EXPECTF-- pattern is malformed: ' . $e->getMessage());
            }
        }

        [$key, $config, $taint] = $this->config($sections['ARGS'][0] ?? '', $defaultConfig);

        return [
            'phpt' => $phpt,
            'key' => $key,
            'config' => $config,
            'taint' => $taint,
            'code' => $code,
            'firstLine' => $firstLine,
            'expected' => $expected,
            // a fixture skipped here cannot run in 0.4 mode either
            'run' => $run && $unmet === null,
            'directives' => $directives,
            'unmet' => $unmet,
            // %a, %A or a raw %r...%r may span issues; `%%` is a literal percent
            'absorbs' => isset($sections['EXPECTF']) && (self::mayBeRaw($expectation) || \preg_match('/%[aA]/', \str_replace('%%', '', $expectation)) === 1),
        ];
    }

    /**
     * What answers requirements for the project of the analysing Psalm, or why nothing does.
     */
    private static function runtime(string $psalm, string $cwd): Requirements|string
    {
        try {
            return new Requirements(ProjectRuntime::ofPsalm($psalm), $cwd);
        } catch (\RuntimeException $e) {
            return $e->getMessage();
        }
    }

    /**
     * Runs the originals that need evidence the way 0.4 ran them.
     *
     * @param array<string, Parsed> $parsed
     * @return array{array<string, Result>, ?string} the results, or why there are none
     */
    private function runOriginals(array $parsed, string $defaultConfig, string $psalm): array
    {
        $phpts = [];

        foreach ($parsed as $relative => $fixture) {
            if ($fixture['run']) {
                $phpt = Phpt::fromFile($fixture['phpt']);
                // never run a --SKIPIF-- script: its directives decided that the fixture runs here
                $phpts[$relative] = new Phpt($phpt->code, $phpt->expectation, $phpt->arguments, $phpt->codeFirstLine, null, $phpt->xfail, $phpt->path, $phpt->conflicts);
            }
        }

        try {
            return [$phpts === [] ? [] : PsalmTester::create()->withPsalm($psalm)->withConfig($defaultConfig)->withWorkingDirectory($this->cwd)->run($phpts), null];
        } catch (\RuntimeException $e) {
            return [[], 'the original run failed: ' . $e->getMessage()];
        }
    }

    /**
     * The fixture's code with markers, `on line %d` expectations resolved from the original run, and
     * its check-type tags converted when it has any.
     *
     * @param Parsed $fixture
     * @return Fixture
     * @throws \DomainException
     */
    private static function finish(array $fixture, ?Result $result, ?string $runFailure): array
    {
        $issues = [];

        if ($fixture['unmet'] !== null) {
            foreach ($fixture['expected'] as $expected) {
                if ($expected['line'] === null || $fixture['absorbs']) {
                    throw new \DomainException(\sprintf('--EXPECTF-- needs a run to place its issues, and the fixture is skipped here (%s): migrate where it runs', $fixture['unmet']));
                }
            }
        }

        if ($fixture['run']) {
            if ($result === null || $result->outcome !== Outcome::Passed) {
                throw new \DomainException($runFailure ?? 'the original .phpt does not pass in 0.4 mode, so nothing can be taken from its run');
            }

            $issues = $result->issues;

            if (\count($issues) !== \count($fixture['expected'])) {
                throw new \DomainException('the original run reports another number of issues than the expectation has lines (a %a or %A absorbs some), so not every issue can get a marker');
            }
        }

        $markers = [];
        $lines = self::resolveLines($fixture['expected'], $issues);

        foreach ($fixture['expected'] as $i => $expected) {
            $markers[($expected['line'] ?? $lines[$i]) - $fixture['firstLine'] + 1][] = [$expected['type'], $expected['text']];
        }

        $code = $fixture['code'];
        $converted = null;
        $checks = [];

        // a fixture skipped here keeps its tags, which Psalm checks wherever it runs
        if ($fixture['unmet'] === null && CheckTypeConversion::hasTag($code)) {
            foreach ($issues as $issue) {
                if ($issue->type === 'CheckType') {
                    throw new \DomainException('a @psalm-check-type the original expects to fail, which assertType() would turn into a failing fixture');
                }
            }

            [$converted, $checks, $lines] = CheckTypeConversion::convert($code);
            // the conversion moves lines: each marker goes where its line went
            $moved = [];

            foreach ($markers as $line => $directives) {
                $moved[$lines[$line] ?? throw new \DomainException('an expected issue on a line of a @psalm-check-type docblock')] = $directives;
            }

            $converted = $checks === [] ? null : self::withDirectives(self::placeMarkers($converted . "\n", $moved), $fixture['directives']);
        }

        return ['code' => self::withDirectives(self::placeMarkers($code . "\n", $markers), $fixture['directives']), 'converted' => $converted, 'checks' => $checks];
    }

    /**
     * The code with `// psalm-tester:` directive lines right after its opening tag.
     *
     * @param list<string> $directives
     * @throws \DomainException
     */
    private static function withDirectives(string $code, array $directives): string
    {
        if ($directives === []) {
            return $code;
        }

        if (!\str_starts_with($code, '<?php') || \preg_match('/^<\?php([ \t]*)(\r?\n)?/', $code, $match) !== 1) {
            throw new \DomainException('--SKIPIF-- with a --FILE-- that does not open with <?php, where the directives go');
        }

        $lines = \implode("\n", \array_map(static fn(string $directive): string => '// psalm-tester: ' . $directive, $directives));

        // keep what follows the tag on its own line, never on a comment line
        return '<?php' . "\n" . $lines . "\n" . \substr($code, \strlen($match[0]));
    }

    /**
     * The lines of the `on line %d` expectations, from one exact matching of every expectation row
     * (fixed line or `%d`) to a distinct issue of the original run it matches on its own: same type,
     * the fixed line if it has one, and its message pattern. The markers are written only when every
     * such matching gives the same markers (line, type, text); none, or matchings that place markers
     * differently, are flagged. A `%r` with a lookaround depends on the text around the message, so
     * it cannot be matched row by row and is flagged.
     *
     * Rows that read the same, and issues that read the same, are interchangeable, so a matching is
     * a flow between such classes. Every matching gives the same markers when no count of the rows of
     * one marker (type, text) on one line can drop: a marker's rows are a fixed number, so a count
     * can only rise while another of the same marker drops. The check routes all edges of one
     * (marker, line) through one shared node, so a row may leave there by another row's edge: that
     * over-approximates the matchings, and can flag a fixture whose markers are in fact unique, never
     * accept one whose markers are not.
     *
     * @param list<Expected> $expected
     * @param list<Issue> $issues
     * @return array<int, int> expectation index => line
     * @throws \DomainException
     */
    private static function resolveLines(array $expected, array $issues): array
    {
        if (\array_filter($expected, static fn(array $row): bool => $row['line'] === null) === []) {
            return [];
        }

        $rowClasses = [];

        foreach ($expected as $i => $row) {
            // a raw regex can depend on the rest of the output (lookarounds, conditions on other rows' groups)
            if (self::mayBeRaw($row['message'])) {
                throw new \DomainException('an issue `on line %d` in a fixture whose expectations use %r, which cannot be matched to one issue on its own');
            }

            $rowClasses[$row['type'] . "\0" . $row['message'] . "\0" . (string) $row['line']][] = $i;
        }

        $issueClasses = [];

        foreach ($issues as $i => $issue) {
            $issueClasses[$issue->type . "\0" . $issue->line . "\0" . $issue->message][] = $i;
        }

        $rows = \array_values($rowClasses);
        $classes = \array_values($issueClasses);
        $first = \count($rows) + 2;
        // nodes: 0 source, 1 sink, row classes from 2, issue classes from $first
        $edges = [];
        $groups = [];
        $pairs = [];

        foreach ($rows as $r => $members) {
            $row = $expected[$members[0]];
            $edges[] = [0, 2 + $r, \count($members)];

            foreach ($classes as $c => $alike) {
                $issue = $issues[$alike[0]];

                if ($issue->type === $row['type'] && ($row['line'] === null || $issue->line === $row['line']) && self::matches($row['message'], $issue->message)) {
                    $groups[\count($edges)] = $row['type'] . "\0" . (string) $row['text'] . "\0" . $issue->line;
                    $pairs[\count($edges)] = [$r, $c];
                    $edges[] = [2 + $r, $first + $c, \count($alike)];
                }
            }
        }

        foreach ($classes as $c => $alike) {
            $edges[] = [$first + $c, 1, \count($alike)];
        }

        $nodes = $first + \count($classes);
        [$total, $flow] = self::maxFlow($nodes, $edges);

        if ($total !== \count($expected)) {
            throw new \DomainException('an issue `on line %d` that no issue of the original run matches');
        }

        $counts = [];

        foreach ($groups as $e => $group) {
            $counts[$group] = ($counts[$group] ?? 0) + $flow[$e];
        }

        foreach ($counts as $group => $count) {
            if ($count === 0) {
                continue;
            }

            // the group's edges go through one more node, whose way on is capped at one fewer
            $capped = [];

            foreach ($edges as $e => [$from, $to, $capacity]) {
                $capped[] = ($groups[$e] ?? null) === $group ? [$from, $nodes, $capacity] : [$from, $to, $capacity];
            }

            $through = [];

            foreach ($edges as $e => [, $to, $capacity]) {
                if (($groups[$e] ?? null) === $group) {
                    $through[] = [$nodes + 1, $to, $capacity];
                }
            }

            if (self::maxFlow($nodes + 2, [...$capped, [$nodes, $nodes + 1, $count - 1], ...$through])[0] === \count($expected)) {
                throw new \DomainException('an issue `on line %d` that more than one issue of the original run matches');
            }
        }

        $lines = [];

        foreach ($pairs as $e => [$r, $c]) {
            for ($n = 0; $n < ($flow[$e] ?? 0); ++$n) {
                $index = \array_shift($rows[$r]);

                if ($expected[$index]['line'] === null) {
                    $lines[$index] = $issues[$classes[$c][0]]->line;
                }
            }
        }

        return $lines;
    }

    /**
     * Maximum flow from node 0 to node 1 along shortest augmenting paths.
     *
     * @param list<array{int, int, int}> $edges from, to, capacity
     * @return array{int, list<int>} the flow's value and each edge's flow
     */
    private static function maxFlow(int $nodes, array $edges): array
    {
        $flow = \array_fill(0, \count($edges), 0);
        $total = 0;

        while (true) {
            // node => [edge, 1] reached along the edge, [edge, -1] against it
            /** @var array<int, array{int, int}> $previous */
            $previous = [0 => [0, 0]];
            $queue = [0];

            while ($queue !== [] && !isset($previous[1])) {
                $node = \array_shift($queue);

                foreach ($edges as $e => [$from, $to, $capacity]) {
                    if ($from === $node && !isset($previous[$to]) && $flow[$e] < $capacity) {
                        $previous[$to] = [$e, 1];
                        $queue[] = $to;
                    } elseif ($to === $node && !isset($previous[$from]) && $flow[$e] > 0) {
                        $previous[$from] = [$e, -1];
                        $queue[] = $from;
                    }
                }
            }

            if (!isset($previous[1]) || $nodes < 2) {
                return [$total, $flow];
            }

            $amount = \PHP_INT_MAX;
            $path = [];

            for ($node = 1; $node !== 0;) {
                [$e, $direction] = $previous[$node] ?? throw new \LogicException('a broken augmenting path');
                $path[] = [$e, $direction];
                $amount = \min($amount, $direction === 1 ? $edges[$e][2] - $flow[$e] : $flow[$e]);
                $node = $direction === 1 ? $edges[$e][0] : $edges[$e][1];
            }

            foreach ($path as [$e, $direction]) {
                $flow[$e] += $direction * $amount;
            }

            $total += $amount;
        }
    }

    /**
     * @throws \DomainException for a malformed pattern
     */
    private static function matches(string $pattern, string $message): bool
    {
        try {
            return (new StringMatchesFormatDescription($pattern))->evaluate($message, '', true) === true;
        } catch (PHPUnitException $e) {
            throw new \DomainException('the --EXPECTF-- pattern is malformed: ' . $e->getMessage());
        }
    }

    /**
     * Proves the conversions in a suite migrate just wrote, unconverted: one run of the suite as
     * written is the baseline, then the converted fixtures replace theirs and the suite runs until no
     * more fixtures go. A converted fixture stays if every call it got is witnessed `same` (its tag
     * passed in the original run) and it has no issue and misses no expected one beyond its baseline;
     * any fixture that gets worse than its baseline once others are gone (it used their declarations)
     * goes too. A converted run the suite as a whole leaves unchecked converts nothing: the converted
     * fixtures go and the rest runs again, unconverted. A baseline left unchecked converts nothing.
     *
     * A fixture whose bytes are no longer the ones migrate wrote (or that is gone), converted or not,
     * is neither replaced nor removed: it is left as it is and not counted. When the suite changes
     * during a run, every fixture is checked so; the conversions not yet proved go.
     *
     * @param array<string, Fixture> $converted relative .phpt path => fixture with a conversion
     * @param array<string, Fixture> $written every fixture migrate wrote into this suite
     * @param array<string, list<string>> $skipped
     * @param-out array<string, list<string>> $skipped
     * @return array<string, true> the fixtures not counted: removed again, changed or gone
     */
    private function verifyConversions(string $dir, array $converted, array $written, string $psalm, array &$skipped): array
    {
        if ($converted === []) {
            return [];
        }

        $path = static fn(string $relative): string => $dir . '/fixtures/' . \substr($relative, 0, -5) . '.php';
        $removed = [];
        // the bytes migrate last wrote to each fixture
        $expected = \array_map(static fn(array $fixture): string => $fixture['code'], $written);
        // a fixture that is no longer what migrate wrote is left as it is, and not counted
        $leave = static function (string $relative) use ($path, &$removed, &$skipped, &$expected): bool {
            $current = @\file_get_contents($path($relative));

            if ($current === ($expected[$relative] ?? null)) {
                return false;
            }

            $removed[$relative] = true;
            $skipped[$current === false
                ? 'the fixture is gone after migrate wrote it, so it is not counted'
                : 'the fixture changed after migrate wrote it, so it is left as it is and not counted'][] = $relative;

            return true;
        };
        /** @param array<string, mixed> $fixtures */
        $drop = static function (array $fixtures, string $reason) use ($leave, $path, $dir, &$removed, &$skipped): void {
            foreach (\array_keys($fixtures) as $relative) {
                if ($leave($relative)) {
                    continue;
                }

                self::remove($path($relative), $dir);
                $removed[$relative] = true;
                $skipped[$reason][] = $relative;
            }
        };

        try {
            $baseline = $this->runSuite($dir, $psalm);
            $failure = self::suiteFailure($baseline, false);

            foreach ($baseline->files as $file) {
                $failure ??= $file->verdict() === Verdict::Unchecked ? 'an unconverted fixture is unchecked: ' . ($file->unchecked[0] ?? '') : null;
            }

            if ($failure !== null) {
                $drop($converted, 'converted @psalm-check-type could not be verified: the run of the unconverted suite left it unchecked: ' . $failure);

                return $removed;
            }

            $before = [];

            foreach (\array_keys($written) as $relative) {
                $before[$relative] = self::problems($baseline->files[(string) \realpath($path($relative))] ?? null);
            }

            foreach ($converted as $relative => $fixture) {
                if (@\file_get_contents($path($relative)) !== $expected[$relative]) {
                    throw new \RuntimeException(\sprintf('fixtures/%s.php changed after migrate wrote it', \substr($relative, 0, -5)));
                }

                if (@\file_put_contents($path($relative), (string) $fixture['converted']) !== \strlen((string) $fixture['converted'])) {
                    throw new \RuntimeException('a converted fixture could not be written');
                }

                $expected[$relative] = (string) $fixture['converted'];
            }

            $kept = $written;
            $active = $converted;

            while ($kept !== []) {
                $result = $this->runSuite($dir, $psalm);
                $failure = self::suiteFailure($result, $active !== []);

                if ($failure !== null) {
                    if ($active === []) {
                        // fixtures went since the baseline and the rest cannot be shown to work without them
                        $drop($kept, 'the fixture could not be verified once others went: ' . $failure);

                        break;
                    }

                    $drop($active, 'converted @psalm-check-type could not be verified: the suite run left it unchecked: ' . $failure);
                    $kept = \array_diff_key($kept, $active);
                    $active = [];

                    continue;
                }

                $round = [];

                foreach (\array_keys($kept) as $relative) {
                    $file = $result->files[(string) \realpath($path($relative))] ?? null;
                    $reason = $file === null
                        ? 'the fixture was not part of the verification run'
                        : self::rejection($file, $result->evidence, $active[$relative]['checks'] ?? [], $before[$relative]);

                    if ($reason !== null) {
                        $round[$relative] = $reason;
                    }
                }

                if ($round === []) {
                    break;
                }

                foreach ($round as $relative => $reason) {
                    $drop([$relative => true], $reason);
                    unset($kept[$relative], $active[$relative]);
                }
            }
        } catch (\RuntimeException|\InvalidArgumentException $e) {
            // the suite may have changed anywhere: what is not as migrate wrote it stays, uncounted
            foreach (\array_keys(\array_diff_key($written, $removed)) as $relative) {
                $leave($relative);
            }

            $drop(\array_diff_key($converted, $removed), 'converted @psalm-check-type could not be verified: ' . $e->getMessage());
        }

        return $removed;
    }

    /**
     * @throws \RuntimeException
     * @throws \InvalidArgumentException
     */
    private function runSuite(string $dir, string $psalm): SuiteResult
    {
        $suite = Suite::load($dir);
        $sources = $suite->snapshot();
        $answer = Requirements::evaluate($suite, $sources, $psalm, $this->cwd);
        $skipped = \is_string($answer) ? [] : $answer['skipped'];
        $evidence = \is_string($answer) ? new Evidence($answer) : (new PolyfillProducer($psalm, $this->cwd))->produceAll([$suite], 1, [\array_keys($skipped)])[0];
        // the same check as run: a run is about the bytes it read, so no verdict comes from a changed suite
        $drift = (new Cli($this->cwd, $this->out, $this->out))->drift($suite, $sources);

        if ($drift !== []) {
            throw new \RuntimeException(\implode('; ', $drift) . ' while Psalm analysed the suite');
        }

        return (new Verifier($this->cwd))->verify($suite, $evidence, $sources, [], $skipped);
    }

    /**
     * Why the run proves nothing about any fixture, or null: the evidence failed, or, when the run has
     * conversions to prove, a suite-level problem left it unchecked. A fixture that is unchecked on its
     * own is for rejection(). A run without conversions may lack a positive control.
     */
    private static function suiteFailure(SuiteResult $result, bool $converted): ?string
    {
        if ($result->evidence->failure !== null) {
            return $result->evidence->failure;
        }

        foreach ($converted ? $result->problems : [] as $problem) {
            if ($problem['verdict'] === Verdict::Unchecked) {
                return $problem['message'];
            }
        }

        return null;
    }

    /**
     * Why a fixture of the verification run goes, or null when it stays.
     *
     * @param list<Check> $checks
     * @param array<string, int> $before the problems of its baseline
     */
    private static function rejection(FileResult $file, Evidence $evidence, array $checks, array $before): ?string
    {
        $sites = $file->index->sites;

        if (\count($sites) !== \count($checks) && $checks !== []) {
            return 'converted @psalm-check-type: the suite does not hold the calls migrate wrote';
        }

        foreach ($checks as $i => $check) {
            $witnesses = $evidence->witnesses[$file->file][$sites[$i]['offset']] ?? [];

            if (\array_unique(\array_column($witnesses, 'verdict')) !== ['same']) {
                return match (true) {
                    $witnesses === [] => 'converted @psalm-check-type: the assertType() call was never analysed in the suite',
                    !$check['exact'] => 'non-exact @psalm-check-type: the strict assertType() gives another verdict',
                    default => 'converted @psalm-check-type-exact: assertType() gives another verdict in the suite run',
                };
            }
        }

        if ($file->verdict() === Verdict::Unchecked) {
            return ($checks === [] ? 'the fixture is unchecked once the fixtures left out are gone: ' : 'converted @psalm-check-type: the fixture is unchecked in the suite run: ') . ($file->unchecked[0] ?? '');
        }

        foreach (self::problems($file) as $problem => $count) {
            if ($count > ($before[$problem] ?? 0)) {
                return match (true) {
                    $checks === [] => 'the fixture gets worse once the fixtures left out are gone (it used their declarations)',
                    \str_starts_with($problem, 'missing') => 'converted @psalm-check-type: an issue the original expected is no longer reported',
                    default => 'converted @psalm-check-type: the converted fixture gets an issue the unconverted one does not',
                };
            }
        }

        return null;
    }

    /**
     * @return array<string, int> unexpected errors and markers no issue took, counted
     */
    private static function problems(?FileResult $file): array
    {
        $problems = [];

        foreach ($file === null ? [] : $file->unmatched as $issue) {
            if ($issue->isError) {
                $key = "unexpected\0" . $issue->type . "\0" . $issue->message;
                $problems[$key] = ($problems[$key] ?? 0) + 1;
            }
        }

        foreach ($file === null ? [] : $file->missing as $marker) {
            $key = "missing\0" . $marker['type'] . "\0" . ($marker['text'] ?? '');
            $problems[$key] = ($problems[$key] ?? 0) + 1;
        }

        return $problems;
    }

    private static function remove(string $file, string $dir): void
    {
        @\unlink($file);
        $root = (string) \realpath($dir);
        $directory = (string) \realpath(\dirname($file));

        while (\strlen($directory) > \strlen($root) && @\rmdir($directory)) {
            $directory = \dirname($directory);
        }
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
     * @return array{string, string, bool} the group key (the config named and taint), the config and whether taint analysis is on
     */
    private function config(string $arguments, string $defaultConfig): array
    {
        try {
            $tokens = ArgumentTokenizer::tokenize($arguments);
        } catch (\InvalidArgumentException $e) {
            throw new \DomainException('--ARGS-- does not parse: ' . $e->getMessage());
        }

        $config = $defaultConfig;
        $taint = false;
        $named = false;

        for ($i = 0, $count = \count($tokens); $i < $count; ++$i) {
            $token = $tokens[$i];

            if (\in_array($token, self::IMPLIED_ARGUMENTS, true)) {
                continue;
            }

            // a property of the suite: runTaintAnalysis="true" in its psalm.xml
            if ($token === '--taint-analysis') {
                $taint = true;

                continue;
            }

            if (\preg_match('/^(?:--config=|-c)(.+)$/', $token, $match) === 1 || (\in_array($token, ['--config', '-c'], true) && isset($tokens[$i + 1]))) {
                $path = $match[1] ?? $tokens[++$i];
                $real = \realpath($this->absolute($path));
                $config = $real !== false ? $real : throw new \DomainException(\sprintf('--ARGS-- names a config that does not exist (%s)', $path));
                $named = true;

                continue;
            }

            throw new \DomainException(\sprintf('--ARGS-- %s has no suite equivalent', $token));
        }

        // one group per config and taint, in any order and whatever arguments the runner implies
        return [\implode("\0", \array_filter([$named ? '--config=' . $config : '', $taint ? '--taint-analysis' : ''])), $config, $taint];
    }

    /**
     * The markers of a line are one `// error:` list. It trails its line when the line ends in code;
     * for a line ending in a `//` comment it goes on its own line above, which needs the line to start
     * with code.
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

            $text = '// error: ' . SourceIndex::markerList($directives);

            if ($trails) {
                $lines[$line - 1] .= ' ' . $text;
            } elseif ($starts) {
                $indent = \substr($lines[$line - 1], 0, \strspn($lines[$line - 1], " \t"));
                $lines[$line - 1] = $indent . $text . "\n" . $lines[$line - 1];
                ++$inserted;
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
     * Whether an EXPECTF pattern may hold a raw `%r...%r` regex. PHPUnit pairs the `%r` delimiters
     * before it reads `%%`, so a `%r` after a `%` counts too (`%%r(?<=%)foo%%r` matches `%foo%`).
     */
    private static function mayBeRaw(string $format): bool
    {
        return \str_contains($format, '%r');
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

    private static function configRoot(string $config): ?\DOMElement
    {
        $dom = new \DOMDocument();

        return @$dom->load($config) ? $dom->documentElement : null;
    }

    private static function classMustBeFinalHandler(?\DOMElement $root): ?\DOMElement
    {
        foreach ($root?->childNodes ?? [] as $section) {
            if ($section instanceof \DOMElement && $section->localName === 'issueHandlers') {
                foreach ($section->childNodes as $handler) {
                    if ($handler instanceof \DOMElement && $handler->localName === 'ClassMustBeFinal') {
                        return $handler;
                    }
                }
            }
        }

        return null;
    }

    private function suiteConfig(string $config, string $suiteDir, bool $taint): string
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

        // 0.4 passed `--taint-analysis`; the suite's config says it. Without it the config decides, as in 0.4.
        if ($taint) {
            $root->setAttribute('runTaintAnalysis', 'true');
        }

        // File arguments never reported issues in files outside them, such as a project class Psalm finds
        // in vendor/; and they never reported ClassMustBeFinal, which project mode does for fixture classes.
        $root->setAttribute('hideExternalErrors', 'true');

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
        $handlers = null;

        foreach ($root->childNodes as $child) {
            if ($child instanceof \DOMElement && $child->localName === 'issueHandlers') {
                $handlers = $child;
            }
        }

        if ($handlers === null) {
            $handlers = $element('issueHandlers');
            $handlers->append("\n    ");
            $root->append('    ', $handlers, "\n");
        }

        // a handler the config sets for it stays as the user wrote it
        if (self::classMustBeFinalHandler($root) === null) {
            $handler = $element('ClassMustBeFinal');
            $handler->setAttribute('errorLevel', 'suppress');
            $handlers->append('    ', $handler, "\n    ");
        }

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
