<?php

declare(strict_types=1);

namespace AliesDev\PsalmTester\Suite;

/**
 * Analyses each suite once and returns what the verifier needs. The polyfill plugin is the only
 * producer today; a native `psalm --verify` can replace it behind this seam.
 *
 * @internal
 */
interface Producer
{
    /**
     * @param list<Suite> $suites
     * @param positive-int $jobs suites analysed at a time
     * @param array<int, list<string>> $skipped by the index of a suite: fixtures to leave out of the analysis (real paths)
     * @return list<Evidence> in the order of $suites
     */
    public function produceAll(array $suites, int $jobs, array $skipped = []): array;
}
