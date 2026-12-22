<?php

declare(strict_types=1);

namespace AliesDev\PsalmTester\Suite;

/**
 * What one suite analysis produced. $failure is set when the run proves nothing (Psalm crashed,
 * no receipt, a receipt from another invocation); $issues is null when Psalm's report could not be read.
 *
 * @internal
 * @psalm-type Witness = array{expected: string, actual: string, verdict: string, reason: ?string, bless: ?string, line: int}
 */
final readonly class Evidence
{
    /**
     * @param ?list<ReportedIssue> $issues
     * @param list<string> $plugins entry point classes Psalm registered
     * @param array<string, true> $completed real paths of the files whose analysis completed
     * @param array<string, array<int, list<Witness>>> $witnesses real path => call offset => witnesses
     * @param list<string> $problems mismatches of the run itself: a failed policy, an exit code no issue explains
     */
    public function __construct(
        public ?string $failure,
        public ?array $issues = null,
        public string $psalmVersion = '',
        public array $plugins = [],
        public array $completed = [],
        public array $witnesses = [],
        public array $problems = [],
    ) {}
}
