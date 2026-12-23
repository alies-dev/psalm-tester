<?php

declare(strict_types=1);

namespace AliesDev\PsalmTester\Suite;

use AliesDev\PsalmTester\Polyfill\VerifyPlugin;

/**
 * Checks a suite's evidence against its inventory: completion per file, a witness per assertType()
 * site, registered plugins, a positive control, and markers matched one to one with issues.
 *
 * @internal
 * @psalm-import-type Marker from SourceIndex
 * @psalm-import-type Site from SourceIndex
 * @psalm-import-type Witness from Evidence
 * @psalm-import-type Detail from FileResult
 */
final readonly class Verifier
{
    /** The reason of every file of a suite whose run proved nothing; the report prints it once. */
    public const NOTHING_PROVED = 'The suite run proved nothing, see the suite problem.';

    /**
     * Issue kinds whose report depends on code outside the analysed files (unused code, a class
     * nothing extends): a scoped run neither passes nor fails them.
     */
    private const WHOLE_SUITE = '/^(?:(?:Possibly)?Unused(?:Class|Method|Property|Constructor|ReturnValue)|PossiblyUnusedParam|ClassMustBeFinal)$/';

    /**
     * @param string $root paths in messages are relative to it
     * @param string $separator the native directory separator, written as `/` in messages
     */
    public function __construct(
        private string $root,
        private string $separator = \DIRECTORY_SEPARATOR,
    ) {}

    /**
     * @param array<string, string> $sources the bytes of the suite's files taken before the run
     * @param list<string> $drift how the suite changed while Psalm analysed it
     * @param array<string, string> $skipped fixtures left out of the run, with the reason
     */
    public function verify(Suite $suite, Evidence $evidence, array $sources, array $drift, array $skipped = []): SuiteResult
    {
        $problems = [];
        $notes = [];
        $failed = $evidence->failure !== null;

        if ($failed) {
            $problems[] = ['verdict' => Verdict::Unchecked, 'message' => $evidence->failure];
        }

        foreach ($drift as $change) {
            $problems[] = ['verdict' => Verdict::Unchecked, 'message' => $change . ' while Psalm analysed the suite, so the result is not about these files.'];
        }

        foreach ($evidence->problems as $problem) {
            $problems[] = ['verdict' => Verdict::Fail, 'message' => $problem];
        }

        $scoped = $suite->scope !== null;
        $notChecked = [];

        // a policy measures the whole project: a scoped run neither passes nor fails it
        foreach ($evidence->policies as $policy) {
            if ($scoped) {
                $notChecked[] = 'a policy about the whole project: ' . $policy;
            } else {
                $problems[] = ['verdict' => Verdict::Fail, 'message' => $policy];
            }
        }

        foreach (\array_keys($evidence->witnesses) as $file) {
            if (!$failed && !$suite->contains($file)) {
                $problems[] = ['verdict' => Verdict::Fail, 'message' => \sprintf('assertType() was analysed in %s, which is not a fixture or support file of this suite.', $this->relative($file))];
            }
        }

        if ($suite->handlesCarrier) {
            $problems[] = ['verdict' => Verdict::Unchecked, 'message' => \sprintf('psalm.xml has an issue handler for %s, the issue type the polyfill uses for assertType() calls inside loops: remove it.', VerifyPlugin::CARRIER)];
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
        /** @var array<string, int> $wholeSuite issues of kinds a scoped run cannot check, by type */
        $wholeSuite = [];
        /** @var list<ReportedIssue> $elsewhere issues a scoped run found outside its files */
        $elsewhere = [];

        /** @var array<string, true> $reportedFiles every file with an issue, whatever a scoped run makes of it */
        $reportedFiles = [];

        foreach ($evidence->issues ?? [] as $issue) {
            $reportedTypes[$issue->type] = true;
            $reportedFiles[$issue->file] = true;

            if ($issue->type === VerifyPlugin::CARRIER) {
                $problems[] = ['verdict' => Verdict::Unchecked, 'message' => 'A polyfill witness reached the report, so the issue set is not the one the configuration gives.'];
            } elseif ($scoped && \preg_match(self::WHOLE_SUITE, $issue->type) === 1) {
                $wholeSuite[$issue->type] = ($wholeSuite[$issue->type] ?? 0) + 1;
            } elseif ($suite->contains($issue->file)) {
                $issuesByFile[$issue->file][] = $issue;
            } elseif ($scoped) {
                $elsewhere[] = $issue;
            } elseif ($issue->isError) {
                $problems[] = ['verdict' => Verdict::Fail, 'message' => 'Unexpected error outside the suite\'s files: ' . $this->describe($issue), 'issue' => $issue];
            } else {
                $notes[] = $issue;
            }
        }

        $files = [];
        $positiveControl = false;

        foreach ([...$suite->fixtures, ...$suite->support] as $file) {
            $support = \in_array($file, $suite->support, true);
            $index = SourceIndex::fromContents($sources[$file] ?? '');

            if (isset($skipped[$file])) {
                $details = [];
                $failures = $this->sourceFailures($file, $index, true, $details);
                $details[] = ['kind' => 'skipped', 'line' => self::requirementLine($index, $skipped[$file]), 'message' => $skipped[$file]];
                $files[$file] = new FileResult($file, false, $index, [], $failures, [], [], [], $skipped[$file], $details);

                // fail closed: a fixture left out must leave no trace in the run
                if (isset($evidence->completed[$file]) || isset($evidence->witnesses[$file]) || isset($evidence->unconfirmed[$file]) || isset($reportedFiles[$file])) {
                    $problems[] = ['verdict' => Verdict::Fail, 'message' => \sprintf('%s is skipped (%s), yet Psalm analysed it.', $this->relative($file), $skipped[$file])];
                }

                continue;
            }

            $positiveControl = $positiveControl || (!$support && $index->hasExpectations());
            $files[$file] = $this->verifyFile($file, $support, $index, $evidence, $issuesByFile[$file] ?? [], $reportedTypes, $suite->reportsInfo, $scoped);
        }

        // A recorded witness lost at a call no fixture site accounts for (a project file outside the suite's
        // files, a call form the index does not read) would otherwise go unnoticed.
        foreach ($failed ? [] : $evidence->unconfirmed as $file => $offsets) {
            $sites = isset($files[$file]) ? \array_column($files[$file]->index->sites, 'offset', 'offset') : [];

            foreach (\array_keys(\array_diff_key($offsets, $sites)) as $offset) {
                $problems[] = ['verdict' => Verdict::Unchecked, 'message' => \sprintf(
                    'assertType() in %s was analysed in a pass Psalm records (a loop), but no witness from that pass came back%s.',
                    $this->relative($file) . (isset($evidence->witnesses[$file][$offset]) ? ':' . $evidence->witnesses[$file][$offset][0]['line'] : ' at offset ' . $offset),
                    $suite->reportsInfo ? '' : '; psalm.xml sets reportInfo="false", which drops it: remove it',
                )];
            }
        }

        if (!$positiveControl && $scoped) {
            $positiveControl = self::controlOutsideScope($suite, $skipped);
        }

        // with every fixture skipped nothing ran, which the evidence says already; a suite without
        // fixtures has no control
        if (!$positiveControl && ($suite->fixtures === [] || \array_diff($suite->fixtures, \array_keys($skipped)) !== [])) {
            $problems[] = ['verdict' => Verdict::Unchecked, 'message' => 'No positive control: no fixture has an `// error:` marker or an assertType() call, so a rule that stopped running would still pass.'];
        }

        if ($wholeSuite !== []) {
            \ksort($wholeSuite);
            $notChecked[] = \sprintf('%d %s of kinds that need the whole suite (%s)', \array_sum($wholeSuite), \array_sum($wholeSuite) === 1 ? 'issue' : 'issues', \implode(', ', \array_map(
                static fn(string $type, int $count): string => $type . ' ' . $count,
                \array_keys($wholeSuite),
                $wholeSuite,
            )));
        }

        if ($elsewhere !== []) {
            $notChecked[] = \sprintf('%d %s outside the selected fixtures and support/ (first: %s)', \count($elsewhere), \count($elsewhere) === 1 ? 'issue' : 'issues', (string) \preg_replace('/\s*\R\s*/', ' ', $this->describe($elsewhere[0])));
        }

        $classified = [];

        foreach ($evidence->issues ?? [] as $issue) {
            if ($issue->type === VerifyPlugin::CARRIER) {
                continue;
            }

            $classified[] = ['issue' => $issue, 'match' => match (true) {
                $scoped && \preg_match(self::WHOLE_SUITE, $issue->type) === 1 => 'not_checked',
                isset($skipped[$issue->file]) => 'unexpected',
                isset($files[$issue->file]) => \in_array($issue, $files[$issue->file]->unmatched, true) ? 'unexpected' : 'marker',
                $scoped => 'not_checked',
                default => 'outside',
            }];
        }

        return new SuiteResult($suite, $evidence, $files, $problems, $notes, $notChecked, $classified);
    }

    /**
     * Whether a fixture the scoped run left out has an expectation and its requirements hold: the
     * suite's positive control, read from the source alone.
     *
     * @param array<string, string> $skipped the fixtures whose requirements do not hold, those left out included
     */
    private static function controlOutsideScope(Suite $suite, array $skipped): bool
    {
        // the fixtures known before the run: the suite may be gone by now, which the drift reports
        foreach ($suite->scope['others'] ?? [] as $fixture) {
            if (!isset($skipped[$fixture]) && SourceIndex::fromContents((string) @\file_get_contents($fixture))->hasExpectations()) {
                return true;
            }
        }

        return false;
    }

    /**
     * What the source alone shows is wrong: malformed markers, assertType() named in a string,
     * placeholders. A skipped fixture keeps its assertType('?') placeholders to this check too.
     *
     * @param list<Detail> $details
     * @param-out list<Detail> $details
     * @return list<string>
     */
    private function sourceFailures(string $file, SourceIndex $index, bool $skipped, array &$details): array
    {
        $at = fn(int $line): string => $this->relative($file) . ':' . $line;
        $where = $skipped ? ' where the fixture runs' : '';
        $failures = [];

        foreach ($index->malformed as $malformed) {
            self::reason($failures, $details, 'malformed_marker', $malformed['line'], \sprintf('%s: malformed marker `%s`: %s.', $at($malformed['line']), \trim($malformed['comment']), $malformed['problem']), ['comment' => \trim($malformed['comment']), 'problem' => $malformed['problem']]);
        }

        foreach ($index->strings as $line) {
            self::reason($failures, $details, 'assert_type_in_string', $line, \sprintf('%s: Psalm\\Testing\\assertType named in a string checks nothing (Psalm may not analyse such a call): call it by name.', $at($line)));
        }

        foreach ($index->markers as $marker) {
            if ($marker['type'] === SourceIndex::PLACEHOLDER) {
                self::reason($failures, $details, 'placeholder_marker', $marker['line'], \sprintf('%s: `// error: ?` is a placeholder: run psalm-tester bless%s.', $at($marker['line']), $where));
            }
        }

        foreach ($skipped ? $index->sites : [] as $site) {
            if ($site['placeholder'] !== null) {
                self::reason($failures, $details, 'placeholder_assert_type', $site['line'], \sprintf("%s: assertType('?') is a placeholder: run psalm-tester bless%s.", $at($site['line']), $where));
            }
        }

        return $failures;
    }

    /**
     * The line of the directive a skip reason ("requires <what>, ...") is about, or null.
     */
    private static function requirementLine(SourceIndex $index, string $reason): ?int
    {
        foreach ($index->requirements as $requirement) {
            $what = match ($requirement['kind']) {
                'package', 'php' => $requirement['name'],
                'extension' => 'ext-' . $requirement['name'],
                default => $requirement['kind'] . ' ' . $requirement['name'],
            };

            if (\preg_match('/^requires ' . \preg_quote($what, '/') . '[ ,]/', $reason) === 1) {
                return $requirement['line'];
            }
        }

        return null;
    }

    public function relative(string $path): string
    {
        $root = \str_replace($this->separator, '/', $this->root);
        $path = \str_replace($this->separator, '/', $path);

        return \str_starts_with($path, $root . '/') ? \substr($path, \strlen($root) + 1) : $path;
    }

    /**
     * @param list<ReportedIssue> $issues
     * @param array<string, true> $reportedTypes
     */
    private function verifyFile(string $file, bool $support, SourceIndex $index, Evidence $evidence, array $issues, array $reportedTypes, bool $reportsInfo, bool $scoped): FileResult
    {
        $at = fn(int $line): string => $this->relative($file) . ':' . $line;
        $unchecked = [];
        $notes = [];
        $details = [];

        if ($evidence->failure !== null) {
            self::reason($unchecked, $details, 'nothing_proved', null, self::NOTHING_PROVED);
        } elseif (!isset($evidence->completed[$file])) {
            $parseErrors = \array_filter($issues, static fn(ReportedIssue $issue): bool => $issue->type === 'ParseError');
            $parseErrors !== []
                ? self::reason($unchecked, $details, 'not_parsed', null, \sprintf('%s: Psalm could not parse this file, so it analysed none of it.', $this->relative($file)))
                : self::reason($unchecked, $details, 'not_analysed', null, \sprintf('%s: Psalm did not analyse this file as a project file (excluded by ignoreFiles, outside projectFiles, a crash or a lost worker).', $this->relative($file)));
        }

        $failures = $this->sourceFailures($file, $index, false, $details);

        foreach ($support ? $index->requirements : [] as $requirement) {
            self::reason($failures, $details, 'requires_in_support', $requirement['line'], \sprintf('%s: a `requires` directive works in fixtures only; a support file is always analysed.', $at($requirement['line'])));
        }

        if ($evidence->failure === null && isset($evidence->completed[$file])) {
            foreach ($index->sites as $site) {
                if (isset($evidence->unconfirmed[$file][$site['offset']])) {
                    self::reason($unchecked, $details, 'assert_type_unconfirmed', $site['line'], \sprintf(
                        '%s: assertType() was analysed in a pass Psalm records (a loop), but no witness from that pass came back%s.',
                        $at($site['line']),
                        $reportsInfo ? '' : '; psalm.xml sets reportInfo="false", which drops it: remove it',
                    ));

                    continue;
                }

                $this->checkSite($site, $evidence->witnesses[$file][$site['offset']] ?? [], $at, $reportsInfo, $unchecked, $failures, $details);
            }
        }

        $sites = \array_column($index->sites, 'offset', 'offset');

        foreach ($evidence->failure === null ? $evidence->witnesses[$file] ?? [] : [] as $offset => $witnesses) {
            if (!isset($sites[$offset])) {
                self::reason($failures, $details, 'assert_type_unreadable_call', $witnesses[0]['line'], \sprintf(
                    '%s: assertType() was analysed in a call psalm-tester cannot read from the source (a string or first-class callable, or a name it cannot resolve), so it checks nothing: call it by name, assertType() or \\Psalm\\Testing\\assertType().',
                    $at($witnesses[0]['line']),
                ));
            }
        }

        $markers = [];

        foreach ($index->markers as $marker) {
            if ($marker['type'] === SourceIndex::PLACEHOLDER) {
                // a failure of the source, above
                continue;
            }

            if ($scoped && \preg_match(self::WHOLE_SUITE, $marker['type']) === 1) {
                self::reason($unchecked, $details, 'whole_suite_marker', $marker['line'], \sprintf('%s: expected %s, a kind of issue that needs the whole suite: run it with --whole-suite.', $at($marker['line']), $marker['type']), ['type' => $marker['type'], 'text' => $marker['text']]);
            } else {
                $markers[] = $marker;
            }
        }

        if ($evidence->issues === null) {
            return new FileResult($file, $support, $index, $unchecked, $failures, $notes, [], [], null, $details);
        }

        $matched = self::match($markers, $issues);
        $unmatched = [];
        $missing = [];

        foreach ($markers as $i => $marker) {
            if (!isset($matched['markers'][$i])) {
                $missing[] = ['line' => $marker['line'], 'type' => $marker['type'], 'text' => $marker['text']];
                self::reason($failures, $details, 'missing_issue', $marker['line'], \sprintf(
                    '%s: expected %s%s, Psalm reported none here%s.',
                    $at($marker['line']),
                    $marker['type'],
                    $marker['text'] === null ? '' : ' "' . $marker['text'] . '"',
                    !\class_exists('Psalm\Issue\\' . $marker['type']) && !isset($reportedTypes[$marker['type']])
                        ? ' (not a core issue type and never reported in this run)'
                        : '',
                ), ['type' => $marker['type'], 'text' => $marker['text']]);
            }
        }

        foreach ($issues as $i => $issue) {
            if (isset($matched['issues'][$i])) {
                continue;
            }

            $unmatched[] = $issue;
            $extra = ['column' => $issue->column, 'type' => $issue->type, 'issue_message' => $issue->message];

            if ($issue->isError) {
                self::reason($failures, $details, 'unexpected_issue', $issue->line, \sprintf('%s:%d: unexpected %s: %s', $this->relative($issue->file), $issue->line, $issue->type, $issue->message), $extra);
            } else {
                self::reason($notes, $details, 'unexpected_info', $issue->line, \sprintf('%s:%d: unexpected info (does not fail) %s: %s', $this->relative($issue->file), $issue->line, $issue->type, $issue->message), $extra);
            }
        }

        return new FileResult($file, $support, $index, $unchecked, $failures, $notes, $unmatched, $missing, null, $details);
    }

    /**
     * Adds a reason to its list ($unchecked, $failures or $notes) and, structured, to $details.
     *
     * @param list<string> $list
     * @param list<Detail> $details
     * @param array<string, mixed> $extra
     * @param-out list<string> $list
     * @param-out list<Detail> $details
     */
    private static function reason(array &$list, array &$details, string $kind, ?int $line, string $message, array $extra = []): void
    {
        $list[] = $message;
        $details[] = ['kind' => $kind, 'line' => $line, 'message' => $message] + $extra;
    }

    /**
     * @param Site $site
     * @param list<Witness> $witnesses
     * @param \Closure(int): string $at
     * @param list<string> $unchecked
     * @param list<string> $failures
     * @param list<Detail> $details
     * @param-out list<string> $unchecked
     * @param-out list<string> $failures
     * @param-out list<Detail> $details
     */
    private function checkSite(array $site, array $witnesses, \Closure $at, bool $reportsInfo, array &$unchecked, array &$failures, array &$details): void
    {
        if ($witnesses === []) {
            self::reason($unchecked, $details, 'assert_type_not_analysed', $site['line'], $reportsInfo
                ? \sprintf('%s: assertType() was never analysed (unreachable code or a scope Psalm skipped).', $at($site['line']))
                : \sprintf('%s: assertType() left no witness; psalm.xml sets reportInfo="false", which drops the witnesses of calls inside loops and other passes Psalm records: remove it.', $at($site['line'])));

            return;
        }

        $distinct = [];

        foreach ($witnesses as $witness) {
            $distinct[$witness['verdict'] . "\0" . $witness['actual'] . "\0" . ($witness['reason'] ?? '')] = $witness;
        }

        if (\count($distinct) > 1) {
            self::reason($failures, $details, 'assert_type_conflict', $site['line'], \sprintf('%s: assertType() was analysed %d times with different results: %s.', $at($site['line']), \count($witnesses), \implode(', ', \array_map(
                static fn(array $witness): string => 'actual ' . $witness['actual'],
                \array_values($distinct),
            ))), ['actual' => \array_values(\array_map(static fn(array $witness): string => $witness['actual'], $distinct))]);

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
            self::reason($failures, $details, 'assert_type', $site['line'], \sprintf('%s: assertType(): %s.', $at($site['line']), $failure), [
                'verdict' => $witness['verdict'],
                'expected' => $witness['expected'],
                'actual' => $witness['actual'],
            ]);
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

    public function describe(ReportedIssue $issue): string
    {
        return \sprintf('%s:%d: %s: %s', $this->relative($issue->file), $issue->line, $issue->type, $issue->message);
    }
}
