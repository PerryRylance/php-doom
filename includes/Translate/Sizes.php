<?php

namespace PerryRylance\PhpDoom\Translate;

use InvalidArgumentException;
use PerryRylance\PhpDoom\Exceptions\TransformException;
use PerryRylance\PhpDoom\Layout\Layouts;

/**
 * `sizeof` and alignment of a C type on i386, from the layouts clang gave for the structs.
 */
final readonly class Sizes
{
    public function __construct(private Layouts $layouts) {}

    public function sizeOf(CType $type): int
    {
        return match ($type->kind)
        {
            TypeKind::Int => intdiv($type->bits, 8),
            TypeKind::Float => 8,
            TypeKind::Pointer => 4,
            TypeKind::Record => $this->record($type)->size,
            TypeKind::Array => ($type->count ?? throw new TransformException("An array with no size has no sizeof: $type->text")) * $this->sizeOf($this->element($type)),
            default => throw new TransformException("$type->text has no sizeof")
        };
    }

    public function alignOf(CType $type): int
    {
        return match ($type->kind)
        {
            TypeKind::Int => intdiv($type->bits, 8),
            // NB: i386 aligns a double to 4 in a struct, but to 8 on the stack is what keeps a load from straddling
            TypeKind::Float => 4,
            TypeKind::Pointer => 4,
            TypeKind::Record => $this->record($type)->align,
            TypeKind::Array => $this->alignOf($this->element($type)),
            default => throw new TransformException("$type->text has no alignment")
        };
    }

    /**
     * Where a field is in a record, and the record's own name for the question.
     */
    public function offsetOf(CType $record, string $field): int
    {
        try
        {
            return $this->layouts->offsetof($this->record($record)->id, $field);
        }
        catch (InvalidArgumentException $e)
        {
            throw new TransformException($e->getMessage(), 0, $e);
        }
    }

    private function record(CType $type): \PerryRylance\PhpDoom\Layout\Layout
    {
        try
        {
            return $this->layouts->resolve($type->text);
        }
        catch (InvalidArgumentException $e)
        {
            // NB: clang describes a typedef'd anonymous struct as `struct name`, where the layout knows it by the typedef name alone
            $bare = preg_replace('/^(struct|union)\s+/', '', $type->text) ?? $type->text;

            if ($bare !== $type->text)
            {
                try
                {
                    return $this->layouts->resolve($bare);
                }
                catch (InvalidArgumentException)
                {
                }
            }

            throw new TransformException($e->getMessage(), 0, $e);
        }
    }

    private function element(CType $array): CType
    {
        return $array->element ?? throw new TransformException("An array of nothing: $array->text");
    }
}
