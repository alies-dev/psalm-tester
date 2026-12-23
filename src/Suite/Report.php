<?php

declare(strict_types=1);

namespace AliesDev\PsalmTester\Suite;

/**
 * Renders suite results as text or JSON. With --whole-suite, narrowing to some fixtures changes only
 * which fixture lines are printed; suite problems, support files and the exit code cover the whole
 * suite. A scoped run covers its fixtures and support/, and lists what it leaves to the whole suite.
 * The text sums up issues outside the suite's files per issue type and place, so it fits a screen,
 * and infos that do not affect the verdict in one line per suite unless verbose; the JSON lists every
 * issue.
 *
 * @internal
 */
final readonly class Report
{
    /** The shape of the JSON report (README, "JSON report"); a change that breaks a reader raises it. */
    public const JSON_VERSION = 1;

    /** The (issue type, place) groups of issues outside the suite's files printed per suite and kind. */
    private const GROUPS = 10;

    /**
     * @param list<array{result: SuiteResult, display: ?list<string>}> $runs display: real paths of
     *     fixtures or directories to print, null for all
     * @param ?string $jsonCommand the command that prints this report as JSON, when there is one
     */
    public function __construct(
        private Verifier $verifier,
        private array $runs,
        private ?string $jsonCommand = null,
    ) {}

    /**
     * @return list<SuiteResult>
     */
    public function results(): array
    {
        return \array_column($this->runs, 'result');
    }

    public function exitCode(): int
    {
        $verdict = Verdict::Pass;

        foreach ($this->runs as $run) {
            $verdict = $verdict->worse($run['result']->verdict());
        }

        return $verdict->exitCode();
    }

    public function text(bool $verbose = false): string
    {
        $out = '';
        $counts = ['pass' => 0, 'fail' => 0, 'unchecked' => 0, 'skipped' => 0];
        $scoped = false;

        foreach ($this->runs as $run) {
            $result = $run['result'];
            $suite = $result->suite;
            $hidden = ['fail' => 0, 'unchecked' => 0];
            $out .= \sprintf(
                "Suite %s (%s, %d fixtures, %d support files)\n",
                $this->verifier->relative($suite->directory),
                $result->evidence->psalmVersion === '' ? 'Psalm version unknown' : 'Psalm ' . $result->evidence->psalmVersion,
                \count($suite->fixtures),
                \count($suite->support),
            );

            if ($suite->scope !== null) {
                $scoped = true;
                $out .= \sprintf(
                    "  Scoped run: %d of the suite's %d fixtures selected, %d analysed with support/; what needs the whole suite is not checked. Run the whole suite before pushing.\n",
                    \count($suite->fixtures),
                    $suite->scope['total'],
                    self::analysed($result),
                );
            }

            $unproved = 0;
            /** @var array<string, int> $infos infos that do not affect the verdict, by type, when not listed */
            $infos = [];

            foreach ($verbose ? [] : $result->notes as $note) {
                $infos[$note->type] = ($infos[$note->type] ?? 0) + 1;
            }

            foreach ($result->files as $file) {
                $verdict = $file->verdict();

                if (!$file->support) {
                    ++$counts[$verdict->value];
                }

                // a run that proved nothing says so once, below, not under every file
                if ($file->unchecked === [Verifier::NOTHING_PROVED] && $file->failures === [] && $file->notes === []) {
                    ++$unproved;

                    continue;
                }

                $notes = $verbose ? $file->notes : [];

                if ($file->support || self::displayed($file->file, $run['display'])) {
                    foreach ($verbose ? [] : $file->details as $detail) {
                        /** @var mixed $type */
                        $type = $detail['kind'] === 'unexpected_info' ? $detail['type'] ?? null : null;

                        if (\is_string($type)) {
                            $infos[$type] = ($infos[$type] ?? 0) + 1;
                        }
                    }
                }

                if ($file->support ? $verdict === Verdict::Pass && $notes === [] : !self::displayed($file->file, $run['display'])) {
                    if (!$file->support && ($verdict === Verdict::Fail || $verdict === Verdict::Unchecked)) {
                        ++$hidden[$verdict->value];
                    }

                    continue;
                }

                $out .= \sprintf("  %-9s  %s\n", \strtoupper($verdict->value), \substr($file->file, \strlen($suite->directory) + 1));

                foreach ([...\array_diff($file->unchecked, [Verifier::NOTHING_PROVED]), ...$file->failures, ...($file->skipped === null ? [] : [$file->skipped]), ...$notes] as $reason) {
                    $out .= '             ' . $reason . "\n";
                }
            }

            if ($unproved > 0) {
                $out .= \sprintf("  UNCHECKED  %d %s: the suite run proved nothing (see the suite problem).\n", $unproved, $unproved === 1 ? 'file' : 'files');
            }

            $outside = [];

            foreach ($result->problems as $problem) {
                if (isset($problem['issue'])) {
                    $outside[] = $problem['issue'];

                    continue;
                }

                $out .= \sprintf("  %-9s  suite: %s\n", \strtoupper($problem['verdict']->value), \str_replace("\n", "\n             ", $problem['message']));
            }

            foreach ($result->notChecked as $message) {
                $out .= '  NOT CHECKED  ' . $message . "\n";
            }

            $out .= $this->outside($outside, '  FAIL       suite: ', 'error');
            foreach ($verbose ? $result->notes : [] as $note) {
                $out .= "  note       Info outside the suite's files: " . (string) \preg_replace('/[ \t]*(?:\r\n|\r|\n)[ \t]*/', ' ', $this->verifier->describe($note)) . "\n";
            }

            if ($infos !== []) {
                // the most frequent first, then by name (arsort keeps the order of equal counts)
                \ksort($infos);
                \arsort($infos);
                $types = [];

                foreach ($infos as $type => $count) {
                    $types[] = $type . ' ' . $count;
                }

                $out .= \sprintf(
                    "  note       %d %s that do not affect the verdict (%s); --verbose lists them.\n",
                    \array_sum($infos),
                    \array_sum($infos) === 1 ? 'info' : 'infos',
                    \implode(', ', $types),
                );
            }

            if (\count($outside) > 1) {
                $out .= $this->jsonCommand === null
                    ? "             Every issue with its message: run psalm-tester run with the same suites and --format=json\n"
                    : '             Every issue with its message: ' . $this->jsonCommand . "\n";
            }

            if ($hidden['fail'] + $hidden['unchecked'] > 0) {
                $out .= \sprintf("  Not displayed: %d failed and %d unchecked fixtures.\n", $hidden['fail'], $hidden['unchecked']);
            }
        }

        return $out . \sprintf(
            "Fixtures: %d passed, %d failed, %d unchecked%s%s. Exit code %d.\n",
            $counts['pass'],
            $counts['fail'],
            $counts['unchecked'],
            $counts['skipped'] === 0 ? '' : \sprintf(', %d skipped', $counts['skipped']),
            $scoped ? '; scoped run, the whole suite is not checked' : '',
            $this->exitCode(),
        );
    }

    public function json(): string
    {
        $suites = [];

        foreach ($this->runs as $run) {
            $result = $run['result'];
            $files = [];

            foreach ($result->files as $file) {
                $files[] = [
                    'file' => $this->verifier->relative($file->file),
                    'kind' => $file->support ? 'support' : 'fixture',
                    'verdict' => $file->verdict()->value,
                    'displayed' => $file->support || self::displayed($file->file, $run['display']),
                    'reasons' => [...$file->unchecked, ...$file->failures, ...($file->skipped === null ? [] : [$file->skipped])],
                    'notes' => $file->notes,
                    'details' => \array_map(fn(array $detail): array => ['file' => $this->verifier->relative($file->file)] + $detail, $file->details),
                ];
            }

            $suites[] = [
                'suite' => $this->verifier->relative($result->suite->directory),
                'psalm' => $result->evidence->psalmVersion,
                'verdict' => $result->verdict()->value,
                'exit' => $result->verdict()->exitCode(),
                'scope' => $result->suite->scope === null ? null : ['fixtures' => \count($result->suite->fixtures), 'analysed' => self::analysed($result), 'total' => $result->suite->scope['total']],
                'problems' => \array_map(static fn(array $problem): array => ['verdict' => $problem['verdict']->value, 'message' => $problem['message']], $result->problems),
                'not_checked' => $result->notChecked,
                'issues' => \array_map(fn(array $entry): array => [
                    'file' => $this->verifier->relative($entry['issue']->file),
                    'line' => $entry['issue']->line,
                    'column' => $entry['issue']->column,
                    'severity' => $entry['issue']->isError ? 'error' : 'info',
                    'type' => $entry['issue']->type,
                    'message' => $entry['issue']->message,
                    'match' => $entry['match'],
                ], $result->issues),
                'notes' => \array_map(fn(ReportedIssue $issue): string => 'Info outside the suite\'s files: ' . $this->verifier->describe($issue), $result->notes),
                'files' => $files,
            ];
        }

        return \json_encode(['version' => self::JSON_VERSION, 'exit' => $this->exitCode(), 'suites' => $suites], \JSON_PRETTY_PRINT | \JSON_UNESCAPED_SLASHES | \JSON_THROW_ON_ERROR | \JSON_INVALID_UTF8_SUBSTITUTE) . "\n";
    }

    /**
     * One line per (issue type, place) group, the largest first; a group of one is the issue itself.
     *
     * @param list<ReportedIssue> $issues
     */
    private function outside(array $issues, string $prefix, string $kind): string
    {
        $groups = [];

        foreach ($issues as $issue) {
            $groups[$issue->type . "\0" . self::place($this->verifier->relative($issue->file))][] = $issue;
        }

        \uasort($groups, static fn(array $a, array $b): int => \count($b) <=> \count($a));
        $out = '';
        $shown = 0;

        foreach ($groups as $group) {
            if (++$shown > self::GROUPS) {
                $rest = \array_slice($groups, self::GROUPS);
                $out .= \sprintf("%s%d more %ss outside the suite's files in %d more (issue type, place) groups.\n", $prefix, \array_sum(\array_map('count', $rest)), $kind, \count($rest));

                break;
            }

            $type = $group[0]->type;
            $place = self::place($this->verifier->relative($group[0]->file));
            $out .= \count($group) === 1
                ? \sprintf("%s%s outside the suite's files: %s\n", $prefix, \ucfirst($kind), (string) \preg_replace('/[ \t]*(?:\r\n|\r|\n)[ \t]*/', ' ', $this->verifier->describe($group[0])))
                : \sprintf("%s%d %ss %s outside the suite's files, in %s (first: %s:%d)\n", $prefix, \count($group), $kind, $type, $place, $this->verifier->relative($group[0]->file), $group[0]->line);
        }

        return $out;
    }

    /**
     * The Composer package (vendor/<vendor>/<package>) or top-level directory of a path relative to
     * the working directory (with `/` separators, as Verifier::relative() gives it); for a path
     * outside it, its directory.
     */
    public static function place(string $path): string
    {
        if (\str_starts_with($path, '/') || \preg_match('~^[A-Za-z]:/~', $path) === 1) {
            return \dirname($path);
        }

        $parts = \explode('/', $path);

        return match (true) {
            \count($parts) === 1 => $path,
            $parts[0] === 'vendor' && \count($parts) > 3 => \implode('/', \array_slice($parts, 0, 3)),
            default => $parts[0],
        };
    }

    /**
     * The selected fixtures whose analysis completed.
     */
    private static function analysed(SuiteResult $result): int
    {
        return \count(\array_intersect_key($result->evidence->completed, \array_flip($result->suite->fixtures)));
    }

    /**
     * @param ?list<string> $display
     */
    private static function displayed(string $file, ?array $display): bool
    {
        if ($display === null) {
            return true;
        }

        foreach ($display as $path) {
            if ($file === $path || \str_starts_with($file, $path . '/')) {
                return true;
            }
        }

        return false;
    }
}
