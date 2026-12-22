<?php

declare(strict_types=1);

namespace AliesDev\PsalmTester\Suite;

/**
 * Analyses a whole suite once and returns what the verifier needs. The polyfill plugin is the only
 * producer today; a native `psalm --verify` can replace it behind this seam.
 *
 * @internal
 */
interface Producer
{
    public function produce(Suite $suite): Evidence;
}
