<?php

namespace ClaudioDekker\LaravelGuardrails\Checks\Php\Database;

use ClaudioDekker\LaravelGuardrails\Check;
use ClaudioDekker\LaravelGuardrails\Checks\Php\Database\Concerns\FindsHandedProperties;
use ClaudioDekker\LaravelGuardrails\Checks\Php\Database\Concerns\FindsModels;
use ClaudioDekker\LaravelGuardrails\Checks\Php\Database\Concerns\FindsRelatedRecords;
use ClaudioDekker\LaravelGuardrails\Checks\Php\Database\Concerns\FindsTouches;
use ClaudioDekker\LaravelGuardrails\Checks\Php\Database\Concerns\FindsTransactions;
use ClaudioDekker\LaravelGuardrails\Checks\Php\Database\Concerns\FollowsCalls;
use ClaudioDekker\LaravelGuardrails\Checks\Php\Database\Concerns\FollowsChains;
use ClaudioDekker\LaravelGuardrails\Checks\Php\Database\Concerns\TracesAssignments;
use ClaudioDekker\LaravelGuardrails\File;
use ClaudioDekker\LaravelGuardrails\Kind;
use ClaudioDekker\LaravelGuardrails\Violation;
use PhpParser\Node\ArrayItem;
use PhpParser\Node\Expr;
use PhpParser\Node\Expr\Array_;
use PhpParser\Node\Expr\Assign;
use PhpParser\Node\Expr\BinaryOp\Coalesce;
use PhpParser\Node\Expr\CallLike;
use PhpParser\Node\Expr\Match_;
use PhpParser\Node\Expr\MethodCall;
use PhpParser\Node\Expr\NullsafeMethodCall;
use PhpParser\Node\Expr\NullsafePropertyFetch;
use PhpParser\Node\Expr\PropertyFetch;
use PhpParser\Node\Expr\StaticCall;
use PhpParser\Node\Expr\Ternary;
use PhpParser\Node\MatchArm;
use PhpParser\Node\Name;
use PhpParser\Node\NullableType;
use PhpParser\Node\Param;
use PhpParser\Node\Stmt\ClassLike;
use PhpParser\Node\Stmt\ClassMethod;
use PhpParser\Node\Stmt\Property;

/**
 * @api
 */
class NoUnlockedWrites extends Check
{
    use FindsHandedProperties;
    use FindsModels;
    use FindsRelatedRecords;
    use FindsTouches;
    use FindsTransactions;
    use FollowsCalls;
    use FollowsChains;
    use TracesAssignments;

    /**
     * The class every Eloquent model extends.
     */
    protected const MODEL = 'Illuminate\\Database\\Eloquent\\Model';

    /**
     * The model methods that write the record they are called on.
     *
     * increment() and decrement() are left out: each is one UPDATE that reads no stale value.
     */
    protected const WRITES = ['delete', 'deleteQuietly', 'forceDelete', 'push', 'save', 'saveQuietly', 'update', 'updateQuietly'];

    /**
     * The query and model methods that read a record from the database and return it.
     */
    protected const READS = ['find', 'findOr', 'findOrFail', 'findOrNew', 'findSole', 'first', 'firstOr', 'firstOrFail', 'firstWhere', 'fresh', 'refresh', 'sole'];

    /**
     * The query methods that lock the rows they read against other writers.
     */
    protected const LOCKS = ['lock', 'lockForUpdate'];

    /**
     * The message for a write on a handed model, naming its variable or property.
     */
    protected const HANDED = 'Re-read [$%s] with lockForUpdate() inside DB::transaction() and write that copy. If the work calls an outside service, guard it with Cache::lock() instead, so no row stays locked during the call.';

    /**
     * The message for a write on a copy re-read without a lock, naming its variable and the read.
     */
    protected const UNLOCKED = 'Re-read [$%s] with lockForUpdate(): %s() takes no lock.';

    /**
     * The message for a write on a record reached through a handed model, naming that model's variable or property.
     */
    protected const RELATED = 'Re-read [$%s] with lockForUpdate() inside DB::transaction() and reach the record through that copy, so its lock protects the record.';

    /**
     * The message for handing an unlocked model to a method that saves it, naming the method and the copy to hand it.
     */
    protected const HANDED_OVER = 'Hand %1$s %2$s re-read with lockForUpdate() inside DB::transaction(): %1$s takes no lock of its own.';

    /**
     * The message for a write on a locked copy outside a transaction.
     */
    protected const OUTSIDE = 'Move the locked re-read and the write inside DB::transaction(): outside one, the lock is released as soon as the read returns.';

    /**
     * The message for a write on a copy re-read under a shared lock.
     */
    protected const SHARED = 'Use lockForUpdate() instead of sharedLock() before a write: two requests holding a shared lock that both write deadlock.';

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
        return 'A model a method is handed, such as a route-bound $holiday or a job\'s $this->holiday, was read without a lock, so two requests can both write a stale copy. This flags a public method that writes it, or an unlocked copy, and a locked copy written outside DB::transaction(). A related record follows its model\'s lock. Once a caller hands over a locked copy, each call is judged instead. A value it cannot follow passes: list a file with only such callers in allowing(). Name the app\'s own lock methods as in new NoUnlockedWrites(lockHelpers: [\'lockedCopy\']).';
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
     * Get a violation at each unlocked write.
     *
     * @return list<Violation>
     */
    protected function violations(File $file): array
    {
        if ($this->classes?->project !== $file->project) {
            $this->classes = new SourceClasses($file->project);
        }

        $violations = [];

        foreach ($file->findInstanceOf(ClassLike::class) as $class) {
            foreach ($this->scopes($class) as $scope) {
                array_push($violations, ...$this->violationsIn($scope));
            }
        }

        return $violations;
    }

    /**
     * Get a violation at each unlocked write in the method.
     *
     * @return list<Violation>
     */
    protected function violationsIn(MethodScope $scope): array
    {
        $violations = [];

        foreach ($this->directWrites($scope) as [$write, $target]) {
            $violations[] = $this->violationAt($scope, $write, $target);
        }

        foreach ($this->handovers($scope) as [$call, $argument, $callee, $position]) {
            if (($callee->saves[$position] ??= $this->saves($callee, $position)) && $this->isJudgedAtCaller($callee, $position)) {
                $violations[] = $this->violationAt($scope, $call, $argument, $callee);
            }
        }

        return array_values(array_filter($violations));
    }

    /**
     * Get the violation of a write whose record may not be locked, or null when it is safe.
     */
    protected function violationAt(MethodScope $scope, Expr $write, Expr $target, ?MethodScope $callee = null): ?Violation
    {
        $isHandedOver = $callee !== null && $callee->method->isPublic();

        foreach ($this->sources($scope, $target, $this->runsInTransaction($scope, $write)) as $source) {
            if ($source->message === null || ! $this->isJudgedHere($scope, $source, $isHandedOver)) {
                continue;
            }

            return Violation::at($write, $isHandedOver ? $this->handedOverMessage($callee, $target) : $source->message);
        }

        return null;
    }

    /**
     * Determine if the unlocked source is judged in the method, and not at its callers.
     */
    protected function isJudgedHere(MethodScope $scope, RecordSource $source, bool $isHandedOver): bool
    {
        if ($source->handed === null) {
            return $isHandedOver || $source->readFrom !== null;
        }

        $position = array_search($source->handed, $scope->names, true);

        return $this->isPropertyName($source->handed)
            || ! is_int($position)
            || ! $this->isJudgedAtCaller($scope, $position);
    }

    /**
     * Get the message for handing an unlocked model to a method that saves it.
     */
    protected function handedOverMessage(MethodScope $callee, Expr $target): string
    {
        $variable = $this->variableName($target);
        $copy = $variable === null ? 'a copy' : "a copy of [\${$variable}]";

        return sprintf(static::HANDED_OVER, $callee->label(), $copy);
    }

    /**
     * Get each call in the method that writes a record, with the record.
     *
     * @return list<array{Expr, Expr}>
     */
    protected function directWrites(MethodScope $scope): array
    {
        $writes = [];

        foreach ($this->calls($scope->method) as $call) {
            if ($call instanceof StaticCall) {
                continue;
            }

            if (in_array($this->methodName($call), static::WRITES, true) || $this->isTouchAfterChange($scope->method, $call)) {
                $writes[] = [$call, $call->var];
            }
        }

        return $writes;
    }

    /**
     * Get the sources of the records the value may be.
     *
     * @param  list<Expr>  $seen  the expressions already followed, so a variable assigned from itself ends the search
     * @return list<RecordSource>
     */
    protected function sources(MethodScope $scope, Expr $value, bool $inTransaction, ?string $variable = null, array $seen = []): array
    {
        $sources = [];

        foreach ($this->outcomes($value) as $outcome) {
            array_push($sources, ...$this->outcomeSources($scope, $outcome, $inTransaction, $variable, $seen));
        }

        return $sources;
    }

    /**
     * Get the sources of the records one outcome may be.
     *
     * A copy a transaction returns is judged as written outside it, since its lock ends with that transaction.
     *
     * @param  list<Expr>  $seen
     * @return list<RecordSource>
     */
    protected function outcomeSources(MethodScope $scope, Expr $outcome, bool $inTransaction, ?string $variable, array $seen): array
    {
        if ($outcome instanceof CallLike && $this->isTransaction($outcome)) {
            return array_merge(...array_map(
                fn (Expr $returned) => $this->sources($scope, $returned, inTransaction: false, variable: $variable, seen: $seen),
                $this->returned($outcome),
            ));
        }

        $record = $this->pickedFrom($outcome);

        if (in_array($record, $seen, true)) {
            return [];
        }

        $seen[] = $record;
        $parent = $this->relatedParent($scope, $record);

        if ($parent !== null) {
            return $this->relatedSources($scope, $parent, $inTransaction, $seen);
        }

        $name = $this->variableName($record);

        if ($name === null) {
            return $this->readSources($scope, $record, $inTransaction, $variable, $seen);
        }

        return $this->variableSources($scope, $record, $name, $inTransaction, $variable, $seen);
    }

    /**
     * Get the sources of the records a variable or property may hold.
     *
     * @param  list<Expr>  $seen
     * @return list<RecordSource>
     */
    protected function variableSources(MethodScope $scope, Expr $record, string $name, bool $inTransaction, ?string $variable, array $seen): array
    {
        $isHanded = in_array($name, $scope->names, true);
        $sources = [];

        foreach ($this->valuesAt($scope->method, $record, $name) as $value) {
            if ($value !== null) {
                array_push($sources, ...$this->sources($scope, $value, $inTransaction, $variable ?? $name, $seen));

                continue;
            }

            $sources[] = $isHanded ? new RecordSource(sprintf(static::HANDED, $name), handed: $name) : new RecordSource;
        }

        if ($isHanded || ! $this->isPropertyName($name)) {
            return $sources;
        }

        return array_map(fn (RecordSource $source) => $source->isLocked ? $source : new RecordSource, $sources);
    }

    /**
     * Get the sources of the records a chain of calls returns.
     *
     * Only a read of a row is a copy: a record created through a model, and a query that writes in one statement, are none.
     *
     * @param  list<Expr>  $seen
     * @return list<RecordSource>
     */
    protected function readSources(MethodScope $scope, Expr $record, bool $inTransaction, ?string $variable, array $seen): array
    {
        $read = $this->readCall($record);
        $from = in_array($read, [null, 'get'], true) ? null : $this->readFrom($record, $scope->names);

        if ($this->isLocked($record)
            || ($read !== null && $this->isReadUnderLock($scope->method, $record))
            || $this->isLockedList($scope->method, $record)
        ) {
            return [$inTransaction ? new RecordSource(isLocked: true) : new RecordSource(static::OUTSIDE, readFrom: $from)];
        }

        if ($read === null) {
            return [new RecordSource];
        }

        if (in_array('sharedLock', $this->calledMethods($record), true)) {
            return [new RecordSource(static::SHARED, readFrom: $from)];
        }

        $origin = $this->origin($record);

        $class = $origin instanceof StaticCall && $origin->class instanceof Name ? $origin->class->toString() : null;

        if ($from !== null || ($class !== null && $this->isModel($class))) {
            return [new RecordSource(sprintf(static::UNLOCKED, $variable ?? $from, $read), readFrom: $from)];
        }

        return $this->variableName($origin) === null
            ? [new RecordSource]
            : $this->sources($scope, $origin, $inTransaction, $variable, $seen);
    }

    /**
     * Get the values the expression may take: each branch of a ternary, a ?? or a match, each item of an array, the value of an assignment, or else the expression itself.
     *
     * @return list<Expr>
     */
    protected function outcomes(Expr $value): array
    {
        return match (true) {
            $value instanceof Array_ => array_merge(...array_map(fn (ArrayItem $item): array => $this->outcomes($item->value), $value->items)),
            $value instanceof Assign => $this->outcomes($value->expr),
            $value instanceof Coalesce => [...$this->outcomes($value->left), ...$this->outcomes($value->right)],
            $value instanceof Match_ => array_merge(...array_map(fn (MatchArm $arm): array => $this->outcomes($arm->body), $value->arms)),
            $value instanceof Ternary => [...$this->outcomes($value->if ?? $value->cond), ...$this->outcomes($value->else)],
            default => [$value],
        };
    }

    /**
     * Get the name of the read that ends the chain of calls and returns a record or a list of them, or null when it ends in no read.
     */
    protected function readCall(Expr $value): ?string
    {
        $last = $this->chain($value)[0] ?? null;
        $name = $last === null ? null : $this->methodName($last);

        return in_array($name, [...static::READS, ...$this->lockHelpers, 'get'], true) ? $name : null;
    }

    /**
     * Get the name of the model the chain re-reads.
     *
     * @param  array<int|string, string>  $names
     */
    protected function readFrom(Expr $value, array $names): ?string
    {
        $origin = $this->variableName($this->origin($value));

        if (in_array($origin, $names, true)) {
            return $origin;
        }

        foreach ($this->chain($value) as $call) {
            foreach ($call->getArgs() as $argument) {
                $named = $this->namedIn($argument->value, $names);

                if ($named !== null) {
                    return $named;
                }
            }
        }

        return null;
    }

    /**
     * Determine if the read locks its row, itself or through the variable it reads from.
     *
     * @param  list<Expr>  $seen  the variables already looked into, so one assigned from itself in a loop is left to its other values
     */
    protected function isReadUnderLock(ClassMethod $method, Expr $read, array $seen = []): bool
    {
        if ($this->isLocked($read)) {
            return true;
        }

        $origin = $this->origin($read);
        $variable = $this->variableName($origin);

        if ($variable === null || in_array($origin, $seen, true)) {
            return $variable !== null;
        }

        foreach ($this->valuesAt($method, $origin, $variable) as $value) {
            $outcomes = $value === null ? [] : $this->outcomes($value);

            if ($outcomes === []) {
                return false;
            }

            foreach ($outcomes as $outcome) {
                if (! $this->isReadUnderLock($method, $outcome, [...$seen, $origin])) {
                    return false;
                }
            }
        }

        return true;
    }

    /**
     * Determine if the value is a list of locked records, such as a locked collection keyed again.
     *
     * @param  list<Expr>  $seen
     */
    protected function isLockedList(ClassMethod $method, Expr $list, array $seen = []): bool
    {
        $calls = $this->calledMethods($list);

        if (array_intersect($calls, static::READS) !== []) {
            return false;
        }

        if ($this->isLocked($list)) {
            return in_array('get', $calls, true);
        }

        $origin = $this->origin($list);
        $variable = $this->variableName($origin);

        if ($variable === null || in_array($origin, $seen, true)) {
            return $variable !== null;
        }

        foreach ($this->valuesAt($method, $origin, $variable) as $value) {
            if ($value === null || ! $this->isLockedList($method, $value, [...$seen, $origin])) {
                return false;
            }
        }

        return true;
    }

    /**
     * Determine if the chain of calls locks the rows it reads.
     */
    protected function isLocked(Expr $value): bool
    {
        return array_intersect($this->calledMethods($value), [...static::LOCKS, ...$this->lockHelpers]) !== [];
    }

    /**
     * Get the name of the model the expression names, such as in $holiday->id.
     *
     * @param  array<int|string, string>  $names
     */
    protected function namedIn(Expr $expr, array $names): ?string
    {
        $variable = $this->variableName($expr);

        if ($variable === null
            && ($expr instanceof MethodCall
                || $expr instanceof NullsafeMethodCall
                || $expr instanceof NullsafePropertyFetch
                || $expr instanceof PropertyFetch)
        ) {
            $variable = $this->variableName($expr->var);
        }

        return in_array($variable, $names, true) ? $variable : null;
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
     * Determine if the declared type is an Eloquent model.
     */
    protected function isModelTyped(Param|Property $declaration): bool
    {
        $type = $declaration->type instanceof NullableType ? $declaration->type->type : $declaration->type;

        return $type instanceof Name && $this->isModel($type->toString());
    }

    /**
     * Get the name of the parameter's variable.
     */
    protected function nameOf(Param $param): string
    {
        return (string) $this->variableName($param->var);
    }
}
