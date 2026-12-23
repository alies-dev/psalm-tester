<?php

declare(strict_types=1);

namespace AliesDev\PsalmTester\Suite;

/**
 * @internal
 */
final readonly class ReportedIssue
{
    /**
     * @param string $file real path when it exists, else as Psalm reported it
     */
    public function __construct(
        public string $file,
        public int $line,
        public int $column,
        public string $type,
        public string $message,
        public bool $isError,
    ) {}
}
