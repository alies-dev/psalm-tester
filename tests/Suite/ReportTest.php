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
