<?php

declare(strict_types=1);

namespace AliesDev\PsalmTester\Tests\Suite;

final class MigrateTest extends SuiteTestCase
{
    public function testMigratedFixturesPassAndTheRestIsReported(): void
    {
        $suite = $this->scratchDir() . '/default';
        \mkdir($suite . '/support', 0777, true);
        \copy(self::EXAMPLE . '/support/functions.php', $suite . '/support/functions.php');

        [$exitCode, $out] = self::cli(['migrate', '--config=tests/Fixtures/Suites/example/psalm.xml', 'tests/Fixtures/Migrate', $suite]);

        self::assertSame(0, $exitCode, $out);
        self::assertStringContainsString(\sprintf('Migrated 2 fixtures into 2 suites: %s, %s-other', $suite, $suite), $out);
        self::assertStringContainsString("Not migrated, --ARGS-- --taint-analysis has no suite equivalent (1):\n  Nested/Taint.phpt", $out);
        self::assertStringContainsString("Not migrated, --SKIPIF-- has no suite equivalent (1):\n  Nested/Skipped.phpt", $out);
        self::assertStringContainsString("Not migrated, an issue line given as a format specifier (1):\n  AnyLine.phpt", $out);
        self::assertSame(<<<'PHP'
            <?php

            $_ = example_forbidden(); // error: ExampleForbiddenCall "example_forbidden() must"
            // error: ExampleForbiddenCall "example_forbidden() must not be called"
            // error: ExampleForbiddenCall "example_forbidden() must not be called"
            $_ = example_forbidden(); $_ = example_forbidden(); // two calls
            $answer = example_answer();
            /** @psalm-check-type-exact $answer = 42 */

            PHP, \file_get_contents($suite . '/fixtures/Forbidden.php'));
        self::assertFileExists($suite . '-other/fixtures/OtherConfig.php');
        self::assertStringContainsString('findUnusedCode="false"', (string) \file_get_contents($suite . '-other/psalm.xml'));
        self::assertStringContainsString('<directory name="support"/>', (string) \file_get_contents($suite . '/psalm.xml'));

        [$exitCode, $out] = self::cli(['run', $suite]);

        self::assertSame(0, $exitCode, $out);
    }
}
