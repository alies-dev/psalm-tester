<?php

declare(strict_types=1);

namespace AliesDev\PsalmTester\Suite;

use AliesDev\PsalmTester\IssueFormatter;
use AliesDev\PsalmTester\Polyfill\EntryPoint;
use AliesDev\PsalmTester\Polyfill\VerifyPlugin;
use AliesDev\PsalmTester\ProcessRunner;
use AliesDev\PsalmTester\PsalmTester;

/**
 * One fresh Psalm process per suite with the polyfill plugin, which writes the receipt.
 *
 * @internal
 * @psalm-import-type Witness from Evidence
 * @psalm-type Live = array{path: string, receipt: string, scratch: string, process: resource|null}
 * @psalm-type Run = array{suite: Suite, config: ConfigCopy, receipt: string, scratch: string, nonce: string, process: resource, stdout: resource, stderr: resource}
 */
final readonly class PolyfillProducer implements Producer
{
    public function __construct(
        private string $psalm,
        private string $projectRoot,
    ) {}

    /**
     * @param string $config the copy of the suite's psalm.xml that lists the polyfill
     * @return non-empty-list<string>
     */
    public function command(string $config): array
    {
        return [
            ...(ProcessRunner::isPhpScript($this->psalm) ? [\PHP_BINARY, $this->psalm] : [$this->psalm]),
            '-c',
            $config,
            '--root=' . $this->projectRoot,
            '--no-cache',
            '--threads=1',
            '--no-progress',
            '--no-diff',
            '--ignore-baseline',
            '--show-info=true',
            '--output-format=json',
        ];
    }

    /**
     * One Psalm process per suite, up to $jobs at a time. The polyfill is loaded as a `<pluginClass>`
     * through a copy of psalm.xml (ConfigCopy), autoloaded like any plugin; the suite's psalm.xml is
     * never changed. The copy also leaves out a suite's skipped fixtures. From before a copy of psalm.xml
     * exists until every one is gone again, an interrupt (SIGINT, SIGTERM, with ext-pcntl) kills each running Psalm
     * with the processes it started, removes this run's files and ends psalm-tester with the usual
     * status, 128 + the signal.
     *
     * @param list<Suite> $suites
     * @param positive-int $jobs
     * @param array<int, list<string>> $skipped by the index of a suite: fixtures to leave out of the analysis (real paths)
     * @return list<Evidence> in the order of $suites
     */
    #[\Override]
    public function produceAll(array $suites, int $jobs, array $skipped = []): array
    {
        /** @var array<int, Live> $live */
        $live = [];
        $restore = self::onInterrupt(static function (int $signal) use (&$live): void {
            self::abandon($live);

            /** @psalm-suppress ForbiddenCode the interrupted run ends here, as it would without the handler */
            exit(128 + $signal);
        });
        /** @var array<int, Evidence> $evidence */
        $evidence = [];
        /** @var array<int, Run> $running */
        $running = [];

        try {
            foreach ($suites as $i => $suite) {
                while (\count($running) >= $jobs) {
                    $this->reap($running, $live, $evidence);
                }

                $started = $this->start($suite, $i, $live, $skipped[$i] ?? []);

                if ($started instanceof Evidence) {
                    $evidence[$i] = $started;
                } else {
                    $running[$i] = $started;
                }
            }

            while ($running !== []) {
                $this->reap($running, $live, $evidence);
            }
        } finally {
            // left only when something threw
            self::abandon($live);
            $restore();
        }

        \ksort($evidence);

        return \array_values($evidence);
    }

    /**
     * Writes the suite's copy of psalm.xml and starts Psalm on it.
     *
     * @param array<int, Live> $live
     * @param list<string> $skipped
     * @param-out array<int, Live> $live
     * @return Run|Evidence
     */
    private function start(Suite $suite, int $key, array &$live, array $skipped): array|Evidence
    {
        if ($skipped !== [] && \count($skipped) === \count($suite->fixtures)) {
            return new Evidence($suite->scope === null ? 'Every fixture of the suite is skipped, so nothing was analysed.' : 'Every selected fixture is skipped, so nothing was analysed.');
        }

        $path = ConfigCopy::pathBeside($suite->config);

        if ($path === null) {
            return new Evidence('psalm.xml does not load, so the polyfill plugin cannot be added to it.');
        }

        $receipt = \sys_get_temp_dir() . '/psalm-tester-receipt-' . \bin2hex(\random_bytes(8)) . '.json';
        $nonce = \bin2hex(\random_bytes(16));
        // the run's own cache and temporary directory, as 0.4 gives each Psalm process: a plugin that
        // writes there cannot race a suite running beside it
        $scratch = \sys_get_temp_dir() . '/psalm-tester-run-' . \bin2hex(\random_bytes(8));
        $live[$key] = ['path' => $path, 'receipt' => $receipt, 'scratch' => $scratch, 'process' => null];

        if (!@\mkdir($scratch, 0777, true)) {
            unset($live[$key]);

            return new Evidence(\sprintf('Failed to create the temporary directory %s for the Psalm run.', $scratch));
        }

        $config = ConfigCopy::write($suite->config, $path, match (true) {
            $suite->scope !== null => self::scopeTo($suite, $skipped),
            $skipped !== [] => self::ignoring($skipped),
            default => null,
        });

        if (\is_string($config)) {
            @\unlink($path);
            PsalmTester::removeDirectoryRecursive($scratch);
            unset($live[$key]);

            return new Evidence($config);
        }

        $stdout = \tmpfile();
        $stderr = \tmpfile();

        if ($stdout === false || $stderr === false) {
            throw new \RuntimeException('Failed to create temporary files for Psalm output.');
        }

        $nullDevice = \PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null';
        $pipes = [];
        $process = \proc_open(
            $this->command($config->path),
            [0 => ['file', $nullDevice, 'r'], 1 => $stdout, 2 => $stderr],
            $pipes,
            $this->projectRoot,
            [VerifyPlugin::RECEIPT_ENV => $receipt, VerifyPlugin::NONCE_ENV => $nonce, 'XDG_CACHE_HOME' => $scratch, 'TMPDIR' => $scratch, 'TMP' => $scratch, 'TEMP' => $scratch] + \getenv(),
        );

        if (!\is_resource($process)) {
            throw new \RuntimeException(\sprintf('Failed to start %s.', $this->psalm));
        }

        $live[$key]['process'] = $process;

        return ['suite' => $suite, 'config' => $config, 'receipt' => $receipt, 'scratch' => $scratch, 'nonce' => $nonce, 'process' => $process, 'stdout' => $stdout, 'stderr' => $stderr];
    }

    /**
     * Waits, polling, until at least one running Psalm has exited, and turns each that has into evidence.
     *
     * @param array<int, Run> $running
     * @param array<int, Live> $live
     * @param array<int, Evidence> $evidence
     * @param-out array<int, Run> $running
     * @param-out array<int, Live> $live
     * @param-out array<int, Evidence> $evidence
     */
    private function reap(array &$running, array &$live, array &$evidence): void
    {
        while (true) {
            $done = false;

            foreach ($running as $key => $run) {
                $status = \proc_get_status($run['process']);

                if ($status['running']) {
                    continue;
                }

                \proc_close($run['process']);
                $evidence[$key] = $this->finish($run, $status['signaled'] ? 128 + $status['termsig'] : $status['exitcode']);
                unset($running[$key], $live[$key]);
                $done = true;
            }

            if ($done || $running === []) {
                return;
            }

            /** @psalm-suppress ForbiddenCode a short wait between polls of the Psalm processes */
            \usleep(10_000);
        }
    }

    /**
     * Kills what is still running and removes the files of every run that has not finished.
     *
     * @param array<int, Live> $live
     * @param-out array<int, Live> $live
     */
    private static function abandon(array &$live): void
    {
        foreach ($live as $run) {
            if (\is_resource($run['process'])) {
                ProcessRunner::kill($run['process']);
                \proc_close($run['process']);
            }

            @\unlink($run['path']);
            @\unlink($run['receipt']);
            PsalmTester::removeDirectoryRecursive($run['scratch']);
        }

        $live = [];
    }

    /**
     * Moves the crash reports Psalm wrote into the run's own directory (its cache) to the temporary
     * directory, which outlives the run, and points Psalm's output at where they are now.
     *
     * @return array{string, string} stdout and stderr
     */
    private static function keepCrashReports(string $scratch, string $stdout, string $stderr): array
    {
        if (!\is_dir($scratch)) {
            return [$stdout, $stderr];
        }

        $reports = [];

        /** @var \SplFileInfo $file */
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($scratch, \FilesystemIterator::SKIP_DOTS)) as $file) {
            if ($file->isFile() && \preg_match('/^crash-.*\.txt$/', $file->getFilename()) === 1) {
                $reports[] = $file->getPathname();
            }
        }

        foreach ($reports as $report) {
            $kept = \sys_get_temp_dir() . \DIRECTORY_SEPARATOR . \basename($report);

            if (\file_exists($kept)) {
                $kept = \sys_get_temp_dir() . \DIRECTORY_SEPARATOR . 'psalm-tester-' . \bin2hex(\random_bytes(4)) . '-' . \basename($report);
            }

            if (!@\rename($report, $kept)) {
                continue;
            }

            // Psalm prints the path of the file as it found the directory, which may be the real path
            $paths = \array_unique([$report, (string) \realpath(\dirname($report)) . \DIRECTORY_SEPARATOR . \basename($report)]);
            $stdout = \str_replace($paths, $kept, $stdout);
            $stderr = \str_replace($paths, $kept, $stderr);
        }

        return [$stdout, $stderr];
    }

    /**
     * A scoped run's projectFiles: the selected fixtures but the skipped ones, and support/, keeping
     * what the config ignores.
     *
     * @param list<string> $skipped
     * @return \Closure(\DOMElement, \Closure(string): \DOMElement): ?string
     */
    private static function scopeTo(Suite $suite, array $skipped): \Closure
    {
        return static function (\DOMElement $root, \Closure $element) use ($suite, $skipped): ?string {
            $projectFiles = self::firstChild($root, 'projectFiles');

            if ($projectFiles === null) {
                return 'psalm.xml has no <projectFiles>, so the run cannot be scoped to the selected fixtures: run the whole suite.';
            }

            foreach (\iterator_to_array($projectFiles->childNodes) as $child) {
                if ($child instanceof \DOMElement && \in_array($child->localName, ['directory', 'file'], true)) {
                    $projectFiles->removeChild($child);
                }
            }

            foreach (\array_diff($suite->fixtures, $skipped) as $fixture) {
                $file = $element('file');
                $file->setAttribute('name', $fixture);
                $projectFiles->appendChild($file);
            }

            if ($suite->support !== []) {
                $support = $element('directory');
                $support->setAttribute('name', $suite->directory . \DIRECTORY_SEPARATOR . 'support');
                $projectFiles->appendChild($support);
            }

            return null;
        };
    }

    /**
     * @param Run $run
     */
    private function finish(array $run, int $exitCode): Evidence
    {
        $config = $run['config'];
        $nonce = $run['nonce'];
        \rewind($run['stdout']);
        \rewind($run['stderr']);
        $stdout = (string) \stream_get_contents($run['stdout']);
        $stderr = (string) \stream_get_contents($run['stderr']);
        $receiptJson = \is_file($run['receipt']) ? (string) \file_get_contents($run['receipt']) : null;
        @\unlink($run['receipt']);
        @\unlink($config->path);
        [$stdout, $stderr] = self::keepCrashReports($run['scratch'], $stdout, $stderr);
        PsalmTester::removeDirectoryRecursive($run['scratch']);
        $suite = $run['suite'];

        // what Psalm says about the copy is about psalm.xml
        $stderr = $config->relocateText($stderr);

        // Psalm loads plugin classes through the project's autoloader or its own
        if ($exitCode !== 0 && $exitCode !== 2 && \str_contains($stderr, EntryPoint::class)) {
            return new Evidence(\sprintf(
                "Psalm could not load the polyfill plugin %s: install this psalm-tester in the project %s analyses (composer require --dev alies-dev/psalm-tester), so that its autoloader finds it.\n%s",
                EntryPoint::class,
                $this->psalm,
                \rtrim($stderr),
            ));
        }

        $failure = null;
        $issues = null;

        try {
            $issues = self::issues(IssueFormatter::decodeByFile($stdout, $suite->config), $config);
        } catch (\UnexpectedValueException $e) {
            $failure = $e->getMessage();
        }

        // Psalm exits 0 or 2 after a full analysis; 1 is its config or usage error, 255 a crash.
        if ($exitCode !== 0 && $exitCode !== 2) {
            $failure = \sprintf("Psalm exited with code %d.\n%s", $exitCode, \trim($stderr) === '' ? '(no stderr)' : \rtrim($stderr));
        }

        if ($receiptJson === null) {
            return new Evidence($failure ?? 'Psalm wrote no receipt: the polyfill plugin did not run to the end of the analysis.', $issues);
        }

        try {
            /** @var mixed $data */
            $data = \json_decode($receiptJson, true, flags: \JSON_THROW_ON_ERROR);
        } catch (\JsonException $e) {
            return new Evidence($failure ?? 'The receipt is not JSON: ' . $e->getMessage(), $issues);
        }

        if (!\is_array($data) || ($data['nonce'] ?? null) !== $nonce) {
            return new Evidence($failure ?? 'The receipt belongs to another invocation.', $issues);
        }

        $receipt = self::validate($data);

        if (\is_string($receipt)) {
            return new Evidence($failure ?? 'The receipt is not one this psalm-tester reads: ' . $receipt, $issues);
        }

        $completed = [];
        $witnesses = [];

        foreach ($receipt['completed'] as $file) {
            $completed[IssueFormatter::fileKey($file)] = true;
        }

        foreach ($receipt['witnesses'] as $file => $byOffset) {
            $witnesses[IssueFormatter::fileKey($file)] = $byOffset;
        }

        $unconfirmed = [];

        foreach ($receipt['unconfirmed'] as $file => $offsets) {
            $unconfirmed[IssueFormatter::fileKey($file)] = \array_fill_keys($offsets, true);
        }

        foreach ($issues === null ? [] : $receipt['held'] as $held) {
            [$file, $line] = $config->locate(IssueFormatter::fileKey($held['file']), $held['line']);
            $issues[] = new ReportedIssue($file, $line, $held['column'], $held['type'], $held['message'], $held['severity'] === 'error');
        }

        $problems = [];
        $explained = $receipt['policy'] !== [];

        foreach ($issues ?? [] as $issue) {
            $explained = $explained || $issue->isError;
        }

        // Psalm exits 2 for errors and for policies such as minTypeCoverage; with neither in sight the
        // reason is only on stderr, and the run must not pass.
        if ($exitCode === 2 && $issues !== null && !$explained) {
            $problems[] = "Psalm exited with code 2 without reporting an error.\n" . (\trim($stderr) === '' ? '(no stderr)' : \rtrim($stderr));
        }

        return new Evidence($failure, $issues, $receipt['psalm'], $receipt['plugins'], $completed, $witnesses, $problems, $unconfirmed, $receipt['policy']);
    }

    /**
     * Checks every field the verifier relies on, so a receipt of another version or a damaged one
     * never stands in for evidence.
     *
     * @param array<array-key, mixed> $data
     * @return array{psalm: string, plugins: list<string>, completed: list<string>, witnesses: array<string, array<int, list<Witness>>>, held: list<array{file: string, line: int, column: int, type: string, message: string, severity: string}>, policy: list<string>, unconfirmed: array<string, list<int>>}|string
     */
    private static function validate(array $data): array|string
    {
        if (($data['schema'] ?? null) !== VerifyPlugin::SCHEMA || ($data['polyfill'] ?? null) !== VerifyPlugin::VERSION) {
            return \sprintf('schema %s of polyfill %s, expected schema %d of polyfill %s', (string) \json_encode($data['schema'] ?? null), (string) \json_encode($data['polyfill'] ?? null), VerifyPlugin::SCHEMA, VerifyPlugin::VERSION);
        }

        $strings = static fn(mixed $list): bool => \is_array($list) && \array_is_list($list) && \array_filter($list, 'is_string') === $list;

        if (!\is_string($data['psalm'] ?? null) || !$strings($data['plugins'] ?? null) || !$strings($data['completed'] ?? null) || !$strings($data['policy'] ?? null)) {
            return 'psalm, plugins, completed or policy is missing or not a string list';
        }

        $witnesses = $data['witnesses'] ?? null;
        $heldBack = $data['held'] ?? null;

        if (!\is_array($witnesses) || !\is_array($heldBack) || !\array_is_list($heldBack)) {
            return 'witnesses or held is missing';
        }

        foreach ($witnesses as $file => $byOffset) {
            if (!\is_string($file) || !\is_array($byOffset)) {
                return 'witnesses are not keyed by file';
            }

            /** @var mixed $list */
            foreach ($byOffset as $offset => $list) {
                if (!\is_int($offset) || $offset < 0 || !\is_array($list) || $list === [] || !\array_is_list($list)) {
                    return \sprintf('witnesses of %s are not keyed by a source offset', $file);
                }

                /** @var mixed $witness */
                foreach ($list as $witness) {
                    if (!self::isWitness($witness)) {
                        return \sprintf('a witness of %s at offset %d is malformed', $file, $offset);
                    }
                }
            }
        }

        /** @var mixed $held */
        foreach ($heldBack as $held) {
            if (!\is_array($held) || !\is_string($held['file'] ?? null) || !\is_int($held['line'] ?? null) || !\is_int($held['column'] ?? null)
                || !\is_string($held['type'] ?? null) || !\is_string($held['message'] ?? null) || !\in_array($held['severity'] ?? null, ['error', 'info'], true)) {
                return 'a held back issue is malformed';
            }
        }

        $unconfirmed = $data['unconfirmed'] ?? null;

        if (!\is_array($unconfirmed)) {
            return 'unconfirmed is missing';
        }

        foreach ($unconfirmed as $file => $offsets) {
            if (!\is_string($file) || !\is_array($offsets) || !\array_is_list($offsets) || \array_filter($offsets, static fn(mixed $offset): bool => \is_int($offset) && $offset >= 0) !== $offsets) {
                return 'unconfirmed is not a list of source offsets by file';
            }
        }

        /** @var array{psalm: string, plugins: list<string>, completed: list<string>, witnesses: array<string, array<int, list<Witness>>>, held: list<array{file: string, line: int, column: int, type: string, message: string, severity: string}>, policy: list<string>, unconfirmed: array<string, list<int>>} */
        return $data;
    }

    private static function isWitness(mixed $witness): bool
    {
        if (!\is_array($witness)) {
            return false;
        }

        /** @var mixed $line */
        $line = $witness['line'] ?? null;
        /** @var mixed $reason */
        $reason = $witness['reason'] ?? null;
        /** @var mixed $bless */
        $bless = $witness['bless'] ?? null;

        return \is_string($witness['expected'] ?? null) && \is_string($witness['actual'] ?? null)
            && \in_array($witness['verdict'] ?? null, ['same', 'different', 'invalid', 'placeholder'], true)
            && \is_int($line) && $line > 0
            && \array_key_exists('reason', $witness) && ($reason === null || \is_string($reason))
            && \array_key_exists('bless', $witness) && ($bless === null || \is_string($bless));
    }

    /**
     * Adds the skipped fixtures to the <ignoreFiles> of the <projectFiles> Psalm reads (the first).
     *
     * @param non-empty-list<string> $skipped
     * @return \Closure(\DOMElement, \Closure(string): \DOMElement): ?string
     */
    private static function ignoring(array $skipped): \Closure
    {
        return static function (\DOMElement $root, \Closure $element) use ($skipped): ?string {
            $projectFiles = self::firstChild($root, 'projectFiles');

            if ($projectFiles === null) {
                return 'psalm.xml has no <projectFiles>, so the skipped fixtures cannot be left out.';
            }

            // Psalm reads the first <ignoreFiles>
            $ignore = self::firstChild($projectFiles, 'ignoreFiles');

            if ($ignore === null) {
                $ignore = $element('ignoreFiles');
                $projectFiles->appendChild($ignore);
            }

            foreach ($skipped as $file) {
                $ignored = $element('file');
                $ignored->setAttribute('name', $file);
                $ignore->appendChild($ignored);
            }

            return null;
        };
    }

    /**
     * The first child element of that name: the one Psalm reads.
     */
    private static function firstChild(\DOMElement $parent, string $name): ?\DOMElement
    {
        foreach ($parent->childNodes as $child) {
            if ($child instanceof \DOMElement && $child->localName === $name) {
                return $child;
            }
        }

        return null;
    }

    /**
     * @param \Closure(int): void $handler
     * @return \Closure(): void puts the previous handlers back
     */
    private static function onInterrupt(\Closure $handler): \Closure
    {
        if (!\function_exists('pcntl_signal') || !\function_exists('pcntl_async_signals')) {
            return static function (): void {};
        }

        $async = \pcntl_async_signals(true);
        $previous = [];

        foreach ([\SIGINT, \SIGTERM] as $signal) {
            $previous[$signal] = \pcntl_signal_get_handler($signal);
            \pcntl_signal($signal, $handler);
        }

        return static function () use ($previous, $async): void {
            foreach ($previous as $signal => $old) {
                \pcntl_signal($signal, \is_callable($old) || \is_int($old) ? $old : \SIG_DFL);
            }

            \pcntl_async_signals($async);
        };
    }

    /**
     * @param array<string, list<array{type: string, column_from: int, line_from: int, message: string, file_path: string, ...}>> $byFile
     * @return list<ReportedIssue>
     * @throws \UnexpectedValueException for a severity other than error or info: the report is not one this reads
     */
    private static function issues(array $byFile, ConfigCopy $config): array
    {
        $issues = [];

        foreach ($byFile as $file => $errors) {
            foreach ($errors as $error) {
                /** @var mixed $severity */
                $severity = $error['severity'] ?? null;

                if ($severity !== 'error' && $severity !== 'info') {
                    throw new \UnexpectedValueException(\sprintf('Psalm reported %s at %s:%d with the severity %s, which is neither error nor info, so its report cannot be read.', $error['type'], $file, $error['line_from'], (string) \json_encode($severity)));
                }

                [$at, $line] = $config->locate($file, $error['line_from']);
                $issues[] = new ReportedIssue($at, $line, $error['column_from'], $error['type'], $error['message'], $severity === 'error');
            }
        }

        return $issues;
    }
}
