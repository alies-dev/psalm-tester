<?php

declare(strict_types=1);

namespace AliesDev\PsalmTester\Suite;

/**
 * `psalm-tester run|bless`. Exit codes: 0 every fixture and the suite pass, 2 a mismatch,
 * 255 something was not checked, 1 a usage error or a refused bless.
 *
 * @internal
 */
final readonly class Cli
{
    private const USAGE = <<<'TXT'
        Usage:
          psalm-tester run [--psalm=PATH] [--format=text|json] [PATH ...]
          psalm-tester bless [--psalm=PATH] FIXTURE ...

        run      Analyses each suite (default: tests/psalm/*/psalm.xml) once. A fixture or a directory
                 inside fixtures/ narrows the display, never the analysis or the exit code.
        bless    Fills assertType('?', ...) and `// error: ?` placeholders from a complete run, then reruns.

        Exit codes: 0 pass, 2 mismatch, 255 not checked, 1 usage error or refused bless.

        TXT;

    private string $cwd;

    /**
     * @param resource $out
     * @param resource $err
     */
    public function __construct(
        string $cwd,
        private mixed $out,
        private mixed $err,
    ) {
        $real = \realpath($cwd);
        $this->cwd = $real === false ? $cwd : $real;
    }

    /**
     * @param list<string> $args without the program name
     */
    public function run(array $args): int
    {
        $options = [];
        $operands = [];

        foreach ($args as $arg) {
            if (\preg_match('/^--(psalm|format)=(.+)$/', $arg, $match) === 1) {
                $options[$match[1]] = $match[2];
            } elseif ($arg === '--help' || $arg === '-h') {
                $operands = ['help'];

                break;
            } elseif (\str_starts_with($arg, '-')) {
                return $this->usageError(\sprintf('Unknown option %s.', $arg));
            } else {
                $operands[] = $arg;
            }
        }

        $command = \array_shift($operands);

        try {
            return match ($command) {
                'run' => $this->runSuites($options, $operands),
                'bless' => (new Bless($this, $this->out, $this->err))->bless($this->psalm($options), $operands),
                'help' => $this->help(),
                default => $this->usageError($command === null ? 'No command given.' : \sprintf('Unknown command %s.', $command)),
            };
        } catch (\InvalidArgumentException $e) {
            return $this->usageError($e->getMessage());
        }
    }

    /**
     * @param list<array{suite: Suite, display: ?list<string>}> $selection
     */
    public function analyse(string $psalm, array $selection): Report
    {
        $producer = new PolyfillProducer($psalm, $this->cwd);
        $verifier = new Verifier($this->cwd);
        $runs = [];

        foreach ($selection as $item) {
            $runs[] = ['result' => $verifier->verify($item['suite'], $producer->produce($item['suite'])), 'display' => $item['display']];
        }

        return new Report($verifier, $runs);
    }

    /**
     * The suites of $paths, each with the fixtures to display (null: all); no path selects every
     * tests/psalm/<suite>/psalm.xml.
     *
     * @param list<string> $paths
     * @return non-empty-list<array{suite: Suite, display: ?list<string>}>
     * @throws \InvalidArgumentException
     */
    public function select(array $paths): array
    {
        $selection = [];

        if ($paths === []) {
            $configs = \glob($this->cwd . '/tests/psalm/*/psalm.xml');

            foreach ($configs === false ? [] : $configs as $config) {
                $suite = Suite::load(\dirname($config));
                $selection[$suite->directory] = ['suite' => $suite, 'display' => null];
            }

            if ($selection === []) {
                throw new \InvalidArgumentException('No suite found: there is no tests/psalm/*/psalm.xml under the current directory.');
            }

            return \array_values($selection);
        }

        foreach ($paths as $path) {
            $suite = Suite::containing($this->absolute($path));
            $real = (string) \realpath($this->absolute($path));
            $display = \array_key_exists($suite->directory, $selection) ? $selection[$suite->directory]['display'] : [];

            if ($display !== null) {
                $display = $real === $suite->directory || $real === $suite->config ? null : [...$display, $real];
            }

            $selection[$suite->directory] = ['suite' => $suite, 'display' => $display];
        }

        return \array_values($selection);
    }

    public function absolute(string $path): string
    {
        return \str_starts_with($path, '/') ? $path : $this->cwd . '/' . $path;
    }

    public function relative(string $path): string
    {
        return (new Verifier($this->cwd))->relative($path);
    }

    /**
     * @param array<string, string> $options
     * @param list<string> $paths
     */
    private function runSuites(array $options, array $paths): int
    {
        $format = $options['format'] ?? 'text';

        if ($format !== 'text' && $format !== 'json') {
            return $this->usageError(\sprintf('Unknown format %s: use text or json.', $format));
        }

        $report = $this->analyse($this->psalm($options), $this->select($paths));
        \fwrite($this->out, $format === 'json' ? $report->json() : $report->text());

        return $report->exitCode();
    }

    /**
     * @param array<string, string> $options
     * @throws \InvalidArgumentException
     */
    private function psalm(array $options): string
    {
        $psalm = isset($options['psalm']) ? $this->absolute($options['psalm']) : $this->cwd . '/vendor/bin/psalm';

        if (!\is_file($psalm)) {
            throw new \InvalidArgumentException(\sprintf('Psalm not found at %s: pass --psalm=PATH.', $psalm));
        }

        return $psalm;
    }

    private function help(): int
    {
        \fwrite($this->out, self::USAGE);

        return 0;
    }

    private function usageError(string $message): int
    {
        \fwrite($this->err, $message . "\n\n" . self::USAGE);

        return 1;
    }
}
