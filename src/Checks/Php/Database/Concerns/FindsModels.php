<?php

namespace ClaudioDekker\LaravelGuardrails\Checks\Php\Database\Concerns;

use Composer\Autoload\ClassLoader;
use PhpParser\Error;
use PhpParser\Node;
use PhpParser\Node\Stmt\Class_;
use PhpParser\Node\Stmt\ClassLike;
use PhpParser\NodeFinder;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitor\NameResolver;
use PhpParser\ParserFactory;

trait FindsModels
{
    /**
     * Whether each class looked up so far is an Eloquent model, keyed by its name in lowercase.
     *
     * @var array<string, bool>
     */
    protected array $models = [];

    /**
     * The declarations read from the files Composer loads, by lowercase class name.
     *
     * @var array<string, ClassLike|null>
     */
    protected array $loadedClasses = [];

    /**
     * Determine if the class is an Eloquent model, reading each class it extends from its file.
     *
     * No class is loaded, so a model whose code would fail to load, such as one using a trait that is missing, is still found.
     * Class names are compared in any case, as PHP compares them.
     */
    protected function isModel(string $class): bool
    {
        $key = strtolower($class);

        if ($key === strtolower(static::MODEL)) {
            return true;
        }

        if (isset($this->models[$key])) {
            return $this->models[$key];
        }

        // We will take the class as no model until its parents are read,
        // so a class that extends itself through them ends the search
        // and is no model either, since PHP refuses to declare it.
        $this->models[$key] = false;

        $parent = $this->parentOf($class);

        return $this->models[$key] = $parent !== null && $this->isModel($parent);
    }

    /**
     * Get the name of the class the class extends, from its file.
     */
    protected function parentOf(string $class): ?string
    {
        $declaration = $this->modelDeclaration($class);

        return $declaration instanceof Class_ ? $declaration->extends?->toString() : null;
    }

    /**
     * Find the declaration of a model, its parent or trait.
     */
    protected function modelDeclaration(string $class): ?ClassLike
    {
        return $this->sourceClass($class) ?? $this->loadedClasses[strtolower($class)] ??= $this->declarationOf($class);
    }

    /**
     * Get the declaration of the class, from the file Composer loads.
     */
    protected function declarationOf(string $class): ?ClassLike
    {
        $path = $this->classFile($class);

        if ($path === null) {
            return null;
        }

        $declaration = (new NodeFinder)->findFirst(
            $this->statementsIn($path),
            fn (Node $node) => $node instanceof ClassLike && strcasecmp((string) $node->namespacedName?->toString(), $class) === 0,
        );

        return $declaration instanceof ClassLike ? $declaration : null;
    }

    /**
     * Get the path of the file Composer would load the class from.
     */
    protected function classFile(string $class): ?string
    {
        foreach (ClassLoader::getRegisteredLoaders() as $loader) {
            $path = $loader->findFile($class);

            if (is_string($path) && is_file($path)) {
                return $path;
            }
        }

        return null;
    }

    /**
     * Get the statements of a PHP file, with names resolved.
     *
     * A file that does not parse has none.
     *
     * @return array<Node>
     */
    protected function statementsIn(string $path): array
    {
        try {
            $statements = (new ParserFactory)->createForHostVersion()->parse((string) file_get_contents($path)) ?? [];
        } catch (Error) {
            return [];
        }

        return (new NodeTraverser(new NameResolver))->traverse($statements);
    }
}
