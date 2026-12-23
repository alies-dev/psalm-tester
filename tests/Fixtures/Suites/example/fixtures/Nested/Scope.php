<?php

declare(strict_types=1);

namespace Example\Nested;

use function Psalm\Testing\assertType;

/** @psalm-immutable */
final class Box
{
    /**
     * @template T of object
     * @param T $value
     */
    public function keep(object $value): void
    {
        assertType('T', $value);
        assertType('self', $this);
        assertType('list{Box}', [$this]);
    }
}
