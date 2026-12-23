<?php

declare(strict_types=1);

namespace AliesDev\PsalmTester\Tests\Suite;

use AliesDev\PsalmTester\Suite\SourceIndex;
use PHPUnit\Framework\Attributes\DataProvider;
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

    /**
     * @return iterable<string, array{string, int}>
     */
    public static function callForms(): iterable
    {
        yield 'an aliased import' => ["<?php\nuse function Psalm\\Testing\\assertType as same;\nsame('int', 1);\n", 1];

        yield 'a grouped import' => ["<?php\nnamespace App;\nuse function Psalm\\Testing\\{assertType};\nassertType('int', 1);\n", 1];

        yield 'a namespace import' => ["<?php\nnamespace App;\nuse Psalm\\Testing;\nTesting\\assertType('int', 1);\n", 1];

        yield 'the Psalm\\Testing namespace itself' => ["<?php\nnamespace Psalm\\Testing;\nassertType('int', 1);\n", 1];

        yield 'PHPStan\'s assertType' => ["<?php\nuse function PHPStan\\Testing\\assertType;\nassertType('int', 1);\n", 0];

        yield 'an unimported name in a namespace' => ["<?php\nnamespace App;\nassertType('int', 1);\n", 0];

        yield 'a method of that name' => ["<?php\n\\Psalm\\Testing\\assertType('int', \$o->assertType('x', 1));\n", 1];
    }

    #[DataProvider('callForms')]
    public function testOnlyCallsThatResolveToPsalmTestingAssertTypeAreSites(string $code, int $sites): void
    {
        self::assertCount($sites, SourceIndex::fromContents($code)->sites);
    }

    public function testThePlaceholderIsTheExpectedArgumentByNameOrPosition(): void
    {
        $code = "<?php\n\\Psalm\\Testing\\assertType(value: '?', expected: '?');\n\\Psalm\\Testing\\assertType(value: 1, expected: 'int');\n";

        self::assertSame([\strrpos($code, "'?'"), null], \array_column(SourceIndex::fromContents($code)->sites, 'placeholder'));
    }

    public function testMarkerTextDropsWhatAPhpCommentCannotHold(): void
    {
        self::assertSame('second part, the longest', SourceIndex::markerText("short\nsecond part, the longest ?> end"));
        self::assertSame('first, the longest', SourceIndex::markerText("first, the longest\r\nshort\rx"));
    }

    public function testMarkerTextKeepsUtf8Whole(): void
    {
        // Å is C3 85, and 0x85 is NEL, a line break to a byte-mode \R
        $text = SourceIndex::markerText('Bad Åland value');

        self::assertSame('Bad Åland value', $text);
        self::assertSame(1, \preg_match('//u', $text), 'valid UTF-8');
        self::assertSame([['type' => 'PluginIssue', 'text' => $text]], \array_map(
            static fn(array $marker): array => ['type' => $marker['type'], 'text' => $marker['text']],
            SourceIndex::fromContents("<?php\nfoo(); // error: PluginIssue \"" . $text . "\"\n")->markers,
        ));
    }
}
