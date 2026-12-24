<?php

namespace ClaudioDekker\LaravelGuardrails\Checks\Php\Database\Concerns;

use ClaudioDekker\LaravelGuardrails\Checks\Php\Database\MethodScope;
use ClaudioDekker\LaravelGuardrails\Checks\Php\Database\SourceClasses;
use Closure;
use PhpParser\Node\Arg;
use PhpParser\Node\Expr;
use PhpParser\Node\Expr\CallLike;
use PhpParser\Node\Expr\ClassConstFetch;
use PhpParser\Node\Expr\FuncCall;
use PhpParser\Node\Expr\New_;
use PhpParser\Node\Expr\StaticCall;
use PhpParser\Node\Name;
use PhpParser\Node\NullableType;
use PhpParser\Node\Stmt\Class_;
use PhpParser\Node\Stmt\ClassLike;
use WeakMap;

/**
 * @internal
 */
trait FollowsCalls
{
    /**
     * The classes of the project being judged.
     */
    protected ?SourceClasses $classes = null;

    /**
     * The scopes of each class read so far.
     *
     * @var WeakMap<ClassLike, list<MethodScope>>|null
     */
    protected ?WeakMap $scopes = null;

    /**
     * Get the scope of each method of the class.
     *
     * @return list<MethodScope>
     */
    protected function scopes(ClassLike $class): array
    {
        $this->scopes ??= new WeakMap;

        if (isset($this->scopes[$class])) {
            return $this->scopes[$class];
        }

        $properties = $this->handedProperties($class);
        $helpers = $this->helpersInTransaction($class->getMethods());
        $scopes = [];

        foreach ($class->getMethods() as $method) {
            $scopes[] = new MethodScope(
                (string) $class->namespacedName?->toString(),
                $class,
                $method,
                $this->modelParameters($method) + array_combine($properties, $properties),
                in_array($method->name->toString(), $helpers, true),
            );
        }

        return $this->scopes[$class] = $scopes;
    }

    /**
     * Get the scope of the class's own method of the given name.
     */
    protected function scopeOf(ClassLike $class, string $method): ?MethodScope
    {
        foreach ($this->scopes($class) as $scope) {
            if (strcasecmp($scope->method->name->toString(), $method) === 0) {
                return $scope;
            }
        }

        return null;
    }

    /**
     * Determine if the call runs inside a transaction of its class.
     */
    protected function runsInTransaction(MethodScope $scope, Expr $call): bool
    {
        return $scope->calledInTransaction || $this->isInTransaction($scope->method, $call);
    }

    /**
     * Get each model the method hands to another method, with the call, that method and the position of its parameter.
     *
     * @return list<array{CallLike, Expr, MethodScope, int}>
     */
    protected function handovers(MethodScope $scope): array
    {
        $handovers = [];

        foreach ($this->resolvedCalls($scope) as [$call, $callee]) {
            foreach ($this->modelParameters($callee->method) as $position => $name) {
                $argument = $this->argument($call, $position, $name);

                if ($argument !== null) {
                    $handovers[] = [$call, $argument, $callee, $position];
                }
            }
        }

        return $handovers;
    }

    /**
     * Determine if the method saves the model at the position as it was handed it, directly or through another method.
     *
     * @param  array<string, bool>  $visited  the answers so far, so methods that call each other in a circle end the search
     */
    protected function saves(MethodScope $scope, int $position, array &$visited = []): bool
    {
        $key = spl_object_id($scope)."#{$position}";

        if (isset($visited[$key])) {
            return $visited[$key];
        }

        $visited[$key] = false;

        foreach ($this->directWrites($scope) as [, $target]) {
            if ($this->isHandedAt($scope, $target, $position)) {
                return $visited[$key] = true;
            }
        }

        foreach ($this->handovers($scope) as [, $argument, $callee, $handedPosition]) {
            if ($this->isHandedAt($scope, $argument, $position)
                && $this->saves($callee, $handedPosition, $visited)
                && $this->isJudgedAtCaller($callee, $handedPosition)
            ) {
                return $visited[$key] = true;
            }
        }

        return false;
    }

    /**
     * Determine if the value may be the model the method was handed at the position, or be reached through it.
     */
    protected function isHandedAt(MethodScope $scope, Expr $value, int $position): bool
    {
        foreach ($this->sources($scope, $value, inTransaction: true) as $source) {
            if ($source->handed !== null && $source->handed === ($scope->names[$position] ?? null)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Determine if the model at the position is judged where the method is called.
     */
    protected function isJudgedAtCaller(MethodScope $scope, int $position): bool
    {
        return ! $scope->method->isPublic() || $scope->excused[$position] ??= $this->isExcused($scope, $position);
    }

    /**
     * Determine if a caller hands the method a locked copy at the position.
     *
     * @param  array<string, bool>  $visited  the answers so far, so methods that call each other in a circle end the search
     */
    protected function isExcused(MethodScope $scope, int $position, array &$visited = []): bool
    {
        $key = spl_object_id($scope)."#{$position}";

        if (isset($visited[$key])) {
            return $visited[$key];
        }

        $visited[$key] = false;

        foreach ($this->callers($scope) as [$caller, $call]) {
            $argument = $this->argument($call, $position, $scope->names[$position]);

            if ($argument !== null && $this->handsLocked($caller, $call, $argument, $visited)) {
                return $visited[$key] = true;
            }
        }

        return false;
    }

    /**
     * Determine if the argument is a copy locked by the caller, or by a caller of its own.
     *
     * @param  array<string, bool>  $visited
     */
    protected function handsLocked(MethodScope $caller, CallLike $call, Expr $argument, array &$visited): bool
    {
        $isLocked = false;

        foreach ($this->sources($caller, $argument, $this->runsInTransaction($caller, $call)) as $source) {
            if ($source->message === null) {
                $isLocked = $isLocked || $source->isLocked;

                continue;
            }

            $position = array_search($source->handed, $caller->names, true);

            if (! is_int($position) || ! $this->isExcused($caller, $position, $visited)) {
                return false;
            }

            $isLocked = true;
        }

        return $isLocked;
    }

    /**
     * Get each call that reaches the method, with the method making it.
     *
     * @return list<array{MethodScope, CallLike}>
     */
    protected function callers(MethodScope $scope): array
    {
        if ($scope->callers !== null) {
            return $scope->callers;
        }

        $scope->callers = [];

        foreach ($scope->method->isPublic() ? $this->classesReaching($scope) : [$scope->class] as $class) {
            foreach ($this->scopes($class) as $caller) {
                foreach ($this->resolvedCalls($caller) as [$call, $callee]) {
                    if ($callee->is($scope)) {
                        $scope->callers[] = [$caller, $call];
                    }
                }
            }
        }

        return $scope->callers;
    }

    /**
     * Get the classes in the files that name the method's class, or a class that inherits the method from it.
     *
     * @return list<ClassLike>
     */
    protected function classesReaching(MethodScope $scope): array
    {
        if ($scope->className === '') {
            return [$scope->class];
        }

        $names = [$scope->className];
        $classes = [];

        for ($index = 0; isset($names[$index]); $index++) {
            foreach ($this->classes?->naming($names[$index]) ?? [] as $class) {
                $classes[spl_object_id($class)] = $class;

                if (in_array(strtolower($names[$index]), array_map(strtolower(...), $this->ancestors($class)), true)) {
                    $names = array_values(array_unique([...$names, (string) $class->namespacedName?->toString()]));
                }
            }
        }

        return $classes === [] ? [$scope->class] : array_values($classes);
    }

    /**
     * Get the calls in the method that hand something to a method of the project, with that method.
     *
     * @return list<array{CallLike, MethodScope}>
     */
    protected function resolvedCalls(MethodScope $scope): array
    {
        if ($scope->calls !== null) {
            return $scope->calls;
        }

        $scope->calls = [];

        foreach ($this->nodesIn($scope->method) as $call) {
            $callee = $call instanceof CallLike && $call->getRawArgs() !== [] ? $this->callee($scope, $call) : null;

            if ($callee !== null) {
                $scope->calls[] = [$call, $callee];
            }
        }

        return $scope->calls;
    }

    /**
     * Get the project's method the call reaches, or null when it cannot be followed.
     */
    protected function callee(MethodScope $scope, CallLike $call): ?MethodScope
    {
        $isInvoked = $call instanceof FuncCall && $call->name instanceof Expr;

        if (! $isInvoked && ! $this->isMethodCall($call)) {
            return null;
        }

        $method = $isInvoked ? '__invoke' : $this->methodName($call);
        $own = ! $isInvoked && $this->isOwnCall($call) ? $this->scopeOf($scope->class, $method) : null;

        if ($own !== null) {
            return $own;
        }

        $receiver = match (true) {
            $isInvoked => $call->name,
            $call instanceof StaticCall => $call->class,
            default => $call->var,
        };

        $class = $receiver instanceof Expr ? $this->classOf($scope, $receiver) : $this->classNamed($scope, $receiver);
        $declaring = $class === null ? null : $this->declaringClass($class, $method, fn (string $name) => $this->classes?->find($name));
        $callee = $declaring === null ? null : $this->scopeOf($declaring, $method);

        return $callee?->method->isPublic() ? $callee : null;
    }

    /**
     * Find the class that declares the method: the given one, or a trait or parent it takes the method from.
     *
     * @param  Closure(string): ?ClassLike  $find
     * @param  list<ClassLike>  $seen
     */
    protected function declaringClass(string $class, string $method, Closure $find, array $seen = []): ?ClassLike
    {
        $declaration = $find($class);

        if ($declaration === null || in_array($declaration, $seen, true)) {
            return null;
        }

        if ($declaration->getMethod($method) !== null) {
            return $declaration;
        }

        foreach ($this->ancestors($declaration) as $ancestor) {
            $declaring = $this->declaringClass($ancestor, $method, $find, [...$seen, $declaration]);

            if ($declaring !== null) {
                return $declaring;
            }
        }

        return null;
    }

    /**
     * Get the names of the traits the class uses and of the class it extends.
     *
     * @return list<string>
     */
    protected function ancestors(ClassLike $class): array
    {
        $names = [];

        foreach ($class->getTraitUses() as $use) {
            array_push($names, ...array_map(fn (Name $trait) => $trait->toString(), $use->traits));
        }

        if ($class instanceof Class_ && $class->extends !== null) {
            $names[] = $class->extends->toString();
        }

        return $names;
    }

    /**
     * Get the argument the call gives the parameter.
     */
    protected function argument(CallLike $call, int $position, string $name): ?Expr
    {
        foreach ($call->getRawArgs() as $index => $argument) {
            if (! $argument instanceof Arg || $argument->unpack) {
                return null;
            }

            if ($argument->name === null ? $index === $position : $argument->name->toString() === $name) {
                return $argument->value;
            }
        }

        return null;
    }

    /**
     * Get the name of the class the expression holds an object of, or null when it cannot tell.
     *
     * @param  list<Expr>  $seen
     */
    protected function classOf(MethodScope $scope, Expr $expr, array $seen = []): ?string
    {
        $expr = $this->pickedFrom($expr);

        if (in_array($expr, $seen, true)) {
            return null;
        }

        $seen[] = $expr;
        $name = $this->variableName($expr);

        if ($name === 'this') {
            return $scope->className;
        }

        if ($name !== null) {
            $value = $this->valuesAt($scope->method, $expr, $name)[0];

            return $value === null
                ? $this->declaredClass($scope, $name)
                : $this->classOf($scope, $this->outcomes($value)[0] ?? $value, $seen);
        }

        if ($expr instanceof New_) {
            return $expr->class instanceof Name ? $this->classNamed($scope, $expr->class) : null;
        }

        if ($expr instanceof FuncCall) {
            return $this->resolvedClass($expr);
        }

        return $this->readClass($scope, $expr, $seen);
    }

    /**
     * Get the name of the class app() or resolve() takes from the container.
     */
    protected function resolvedClass(FuncCall $call): ?string
    {
        if (! $call->name instanceof Name || ! in_array($call->name->toLowerString(), ['app', 'resolve'], true)) {
            return null;
        }

        $argument = $call->getRawArgs()[0] ?? null;
        $class = $argument instanceof Arg ? $argument->value : null;

        return $class instanceof ClassConstFetch && $class->class instanceof Name ? $class->class->toString() : null;
    }

    /**
     * Get the name of the model a chain of calls reads.
     *
     * @param  list<Expr>  $seen
     */
    protected function readClass(MethodScope $scope, Expr $expr, array $seen): ?string
    {
        $calls = $this->chain($expr);
        $first = end($calls);

        if ($first === false || $this->readCall($expr) === null) {
            return null;
        }

        if ($first instanceof StaticCall) {
            $class = $first->class instanceof Name ? $this->classNamed($scope, $first->class) : null;

            return $class !== null && $this->isModel($class) ? $class : null;
        }

        return count($calls) === 1 ? $this->classOf($scope, $first->var, $seen) : null;
    }

    /**
     * Get the name of the class the parameter or property is typed as.
     */
    protected function declaredClass(MethodScope $scope, string $name): ?string
    {
        $params = $scope->method->params;
        $type = null;

        if ($this->isPropertyName($name)) {
            $property = substr($name, strlen(static::PROPERTY));
            $type = $scope->class->getProperty($property)?->type;
            $name = $property;
            $params = array_filter($scope->class->getMethod('__construct')->params ?? [], fn ($param) => $param->isPromoted());
        }

        foreach ($params as $param) {
            if ($this->nameOf($param) === $name) {
                $type = $param->type;
            }
        }

        $type = $type instanceof NullableType ? $type->type : $type;

        return $type instanceof Name ? $this->classNamed($scope, $type) : null;
    }

    /**
     * Get the full name of the class the name stands for, which for self and static is the scope's own.
     */
    protected function classNamed(MethodScope $scope, Name $name): string
    {
        return in_array($name->toLowerString(), ['self', 'static'], true) ? $scope->className : $name->toString();
    }
}
