<?php

declare(strict_types=1);

namespace AliesDev\PsalmTester\Suite;

use AliesDev\PsalmTester\IssueFormatter;
use AliesDev\PsalmTester\Polyfill\VerifyPlugin;
use AliesDev\PsalmTester\ProcessRunner;

/**
 * One fresh Psalm process per suite with the polyfill plugin, which writes the receipt.
 *
 * @internal
 * @psalm-import-type Witness from Evidence
 */
final readonly class PolyfillProducer implements Producer
{
    public function __construct(
        private string $psalm,
        private string $projectRoot,
    ) {}

    /**
     * @return non-empty-list<string>
     */
    public function command(Suite $suite): array
    {
        return [
            ...(ProcessRunner::isPhpScript($this->psalm) ? [\PHP_BINARY, $this->psalm] : [$this->psalm]),
            '-c',
            $suite->config,
            '--root=' . $this->projectRoot,
            '--no-cache',
            '--threads=1',
            '--no-progress',
            '--no-diff',
            '--ignore-baseline',
            '--show-info=true',
            '--output-format=json',
            '--plugin=' . \dirname(__DIR__) . '/Polyfill/VerifyPlugin.php',
        ];
    }

    #[\Override]
    public function produce(Suite $suite): Evidence
    {
        $receipt = \sys_get_temp_dir() . '/psalm-tester-receipt-' . \bin2hex(\random_bytes(8)) . '.json';
        $nonce = \bin2hex(\random_bytes(16));

        try {
            [$exitCode, $stdout, $stderr] = $this->execute($suite, [VerifyPlugin::RECEIPT_ENV => $receipt, VerifyPlugin::NONCE_ENV => $nonce]);
            $receiptJson = \is_file($receipt) ? (string) \file_get_contents($receipt) : null;
        } finally {
            @\unlink($receipt);
        }

        $failure = null;
        $issues = null;

        try {
            $issues = self::issues(IssueFormatter::decodeByFile($stdout, $suite->config));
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
            /** @var array{nonce: string, psalm: string, plugins: list<string>, completed: list<string>, witnesses: array<string, array<int, list<Witness>>>} $data */
            $data = \json_decode($receiptJson, true, flags: \JSON_THROW_ON_ERROR);
        } catch (\JsonException $e) {
            return new Evidence($failure ?? 'The receipt is not JSON: ' . $e->getMessage(), $issues);
        }

        if (($data['nonce'] ?? null) !== $nonce) {
            return new Evidence($failure ?? 'The receipt belongs to another invocation.', $issues);
        }

        $completed = [];
        $witnesses = [];

        foreach ($data['completed'] as $file) {
            $completed[IssueFormatter::fileKey($file)] = true;
        }

        foreach ($data['witnesses'] as $file => $byOffset) {
            $witnesses[IssueFormatter::fileKey($file)] = $byOffset;
        }

        return new Evidence($failure, $issues, $data['psalm'], $data['plugins'], $completed, $witnesses);
    }

    /**
     * @param array<string, string> $env
     * @return array{int, string, string}
     */
    private function execute(Suite $suite, array $env): array
    {
        $stdout = \tmpfile();
        $stderr = \tmpfile();

        if ($stdout === false || $stderr === false) {
            throw new \RuntimeException('Failed to create temporary files for Psalm output.');
        }

        $nullDevice = \PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null';
        $pipes = [];
        $process = \proc_open($this->command($suite), [0 => ['file', $nullDevice, 'r'], 1 => $stdout, 2 => $stderr], $pipes, $this->projectRoot, $env + \getenv());

        if (!\is_resource($process)) {
            throw new \RuntimeException(\sprintf('Failed to start %s.', $this->psalm));
        }

        $exitCode = \proc_close($process);
        \rewind($stdout);
        \rewind($stderr);

        return [$exitCode, (string) \stream_get_contents($stdout), (string) \stream_get_contents($stderr)];
    }

    /**
     * @param array<string, list<array{type: string, column_from: int, line_from: int, message: string, file_path: string, ...}>> $byFile
     * @return list<ReportedIssue>
     */
    private static function issues(array $byFile): array
    {
        $issues = [];

        foreach ($byFile as $file => $errors) {
            foreach ($errors as $error) {
                $issues[] = new ReportedIssue($file, $error['line_from'], $error['column_from'], $error['type'], $error['message'], ($error['severity'] ?? 'error') === 'error');
            }
        }

        return $issues;
    }
}
