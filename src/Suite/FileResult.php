<?php

declare(strict_types=1);

namespace AliesDev\PsalmTester\Suite;

/**
 * The verdict of one fixture or support file, with the reasons behind it.
 *
 * @internal
 */
final readonly class FileResult
{
    /**
     * @param list<string> $unchecked why the evidence for this file is incomplete
     * @param list<string> $failures mismatches
     * @param list<string> $notes unexpected infos, shown without failing
     * @param list<ReportedIssue> $unmatched issues no marker took
     * @param list<array{line: int, type: string, text: ?string}> $missing markers no issue took
     * @param ?string $skipped why the fixture was not analysed: a `requires` directive that does not hold
     */
    public function __construct(
        public string $file,
        public bool $support,
        public SourceIndex $index,
        public array $unchecked,
        public array $failures,
        public array $notes,
        public array $unmatched,
        public array $missing = [],
        public ?string $skipped = null,
    ) {}

    public function verdict(): Verdict
    {
        return match (true) {
            $this->unchecked !== [] => Verdict::Unchecked,
            $this->failures !== [] => Verdict::Fail,
            $this->skipped !== null => Verdict::Skipped,
            default => Verdict::Pass,
        };
    }
}
