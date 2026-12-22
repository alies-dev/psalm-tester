<?php

declare(strict_types=1);

namespace AliesDev\PsalmTester\Tests\Suite;

use PHPUnit\Framework\Attributes\DataProvider;

final class MigrateTest extends SuiteTestCase
{
    public function testMigratedFixturesPassAndTheRestIsReported(): void
    {
        $suite = $this->scratchDir() . '/default';

        [$exitCode, $out] = self::cli(['migrate', '--config=tests/Fixtures/Migrate/migrate.xml', 'tests/Fixtures/Migrate', $suite]);

        self::assertSame(0, $exitCode, $out);
        self::assertStringContainsString(\sprintf('Migrated 4 fixtures into 2 suites: %s, %s-other', $suite, $suite), $out);
        self::assertStringContainsString('Converted @psalm-check-type into assertType() in 2 of them.', $out);
        self::assertStringContainsString("Not migrated, --ARGS-- --taint-analysis has no suite equivalent (1):\n  Nested/Taint.phpt", $out);
        self::assertStringContainsString("Not migrated, --SKIPIF-- has no suite equivalent (1):\n  Nested/Skipped.phpt", $out);
        self::assertStringContainsString("Not migrated, an expected issue on a line no marker can address (inside a string, a comment or inline HTML) (1):\n  Echo.phpt", $out);
        self::assertStringContainsString("Not migrated, --ARGS-- does not parse: Unterminated ' quote in arguments: --config='unterminated (1):\n  BadArgs.phpt", $out);
        self::assertStringContainsString("Not migrated, non-exact @psalm-check-type: the strict assertType() gives another verdict (1):\n  NonExact.phpt", $out);
        self::assertStringContainsString("Not migrated, a @psalm-check-type the original expects to fail, which assertType() would turn into a failing fixture (1):\n  ExpectedCheckFailure.phpt", $out);
        self::assertStringContainsString("Not migrated, converted @psalm-check-type: an issue the original expected is no longer reported (1):\n  LostUnused.phpt", $out);
        self::assertFileDoesNotExist($suite . '/fixtures/NonExact.php');
        self::assertDirectoryDoesNotExist($suite . '-unused', 'A suite whose fixtures all went again is not left behind.');
        self::assertSame(
            "<?php\n\$_ = example_forbidden(); // error: ExampleForbiddenCall \"example_forbidden() must not be called\"\n",
            \file_get_contents($suite . '/fixtures/AnyLine.php'),
            'An `on line %d` expectation takes the line of the issue the original run reports.',
        );
        $forbidden = (string) \file_get_contents($suite . '/fixtures/Forbidden.php');
        self::assertStringContainsString("// error: ExampleForbiddenCall \"example_forbidden() must not be called\"\n\$_ = example_forbidden(); \$_ = example_forbidden(); // two calls\n\$answer = example_answer();\n", $forbidden);
        self::assertStringContainsString(" \\Psalm\\Testing\\assertType('42', \$answer);\n", $forbidden);
        self::assertStringNotContainsString('@psalm-check-type', $forbidden);
        self::assertStringContainsString("    \\Psalm\\Testing\\assertType('42', \$x);\n    return \$x;", (string) \file_get_contents($suite . '/fixtures/BeforeReturn.php'));
        self::assertFileExists($suite . '-other/fixtures/OtherConfig.php');
        self::assertStringContainsString('findUnusedCode="false"', (string) \file_get_contents($suite . '-other/psalm.xml'));

        [$exitCode, $out] = self::cli(['run', $suite]);

        self::assertSame(0, $exitCode, $out);

        \file_put_contents($suite . '/fixtures/Forbidden.php', \str_replace("assertType('42'", "assertType('43'", $forbidden));
        [$exitCode, $out] = self::cli(['run', $suite]);

        self::assertSame(2, $exitCode, $out);
        self::assertStringContainsString('Forbidden.php:8: assertType(): expected 43, actual 42.', $out);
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

    /**
     * @return iterable<string, array{string}>
     */
    public static function resolveFromCurrentDirectory(): iterable
    {
        yield 'false' => ['false'];

        yield '0' => ['0'];
    }

    #[DataProvider('resolveFromCurrentDirectory')]
    public function testPathsOfAConfigResolvedFromTheCurrentDirectoryResolveFromTheSuite(string $value): void
    {
        $dir = $this->scratchDir();
        \mkdir($dir . '/config');
        \mkdir($dir . '/phpt');
        \mkdir($dir . '/suite/support', 0777, true);
        \copy(self::EXAMPLE . '/support/functions.php', $dir . '/suite/support/functions.php');
        \file_put_contents($dir . '/config/psalm.xml', \str_replace(
            ['<psalm', '</plugins>'],
            ['<psalm resolveFromConfigFile="' . $value . '"', '</plugins><stubs><file name="tests/Fixtures/Migrate/resolved.phpstub"/></stubs>'],
            (string) \file_get_contents(self::EXAMPLE . '/psalm.xml'),
        ));
        \file_put_contents($dir . '/phpt/Resolved.phpt', "--FILE--\n<?php\n\n\$_ = resolved_answer();\n\$_ = example_forbidden();\n--EXPECT--\nExampleForbiddenCall on line 5: example_forbidden() must not be called\n");

        [$exitCode, $out] = self::cli(['migrate', '--config=' . $dir . '/config/psalm.xml', $dir . '/phpt', $dir . '/suite']);

        self::assertSame(0, $exitCode, $out);
        self::assertStringNotContainsString('resolveFromConfigFile', (string) \file_get_contents($dir . '/suite/psalm.xml'));

        [$exitCode, $out] = self::cli(['run', $dir . '/suite']);

        self::assertSame(0, $exitCode, $out);
    }

    public function testAConfigWithoutANamespaceGivesARunnableSuite(): void
    {
        $dir = $this->scratchDir();
        \mkdir($dir . '/phpt');
        \file_put_contents($dir . '/plain.xml', \sprintf(<<<'XML'
            <?xml version="1.0"?>
            <psalm errorLevel="1">
                <projectFiles><directory name="phpt"/></projectFiles>
                <plugins><pluginClass class="AliesDev\PsalmTester\Tests\Fixtures\ExamplePlugin\Plugin"/></plugins>
                <stubs><file name="%s/support/functions.php"/></stubs>
            </psalm>
            XML, self::EXAMPLE));
        \file_put_contents($dir . '/phpt/A.phpt', "--FILE--\n<?php\n\$_ = example_forbidden();\n--EXPECT--\nExampleForbiddenCall on line 3: example_forbidden() must not be called\n");

        [$exitCode, $out] = self::cli(['migrate', '--config=' . $dir . '/plain.xml', $dir . '/phpt', $dir . '/suite']);

        self::assertSame(0, $exitCode, $out);
        self::assertStringNotContainsString('xmlns', (string) \file_get_contents($dir . '/suite/psalm.xml'));

        [$exitCode, $out] = self::cli(['run', $dir . '/suite']);

        self::assertSame(0, $exitCode, $out);
    }

    public function testAnUnreadableSuiteConfigIsNeverUsed(): void
    {
        $dir = $this->scratchDir();
        \mkdir($dir . '/phpt');
        \mkdir($dir . '/suite');
        \file_put_contents($dir . '/phpt/A.phpt', "--FILE--\n<?php\n--EXPECT--\n");
        \file_put_contents($dir . '/suite/psalm.xml', '<psalm/>');
        \chmod($dir . '/suite/psalm.xml', 0);

        try {
            if (\is_readable($dir . '/suite/psalm.xml')) {
                self::markTestSkipped('This user can read a file without permissions.');
            }

            [$exitCode, $out] = self::cli(['migrate', '--config=tests/Fixtures/Suites/example/psalm.xml', $dir . '/phpt', $dir . '/suite']);
        } finally {
            \chmod($dir . '/suite/psalm.xml', 0644);
        }

        self::assertSame(0, $exitCode, $out);
        self::assertStringContainsString(\sprintf("Not migrated, %s/suite/psalm.xml exists and is unreadable or not the config these fixtures ran with (1):\n  A.phpt", $dir), $out);
        self::assertFileDoesNotExist($dir . '/suite/fixtures/A.php');
    }
}
