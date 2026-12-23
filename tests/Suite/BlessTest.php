<?php

declare(strict_types=1);

namespace AliesDev\PsalmTester\Tests\Suite;

use AliesDev\PsalmTester\Suite\Bless;
use PHPUnit\Framework\Attributes\DataProvider;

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
        assertType(value: example_answer(), expected: '?');
        assertType('?', example_answer(),);
        assertType(
            value: example_answer(),
            expected: '?',
        );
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
            assertType(value: example_answer(), expected: '42');
            assertType('42', example_answer(),);
            assertType(
                value: example_answer(),
                expected: '42',
            );
            $_ = example_forbidden(); // error: ExampleForbiddenCall "example_forbidden() must not be called"

            PHP, \file_get_contents($fixture));
        self::assertStringContainsString('PASS       fixtures/Bless.php', $out);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function ciProviders(): iterable
    {
        foreach (Bless::CI_PROVIDERS as $variable) {
            yield $variable => [$variable];
        }
    }

    #[DataProvider('ciProviders')]
    public function testBlessRefusesUnderACiProviderEvenWithLocal(string $variable): void
    {
        $fixture = $this->exampleCopy(['fixtures/Bless.php' => self::PLACEHOLDERS]) . '/fixtures/Bless.php';
        \putenv($variable . '=true');

        [$exitCode, , $err] = self::cli(['bless', '--local', $fixture]);

        self::assertSame(1, $exitCode);
        self::assertStringContainsString(\sprintf('bless never runs in CI (%s is set)', $variable), $err);
        self::assertSame(self::PLACEHOLDERS, \file_get_contents($fixture));
    }

    public function testAnEmptyProviderVariableIsSetToo(): void
    {
        $fixture = $this->exampleCopy(['fixtures/Bless.php' => self::PLACEHOLDERS]) . '/fixtures/Bless.php';
        \putenv('CI=true');
        \putenv('GITHUB_ACTIONS=');

        [$exitCode, , $err] = self::cli(['bless', '--local', $fixture]);

        self::assertSame(1, $exitCode);
        self::assertStringContainsString('bless never runs in CI (GITHUB_ACTIONS is set)', $err);
        self::assertSame(self::PLACEHOLDERS, \file_get_contents($fixture));
    }

    public function testAnEmptyBareCiRefusesWithoutLocal(): void
    {
        $fixture = $this->exampleCopy(['fixtures/Bless.php' => self::PLACEHOLDERS]) . '/fixtures/Bless.php';
        \putenv('CI=');

        [$exitCode, , $err] = self::cli(['bless', $fixture]);

        self::assertSame(1, $exitCode);
        self::assertStringContainsString('Pass --local if this run is one.', $err);
        self::assertSame(self::PLACEHOLDERS, \file_get_contents($fixture));
    }

    public function testBlessRefusesABareCiWithoutLocal(): void
    {
        $fixture = $this->exampleCopy(['fixtures/Bless.php' => self::PLACEHOLDERS]) . '/fixtures/Bless.php';
        \putenv('CI=true');

        [$exitCode, , $err] = self::cli(['bless', $fixture]);

        self::assertSame(1, $exitCode);
        self::assertStringContainsString('Pass --local if this run is one.', $err);
        self::assertSame(self::PLACEHOLDERS, \file_get_contents($fixture));
    }

    public function testBlessRunsUnderABareCiWithLocal(): void
    {
        $fixture = $this->exampleCopy(['fixtures/Bless.php' => self::PLACEHOLDERS]) . '/fixtures/Bless.php';
        \putenv('CI=true');

        [$exitCode, $out, $err] = self::cli(['bless', '--local', $fixture]);

        self::assertSame(0, $exitCode, $out . $err);
        self::assertStringNotContainsString("assertType('?'", (string) \file_get_contents($fixture));
    }

    public function testRunTakesNoLocalOption(): void
    {
        [$exitCode, , $err] = self::cli(['run', '--local']);

        self::assertSame(1, $exitCode);
        self::assertStringContainsString('run takes no --local option.', $err);
    }

    public function testBlessRefusesAnUnwitnessedPlaceholder(): void
    {
        $contents = self::PLACEHOLDERS . "function dead(): void\n{\n    return;\n    assertType('?', 1);\n}\n";
        $fixture = $this->exampleCopy(['fixtures/Bless.php' => $contents]) . '/fixtures/Bless.php';

        [$exitCode, , $err] = self::cli(['bless', $fixture]);

        self::assertSame(1, $exitCode);
        self::assertStringContainsString('Bless.php:22: the placeholder was never analysed', $err);
        self::assertSame($contents, \file_get_contents($fixture));
    }

    public function testBlessRefusesAMarkerPlaceholderWithoutACandidate(): void
    {
        $contents = "<?php\n\n\$_ = example_answer(); // error: ?\n";
        $fixture = $this->exampleCopy(['fixtures/Bless.php' => $contents]) . '/fixtures/Bless.php';

        [$exitCode, , $err] = self::cli(['bless', $fixture]);

        self::assertSame(1, $exitCode);
        self::assertStringContainsString('Bless.php:3: `// error: ?` has no candidate issue on its line', $err);
        self::assertSame($contents, \file_get_contents($fixture));
    }

    public function testBlessKeepsAMessageThatIsZero(): void
    {
        $fixture = $this->exampleCopy(['fixtures/Bless.php' => "<?php\n\n\$_ = example_zero(); // error: ?\n"]) . '/fixtures/Bless.php';

        [$exitCode, $out, $err] = self::cli(['bless', $fixture]);

        self::assertSame(0, $exitCode, $out . $err);
        self::assertSame("<?php\n\n\$_ = example_zero(); // error: ExampleForbiddenCall \"0\"\n", \file_get_contents($fixture));
    }

    public function testBlessWritesAListForSeveralIssuesOnALine(): void
    {
        $fixture = $this->exampleCopy(['fixtures/Bless.php' => "<?php\n\n\$_ = [example_forbidden(), example_forbidden()]; // error: ?\n"]) . '/fixtures/Bless.php';

        [$exitCode, $out, $err] = self::cli(['bless', $fixture]);

        self::assertSame(0, $exitCode, $out . $err);
        self::assertSame(
            "<?php\n\n\$_ = [example_forbidden(), example_forbidden()]; // error: ExampleForbiddenCall \"example_forbidden() must not be called\", ExampleForbiddenCall \"example_forbidden() must not be called\"\n",
            \file_get_contents($fixture),
        );
    }

    public function testBlessRefusesWhileAnotherFixtureOfTheSuiteIsUnchecked(): void
    {
        $suite = $this->exampleCopy([
            'fixtures/Bless.php' => self::PLACEHOLDERS,
            'fixtures/Dead.php' => "<?php\n\nuse function Psalm\\Testing\\assertType;\n\nfunction dead(): void\n{\n    return;\n    assertType('int', 1);\n}\n",
        ]);

        [$exitCode, , $err] = self::cli(['bless', $suite . '/fixtures/Bless.php']);

        self::assertSame(1, $exitCode);
        self::assertStringContainsString('is incomplete', $err);
        self::assertSame(self::PLACEHOLDERS, \file_get_contents($suite . '/fixtures/Bless.php'));
    }

    public function testBlessRefusesATypeItCannotWriteInTheScope(): void
    {
        $contents = "<?php\n\nuse function Psalm\\Testing\\assertType;\n\nassertType('?', new class {});\n";
        $fixture = $this->exampleCopy(['fixtures/Bless.php' => $contents]) . '/fixtures/Bless.php';

        [$exitCode, , $err] = self::cli(['bless', $fixture]);

        self::assertSame(1, $exitCode);
        self::assertStringContainsString('Bless.php:5: the witnessed type is not concrete in this scope', $err);
        self::assertSame($contents, \file_get_contents($fixture));
    }

    public function testBlessRefusesAPlaceholderWhoseRecordedWitnessWasDropped(): void
    {
        $contents = \sprintf(self::DO_WHILE, '?');
        $suite = $this->exampleCopy([
            'psalm.xml' => \str_replace('<psalm', '<psalm reportInfo="false"', (string) \file_get_contents(self::EXAMPLE . '/psalm.xml')),
            'fixtures/DoWhile.php' => $contents,
        ]);

        [$exitCode, , $err] = self::cli(['bless', $suite . '/fixtures/DoWhile.php']);

        self::assertSame(1, $exitCode);
        self::assertStringContainsString('is incomplete', $err);
        self::assertSame($contents, \file_get_contents($suite . '/fixtures/DoWhile.php'));
    }
}
