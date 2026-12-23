<?php

declare(strict_types=1);

namespace AliesDev\PsalmTester\Tests\Suite;

use PHPUnit\Framework\Attributes\DataProvider;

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

    /**
     * @return iterable<string, array{string}>
     */
    public static function resolveFromCurrentDirectory(): iterable
    {
        yield 'false' => ['false'];

        yield '0' => ['0'];
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function newDestinations(): iterable
    {
        yield './suite' => ['new/./suite'];

        yield 'a/../suite' => ['new/a/../suite'];
    }

    public function testAnIssueWhoseMessageSpansLinesGetsItsLongestLineAsMarkerText(): void
    {
        $dir = $this->scratchDir();
        \mkdir($dir . '/phpt');
        \mkdir($dir . '/suite/support', 0777, true);
        \copy(self::EXAMPLE . '/support/functions.php', $dir . '/suite/support/functions.php');
        \file_put_contents($dir . '/phpt/Lines.phpt', "--FILE--\n<?php\n\$_ = example_forbidden_lines();\n\$_ = example_forbidden();\n\$_ = example_forbidden();\n--EXPECT--\nExampleForbiddenCall on line 3: example_forbidden_lines() must not be called\n\n  not even once \nExampleForbiddenCall on line 4: example_forbidden() must not be called\nExampleForbiddenCall on line 5: \n");

        [$exitCode, $out] = self::cli(['migrate', '--config=tests/Fixtures/Suites/example/psalm.xml', $dir . '/phpt', $dir . '/suite']);

        self::assertSame(0, $exitCode, $out);
        self::assertSame(
            // an empty message, its separator kept, takes any issue of its type
            "<?php\n\$_ = example_forbidden_lines(); // error: ExampleForbiddenCall \"example_forbidden_lines() must not be called\"\n\$_ = example_forbidden(); // error: ExampleForbiddenCall \"example_forbidden() must not be called\"\n\$_ = example_forbidden(); // error: ExampleForbiddenCall\n",
            \file_get_contents($dir . '/suite/fixtures/Lines.php'),
        );

        [$exitCode, $out] = self::cli(['run', $dir . '/suite']);

        self::assertSame(0, $exitCode, $out);
    }

    public function testARawSectionOverSeveralLinesIsNoMarkerText(): void
    {
        $dir = $this->scratchDir();
        \mkdir($dir . '/phpt');
        \mkdir($dir . '/suite/support', 0777, true);
        \copy(self::EXAMPLE . '/support/functions.php', $dir . '/suite/support/functions.php');
        \file_put_contents($dir . '/phpt/Raw.phpt', "--FILE--\n<?php\n\$_ = example_forbidden_lines();\n--EXPECTF--\nExampleForbiddenCall on line 3: %r[a-z_]+\\(\\) must not be called\n\n  not%r even once \n");

        [$exitCode, $out] = self::cli(['migrate', '--config=tests/Fixtures/Suites/example/psalm.xml', $dir . '/phpt', $dir . '/suite']);

        self::assertSame(0, $exitCode, $out);
        self::assertSame("<?php\n\$_ = example_forbidden_lines(); // error: ExampleForbiddenCall \"even once\"\n", \file_get_contents($dir . '/suite/fixtures/Raw.php'));

        [$exitCode, $out] = self::cli(['run', $dir . '/suite']);

        self::assertSame(0, $exitCode, $out);
    }

    public function testASchemaLocationPathIsEncodedAsAUri(): void
    {
        $dir = $this->scratchDir();
        \mkdir($dir . '/config files');
        \mkdir($dir . '/phpt');
        \file_put_contents($dir . '/config files/psalm.xml', \str_replace(
            '../../../../vendor/vimeo/psalm/config.xsd',
            'my%20schema.xsd?v=1',
            (string) \file_get_contents(self::EXAMPLE . '/psalm.xml'),
        ));
        \file_put_contents($dir . '/phpt/A.phpt', "--FILE--\n<?php\n\$_ = example_forbidden();\n--EXPECT--\nExampleForbiddenCall on line 3: example_forbidden() must not be called\n");

        [$exitCode, $out] = self::cli(['migrate', '--config=' . $dir . '/config files/psalm.xml', $dir . '/phpt', $dir . '/suite']);

        self::assertSame(0, $exitCode, $out);
        self::assertStringContainsString('xsi:schemaLocation="https://getpsalm.org/schema/config ../config%20files/my%20schema.xsd?v=1"', (string) \file_get_contents($dir . '/suite/psalm.xml'));
    }

    public function testTheSchemaLocationIsRebasedOntoTheSuite(): void
    {
        $dir = $this->scratchDir();
        \mkdir($dir . '/config');
        \mkdir($dir . '/phpt');
        \file_put_contents($dir . '/config/psalm.xml', \str_replace(
            '../../../../vendor/vimeo/psalm/config.xsd',
            '../vendor/vimeo/psalm/config.xsd',
            (string) \file_get_contents(self::EXAMPLE . '/psalm.xml'),
        ));
        \file_put_contents($dir . '/phpt/A.phpt', "--FILE--\n<?php\n\$_ = example_forbidden();\n--EXPECT--\nExampleForbiddenCall on line 3: example_forbidden() must not be called\n");

        [$exitCode, $out] = self::cli(['migrate', '--config=' . $dir . '/config/psalm.xml', $dir . '/phpt', $dir . '/tests/psalm/suite']);

        self::assertSame(0, $exitCode, $out);
        self::assertStringContainsString('xsi:schemaLocation="https://getpsalm.org/schema/config ../../../vendor/vimeo/psalm/config.xsd"', (string) \file_get_contents($dir . '/tests/psalm/suite/psalm.xml'));
    }

    #[DataProvider('newDestinations')]
    public function testPathsRebaseOntoADestinationThatDoesNotExistYet(string $destination): void
    {
        $dir = $this->scratchDir();
        \mkdir($dir . '/config');
        \mkdir($dir . '/phpt');
        \file_put_contents($dir . '/config/answer.phpstub', "<?php\n");
        \file_put_contents($dir . '/config/psalm.xml', \str_replace('</plugins>', '</plugins><stubs><file name="answer.phpstub"/></stubs>', (string) \file_get_contents(self::EXAMPLE . '/psalm.xml')));
        \file_put_contents($dir . '/phpt/A.phpt', "--FILE--\n<?php\n\$_ = example_forbidden();\n--EXPECT--\nExampleForbiddenCall on line 3: example_forbidden() must not be called\n");

        [$exitCode, $out] = self::cli(['migrate', '--config=' . $dir . '/config/psalm.xml', $dir . '/phpt', $dir . '/' . $destination]);

        self::assertSame(0, $exitCode, $out);
        self::assertStringContainsString('<file name="../../config/answer.phpstub"/>', (string) \file_get_contents($dir . '/new/suite/psalm.xml'));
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

    public function testAGroupWhoseDirectoryGotAnotherConfigIsNotWritten(): void
    {
        $dir = $this->scratchDir();
        $config = (string) \file_get_contents(self::EXAMPLE . '/psalm.xml');
        \mkdir($dir . '/a');
        \mkdir($dir . '/b');
        \mkdir($dir . '/phpt');
        \mkdir($dir . '/out/default-psalm', 0777, true);
        // two names of one directory: the second group finds the first group's config there
        \symlink($dir . '/out/default-psalm', $dir . '/out/default-psalm-2');
        \file_put_contents($dir . '/a/psalm.xml', $config);
        \file_put_contents($dir . '/b/psalm.xml', \str_replace('errorLevel="1"', 'errorLevel="8"', $config));
        \file_put_contents($dir . '/phpt/A.phpt', "--ARGS--\n--config={$dir}/a/psalm.xml\n--FILE--\n<?php\n--EXPECT--\n");
        \file_put_contents($dir . '/phpt/B.phpt', "--ARGS--\n--config={$dir}/b/psalm.xml\n--FILE--\n<?php\n--EXPECT--\n");

        [$exitCode, $out] = self::cli(['migrate', $dir . '/phpt', $dir . '/out/default']);

        self::assertSame(0, $exitCode, $out);
        self::assertStringContainsString(\sprintf("Not migrated, %s/out/default-psalm-2/psalm.xml changed after migrate chose it and is not the config these fixtures ran with (1):\n  B.phpt\n", $dir), $out);
        self::assertFileDoesNotExist($dir . '/out/default-psalm/fixtures/B.php');
        self::assertStringContainsString('errorLevel="1"', (string) \file_get_contents($dir . '/out/default-psalm/psalm.xml'));
    }

    public function testAConfigWithXIncludesMigratesIntoASuiteThatLoads(): void
    {
        $dir = $this->scratchDir();
        \mkdir($dir . '/config');
        \mkdir($dir . '/phpt');
        \mkdir($dir . '/suite/support', 0777, true);
        \copy(self::EXAMPLE . '/support/functions.php', $dir . '/suite/support/functions.php');
        $config = (string) \file_get_contents(self::EXAMPLE . '/psalm.xml');
        \preg_match('#<plugins>.*?</plugins>#s', $config, $plugins);
        \file_put_contents($dir . '/config/psalm.xml', \str_replace($plugins[0], '<xi:include xmlns:xi="http://www.w3.org/2001/XInclude" href="plugins.xml"/>', $config));
        \file_put_contents($dir . '/phpt/Forbidden.phpt', "--FILE--\n<?php\n\n\$_ = example_forbidden();\n--EXPECT--\nExampleForbiddenCall on line 4: example_forbidden() must not be called\n");

        // an include that is missing yet writes nothing, so the migration can run again once it is there
        [$exitCode, , $err] = self::cli(['migrate', '--config=' . $dir . '/config/psalm.xml', $dir . '/phpt', $dir . '/suite']);

        self::assertSame(255, $exitCode, $err);
        self::assertStringContainsString('has XIncludes that do not expand', $err);
        self::assertDirectoryDoesNotExist($dir . '/suite/fixtures');
        self::assertFileDoesNotExist($dir . '/suite/psalm.xml');

        \file_put_contents($dir . '/config/plugins.xml', \str_replace('<plugins>', '<plugins xmlns="https://getpsalm.org/schema/config">', $plugins[0]));
        [$exitCode, $out] = self::cli(['migrate', '--config=' . $dir . '/config/psalm.xml', $dir . '/phpt', $dir . '/suite']);

        self::assertSame(0, $exitCode, $out);
        self::assertStringContainsString('Migrated 1 fixtures', $out);
        self::assertStringNotContainsString('xi:include', (string) \file_get_contents($dir . '/suite/psalm.xml'));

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
