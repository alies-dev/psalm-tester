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
     * @param array<string, array<int, true>> $unconfirmed calls analysed in a pass Psalm records whose witness from that pass never came back
     * @param list<string> $problems mismatches of the run itself: an exit code no issue explains
     * @param list<string> $policies failed policies about the whole project, such as minTypeCoverage
     */
    public function __construct(
        public ?string $failure,
        public ?array $issues = null,
        public string $psalmVersion = '',
        public array $plugins = [],
        public array $completed = [],
        public array $witnesses = [],
        public array $problems = [],
        public array $unconfirmed = [],
        public array $policies = [],
    ) {}
}
