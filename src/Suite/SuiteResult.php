<?php

declare(strict_types=1);

namespace AliesDev\PsalmTester\Suite;

/**
 * @internal
 */
final readonly class SuiteResult
{
    /**
     * @param array<string, FileResult> $files fixtures, then support files, by real path
     * @param list<array{verdict: Verdict, message: string, issue?: ReportedIssue}> $problems suite-level: config, run
     *     and errors outside the suite's files (with the issue)
     * @param list<ReportedIssue> $notes infos outside the suite's files
     * @param list<string> $notChecked what a scoped run leaves to the whole suite: it neither passes nor fails
     * @param list<array{issue: ReportedIssue, match: 'marker'|'unexpected'|'outside'|'not_checked'}> $issues every
     *     issue Psalm reported and what became of it
     */
    public function __construct(
        public Suite $suite,
        public Evidence $evidence,
        public array $files,
        public array $problems,
        public array $notes,
        public array $notChecked = [],
        public array $issues = [],
    ) {}

    public function verdict(): Verdict
    {
        $verdict = Verdict::Pass;

        foreach ($this->files as $file) {
            $verdict = $verdict->worse($file->verdict());
        }

        foreach ($this->problems as $problem) {
            $verdict = $verdict->worse($problem['verdict']);
        }

        return $verdict;
    }

    /**
     * Complete evidence: no unchecked file and no unchecked suite problem. Bless needs it.
     */
    public function isComplete(): bool
    {
        foreach ($this->files as $file) {
            if ($file->verdict() === Verdict::Unchecked) {
                return false;
            }
        }

        foreach ($this->problems as $problem) {
            if ($problem['verdict'] === Verdict::Unchecked) {
                return false;
            }
        }

        return true;
    }
}
