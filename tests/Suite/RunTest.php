<?php

declare(strict_types=1);

namespace AliesDev\PsalmTester\Tests\Suite;

use PHPUnit\Framework\Attributes\DataProvider;

final class RunTest extends SuiteTestCase
{
    private const TAMPERING_PSALM = '--psalm=tests/bin/psalm-tampering';

    public function testTheExampleSuitePasses(): void
    {
        [$exitCode, $out] = self::cli(['run', self::EXAMPLE]);

        self::assertSame(0, $exitCode, $out);
        self::assertStringContainsString('PASS       fixtures/Answer.php', $out);
        self::assertStringContainsString('PASS       fixtures/Forbidden.php', $out);
        self::assertStringContainsString('PASS       fixtures/Nested/Scope.php', $out);
        self::assertStringContainsString('Fixtures: 3 passed, 0 failed, 0 unchecked. Exit code 0.', $out);
    }

    /**
     * @return iterable<string, array{array<string, string>, int, string}>
     */
    public static function brokenSuites(): iterable
    {
        yield 'a wrong assertType' => [
            ['fixtures/Wrong.php' => "<?php\n\nuse function Psalm\\Testing\\assertType;\n\nassertType('int', example_answer());\n"],
            2,
            'Wrong.php:5: assertType(): expected int, actual 42.',
        ];

        yield 'a missing expected issue' => [
            ['fixtures/Missing.php' => "<?php\n\n\$_ = example_answer(); // error: ExampleForbiddenCall\n"],
            2,
            'Missing.php:3: expected ExampleForbiddenCall, Psalm reported none here.',
        ];

        yield 'an assertType in dead code' => [
            ['fixtures/Dead.php' => "<?php\n\nuse function Psalm\\Testing\\assertType;\n\nfunction dead(): void\n{\n    return;\n    assertType('int', 1);\n}\n"],
            255,
            'Dead.php:8: assertType() was never analysed',
        ];

        yield 'a fixture excluded through ignoreFiles' => [
            ['psalm.xml' => self::config('<directory name="fixtures"/><directory name="support"/><ignoreFiles><file name="fixtures/Answer.php"/></ignoreFiles>')],
            255,
            'Answer.php: Psalm did not analyse this file',
        ];

        yield 'the plugin under test not registered' => [
            ['psalm.xml' => \str_replace('<pluginClass class="AliesDev\PsalmTester\Tests\Fixtures\ExamplePlugin\Plugin"/>', '', self::config())],
            255,
            'psalm.xml lists no <pluginClass>',
        ];

        yield 'a suite without any expectation' => [
            [
                'fixtures/Answer.php' => "<?php\n\n\$_ = example_answer();\n",
                'fixtures/Forbidden.php' => "<?php\n",
                'fixtures/Nested/Scope.php' => "<?php\n",
            ],
            255,
            'No positive control',
        ];

        yield 'a Psalm crash' => [
            [
                'support/crash.php' => "<?php\n\nfunction example_crash(): void {}\n",
                'fixtures/Crash.php' => "<?php\n\nexample_crash();\n",
            ],
            255,
            'The example plugin crashes on example_crash().',
        ];

        yield 'a malformed marker' => [
            ['fixtures/Malformed.php' => "<?php\n\n\$_ = example_forbidden(); // error: ExampleForbiddenCall must not\n"],
            2,
            'Malformed.php:3: malformed marker',
        ];

        yield 'a misspelt plugin issue type' => [
            ['fixtures/Typo.php' => "<?php\n\n\$_ = example_forbidden(); // error: ExampleForbidenCall\n"],
            2,
            'not a core issue type and never reported in this run',
        ];
    }

    /**
     * @param array<string, string> $files
     */
    #[DataProvider('brokenSuites')]
    public function testABrokenSuiteNeverPasses(array $files, int $expectedExitCode, string $expectedOutput): void
    {
        [$exitCode, $out] = self::cli(['run', $this->exampleCopy($files)]);

        self::assertSame($expectedExitCode, $exitCode, $out);
        self::assertStringContainsString($expectedOutput, $out);
    }

    public function testAnUnexpectedErrorInSupportFailsEvenWhenOneFixtureIsDisplayed(): void
    {
        $suite = $this->exampleCopy(['support/broken.php' => "<?php\n\nfunction broken(): int\n{\n    return 'x';\n}\n"]);

        [$exitCode, $out] = self::cli(['run', $suite . '/fixtures/Answer.php']);

        self::assertSame(2, $exitCode, $out);
        self::assertStringContainsString('FAIL       support/broken.php', $out);
        self::assertStringContainsString('broken.php:5 InvalidReturnStatement', $out);
        self::assertStringNotContainsString('fixtures/Forbidden.php', $out);
    }

    public function testOneFixtureNarrowsTheDisplayButNotTheAnalysis(): void
    {
        $suite = $this->exampleCopy(['fixtures/Wrong.php' => "<?php\n\nuse function Psalm\\Testing\\assertType;\n\nassertType('int', example_answer());\n"]);

        [$exitCode, $out] = self::cli(['run', $suite . '/fixtures/Answer.php']);

        self::assertSame(2, $exitCode, $out);
        self::assertStringContainsString('PASS       fixtures/Answer.php', $out);
        self::assertStringNotContainsString('Wrong.php', $out);
        self::assertStringContainsString('Not displayed: 1 failed and 0 unchecked fixtures.', $out);
    }

    public function testNoReceiptNeverPasses(): void
    {
        \putenv('TAMPER=no-polyfill');

        [$exitCode, $out] = self::cli(['run', self::TAMPERING_PSALM, self::EXAMPLE]);

        self::assertSame(255, $exitCode, $out);
        self::assertStringContainsString('Psalm wrote no receipt', $out);
    }

    public function testAReceiptFromAnotherInvocationNeverPasses(): void
    {
        \putenv('TAMPER=nonce');

        [$exitCode, $out] = self::cli(['run', self::TAMPERING_PSALM, self::EXAMPLE]);

        self::assertSame(255, $exitCode, $out);
        self::assertStringContainsString('The receipt belongs to another invocation.', $out);
    }

    public function testJsonFormatGivesPerFixtureVerdictsAndReasons(): void
    {
        $suite = $this->exampleCopy(['fixtures/Wrong.php' => "<?php\n\nuse function Psalm\\Testing\\assertType;\n\nassertType('int', example_answer());\n"]);

        [$exitCode, $out] = self::cli(['run', '--format=json', $suite]);
        /** @var array{exit: int, suites: list<array{files: list<array{file: string, verdict: string, reasons: list<string>}>}>} $report */
        $report = \json_decode($out, true, flags: \JSON_THROW_ON_ERROR);

        self::assertSame(2, $exitCode);
        self::assertSame(2, $report['exit']);
        $verdicts = \array_column($report['suites'][0]['files'], 'verdict', 'file');
        self::assertSame('fail', $verdicts[$suite . '/fixtures/Wrong.php']);
        self::assertSame('pass', $verdicts[$suite . '/fixtures/Answer.php']);
    }

    private static function config(string $projectFiles = '<directory name="fixtures"/><directory name="support"/>'): string
    {
        return (string) \preg_replace('#<projectFiles>.*</projectFiles>#s', '<projectFiles>' . $projectFiles . '</projectFiles>', (string) \file_get_contents(self::EXAMPLE . '/psalm.xml'));
    }
}
