<?php

namespace PerryRylance\PhpDoom\Translate;

/**
 * What the translator needs to know about the project's own type names.
 */
final class TypeContext
{
    /**
     * @param array<string, bool> $enums enum tag or typedef name => whether it is signed (clang: unsigned unless an enumerator is negative)
     * @param array<string, string> $typedefs name => what it is a typedef of, as clang spells it
     * @param list<string> $records typedef names of anonymous structs and unions, which are their own name
     */
    public function __construct(private array $enums = [], private array $typedefs = [], private array $records = []) {}

    public function isRecord(string $name): bool
    {
        return in_array($name, $this->records, true);
    }

    public function enumIsSigned(string $name): bool
    {
        return $this->enums[$name] ?? false;
    }

    public function typedef(string $name): ?string
    {
        if (isset($this->typedefs[$name]))
            return $this->typedefs[$name];

        return isset($this->enums[$name]) ? $name : null;
    }
}
