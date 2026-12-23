<?php

declare(strict_types=1);

namespace AliesDev\PsalmTester\Suite;

use AliesDev\PsalmTester\IssueFormatter;
use AliesDev\PsalmTester\Polyfill\EntryPoint;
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
     * The polyfill is loaded as a `<pluginClass>`, and skipped fixtures are left out, through a copy of
     * psalm.xml beside it (relative paths resolve the same); the suite's psalm.xml is never changed.
     */
    #[\Override]
    public function produce(Suite $suite, array $skipped = []): Evidence
    {
        if ($skipped !== [] && \count($skipped) === \count($suite->fixtures)) {
            return new Evidence('Every fixture of the suite is skipped, so nothing was analysed.');
        }

        $receipt = \sys_get_temp_dir() . '/psalm-tester-receipt-' . \bin2hex(\random_bytes(8)) . '.json';
        $nonce = \bin2hex(\random_bytes(16));
        $config = self::configCopy($suite, $skipped);

        if (!\str_ends_with($config, '.xml')) {
            return new Evidence($config);
        }

        try {
            [$exitCode, $stdout, $stderr] = $this->execute([VerifyPlugin::RECEIPT_ENV => $receipt, VerifyPlugin::NONCE_ENV => $nonce], $config);
            $receiptJson = \is_file($receipt) ? (string) \file_get_contents($receipt) : null;
        } finally {
            @\unlink($receipt);
            @\unlink($config);
        }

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
            $issues[] = new ReportedIssue(IssueFormatter::fileKey($held['file']), $held['line'], $held['column'], $held['type'], $held['message'], $held['severity'] === 'error');
        }

        $problems = $receipt['policy'];
        $explained = $problems !== [];

        foreach ($issues ?? [] as $issue) {
            $explained = $explained || $issue->isError;
        }

        // Psalm exits 2 for errors and for policies such as minTypeCoverage; with neither in sight the
        // reason is only on stderr, and the run must not pass.
        if ($exitCode === 2 && $issues !== null && !$explained) {
            $problems[] = "Psalm exited with code 2 without reporting an error.\n" . (\trim($stderr) === '' ? '(no stderr)' : \rtrim($stderr));
        }

        return new Evidence($failure, $issues, $receipt['psalm'], $receipt['plugins'], $completed, $witnesses, $problems, $unconfirmed);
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
     * Writes the suite's psalm.xml next to it, under a name of its own, with the polyfill's entry
     * point added to <plugins> and the skipped fixtures to <projectFiles><ignoreFiles>.
     *
     * @param list<string> $skipped
     * @return string the copy's path, or why there is none
     */
    private static function configCopy(Suite $suite, array $skipped): string
    {
        $dom = new \DOMDocument();
        $dom->preserveWhiteSpace = true;
        $root = @$dom->load($suite->config) ? $dom->documentElement : null;

        if ($root === null) {
            return 'psalm.xml does not load, so the polyfill plugin cannot be added to it.';
        }

        $namespace = $root->namespaceURI;
        $element = static fn(string $name): \DOMElement => $namespace === null ? $dom->createElement($name) : $dom->createElementNS($namespace, $name);
        $plugins = null;
        $projectFiles = null;

        foreach ($root->childNodes as $child) {
            if ($child instanceof \DOMElement && $child->localName === 'plugins') {
                $plugins = $child;
            } elseif ($child instanceof \DOMElement && $child->localName === 'projectFiles') {
                $projectFiles ??= $child;
            }
        }

        if ($plugins === null) {
            $plugins = $element('plugins');
            $root->appendChild($plugins);
        }

        $entry = $element('pluginClass');
        $entry->setAttribute('class', EntryPoint::class);
        $plugins->appendChild($entry);

        if ($skipped !== []) {
            if ($projectFiles === null) {
                return 'psalm.xml has no <projectFiles>, so the skipped fixtures cannot be left out.';
            }

            $ignore = null;

            foreach ($projectFiles->childNodes as $child) {
                if ($child instanceof \DOMElement && $child->localName === 'ignoreFiles') {
                    $ignore = $child;
                }
            }

            if ($ignore === null) {
                $ignore = $element('ignoreFiles');
                $projectFiles->appendChild($ignore);
            }

            foreach ($skipped as $file) {
                $ignored = $element('file');
                $ignored->setAttribute('name', $file);
                $ignore->appendChild($ignored);
            }
        }

        $copy = \dirname($suite->config) . '/.psalm-tester-' . \bin2hex(\random_bytes(6)) . '.xml';
        $xml = $dom->saveXML();

        if ($xml === false || @\file_put_contents($copy, $xml) !== \strlen($xml)) {
            @\unlink($copy);

            return 'Failed to write a copy of psalm.xml beside it.';
        }

        return $copy;
    }

    /**
     * @param array<string, string> $env
     * @return array{int, string, string}
     */
    private function execute(array $env, string $config): array
    {
        $stdout = \tmpfile();
        $stderr = \tmpfile();

        if ($stdout === false || $stderr === false) {
            throw new \RuntimeException('Failed to create temporary files for Psalm output.');
        }

        $nullDevice = \PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null';
        $pipes = [];
        $process = \proc_open($this->command($config), [0 => ['file', $nullDevice, 'r'], 1 => $stdout, 2 => $stderr], $pipes, $this->projectRoot, $env + \getenv());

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
