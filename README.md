# Psalm Tester

[![Latest Stable Version](https://poser.pugx.org/alies-dev/psalm-tester/v/stable.png)](https://packagist.org/packages/alies-dev/psalm-tester)
[![Total Downloads](https://poser.pugx.org/alies-dev/psalm-tester/downloads.png)](https://packagist.org/packages/alies-dev/psalm-tester)
[![psalm-level](https://shepherd.dev/github/alies-dev/psalm-tester/level.svg)](https://shepherd.dev/github/alies-dev/psalm-tester)
[![type-coverage](https://shepherd.dev/github/alies-dev/psalm-tester/coverage.svg)](https://shepherd.dev/github/alies-dev/psalm-tester)

Regression tests for what Psalm reports, written as `.phpt` files and run by PHPUnit.
Each file holds a PHP snippet and the exact issues Psalm must report for it, type assertions included.
It is built for authors of Psalm plugins and stubs, who need to pin inferred types and issues
without hand-writing a PHPUnit test and a Psalm invocation per case.

Changes: [CHANGELOG.md](CHANGELOG.md). Upgrading from 0.3: [UPGRADING.md](UPGRADING.md).

New in 1.0: suites of plain PHP fixtures checked by `vendor/bin/psalm-tester`, see [1.0 suites](#10-suites). The
`.phpt` test case below keeps working unchanged.

## Quick start

```shell
composer require --dev alies-dev/psalm-tester
```

Requires PHP 8.2+ with `ext-dom`, `ext-libxml`, `ext-simplexml` and `ext-tokenizer`, and PHPUnit 11, 12 or 13;
installs Psalm 6.10+ or 7. `ext-pcntl` is suggested: with it an interrupted suite run removes its files.

A fixture, `tests/Psalm/phpt/array_values.phpt`:

```phpt
--FILE--
<?php

$_list = array_values(['a' => 1, 'b' => 2]);
/** @psalm-check-type-exact $_list = non-empty-list<1|2> */
--EXPECT--
```

The empty `--EXPECT--` means "Psalm reports no issues", so the test passes exactly when the inferred type matches.

A test case, `tests/Psalm/PsalmTest.php`:

```php
<?php

declare(strict_types=1);

namespace App\Tests\Psalm;

use AliesDev\PsalmTester\PsalmPhptTestCase;

final class PsalmTest extends PsalmPhptTestCase
{
    protected static function phptDirectory(): string
    {
        return __DIR__ . '/phpt';
    }
}
```

Every `*.phpt` file under `phptDirectory()` (recursively) becomes one data set of `testPhpt`, named by its path relative
to that directory. Only the selected data sets are analyzed, so `--filter` also makes the Psalm run cheaper:

```shell
vendor/bin/phpunit tests/Psalm/PsalmTest.php
vendor/bin/phpunit --filter array_values                  # every data set whose name matches
vendor/bin/phpunit --filter 'testPhpt@array_values.phpt'  # exactly one data set
```

At the start of the batch, one STDERR line sums it up, e.g. `psalm-tester: 3 phpt files (0 skipped), 2 Psalm runs`.

Do not pass a directory holding fixtures on the command line (`vendor/bin/phpunit tests/Psalm`): PHPUnit then also
runs every `.phpt` file as its own PHPT test, executing the code instead of analyzing it. A `<directory>` in
`phpunit.xml` is safe, since it collects only `*Test.php` by default.

Had the tag said `list<int>`, the test would fail with a summary (`type`, `missing` and `unexpected` issues) above
PHPUnit's diff:

```
Psalm reported what the expectation did not list, or missed what it did:
  type        line 5  $_list: expected list<int>, actual non-empty-list<1|2>
Failed asserting that two strings are identical.
--- Expected
+++ Actual
@@ @@
-''
+'CheckType on line 5: Checked variable $_list = list<int> does not match $_list = non-empty-list<1|2>'
```

## Writing fixtures

The expectation is one `<IssueType> on line <n>: <message>` line per issue, sorted by line and column, with line
numbers counted from the top of the `.phpt` file. The default config ([src/psalm.xml](src/psalm.xml)) is strict
(`errorLevel="1"`, `findUnusedCode`, ...), hence `$_list`: an unread `$list` would add an `UnusedVariable` issue.

### Writing type assertions

[`@psalm-check-type-exact`](https://psalm.dev/docs/annotating_code/supported_annotations/) compares types
semantically: `1|2` equals `2|1`, but `list<int>` differs from `non-empty-list<int>`. Unlike a traced type, it does
not depend on how a Psalm version prints types.

- Put the tag on its own line right after the statement that sets the variable, at top level or inside a function
  body. On a class or method docblock it is silently ignored.
- The variable must exist at that point, or Psalm reports `InvalidDocblock`.
- To find the type, add `/** @psalm-trace $x */` temporarily, copy the traced type into the tag, remove the trace.
- Plain `@psalm-check-type` only checks that the actual type is contained in the given one.

### Other expectations

Leave out what should not be pinned, such as a line number that shifts when the fixture is edited:

```phpt
--FILE--
<?php

echo str_repeat('-', '3');
--EXPECTF--
InvalidScalarArgument on line %d: Argument 2 of str_repeat expects int, but '3' provided
```

Skip on an environment condition, pass extra Psalm arguments, and document a known wrong result:

```phpt
--SKIPIF--
<?php if (PHP_VERSION_ID < 80400) { echo 'skip requires PHP 8.4'; }
--ARGS--
--config=tests/Psalm/psalm-lenient.xml
--XFAIL--
Psalm does not evaluate explode() on literal strings
--FILE--
<?php

$_parts = explode(',', 'a,b');
/** @psalm-check-type-exact $_parts = list{'a', 'b'} */
--EXPECT--
```

Fixtures with the same arguments share one Psalm run and symbol table, so keep class and function names unique, or
give a fixture its own run with `--CONFLICTS--`.

## Supported phpt sections

The format comes from php-src ([phpt file layout](https://qa.php.net/phpt_details.php),
[writing tests](https://php.github.io/php-src/miscellaneous/writing-tests.html),
[run-tests.php](https://github.com/php/php-src/blob/master/run-tests.php)). psalm-tester supports a subset, with
Psalm semantics:

| Section | In psalm-tester |
|---|---|
| `--TEST--`, `--DESCRIPTION--`, `--CREDITS--` | Optional, ignored. |
| `--FILE--` | Required. Code that Psalm analyzes; it is never executed. |
| `--EXPECT--` | Compared byte for byte with the output. Unlike php-src, neither side is trimmed. |
| `--EXPECTF--` | Matched with PHPUnit's [`assertStringMatchesFormat()`](https://docs.phpunit.de/en/11.5/assertions.html#assertstringmatchesformat) (`%d`, `%s`, `%a`, ...). |
| `--ARGS--` | Psalm CLI arguments (php-src: script arguments), appended to the tester's. See below. |
| `--SKIPIF--` | PHP script run in its own process. Output starting with `skip` (case insensitive) skips the test, the rest being the reason. php-src's `xfail`, `warn` and `info` prefixes are not recognized. |
| `--XFAIL--` | Why the output is expected to mismatch. Mismatch: PHPUnit incomplete. Match: PHPUnit failure (php-src only warns). |
| [`--CONFLICTS--`](https://qa.php.net/phpt_details.php#conflicts) | Keys, one per line. The fixture gets its own Psalm run; runs sharing a key never overlap, and `all` runs alone. |
| `--EXPECT_EXTERNAL--`, `--EXPECTF_EXTERNAL--`, `--CLEAN--`, `--ENV--`, `--INI--` | Rejected as "not supported by psalm-tester". |

Any other section throws "Unknown section", and a repeated one "Duplicate section"; either errors only that test.

`--ARGS--` is split into words like a shell would (quotes and backslashes work, nothing is expanded) and appended to
the tester's arguments. A config option in it (`--config=x`, `--config x`, `-c x`) replaces the configured one.
The tester passes the files itself, so `-f` and paths are rejected.

## Configuring the tester

Override `tester()` in the test case (importing `AliesDev\PsalmTester\PsalmTester`). Every `with*()` method returns
a configured copy:

```php
protected static function tester(): PsalmTester
{
    return PsalmTester::create()
        ->withConfig(__DIR__ . '/psalm.xml')
        ->withTimeout(120.0);
}
```

A plugin's `tests/Psalm/psalm.xml` needs no `<projectFiles>`:

```xml
<?xml version="1.0"?>
<psalm errorLevel="1" findUnusedCode="false" xmlns="https://getpsalm.org/schema/config">
    <plugins>
        <pluginClass class="Psalm\PhpUnitPlugin\Plugin"/>
    </plugins>
</psalm>
```

| Method | Default |
|---|---|
| `withPsalm(string $binary)` | the installed `vimeo/psalm` binary |
| `withConfig(string $psalmXml)` | the strict [src/psalm.xml](src/psalm.xml) |
| `withArguments(string ...$args)` | `'--no-progress', '--no-diff'`; one argument per parameter, no shell |
| `withTimeout(?float $seconds)` | no timeout; an expired run is killed with its child processes (on Windows, only the Psalm process) |
| `withConcurrency(int $n)` | one per CPU core; bounds concurrent SKIPIF scripts and Psalm runs |
| `withWorkingDirectory(string $dir)` | the current one; relative `--config` paths resolve against it |
| `withEnv(array $env)` | none; extra variables for Psalm and SKIPIF processes |
| `withTemporaryDirectory(string $dir)` | `<system temp dir>/psalm_test` |

## Using PsalmTester directly

`PsalmPhptTestCase` is a thin layer over `PsalmTester::run()`, which takes an iterable of `Phpt` and returns a `Result`
per key. `runOne()` runs a single one:

```php
<?php

declare(strict_types=1);

use AliesDev\PsalmTester\Expectation;
use AliesDev\PsalmTester\Phpt;
use AliesDev\PsalmTester\PsalmTester;

require __DIR__ . '/vendor/autoload.php';

$result = PsalmTester::create()->runOne(new Phpt(
    code: "<?php\necho str_repeat('-', '3');",
    expectation: Expectation::exact(''),
));

echo $result->outcome->name, "\n", $result->output, "\n";
```

```
Failed
InvalidScalarArgument on line 2: Argument 2 of str_repeat expects int, but '3' provided
```

`Outcome` is `Passed`, `Failed`, `Skipped`, `XFailed`, `XPassed` or `Error`; `$result->reason` explains the last
four, `$result->issues` holds each issue's type, line, column and message, and `$result->assert()` reports the result
to PHPUnit. `Phpt::fromFile()` loads a fixture.

## How tests run

- SKIPIF scripts run first, concurrently. The rest is analyzed with one Psalm run per distinct argument set, so an
  expensive plugin boot is paid once per set; up to `withConcurrency()` runs go at once. Flag order does not split a
  set, unless an option takes its value as a separate word (`--config x`, `-c x`, `--root x`, `-r x`, `--printer x`).
- Each run gets `--no-cache` and its own `XDG_CACHE_HOME` and temp directory, but an explicit `<cacheDirectory>` in
  `psalm.xml` takes precedence: `Config::getGlobalCacheDirectory()` then returns the same path in every concurrent
  run, so a plugin writing there must handle concurrent writers.
- A run that crashes, exits with a status other than 0 or 2, prints something other than Psalm's JSON issue list,
  reports issues in other files, or times out gives `Outcome::Error` to each of its tests. It never passes.

## 1.0 suites

`vendor/bin/psalm-tester` checks a Psalm plugin against suites of plain PHP fixtures, on Psalm 6.10 and 7 (suites are
not supported on Windows yet). Psalm
analyses each suite once, in place and as a project, with a polyfill plugin that reports which files it analysed and
what each `assertType()` saw. Nothing passes without that report. The polyfill is a `<pluginClass>` in a copy of the
suite's psalm.xml (its XIncludes expanded) written for the run beside the file psalm.xml resolves to
(`.psalm-tester-*.xml`, removed afterwards), so Psalm autoloads it like any plugin: psalm-tester must be installed in
the project the Psalm binary analyses, or the suite is unchecked. What Psalm reports about the copy is shown at the
line of psalm.xml it came from. An interrupt (Ctrl-C, SIGTERM) removes the copy when PHP has `ext-pcntl`; without it
an interrupted run can leave one behind, so add `.psalm-tester-*.xml` to your `.gitignore`.

### Layout

```text
tests/psalm/default/psalm.xml        # loads the plugin under test, its stubs and the autoloader
tests/psalm/default/fixtures/**.php  # one test per file
tests/psalm/default/support/**.php   # optional shared declarations; an unexpected error there fails the suite
```

```xml
<?xml version="1.0"?>
<psalm errorLevel="1" findUnusedCode="false" xmlns="https://getpsalm.org/schema/config">
    <plugins>
        <pluginClass class="Acme\PsalmPlugin\Plugin"/>
    </plugins>
    <projectFiles>
        <directory name="fixtures"/>
        <directory name="support"/>
    </projectFiles>
</psalm>
```

The plugin under test must be a `<pluginClass>` of the suite. The fixtures of a suite share one analysis, so
clashing declarations or other options go to another suite (`tests/psalm/php82/`, for example). A fixture uses only
its own declarations and `support/`: a class or function that several fixtures need goes to `support/`, since a
scoped run (below) analyses the selected fixtures without the others, and a fixture that relies on another one fails
there (an `UndefinedClass`, say).

### Expectations

```php
<?php // tests/psalm/default/fixtures/Count.php

use function Psalm\Testing\assertType;

assertType('int<0, max>', acme_count([1, 2]));
acme_forbidden(); // error: AcmeForbiddenCall "must not be called"

// error: InvalidArgument
acme_count('x');
```

- `// error: IssueType` or `// error: IssueType "text"` (`#` works too), or a list of them separated by commas,
  such as `// error: TaintedHtml, TaintedTextWithQuotes`. A trailing marker applies to its own line; a marker on a
  line of its own applies to the next line of code, and stacked markers all apply to that line. The text, when
  given, is a substring of the message and belongs to the type before it; it may hold commas. Each listed type takes
  one distinct issue of any severity. A plugin's
  issue types are accepted as written, so a misspelt one shows up as a marker nothing matched.
- `// psalm-tester: requires vendor/package [constraint]`, `// psalm-tester: requires php <constraint>`,
  `// psalm-tester: requires ext-<name> [constraint]` and `// psalm-tester: requires class|interface|trait|enum
  Name` are directives (`// psalm-tester: requires php ^8.4` for a fixture that needs PHP 8.4 syntax, `//
  psalm-tester: requires ext-redis` for one that needs the extension's classes): `//` or `#` comment lines of a fixture before its first statement (after
  `declare(strict_types=1);` if it has one). In a block comment, after a statement or in a `support/` file they
  fail. When one does not hold, the fixture is `SKIPPED` with the reason: it is not analysed (a copy of `psalm.xml`
  beside it ignores the file for that run; `psalm.xml` itself is never changed) and does not fail, though its
  malformed markers and placeholders still do. Requirements are answered for the Composer installation the
  analysing Psalm (`--psalm`) belongs to, in one child PHP process per suite that loads only its `vendor/autoload.php`:
  Composer's `InstalledVersions` (with `composer/semver` for constraints), `PHP_VERSION` and the loaded extensions
  with their `phpversion()`, and `class_exists()`, `interface_exists()`, `trait_exists()` and `enum_exists()` there,
  from the project's directory; never psalm-tester's own process. PHP and extensions go by Composer's platform
  names: `ext-zend-opcache` is Zend OPcache, and a distribution's version suffix is dropped (`8.2.7-1+deb12u1` is
  `8.2.7`), as Composer does. In a scoped run the fixtures left out are answered too: one that would be skipped
  is no positive control. A suite with requirements is unchecked when the Psalm binary is not in a Composer
  `vendor/`, when the path as given and its real path lie in two different ones, or when the child gives no complete
  answer (anything it throws, such as a class that fails to load, is no answer). A suite whose
  fixtures are all skipped is unchecked, and a skipped fixture that still shows up in Psalm's run fails the suite.
- Any other error in the run fails the suite, in fixtures, in `support/` or anywhere else, including occurrences
  Psalm reports once for a group (Psalm 7.45 and later). Unexpected infos are shown and do not fail. A policy that
  fails the run without an issue, such as `minTypeCoverage`, fails the suite too.
- `assertType('T', $value)` passes when the type of `$value` and `T` contain each other and print the same. `T` is
  read in the scope of the call: namespace, `use` imports, `self`, `parent` and template types (`@psalm-type`
  aliases are not resolved). It never changes the inferred type, and Psalm knows the function only through the
  polyfill. Call it by name, imported with `use function` (an alias works) or fully qualified, with its arguments
  by position or by name. A call through a string or a first-class callable checks nothing, so its fixture fails or
  stays unchecked; any string that names `Psalm\Testing\assertType` fails its fixture, since Psalm may not analyse a
  call made through it. An `assertType()`
  that Psalm never analyses, in unreachable code for example, leaves its fixture unchecked. One call analysed with
  different types fails, for example a trait used by two classes or a base class constructor analysed for each
  child class. In a loop Psalm's discarded passes do not count, but a loop Psalm reports twice counts twice
  (a `do while` loop on Psalm 6.10 and 7.0), so its type has to be the same in both.
- Known limit of the polyfill, gone with a native `psalm --verify`: an `assertType()` inside a loop or another pass
  Psalm records passes through Psalm's issue buffer as a `PsalmTesterWitness` info until its file is done, so a
  plugin under test that reads that buffer in `AfterFileAnalysis` can see it. A suite whose `psalm.xml` has a handler
  for `PsalmTesterWitness` is unchecked, and with `reportInfo="false"` such an `assertType()` leaves no witness and
  its fixture is unchecked.
- A fixture without markers or assertions is a valid "no issues" test. A suite still needs one fixture with a marker
  or an `assertType()`, its positive control: without it, a rule that stopped running would pass.

### Commands

```shell
vendor/bin/psalm-tester run                                         # every tests/psalm/*/psalm.xml
vendor/bin/psalm-tester run tests/psalm/default/fixtures/Count.php  # a scoped run: this fixture and support/
vendor/bin/psalm-tester run --whole-suite tests/psalm/default/fixtures/Count.php  # the suite, one fixture printed
vendor/bin/psalm-tester bless tests/psalm/default/fixtures/Count.php
vendor/bin/psalm-tester migrate --config=tests/Psalm/psalm.xml tests/Psalm/phpt tests/psalm/default
```

- `run [PATH ...]`: a path is a suite directory, its `psalm.xml`, a fixture or a directory inside `fixtures/`. A suite
  directory or `psalm.xml` runs the whole suite. A fixture or a directory inside `fixtures/` is a scoped run: Psalm
  analyses only the selected fixtures and `support/`, which is faster on a large suite, and the exit code covers
  them. What needs the whole suite is not checked and listed as `NOT CHECKED`, neither passing nor failing: issues
  of kinds that depend on code elsewhere (unused code, `ClassMustBeFinal`) and any issue outside the selected
  fixtures and `support/`; a marker of such a kind leaves its fixture unchecked. Run the whole suite before pushing.
  `--whole-suite` analyses the whole suite and only narrows which fixtures are printed; failures elsewhere are then
  counted in one line. Suites run `--jobs=N` at a time (default: the number of CPU cores, `1` runs them one by one),
  each in its own Psalm process with its own cache and temporary directory (`XDG_CACHE_HOME`, `TMPDIR`, `TMP`,
  `TEMP`, removed afterwards), so plugins that write there do not race; the output is the same for any `N`, and the
  worst exit code wins. Each Psalm
  process takes its own memory (about 0.9 GB per suite for psalm-plugin-laravel), so lower `--jobs` on a small
  machine. Failures read `path:line: ...`, relative to the working
  directory, under the fixture they belong to. Errors in files Psalm analysed that are not the suite's (a project
  class in `vendor/`, say) fail the suite and are summed up in one line per issue type and place (a Composer package
  `vendor/<vendor>/<package>` or a top-level directory), at most ten lines and a count of the rest. Infos that do not
  affect the verdict are counted in one line per suite, by issue type; `--verbose` (`-v`) lists each under its file,
  and the JSON always does. `--psalm=PATH`
  picks the Psalm binary (default: `vendor/bin/psalm`; `requires` directives are answered for its Composer
  installation), `--format=json` prints the verdict and reasons of every fixture and every issue, with its message.
  A path that selects no fixture is a usage error. The suite's files are read before Psalm starts and checked again
  after it ends: a file edited, added or removed meanwhile leaves the suite unchecked.
- `bless FIXTURE ...`: fills `assertType('?', $x)` with the type Psalm saw and `// error: ?` with the issues on that
  line no other marker takes (a list when there are several), prints the diff, writes the files and reruns the suite. It writes nothing under a
  CI provider (`GITHUB_ACTIONS`, `GITLAB_CI`, `BUILDKITE`, `CIRCLECI`, `TF_BUILD`, `JENKINS_URL`, `TEAMCITY_VERSION`,
  `TRAVIS`, `BITBUCKET_BUILD_NUMBER`, `APPVEYOR`, `CODEBUILD_BUILD_ID`, `DRONE` or `SEMAPHORE` set, even empty), when only `CI`
  is set and `--local` is not given (agent harnesses set `CI`; `--local` says the run is local and reviewed), when
  any fixture of the suite is unchecked, when a placeholder was never analysed or its type cannot
  be written in that scope, or when a `// error: ?` line has no candidate issue (several make a list). A file that changed
  since Psalm read it is not written.
- `migrate PHPT_DIR SUITE_DIR`: turns each `.phpt` file into a fixture: `--FILE--` becomes the code and each
  `IssueType on line N: message` a marker on line N (for `--EXPECTF--`, with the longest literal part of the
  message; several on one line make a list). `--config` names the `psalm.xml` the tests ran with (default: the one
  bundled with 0.4). Each config named in `--ARGS--` gets its own suite, `SUITE_DIR-<config name>`, numbered from `-2`
  when the name is taken; `--taint-analysis` makes it a taint suite, `...-taint`, whose `psalm.xml` sets
  `runTaintAnalysis="true"` (the other suites keep what the config says, as 0.4 did: Psalm 7 runs taint analysis
  unless the config turns it off, Psalm 6 only when it turns it on). The suite's `psalm.xml` is that config with paths
  rebased to the suite (also from a config with `resolveFromConfigFile="false"`), `projectFiles` set to `fixtures/`,
  `findUnusedCode` off unless the config sets it, and two settings that keep 0.4's file arguments' view:
  `hideExternalErrors="true"`, so an issue Psalm reports in `vendor/` about a project class found there is not
  reported (once Psalm reports such an issue at the class itself it comes back in the fixture), and
  `<ClassMustBeFinal errorLevel="suppress"/>` under `issueHandlers`, an issue project mode reports for fixture classes
  and file arguments never did. migrate says so; remove either to test it. A `psalm.xml` already in the suite
  directory is never changed (a ClassMustBeFinal handler the config sets is kept, and migrate names those suites).
  A `--SKIPIF--` script becomes `// psalm-tester: requires` directives when migrate can read it without running it,
  and only when they skip exactly when the script would. It reads one small grammar and flags anything else: an
  optional first statement `require getcwd() . '/vendor/autoload.php';` (any other include, anywhere, is flagged),
  which must be the `vendor/autoload.php` of the Psalm that analyses; then
  `if (...) { echo|print ...; }` statements (no `else`), `exit;`/`return;`, and calls of static helper methods (found
  through the project's class map, read, never loaded) whose bodies keep to the same grammar plus `return` of a
  condition. A condition joins with `!`, `&&` and `||` the probes `class_exists()`, `interface_exists()`,
  `trait_exists()` and `enum_exists()` (with autoloading), `InstalledVersions::isInstalled()` (development packages
  included) and `::satisfies()`, and `version_compare()` of a package's class constant that holds its installed
  release (such as `Application::VERSION`; with a version of fewer than three numbers only `<` and `>=`). Output is
  literals, class constants and the helper's parameters joined with `.`, and must start with "skip". Arguments are
  literal strings, class constants or the helper's parameters, by position or name. A probe before the autoloader is
  flagged, since 0.4 ran it without the project's classes. migrate never runs a `--SKIPIF--` script. A fixture skipped where migrate runs is migrated
  only if it needs no run (no `on line %d`, no `%a`, `%A` or `%r`), and keeps its `@psalm-check-type` tags. Fixtures with
  any other `--SKIPIF--`, `--XFAIL--`, `--CONFLICTS--`, other or unparsable `--ARGS--`, an issue on a line no marker
  can address (inside a string, a comment or inline HTML) or output that is not an issue line are listed and left
  out.

  Two conversions take evidence from Psalm (`--psalm=PATH` picks the binary). Fixtures with `--EXPECTF--` or a
  `@psalm-check-type` docblock first run the way 0.4 ran them; one that does not pass there, or whose run reports another
  number of issues than it expects (a `%a` or `%A` absorbed some), is left out. An issue `on line %d` gets the line of
  the issue it is matched to when every expectation row, fixed line or `%d`, is matched to a distinct issue of that
  run it matches on its own (type, line, message pattern); every such matching must place the same markers, or the
  fixture is left out, and so is one whose expectations use `%r`, which can depend on the rest of the output. Each
  `@psalm-check-type-exact $x = T` and `@psalm-check-type $x = T` becomes `assertType('T', $x);` where Psalm checks
  the tag (after the statement the docblock belongs to, a function declaration included; at the docblock before a
  `return` or `throw` and at the end of a block), on a line of its own at the statement's indentation (on the
  statement's line only when code follows there); the docblock's lines go. The calls import the function with
  `use function Psalm\Testing\assertType;` on a line of its own after the file's header (its `use` statements, or its
  `namespace`, `declare` or opening tag) when nothing else is on the header's last line and no call comes before it;
  otherwise (code on that line, a braced or second namespace, a `use` after code, a local `assertType` or an
  unqualified call to one) they name it in full. Markers follow their lines. Migrate then runs the new
  suite as written and again with the converted fixtures, until no more fixtures go: a converted fixture stays only
  if every call it got passes, as its tag did, and it gets no issue and misses no expected one the unconverted
  fixture did not; a fixture that gets worse once others went (it used their declarations) goes too. A run that
  leaves the suite as a whole unchecked converts nothing: the converted fixtures go and the rest runs again. Plain `@psalm-check-type` only checks containment, so it often fails
  that test and is listed. Also listed: tags on class members or clauses such as `else` and `catch` (ignored by Psalm) or on expressions, docblocks with
  other content, tags in a control structure body without braces, before a `return` or `throw` whose expression
  assigns or calls, on a fetch `assertType()` cannot take, or that the original expects to fail. The results depend
  on where the suite runs: run `migrate` in an environment where that suite can run (`COMPOSER`, the application's
  bootstrap and the like).

### JSON report

`run --format=json` prints one object; `version` changes when a reader would break.

```json
{
  "version": 1,
  "exit": 2,
  "suites": [
    {
      "suite": "tests/psalm/default",
      "psalm": "7.45.2@...",
      "verdict": "fail",
      "exit": 2,
      "scope": null,
      "problems": [{"verdict": "fail", "message": "..."}],
      "not_checked": [],
      "notes": [],
      "issues": [
        {"file": "tests/psalm/default/fixtures/Count.php", "line": 4, "column": 1, "severity": "error",
         "type": "AcmeForbiddenCall", "message": "...", "match": "marker"}
      ],
      "files": [
        {"file": "tests/psalm/default/fixtures/Count.php", "kind": "fixture", "verdict": "fail", "displayed": true,
         "reasons": ["...prose..."], "notes": [],
         "details": [{"file": "...", "kind": "assert_type", "line": 3, "message": "...prose...",
                      "verdict": "different", "expected": "int", "actual": "string"}]}
      ]
    }
  ]
}
```

- `issues` holds every issue Psalm reported, with `match`: `marker` (a marker took it), `unexpected` (in a fixture
  or support file, no marker took it), `outside` (outside the suite's files) or `not_checked` (left to the whole
  suite by a scoped run). `scope` is `{"fixtures": selected, "analysed": completed, "total": M}` for a scoped run.
- `details` gives each reason with its `kind`, `line` (or `null`) and the prose `message`, plus fields of its kind:
  `assert_type` (`verdict`, `expected`, `actual`), `assert_type_conflict` (`actual`, a list), `missing_issue` (`type`,
  `text`), `unexpected_issue` and `unexpected_info` (`column`, `type`, `issue_message`), `malformed_marker`
  (`comment`, `problem`), `whole_suite_marker` (`type`, `text`), and without extra fields `assert_type_not_analysed`,
  `assert_type_unconfirmed`, `assert_type_in_string`, `assert_type_unreadable_call`, `placeholder_marker`,
  `placeholder_assert_type`, `requires_in_support`, `not_analysed`, `not_parsed` and `nothing_proved`. A skipped
  fixture has a `skipped` detail: its reason, at the line of the directive that does not hold.

### Exit codes

| Code | Meaning |
|---|---|
| 0 | Every fixture and the suite pass; skipped fixtures do not count against it. |
| 2 | A mismatch: a wrong type, a missing or unexpected error, a malformed marker, a placeholder, a failed policy. |
| 255 | Something was not checked: a fixture Psalm did not analyse as a project file (`ignoreFiles`, a parse failure, a crash), an `assertType()` it never analysed, a polyfill Psalm cannot autoload, no receipt from the polyfill or one this version does not read, the plugin under test not registered, no positive control, a file changed during the run. Known mismatches are still printed. |
| 1 | A usage error (an unknown option, a path that selects no fixture), bless refused, or migrate failed to write a suite config. |

With several suites, 255 wins over 2, and 2 over 0.
