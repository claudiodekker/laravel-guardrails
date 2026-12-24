<?php

namespace ClaudioDekker\LaravelGuardrails\Checks\Php\Database\Concerns;

use ClaudioDekker\LaravelGuardrails\Checks\Php\Database\MethodScope;
use Closure;
use PhpParser\Node\Arg;
use PhpParser\Node\Expr;
use PhpParser\Node\Expr\CallLike;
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
     * Get each model the method hands to a private or protected method of its class, with the call, that method and the position of its parameter.
     *
     * @return list<array{CallLike, Expr, MethodScope, int}>
     */
    protected function handovers(MethodScope $scope): array
    {
        $handovers = [];

        foreach ($this->calls($scope->method) as $call) {
            $callee = $this->isOwnCall($call) ? $this->scopeOf($scope->class, $this->methodName($call)) : null;

            if ($callee === null || $callee->method->isPublic()) {
                continue;
            }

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
            if ($this->isHandedAt($scope, $argument, $position) && $this->saves($callee, $handedPosition, $visited)) {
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

        return $this->readClass($scope, $expr, $seen);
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
