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

    /**
     * @param string $cwd the project root, where Psalm runs too
     */
    public function __construct(
        public readonly ProjectRuntime $runtime,
        private readonly string $cwd,
    ) {}

    /**
     * The fixtures of a suite whose requirements do not hold, with the first one that does not; or,
     * when fixtures have requirements and nothing can answer them, why. A scoped suite's fixtures left
     * out are answered too, in the same process: only one whose requirements hold is a positive control.
     *
     * @param array<string, string> $sources real path => contents, as the run reads them
     * @return array<string, string>|string real path => reason, or why nothing can be answered
     */
    public static function skipped(Suite $suite, array $sources, string $psalm, string $cwd): array|string
    {
        $byFixture = [];

        foreach ([...$suite->fixtures, ...$suite->scope['others'] ?? []] as $fixture) {
            $requirements = SourceIndex::fromContents($sources[$fixture] ?? (string) @\file_get_contents($fixture))->requirements;

            if ($requirements !== []) {
                $byFixture[$fixture] = $requirements;
            }
        }

        if ($byFixture === []) {
            return [];
        }

        try {
            $self = new self(ProjectRuntime::ofPsalm($psalm), $cwd);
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

        // files, not pipes: nothing the project prints can block either side
        $input = \tmpfile();
        $stdout = \tmpfile();
        $stderr = \tmpfile();

        if ($input === false || $stdout === false || $stderr === false) {
            throw new \RuntimeException('Failed to create temporary files for the process that answers `requires` directives.');
        }

        \fwrite($input, \json_encode(\array_values($questions), \JSON_THROW_ON_ERROR));
        \rewind($input);
        $nonce = \bin2hex(\random_bytes(16));
        $pipes = [];
        $process = \proc_open(
            [\PHP_BINARY, '-d', 'display_errors=stderr', __DIR__ . '/requirements-probe.php', $this->runtime->vendor . '/autoload.php', $nonce],
            [0 => $input, 1 => $stdout, 2 => $stderr],
            $pipes,
            $this->cwd,
        );

        if (!\is_resource($process)) {
            throw new \RuntimeException('Failed to start the process that answers `requires` directives.');
        }

        $exitCode = \proc_close($process);
        \rewind($stdout);
        \rewind($stderr);
        $output = (string) \stream_get_contents($stdout);
        $error = (string) \stream_get_contents($stderr);
        $answers = self::answers($output, $nonce, \count($questions));

        if ($exitCode !== 0 || $answers === null) {
            throw new \RuntimeException(\sprintf(
                "`requires` directives could not be answered with %s/autoload.php (exit code %d).\n%s",
                $this->runtime->vendor,
                $exitCode,
                \trim($error . "\n" . $output) === '' ? '(no output)' : \trim($error . "\n" . $output),
            ));
        }

        foreach (\array_keys($questions) as $i => $key) {
            $this->answers[$key] = $answers[$i];
        }
    }

    /**
     * The answers of this invocation: printed last between its nonce, a list of exactly $count
     * reasons or nulls; null for anything else.
     *
     * @return ?list<?string>
     */
    private static function answers(string $output, string $nonce, int $count): ?array
    {
        $output = \rtrim($output, "\n");

        if (!\str_ends_with($output, $nonce)) {
            return null;
        }

        $start = \strrpos(\substr($output, 0, -\strlen($nonce)), $nonce);

        if ($start === false) {
            return null;
        }

        /** @var mixed $answers */
        $answers = \json_decode(\substr($output, $start + \strlen($nonce), -\strlen($nonce)), true);

        if (!\is_array($answers) || !\array_is_list($answers) || \count($answers) !== $count) {
            return null;
        }

        $valid = [];

        /** @var mixed $answer */
        foreach ($answers as $answer) {
            if ($answer !== null && !\is_string($answer)) {
                return null;
            }

            $valid[] = $answer;
        }

        return $valid;
    }

    /**
     * @param Requirement $requirement
     */
    private static function key(array $requirement): string
    {
        return $requirement['kind'] . "\0" . $requirement['name'] . "\0" . (string) $requirement['constraint'];
    }
}
