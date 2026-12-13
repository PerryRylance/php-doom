<?php

namespace PerryRylance\PhpDoom\Index;

use PerryRylance\PhpDoom\Reduce\Json;
use stdClass;

/**
 * Works out the shape of a C type from its spelling, following typedefs.
 */
final class TypeClassifier
{
    /** @var array<string, string> typedef name => what it is a typedef of */
    private array $typedefs = [];

    /** @var array<string, true> typedefs that declare their own struct or union */
    private array $owningRecords = [];

    public function addTypedef(stdClass $declaration): void
    {
        $name = Json::string($declaration, 'name');
        $type = Json::optObject($declaration, 'type');

        if ($type === null)
            return;

        $this->typedefs[$name] = Json::string($type, 'qualType');

        $first = Json::children($declaration)[0] ?? null;
        $owned = $first === null ? null : Json::optObject($first, 'ownedTagDecl');

        if ($owned !== null && Json::optString($owned, 'kind') === 'RecordDecl')
            $this->owningRecords[$name] = true;
    }

    public function shape(string $type): Shape
    {
        $type = $this->resolveArray($this->strip($type));

        // NB: An unnamed struct is spelled "struct (unnamed struct at file:line:col)", which has no brackets
        // in it. A pointer to an array has its brackets inside parentheses, and is a pointer
        if (str_contains($type, '[') && !str_ends_with($type, '*') && preg_match('/\(\*+\)/', $type) !== 1)
        {
            $element = trim((string) preg_replace('/\[.*$/', '', $type));

            return $this->isRecord($element) ? Shape::ArrayOfRecords : Shape::ArrayOfScalars;
        }

        return $this->isRecord($type) ? Shape::Record : Shape::Scalar;
    }

    /**
     * A typedef of an array type is an array: `typedef int vec[3]; vec v;`
     */
    private function resolveArray(string $type): string
    {
        $original = $type;

        for ($depth = 0; $depth < 32 && isset($this->typedefs[$type]); $depth++)
        {
            $target = $this->strip($this->typedefs[$type]);

            if (str_contains($target, '[') && preg_match('/^(struct|union)\b/', $target) !== 1)
                return $target;

            $type = $target;
        }

        return $original;
    }

    private function strip(string $type): string
    {
        return trim((string) preg_replace('/\b(const|volatile|restrict)\b/', '', $type));
    }

    private function isRecord(string $type, int $depth = 0): bool
    {
        $type = $this->strip($type);

        // NB: A pointer to a struct is spelled "struct s *", so the star comes first
        if ($type === '' || str_ends_with($type, '*'))
            return false;

        if (preg_match('/^(struct|union)\b/', $type) === 1)
            return true;

        if (str_contains($type, '('))
            return false; // NB: A function pointer

        if (isset($this->owningRecords[$type]))
            return true;

        // NB: A cycle can't happen in valid C, but this would never end if it did
        if (!isset($this->typedefs[$type]) || $depth > 32)
            return false;

        $target = $this->typedefs[$type];

        // NB: A typedef of an array is an array, not a record
        return !str_contains($target, '[') && $this->isRecord($target, $depth + 1);
    }
}
