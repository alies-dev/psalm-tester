<?php

declare(strict_types=1);

namespace AliesDev\PsalmTester\Suite;

use Composer\InstalledVersions;
use PhpParser\Error;
use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Stmt;
use PhpParser\NodeFinder;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitor\NameResolver;
use PhpParser\ParserFactory;

/**
 * Reads a 0.4 `--SKIPIF--` script as `requires` directives without running it, and only where the
 * directives skip exactly when the script would. The script and the static helper methods it calls
 * (found through the project's autoloader, read, never loaded) may include `.../vendor/autoload.php`
 * and test `class_exists()`, `interface_exists()`, `trait_exists()` and `enum_exists()` (autoloading),
 * `InstalledVersions::isInstalled()` (development packages included) and `::satisfies()`, and
 * `version_compare()` of a package's class constant that holds its installed release version (such
 * as `Application::VERSION`), with literal strings and class constants. The script skips when it
 * prints output that starts with "skip". The directives are the literals that hold in every case the
 * script does not skip, and only if they also imply that it does not skip; anything else is not
 * recognised.
 *
 * @internal
 * @psalm-type Atom = array{kind: 'package'|'class'|'interface'|'trait'|'enum', name: string, constraint: ?string, single: bool}
 * @psalm-type Formula = list<mixed> ['const', bool], ['atom', int], ['not', Formula] or ['and'|'or', Formula, Formula]
 */
final class SkipIfScript
{
    private const MAX_DEPTH = 6;
    private const VERSION_OPERATORS = ['<' => '<', 'lt' => '<', '<=' => '<=', 'le' => '<=', '>' => '>', 'gt' => '>', '>=' => '>=', 'ge' => '>=', '==' => '==', 'eq' => '==', '!=' => '!=', 'ne' => '!=', '<>' => '!='];
    private const NEGATED = ['<' => '>=', '<=' => '>', '>' => '<=', '>=' => '<', '==' => '!=', '!=' => '=='];

    /** @var list<Atom> */
    private array $atoms = [];

    /** @var array<string, list<Stmt>> */
    private array $classes = [];

    /** Whether the script has included the project's autoloader: 0.4 ran it without the project otherwise. */
    private bool $bootstrapped = false;

    /** @var list<string> packages the condition being read has found installed, on the way to the current expression */
    private array $installed = [];

    private function __construct(
        private readonly ProjectRuntime $runtime,
        private readonly string $cwd,
    ) {}

    /**
     * @return list<string> the directive texts after `psalm-tester: `, such as `requires laravel/ai`
     * @throws \DomainException naming why the script is not recognised
     */
    public static function directives(string $script, ProjectRuntime $runtime, string $cwd): array
    {
        $self = new self($runtime, $cwd);
        $statements = \array_values(\array_filter(
            $self->parse($script, 'the --SKIPIF-- script'),
            static fn(Stmt $statement): bool => !$statement instanceof Stmt\Nop && !($statement instanceof Stmt\InlineHTML && \trim($statement->value) === ''),
        ));

        // the bootstrap is the first statement or there is none
        $first = $statements[0] ?? null;

        if ($first instanceof Stmt\Expression && $first->expr instanceof Expr\Include_) {
            $self->bootstrap($first->expr);
            \array_shift($statements);
        }

        [$skip] = $self->execute($statements, ['const', true], [], null, 0);

        return $self->requirements(['not', $skip]);
    }

    /**
     * @return list<Stmt>
     * @throws \DomainException
     */
    private function parse(string $code, string $what): array
    {
        try {
            $statements = (new ParserFactory())->createForNewestSupportedVersion()->parse($code) ?? [];
            $traverser = new NodeTraverser();
            $traverser->addVisitor(new NameResolver());

            /** @var list<Stmt> */
            return $traverser->traverse($statements);
        } catch (Error $e) {
            throw new \DomainException(\sprintf('%s does not parse: %s', $what, $e->getRawMessage()));
        }
    }

    /**
     * Runs statements on formulas: the condition to reach them, whether they echo (skip), whether
     * they fall through, and what they return under which condition.
     *
     * @param list<Stmt> $statements
     * @param Formula $reach
     * @param array<string, string> $variables
     * @return array{Formula, Formula, list<array{Formula, Formula}>} skip, fall through, returns
     * @throws \DomainException
     */
    private function execute(array $statements, array $reach, array $variables, ?string $class, int $depth): array
    {
        $skip = ['const', false];
        $returns = [];
        $installed = $this->installed;

        try {
            return $this->executeStatements($statements, $reach, $variables, $class, $depth, $skip, $returns);
        } finally {
            $this->installed = $installed;
        }
    }

    /**
     * @param list<Stmt> $statements
     * @param Formula $reach
     * @param array<string, string> $variables
     * @param Formula $skip
     * @param list<array{Formula, Formula}> $returns
     * @return array{Formula, Formula, list<array{Formula, Formula}>}
     * @throws \DomainException
     */
    private function executeStatements(array $statements, array $reach, array $variables, ?string $class, int $depth, array $skip, array $returns): array
    {
        foreach ($statements as $statement) {
            if ($statement instanceof Stmt\Nop || ($statement instanceof Stmt\InlineHTML && \trim($statement->value) === '')) {
                continue;
            }

            if ($statement instanceof Stmt\Expression && $statement->expr instanceof Expr\Include_) {
                throw new \DomainException('--SKIPIF-- includes a file other than the vendor/autoload.php of the Psalm that analyses, first');
            }

            $output = $statement instanceof Stmt\Echo_ && \count($statement->exprs) === 1 ? $statement->exprs[0]
                : ($statement instanceof Stmt\Expression && $statement->expr instanceof Expr\Print_ ? $statement->expr->expr : null);

            if ($output !== null) {
                // 0.4 skips when the output, trimmed, starts with "skip"
                if (\stripos(\ltrim($this->output($output, $variables, $class, $depth)), 'skip') !== 0) {
                    throw new \DomainException('--SKIPIF-- prints output that does not start with "skip"');
                }

                $skip = self::or($skip, $reach);

                continue;
            }

            if ($statement instanceof Stmt\Expression && $statement->expr instanceof Expr\StaticCall) {
                [, $effect] = $this->evaluate($statement->expr, $variables, $class, $depth);
                $skip = self::or($skip, self::and($reach, $effect));

                continue;
            }

            if (($statement instanceof Stmt\Expression && $statement->expr instanceof Expr\Exit_ && $statement->expr->expr === null && $class === null)
                || ($statement instanceof Stmt\Return_ && $statement->expr === null)) {
                $returns[] = [$reach, ['const', false]];
                $reach = ['const', false];

                continue;
            }

            if ($statement instanceof Stmt\Return_ && $class !== null) {
                [$value, $effect] = $this->evaluate($statement->expr, $variables, $class, $depth);
                $skip = self::or($skip, self::and($reach, $effect));
                $returns[] = [$reach, $value];
                $reach = ['const', false];

                continue;
            }

            if ($statement instanceof Stmt\If_ && $statement->elseifs === [] && $statement->else === null) {
                [$condition, $effect] = $this->evaluate($statement->cond, $variables, $class, $depth);
                $skip = self::or($skip, self::and($reach, $effect));
                [$thenSkip, $thenFall, $thenReturns] = $this->execute($statement->stmts, self::and($reach, $condition), $variables, $class, $depth);
                $skip = self::or($skip, $thenSkip);
                $returns = [...$returns, ...$thenReturns];
                $reach = self::or($thenFall, self::and($reach, ['not', $condition]));

                // after `if (!isInstalled('p')) { return; }` the rest runs with the package installed
                $guard = $thenFall === ['const', false] ? $this->installedBy($statement->cond, false, $variables, $class, $depth) : null;

                if ($guard !== null) {
                    $this->installed[] = $guard;
                }

                continue;
            }

            throw new \DomainException('--SKIPIF-- does something other than test for packages, versions and classes');
        }

        return [$skip, $reach, $returns];
    }

    /**
     * @param array<string, string> $variables
     * @return array{Formula, Formula} the value as a condition, and when evaluating it echoes
     * @throws \DomainException
     */
    private function evaluate(Expr $expr, array $variables, ?string $class, int $depth): array
    {
        $none = ['const', false];

        if ($expr instanceof Expr\BooleanNot) {
            [$value, $effect] = $this->evaluate($expr->expr, $variables, $class, $depth);

            return [['not', $value], $effect];
        }

        if ($expr instanceof Expr\BinaryOp\BooleanAnd || $expr instanceof Expr\BinaryOp\LogicalAnd || $expr instanceof Expr\BinaryOp\BooleanOr || $expr instanceof Expr\BinaryOp\LogicalOr) {
            $and = $expr instanceof Expr\BinaryOp\BooleanAnd || $expr instanceof Expr\BinaryOp\LogicalAnd;
            [$left, $leftEffect] = $this->evaluate($expr->left, $variables, $class, $depth);
            // the right side runs only when the left one does not decide: after `isInstalled(p) &&` or
            // `!isInstalled(p) ||`, the package is installed there
            $guard = $this->installedBy($expr->left, $and, $variables, $class, $depth);
            $installed = $this->installed;

            if ($guard !== null) {
                $this->installed[] = $guard;
            }

            try {
                [$right, $rightEffect] = $this->evaluate($expr->right, $variables, $class, $depth);
            } finally {
                $this->installed = $installed;
            }

            // the right side runs only when the left one does not decide
            return [
                $and ? self::and($left, $right) : self::or($left, $right),
                self::or($leftEffect, self::and($and ? $left : ['not', $left], $rightEffect)),
            ];
        }

        if ($expr instanceof Expr\ConstFetch && \in_array($expr->name->toLowerString(), ['true', 'false'], true)) {
            return [['const', $expr->name->toLowerString() === 'true'], $none];
        }

        if ($expr instanceof Expr\FuncCall && $expr->name instanceof Node\Name) {
            $function = self::builtin($expr->name);
            $arguments = $expr->getArgs();
            $kind = match ($function) {
                'class_exists' => 'class',
                'interface_exists' => 'interface',
                'trait_exists' => 'trait',
                'enum_exists' => 'enum',
                default => null,
            };

            if ($kind !== null) {
                $bound = self::bind($arguments, [$kind, 'autoload'], (string) $function);

                // without autoloading the answer depends on what ran before
                if (isset($bound['autoload']) && !self::isTrue($bound['autoload'])) {
                    throw new \DomainException(\sprintf('--SKIPIF-- calls %s() without autoloading', (string) $function));
                }

                $name = \ltrim($this->string($bound[$kind] ?? throw new \DomainException(\sprintf('--SKIPIF-- calls %s() without a name', (string) $function)), $variables, $class, $depth), '\\');

                return [$this->atom(['kind' => $kind, 'name' => $name, 'constraint' => null, 'single' => false]), $none];
            }

            if ($function === 'version_compare') {
                $bound = self::bind($arguments, ['version1', 'version2', 'operator'], $function);

                if (!isset($bound['version1'], $bound['version2'], $bound['operator']) || !$bound['version1'] instanceof Expr\ClassConstFetch) {
                    throw new \DomainException('--SKIPIF-- calls version_compare() other than with a class constant, a version and an operator');
                }

                return [$this->atom($this->versionAtom(
                    $bound['version1'],
                    $this->string($bound['version2'], $variables, $class, $depth),
                    $this->string($bound['operator'], $variables, $class, $depth),
                    $class,
                    $depth,
                )), $none];
            }

            if ($function === null) {
                throw new \DomainException(\sprintf('--SKIPIF-- calls %s(), which may not be the PHP function of that name', $expr->name->toString()));
            }
        }

        if ($expr instanceof Expr\StaticCall && $expr->name instanceof Node\Identifier) {
            $target = $this->className($expr->class, $class);
            $method = $expr->name->toLowerString();
            $arguments = $expr->getArgs();

            if ($target === InstalledVersions::class && $method === 'isinstalled') {
                $bound = self::bind($arguments, ['packageName', 'includeDevRequirements'], 'InstalledVersions::isInstalled');

                if (isset($bound['includeDevRequirements']) && !self::isTrue($bound['includeDevRequirements'])) {
                    throw new \DomainException('--SKIPIF-- calls InstalledVersions::isInstalled() without development packages');
                }

                return [$this->atom(['kind' => 'package', 'name' => $this->string($bound['packageName'] ?? throw new \DomainException('--SKIPIF-- calls InstalledVersions::isInstalled() without a package'), $variables, $class, $depth), 'constraint' => null, 'single' => false]), $none];
            }

            if ($target === InstalledVersions::class && $method === 'satisfies') {
                $bound = self::bind($arguments, ['parser', 'packageName', 'constraint'], 'InstalledVersions::satisfies');

                if (!isset($bound['parser'], $bound['packageName'], $bound['constraint']) || !$this->isVersionParser($bound['parser'], $class)) {
                    throw new \DomainException('--SKIPIF-- calls InstalledVersions::satisfies() other than with a new VersionParser(), a package and a constraint');
                }

                $package = $this->string($bound['packageName'], $variables, $class, $depth);

                // Composer throws for a package that is not installed: 0.4 then ran the fixture, a requirement would skip it
                if (!\in_array($package, $this->installed, true)) {
                    throw new \DomainException('--SKIPIF-- calls InstalledVersions::satisfies() for a package it has not found installed first (Composer throws there, and 0.4 then ran the fixture)');
                }

                return [$this->atom([
                    'kind' => 'package',
                    'name' => $package,
                    'constraint' => $this->string($bound['constraint'], $variables, $class, $depth),
                    'single' => false,
                ]), $none];
            }

            if ($target === InstalledVersions::class) {
                throw new \DomainException(\sprintf('--SKIPIF-- calls InstalledVersions::%s(), which it cannot read', $expr->name->toString()));
            }

            return $this->call($target, $method, \array_values($arguments), $variables, $class, $depth);
        }

        throw new \DomainException('--SKIPIF-- does something other than test for packages, versions and classes');
    }

    /**
     * A static helper method, read from its source with its parameters bound to literal arguments.
     *
     * @param list<Node\Arg> $arguments
     * @param array<string, string> $variables
     * @return array{Formula, Formula}
     * @throws \DomainException
     */
    private function call(string $target, string $method, array $arguments, array $variables, ?string $class, int $depth): array
    {
        if ($depth >= self::MAX_DEPTH) {
            throw new \DomainException('--SKIPIF-- calls helpers too deep to read');
        }

        if (!$this->bootstrapped) {
            throw new \DomainException('--SKIPIF-- tests the project before it includes vendor/autoload.php, so 0.4 ran it without the project\'s classes');
        }

        foreach ($this->classStatements($target) as $member) {
            if (!$member instanceof Stmt\ClassMethod || $member->name->toLowerString() !== $method || !$member->isStatic()) {
                continue;
            }

            $bound = [];
            $byName = [];
            $positional = [];

            foreach ($arguments as $argument) {
                if ($argument->unpack || $argument->byRef) {
                    throw new \DomainException('--SKIPIF-- calls a helper with arguments it cannot bind');
                }

                if ($argument->name !== null) {
                    $byName[$argument->name->toString()] = $argument;
                } elseif ($byName === []) {
                    $positional[] = $argument;
                } else {
                    throw new \DomainException('--SKIPIF-- calls a helper with arguments it cannot bind');
                }
            }

            foreach (\array_values($member->params) as $i => $param) {
                if (!$param->var instanceof Expr\Variable || !\is_string($param->var->name) || $param->variadic) {
                    throw new \DomainException('--SKIPIF-- calls a helper with parameters it cannot bind');
                }

                $argument = $positional[$i] ?? $byName[$param->var->name] ?? null;
                unset($byName[$param->var->name]);
                $bound[$param->var->name] = $argument !== null
                    ? $this->string($argument->value, $variables, $class, $depth)
                    : ($param->default !== null ? $this->string($param->default, [], $target, $depth) : throw new \DomainException('--SKIPIF-- calls a helper without an argument it needs'));
            }

            if ($byName !== [] || \count($positional) > \count($member->params)) {
                throw new \DomainException('--SKIPIF-- calls a helper with arguments it does not take');
            }

            [$skip, , $returns] = $this->execute(\array_values($member->stmts ?? []), ['const', true], $bound, $target, $depth + 1);
            $value = ['const', false];

            foreach ($returns as [$reach, $returned]) {
                $value = self::or($value, self::and($reach, $returned));
            }

            return [$value, $skip];
        }

        throw new \DomainException(\sprintf('--SKIPIF-- calls %s::%s(), which migrate cannot read', $target, $method));
    }

    /**
     * @param array<string, string> $variables
     * @throws \DomainException
     */
    private function string(Expr $expr, array $variables, ?string $class, int $depth): string
    {
        if ($expr instanceof Node\Scalar\String_) {
            return $expr->value;
        }

        if ($expr instanceof Expr\Variable && \is_string($expr->name) && isset($variables[$expr->name])) {
            return $variables[$expr->name];
        }

        if ($expr instanceof Expr\BinaryOp\Concat) {
            return $this->string($expr->left, $variables, $class, $depth) . $this->string($expr->right, $variables, $class, $depth);
        }

        if ($expr instanceof Expr\ClassConstFetch && $expr->name instanceof Node\Identifier) {
            $owner = $this->className($expr->class, $class);

            if ($expr->name->toLowerString() === 'class') {
                return $owner;
            }

            foreach ($this->classStatements($owner) as $member) {
                foreach ($member instanceof Stmt\ClassConst ? $member->consts : [] as $constant) {
                    if ($constant->name->toString() === $expr->name->toString()) {
                        return $this->string($constant->value, [], $owner, $depth);
                    }
                }
            }
        }

        throw new \DomainException('--SKIPIF-- passes a value migrate cannot read as a literal string');
    }

    /**
     * @throws \DomainException
     */
    private function className(Node $name, ?string $class): string
    {
        if (!$name instanceof Node\Name) {
            throw new \DomainException('--SKIPIF-- calls a method on a dynamic class');
        }

        if (\in_array($name->toLowerString(), ['self', 'static'], true)) {
            return $class ?? throw new \DomainException('--SKIPIF-- uses self:: outside a class');
        }

        return \ltrim($name->toString(), '\\');
    }

    /**
     * @return list<Stmt> the members of a class, read from the file its project's autoloader maps it to
     * @throws \DomainException
     */
    private function classStatements(string $class): array
    {
        if (isset($this->classes[$class])) {
            return $this->classes[$class];
        }

        $file = $this->runtime->fileOf($class);
        $source = $file === null ? false : @\file_get_contents($file);

        if ($source === false) {
            throw new \DomainException(\sprintf('--SKIPIF-- uses %s, whose source the project\'s autoloader does not map', $class));
        }

        $found = (new NodeFinder())->findFirst($this->parse($source, $class), static fn(Node $node): bool => $node instanceof Stmt\ClassLike
            && $node->namespacedName !== null && $node->namespacedName->toString() === $class);

        if (!$found instanceof Stmt\ClassLike) {
            throw new \DomainException(\sprintf('--SKIPIF-- uses %s, which its file does not declare', $class));
        }

        return $this->classes[$class] = \array_values($found->stmts);
    }

    /**
     * The script's first statement `require getcwd() . '/vendor/autoload.php';`: the selected project's
     * autoloader (0.4 ran the script in the project's directory), included before anything is tested.
     *
     * @throws \DomainException
     */
    private function bootstrap(Expr\Include_ $include): void
    {
        $path = $include->expr;
        $file = false;

        if ($path instanceof Expr\BinaryOp\Concat && $path->right instanceof Node\Scalar\String_ && $path->right->value === '/vendor/autoload.php'
            && $path->left instanceof Expr\FuncCall && $path->left->name instanceof Node\Name && self::builtin($path->left->name) === 'getcwd' && $path->left->getArgs() === []) {
            $file = \realpath($this->cwd . '/vendor/autoload.php');
        }

        if ($file === false || $file !== \realpath($this->runtime->vendor . '/autoload.php')) {
            throw new \DomainException('--SKIPIF-- includes a file other than the vendor/autoload.php of the Psalm that analyses, first');
        }

        $this->bootstrapped = true;
    }

    /**
     * What an echo prints: literals, class constants and the helper's parameters (bound to literals)
     * joined with `.`, nothing that runs.
     *
     * @param array<string, string> $variables
     * @throws \DomainException
     */
    private function output(Expr $expr, array $variables, ?string $class, int $depth): string
    {
        return match (true) {
            $expr instanceof Node\Scalar\String_ => $expr->value,
            $expr instanceof Expr\ClassConstFetch => $this->string($expr, [], $class, $depth),
            $expr instanceof Expr\Variable && \is_string($expr->name) && isset($variables[$expr->name]) => $variables[$expr->name],
            $expr instanceof Expr\BinaryOp\Concat => $this->output($expr->left, $variables, $class, $depth) . $this->output($expr->right, $variables, $class, $depth),
            default => throw new \DomainException('--SKIPIF-- prints output that does not start with "skip"'),
        };
    }

    /**
     * The package atom of `version_compare(Owner::CONSTANT, $version, $operator)`, when the constant
     * holds the installed release version of the owner's package and Composer's comparison gives
     * what version_compare() gives: for a release x.y.z and a version of three numbers, or of fewer
     * with `<` or `>=` (where version_compare() and Composer differ on padding only at equality).
     *
     * @return Atom
     * @throws \DomainException
     */
    private function versionAtom(Expr\ClassConstFetch $fetch, string $version, string $operator, ?string $class, int $depth): array
    {
        $owner = $this->className($fetch->class, $class);
        $constant = $this->string($fetch, [], $class, $depth);
        $file = $this->runtime->fileOf($owner) ?? throw new \DomainException(\sprintf('--SKIPIF-- compares the version of %s, which the project\'s autoloader does not map', $owner));
        $package = $this->runtime->packageOf($file) ?? throw new \DomainException(\sprintf('--SKIPIF-- compares the version of %s, which is in no installed package', $owner));
        $installed = \ltrim((string) $this->runtime->prettyVersion($package), 'v');
        $operator = self::VERSION_OPERATORS[$operator] ?? throw new \DomainException('--SKIPIF-- compares versions with an operator Composer has no constraint for');

        if (\preg_match('/^\d+\.\d+\.\d+$/', $installed) !== 1 || \ltrim($constant, 'v') !== $installed) {
            throw new \DomainException(\sprintf('--SKIPIF-- compares %s, which does not hold the installed release of %s', $constant, $package));
        }

        if (\preg_match('/^\d+(\.\d+){0,2}$/', $version) !== 1 || (\substr_count($version, '.') < 2 && !\in_array($operator, ['<', '>='], true))) {
            throw new \DomainException(\sprintf('--SKIPIF-- compares with %s %s, which a Composer constraint does not read the same way', $operator, $version));
        }

        return ['kind' => 'package', 'name' => $package, 'constraint' => $operator . $version, 'single' => true];
    }

    /**
     * The PHP function a call names, lowercase, or null when another function may answer: a
     * namespaced name, or an unqualified one inside a namespace, which PHP looks up there first.
     */
    private static function builtin(Node\Name $name): ?string
    {
        return $name->hasAttribute('namespacedName') || \str_contains($name->toString(), '\\') ? null : $name->toLowerString();
    }

    /**
     * The arguments of a call bound to the parameter names, by position or by name.
     *
     * @param array<array-key, Node\Arg> $arguments
     * @param list<string> $names the parameters, in order
     * @return array<string, Expr>
     * @throws \DomainException
     */
    private static function bind(array $arguments, array $names, string $function): array
    {
        $bound = [];

        foreach (\array_values($arguments) as $i => $argument) {
            $name = $argument->name?->toString() ?? $names[$i] ?? null;

            if ($argument->unpack || $argument->byRef || $name === null || !\in_array($name, $names, true) || isset($bound[$name])) {
                throw new \DomainException(\sprintf('--SKIPIF-- calls %s() with arguments it cannot bind', $function));
            }

            $bound[$name] = $argument->value;
        }

        return $bound;
    }

    /**
     * Whether the right side of `$left && ...` (or `$left || ...`) runs only with a package installed,
     * and which: `isInstalled('p')` (or `!isInstalled('p')`).
     *
     * @param array<string, string> $variables
     */
    private function installedBy(Expr $left, bool $and, array $variables, ?string $class, int $depth): ?string
    {
        if (!$and) {
            if (!$left instanceof Expr\BooleanNot) {
                return null;
            }

            $left = $left->expr;
        }

        if (!$left instanceof Expr\StaticCall || !$left->name instanceof Node\Identifier || $left->name->toLowerString() !== 'isinstalled'
            || $this->className($left->class, $class) !== InstalledVersions::class) {
            return null;
        }

        try {
            $package = self::bind($left->getArgs(), ['packageName', 'includeDevRequirements'], 'InstalledVersions::isInstalled')['packageName'] ?? null;

            return $package === null ? null : $this->string($package, $variables, $class, $depth);
        } catch (\DomainException) {
            return null;
        }
    }

    private function isVersionParser(Expr $parser, ?string $class): bool
    {
        return $parser instanceof Expr\New_ && $parser->class instanceof Node\Name && $parser->args === []
            && $this->className($parser->class, $class) === \Composer\Semver\VersionParser::class;
    }

    private static function isTrue(Expr $expr): bool
    {
        return $expr instanceof Expr\ConstFetch && $expr->name->toLowerString() === 'true';
    }

    /**
     * @param Atom $atom
     * @return Formula
     */
    private function atom(array $atom): array
    {
        if (!$this->bootstrapped) {
            throw new \DomainException('--SKIPIF-- tests the project before it includes vendor/autoload.php, so 0.4 ran it without the project\'s classes');
        }

        // a platform package (ext-json, php) is no Composer package a `requires` directive names
        if ($atom['kind'] === 'package' && \preg_match('~^' . SourceIndex::PACKAGE . '$~', $atom['name']) !== 1) {
            throw new \DomainException(\sprintf('--SKIPIF-- tests the Composer package %s, which a `requires` directive cannot name: it is no vendor/package', $atom['name']));
        }

        $index = \array_search($atom, $this->atoms, true);

        if ($index === false) {
            $index = \count($this->atoms);
            $this->atoms[] = $atom;
        }

        return ['atom', $index];
    }

    /**
     * The literals true in every assignment that satisfies $runs, when they also imply it.
     *
     * @param Formula $runs
     * @return list<string>
     * @throws \DomainException
     */
    private function requirements(array $runs): array
    {
        $count = \count($this->atoms);

        if ($count > 12) {
            throw new \DomainException('--SKIPIF-- tests too many things to read');
        }

        $always = null;

        for ($assignment = 0; $assignment < 1 << $count; ++$assignment) {
            if (self::holds($runs, $assignment)) {
                $always = $always === null ? [$assignment, ~$assignment] : [$always[0] & $assignment, $always[1] & ~$assignment];
            }
        }

        if ($always === null) {
            throw new \DomainException('--SKIPIF-- always skips');
        }

        [$true, $false] = $always;

        for ($assignment = 0; $assignment < 1 << $count; ++$assignment) {
            if (($assignment & $true) === $true && ($assignment & $false) === 0 && !self::holds($runs, $assignment)) {
                throw new \DomainException('--SKIPIF-- skips on a condition that is not a list of requirements');
            }
        }

        $directives = [];

        foreach ($this->atoms as $i => $atom) {
            $positive = ($true >> $i & 1) === 1;

            if (!$positive && ($false >> $i & 1) === 0) {
                continue;
            }

            if ($atom['kind'] !== 'package') {
                $directives[] = $positive ? \sprintf('requires %s %s', $atom['kind'], $atom['name']) : throw new \DomainException(\sprintf('--SKIPIF-- requires %s %s to be absent', $atom['kind'] === 'interface' || $atom['kind'] === 'enum' ? 'an ' . $atom['kind'] : 'a ' . $atom['kind'], $atom['name']));

                continue;
            }

            $constraint = $atom['constraint'];

            if (!$positive) {
                $operator = $atom['single'] && \preg_match('/^(<=|>=|<|>|==|!=)(.+)$/', (string) $constraint, $match) === 1 ? $match : throw new \DomainException('--SKIPIF-- requires a package to be absent or outside a constraint');
                $constraint = self::NEGATED[$operator[1]] . $operator[2];
            }

            $directives[] = 'requires ' . $atom['name'] . ($constraint === null ? '' : ' ' . $constraint);
        }

        // a package with a constraint needs no bare `requires` of its own
        return \array_values(\array_unique(\array_filter($directives, static function (string $directive) use ($directives): bool {
            return \substr_count($directive, ' ') > 1 || \array_filter($directives, static fn(string $other): bool => \str_starts_with($other, $directive . ' ')) === [];
        })));
    }

    /**
     * @param Formula $formula
     */
    private static function holds(array $formula, int $assignment): bool
    {
        /** @var mixed $left */
        $left = $formula[1] ?? null;
        /** @var mixed $right */
        $right = $formula[2] ?? null;

        return match ($formula[0] ?? null) {
            'const' => $left === true,
            'atom' => ($assignment >> (\is_int($left) ? $left : 0) & 1) === 1,
            'not' => \is_array($left) && !self::holds(\array_values($left), $assignment),
            'and' => \is_array($left) && \is_array($right) && self::holds(\array_values($left), $assignment) && self::holds(\array_values($right), $assignment),
            'or' => (\is_array($left) && self::holds(\array_values($left), $assignment)) || (\is_array($right) && self::holds(\array_values($right), $assignment)),
            default => throw new \LogicException('not a formula'),
        };
    }

    /**
     * @param Formula $left
     * @param Formula $right
     * @return Formula
     */
    private static function and(array $left, array $right): array
    {
        return match (true) {
            $left === ['const', false] || $right === ['const', false] => ['const', false],
            $left === ['const', true] => $right,
            $right === ['const', true] => $left,
            default => ['and', $left, $right],
        };
    }

    /**
     * @param Formula $left
     * @param Formula $right
     * @return Formula
     */
    private static function or(array $left, array $right): array
    {
        return match (true) {
            $left === ['const', true] || $right === ['const', true] => ['const', true],
            $left === ['const', false] => $right,
            $right === ['const', false] => $left,
            default => ['or', $left, $right],
        };
    }
}
