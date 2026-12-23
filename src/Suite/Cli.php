<?php

declare(strict_types=1);

namespace AliesDev\PsalmTester\Suite;

use AliesDev\PsalmTester\ProcessRunner;

/**
 * `psalm-tester run|bless|migrate`. Exit codes: 0 every fixture and the suite pass, 2 a mismatch,
 * 255 something was not checked, 1 a usage error or a refused bless.
 *
 * @internal
 */
final readonly class Cli
{
    private const USAGE = <<<'TXT'
        Usage:
          psalm-tester run [--psalm=PATH] [--format=text|json] [--jobs=N] [--whole-suite] [--verbose] [PATH ...]
          psalm-tester bless [--psalm=PATH] [--local] FIXTURE ...
          psalm-tester migrate [--config=PSALM_XML] [--psalm=PATH] PHPT_DIR SUITE_DIR

        run      Analyses each suite (default: tests/psalm/*/psalm.xml) once, --jobs suites at a time
                 (default: the number of CPU cores). A fixture or a directory inside fixtures/ is a
                 scoped run: Psalm analyses only the selected fixtures and support/, and what needs the
                 whole suite is not checked. --whole-suite analyses the whole suite and only narrows the
                 display. Infos that do not affect the verdict are counted in one line per suite;
                 --verbose (-v) lists each, as the JSON does.
        bless    Fills assertType('?', ...) and `// error: ?` placeholders from a complete run, then reruns.
                 Refuses in CI; where only CI is set (an agent harness), --local says the run is local.
        migrate  Converts 0.4 .phpt fixtures into suite fixtures. --config: the psalm.xml the tests ran
                 with when --ARGS-- names none (default: the one bundled with psalm-tester 0.4).

        Exit codes: 0 pass, 2 mismatch, 255 not checked, 1 usage error or refused bless.

        TXT;

    private string $cwd;

    /**
     * @param resource $out
     * @param resource $err
     * @param string $program how the user invoked psalm-tester, for commands it suggests
     */
    public function __construct(
        string $cwd,
        private mixed $out,
        private mixed $err,
        private string $program = 'psalm-tester',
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

        if (\in_array('--help', $args, true) || \in_array('-h', $args, true)) {
            return $this->help();
        }

        for ($i = 0; $i < \count($args); ++$i) {
            $arg = $args[$i];

            if (\preg_match('/^--(psalm|format|config|jobs)=(.+)$/', $arg, $match) === 1) {
                $options[$match[1]] = $match[2];
            } elseif (\preg_match('/^--(psalm|format|config|jobs)$/', $arg, $match) === 1) {
                // --option value
                if (!isset($args[$i + 1])) {
                    return $this->usageError(\sprintf('%s needs a value.', $arg));
                }

                $options[$match[1]] = $args[++$i];
            } elseif ($arg === '--local' || $arg === '--whole-suite' || $arg === '--verbose') {
                $options[\substr($arg, 2)] = '';
            } elseif ($arg === '-v') {
                $options['verbose'] = '';
            } elseif (\str_starts_with($arg, '-')) {
                return $this->usageError(\sprintf('Unknown option %s.', $arg));
            } else {
                $operands[] = $arg;
            }
        }

        $command = \array_shift($operands);
        $allowed = $command === null ? [] : ['run' => ['psalm', 'format', 'jobs', 'whole-suite', 'verbose'], 'bless' => ['psalm', 'local'], 'migrate' => ['config', 'psalm']][$command] ?? [];

        foreach (\array_keys($options) as $option) {
            if (!\in_array($option, $allowed, true)) {
                return $this->usageError(\sprintf('%s takes no --%s option.', (string) $command, $option));
            }
        }

        try {
            return match ($command) {
                'run' => $this->runSuites($options, $operands),
                'bless' => (new Bless($this, $this->out, $this->err))->bless($this->psalm($options), $operands, isset($options['local'])),
                'migrate' => \count($operands) === 2
                    ? (new Migrate($this->cwd, $this->out))->migrate($operands[0], $operands[1], $options['config'] ?? \dirname(__DIR__) . '/psalm.xml', $this->psalm($options))
                    : $this->usageError('migrate takes a .phpt directory and a suite directory.'),
                default => $this->usageError($command === null ? 'No command given.' : \sprintf('Unknown command %s.', $command)),
            };
        } catch (\InvalidArgumentException $e) {
            return $this->usageError($e->getMessage());
        } catch (\RuntimeException $e) {
            // an unreadable fixture, a config that does not load: nothing was checked
            \fwrite($this->err, 'psalm-tester: ' . $e->getMessage() . "\n");

            return 255;
        }
    }

    /**
     * @param list<array{suite: Suite, display: ?list<string>}> $selection
     * @param bool $scoped a selection inside fixtures/ is analysed alone (with support/), not only displayed
     * @param ?positive-int $jobs suites analysed at a time; null: the number of CPU cores
     */
    public function analyse(string $psalm, array $selection, ?string $jsonCommand = null, bool $scoped = false, ?int $jobs = null): Report
    {
        $verifier = new Verifier($this->cwd);
        $suites = [];
        $displays = [];
        $sources = [];

        foreach ($selection as $item) {
            $suite = $scoped && $item['display'] !== null ? $item['suite']->scoped($item['display']) : $item['suite'];
            $suites[] = $suite;
            $displays[] = $suite->scope === null ? $item['display'] : null;
            $sources[] = $suite->snapshot();
        }

        // what Psalm runs on: the suites whose requirements could be answered, without their skipped fixtures
        $skipped = [];
        $analysed = [];
        $leftOut = [];

        foreach ($suites as $i => $suite) {
            $skip = Requirements::evaluate($suite, $sources[$i], $psalm, $this->cwd);
            $skipped[$i] = $skip;

            if (!\is_string($skip)) {
                $analysed[$i] = $suite;
                $leftOut[] = \array_keys($skip['skipped']);
            }
        }

        $produced = (new PolyfillProducer($psalm, $this->cwd))->produceAll(\array_values($analysed), $jobs ?? \max(1, ProcessRunner::cpuCount()), $leftOut);
        $evidence = \array_combine(\array_keys($analysed), $produced);
        $runs = [];

        foreach ($suites as $i => $suite) {
            $skip = $skipped[$i];
            $runs[] = [
                'result' => \is_string($skip)
                    ? $verifier->verify($suite, new Evidence($skip), $sources[$i], $this->drift($suite, $sources[$i]))
                    : $verifier->verify($suite, $evidence[$i], $sources[$i], $this->drift($suite, $sources[$i]), $skip['skipped'], $skip['control']),
                'display' => $displays[$i],
            ];
        }

        return new Report($verifier, $runs, $jsonCommand);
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
            $absolute = $this->absolute($path);

            // a suite's psalm.xml selects the suite it is in, also when it links to a config elsewhere
            if (\basename($absolute) === 'psalm.xml' && \is_dir(\dirname($absolute) . '/fixtures')) {
                $absolute = \dirname($absolute);
            }

            $suite = Suite::containing($absolute);
            $real = (string) \realpath($absolute);
            $selected = \array_filter($suite->fixtures, static fn(string $fixture): bool => $fixture === $real || \str_starts_with($fixture, $real . '/'));

            if ($real !== $suite->directory && $real !== $suite->config && $selected === []) {
                throw new \InvalidArgumentException(\sprintf('%s selects no fixture of suite %s.', $path, $this->relative($suite->directory)));
            }

            $display = \array_key_exists($suite->directory, $selection) ? $selection[$suite->directory]['display'] : [];

            if ($display !== null) {
                $display = $real === $suite->directory || $real === $suite->config ? null : [...$display, $real];
            }

            $selection[$suite->directory] = ['suite' => $suite, 'display' => $display];
        }

        return \array_values($selection);
    }

    /**
     * How the suite differs from $sources now: changed, added or removed files, psalm.xml included.
     *
     * @param array<string, string> $sources
     * @return list<string>
     */
    public function drift(Suite $suite, array $sources): array
    {
        try {
            $now = Suite::load($suite->directory);
            $now = ($suite->scope === null ? $now : $now->scoped($suite->scope['paths']))->snapshot();
        } catch (\RuntimeException|\InvalidArgumentException $e) {
            return [$e->getMessage()];
        }

        $drift = [];

        foreach ($sources + $now as $file => $_) {
            $change = match (true) {
                !isset($now[$file]) => 'was removed',
                !isset($sources[$file]) => 'appeared',
                $now[$file] !== $sources[$file] => 'changed',
                default => null,
            };

            if ($change !== null) {
                $drift[] = $this->relative($file) . ' ' . $change;
            }
        }

        return $drift;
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

        $jobs = $options['jobs'] ?? null;

        if ($jobs !== null && (\preg_match('/^[1-9]\d*$/', $jobs) !== 1)) {
            return $this->usageError(\sprintf('--jobs takes a whole number of suites from 1 up, not %s.', $jobs));
        }

        $wholeSuite = isset($options['whole-suite']);
        $command = [$this->program, 'run', '--format=json', ...isset($options['psalm']) ? ['--psalm=' . $options['psalm']] : [], ...$wholeSuite ? ['--whole-suite'] : [], ...$paths];
        $quoted = \array_map(static fn(string $word): string => \preg_match('~^[\w./=:@%+,-]+$~', $word) === 1 ? $word : \escapeshellarg($word), $command);
        $report = $this->analyse($this->psalm($options), $this->select($paths), \implode(' ', $quoted), !$wholeSuite, $jobs === null ? null : \max(1, (int) $jobs));
        \fwrite($this->out, $format === 'json' ? $report->json() : $report->text(isset($options['verbose'])));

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
