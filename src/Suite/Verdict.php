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

    /**
     * Incomplete evidence outranks a mismatch, which outranks a pass.
     */
    public function exitCode(): int
    {
        return match ($this) {
            self::Pass => 0,
            self::Fail => 2,
            self::Unchecked => 255,
        };
    }

    public function worse(self $other): self
    {
        return $other->exitCode() > $this->exitCode() ? $other : $this;
    }
}
