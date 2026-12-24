<?php

namespace ClaudioDekker\LaravelGuardrails\Checks\Php\Database\Concerns;

use PhpParser\Node\Expr;
use PhpParser\Node\Stmt\ClassLike;
use PhpParser\Node\Stmt\ClassMethod;

/**
 * @internal
 */
trait FindsHandedProperties
{
    /**
     * Get the names of the properties typed as an Eloquent model that hold one the class was handed.
     *
     * A property nothing in the class assigns is filled from outside it, so it holds one too.
     *
     * @return list<string>
     */
    protected function handedProperties(ClassLike $class): array
    {
        $names = [];

        foreach ($class->getMethod('__construct')->params ?? [] as $param) {
            if ($param->isPromoted() && $this->isModelTyped($param)) {
                $names[] = static::PROPERTY.$this->nameOf($param);
            }
        }

        foreach ($class->getProperties() as $property) {
            if (! $this->isModelTyped($property)) {
                continue;
            }

            foreach ($property->props as $item) {
                $name = static::PROPERTY.$item->name->toString();

                if ($this->isFilledFromOutside($class->getMethods(), $name)) {
                    $names[] = $name;
                }
            }
        }

        return $names;
    }

    /**
     * Determine if a method assigns the property a model it was handed, or no method assigns it at all.
     *
     * @param  array<ClassMethod>  $methods
     */
    protected function isFilledFromOutside(array $methods, string $property): bool
    {
        $isAssigned = false;

        foreach ($methods as $method) {
            foreach ($this->assignments($method, $property) as [, $value]) {
                $isAssigned = true;

                if ($this->mayBeHanded($method, $value)) {
                    return true;
                }
            }
        }

        return ! $isAssigned;
    }

    /**
     * Determine if the value may be a model the method was handed, as it was handed it.
     */
    protected function mayBeHanded(ClassMethod $method, Expr $value): bool
    {
        foreach ($this->outcomes($value) as $outcome) {
            $model = $this->beforeFluent($outcome);
            $variable = $this->variableName($model);

            if ($variable !== null
                && in_array($variable, $this->modelParameters($method), true)
                && in_array(null, $this->valuesAt($method, $model, $variable), true)
            ) {
                return true;
            }
        }

        return false;
    }
}
