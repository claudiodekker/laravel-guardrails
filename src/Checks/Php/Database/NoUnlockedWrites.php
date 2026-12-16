<?php

namespace ClaudioDekker\LaravelGuardrails\Checks\Php\Database;

use ClaudioDekker\LaravelGuardrails\Check;
use ClaudioDekker\LaravelGuardrails\File;
use ClaudioDekker\LaravelGuardrails\Kind;
use ClaudioDekker\LaravelGuardrails\Violation;
use PhpParser\Node;
use PhpParser\Node\Arg;
use PhpParser\Node\Expr;
use PhpParser\Node\Expr\Assign;
use PhpParser\Node\Expr\MethodCall;
use PhpParser\Node\Expr\PropertyFetch;
use PhpParser\Node\Expr\StaticCall;
use PhpParser\Node\Expr\Variable;
use PhpParser\Node\Identifier;
use PhpParser\Node\Name;
use PhpParser\Node\NullableType;
use PhpParser\Node\Param;
use PhpParser\Node\Stmt\ClassMethod;
use PhpParser\NodeFinder;

/**
 * @api
 */
class NoUnlockedWrites extends Check
{
    /**
     * The class every Eloquent model extends.
     */
    protected const MODEL = 'Illuminate\\Database\\Eloquent\\Model';

    /**
     * The model methods that write the record they are called on.
     */
    protected const WRITES = ['decrement', 'delete', 'deleteQuietly', 'forceDelete', 'increment', 'push', 'save', 'saveQuietly', 'touch', 'update', 'updateQuietly'];

    /**
     * The model methods that return the model itself, so a write may follow them.
     */
    protected const FLUENT = ['fill', 'forceFill', 'setAttribute'];

    /**
     * The query methods that lock the rows they read.
     */
    protected const LOCKS = ['lock', 'lockForUpdate', 'sharedLock'];

    /**
     * Create the check with the names of the app's own methods that re-read a model under a lock.
     *
     * @param  list<string>  $lockHelpers
     */
    public function __construct(protected array $lockHelpers = [])
    {
        //
    }

    /**
     * Get the one-line description of the rule, shown when the checks are chosen.
     */
    public function description(): string
    {
        return 'A model handed to a method is written only after it is re-read under a lock.';
    }

    /**
     * Get the explanation of the rule, shown under the checks when they are chosen.
     */
    public function explanation(): string
    {
        return 'A model a method is handed, such as a route-bound $holiday, was read without a lock, so two requests at once can both write a stale copy. This flags a public method that writes such a model, or a copy read without lockForUpdate(), sharedLock() or lock(), itself or through a method of its class, and a locked copy written outside DB::transaction(). Name the app\'s own lock methods as in new NoUnlockedWrites(lockHelpers: [\'lockedCopy\']). A model on a property or handed to another class is not seen.';
    }

    /**
     * Get the kinds of code the check reads.
     *
     * @return list<Kind>
     */
    public function kinds(): array
    {
        return [Kind::SOURCE];
    }

    /**
     * Get the failure message, naming the fix.
     */
    public function message(): string
    {
        return 'Re-read the model with lockForUpdate() inside the transaction and write that copy, not the model the method was handed.';
    }

    /**
     * Get a violation at each unlocked write in a public method that was handed a model.
     *
     * @return list<Violation>
     */
    protected function violations(File $file): array
    {
        $methods = $file->findInstanceOf(ClassMethod::class);
        $writers = $this->writingPositions($methods);
        $violations = [];

        foreach ($methods as $method) {
            $names = $this->modelParameters($method);

            if (! $method->isPublic() || $names === []) {
                continue;
            }

            foreach ($this->writes($method, $writers) as [$write, $target]) {
                if ($this->isUnlocked($method, $write, $target, $names)) {
                    $violations[] = Violation::at($write);
                }
            }
        }

        return $violations;
    }

    /**
     * Get, for each method, the positions of the model parameters it writes as it was handed them, directly or through another method.
     *
     * @param  list<ClassMethod>  $methods
     * @return array<string, list<int>>
     */
    protected function writingPositions(array $methods): array
    {
        $writers = [];

        do {
            $before = $writers;

            foreach ($methods as $method) {
                $writers[$method->name->toString()] = $this->handedPositions($method, $writers);
            }
        } while ($writers !== $before);

        return $writers;
    }

    /**
     * Get the positions of the model parameters the method writes as it was handed them.
     *
     * @param  array<string, list<int>>  $writers
     * @return list<int>
     */
    protected function handedPositions(ClassMethod $method, array $writers): array
    {
        $positions = [];

        foreach ($method->params as $position => $param) {
            if ($this->isModelTyped($param) && $this->writesHanded($method, $this->nameOf($param), $writers)) {
                $positions[] = $position;
            }
        }

        return $positions;
    }

    /**
     * Determine if the method writes the variable before it assigns it anything.
     *
     * @param  array<string, list<int>>  $writers
     */
    protected function writesHanded(ClassMethod $method, string $variable, array $writers): bool
    {
        foreach ($this->writes($method, $writers) as [$write, $target]) {
            if ($this->variableName($target) === $variable && $this->assignmentBefore($method, $write, $variable) === null) {
                return true;
            }
        }

        return false;
    }

    /**
     * Get each write in the method, with the expression it writes.
     *
     * @param  array<string, list<int>>  $writers
     * @return list<array{MethodCall, Expr}>
     */
    protected function writes(ClassMethod $method, array $writers): array
    {
        $writes = [];

        foreach ((new NodeFinder)->findInstanceOf($method->stmts ?? [], MethodCall::class) as $call) {
            foreach ($this->targets($call, $writers) as $target) {
                $writes[] = [$call, $target];
            }
        }

        return $writes;
    }

    /**
     * Get the expressions the call writes: the model a write is called on, or each argument a method of the same class writes.
     *
     * @param  array<string, list<int>>  $writers
     * @return list<Expr>
     */
    protected function targets(MethodCall $call, array $writers): array
    {
        $name = $this->methodName($call);

        if (in_array($name, static::WRITES, true)) {
            return [$this->beforeFluent($call->var)];
        }

        if ($this->variableName($call->var) !== 'this') {
            return [];
        }

        $targets = [];

        foreach ($writers[$name] ?? [] as $position) {
            $argument = $call->args[$position] ?? null;

            if ($argument instanceof Arg) {
                $targets[] = $argument->value;
            }
        }

        return $targets;
    }

    /**
     * Determine if the write goes to a model the method was handed, or to a copy of it not re-read under a lock inside a transaction.
     *
     * @param  array<int, string>  $names
     */
    protected function isUnlocked(ClassMethod $method, MethodCall $write, Expr $target, array $names): bool
    {
        $variable = $this->variableName($target);

        if ($variable === null) {
            return $this->isUnlockedCopy($method, $write, $target, $names);
        }

        $value = $this->assignmentBefore($method, $write, $variable);

        if ($value === null) {
            return in_array($variable, $names, true);
        }

        return $this->isUnlockedCopy($method, $write, $value, $names);
    }

    /**
     * Determine if the value is a copy of a model the method was handed, not re-read under a lock inside a transaction.
     *
     * @param  array<int, string>  $names
     */
    protected function isUnlockedCopy(ClassMethod $method, MethodCall $write, Expr $value, array $names): bool
    {
        if (! $this->isCopy($value, $names)) {
            return false;
        }

        return ! $this->isLocked($value) || ! $this->isInTransaction($method, $write);
    }

    /**
     * Get the value last assigned to the variable before the write, or null when the method assigns it none there.
     */
    protected function assignmentBefore(ClassMethod $method, MethodCall $write, string $variable): ?Expr
    {
        $assignments = array_filter(
            (new NodeFinder)->findInstanceOf($method->stmts ?? [], Assign::class),
            fn (Assign $assign): bool => $this->variableName($assign->var) === $variable && $assign->getStartFilePos() < $write->getStartFilePos(),
        );

        if ($assignments === []) {
            return null;
        }

        return end($assignments)->expr;
    }

    /**
     * Determine if the value is one of the named models or a copy of it: a value read through it, other than a replica, or a query that names it.
     *
     * @param  array<int, string>  $names
     */
    protected function isCopy(Expr $value, array $names): bool
    {
        if (in_array($this->variableName($this->origin($value)), $names, true)) {
            return ! in_array('replicate', $this->calledMethods($value), true);
        }

        foreach ($this->chain($value) as $call) {
            foreach ($call->getArgs() as $argument) {
                if ($this->refersTo($argument->value, $names)) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Determine if the chain of calls locks the rows it reads.
     */
    protected function isLocked(Expr $value): bool
    {
        return array_intersect($this->calledMethods($value), [...static::LOCKS, ...$this->lockHelpers]) !== [];
    }

    /**
     * Determine if the write sits inside a call to transaction().
     */
    protected function isInTransaction(ClassMethod $method, MethodCall $write): bool
    {
        $finder = new NodeFinder;
        $transactions = $finder->find($method->stmts ?? [], fn (Node $node): bool => ($node instanceof MethodCall || $node instanceof StaticCall)
            && $this->methodName($node) === 'transaction');

        foreach ($transactions as $transaction) {
            if ($finder->findFirst($transaction, fn (Node $node): bool => $node === $write) !== null) {
                return true;
            }
        }

        return false;
    }

    /**
     * Determine if the expression is one of the named variables, or a property or method of one, such as $holiday->id.
     *
     * @param  array<int, string>  $names
     */
    protected function refersTo(Expr $expr, array $names): bool
    {
        if ($expr instanceof PropertyFetch || $expr instanceof MethodCall) {
            $expr = $expr->var;
        }

        return in_array($this->variableName($expr), $names, true);
    }

    /**
     * Get the calls of the chain the value is, from the last to the first.
     *
     * @return list<MethodCall|StaticCall>
     */
    protected function chain(Expr $value): array
    {
        $calls = [];

        while ($value instanceof MethodCall) {
            $calls[] = $value;
            $value = $value->var;
        }

        if ($value instanceof StaticCall) {
            $calls[] = $value;
        }

        return $calls;
    }

    /**
     * Get the names of the methods the chain calls.
     *
     * @return list<string>
     */
    protected function calledMethods(Expr $value): array
    {
        return array_map($this->methodName(...), $this->chain($value));
    }

    /**
     * Follow the chain of method calls back to the expression it starts from.
     */
    protected function origin(Expr $expr): Expr
    {
        while ($expr instanceof MethodCall) {
            $expr = $expr->var;
        }

        return $expr;
    }

    /**
     * Follow fluent model calls back to the model they return.
     */
    protected function beforeFluent(Expr $expr): Expr
    {
        while ($expr instanceof MethodCall && in_array($this->methodName($expr), static::FLUENT, true)) {
            $expr = $expr->var;
        }

        return $expr;
    }

    /**
     * Get the name of the method the call calls, or an empty string for a name given at runtime.
     */
    protected function methodName(MethodCall|StaticCall $call): string
    {
        return $call->name instanceof Identifier ? $call->name->toString() : '';
    }

    /**
     * Get the name of the variable the expression is, or null when it is no variable with a fixed name.
     */
    protected function variableName(Expr $expr): ?string
    {
        return $expr instanceof Variable && is_string($expr->name) ? $expr->name : null;
    }

    /**
     * Get the names of the parameters typed as an Eloquent model.
     *
     * @return array<int, string>
     */
    protected function modelParameters(ClassMethod $method): array
    {
        return array_map($this->nameOf(...), array_filter($method->params, $this->isModelTyped(...)));
    }

    /**
     * Determine if the parameter's type is an Eloquent model the project autoloads.
     */
    protected function isModelTyped(Param $param): bool
    {
        $type = $param->type instanceof NullableType ? $param->type->type : $param->type;

        return $type instanceof Name && is_a($type->toString(), static::MODEL, true);
    }

    /**
     * Get the name of the parameter's variable.
     */
    protected function nameOf(Param $param): string
    {
        return (string) $this->variableName($param->var);
    }
}
