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
        self::assertStringContainsString("Not migrated, an expected issue on a line no marker can address (inside a string, a comment or inline HTML) (1):\n  Echo.phpt", $out);
        self::assertStringContainsString("Not migrated, --ARGS-- does not parse: Unterminated ' quote in arguments: --config='unterminated (1):\n  BadArgs.phpt", $out);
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

    public function testEveryDistinctArgsStringGetsItsOwnSuite(): void
    {
        $dir = $this->scratchDir();
        $config = (string) \file_get_contents(self::EXAMPLE . '/psalm.xml');
        \mkdir($dir . '/a');
        \mkdir($dir . '/b');
        \mkdir($dir . '/phpt');
        \file_put_contents($dir . '/a/psalm.xml', $config);
        \file_put_contents($dir . '/b/psalm.xml', \str_replace('errorLevel="1"', 'errorLevel="8"', $config));

        foreach (['A' => '--config=' . $dir . '/a/psalm.xml', 'B' => '--config=' . $dir . '/b/psalm.xml', 'C' => '--no-progress --config=' . $dir . '/a/psalm.xml'] as $name => $args) {
            \file_put_contents($dir . '/phpt/' . $name . '.phpt', "--ARGS--\n{$args}\n--FILE--\n<?php\n--EXPECT--\n");
        }

        [$exitCode, $out] = self::cli(['migrate', $dir . '/phpt', $dir . '/out/default']);

        self::assertSame(0, $exitCode, $out);
        self::assertStringContainsString(\sprintf('Migrated 3 fixtures into 3 suites: %1$s-psalm, %1$s-psalm-2, %1$s-psalm-3', $dir . '/out/default'), $out);
        self::assertFileExists($dir . '/out/default-psalm/fixtures/A.php');
        self::assertFileExists($dir . '/out/default-psalm-2/fixtures/B.php');
        self::assertFileExists($dir . '/out/default-psalm-3/fixtures/C.php');
        self::assertStringContainsString('errorLevel="8"', (string) \file_get_contents($dir . '/out/default-psalm-2/psalm.xml'));
        self::assertStringContainsString('errorLevel="1"', (string) \file_get_contents($dir . '/out/default-psalm-3/psalm.xml'));
    }

    public function testPathsOfAConfigResolvedFromTheCurrentDirectoryResolveFromTheSuite(): void
    {
        $dir = $this->scratchDir();
        \mkdir($dir . '/config');
        \mkdir($dir . '/phpt');
        \mkdir($dir . '/suite/support', 0777, true);
        \copy(self::EXAMPLE . '/support/functions.php', $dir . '/suite/support/functions.php');
        \file_put_contents($dir . '/config/psalm.xml', \str_replace(
            ['<psalm', '</plugins>'],
            ['<psalm resolveFromConfigFile="false"', '</plugins><stubs><file name="tests/Fixtures/Migrate/resolved.phpstub"/></stubs>'],
            (string) \file_get_contents(self::EXAMPLE . '/psalm.xml'),
        ));
        \file_put_contents($dir . '/phpt/Resolved.phpt', "--FILE--\n<?php\n\n\$_ = resolved_answer();\n\$_ = example_forbidden();\n--EXPECT--\nExampleForbiddenCall on line 5: example_forbidden() must not be called\n");

        [$exitCode, $out] = self::cli(['migrate', '--config=' . $dir . '/config/psalm.xml', $dir . '/phpt', $dir . '/suite']);

        self::assertSame(0, $exitCode, $out);
        self::assertStringNotContainsString('resolveFromConfigFile', (string) \file_get_contents($dir . '/suite/psalm.xml'));

        [$exitCode, $out] = self::cli(['run', $dir . '/suite']);

        self::assertSame(0, $exitCode, $out);
    }
}
