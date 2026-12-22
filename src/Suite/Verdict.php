<?php

declare(strict_types=1);

namespace AliesDev\PsalmTester\Suite;

/**
 * @internal
 */
enum Verdict: string
{
    case Pass = 'pass';
    case Fail = 'fail';
    case Unchecked = 'unchecked';
    /** A fixture whose `requires` directives do not hold here: not analysed, does not fail. */
    case Skipped = 'skipped';

    /**
     * Incomplete evidence outranks a mismatch, which outranks a pass or a skip.
     */
    public function exitCode(): int
    {
        return match ($this) {
            self::Pass, self::Skipped => 0,
            self::Fail => 2,
            self::Unchecked => 255,
        };
    }

    public function worse(self $other): self
    {
        return $other->exitCode() > $this->exitCode() ? $other : $this;
    }
}
