<?php

namespace ClaudioDekker\LaravelGuardrails\Checks\Php\Database;

use PhpParser\Node\Expr\CallLike;
use PhpParser\Node\Stmt\ClassLike;
use PhpParser\Node\Stmt\ClassMethod;

/**
 * @internal
 */
class MethodScope
{
    /**
     * The calls that hand something to a method of the project, with that method, once resolved.
     *
     * @var list<array{CallLike, self}>|null
     */
    public ?array $calls = null;

    /**
     * The calls that reach the method, each with the method making it, once found.
     *
     * @var list<array{self, CallLike}>|null
     */
    public ?array $callers = null;

    /**
     * Whether the method saves the model at each position, once known.
     *
     * @var array<int, bool>
     */
    public array $saves = [];

    /**
     * Whether a caller hands over a locked copy at each position, once known.
     *
     * @var array<int, bool>
     */
    public array $excused = [];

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

    /**
     * Get the method's name for a message.
     */
    public function label(): string
    {
        return basename(str_replace('\\', '/', $this->className))."::{$this->method->name}()";
    }

    /**
     * Determine if both scopes are of the same method.
     */
    public function is(self $scope): bool
    {
        return strcasecmp($this->className, $scope->className) === 0
            && strcasecmp($this->method->name->toString(), $scope->method->name->toString()) === 0;
    }
}
