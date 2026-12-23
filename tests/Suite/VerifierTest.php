<?php

declare(strict_types=1);

namespace AliesDev\PsalmTester\Tests\Suite;

use AliesDev\PsalmTester\Suite\Evidence;
use AliesDev\PsalmTester\Suite\ReportedIssue;
use AliesDev\PsalmTester\Suite\SourceIndex;
use AliesDev\PsalmTester\Suite\Suite;
use AliesDev\PsalmTester\Suite\Verdict;
use AliesDev\PsalmTester\Suite\Verifier;

final class VerifierTest extends SuiteTestCase
{
    public function testEveryMarkerTakesADistinctIssueAndUnexpectedInfosDoNotFail(): void
    {
        $suite = $this->suite("<?php\n// error: InvalidArgument\n// error: InvalidArgument \"string\"\nfoo(1.0, 'a');\n");
        $file = $suite->fixtures[0];

        $result = (new Verifier($suite->directory))->verify($suite, $this->evidence($suite, [
            new ReportedIssue($file, 4, 1, 'InvalidArgument', 'Argument 2 expects int, string given', true),
            new ReportedIssue($file, 4, 5, 'InvalidArgument', 'Argument 1 expects int, float given', true),
            new ReportedIssue($file, 4, 1, 'MixedAssignment', 'Unable to determine the type', false),
        ]), $suite->snapshot(), []);

        self::assertSame(Verdict::Pass, $result->verdict(), \implode("\n", $result->files[$file]->failures));
        self::assertSame(['fixtures/A.php:4: unexpected info (does not fail) MixedAssignment: Unable to determine the type'], $result->files[$file]->notes);
    }

    public function testAnErrorOutsideTheSuitesFilesFailsTheSuite(): void
    {
        $suite = $this->suite("<?php\nfoo(); // error: UndefinedFunction\n");

        $result = (new Verifier($suite->directory))->verify($suite, $this->evidence($suite, [
            new ReportedIssue($suite->fixtures[0], 2, 1, 'UndefinedFunction', 'Function foo does not exist', true),
            new ReportedIssue($suite->config, 1, 1, 'ConfigIssue', 'Unknown attribute', true),
        ]), $suite->snapshot(), []);

        self::assertSame(Verdict::Fail, $result->verdict());
        self::assertSame('Unexpected error outside the suite\'s files: psalm.xml:1: ConfigIssue: Unknown attribute', $result->problems[0]['message']);
    }

    public function testASkippedFixtureThatWasAnalysedFailsTheSuite(): void
    {
        $suite = $this->suite("<?php\n// psalm-tester: requires acme/missing\nfoo(); // error: UndefinedFunction\n");
        $file = $suite->fixtures[0];

        $result = (new Verifier($suite->directory))->verify($suite, $this->evidence($suite, []), $suite->snapshot(), [], [$file => ['reason' => 'requires acme/missing, which is not installed', 'line' => 2]]);

        self::assertSame(Verdict::Skipped, $result->files[$file]->verdict());
        self::assertContains(
            ['verdict' => Verdict::Fail, 'message' => 'fixtures/A.php is skipped (requires acme/missing, which is not installed), yet Psalm analysed it.'],
            $result->problems,
        );
    }

    public function testAWholeSuiteKindOnASkippedFixtureOfAScopedRunFailsTheSuite(): void
    {
        $suite = $this->suite("<?php\n// psalm-tester: requires acme/missing\nfinal class A {}\n");
        $skipped = $suite->fixtures[0];
        \file_put_contents($suite->directory . '/fixtures/B.php', "<?php\nfoo(); // error: UndefinedFunction\n");
        $suite = Suite::load($suite->directory);
        $scoped = $suite->scoped($suite->fixtures);
        $control = $suite->directory . '/fixtures/B.php';
        // a scoped run leaves UnusedClass to the whole suite, but none may come from a skipped fixture
        $evidence = new Evidence(null, [
            new ReportedIssue($skipped, 3, 1, 'UnusedClass', 'Class A is never used', true),
            new ReportedIssue($control, 2, 1, 'UndefinedFunction', 'Function foo does not exist', true),
        ], '', ['Example\Plugin'], [$control => true]);

        $result = (new Verifier($suite->directory))->verify($scoped, $evidence, $scoped->snapshot(), [], [$skipped => ['reason' => 'requires acme/missing, which is not installed', 'line' => 2]]);

        self::assertContains(
            ['verdict' => Verdict::Fail, 'message' => 'fixtures/A.php is skipped (requires acme/missing, which is not installed), yet Psalm analysed it.'],
            $result->problems,
        );
    }

    public function testAnUnconfirmedCallInASkippedFixtureFailsTheSuite(): void
    {
        $suite = $this->suite("<?php\n// psalm-tester: requires acme/missing\n\\Psalm\\Testing\\assertType('int', 1);\n");
        $file = $suite->fixtures[0];
        $offset = SourceIndex::fromContents((string) \file_get_contents($file))->sites[0]['offset'];
        // analysed in a recording pass whose witness was dropped: no completion, witness or issue
        $evidence = new Evidence(null, [], '', ['Example\Plugin'], [], [], [], [$file => [$offset => true]]);

        $result = (new Verifier($suite->directory))->verify($suite, $evidence, $suite->snapshot(), [], [$file => ['reason' => 'requires acme/missing, which is not installed', 'line' => 2]]);

        self::assertContains(
            ['verdict' => Verdict::Fail, 'message' => 'fixtures/A.php is skipped (requires acme/missing, which is not installed), yet Psalm analysed it.'],
            $result->problems,
        );
    }

    public function testAScopedRunLeavesWholeSuiteKindsAndOtherFilesUnchecked(): void
    {
        $suite = $this->suite("<?php\nfinal class A {} // error: UnusedClass\nfoo(); // error: UndefinedFunction\n");
        \file_put_contents($suite->directory . '/fixtures/B.php', "<?php\n");
        $suite = Suite::load($suite->directory);
        $file = $suite->directory . '/fixtures/A.php';
        $scoped = $suite->scoped([$file]);

        $result = (new Verifier($suite->directory))->verify($scoped, $this->evidence($scoped, [
            new ReportedIssue($file, 2, 1, 'UnusedClass', 'Class A is never used', true),
            new ReportedIssue($file, 2, 1, 'ClassMustBeFinal', 'Class A is never extended', true),
            new ReportedIssue($file, 3, 1, 'UndefinedFunction', 'Function foo does not exist', true),
            new ReportedIssue($suite->directory . '/vendor/x.php', 1, 1, 'MixedAssignment', 'Unable to determine the type', true),
        ]), $scoped->snapshot(), []);

        self::assertSame([$file], \array_keys($result->files));
        self::assertSame(['fixtures/A.php:2: expected UnusedClass, a kind of issue that needs the whole suite: run it with --whole-suite.'], $result->files[$file]->unchecked);
        self::assertSame([], $result->files[$file]->failures);
        self::assertSame([], $result->problems);
        self::assertSame([
            '2 issues of kinds that need the whole suite (ClassMustBeFinal 1, UnusedClass 1)',
            '1 issue outside the selected fixtures and support/ (first: vendor/x.php:1: MixedAssignment: Unable to determine the type)',
        ], $result->notChecked);
        self::assertSame(Verdict::Unchecked, $result->verdict());
    }

    public function testAPolicyFailsTheWholeSuiteAndIsNotCheckedInAScopedRun(): void
    {
        $suite = $this->suite("<?php\n");
        $file = $suite->fixtures[0];
        \file_put_contents($suite->directory . '/fixtures/B.php', "<?php\nfoo(); // error: UndefinedFunction\n");
        $suite = Suite::load($suite->directory);
        $policy = 'Type coverage 66.66% is below the minimum of 80.00% (minTypeCoverage).';
        $evidence = static fn(Suite $suite): Evidence => new Evidence(null, [new ReportedIssue($suite->directory . '/fixtures/B.php', 2, 1, 'UndefinedFunction', 'Function foo does not exist', true)], '', ['Example\Plugin'], \array_fill_keys($suite->fixtures, true), [], ["Psalm exited with code 2 without reporting an error.\n(no stderr)"], [], [$policy]);

        $whole = (new Verifier($suite->directory))->verify($suite, $evidence($suite), $suite->snapshot(), []);
        $scoped = $suite->scoped([$file]);
        // B is the control the scoped run leaves out
        $result = (new Verifier($suite->directory))->verify($scoped, $evidence($scoped), $scoped->snapshot(), [], [], true);

        self::assertContains(['verdict' => Verdict::Fail, 'message' => $policy], $whole->problems);
        self::assertContains('a policy about the whole project: ' . $policy, $result->notChecked);
        self::assertNotContains(['verdict' => Verdict::Fail, 'message' => $policy], $result->problems);
        // an exit code no issue explains is about the run itself: it fails a scoped run too
        self::assertSame([['verdict' => Verdict::Fail, 'message' => "Psalm exited with code 2 without reporting an error.\n(no stderr)"]], $result->problems);
    }

    public function testConflictingWitnessesFail(): void
    {
        $suite = $this->suite("<?php\n\\Psalm\\Testing\\assertType('int', \$x);\n");
        $file = $suite->fixtures[0];
        $witness = ['expected' => 'int', 'verdict' => 'same', 'reason' => null, 'bless' => 'int', 'line' => 2];
        $evidence = new Evidence(null, [], '', ['Example\Plugin'], [$file => true], [$file => [6 => [
            ['actual' => 'int'] + $witness,
            ['actual' => 'string', 'verdict' => 'different'] + $witness,
        ]]]);

        $result = (new Verifier($suite->directory))->verify($suite, $evidence, $suite->snapshot(), []);

        self::assertSame(Verdict::Fail, $result->verdict());
        self::assertSame(['fixtures/A.php:2: assertType() was analysed 2 times with different results: actual int, actual string.'], $result->files[$file]->failures);
    }

    private function suite(string $fixture): Suite
    {
        $dir = $this->scratchDir();
        \mkdir($dir . '/fixtures');
        \file_put_contents($dir . '/psalm.xml', '<psalm><plugins><pluginClass class="Example\Plugin"/></plugins></psalm>');
        \file_put_contents($dir . '/fixtures/A.php', $fixture);

        return Suite::load($dir);
    }

    /**
     * @param list<ReportedIssue> $issues
     */
    private function evidence(Suite $suite, array $issues): Evidence
    {
        return new Evidence(null, $issues, '', ['Example\Plugin'], \array_fill_keys($suite->fixtures, true));
    }
}
