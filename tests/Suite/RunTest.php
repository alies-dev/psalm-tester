<?php

declare(strict_types=1);

namespace AliesDev\PsalmTester\Tests\Suite;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;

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
     * The expected output is what psalm-tester says on every supported Psalm, never Psalm's own wording.
     *
     * @return iterable<string, array{array<string, string>, int, string|list<string>}>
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

        yield 'an aliased assertType of a wrong type' => [
            ['fixtures/Alias.php' => "<?php\n\nuse function Psalm\\Testing\\assertType as same;\n\nsame('int', example_answer());\n"],
            2,
            'Alias.php:5: assertType(): expected int, actual 42.',
        ];

        yield 'assertType called through a string callable' => [
            ['fixtures/Callable.php' => "<?php\n\n\$check = 'Psalm\\Testing\\assertType';\n\$check('int', example_answer());\n"],
            2,
            'Callable.php:3: Psalm\\Testing\\assertType named in a string checks nothing',
        ];

        yield 'reversed named arguments of a wrong type' => [
            ['fixtures/Named.php' => "<?php\n\nuse function Psalm\\Testing\\assertType;\n\nassertType(value: \"'int'\", expected: 'int');\n"],
            2,
            // Psalm 7.45 writes the literal type as '\'int\''
            'Named.php:5: assertType(): expected int, actual \'',
        ];

        yield 'a fixture Psalm cannot parse' => [
            ['fixtures/Broken.php' => "<?php\n\nuse Foo\\Clash;\n\nfinal class Clash {}\n"],
            255,
            'Broken.php: Psalm could not parse this file',
        ];

        yield 'the polyfill under another name as the only plugin' => [
            ['psalm.xml' => \str_replace('AliesDev\PsalmTester\Tests\Fixtures\ExamplePlugin\Plugin', 'AliesDev\PsalmTester\Tests\Fixtures\PolyfillAlias', self::config())],
            255,
            'Plugin AliesDev\PsalmTester\Tests\Fixtures\PolyfillAlias is listed in psalm.xml but Psalm did not register it.',
        ];

        yield 'an included fixture outside projectFiles' => [
            [
                'psalm.xml' => \str_replace('<psalm', '<psalm hideExternalErrors="true"', self::config('<file name="fixtures/Answer.php"/><file name="fixtures/Forbidden.php"/><directory name="fixtures/Nested"/><directory name="support"/>')),
                'fixtures/Answer.php' => "<?php\n\nuse function Psalm\\Testing\\assertType;\n\nassertType('42', example_answer());\nrequire_once __DIR__ . '/Included.php';\n",
                'fixtures/Included.php' => "<?php\n\n\$_ = example_forbidden();\n",
            ],
            255,
            'Included.php: Psalm did not analyse this file as a project file',
        ];

        $deadAlias = "use function Psalm\\Testing\\assertType as same;\n\nfunction dead(): void\n{\n    return;\n    same('int', 1);\n}\n";

        yield 'a dead aliased assertType after inline HTML with a brace' => [
            ['fixtures/Dead.php' => "{<?php\n\n" . $deadAlias],
            255,
            'Dead.php:8: assertType() was never analysed',
        ];

        yield 'a dead aliased assertType after a string with braces' => [
            ['fixtures/Dead.php' => "<?php\n\n\$x = 1;\necho \"{\$x}{\";\n\n" . $deadAlias],
            255,
            'Dead.php:11: assertType() was never analysed',
        ];

        yield 'an issue handler for the polyfill\'s issue type' => [
            ['psalm.xml' => \str_replace('</projectFiles>', '</projectFiles><issueHandlers><PluginIssue name="PsalmTesterWitness" errorLevel="suppress"/></issueHandlers>', self::config())],
            255,
            'psalm.xml has an issue handler for PsalmTesterWitness',
        ];

        yield 'a loop assertType with reportInfo="false"' => [
            [
                'psalm.xml' => \str_replace('<psalm', '<psalm reportInfo="false"', self::config()),
                'fixtures/Loop.php' => "<?php\n\nuse function Psalm\\Testing\\assertType;\n\n/**\n * @psalm-pure\n * @param list<int> \$items\n */\nfunction last_item(array \$items): ?int\n{\n    \$last = null;\n\n    foreach (\$items as \$item) {\n        assertType('int|null', \$last);\n        \$last = \$item;\n    }\n\n    return \$last;\n}\n",
            ],
            255,
            'Loop.php:14: assertType() was analysed in a pass Psalm records (a loop), but no witness from that pass came back; psalm.xml sets reportInfo="false"',
        ];

        yield 'a do while assertType with reportInfo="false"' => [
            ['psalm.xml' => \str_replace('<psalm', '<psalm reportInfo="false"', self::config()), 'fixtures/DoWhile.php' => \sprintf(self::DO_WHILE, 'null')],
            255,
            'DoWhile.php:11: assertType() was analysed in a pass Psalm records (a loop), but no witness from that pass came back; psalm.xml sets reportInfo="false"',
        ];

        yield 'a do while assertType with infos reported' => [
            ['fixtures/DoWhile.php' => \sprintf(self::DO_WHILE, 'null')],
            2,
            // two witnesses (null, int|null) up to Psalm 7.0, one from the final pass (int|null) on 7.45
            ['DoWhile.php:11: assertType()', 'actual int|null.'],
        ];

        $extra = self::config('<directory name="fixtures"/><directory name="support"/><file name="Extra.php"/>');

        yield 'a do while assertType outside the suite\'s files with reportInfo="false"' => [
            ['psalm.xml' => \str_replace('<psalm', '<psalm reportInfo="false"', $extra), 'Extra.php' => \sprintf(self::DO_WHILE, 'null')],
            255,
            // at its line when Psalm also analysed the body outside a recording (up to 7.0), else at its offset
            ['Extra.php', 'was analysed in a pass Psalm records (a loop), but no witness from that pass came back; psalm.xml sets reportInfo="false"'],
        ];

        yield 'a do while assertType outside the suite\'s files with infos reported' => [
            ['psalm.xml' => $extra, 'Extra.php' => \sprintf(self::DO_WHILE, 'null')],
            2,
            'assertType() was analysed in ',
        ];

        yield 'a misspelt plugin issue type' => [
            ['fixtures/Typo.php' => "<?php\n\n\$_ = example_forbidden(); // error: ExampleForbidenCall\n"],
            2,
            'not a core issue type and never reported in this run',
        ];
    }

    /**
     * @param array<string, string> $files
     * @param string|list<string> $expectedOutput
     */
    #[DataProvider('brokenSuites')]
    public function testABrokenSuiteNeverPasses(array $files, int $expectedExitCode, string|array $expectedOutput): void
    {
        [$exitCode, $out] = self::cli(['run', $this->exampleCopy($files)]);

        self::assertSame($expectedExitCode, $exitCode, $out);

        foreach ((array) $expectedOutput as $expected) {
            self::assertStringContainsString($expected, $out);
        }
    }

    /**
     * @return iterable<string, array{array<string, string>}>
     */
    public static function passingSuites(): iterable
    {
        yield 'reversed named arguments' => [['fixtures/Named.php' => "<?php\n\nuse function Psalm\\Testing\\assertType;\n\nassertType(value: example_answer(), expected: '42');\n"]];

        $trait = "<?php\n\nuse function Psalm\\Testing\\assertType;\n\n/** @psalm-immutable */\ntrait %s\n{\n    /** @psalm-pure */\n    public static function three(): int\n    {\n        \$x = 3;\n        assertType('3', \$x);\n\n        return \$x;\n    }\n}\n";
        $user = "<?php\n\n/** @psalm-immutable */\nfinal class %s\n{\n    use %s;\n}\n";

        yield 'the polyfill\'s issue type named in plugin configuration' => [[
            'psalm.xml' => \str_replace('<pluginClass class="AliesDev\PsalmTester\Tests\Fixtures\ExamplePlugin\Plugin"/>', '<pluginClass class="AliesDev\PsalmTester\Tests\Fixtures\ExamplePlugin\Plugin"><PsalmTesterWitness value="x"/></pluginClass>', self::config()),
        ]];

        yield 'a trait analysed after its file' => [['fixtures/ATrait.php' => \sprintf($trait, 'ATrait'), 'fixtures/BUser.php' => \sprintf($user, 'BUser', 'ATrait')]];

        yield 'a trait analysed before its file' => [['fixtures/BTrait.php' => \sprintf($trait, 'BTrait'), 'fixtures/AUser.php' => \sprintf($user, 'AUser', 'BTrait')]];

        yield 'loop witnesses under throwExceptionOnError' => [[
            'psalm.xml' => \str_replace('<psalm', '<psalm throwExceptionOnError="true"', self::config()),
            'fixtures/Forbidden.php' => "<?php\n",
            'fixtures/Loop.php' => "<?php\n\nuse function Psalm\\Testing\\assertType;\n\n/**\n * @psalm-pure\n * @param list<int> \$items\n */\nfunction last_item(array \$items): ?int\n{\n    \$last = null;\n\n    foreach (\$items as \$item) {\n        assertType('int|null', \$last);\n        \$last = \$item;\n    }\n\n    return \$last;\n}\n",
        ]];
    }

    /**
     * @param array<string, string> $files
     */
    #[DataProvider('passingSuites')]
    public function testASuiteThatMeetsItsExpectationsPasses(array $files): void
    {
        [$exitCode, $out] = self::cli(['run', $this->exampleCopy($files)]);

        self::assertSame(0, $exitCode, $out);
    }

    /**
     * @return iterable<string, array{string, array<string, string>, int, string}>
     */
    public static function tamperedRuns(): iterable
    {
        yield 'no receipt' => ['no-polyfill', [], 255, 'Psalm wrote no receipt'];

        yield 'a polyfill Psalm cannot autoload' => ['unloadable', [], 255, 'Psalm could not load the polyfill plugin AliesDev\PsalmTester\Polyfill\EntryPoint: install this psalm-tester in the project'];

        yield 'an issue of an unknown severity' => ['severity', [], 255, 'with the severity "ERROR", which is neither error nor info, so its report cannot be read.'];

        yield 'a receipt of another invocation' => ['nonce', [], 255, 'The receipt belongs to another invocation.'];

        yield 'a receipt of another schema' => ['schema', [], 255, 'The receipt is not one this psalm-tester reads: schema 99'];

        yield 'a receipt without witnesses' => ['no-witnesses', [], 255, 'The receipt is not one this psalm-tester reads: witnesses or held is missing'];

        yield 'a witness at a negative offset' => ['bad-offset', [], 255, 'are not keyed by a source offset'];

        yield 'an error Psalm held back for its group' => ['held', [], 2, 'Answer.php:7: unexpected ExampleForbiddenCall'];

        yield 'an expectation edited after the analysis' => ['edit-after', [], 255, 'fixtures/Answer.php changed while Psalm analysed the suite'];

        yield 'exit code 2 with only a stderr reason' => ['exit2', ['fixtures/Forbidden.php' => "<?php\n"], 2, 'Type coverage 1.00% is below the minimum of 90.00%'];
    }

    /**
     * @param array<string, string> $files
     */
    #[DataProvider('tamperedRuns')]
    public function testATamperedRunNeverPasses(string $tamper, array $files, int $expectedExitCode, string $expectedOutput): void
    {
        \putenv('TAMPER=' . $tamper);

        [$exitCode, $out] = self::cli(['run', self::TAMPERING_PSALM, $this->exampleCopy($files)]);

        self::assertSame($expectedExitCode, $exitCode, $out);
        self::assertStringContainsString($expectedOutput, $out);
    }

    public function testPsalmsCrashReportOutlivesTheRun(): void
    {
        \putenv('TAMPER=crash');

        [$exitCode, $out] = self::cli(['run', self::TAMPERING_PSALM, $this->exampleCopy()]);

        self::assertSame(255, $exitCode, $out);
        self::assertSame(1, \preg_match('/Full report: (.+)$/m', $out, $match), $out);
        self::assertStringNotContainsString('psalm-tester-run-', $match[1]);
        self::assertSame("Psalm crashed\n", @\file_get_contents($match[1]));
        \unlink($match[1]);
    }

    public function testThePolyfillLeavesPsalmsIssuesAsTheyAre(): void
    {
        // A plugin given as a file is scanned with every class it names, Psalm's own source among them,
        // whose dynamic class_alias() made the class constant flags unknown: a false TaintedHtml here.
        $render = <<<'PHP'
            <?php

            final class JsonFlags
            {
                public const HEX = \JSON_HEX_TAG | \JSON_HEX_AMP;
            }

            /** @psalm-taint-source input */
            function render_input(): string
            {
                return '';
            }

            function render(): void
            {
                $v = render_input();

                echo json_encode($v, JsonFlags::HEX);
            }
            PHP;
        $suite = $this->exampleCopy([
            'psalm.xml' => \str_replace('errorLevel="1"', 'errorLevel="1" runTaintAnalysis="true"', self::config()),
            'fixtures/Render.php' => $render,
        ]);
        $process = \proc_open([\PHP_BINARY, self::ROOT . '/vendor/bin/psalm', '-c', $suite . '/psalm.xml', '--root=' . self::ROOT, '--taint-analysis', '--no-cache', '--threads=1', '--no-progress', '--show-info=true', '--output-format=json'], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, self::ROOT);
        self::assertIsResource($process);
        $json = (string) \stream_get_contents($pipes[1]);
        \proc_close($process);
        /** @var list<array{file_path: string, line_from: int, type: string, severity: string}> $issues */
        $issues = \json_decode($json, true, flags: \JSON_THROW_ON_ERROR);
        $markers = [];

        // what plain Psalm reports in Render.php becomes its expectations, one marker line above each
        foreach ($issues as $issue) {
            if (\str_ends_with($issue['file_path'], 'fixtures/Render.php')) {
                self::assertSame('error', $issue['severity']);
                $markers[$issue['line_from']][] = '// error: ' . $issue['type'];
            }
        }

        $expected = '';

        foreach (\explode("\n", $render) as $i => $line) {
            $expected .= \implode('', \array_map(static fn(string $marker): string => $marker . "\n", $markers[$i + 1] ?? [])) . $line . "\n";
        }

        \file_put_contents($suite . '/fixtures/Render.php', $expected);

        // Psalm 6 in taint mode reports taints only, so the example plugin's fixtures may fail there
        [, $out] = self::cli(['run', $suite]);

        self::assertStringContainsString("  PASS       fixtures/Render.php\n", $out);
    }

    /**
     * @return iterable<string, array{array<string, string>}>
     */
    public static function pluginSections(): iterable
    {
        $included = "<plugins xmlns=\"https://getpsalm.org/schema/config\">\n        <pluginClass class=\"AliesDev\\PsalmTester\\Tests\\Fixtures\\ExamplePlugin\\Plugin\"/>\n    </plugins>\n";

        yield 'plugins in an included file' => [[
            'psalm.xml' => (string) \preg_replace('#<plugins>.*?</plugins>#s', '<xi:include xmlns:xi="http://www.w3.org/2001/XInclude" href="plugins.xml"/>', self::config()),
            'plugins.xml' => $included,
        ]];

        yield 'an optional include whose fallback has the plugins' => [[
            'psalm.xml' => (string) \preg_replace('#<plugins>.*?</plugins>#s', '<xi:include xmlns:xi="http://www.w3.org/2001/XInclude" href="missing.xml"><xi:fallback>' . $included . '</xi:fallback></xi:include>', self::config()),
        ]];

        yield 'two plugins sections, Psalm reads the first' => [[
            'psalm.xml' => \str_replace('</plugins>', '</plugins><plugins></plugins>', self::config()),
        ]];
    }

    /**
     * @param array<string, string> $files
     */
    #[DataProvider('pluginSections')]
    public function testThePolyfillJoinsThePluginsSectionPsalmReads(array $files): void
    {
        [$exitCode, $out] = self::cli(['run', $this->exampleCopy($files)]);

        self::assertSame(0, $exitCode, $out);
        self::assertStringContainsString("Fixtures: 3 passed, 0 failed, 0 unchecked.", $out);
    }

    public function testAnIncludeThatDoesNotExpandLeavesTheSuiteUnchecked(): void
    {
        $suite = $this->exampleCopy(['psalm.xml' => (string) \preg_replace('#<plugins>.*?</plugins>#s', '<xi:include xmlns:xi="http://www.w3.org/2001/XInclude" href="missing.xml"/>', self::config())]);

        [$exitCode, $out] = self::cli(['run', $suite]);

        self::assertSame(255, $exitCode, $out);
        self::assertStringContainsString('psalm.xml has XIncludes that do not expand', $out);
    }

    public function testASymlinkedConfigReadsPathsFromWhereItLives(): void
    {
        $suite = $this->exampleCopy([], 'suite');
        $dir = \dirname($suite);
        \mkdir($dir . '/config/stubs', 0777, true);
        \file_put_contents($dir . '/config/stubs/shared.phpstub', "<?php\n\nfunction shared_stub(): int\n{\n    return 1;\n}\n");
        // paths relative to config/, as Psalm reads them through the link
        \file_put_contents($dir . '/config/shared.xml', \str_replace(
            ['<directory name="fixtures"/>', '<directory name="support"/>', '</projectFiles>'],
            ['<directory name="../suite/fixtures"/>', '<directory name="../suite/support"/>', '</projectFiles><stubs><file name="stubs/shared.phpstub"/></stubs>'],
            self::config(),
        ));
        \unlink($suite . '/psalm.xml');
        \symlink($dir . '/config/shared.xml', $suite . '/psalm.xml');
        \file_put_contents($suite . '/fixtures/Shared.php', "<?php\n\nuse function Psalm\\Testing\\assertType;\n\nassertType('int', shared_stub());\n");

        [$exitCode, $out] = self::cli(['run', $suite]);

        self::assertSame(0, $exitCode, $out);
        self::assertStringContainsString("  PASS       fixtures/Shared.php\n", $out);
        self::assertSame([], \glob($dir . '/config/.psalm-tester-*.xml'));

        // the suite's psalm.xml selects that suite, not the directory the link points to
        [$exitCode, $out] = self::cli(['run', $suite . '/psalm.xml']);

        self::assertSame(0, $exitCode, $out);
        self::assertStringContainsString("  PASS       fixtures/Shared.php\n", $out);
    }

    public function testWhatPsalmSaysAboutTheConfigPointsAtPsalmXml(): void
    {
        // Psalm 7.45 reports <disableExtensions> as deprecated with a ConfigIssue at its line
        $suite = $this->exampleCopy(['psalm.xml' => \str_replace('    <projectFiles>', "    <disableExtensions><extension name=\"random\"/></disableExtensions>\n    <projectFiles>", self::config())]);
        $line = \count(\explode("\n", \strstr((string) \file_get_contents($suite . '/psalm.xml'), '<disableExtensions>', true)));

        [, $out] = self::cli(['run', '--format=json', $suite]);

        self::assertStringNotContainsString('.psalm-tester-', $out);

        if (\str_contains($out, 'ConfigIssue')) {
            self::assertStringContainsString(\sprintf('psalm.xml:%d', $line), \str_replace('\\/', '/', $out));
        }
    }

    #[RequiresPhpExtension('pcntl')]
    public function testAnInterruptedRunLeavesNoCopyOfTheConfigAndNoPsalm(): void
    {
        $suites = [$this->exampleCopy(), $this->exampleCopy()];
        $pidFile = $this->scratchDir() . '/worker.pid';
        $copies = static fn(): array => [...\glob($suites[0] . '/.psalm-tester-*.xml') ?: [], ...\glob($suites[1] . '/.psalm-tester-*.xml') ?: []];
        $workers = static fn(): array => \is_file($pidFile) ? \array_map('intval', \file($pidFile, \FILE_IGNORE_NEW_LINES | \FILE_SKIP_EMPTY_LINES) ?: []) : [];
        $pipes = [];
        // two suites at a time; each launcher ignores SIGINT and its analyser is its child, as when Psalm restarts itself
        $process = \proc_open([\PHP_BINARY, self::ROOT . '/bin/psalm-tester', 'run', '--jobs=2', self::TAMPERING_PSALM, ...$suites], [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes, self::ROOT, ['TAMPER' => 'restart', 'WORKER_PID' => $pidFile] + \getenv());
        self::assertIsResource($process);

        for ($wait = 0; $wait < 200 && (\count($copies()) < 2 || \count($workers()) < 2); ++$wait) {
            \usleep(50_000);
        }

        self::assertCount(2, $copies(), 'the run never wrote both copies');
        self::assertCount(2, $workers(), 'the workers never started');
        $interrupted = \microtime(true);
        \proc_terminate($process, \SIGINT);

        self::assertSame(130, \proc_close($process));
        // the workers sleep a minute: waiting for them would take that long
        self::assertLessThan(20, \microtime(true) - $interrupted);
        self::assertSame([], $copies());

        foreach ($workers() as $worker) {
            // a killed worker can stay listed until it is reaped (a zombie, Z) for a moment
            for ($wait = 0; $wait < 50 && !\in_array(\trim((string) \shell_exec('ps -o stat= -p ' . $worker)), ['', 'Z'], true); ++$wait) {
                \usleep(100_000);
            }

            self::assertContains(\trim((string) \shell_exec('ps -o stat= -p ' . $worker)), ['', 'Z'], 'a worker outlived the run');
        }
    }

    public function testAConfigErrorIsShownAtItsLineOfPsalmXml(): void
    {
        // the include adds lines to the copy before the invalid element
        $config = (string) \preg_replace('#<plugins>.*?</plugins>#s', "<xi:include xmlns:xi=\"http://www.w3.org/2001/XInclude\" href=\"plugins.xml\"/>\n    <notAnElement/>", self::config());
        $suite = $this->exampleCopy([
            'psalm.xml' => $config,
            'plugins.xml' => "<plugins xmlns=\"https://getpsalm.org/schema/config\">\n\n\n\n        <pluginClass class=\"AliesDev\\PsalmTester\\Tests\\Fixtures\\ExamplePlugin\\Plugin\"/>\n    </plugins>\n",
        ]);
        $line = \count(\explode("\n", (string) \strstr($config, '<notAnElement/>', true)));

        [$exitCode, $out] = self::cli(['run', $suite]);

        self::assertSame(255, $exitCode, $out);
        self::assertStringContainsString(\sprintf('Error on line %d:', $line), $out);
        self::assertStringNotContainsString('.psalm-tester-', $out);
    }

    public function testAFixtureIncludedByAnotherIsCheckedOnItsOwn(): void
    {
        $suite = $this->exampleCopy([
            'fixtures/Answer.php' => "<?php\n\nuse function Psalm\\Testing\\assertType;\n\nassertType('42', example_answer());\nrequire_once __DIR__ . '/Included.php';\n",
            'fixtures/Included.php' => "<?php\n\nuse function Psalm\\Testing\\assertType;\n\nassertType('42', example_answer());\n",
        ]);

        [$exitCode, $out] = self::cli(['run', $suite]);

        self::assertStringContainsString("  PASS       fixtures/Included.php\n", $out);
        self::assertSame(0, $exitCode, $out);
    }

    public function testTheWorstExitCodeOfSeveralSuitesWins(): void
    {
        $passing = $this->exampleCopy();
        $wrong = $this->exampleCopy(['fixtures/Wrong.php' => "<?php\n\nuse function Psalm\\Testing\\assertType;\n\nassertType('int', example_answer());\n"]);
        $unchecked = $this->exampleCopy(['fixtures/Dead.php' => "<?php\n\nuse function Psalm\\Testing\\assertType;\n\nfunction dead(): void\n{\n    return;\n    assertType('int', 1);\n}\n"]);

        foreach (['--jobs=1', '--jobs=4'] as $jobs) {
            self::assertSame(2, self::cli(['run', $jobs, $passing, $wrong])[0]);
            self::assertSame(255, self::cli(['run', $jobs, $wrong, $unchecked, $passing])[0]);
        }
    }

    public function testParallelSuitesHaveTheirOwnCacheAndTemporaryDirectories(): void
    {
        $suite = fn(string $type): string => $this->exampleCopy([
            'psalm.xml' => \str_replace('</plugins>', \sprintf('<pluginClass class="AliesDev\PsalmTester\Tests\Fixtures\SharedStubPlugin"><type value="%s"/></pluginClass></plugins>', $type), self::config()),
            'fixtures/Shared.php' => \sprintf("<?php\n\nuse function Psalm\\Testing\\assertType;\n\nassertType('%s', shared_value());\n", $type),
        ]);
        $suites = [$suite('int'), $suite('string'), $suite('bool'), $suite('float')];

        $one = self::cli(['run', '--jobs=1', ...$suites]);
        $four = self::cli(['run', '--jobs=4', ...$suites]);

        self::assertSame(0, $one[0], $one[1]);
        self::assertSame($one, $four);
    }

    public function testSuitesRunInParallelPrintWhatTheyPrintOneAtATime(): void
    {
        $suites = [
            $this->exampleCopy(),
            $this->exampleCopy(['fixtures/Wrong.php' => "<?php\n\nuse function Psalm\\Testing\\assertType;\n\nassertType('int', example_answer());\n"]),
            $this->exampleCopy(['fixtures/Dead.php' => "<?php\n\nuse function Psalm\\Testing\\assertType;\n\nfunction dead(): void\n{\n    return;\n    assertType('int', 1);\n}\n"]),
        ];

        $one = self::cli(['run', '--jobs=1', ...$suites]);
        $four = self::cli(['run', '--jobs=4', ...$suites]);

        self::assertSame(255, $one[0], $one[1]);
        self::assertSame($one, $four);
    }

    public function testJobsMustBeAWholeNumber(): void
    {
        [$exitCode, , $err] = self::cli(['run', '--jobs=0', $this->exampleCopy()]);

        self::assertSame(1, $exitCode);
        self::assertStringContainsString('--jobs takes a whole number of suites from 1 up, not 0.', $err);
    }

    /**
     * @return iterable<string, array{list<string>, string}>
     */
    public static function invalidCommands(): iterable
    {
        yield 'an empty directory inside fixtures/' => [['run', '{suite}/fixtures/Empty'], 'selects no fixture of suite'];

        yield 'a file that is not a fixture' => [['run', '{suite}/notes.md'], 'selects no fixture of suite'];

        yield 'an option of another command' => [['run', '--config=psalm.xml', '{suite}'], 'run takes no --config option.'];

        yield 'an option without its value' => [['run', '{suite}', '--psalm'], '--psalm needs a value.'];
    }

    public function testOptionsTakeTheirValueAfterASpaceToo(): void
    {
        [$exitCode, $out] = self::cli(['run', '--format', 'json', '--psalm', 'vendor/bin/psalm', '--jobs', '2', $this->exampleCopy()]);

        self::assertSame(0, $exitCode, $out);
        self::assertSame(0, \json_decode($out, true, flags: \JSON_THROW_ON_ERROR)['exit']);
    }

    public function testHelpWinsOverOtherOptions(): void
    {
        [$exitCode, $out] = self::cli(['run', '--jobs=2', '--help']);

        self::assertSame(0, $exitCode);
        self::assertStringContainsString('Usage:', $out);
    }

    public function testAFixtureThatCannotBeReadIsOneLineAndUnchecked(): void
    {
        $suite = $this->exampleCopy();
        \chmod($suite . '/fixtures/Answer.php', 0);

        try {
            if (\is_readable($suite . '/fixtures/Answer.php')) {
                self::markTestSkipped('This user can read a file without permissions.');
            }

            [$exitCode, $out, $err] = self::cli(['run', $suite]);
        } finally {
            \chmod($suite . '/fixtures/Answer.php', 0644);
        }

        self::assertSame(255, $exitCode, $out);
        self::assertSame(\sprintf("psalm-tester: Failed to read %s/fixtures/Answer.php.\n", $suite), $err);
    }

    public function testARunThatProvedNothingSaysSoOnce(): void
    {
        \putenv('TAMPER=no-polyfill');

        [$exitCode, $out] = self::cli(['run', self::TAMPERING_PSALM, $this->exampleCopy()]);

        self::assertSame(255, $exitCode, $out);
        self::assertStringNotContainsString('The suite run proved nothing, see the suite problem.', $out);
        // the files with nothing else to say share one line
        self::assertSame(1, \preg_match('/^  UNCHECKED  \\d+ files: the suite run proved nothing \\(see the suite problem\\)\\.$/m', $out), $out);
        self::assertSame(1, \substr_count($out, 'Psalm wrote no receipt'), $out);
    }

    /**
     * @param list<string> $args
     */
    #[DataProvider('invalidCommands')]
    public function testAnInvalidCommandIsAUsageError(array $args, string $expectedError): void
    {
        $suite = $this->exampleCopy(['notes.md' => "notes\n", 'fixtures/Empty/.keep' => '']);

        [$exitCode, , $err] = self::cli(\array_map(static fn(string $arg): string => \str_replace('{suite}', $suite, $arg), $args));

        self::assertSame(1, $exitCode);
        self::assertStringContainsString($expectedError, $err);
    }

    public function testInfosThatDoNotAffectTheVerdictAreCountedUnlessVerbose(): void
    {
        $suite = $this->exampleCopy([
            'psalm.xml' => \str_replace('</projectFiles>', '</projectFiles><issueHandlers><MissingReturnType errorLevel="info"/></issueHandlers>', self::config()),
            'support/info.php' => "<?php\n\n/** @psalm-pure */\nfunction no_return_type()\n{\n    return 1;\n}\n",
            'fixtures/Info.php' => "<?php\n\n/** @psalm-pure */\nfunction another_without_return_type()\n{\n    return 2;\n}\n\$_ = example_forbidden(); // error: ExampleForbiddenCall\n",
        ]);

        [$exitCode, $out] = self::cli(['run', $suite]);

        self::assertSame(0, $exitCode, $out);
        self::assertStringNotContainsString('unexpected info', $out);
        self::assertStringNotContainsString('support/info.php', $out);
        self::assertStringContainsString("  note       2 infos that do not affect the verdict (MissingReturnType 2); --verbose lists them.\n", $out);

        foreach (['--verbose', '-v'] as $verbose) {
            [$exitCode, $out] = self::cli(['run', $verbose, $suite]);

            self::assertSame(0, $exitCode, $out);
            self::assertStringContainsString('PASS       support/info.php', $out);
            self::assertStringContainsString($suite . '/support/info.php:4: unexpected info (does not fail) MissingReturnType', $out);
            self::assertStringContainsString('fixtures/Info.php:4: unexpected info (does not fail) MissingReturnType', $out);
            self::assertStringNotContainsString('--verbose lists them', $out);
        }

        [, $json] = self::cli(['run', '--format=json', $suite]);
        self::assertSame(2, \preg_match_all('/"kind": "unexpected_info"/', $json), $json);
    }

    public function testAnUnexpectedErrorInSupportFailsEvenWhenOneFixtureIsDisplayed(): void
    {
        $suite = $this->exampleCopy(['support/broken.php' => "<?php\n\nfunction broken(): int\n{\n    return 'x';\n}\n"]);

        [$exitCode, $out] = self::cli(['run', $suite . '/fixtures/Answer.php']);

        self::assertSame(2, $exitCode, $out);
        self::assertStringContainsString('FAIL       support/broken.php', $out);
        self::assertStringContainsString('broken.php:5: unexpected InvalidReturnStatement', $out);
        self::assertStringNotContainsString('fixtures/Forbidden.php', $out);
    }

    public function testManyErrorsOutsideTheSuitesFilesPrintABoundedSummary(): void
    {
        $files = ['fixtures/Wrong.php' => "<?php\n\nuse function Psalm\\Testing\\assertType;\n\nassertType('int', example_answer());\n"];

        // 12 directories with 3 errors each: 12 (issue type, place) groups, 2 over the limit
        for ($dir = 0; $dir < 12; ++$dir) {
            for ($file = 0; $file < 3; ++$file) {
                $files[\sprintf('lib/d%02d/F%d.php', $dir, $file)] = "<?php\n\n\$_ = example_forbidden();\n";
            }
        }

        // a space in the path: the suggested command quotes it
        $suite = $this->exampleCopy($files, 'my suite');
        \file_put_contents($suite . '/psalm.xml', \str_replace('<directory name="support"/>', '<directory name="support"/><directory name="lib"/>', (string) \file_get_contents($suite . '/psalm.xml')));

        [$exitCode, $out] = self::cli(['run', '--whole-suite', $suite . '/fixtures/Wrong.php']);

        self::assertSame(2, $exitCode, $out);
        self::assertStringContainsString('Wrong.php:5: assertType(): expected int, actual 42.', $out);
        self::assertSame(11, \substr_count($out, "outside the suite's files"), $out);
        self::assertStringContainsString(\sprintf("  FAIL       suite: 3 errors ExampleForbiddenCall outside the suite's files, in %s/lib/d00 (first: %s/lib/d00/F0.php:3)\n", $suite, $suite), $out);
        self::assertStringContainsString("  FAIL       suite: 6 more errors outside the suite's files in 2 more (issue type, place) groups.\n", $out);
        self::assertStringContainsString(\sprintf("Every issue with its message: vendor/bin/psalm-tester run --format=json --whole-suite '%s/fixtures/Wrong.php'\n", $suite), $out);
        self::assertLessThan(20, \substr_count($out, "\n"), $out);

        [$exitCode, $json] = self::cli(['run', '--format=json', '--whole-suite', $suite . '/fixtures/Wrong.php']);

        self::assertSame(2, $exitCode, $json);
        self::assertSame(36, \substr_count($json, "Unexpected error outside the suite's files: "), $json);
    }

    public function testAScopedRunAnalysesTheSelectedFixturesAndSupportOnly(): void
    {
        $suite = $this->exampleCopy([
            'fixtures/Wrong.php' => "<?php\n\nuse function Psalm\\Testing\\assertType;\n\nassertType('int', example_answer());\n",
            'fixtures/Broken.php' => "<?php\n\nuse Foo\\Clash;\n\nfinal class Clash {}\n",
        ]);

        [$exitCode, $out] = self::cli(['run', '--format=json', $suite . '/fixtures/Answer.php']);

        self::assertSame(0, $exitCode, $out);
        /** @var array{suites: list<array{scope: array{fixtures: int, total: int}, files: list<array{file: string, verdict: string}>}>} $report */
        $report = \json_decode($out, true, flags: \JSON_THROW_ON_ERROR);
        self::assertSame(['fixtures' => 1, 'total' => 5], $report['suites'][0]['scope']);
        self::assertSame(
            [[\basename($suite) . '/fixtures/Answer.php', 'pass'], [\basename($suite) . '/support/functions.php', 'pass']],
            \array_map(static fn(array $file): array => [\substr($file['file'], \strlen(\dirname($suite)) + 1), $file['verdict']], $report['suites'][0]['files']),
        );

        [, $text] = self::cli(['run', $suite . '/fixtures/Answer.php']);

        self::assertStringContainsString("  Scoped run: Psalm analysed 1 of the suite's 5 fixtures and support/, so what needs the whole suite is not checked. Run the whole suite before pushing.\n", $text);
        self::assertStringContainsString('Fixtures: 1 passed, 0 failed, 0 unchecked; scoped run, the whole suite is not checked. Exit code 0.', $text);
    }

    public function testAScopedSuiteThatVanishesDuringTheRunIsUnchecked(): void
    {
        $suite = $this->exampleCopy(['fixtures/Plain.php' => "<?php\n\necho example_answer();\n"]);
        \putenv('TAMPER=vanish');

        [$exitCode, $out] = self::cli(['run', self::TAMPERING_PSALM, '--format=json', $suite . '/fixtures/Plain.php']);

        self::assertSame(255, $exitCode, $out);
        /** @var array{suites: list<array{problems: list<array{message: string}>}>} $report */
        $report = \json_decode($out, true, flags: \JSON_THROW_ON_ERROR);
        self::assertStringContainsString('is not a suite: it needs psalm.xml and fixtures/. while Psalm analysed the suite', \implode("\n", \array_column($report['suites'][0]['problems'], 'message')));
    }

    public function testAScopedNoIssuesFixturePassesWhenTheSuiteHasAControlElsewhere(): void
    {
        // like psalm-plugin-laravel's BuilderExpressionColumnTest: no marker, no assertType()
        $suite = $this->exampleCopy(['fixtures/Plain.php' => "<?php\n\necho example_answer();\n"]);

        [$exitCode, $out] = self::cli(['run', $suite . '/fixtures/Plain.php']);

        self::assertSame(0, $exitCode, $out);
        self::assertStringContainsString("  PASS       fixtures/Plain.php\n", $out);

        // without a control anywhere in the suite it stays unchecked
        foreach (['Answer.php', 'Forbidden.php', 'Nested/Scope.php'] as $fixture) {
            \unlink($suite . '/fixtures/' . $fixture);
        }

        [$exitCode, $out] = self::cli(['run', $suite . '/fixtures/Plain.php']);

        self::assertSame(255, $exitCode, $out);
        self::assertStringContainsString('No positive control', $out);
    }

    public function testAScopedRunStillFailsClosedOnItsOwnFixture(): void
    {
        $suite = $this->exampleCopy(['fixtures/Dead.php' => "<?php\n\nuse function Psalm\\Testing\\assertType;\n\nfunction dead(): void\n{\n    return;\n    assertType('int', 1);\n}\n"]);

        [$exitCode, $out] = self::cli(['run', $suite . '/fixtures/Dead.php']);

        self::assertSame(255, $exitCode, $out);
        self::assertStringContainsString('Dead.php:8: assertType() was never analysed', $out);
    }

    public function testAScopedFixtureCannotUseAnotherFixturesDeclarations(): void
    {
        $suite = $this->exampleCopy([
            'fixtures/Declares.php' => "<?php\n\n/** @psalm-immutable */\nfinal class DeclaredInAFixture {}\n",
            'fixtures/Uses.php' => "<?php\n\nuse function Psalm\\Testing\\assertType;\n\nassertType('DeclaredInAFixture', new DeclaredInAFixture());\n",
        ]);

        [$exitCode, $out] = self::cli(['run', $suite . '/fixtures/Uses.php']);

        self::assertSame(2, $exitCode, $out);
        self::assertStringContainsString('unexpected UndefinedClass', $out);
        [$exitCode, $out] = self::cli(['run', $suite]);

        self::assertSame(0, $exitCode, $out);
    }

    public function testWholeSuiteAnalysesTheSuiteAndNarrowsOnlyTheDisplay(): void
    {
        $suite = $this->exampleCopy(['fixtures/Wrong.php' => "<?php\n\nuse function Psalm\\Testing\\assertType;\n\nassertType('int', example_answer());\n"]);

        [$exitCode, $out] = self::cli(['run', '--whole-suite', $suite . '/fixtures/Answer.php']);

        self::assertSame(2, $exitCode, $out);
        self::assertStringContainsString('PASS       fixtures/Answer.php', $out);
        self::assertStringNotContainsString('Wrong.php', $out);
        self::assertStringContainsString('Not displayed: 1 failed and 0 unchecked fixtures.', $out);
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
