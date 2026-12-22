<?php

declare(strict_types=1);

namespace AliesDev\PsalmTester\Tests\Suite;

use AliesDev\PsalmTester\Suite\CheckTypeConversion;
use PHPUnit\Framework\TestCase;

final class CheckTypeConversionTest extends TestCase
{
    public function testADocblockRightAfterAStatementWithATagIsBlankedToo(): void
    {
        [$code, $checks] = CheckTypeConversion::convert(<<<'PHP'
            <?php
            /** @psalm-check-type-exact $x = 1 */ $x = 1;/** @psalm-check-type-exact $x = 1 */ echo 'x';

            PHP);

        self::assertStringNotContainsString('@psalm-check-type', $code);
        self::assertSame(2, \substr_count($code, "\\Psalm\\Testing\\assertType('1', \$x);"), $code);
        self::assertCount(2, $checks);
        self::assertSame(\substr_count($code, "\n"), 2, 'No line moves.');
    }
}
