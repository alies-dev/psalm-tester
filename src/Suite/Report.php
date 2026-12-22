<?php

declare(strict_types=1);

namespace AliesDev\PsalmTester\Suite;

/**
 * Renders suite results as text or JSON. Narrowing to some fixtures changes only which fixture
 * lines are printed; suite problems, support files and the exit code always cover the whole suite.
 *
 * @internal
 */
final readonly class Report
{
    /**
     * @param list<array{result: SuiteResult, display: ?list<string>}> $runs display: real paths of
     *     fixtures or directories to print, null for all
     */
    public function __construct(
        private Verifier $verifier,
        private array $runs,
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

    public function text(): string
    {
        $out = '';
        $counts = ['pass' => 0, 'fail' => 0, 'unchecked' => 0];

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

            foreach ($result->files as $file) {
                $verdict = $file->verdict();

                if (!$file->support) {
                    ++$counts[$verdict->value];
                }

                if ($file->support ? $verdict === Verdict::Pass && $file->notes === [] : !self::displayed($file->file, $run['display'])) {
                    if (!$file->support && $verdict !== Verdict::Pass) {
                        ++$hidden[$verdict->value];
                    }

                    continue;
                }

                $out .= \sprintf("  %-9s  %s\n", \strtoupper($verdict->value), \substr($file->file, \strlen($suite->directory) + 1));

                foreach ([...$file->unchecked, ...$file->failures, ...$file->notes] as $reason) {
                    $out .= '             ' . $reason . "\n";
                }
            }

            foreach ($result->problems as $problem) {
                $out .= \sprintf("  %-9s  suite: %s\n", \strtoupper($problem['verdict']->value), \str_replace("\n", "\n             ", $problem['message']));
            }

            foreach ($result->notes as $note) {
                $out .= '  note       ' . $note . "\n";
            }

            if ($hidden['fail'] + $hidden['unchecked'] > 0) {
                $out .= \sprintf("  Not displayed: %d failed and %d unchecked fixtures.\n", $hidden['fail'], $hidden['unchecked']);
            }
        }

        return $out . \sprintf("Fixtures: %d passed, %d failed, %d unchecked. Exit code %d.\n", $counts['pass'], $counts['fail'], $counts['unchecked'], $this->exitCode());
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
                    'reasons' => [...$file->unchecked, ...$file->failures],
                    'notes' => $file->notes,
                ];
            }

            $suites[] = [
                'suite' => $this->verifier->relative($result->suite->directory),
                'psalm' => $result->evidence->psalmVersion,
                'verdict' => $result->verdict()->value,
                'exit' => $result->verdict()->exitCode(),
                'problems' => \array_map(static fn(array $problem): array => ['verdict' => $problem['verdict']->value, 'message' => $problem['message']], $result->problems),
                'notes' => $result->notes,
                'files' => $files,
            ];
        }

        return \json_encode(['exit' => $this->exitCode(), 'suites' => $suites], \JSON_PRETTY_PRINT | \JSON_UNESCAPED_SLASHES | \JSON_THROW_ON_ERROR | \JSON_INVALID_UTF8_SUBSTITUTE) . "\n";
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
