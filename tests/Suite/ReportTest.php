<?php

declare(strict_types=1);

namespace AliesDev\PsalmTester\Tests\Suite;

use AliesDev\PsalmTester\Suite\Evidence;
use AliesDev\PsalmTester\Suite\Report;
use AliesDev\PsalmTester\Suite\ReportedIssue;
use AliesDev\PsalmTester\Suite\Suite;
use AliesDev\PsalmTester\Suite\Verifier;

final class ReportTest extends SuiteTestCase
{
    public function testAMultilineMessageOutsideTheSuitesFilesTakesOneLineOfText(): void
    {
        $dir = $this->scratchDir();
        \mkdir($dir . '/fixtures');
        \file_put_contents($dir . '/psalm.xml', '<psalm><plugins><pluginClass class="Example\Plugin"/></plugins></psalm>');
        \file_put_contents($dir . '/fixtures/A.php', "<?php\nfoo(); // error: UndefinedFunction\n");
        $suite = Suite::load($dir);
        $verifier = new Verifier($dir);
        $evidence = new Evidence(null, [
            new ReportedIssue($suite->fixtures[0], 2, 1, 'UndefinedFunction', 'Function foo does not exist', true),
            // Å is C3 85 in UTF-8; 85 is NEL, which a byte-mode \R takes for a line break
            new ReportedIssue($dir . '/lib/Å.php', 3, 1, 'ExampleDiagnostic', "first line\n  second line\r\n  third line", true),
        ], '', ['Example\Plugin'], \array_fill_keys($suite->fixtures, true));
        $report = new Report($verifier, [['result' => $verifier->verify($suite, $evidence, $suite->snapshot(), []), 'display' => null]]);

        self::assertStringContainsString("  FAIL       suite: Error outside the suite's files: lib/Å.php:3: ExampleDiagnostic: first line second line third line\n", $report->text());
        self::assertStringContainsString('first line\n  second line\r\n  third line', $report->json());
    }

    public function testVerboseListsEveryInfoOutsideTheSuitesFiles(): void
    {
        $dir = $this->scratchDir();
        \mkdir($dir . '/fixtures');
        \file_put_contents($dir . '/psalm.xml', '<psalm><plugins><pluginClass class="Example\Plugin"/></plugins></psalm>');
        \file_put_contents($dir . '/fixtures/A.php', "<?php\nfoo(); // error: UndefinedFunction\n");
        $suite = Suite::load($dir);
        $verifier = new Verifier($dir);
        $evidence = new Evidence(null, [
            new ReportedIssue($suite->fixtures[0], 2, 1, 'UndefinedFunction', 'Function foo does not exist', true),
            new ReportedIssue($dir . '/vendor/acme/lib/B.php', 3, 1, 'MixedAssignment', 'Unable to determine the type of $a', false),
            new ReportedIssue($dir . '/vendor/acme/lib/C.php', 7, 1, 'MixedAssignment', "Unable to determine\n  the type of \$b", false),
        ], '', ['Example\Plugin'], \array_fill_keys($suite->fixtures, true));
        $report = new Report($verifier, [['result' => $verifier->verify($suite, $evidence, $suite->snapshot(), []), 'display' => null]]);

        self::assertStringContainsString("  note       2 infos that do not affect the verdict (MixedAssignment 2); --verbose lists them.\n", $report->text());
        self::assertStringContainsString(
            "  note       Info outside the suite's files: vendor/acme/lib/B.php:3: MixedAssignment: Unable to determine the type of \$a\n"
            . "  note       Info outside the suite's files: vendor/acme/lib/C.php:7: MixedAssignment: Unable to determine the type of \$b\n",
            $report->text(true),
        );
    }

    public function testTheJsonReportListsEveryIssueAndStructuredReasons(): void
    {
        $dir = $this->scratchDir();
        \mkdir($dir . '/fixtures');
        \file_put_contents($dir . '/psalm.xml', '<psalm><plugins><pluginClass class="Example\Plugin"/></plugins></psalm>');
        \file_put_contents($dir . '/fixtures/A.php', "<?php\nfoo(); // error: UndefinedFunction\n\\Psalm\\Testing\\assertType('int', \$x);\nbar();\n");
        $suite = Suite::load($dir);
        $file = $suite->fixtures[0];
        $verifier = new Verifier($dir);
        $evidence = new Evidence(null, [
            new ReportedIssue($file, 2, 1, 'UndefinedFunction', 'Function foo does not exist', true),
            new ReportedIssue($file, 4, 1, 'UndefinedFunction', 'Function bar does not exist', true),
            new ReportedIssue($dir . '/lib/B.php', 3, 5, 'MixedAssignment', 'Unable to determine the type', false),
        ], '', ['Example\Plugin'], [$file => true], [$file => [\strpos((string) \file_get_contents($file), '\\Psalm') => [
            ['expected' => 'int', 'actual' => 'string', 'verdict' => 'different', 'reason' => null, 'bless' => 'string', 'line' => 3],
        ]]]);
        $report = new Report($verifier, [['result' => $verifier->verify($suite, $evidence, $suite->snapshot(), []), 'display' => null]]);
        /** @var array{version: int, suites: list<array{issues: list<array<string, mixed>>, files: list<array{details: list<array<string, mixed>>}>}>} $json */
        $json = \json_decode($report->json(), true, flags: \JSON_THROW_ON_ERROR);

        self::assertSame(Report::JSON_VERSION, $json['version']);
        self::assertSame([
            ['file' => 'fixtures/A.php', 'line' => 2, 'column' => 1, 'severity' => 'error', 'type' => 'UndefinedFunction', 'message' => 'Function foo does not exist', 'match' => 'marker'],
            ['file' => 'fixtures/A.php', 'line' => 4, 'column' => 1, 'severity' => 'error', 'type' => 'UndefinedFunction', 'message' => 'Function bar does not exist', 'match' => 'unexpected'],
            ['file' => 'lib/B.php', 'line' => 3, 'column' => 5, 'severity' => 'info', 'type' => 'MixedAssignment', 'message' => 'Unable to determine the type', 'match' => 'outside'],
        ], $json['suites'][0]['issues']);
        self::assertSame([
            ['file' => 'fixtures/A.php', 'kind' => 'assert_type', 'line' => 3, 'message' => 'fixtures/A.php:3: assertType(): expected int, actual string.', 'verdict' => 'different', 'expected' => 'int', 'actual' => 'string'],
            ['file' => 'fixtures/A.php', 'kind' => 'unexpected_issue', 'line' => 4, 'message' => 'fixtures/A.php:4: unexpected UndefinedFunction: Function bar does not exist', 'column' => 1, 'type' => 'UndefinedFunction', 'issue_message' => 'Function bar does not exist'],
        ], $json['suites'][0]['files'][0]['details']);
    }

    public function testNativeBackslashPathsGroupByPackageAndDirectory(): void
    {
        $verifier = new Verifier('C:\repo', '\\');

        self::assertSame('vendor/acme/pkg/src/A.php', $verifier->relative('C:\repo\vendor\acme\pkg\src\A.php'));
        self::assertSame('vendor/acme/pkg', Report::place($verifier->relative('C:\repo\vendor\acme\pkg\src\A.php')));
        self::assertSame('vendor/acme/pkg', Report::place($verifier->relative('C:\repo\vendor\acme\pkg\lib\Deep\B.php')));
        self::assertSame('app', Report::place($verifier->relative('C:\repo\app\Models\User.php')));
        self::assertSame('D:/other/lib', Report::place($verifier->relative('D:\other\lib\C.php')));
    }
}
