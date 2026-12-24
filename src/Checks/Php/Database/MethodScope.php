<?php

namespace ClaudioDekker\LaravelGuardrails\Checks\Php\Database;

use PhpParser\Node\Stmt\ClassLike;
use PhpParser\Node\Stmt\ClassMethod;

/**
 * @internal
 */
class MethodScope
{
    /**
     * Whether the method saves the model at each position, once known.
     *
     * @var array<int, bool>
     */
    public array $saves = [];

    /**
     * Create the scope of a method, with the names that hold a model it was handed.
     *
     * @param  array<int|string, string>  $names  the model parameters by their position, and the properties
     */
    public function __construct(
        public readonly string $className,
        public readonly ClassLike $class,
        public readonly ClassMethod $method,
        public readonly array $names,
        public readonly bool $calledInTransaction = false,
    ) {
        //
    }
}
