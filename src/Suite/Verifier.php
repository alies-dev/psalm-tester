<?php

declare(strict_types=1);

namespace AliesDev\PsalmTester\Suite;

/**
 * Checks a suite's evidence against its inventory: completion per file, a witness per assertType()
 * site, registered plugins, a positive control, and markers matched one to one with issues.
 *
 * @internal
 * @psalm-import-type Marker from SourceIndex
 * @psalm-import-type Site from SourceIndex
 * @psalm-import-type Witness from Evidence
 */
final readonly class Verifier
{
    private const CARRIER = 'PsalmTesterWitness';

    /**
     * @param string $root paths in messages are relative to it
     */
    public function __construct(private string $root) {}

    public function verify(Suite $suite, Evidence $evidence): SuiteResult
    {
        $problems = [];
        $notes = [];
        $failed = $evidence->failure !== null;

        if ($failed) {
            $problems[] = ['verdict' => Verdict::Unchecked, 'message' => $evidence->failure];
        }

        if ($suite->pluginClasses === []) {
            $problems[] = ['verdict' => Verdict::Unchecked, 'message' => 'psalm.xml lists no <pluginClass>, so no plugin is under test.'];
        }

        foreach ($suite->pluginClasses as $class) {
            if (!$failed && !\in_array($class, $evidence->plugins, true)) {
                $problems[] = ['verdict' => Verdict::Unchecked, 'message' => \sprintf('Plugin %s is listed in psalm.xml but Psalm did not register it.', $class)];
            }
        }

        $issuesByFile = [];
        $reportedTypes = [];

        foreach ($evidence->issues ?? [] as $issue) {
            $reportedTypes[$issue->type] = true;

            if ($issue->type === self::CARRIER) {
                $problems[] = ['verdict' => Verdict::Unchecked, 'message' => 'A polyfill witness reached the report, so the issue set is not the one the configuration gives.'];
            } elseif ($suite->contains($issue->file)) {
                $issuesByFile[$issue->file][] = $issue;
            } elseif ($issue->isError) {
                $problems[] = ['verdict' => Verdict::Fail, 'message' => 'Unexpected error outside the suite\'s files: ' . $this->describe($issue)];
            } else {
                $notes[] = 'Info outside the suite\'s files: ' . $this->describe($issue);
            }
        }

        $files = [];
        $positiveControl = false;

        foreach ([...$suite->fixtures, ...$suite->support] as $file) {
            $support = \in_array($file, $suite->support, true);
            $index = SourceIndex::fromFile($file);
            $positiveControl = $positiveControl || (!$support && $index->hasExpectations());
            $files[$file] = $this->verifyFile($file, $support, $index, $evidence, $issuesByFile[$file] ?? [], $reportedTypes);
        }

        if (!$positiveControl) {
            $problems[] = ['verdict' => Verdict::Unchecked, 'message' => 'No positive control: no fixture has an `// error:` marker or an assertType() call, so a rule that stopped running would still pass.'];
        }

        return new SuiteResult($suite, $evidence, $files, $problems, $notes);
    }

    public function relative(string $path): string
    {
        return \str_starts_with($path, $this->root . '/') ? \substr($path, \strlen($this->root) + 1) : $path;
    }

    /**
     * @param list<ReportedIssue> $issues
     * @param array<string, true> $reportedTypes
     */
    private function verifyFile(string $file, bool $support, SourceIndex $index, Evidence $evidence, array $issues, array $reportedTypes): FileResult
    {
        $at = fn(int $line): string => $this->relative($file) . ':' . $line;
        $unchecked = [];
        $failures = [];
        $notes = [];

        if ($evidence->failure !== null) {
            $unchecked[] = 'The suite run proved nothing, see the suite problem.';
        } elseif (!isset($evidence->completed[$file])) {
            $unchecked[] = \sprintf('%s: Psalm did not analyse this file (excluded by ignoreFiles, a crash or a lost worker).', $this->relative($file));
        }

        foreach ($index->malformed as $malformed) {
            $failures[] = \sprintf('%s: malformed marker `%s`: %s.', $at($malformed['line']), \trim($malformed['comment']), $malformed['problem']);
        }

        if ($evidence->failure === null && isset($evidence->completed[$file])) {
            foreach ($index->sites as $site) {
                $this->checkSite($site, $evidence->witnesses[$file][$site['offset']] ?? [], $at, $unchecked, $failures);
            }
        }

        $markers = [];

        foreach ($index->markers as $marker) {
            if ($marker['type'] === SourceIndex::PLACEHOLDER) {
                $failures[] = \sprintf('%s: `// error: ?` is a placeholder: run psalm-tester bless.', $at($marker['line']));
            } else {
                $markers[] = $marker;
            }
        }

        if ($evidence->issues === null) {
            return new FileResult($file, $support, $index, $unchecked, $failures, $notes, []);
        }

        $matched = self::match($markers, $issues);
        $unmatched = [];

        foreach ($markers as $i => $marker) {
            if (!isset($matched['markers'][$i])) {
                $failures[] = \sprintf(
                    '%s: expected %s%s, Psalm reported none here%s.',
                    $at($marker['line']),
                    $marker['type'],
                    $marker['text'] === null ? '' : ' "' . $marker['text'] . '"',
                    !\class_exists('Psalm\Issue\\' . $marker['type']) && !isset($reportedTypes[$marker['type']])
                        ? ' (not a core issue type and never reported in this run)'
                        : '',
                );
            }
        }

        foreach ($issues as $i => $issue) {
            if (isset($matched['issues'][$i])) {
                continue;
            }

            $unmatched[] = $issue;

            if ($issue->isError) {
                $failures[] = 'unexpected ' . $this->describe($issue);
            } else {
                $notes[] = 'unexpected info (does not fail) ' . $this->describe($issue);
            }
        }

        return new FileResult($file, $support, $index, $unchecked, $failures, $notes, $unmatched);
    }

    /**
     * @param Site $site
     * @param list<Witness> $witnesses
     * @param \Closure(int): string $at
     * @param list<string> $unchecked
     * @param list<string> $failures
     * @param-out list<string> $unchecked
     * @param-out list<string> $failures
     */
    private function checkSite(array $site, array $witnesses, \Closure $at, array &$unchecked, array &$failures): void
    {
        if ($witnesses === []) {
            $unchecked[] = \sprintf('%s: assertType() was never analysed (unreachable code or a scope Psalm skipped).', $at($site['line']));

            return;
        }

        $distinct = [];

        foreach ($witnesses as $witness) {
            $distinct[$witness['verdict'] . "\0" . $witness['actual'] . "\0" . ($witness['reason'] ?? '')] = $witness;
        }

        if (\count($distinct) > 1) {
            $failures[] = \sprintf('%s: assertType() was analysed %d times with different results: %s.', $at($site['line']), \count($witnesses), \implode(', ', \array_map(
                static fn(array $witness): string => 'actual ' . $witness['actual'],
                \array_values($distinct),
            )));

            return;
        }

        $witness = $witnesses[0];
        $failure = match ($witness['verdict']) {
            'same' => null,
            'different' => \sprintf('expected %s, actual %s', $witness['expected'], $witness['actual']),
            'placeholder' => \sprintf('placeholder, actual %s: run psalm-tester bless', $witness['actual']),
            default => (string) $witness['reason'],
        };

        if ($failure !== null) {
            $failures[] = \sprintf('%s: assertType(): %s.', $at($site['line']), $failure);
        }
    }

    /**
     * Deterministic maximum matching on each line: markers with text first, then issues in column,
     * type and message order; one distinct issue per marker.
     *
     * @param list<Marker> $markers
     * @param list<ReportedIssue> $issues
     * @return array{markers: array<int, int>, issues: array<int, int>}
     */
    private static function match(array $markers, array $issues): array
    {
        $order = \array_keys($markers);
        \usort($order, static fn(int $a, int $b): int => [$markers[$a]['text'] === null, $a] <=> [$markers[$b]['text'] === null, $b]);
        $candidates = \array_keys($issues);
        \usort($candidates, static fn(int $a, int $b): int => [$issues[$a]->column, $issues[$a]->type, $issues[$a]->message, $a] <=> [$issues[$b]->column, $issues[$b]->type, $issues[$b]->message, $b]);
        $owner = [];

        foreach ($order as $m) {
            $visited = [];
            self::augment($m, $markers, $issues, $candidates, $owner, $visited);
        }

        return ['markers' => \array_flip($owner), 'issues' => $owner];
    }

    /**
     * Kuhn's augmenting path: gives marker $m an issue, moving earlier markers to other issues if needed.
     *
     * @param list<Marker> $markers
     * @param list<ReportedIssue> $issues
     * @param list<int> $candidates
     * @param array<int, int> $owner issue => marker
     * @param array<int, true> $visited
     */
    private static function augment(int $m, array $markers, array $issues, array $candidates, array &$owner, array &$visited): bool
    {
        $marker = $markers[$m];

        foreach ($candidates as $i) {
            $issue = $issues[$i];

            if (isset($visited[$i]) || $issue->line !== $marker['line'] || $issue->type !== $marker['type']
                || ($marker['text'] !== null && !\str_contains($issue->message, $marker['text']))) {
                continue;
            }

            $visited[$i] = true;

            if (!isset($owner[$i]) || self::augment($owner[$i], $markers, $issues, $candidates, $owner, $visited)) {
                $owner[$i] = $m;

                return true;
            }
        }

        return false;
    }

    private function describe(ReportedIssue $issue): string
    {
        return \sprintf('%s:%d %s: %s', $this->relative($issue->file), $issue->line, $issue->type, $issue->message);
    }
}
