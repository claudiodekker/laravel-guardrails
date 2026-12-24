<?php

namespace ClaudioDekker\LaravelGuardrails\Checks\Php\Database\Concerns;

use ClaudioDekker\LaravelGuardrails\Checks\Php\Database\MethodScope;
use PhpParser\Node;
use PhpParser\Node\Name;
use PhpParser\Node\NullableType;
use PhpParser\Node\Param;
use PhpParser\Node\Stmt\Class_;
use PhpParser\Node\Stmt\ClassLike;
use PhpParser\Node\Stmt\ClassMethod;
use PhpParser\Node\Stmt\Property;
use PhpParser\Node\UnionType;

/**
 * @internal
 */
trait ReadsDeclaredTypes
{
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
        $type = $this->typeName($declaration->type);

        return $type !== null && $this->isModel($type->toString());
    }

    /**
     * Get the class a parameter or property holds.
     */
    protected function declaredClass(MethodScope $scope, string $name): ?string
    {
        if (! $this->isPropertyName($name)) {
            return $this->classTyped($scope, $this->parameterType($scope->method->params, $name));
        }

        foreach ($this->lineage($scope->class, $this->sourceClass(...)) as $class) {
            $type = $this->propertyType($class, substr($name, strlen(static::PROPERTY)));

            if ($type !== null) {
                return $this->classTyped($scope, $type);
            }
        }

        return null;
    }

    /**
     * Get the type the class declares for the property.
     */
    protected function propertyType(ClassLike $class, string $name): ?Node
    {
        $params = array_filter($class->getMethod('__construct')->params ?? [], fn (Param $param) => $param->isPromoted());

        return $class->getProperty($name)->type ?? $this->parameterType($params, $name);
    }

    /**
     * Get the declared type of the parameter.
     *
     * @param  array<Param>  $params
     */
    protected function parameterType(array $params, string $name): ?Node
    {
        foreach ($params as $param) {
            if ($this->nameOf($param) === $name) {
                return $param->type;
            }
        }

        return null;
    }

    /**
     * Get the name of the parameter's variable.
     */
    protected function nameOf(Param $param): string
    {
        return (string) $this->variableName($param->var);
    }

    /**
     * Get the full name of the typed class.
     */
    protected function classTyped(MethodScope $scope, ?Node $type): ?string
    {
        $types = $type instanceof UnionType ? $type->types : [$type];
        $names = array_values(array_filter(array_map($this->typeName(...), $types)));

        return count($names) === 1 ? $this->classNamed($scope, $names[0]) : null;
    }

    /**
     * Get the full name of the class.
     */
    protected function classNamed(MethodScope $scope, Name $name): string
    {
        $extends = $scope->class instanceof Class_ ? $scope->class->extends : null;

        return match ($name->toLowerString()) {
            'self', 'static' => $scope->className,
            'parent' => ($extends ?? $name)->toString(),
            default => $name->toString(),
        };
    }

    /**
     * Get the class name a type holds, nullable or not.
     */
    protected function typeName(?Node $type): ?Name
    {
        $type = $type instanceof NullableType ? $type->type : $type;

        return $type instanceof Name ? $type : null;
    }
}
