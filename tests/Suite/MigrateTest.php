<?php

declare(strict_types=1);

namespace AliesDev\PsalmTester\Tests\Suite;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Constraint\StringMatchesFormatDescription;

final class MigrateTest extends SuiteTestCase
{
    public function testMigratedFixturesPassAndTheRestIsReported(): void
    {
        $suite = $this->scratchDir() . '/default';

        [$exitCode, $out] = self::cli(['migrate', '--config=tests/Fixtures/Migrate/migrate.xml', 'tests/Fixtures/Migrate', $suite]);

        self::assertSame(0, $exitCode, $out);
        self::assertStringContainsString(\sprintf('Migrated 5 fixtures into 3 suites: %s, %s-other, %s-taint', $suite, $suite, $suite), $out);
        self::assertStringContainsString('Converted @psalm-check-type into assertType() in 2 of them.', $out);
        self::assertFileExists($suite . '-taint/fixtures/Nested/Taint.php');
        self::assertStringContainsString("Not migrated, --SKIPIF-- always skips (1):\n  Nested/Skipped.phpt", $out);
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
        // two issues on one line: one list above it, since the line ends in a comment
        self::assertStringContainsString("// error: ExampleForbiddenCall \"example_forbidden() must not be called\", ExampleForbiddenCall \"example_forbidden() must not be called\"\n\$_ = example_forbidden(); \$_ = example_forbidden(); // two calls\n\$answer = example_answer();\n", $forbidden);
        self::assertStringContainsString("\$answer = example_answer();\nassertType('42', \$answer);\n", $forbidden);
        self::assertStringStartsWith("<?php\nuse function Psalm\\Testing\\assertType;\n\n", $forbidden);
        self::assertStringNotContainsString('@psalm-check-type', $forbidden);
        self::assertStringContainsString("    assertType('42', \$x);\n    return \$x;", (string) \file_get_contents($suite . '/fixtures/BeforeReturn.php'));
        self::assertFileExists($suite . '-other/fixtures/OtherConfig.php');
        self::assertStringContainsString('findUnusedCode="false"', (string) \file_get_contents($suite . '-other/psalm.xml'));

        [$exitCode, $out] = self::cli(['run', $suite]);

        self::assertSame(0, $exitCode, $out);

        \file_put_contents($suite . '/fixtures/Forbidden.php', \str_replace("assertType('42'", "assertType('43'", $forbidden));
        [$exitCode, $out] = self::cli(['run', $suite]);

        self::assertSame(2, $exitCode, $out);
        self::assertStringContainsString('Forbidden.php:8: assertType(): expected 43, actual 42.', $out);
    }

    public function testEveryDistinctConfigGetsItsOwnSuiteWhateverTheImpliedArguments(): void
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
        self::assertStringContainsString(\sprintf('Migrated 3 fixtures into 2 suites: %1$s-psalm, %1$s-psalm-2', $dir . '/out/default'), $out);
        // --no-progress is one of the arguments the runner passes itself: C runs with A's config
        self::assertFileExists($dir . '/out/default-psalm/fixtures/A.php');
        self::assertFileExists($dir . '/out/default-psalm/fixtures/C.php');
        self::assertFileExists($dir . '/out/default-psalm-2/fixtures/B.php');
        self::assertStringContainsString('errorLevel="8"', (string) \file_get_contents($dir . '/out/default-psalm-2/psalm.xml'));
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

    public function testAnIssueOnAnyLineWhoseMessageSpansLinesTakesItsIssueFromTheRun(): void
    {
        $dir = $this->scratchDir();
        \mkdir($dir . '/phpt');
        \file_put_contents($dir . '/phpt/Lines.phpt', "--FILE--\n<?php\n\$_ = example_forbidden();\n\$_ = example_forbidden_lines();\n--EXPECTF--\nExampleForbiddenCall on line %d: example_forbidden() must not be called\nExampleForbiddenCall on line %d: example_forbidden_lines() must not be %s\n\n  not even once \n");

        [$exitCode, $out] = self::cli(['migrate', '--config=tests/Fixtures/Migrate/migrate.xml', $dir . '/phpt', $dir . '/suite']);

        self::assertSame(0, $exitCode, $out);
        self::assertStringContainsString("\$_ = example_forbidden_lines(); // error: ExampleForbiddenCall \"example_forbidden_lines() must not be\"\n", (string) \file_get_contents($dir . '/suite/fixtures/Lines.php'));

        [$exitCode, $out] = self::cli(['run', $dir . '/suite']);

        self::assertSame(0, $exitCode, $out);
    }

    public function testARawSectionOverSeveralLinesIsNoMarkerText(): void
    {
        if (!(new StringMatchesFormatDescription('%ra.b%r'))->evaluate("a\nb", '', true)) {
            self::markTestSkipped('This PHPUnit reads no %r in --EXPECTF--, so the original fails in 0.4 mode.');
        }

        $dir = $this->scratchDir();
        \mkdir($dir . '/phpt');
        // --EXPECTF-- runs the way 0.4 did, with a config that knows the example functions
        \file_put_contents($dir . '/phpt/Raw.phpt', "--FILE--\n<?php\n\$_ = example_forbidden_lines();\n--EXPECTF--\nExampleForbiddenCall on line 3: %r[a-z_]+\\(\\) must not be called\n\n  not%r even once \n");

        [$exitCode, $out] = self::cli(['migrate', '--config=tests/Fixtures/Migrate/migrate.xml', $dir . '/phpt', $dir . '/suite']);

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

    /**
     * Each fixture is flagged with its reason; the rest of the batch still migrates.
     */
    public function testWhatMigrateCannotProveIsLeftOutWithItsReason(): void
    {
        $dir = $this->scratchDir();
        \mkdir($dir . '/phpt');
        $phpts = [
            // `on line %d`: two different patterns both match both issues
            'Overlap' => "--FILE--\n<?php\n\$_ = example_forbidden();\n\$_ = example_forbidden();\n--EXPECTF--\nExampleForbiddenCall on line %d: example_forbidden() must not be called\nExampleForbiddenCall on line %d: example_forbidden() must %s\n",
            'Absorbing' => "--FILE--\n<?php\n\$_ = example_forbidden(); \$_ = example_forbidden();\n--EXPECTF--\nExampleForbiddenCall on line %d: example_forbidden() must not be called%A\n",
            // a fixed line, but %A absorbs the second issue
            'FixedAbsorb' => "--FILE--\n<?php\n\$_ = example_forbidden();\n\$_ = example_forbidden();\n--EXPECTF--\nExampleForbiddenCall on line 3: example_forbidden() must not be called%A\n",
            // Psalm never checks a tag on an else clause, although an assertion after the if would pass
            'OnElse' => "--FILE--\n<?php\n\$x = example_answer();\nif (\\rand(0, 1) === 1) {\n    echo 'a';\n} /** @psalm-check-type-exact \$x = 42 */ else {\n    echo 'b';\n}\n--EXPECT--\n",
            'Malformed' => "--FILE--\n<?php\n\$_ = example_forbidden();\n--EXPECTF--\nExampleForbiddenCall on line %d: %r[%r\n",
            // the call reads \$x where the tag did not: PossiblyUndefinedVariable
            'TryCatch' => "--FILE--\n<?php\ntry {\n    \$x = example_answer();\n    echo 'a';\n} catch (\\Exception \$e) {\n    /** @psalm-check-type-exact \$x = 42 */\n    echo 'c';\n}\n--EXPECT--\n",
            'Unbraced' => "--FILE--\n<?php\n\$x = example_answer();\nif (\\rand(0, 1) === 1)\n    /** @psalm-check-type-exact \$x = 42 */\n    echo 'a';\n--EXPECT--\n",
            'ReturnCall' => "--FILE--\n<?php\nfunction f(): int\n{\n    echo 'f';\n    \$x = example_answer();\n    /** @psalm-check-type-exact \$x = 42 */\n    return \$x + example_answer();\n}\n--EXPECT--\n",
            'OnExpression' => "--FILE--\n<?php\n\$x = example_answer();\n\$y = /** @psalm-check-type-exact \$x = 42 */ \$x;\n--EXPECT--\n",
            'BackslashKey' => "--FILE--\n<?php\n\$a = [];\n\$a['a\\\\b'] = 1;\n/** @psalm-check-type-exact \$a['a\\b'] = 1 */\n--EXPECT--\n",
            // Psalm checks a tag on a function declaration after it, in the enclosing scope
            'OnFunction' => "--FILE--\n<?php\n\$x = example_answer();\n/** @psalm-check-type-exact \$x = 42 */\nfunction g(): void { echo 'g'; }\n--EXPECT--\n",
        ];

        foreach ($phpts as $name => $phpt) {
            \file_put_contents($dir . '/phpt/' . $name . '.phpt', $phpt);
        }

        [$exitCode, $out] = self::cli(['migrate', '--config=tests/Fixtures/Migrate/migrate.xml', $dir . '/phpt', $dir . '/suite']);

        self::assertSame(0, $exitCode, $out);
        self::assertStringContainsString("Migrated 1 fixtures into 1 suites: {$dir}/suite\nConverted @psalm-check-type into assertType() in 1 of them.", $out);
        self::assertStringContainsString("Not migrated, an issue `on line %d` that more than one issue of the original run matches (1):\n  Overlap.phpt", $out);
        self::assertStringContainsString("Not migrated, the original run reports another number of issues than the expectation has lines (a %a or %A absorbs some), so not every issue can get a marker (2):\n  Absorbing.phpt\n  FixedAbsorb.phpt", $out);
        self::assertStringContainsString("Not migrated, @psalm-check-type on a class member or a clause (else, elseif, case, catch, finally), where Psalm ignores it (1):\n  OnElse.phpt", $out);
        // PHPUnit 12+ throws on the invalid regex, PHPUnit 11 only fails to match; either way the batch goes on
        self::assertMatchesRegularExpression("/Not migrated, (the --EXPECTF-- pattern is malformed: .*|the original .phpt does not pass in 0.4 mode.*) \\(1\\):\n  Malformed.phpt\n/", $out);
        self::assertStringContainsString("Not migrated, converted @psalm-check-type: the converted fixture gets an issue the unconverted one does not (1):\n  TryCatch.phpt", $out);
        self::assertStringContainsString("Not migrated, @psalm-check-type in a control structure body without braces, where a second statement changes the control flow (1):\n  Unbraced.phpt", $out);
        self::assertStringContainsString("Not migrated, @psalm-check-type before a return or throw whose expression can change it (an assignment, increment or call) (1):\n  ReturnCall.phpt", $out);
        self::assertStringContainsString("Not migrated, @psalm-check-type on an expression, a parameter or another node that is not a statement (1):\n  OnExpression.phpt", $out);
        self::assertStringContainsString("Not migrated, @psalm-check-type of \$a['a\\b'], which is not a variable or a fetch assertType() can take (1):\n  BackslashKey.phpt", $out);
        self::assertStringContainsString("function g(): void { echo 'g'; }\nassertType('42', \$x);", (string) \file_get_contents($dir . '/suite/fixtures/OnFunction.php'));
        self::assertSame(['OnFunction.php'], \array_values(\array_diff((array) \scandir($dir . '/suite/fixtures'), ['.', '..'])));
    }

    public function testASkipifScriptBecomesRequiresDirectives(): void
    {
        $dir = $this->scratchDir();
        \mkdir($dir . '/phpt');
        // lines count from the top of the .phpt: --SKIPIF-- takes two
        $forbidden = "--FILE--\n<?php\n\$_ = example_forbidden();\n--EXPECT--\nExampleForbiddenCall on line 5: example_forbidden() must not be called\n";
        $bootstrap = "<?php require getcwd() . '/vendor/autoload.php'; ";
        \file_put_contents($dir . '/phpt/Met.phpt', "--SKIPIF--\n{$bootstrap}if (!class_exists(\\Psalm\\Config::class)) { echo 'skip'; }\n" . $forbidden);
        \file_put_contents($dir . '/phpt/Unmet.phpt', "--SKIPIF--\n{$bootstrap}if (!\\Composer\\InstalledVersions::isInstalled('acme/missing')) { echo 'skip'; }\n" . $forbidden);
        \file_put_contents($dir . '/phpt/UnmetAnyLine.phpt', "--SKIPIF--\n{$bootstrap}if (!\\Composer\\InstalledVersions::isInstalled('acme/missing')) { echo 'skip'; }\n" . \str_replace(['on line 5', '--EXPECT--'], ['on line %d', '--EXPECTF--'], $forbidden));
        \file_put_contents($dir . '/phpt/Unknown.phpt', "--SKIPIF--\n<?php if (getenv('X')) { echo 'skip'; }\n" . $forbidden);

        [$exitCode, $out] = self::cli(['migrate', '--config=tests/Fixtures/Migrate/migrate.xml', $dir . '/phpt', $dir . '/suite']);

        self::assertSame(0, $exitCode, $out);
        self::assertStringContainsString("Migrated 2 fixtures into 1 suites: {$dir}/suite\n", $out);
        self::assertStringContainsString("Turned --SKIPIF-- into `requires` directives in 2 of them; 1 are skipped here.\n", $out);
        self::assertStringContainsString("Not migrated, --EXPECTF-- needs a run to place its issues, and the fixture is skipped here (requires acme/missing, which is not installed): migrate where it runs (1):\n  UnmetAnyLine.phpt", $out);
        self::assertStringContainsString("Not migrated, --SKIPIF-- does something other than test for packages, versions and classes (1):\n  Unknown.phpt", $out);
        $marker = ' // error: ExampleForbiddenCall "example_forbidden() must not be called"';
        self::assertSame("<?php\n// psalm-tester: requires class Psalm\\Config\n\$_ = example_forbidden();{$marker}\n", \file_get_contents($dir . '/suite/fixtures/Met.php'));
        self::assertSame("<?php\n// psalm-tester: requires acme/missing\n\$_ = example_forbidden();{$marker}\n", \file_get_contents($dir . '/suite/fixtures/Unmet.php'));

        [$exitCode, $out] = self::cli(['run', $dir . '/suite']);

        self::assertSame(0, $exitCode, $out);
        self::assertStringContainsString("  PASS       fixtures/Met.php\n  SKIPPED    fixtures/Unmet.php\n             requires acme/missing, which is not installed\n", $out);
    }

    public function testARequirementWithoutAnAnswerIsLeftOut(): void
    {
        $dir = $this->scratchDir();
        \mkdir($dir . '/phpt');
        \file_put_contents($dir . '/phpt/A.phpt', "--SKIPIF--\n<?php require getcwd() . '/vendor/autoload.php'; if (!class_exists(\\AliesDev\\PsalmTester\\Tests\\Fixtures\\SkipIf\\Broken::class)) { echo 'skip'; }\n--FILE--\n<?php\n--EXPECT--\n");

        [$exitCode, $out] = self::cli(['migrate', '--config=tests/Fixtures/Migrate/migrate.xml', $dir . '/phpt', $dir . '/suite']);

        self::assertSame(0, $exitCode, $out);
        self::assertStringContainsString('Not migrated, --SKIPIF-- requirements cannot be answered: `requires` directives could not be answered with', $out);
        self::assertStringContainsString("RuntimeException: Broken fails to load.", $out);
        self::assertStringContainsString("Migrated 0 fixtures", $out);
    }

    public function testAProjectProbeWithoutTheAutoloaderIsLeftOut(): void
    {
        $dir = $this->scratchDir();
        \mkdir($dir . '/phpt');
        // 0.4 ran this without the project's classes, so it skipped; requires class Psalm\Config would not
        \file_put_contents($dir . '/phpt/A.phpt', "--SKIPIF--\n<?php if (!class_exists(\\Psalm\\Config::class)) { echo 'skip'; }\n--FILE--\n<?php\n\$_ = example_forbidden();\n--EXPECTF--\nExampleForbiddenCall on line %d: example_forbidden() must not be called\n");

        [$exitCode, $out] = self::cli(['migrate', '--config=tests/Fixtures/Migrate/migrate.xml', $dir . '/phpt', $dir . '/suite']);

        self::assertSame(0, $exitCode, $out);
        self::assertStringContainsString("Not migrated, --SKIPIF-- tests the project before it includes vendor/autoload.php, so 0.4 ran it without the project's classes (1):\n  A.phpt", $out);
    }

    public function testASkippedHereFixtureWhoseExpectationMaySpanIssuesIsLeftOut(): void
    {
        $dir = $this->scratchDir();
        \mkdir($dir . '/phpt');
        $skipif = "--SKIPIF--\n<?php require getcwd() . '/vendor/autoload.php'; if (!\\Composer\\InstalledVersions::isInstalled('acme/missing')) { echo 'skip'; }\n--FILE--\n<?php\n\$_ = example_forbidden();\n--EXPECTF--\n";
        // `%%` is a literal percent, then %A; a raw regex runs with the s modifier
        \file_put_contents($dir . '/phpt/Percent.phpt', $skipif . "ExampleForbiddenCall on line 5: 100%%%A\n");
        \file_put_contents($dir . '/phpt/Regex.phpt', $skipif . "ExampleForbiddenCall on line 5: %r.*%r\n");
        \file_put_contents($dir . '/phpt/Plain.phpt', $skipif . "ExampleForbiddenCall on line 5: 100%%%s\n");

        [$exitCode, $out] = self::cli(['migrate', '--config=tests/Fixtures/Migrate/migrate.xml', $dir . '/phpt', $dir . '/suite']);

        self::assertSame(0, $exitCode, $out);
        self::assertStringContainsString("Migrated 1 fixtures into 1 suites: {$dir}/suite\n", $out);
        self::assertStringContainsString("Not migrated, --EXPECTF-- needs a run to place its issues, and the fixture is skipped here (requires acme/missing, which is not installed): migrate where it runs (2):\n  Percent.phpt\n  Regex.phpt", $out);
    }

    public function testTheOrderOfArgumentsMakesNoOtherSuite(): void
    {
        $dir = $this->scratchDir();
        \mkdir($dir . '/phpt');

        foreach (['A' => '--taint-analysis --config=tests/Fixtures/Migrate/migrate.xml', 'B' => '--config=tests/Fixtures/Migrate/migrate.xml --taint-analysis'] as $name => $arguments) {
            \file_put_contents($dir . '/phpt/' . $name . '.phpt', "--ARGS--\n{$arguments}\n--FILE--\n<?php\n\$_ = example_forbidden();\n--EXPECT--\nExampleForbiddenCall on line 5: example_forbidden() must not be called\n");
        }

        [$exitCode, $out] = self::cli(['migrate', '--config=tests/Fixtures/Migrate/migrate.xml', $dir . '/phpt', $dir . '/suite']);

        self::assertSame(0, $exitCode, $out);
        self::assertStringContainsString("Migrated 2 fixtures into 1 suites: {$dir}/suite-migrate-taint\n", $out);
    }

    public function testClassMustBeFinalIsSuppressedUnlessTheConfigHandlesIt(): void
    {
        $dir = $this->scratchDir();
        // the configs live in the scratch directory, their paths made absolute
        $config = \str_replace(['../../../vendor/', '../Suites/example/'], [self::ROOT . '/vendor/', self::EXAMPLE . '/'], (string) \file_get_contents('tests/Fixtures/Migrate/migrate.xml'));
        $with = static fn(string $handlers): string => \str_replace('</psalm>', "    <issueHandlers>\n        {$handlers}\n    </issueHandlers>\n</psalm>", $config);
        \file_put_contents($dir . '/other-handler.xml', $with('<MixedAssignment errorLevel="info"/>'));
        \file_put_contents($dir . '/own-handler.xml', $with('<ClassMustBeFinal errorLevel="error"/>'));
        \mkdir($dir . '/phpt');

        foreach (['Other' => 'other-handler', 'Own' => 'own-handler'] as $name => $file) {
            \file_put_contents($dir . '/phpt/' . $name . '.phpt', "--ARGS--\n--config={$dir}/{$file}.xml\n--FILE--\n<?php\n--EXPECT--\n");
        }

        [$exitCode, $out] = self::cli(['migrate', $dir . '/phpt', $dir . '/suite']);

        self::assertSame(0, $exitCode, $out);
        $other = (string) \file_get_contents($dir . '/suite-other-handler/psalm.xml');
        $own = (string) \file_get_contents($dir . '/suite-own-handler/psalm.xml');
        self::assertStringContainsString('<MixedAssignment errorLevel="info"/>', $other);
        self::assertStringContainsString('<ClassMustBeFinal errorLevel="suppress"/>', $other);
        self::assertStringContainsString('<ClassMustBeFinal errorLevel="error"/>', $own);
        self::assertStringNotContainsString('<ClassMustBeFinal errorLevel="suppress"/>', $own);
        self::assertStringContainsString("These keep the ClassMustBeFinal handler their config sets: {$dir}/suite-own-handler\n", $out);
    }

    public function testIdenticalExpectationsTakeTheIssuesTheyMatchTogether(): void
    {
        $dir = $this->scratchDir();
        \mkdir($dir . '/phpt');
        $twice = "--EXPECTF--\nExampleForbiddenCall on line %d: example_forbidden() must not be called\nExampleForbiddenCall on line %d: example_forbidden() must not be called\n";
        \file_put_contents($dir . '/phpt/TwoLines.phpt', "--FILE--\n<?php\n\$_ = example_forbidden();\n\$_ = example_forbidden();\n" . $twice);
        \file_put_contents($dir . '/phpt/OneLine.phpt', "--FILE--\n<?php\n\$_ = example_forbidden(); \$_ = example_forbidden();\n" . $twice);
        \file_put_contents($dir . '/phpt/ThreeOfTwo.phpt', "--FILE--\n<?php\n\$_ = example_forbidden();\n\$_ = example_forbidden();\n\$_ = example_forbidden();\n" . $twice . "ExampleForbiddenCall on line 5: example_forbidden() must not be called\n");

        [$exitCode, $out] = self::cli(['migrate', '--config=tests/Fixtures/Migrate/migrate.xml', $dir . '/phpt', $dir . '/suite']);

        self::assertSame(0, $exitCode, $out);
        self::assertStringContainsString("Migrated 3 fixtures into 1 suites: {$dir}/suite\n", $out);
        $marker = '// error: ExampleForbiddenCall "example_forbidden() must not be called"';
        self::assertSame("<?php\n\$_ = example_forbidden(); {$marker}\n\$_ = example_forbidden(); {$marker}\n", \file_get_contents($dir . '/suite/fixtures/TwoLines.php'));
        self::assertSame("<?php\n\$_ = example_forbidden(); \$_ = example_forbidden(); // error: ExampleForbiddenCall \"example_forbidden() must not be called\", ExampleForbiddenCall \"example_forbidden() must not be called\"\n", \file_get_contents($dir . '/suite/fixtures/OneLine.php'));
        // the fixed-line expectation takes the issue on its line first, the group the other two
        self::assertSame("<?php\n\$_ = example_forbidden(); {$marker}\n\$_ = example_forbidden(); {$marker}\n\$_ = example_forbidden(); {$marker}\n", \file_get_contents($dir . '/suite/fixtures/ThreeOfTwo.php'));

        [$exitCode, $out] = self::cli(['run', $dir . '/suite']);

        self::assertSame(0, $exitCode, $out);
    }

    public function testOnLineAnyExpectationsAreOneExactMatchingWithTheFixedOnes(): void
    {
        $dir = $this->scratchDir();
        \mkdir($dir . '/phpt');
        // Opus: 0.4 paired `ggg` with line 5; pairing it with line 3 also matches every row, with other markers
        \file_put_contents($dir . '/phpt/Swap.phpt', "--FILE--\n<?php\nhhh(); ggg();\n// gap\nggg(); hhh();\n--EXPECTF--\nUndefinedFunction on line %d: Function hhh does not exist%s\nUndefinedFunction on line 3: %s\nUndefinedFunction on line %d: Function ggg does not exist%s\nUndefinedFunction on line 5: %s\n");
        // Astra: the fixed row must not take the issue only the `%d` row matches
        \file_put_contents($dir . '/phpt/SameLine.phpt', "--FILE--\n<?php\n\$_ = [example_zero(), example_forbidden()];\n--EXPECTF--\nExampleForbiddenCall on line %d: 0\nExampleForbiddenCall on line 3: %s\n");
        // any %r: a condition on another row's group, a lookaround, ...
        \file_put_contents($dir . '/phpt/Raw.phpt', "--FILE--\n<?php\n\$_ = example_forbidden();\n--EXPECTF--\nExampleForbiddenCall on line %d: %rexample_forbidden.*%r\n");
        // PHPUnit pairs %r before it reads %%: this holds the raw section `(?<=%)foo%`
        \file_put_contents($dir . '/phpt/Percent.phpt', "--FILE--\n<?php\n/**\n * @psalm-pure\n * @param 'a' \$s\n */\nfunction percent_raw(string \$s): int { return 0; }\n\$_ = percent_raw('%foo%');\n--EXPECTF--\nInvalidArgument on line %d: Argument 1 of percent_raw expects 'a', but '%%r(?<=%)foo%%r' provided\n");
        // Astra: a lookbehind matches in the whole output but not on one message
        \file_put_contents($dir . '/phpt/Lookbehind.phpt', "--FILE--\n<?php\n\$_ = example_forbidden();\n--EXPECTF--\nExampleForbiddenCall on line %d: %r(?<=: )example_forbidden.*%r\n");

        [$exitCode, $out] = self::cli(['migrate', '--config=tests/Fixtures/Migrate/migrate.xml', $dir . '/phpt', $dir . '/suite']);

        self::assertSame(0, $exitCode, $out);
        self::assertStringContainsString("Migrated 1 fixtures into 1 suites: {$dir}/suite\n", $out);
        self::assertStringContainsString("Not migrated, an issue `on line %d` that more than one issue of the original run matches (1):\n  Swap.phpt", $out);
        // PHPUnit 11 builds the whole pattern so that the lookbehind already fails the original run
        self::assertMatchesRegularExpression("/Not migrated, (an issue `on line %d` in a fixture whose expectations use %r, which cannot be matched to one issue on its own|the original .phpt does not pass in 0.4 mode.*) \\(\\d\\):\n  Lookbehind.phpt\n/", $out);
        self::assertMatchesRegularExpression("/Not migrated, (an issue `on line %d` in a fixture whose expectations use %r, which cannot be matched to one issue on its own|the original .phpt does not pass in 0.4 mode.*) \\(\\d\\):\n(  Lookbehind.phpt\n)?(  Percent.phpt\n)?  Raw.phpt\n/", $out);
        // PHPUnit 11 has no %r: there `%%r` is a literal and the original run fails
        self::assertMatchesRegularExpression(
            \version_compare(\PHPUnit\Runner\Version::id(), '12', '>=')
                ? "/Not migrated, an issue `on line %d` in a fixture whose expectations use %r, which cannot be matched to one issue on its own \\(\\d\\):\n(  Lookbehind.phpt\n)?  Percent.phpt\n/"
                : "/Not migrated, the original .phpt does not pass in 0.4 mode.* \\(\\d\\):\n(  Lookbehind.phpt\n)?  Percent.phpt\n/",
            $out,
        );
        self::assertFileDoesNotExist($dir . '/suite/fixtures/Percent.php');
        self::assertFileDoesNotExist($dir . '/suite/fixtures/Raw.php');
        self::assertSame("<?php\n\$_ = [example_zero(), example_forbidden()]; // error: ExampleForbiddenCall \"0\", ExampleForbiddenCall\n", \file_get_contents($dir . '/suite/fixtures/SameLine.php'));

        [$exitCode, $out] = self::cli(['run', $dir . '/suite']);

        self::assertSame(0, $exitCode, $out);
    }

    public function testAnUnanalysedCallRejectsOnlyItsFixture(): void
    {
        $dir = $this->scratchDir();
        \mkdir($dir . '/phpt');
        \file_put_contents($dir . '/phpt/Good.phpt', "--FILE--\n<?php\n\$x = example_answer();\n/** @psalm-check-type-exact \$x = 42 */\n--EXPECT--\n");
        // Psalm checks the tag of `exit;`, but nothing after `exit;` is analysed
        \file_put_contents($dir . '/phpt/Exit.phpt', "--FILE--\n<?php\n\$y = example_answer();\n/** @psalm-check-type-exact \$y = 42 */\nexit;\n--EXPECT--\n");

        [$exitCode, $out] = self::cli(['migrate', '--config=tests/Fixtures/Migrate/migrate.xml', $dir . '/phpt', $dir . '/suite']);

        self::assertSame(0, $exitCode, $out);
        self::assertStringContainsString("Migrated 1 fixtures into 1 suites: {$dir}/suite\nConverted @psalm-check-type into assertType() in 1 of them.", $out);
        self::assertStringContainsString("Not migrated, converted @psalm-check-type: the assertType() call was never analysed in the suite (1):\n  Exit.phpt\n", $out);
        self::assertStringContainsString("\$x = example_answer();\nassertType('42', \$x);", (string) \file_get_contents($dir . '/suite/fixtures/Good.php'));
    }

    public function testAnUncheckedDeclarationProviderTakesItsDependentAlong(): void
    {
        $dir = $this->scratchDir();
        \mkdir($dir . '/phpt');
        // the call lands after the return, where nothing is analysed: A is unchecked and goes
        \file_put_contents($dir . '/phpt/A.phpt', "--FILE--\n<?php\nfinal class Answers { public const N = 42; }\nfunction a(): void\n{\n    \$x = example_answer();\n    echo \$x;\n    return;\n    /** @psalm-check-type-exact \$x = 42 */\n}\n--EXPECT--\n");
        // no tag, but it uses Answers
        \file_put_contents($dir . '/phpt/B.phpt', "--FILE--\n<?php\n\$_ = example_forbidden();\necho Answers::N;\n--EXPECT--\nExampleForbiddenCall on line 3: example_forbidden() must not be called\n");

        [$exitCode, $out] = self::cli(['migrate', '--config=tests/Fixtures/Migrate/migrate.xml', $dir . '/phpt', $dir . '/suite']);

        self::assertSame(0, $exitCode, $out);
        self::assertStringContainsString("Migrated 0 fixtures into 0 suites: \n", $out);
        self::assertStringContainsString("Not migrated, converted @psalm-check-type: the assertType() call was never analysed in the suite (1):\n  A.phpt\n", $out);
        self::assertStringContainsString("Not migrated, the fixture gets worse once the fixtures left out are gone (it used their declarations) (1):\n  B.phpt\n", $out);
    }

    public function testAFixtureEditedDuringVerificationIsNeitherCountedNorRemoved(): void
    {
        $dir = $this->scratchDir();
        \mkdir($dir . '/phpt');
        \file_put_contents($dir . '/phpt/Good.phpt', "--FILE--\n<?php\n\$x = example_answer();\n/** @psalm-check-type-exact \$x = 42 */\n--EXPECT--\n");
        // once Psalm has analysed the converted suite, the wrapper turns assertType('42' into assertType('43'
        \putenv('TAMPER=edit-after');

        [$exitCode, $out] = self::cli(['migrate', '--config=tests/Fixtures/Migrate/migrate.xml', '--psalm=tests/bin/psalm-tampering', $dir . '/phpt', $dir . '/suite']);

        self::assertSame(0, $exitCode, $out);
        self::assertStringContainsString('Converted @psalm-check-type into assertType() in 0 of them.', $out);
        self::assertStringContainsString("Not migrated, the fixture changed after migrate wrote it, so it is left as it is and not counted (1):\n  Good.phpt\n", $out);
        self::assertStringContainsString("assertType('43'", (string) \file_get_contents($dir . '/suite/fixtures/Good.php'));
    }

    public function testOnlyTheEditedOfTwoConversionsIsLeftAsItIs(): void
    {
        $dir = $this->scratchDir();
        \mkdir($dir . '/phpt');
        \file_put_contents($dir . '/phpt/A.phpt', "--FILE--\n<?php\n\$x = example_answer();\n/** @psalm-check-type-exact \$x = 42 */\n--EXPECT--\n");
        \file_put_contents($dir . '/phpt/B.phpt', "--FILE--\n<?php\n\$y = 'b';\n/** @psalm-check-type-exact \$y = 'b' */\n--EXPECT--\n");
        // the converted run edits A only: B's assertType() is of 'b'
        \putenv('TAMPER=edit-after');

        [$exitCode, $out] = self::cli(['migrate', '--config=tests/Fixtures/Migrate/migrate.xml', '--psalm=tests/bin/psalm-tampering', $dir . '/phpt', $dir . '/suite']);

        self::assertSame(0, $exitCode, $out);
        self::assertStringContainsString("Not migrated, the fixture changed after migrate wrote it, so it is left as it is and not counted (1):\n  A.phpt\n", $out);
        self::assertMatchesRegularExpression('~Not migrated, converted @psalm-check-type could not be verified: \S*fixtures/A.php changed while Psalm analysed the suite \\(1\\):\n  B.phpt\n~', $out);
        self::assertFileExists($dir . '/suite/fixtures/A.php');
        self::assertFileDoesNotExist($dir . '/suite/fixtures/B.php');
        self::assertFileExists($dir . '/suite/psalm.xml');
    }

    public function testAnOrdinaryFixtureEditedDuringVerificationIsNotCounted(): void
    {
        $dir = $this->scratchDir();
        \mkdir($dir . '/phpt');
        \file_put_contents($dir . '/phpt/Good.phpt', "--FILE--\n<?php\n\$x = example_answer();\n/** @psalm-check-type-exact \$x = 42 */\n--EXPECT--\n");
        // the baseline run edits this one: its comment holds what the wrapper rewrites
        \file_put_contents($dir . '/phpt/Plain.phpt', "--FILE--\n<?php\n// assertType('42'\n\$_ = example_forbidden();\n--EXPECT--\nExampleForbiddenCall on line 4: example_forbidden() must not be called\n");
        \putenv('TAMPER=edit-after');

        [$exitCode, $out] = self::cli(['migrate', '--config=tests/Fixtures/Migrate/migrate.xml', '--psalm=tests/bin/psalm-tampering', $dir . '/phpt', $dir . '/suite']);

        self::assertSame(0, $exitCode, $out);
        self::assertStringContainsString('Migrated 0 fixtures', $out);
        self::assertStringContainsString("Not migrated, the fixture changed after migrate wrote it, so it is left as it is and not counted (1):\n  Plain.phpt\n", $out);
        self::assertFileExists($dir . '/suite/fixtures/Plain.php');
        self::assertFileExists($dir . '/suite/psalm.xml');
    }

    public function testASuiteConfigEditedDuringVerificationStays(): void
    {
        $dir = $this->scratchDir();
        \mkdir($dir . '/phpt');
        \file_put_contents($dir . '/phpt/Good.phpt', "--FILE--\n<?php\n\$x = example_answer();\n/** @psalm-check-type-exact \$x = 42 */\n--EXPECT--\n");
        \putenv('TAMPER=edit-config');

        [$exitCode, $out] = self::cli(['migrate', '--config=tests/Fixtures/Migrate/migrate.xml', '--psalm=tests/bin/psalm-tampering', $dir . '/phpt', $dir . '/suite']);

        self::assertSame(0, $exitCode, $out);
        self::assertStringContainsString('Migrated 0 fixtures', $out);
        self::assertStringContainsString('<!-- edited -->', (string) @\file_get_contents($dir . '/suite/psalm.xml'));
    }

    public function testAnOnLineAnyExpectationBesideAFixedOneOfItsTypeTakesTheOtherIssue(): void
    {
        $dir = $this->scratchDir();
        \mkdir($dir . '/phpt');
        \file_put_contents($dir . '/phpt/Shared.phpt', "--FILE--\n<?php\n\$_ = example_forbidden();\n\$_ = example_forbidden();\n--EXPECTF--\nExampleForbiddenCall on line %d: example_forbidden() must not be called\nExampleForbiddenCall on line 4: example_forbidden() must not be called\n");

        [$exitCode, $out] = self::cli(['migrate', '--config=tests/Fixtures/Migrate/migrate.xml', $dir . '/phpt', $dir . '/suite']);

        // every row matched to a distinct issue: the fixed row takes line 4, so the %d row is line 3
        self::assertSame(0, $exitCode, $out);
        self::assertStringContainsString('Migrated 1 fixtures', $out);
        self::assertSame(0, self::cli(['run', $dir . '/suite'])[0]);
    }

    public function testAMentionOfTheTagOutsideADocblockIsNoConversion(): void
    {
        $dir = $this->scratchDir();
        \mkdir($dir . '/alone');
        $mention = "--FILE--\n<?php\n// @psalm-check-type is not a tag here\necho '@psalm-check-type';\n\$_ = example_forbidden();\n--EXPECT--\nExampleForbiddenCall on line 5: example_forbidden() must not be called\n";
        \file_put_contents($dir . '/alone/Mention.phpt', $mention);

        [$exitCode, $out] = self::cli(['migrate', '--config=tests/Fixtures/Migrate/migrate.xml', $dir . '/alone', $dir . '/suite-alone']);

        self::assertSame(0, $exitCode, $out);
        self::assertStringContainsString("Migrated 1 fixtures into 1 suites: {$dir}/suite-alone\nConverted @psalm-check-type into assertType() in 0 of them.\n", $out);

        \mkdir($dir . '/beside');
        \file_put_contents($dir . '/beside/Mention.phpt', $mention);
        \file_put_contents($dir . '/beside/Good.phpt', "--FILE--\n<?php\n\$x = example_answer();\n/** @psalm-check-type-exact \$x = 42 */\n--EXPECT--\n");

        [$exitCode, $out] = self::cli(['migrate', '--config=tests/Fixtures/Migrate/migrate.xml', $dir . '/beside', $dir . '/suite-beside']);

        self::assertSame(0, $exitCode, $out);
        self::assertStringContainsString("Migrated 2 fixtures into 1 suites: {$dir}/suite-beside\nConverted @psalm-check-type into assertType() in 1 of them.\n", $out);
        self::assertStringContainsString("echo '@psalm-check-type';", (string) \file_get_contents($dir . '/suite-beside/fixtures/Mention.php'));
    }

    public function testAFixtureThatUsedADeclarationOfARemovedOneGoesToo(): void
    {
        $dir = $this->scratchDir();
        \mkdir($dir . '/phpt');
        // A's non-exact tag fails as assertType(), so A goes; B then has no Answers class
        \file_put_contents($dir . '/phpt/A.phpt', "--FILE--\n<?php\nfinal class Answers { public const N = 42; }\n\$a = example_answer();\n/** @psalm-check-type \$a = int */\n--EXPECT--\n");
        \file_put_contents($dir . '/phpt/B.phpt', "--FILE--\n<?php\n\$b = Answers::N;\n/** @psalm-check-type-exact \$b = 42 */\n--EXPECT--\n");

        [$exitCode, $out] = self::cli(['migrate', '--config=tests/Fixtures/Migrate/migrate.xml', $dir . '/phpt', $dir . '/suite']);

        self::assertSame(0, $exitCode, $out);
        self::assertStringContainsString("Migrated 0 fixtures into 0 suites: \nConverted @psalm-check-type into assertType() in 0 of them.", $out);
        self::assertStringContainsString("Not migrated, non-exact @psalm-check-type: the strict assertType() gives another verdict (1):\n  A.phpt", $out);
        self::assertStringContainsString("Not migrated, converted @psalm-check-type-exact: assertType() gives another verdict in the suite run (1):\n  B.phpt", $out);
        self::assertDirectoryDoesNotExist($dir . '/suite');
    }

    public function testAnUncheckedVerificationRunConvertsNothing(): void
    {
        $dir = $this->scratchDir();
        \mkdir($dir . '/phpt');
        \file_put_contents($dir . '/plain.xml', \sprintf('<?xml version="1.0"?><psalm errorLevel="1" findUnusedCode="false"><projectFiles><directory name="phpt"/></projectFiles><stubs><file name="%s/support/functions.php"/></stubs></psalm>', self::EXAMPLE));
        \file_put_contents($dir . '/phpt/A.phpt', "--FILE--\n<?php\n\$a = example_answer();\n/** @psalm-check-type-exact \$a = int */\n--EXPECT--\n");

        [$exitCode, $out] = self::cli(['migrate', '--config=' . $dir . '/plain.xml', $dir . '/phpt', $dir . '/suite']);

        self::assertSame(0, $exitCode, $out);
        self::assertStringContainsString("Not migrated, converted @psalm-check-type could not be verified: the suite run left it unchecked: psalm.xml lists no <pluginClass>, so no plugin is under test. (1):\n  A.phpt", $out);
        self::assertFileDoesNotExist($dir . '/suite/fixtures/A.php');
    }

    public function testTaintAnalysisBecomesATaintSuite(): void
    {
        $dir = $this->scratchDir();
        \mkdir($dir . '/phpt');
        \file_put_contents($dir . '/phpt/Echo.phpt', "--ARGS--\n--taint-analysis\n--FILE--\n<?php\necho example_input();\n--EXPECTF--\nTaintedHtml on line %d: Detected tainted HTML\nTaintedTextWithQuotes on line %d: Detected tainted text with possible quotes\n");
        \file_put_contents($dir . '/phpt/Plain.phpt', "--FILE--\n<?php\n\$_ = example_forbidden();\n--EXPECT--\nExampleForbiddenCall on line 3: example_forbidden() must not be called\n");

        [$exitCode, $out] = self::cli(['migrate', '--config=tests/Fixtures/Migrate/migrate.xml', $dir . '/phpt', $dir . '/suite']);

        self::assertSame(0, $exitCode, $out);
        self::assertStringContainsString("Migrated 2 fixtures into 2 suites: {$dir}/suite, {$dir}/suite-taint\n", $out);
        self::assertStringContainsString("The psalm.xml files written suppress ClassMustBeFinal and set hideExternalErrors=\"true\"", $out);
        self::assertSame("<?php\necho example_input(); // error: TaintedHtml \"Detected tainted HTML\", TaintedTextWithQuotes \"Detected tainted text with possible quotes\"\n", \file_get_contents($dir . '/suite-taint/fixtures/Echo.php'));

        $taint = (string) \file_get_contents($dir . '/suite-taint/psalm.xml');
        $plain = (string) \file_get_contents($dir . '/suite/psalm.xml');

        self::assertStringContainsString('runTaintAnalysis="true"', $taint);
        // Without --taint-analysis 0.4 ran what the config says (Psalm 7 runs it by default): so does the suite.
        self::assertStringNotContainsString('runTaintAnalysis', $plain);

        foreach ([$taint, $plain] as $config) {
            self::assertStringContainsString('hideExternalErrors="true"', $config);
            self::assertStringContainsString("<issueHandlers>\n        <ClassMustBeFinal errorLevel=\"suppress\"/>\n    </issueHandlers>", $config);
        }

        [$exitCode, $out] = self::cli(['run', $dir . '/suite-taint', $dir . '/suite']);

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
