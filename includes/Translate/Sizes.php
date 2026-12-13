<?php

namespace PerryRylance\PhpDoom\Translate;

use InvalidArgumentException;
use PerryRylance\PhpDoom\Exceptions\TransformException;
use PerryRylance\PhpDoom\Layout\Layouts;

/**
 * `sizeof` and alignment of a C type on i386, from the layouts clang gave for the structs.
 */
final class Sizes
{
    /** the source file (without its extension) being translated: what tells apart two private types of the same name */
    private ?string $file = null;

    public function __construct(private Layouts $layouts) {}

    public function inFile(?string $file): void
    {
        $this->file = $file;
    }

    public function layouts(): Layouts
    {
        return $this->layouts;
    }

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

    public function layoutOf(CType $type): \PerryRylance\PhpDoom\Layout\Layout
    {
        return $this->record($type);
    }

    private function record(CType $type): \PerryRylance\PhpDoom\Layout\Layout
    {
        // NB: clang describes a typedef'd anonymous struct as `struct name`, where the layout knows it by the typedef name alone
        $bare = preg_replace('/^(struct|union)\s+/', '', $type->text) ?? $type->text;
        $first = new InvalidArgumentException("No layout for $type->text");

        foreach (array_unique([$type->text, $bare]) as $name)
        {
            try
            {
                return $this->layouts->resolve($name);
            }
            catch (InvalidArgumentException $e)
            {
                $first = $first->getMessage() === "No layout for $type->text" ? $e : $first;
            }

            // NB: Two files can each have a private type of the same name (anim_t), and the file being translated says which
            $same = array_values(array_filter($this->layouts->ambiguousIds($name), fn(string $id) => $this->file !== null && str_contains($id, "/$this->file.")));

            if (count($same) === 1)
                return $this->layouts->get($same[0]);
        }

        throw new TransformException($first->getMessage(), 0, $first);
    }

    /**
     * What a field of a struct is, when the field is a struct or union (an unnamed one has no name to be found by, only its place in the struct).
     */
    public function fieldRecord(CType $record, string $field): ?CType
    {
        try
        {
            $type = $this->layouts->typeAt($this->record($record)->id, $field);
        }
        catch (InvalidArgumentException $e)
        {
            throw new TransformException($e->getMessage(), 0, $e);
        }

        return $type instanceof \PerryRylance\PhpDoom\Layout\RecordType ? CType::record($type->id) : null;
    }

    private function element(CType $array): CType
    {
        return $array->element ?? throw new TransformException("An array of nothing: $array->text");
    }
}
