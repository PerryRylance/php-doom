<?php

namespace PerryRylance\PhpDoom\Globals;

use InvalidArgumentException;

/**
 * A function pointer is an index into this table, and NULL is 0, so the first function is 1. The order is the sorted
 * order of the names, so it is the same on every build, and doesn't depend on what happened to be pointed at first.
 */
final class FunctionTable
{
    /** @var list<string> */
    private array $names;

    /** @var array<string, int> */
    private array $indexes = [];

    /**
     * @param iterable<string> $names
     */
    public function __construct(iterable $names)
    {
        $unique = [];

        foreach ($names as $name)
            $unique[$name] = true;

        $this->names = array_keys($unique);
        sort($this->names, SORT_STRING);

        foreach ($this->names as $i => $name)
            $this->indexes[$name] = $i + 1;
    }

    public function has(string $name): bool
    {
        return isset($this->indexes[$name]);
    }

    public function indexOf(string $name): int
    {
        return $this->indexes[$name] ?? throw new InvalidArgumentException("$name is not in the function table");
    }

    public function nameOf(int $index): string
    {
        return $this->names[$index - 1] ?? throw new InvalidArgumentException("There is no function $index");
    }

    /**
     * @return list<string> index 1 first
     */
    public function names(): array
    {
        return $this->names;
    }
}
