<?php

declare(strict_types=1);

namespace AliesDev\PsalmTester\Tests\Suite;

use AliesDev\PsalmTester\Suite\SourceIndex;
use PHPUnit\Framework\TestCase;

final class SourceIndexTest extends TestCase
{
    public function testMarkersApplyToTheirOwnLineOrTheNextLineOfCode(): void
    {
        $index = SourceIndex::fromContents(<<<'PHP'
            <?php
            foo(); // error: InvalidArgument "int"
            // error: UndefinedFunction
            # error: TooFewArguments

            /** a docblock does not take the marker */
            bar(
                1, // error: ?
            );
            $s = '// error: NotAComment';
            PHP);

        self::assertSame(
            [[2, 'InvalidArgument', 'int'], [7, 'UndefinedFunction', null], [7, 'TooFewArguments', null], [8, '?', null]],
            \array_map(static fn(array $marker): array => [$marker['line'], $marker['type'], $marker['text']], $index->markers),
        );
        self::assertSame([], $index->malformed);
    }

    public function testMalformedDirectivesAreReported(): void
    {
        $index = SourceIndex::fromContents("<?php\nfoo(); // error: Invalid Argument\nbar(); // error:\n// error: Dangling\n");

        self::assertSame([2, 3, 4], \array_column($index->malformed, 'line'));
        self::assertSame([], $index->markers);
    }

    public function testAssertTypeCallSitesAreKeyedByOffsetWithPlaceholders(): void
    {
        $code = "<?php\nuse function Psalm\\Testing\\assertType;\nassertType('int', 1); assertType('?', 2);\n\\Psalm\\Testing\\assertType(\"?\", 3);\n\$o->assertType('x', 4);\nfunction assertType() {}\n";
        $index = SourceIndex::fromContents($code);

        self::assertSame(
            [
                ['offset' => \strpos($code, "assertType('int'"), 'line' => 3, 'placeholder' => null],
                ['offset' => \strpos($code, "assertType('?'"), 'line' => 3, 'placeholder' => \strpos($code, "'?'")],
                ['offset' => \strpos($code, '\Psalm\Testing\assertType("?"'), 'line' => 4, 'placeholder' => \strpos($code, '"?"')],
            ],
            $index->sites,
        );
    }

    public function testMarkerTextDropsWhatAPhpCommentCannotHold(): void
    {
        self::assertSame('second part, the longest', SourceIndex::markerText("short\nsecond part, the longest ?> end"));
    }
}
