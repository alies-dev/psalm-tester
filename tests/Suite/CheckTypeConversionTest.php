<?php

declare(strict_types=1);

namespace AliesDev\PsalmTester\Tests\Suite;

use AliesDev\PsalmTester\Suite\CheckTypeConversion;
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

    public function testALocalAssertTypeKeepsTheFullName(): void
    {
        [$code] = CheckTypeConversion::convert("<?php\nnamespace A;\n\nfunction assertType(): void {}\n\$x = 1;\n/** @psalm-check-type-exact \$x = 1 */\n");

        self::assertSame("<?php\nnamespace A;\n\nfunction assertType(): void {}\n\$x = 1;\n\\Psalm\\Testing\\assertType('1', \$x);\n", $code);

        [$code] = CheckTypeConversion::convert("<?php\nuse function Acme\\assertType;\n\$x = 1;\n/** @psalm-check-type-exact \$x = 1 */\n");

        self::assertSame("<?php\nuse function Acme\\assertType;\n\$x = 1;\n\\Psalm\\Testing\\assertType('1', \$x);\n", $code);
    }
}
