<?php

declare(strict_types=1);

namespace AliesDev\PsalmTester\Suite;

/**
 * Evaluates `requires` directives for the project the analysing Psalm belongs to, in one child PHP
 * process that loads only that project's vendor/autoload.php: its Composer packages (Composer's
 * InstalledVersions, composer/semver for constraints) and its classes, interfaces, traits and enums
 * as `class_exists()` and its kin answer with autoloading. Answers are kept, so each requirement is
 * asked once.
 *
 * @internal
 * @psalm-import-type Requirement from SourceIndex
 */
final class Requirements
{
    /** @var array<string, ?string> requirement key => reason, null when met */
    private array $answers = [];

    public function __construct(public readonly ProjectRuntime $runtime) {}

    /**
     * The fixtures of a suite whose requirements do not hold, with the first one that does not; or,
     * when fixtures have requirements and nothing can answer them, why.
     *
     * @param array<string, string> $sources real path => contents, as the run reads them
     * @return array<string, string>|string real path => reason, or why nothing can be answered
     */
    public static function skipped(Suite $suite, array $sources, string $psalm): array|string
    {
        $byFixture = [];

        foreach ($suite->fixtures as $fixture) {
            $requirements = SourceIndex::fromContents($sources[$fixture] ?? '')->requirements;

            if ($requirements !== []) {
                $byFixture[$fixture] = $requirements;
            }
        }

        if ($byFixture === []) {
            return [];
        }

        try {
            $self = new self(ProjectRuntime::ofPsalm($psalm));
            $self->ask(\array_merge(...\array_values($byFixture)));
            $skipped = [];

            foreach ($byFixture as $fixture => $requirements) {
                $reason = $self->unmet($requirements);

                if ($reason !== null) {
                    $skipped[$fixture] = $reason;
                }
            }

            return $skipped;
        } catch (\RuntimeException $e) {
            return $e->getMessage();
        }
    }

    /**
     * @param list<Requirement> $requirements
     * @return ?string why the first unmet requirement is not met, null when all hold
     * @throws \RuntimeException when the child process gives no answer
     */
    public function unmet(array $requirements): ?string
    {
        $this->ask($requirements);

        foreach ($requirements as $requirement) {
            $reason = $this->answers[self::key($requirement)] ?? null;

            if ($reason !== null) {
                return $reason;
            }
        }

        return null;
    }

    /**
     * Asks the child process about the requirements not answered yet.
     *
     * @param list<Requirement> $requirements
     * @throws \RuntimeException
     */
    private function ask(array $requirements): void
    {
        $questions = [];

        foreach ($requirements as $requirement) {
            if (!\array_key_exists(self::key($requirement), $this->answers)) {
                $questions[self::key($requirement)] = ['kind' => $requirement['kind'], 'name' => $requirement['name'], 'constraint' => $requirement['constraint']];
            }
        }

        if ($questions === []) {
            return;
        }

        $pipes = [];
        $process = \proc_open([\PHP_BINARY, __DIR__ . '/requirements-probe.php', $this->runtime->vendor . '/autoload.php'], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $this->runtime->vendor);

        if (!\is_resource($process)) {
            throw new \RuntimeException('Failed to start the process that answers `requires` directives.');
        }

        \fwrite($pipes[0], \json_encode(\array_values($questions), \JSON_THROW_ON_ERROR));
        \fclose($pipes[0]);
        $output = (string) \stream_get_contents($pipes[1]);
        $error = (string) \stream_get_contents($pipes[2]);
        \fclose($pipes[1]);
        \fclose($pipes[2]);
        $exitCode = \proc_close($process);

        /** @var mixed $answers */
        $answers = \json_decode($output, true);

        if ($exitCode !== 0 || !\is_array($answers) || \count($answers) !== \count($questions)) {
            throw new \RuntimeException(\sprintf("`requires` directives could not be answered with %s/autoload.php (exit code %d).\n%s", $this->runtime->vendor, $exitCode, \trim($error . "\n" . $output)));
        }

        foreach (\array_keys($questions) as $i => $key) {
            /** @var mixed $answer */
            $answer = $answers[$i] ?? null;
            $this->answers[$key] = \is_string($answer) ? $answer : null;
        }
    }

    /**
     * @param Requirement $requirement
     */
    private static function key(array $requirement): string
    {
        return $requirement['kind'] . "\0" . $requirement['name'] . "\0" . (string) $requirement['constraint'];
    }
}
