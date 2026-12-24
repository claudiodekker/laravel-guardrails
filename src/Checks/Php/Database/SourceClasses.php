<?php

namespace ClaudioDekker\LaravelGuardrails\Checks\Php\Database;

use ClaudioDekker\LaravelGuardrails\File;
use ClaudioDekker\LaravelGuardrails\Kind;
use ClaudioDekker\LaravelGuardrails\Project;
use ClaudioDekker\LaravelGuardrails\SyntaxError;
use PhpParser\Node\Stmt\ClassLike;

/**
 * @internal
 */
class SourceClasses
{
    /**
     * The paths of the project's source files.
     *
     * @var list<string>
     */
    protected array $paths;

    /**
     * The classes of each file parsed so far, by its path.
     *
     * @var array<string, list<ClassLike>>
     */
    protected array $classes = [];

    /**
     * Create the finder of the classes in the project's source files.
     */
    public function __construct(public readonly Project $project)
    {
        $this->paths = array_values(array_filter(
            $project->paths(),
            fn (string $path) => str_ends_with($path, '.php')
                && ! File::isSkippedPath($path)
                && $project->layout()->kindOf($path) === Kind::SOURCE,
        ));
    }

    /**
     * Find the class of the given name in the file named after it.
     */
    public function find(string $class): ?ClassLike
    {
        $file = $this->shortName($class).'.php';

        foreach ($this->paths as $path) {
            if (strcasecmp(basename($path), $file) !== 0) {
                continue;
            }

            foreach ($this->classesIn($path) as $found) {
                if (strcasecmp((string) $found->namespacedName?->toString(), $class) === 0) {
                    return $found;
                }
            }
        }

        return null;
    }

    /**
     * Get the classes in each file whose text names the class.
     *
     * @return list<ClassLike>
     */
    public function naming(string $class): array
    {
        $name = $this->shortName($class);
        $classes = [];

        foreach ($this->project->contentsOf($this->paths) as $path => $contents) {
            if (stripos($contents, $name) !== false) {
                array_push($classes, ...$this->classesIn($path));
            }
        }

        return $classes;
    }

    /**
     * Get the classes the file declares, or none when it does not parse.
     *
     * @return list<ClassLike>
     */
    protected function classesIn(string $path): array
    {
        if (isset($this->classes[$path])) {
            return $this->classes[$path];
        }

        $file = new File($path, (string) $this->project->read($path), Kind::SOURCE, $this->project);

        try {
            return $this->classes[$path] = $file->findInstanceOf(ClassLike::class);
        } catch (SyntaxError) {
            return $this->classes[$path] = [];
        }
    }

    /**
     * Get the name of the class without its namespace.
     */
    protected function shortName(string $class): string
    {
        return basename(str_replace('\\', '/', $class));
    }
}
