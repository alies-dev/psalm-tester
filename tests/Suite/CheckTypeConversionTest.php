<?php

declare(strict_types=1);

namespace AliesDev\PsalmTester\Tests\Suite;

use AliesDev\PsalmTester\Suite\CheckTypeConversion;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class CheckTypeConversionTest extends TestCase
{
    public function testEachCallGoesOnItsOwnLineAfterItsStatementAndTheDocblockLinesGo(): void
    {
        // the shape of psalm-plugin-laravel's ClassificationResponseElementType.phpt
        [$code, $checks, $lines] = CheckTypeConversion::convert(<<<'PHP'
            <?php declare(strict_types=1);

            namespace App\ClassificationResponseElementType;

            use Laravel\Ai\Responses\ClassificationResponse;
            use Laravel\Ai\Responses\Data\Answer;

            function iterateResponse(ClassificationResponse $response): array
            {
                $rows = [];

                foreach ($response as $answer) {
                    /** @psalm-check-type-exact $answer = Answer */
                    $rows[] = $answer->toArray();
                }

                return $rows;
            }

            function collectResponse(ClassificationResponse $response): array
            {
                $answers = $response->collect()->all();
                /** @psalm-check-type-exact $answers = array<string, Answer> */

                return $answers;
            }
            ?>
            PHP);

        self::assertSame(<<<'PHP'
            <?php declare(strict_types=1);

            namespace App\ClassificationResponseElementType;

            use Laravel\Ai\Responses\ClassificationResponse;
            use Laravel\Ai\Responses\Data\Answer;
            use function Psalm\Testing\assertType;

            function iterateResponse(ClassificationResponse $response): array
            {
                $rows = [];

                foreach ($response as $answer) {
                    $rows[] = $answer->toArray();
                    assertType('Answer', $answer);
                }

                return $rows;
            }

            function collectResponse(ClassificationResponse $response): array
            {
                $answers = $response->collect()->all();
                assertType('array<string, Answer>', $answers);

                return $answers;
            }
            ?>
            PHP, $code);
        self::assertSame(['Answer', 'array<string, Answer>'], \array_column($checks, 'type'));
        // the import moves what follows it a line down; the docblock lines are gone
        self::assertSame([6 => 6, 8 => 9, 14 => 14, 15 => 16, 22 => 23, 25 => 26], \array_intersect_key($lines, [6 => 0, 8 => 0, 14 => 0, 15 => 0, 22 => 0, 25 => 0]));
        self::assertArrayNotHasKey(13, $lines);
        self::assertArrayNotHasKey(23, $lines);
    }

    public function testADocblockOfSeveralTagsSharingLinesWithCode(): void
    {
        [$code] = CheckTypeConversion::convert(<<<'PHP'
            <?php
            /** @psalm-check-type-exact $x = 1 */ $x = 1;/** @psalm-check-type-exact $x = 1 */ echo 'x';
            /**
             * @psalm-check-type-exact $x = 1
             * @psalm-check-type $x = int
             */
            $y = 2; // two
            PHP);

        self::assertSame(<<<'PHP'
            <?php
            use function Psalm\Testing\assertType;

            $x = 1; assertType('1', $x); echo 'x';
            assertType('1', $x);
            $y = 2; // two
            assertType('1', $x);
            assertType('int', $x);
            PHP, $code);
    }

    public function testTheImportFollowsTheDeclareWithoutUseStatements(): void
    {
        [$code] = CheckTypeConversion::convert("<?php\n\ndeclare(strict_types=1);\n\$x = 1;\n/** @psalm-check-type-exact \$x = 1 */\n");

        self::assertSame("<?php\n\ndeclare(strict_types=1);\n\nuse function Psalm\\Testing\\assertType;\n\n\$x = 1;\nassertType('1', \$x);\n", $code);
    }

    public function testAnImportThereIsAlreadyIsUsed(): void
    {
        [$code] = CheckTypeConversion::convert("<?php\nnamespace A;\n\nuse function Psalm\\Testing\\assertType as assertType;\n\n\$x = 1;\n/** @psalm-check-type-exact \$x = 1 */\n");

        self::assertSame("<?php\nnamespace A;\n\nuse function Psalm\\Testing\\assertType as assertType;\n\n\$x = 1;\nassertType('1', \$x);\n", $code);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function headersWithoutASafeImportLine(): iterable
    {
        yield 'code after the namespace on its line' => ["<?php namespace N; function f(): void {\n    \$x = 1;\n    /** @psalm-check-type-exact \$x = 1 */\n}\n"];

        yield 'code after a use statement on its line' => ["<?php\nuse Foo; function f(): void {\n    \$x = 1;\n    /** @psalm-check-type-exact \$x = 1 */\n}\n"];

        yield 'code after the declare on its line' => ["<?php\ndeclare(strict_types=1); function f(): void {\n    \$x = 1;\n    /** @psalm-check-type-exact \$x = 1 */\n}\n"];

        yield 'code after the opening tag on its line' => ["<?php \$x = 1;\n/** @psalm-check-type-exact \$x = 1 */\n"];

        yield 'a braced namespace' => ["<?php\nnamespace N {\n    \$x = 1;\n    /** @psalm-check-type-exact \$x = 1 */\n}\n"];

        yield 'two namespaces' => ["<?php\nnamespace A;\n\$x = 1;\n/** @psalm-check-type-exact \$x = 1 */\n\$y = 2;\nnamespace B;\n"];

        yield 'a use statement after code' => ["<?php\n\$x = 1;\n/** @psalm-check-type-exact \$x = 1 */\n\$y = 2;\nuse Acme\\Thing;\n"];

        yield 'the Psalm import below a call' => ["<?php\n\$x = 1;\n/** @psalm-check-type-exact \$x = 1 */\n\$y = 2;\nuse function Psalm\\Testing\\assertType;\n"];

        yield 'an unqualified assertType call, maybe of a helper defined elsewhere' => ["<?php\nnamespace App;\n\nassertType('1', 1);\n\$x = 1;\n/** @psalm-check-type-exact \$x = 1 */\n"];
    }

    #[DataProvider('headersWithoutASafeImportLine')]
    public function testWithoutASafeImportLineTheCallsNameTheFunctionInFull(string $source): void
    {
        [$code] = CheckTypeConversion::convert($source);

        // no import added; the call names the function in full
        self::assertSame(\substr_count($source, 'use '), \substr_count($code, 'use '), $code);
        self::assertStringContainsString("\\Psalm\\Testing\\assertType('1', \$x);", $code);
    }

    public function testACallBeforeALineCommentThatClosesPhp(): void
    {
        [$code] = CheckTypeConversion::convert("<?php\n/** @psalm-check-type-exact \$x = 42 */\n\$x = 42; // done ?>\n<p>html</p>\n");

        self::assertSame("<?php\nuse function Psalm\\Testing\\assertType;\n\n\$x = 42; assertType('42', \$x); // done ?>\n<p>html</p>\n", $code);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function separators(): iterable
    {
        yield 'one space' => [' '];

        yield 'two spaces' => ['  '];
    }

    #[DataProvider('separators')]
    public function testTwoDocblocksOnOneLineKeepTheLineMapExact(string $separator): void
    {
        [$code, , $lines] = CheckTypeConversion::convert("<?php\n\n\$x = 1;\n/** @psalm-check-type-exact \$x = 1 */{$separator}/** @psalm-check-type \$x = int */\n\$y = 2;\n\$z = 3;\n");

        self::assertSame("<?php\nuse function Psalm\\Testing\\assertType;\n\n\$x = 1;\n\$y = 2;\nassertType('1', \$x);\nassertType('int', \$x);\n\$z = 3;\n", $code);
        self::assertSame([1 => 1, 2 => 3, 3 => 4, 5 => 5, 6 => 8, 7 => 9], $lines);
    }

    public function testALocalAssertTypeKeepsTheFullName(): void
    {
        [$code] = CheckTypeConversion::convert("<?php\nnamespace A;\n\nfunction assertType(): void {}\n\$x = 1;\n/** @psalm-check-type-exact \$x = 1 */\n");

        self::assertSame("<?php\nnamespace A;\n\nfunction assertType(): void {}\n\$x = 1;\n\\Psalm\\Testing\\assertType('1', \$x);\n", $code);

        [$code] = CheckTypeConversion::convert("<?php\nuse function Acme\\assertType;\n\$x = 1;\n/** @psalm-check-type-exact \$x = 1 */\n");

        self::assertSame("<?php\nuse function Acme\\assertType;\n\$x = 1;\n\\Psalm\\Testing\\assertType('1', \$x);\n", $code);
    }
}
