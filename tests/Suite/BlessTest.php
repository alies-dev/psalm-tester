<?php

declare(strict_types=1);

namespace AliesDev\PsalmTester\Tests\Suite;

final class BlessTest extends SuiteTestCase
{
    private const PLACEHOLDERS = <<<'PHP'
        <?php

        namespace Example\Bless;

        use function Psalm\Testing\assertType;

        /** @psalm-immutable */
        final class Box {}

        assertType('?', example_answer());
        assertType('?', [new Box()]);
        $_ = example_forbidden(); // error: ?

        PHP;

    public function testBlessFillsPlaceholdersAndTheRerunPasses(): void
    {
        $fixture = $this->exampleCopy(['fixtures/Bless.php' => self::PLACEHOLDERS]) . '/fixtures/Bless.php';

        [$exitCode, $out, $err] = self::cli(['bless', $fixture]);

        self::assertSame(0, $exitCode, $out . $err);
        self::assertStringContainsString("-assertType('?', example_answer());\n+assertType('42', example_answer());", $out);
        self::assertSame(<<<'PHP'
            <?php

            namespace Example\Bless;

            use function Psalm\Testing\assertType;

            /** @psalm-immutable */
            final class Box {}

            assertType('42', example_answer());
            assertType('list{Box}', [new Box()]);
            $_ = example_forbidden(); // error: ExampleForbiddenCall "example_forbidden() must not be called"

            PHP, \file_get_contents($fixture));
        self::assertStringContainsString('PASS       fixtures/Bless.php', $out);
    }

    public function testBlessRefusesToRunInCi(): void
    {
        $fixture = $this->exampleCopy(['fixtures/Bless.php' => self::PLACEHOLDERS]) . '/fixtures/Bless.php';
        \putenv('CI=1');

        [$exitCode, , $err] = self::cli(['bless', $fixture]);

        self::assertSame(1, $exitCode);
        self::assertStringContainsString('bless never runs in CI', $err);
        self::assertSame(self::PLACEHOLDERS, \file_get_contents($fixture));
    }

    public function testBlessRefusesAnUnwitnessedPlaceholder(): void
    {
        $contents = self::PLACEHOLDERS . "function dead(): void\n{\n    return;\n    assertType('?', 1);\n}\n";
        $fixture = $this->exampleCopy(['fixtures/Bless.php' => $contents]) . '/fixtures/Bless.php';

        [$exitCode, , $err] = self::cli(['bless', $fixture]);

        self::assertSame(1, $exitCode);
        self::assertStringContainsString('Bless.php:16: the placeholder was never analysed', $err);
        self::assertSame($contents, \file_get_contents($fixture));
    }

    public function testBlessRefusesAMarkerPlaceholderWithoutASingleCandidate(): void
    {
        $contents = "<?php\n\n\$_ = example_answer(); // error: ?\n";
        $fixture = $this->exampleCopy(['fixtures/Bless.php' => $contents]) . '/fixtures/Bless.php';

        [$exitCode, , $err] = self::cli(['bless', $fixture]);

        self::assertSame(1, $exitCode);
        self::assertStringContainsString('Bless.php:3: `// error: ?` needs exactly one candidate issue on its line, found 0', $err);
        self::assertSame($contents, \file_get_contents($fixture));
    }
}
