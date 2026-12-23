# Changelog

All notable changes to this project are documented here. The format follows
[Keep a Changelog](https://keepachangelog.com/en/1.1.0/). Upgrade steps between versions are in
[UPGRADING.md](UPGRADING.md).

## [Unreleased]

### Added

- `vendor/bin/psalm-tester` with `run`, `bless` and `migrate`: suites of plain PHP fixtures (`tests/psalm/<suite>/`)
  analysed in place by one Psalm process per suite, with `// error:` markers and `Psalm\Testing\assertType()`.
  Exit code 0 when everything passes, 2 for a mismatch, 255 when anything was not checked. See
  [1.0 suites](README.md#10-suites).
- A polyfill Psalm plugin that reports the analysed files, the registered plugins and what each `assertType()` saw,
  on Psalm 6.10 and 7. Each run writes a copy of the suite's `psalm.xml` beside it (`.psalm-tester-*.xml`, removed
  afterwards) that lists the polyfill as a `<pluginClass>`, so Psalm autoloads it like any plugin: psalm-tester must
  be installed in the project the Psalm binary analyses.
- `run --jobs=N` runs N suites at a time (default: the CPU cores), each Psalm process with its own cache and
  temporary directory; the output is the same for any N.
- `run <fixture or directory inside fixtures/>` is a scoped run: Psalm analyses only those fixtures and `support/`,
  and what needs the whole suite (unused code, `ClassMustBeFinal`, issues elsewhere, policies such as
  `minTypeCoverage`) is listed as not checked. `--whole-suite` analyses the whole suite and narrows only the display.
- `--format=json` has a `version`, every issue with what became of it, and structured reasons.
- `run` sums up errors outside the suite's files in one line per issue type and place (Composer package or top-level
  directory), at most ten; `--format=json` keeps every issue. Failures read `path:line: ...`.
- `bless` refuses under a known CI provider; where only `CI` is set (agent harnesses set it), `bless --local` runs.
- `migrate` resolves issues expected `on line %d` from a run of the original `.phpt` and converts
  `@psalm-check-type` tags into `assertType()` calls when the migrated suite gives them the same verdict.

- Marker lists: `// error: TaintedHtml, TaintedTextWithQuotes "text"`, each listed type taking its own issue. `bless`
  and `migrate` write them where a line has several expectations.
- `// psalm-tester: requires vendor/package [constraint]`, `requires php <constraint>`, `requires ext-<name>
  [constraint]` and `requires class Name` directives: a fixture whose requirement does not hold is skipped, not
  analysed, and does not fail.
- `migrate` turns `--taint-analysis` into a taint suite (`runTaintAnalysis="true"`), and the configs it writes set
  `hideExternalErrors="true"` and suppress `ClassMustBeFinal`, as 0.4's file arguments did.
- `migrate` turns `--SKIPIF--` scripts it can read (package, version and class tests, also in static helpers) into
  `requires` directives, and places identical `on line %d` expectations together.

### Changed

- `ext-dom`, `ext-libxml`, `ext-simplexml`, `ext-tokenizer`, `composer/semver` and `nikic/php-parser` (the last two
  already required by Psalm) are now required; `ext-pcntl` is suggested (an interrupted run removes its files). The
  `.phpt` API of 0.4 is unchanged. Suites are not supported on Windows yet.

## [0.4.0] (2026-09-30)

### Added

- `PsalmPhptTestCase`: implement `phptDirectory()` to get fixture discovery, SKIPIF handling, one batched Psalm run,
  and PHPUnit `--filter` narrowing (only the selected fixtures are analyzed).
- New API: `Phpt`, `Expectation`, `PsalmTester::create()` with `with*()` methods, and `run()` / `runOne()` returning a
  `Result` with an `Outcome`, the formatted output and structured `Issue`s.
- `--XFAIL--` section: an expected failure reports as incomplete, and as a failure once it passes.
- `withTimeout()` kills a hung Psalm run with its child processes (on Windows, only the Psalm process itself) and
  reports its tests as errors.
- `withConcurrency()`, `withWorkingDirectory()`, `withEnv()`.
- `--CONFLICTS--` section (php-src semantics): the fixture gets its own Psalm run, runs sharing a key never overlap,
  and `all` runs alone. `--DESCRIPTION--` and `--CREDITS--` are accepted and ignored.
- A failure summary above PHPUnit's diff: `missing` and `unexpected` issues (with the code line) and `CheckType`
  mismatches as expected versus actual type.
- `PsalmPhptTestCase` prints one start line on STDERR: `psalm-tester: N phpt files (S skipped), G Psalm runs`.
- Argument order no longer splits Psalm runs, unless an option takes its value as a separate word.

### Changed

- `vimeo/psalm` (`^6.10 || ^7.0.0-beta16`) and `composer-runtime-api` (`^2`) are now required dependencies.
- Faster suites: `--SKIPIF--` scripts run concurrently, Psalm runs go through a bounded process runner (no shell, one
  run per argument set), and each run gets `--no-cache` with its own cache directory. psalm-plugin-laravel's type
  suite (758 fixtures) went from 28.6s to about 10s wall time, and to about 4.6s with `--filter` on one test.
- `--ARGS--` is appended to the configured arguments instead of replacing them; a `--config` in it replaces the
  configured config.
- Arguments no longer go through a shell: `withArguments()` takes one argument per parameter and `--ARGS--` is split
  into words.
- A repeated section throws `Duplicate section --X--` instead of silently replacing the earlier one. `--CLEAN--`,
  `--ENV--` and `--INI--` get an explicit "not supported by psalm-tester" message.

### Removed

- `--EXPECT_EXTERNAL--` and `--EXPECTF_EXTERNAL--` sections, now rejected as not supported: inline the expectation
  into the `.phpt` file.
- Progress output (the `showProgress` parameter of `create()`).

### Fixed

- A crashed Psalm run, an unexpected exit status, output that is not an issue list, or issues reported in other files
  now error the affected tests instead of passing them or throwing.

## [0.3.0] (2026-04-16)

### Added

- Batch execution of many fixtures in one Psalm run.
- Progress output: CLI arguments and test count per batch.
- `--SKIPIF--` section.

## [0.2.0] (2026-02-27)

### Changed

- `vimeo/psalm` (`^6.10 || ^7.0.0-beta16`) and `composer-runtime-api` (`^2`) are now required dependencies.
- Updated dependencies.

[Unreleased]: https://github.com/alies-dev/psalm-tester/compare/0.4.0...HEAD
[0.4.0]: https://github.com/alies-dev/psalm-tester/compare/0.3.0...0.4.0
[0.3.0]: https://github.com/alies-dev/psalm-tester/compare/0.2.0...0.3.0
[0.2.0]: https://github.com/alies-dev/psalm-tester/releases/tag/0.2.0
