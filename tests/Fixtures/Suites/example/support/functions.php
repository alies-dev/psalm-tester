<?php

declare(strict_types=1);

/** @psalm-pure */
function example_answer(): int
{
    return 42;
}

/** @psalm-pure */
function example_forbidden(): int
{
    return 0;
}

/** @psalm-pure */
function example_zero(): int
{
    return 0;
}

/**
 * @psalm-pure
 * @psalm-taint-source input
 */
function example_input(): string
{
    return '';
}

/** @psalm-pure */
function example_forbidden_lines(): int
{
    return 0;
}
