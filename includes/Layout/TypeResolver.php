<?php

namespace PerryRylance\PhpDoom\Layout;

use PerryRylance\PhpDoom\Exceptions\TransformException;

/**
 * Works out what a field is from how its type is spelled, following typedefs. It only knows names the
 * project declares, so a field of a system type fails loudly and by name rather than being guessed at.
 */
final class TypeResolver
{
    private const INTEGERS = [
        'char', 'signed char', 'unsigned char', 'short', 'short int', 'signed short', 'unsigned short', 'unsigned short int',
        'int', 'signed', 'signed int', 'unsigned', 'unsigned int', 'long', 'long int', 'unsigned long', 'unsigned long int',
        'long long', 'long long int', 'unsigned long long', 'unsigned long long int', '_Bool'
    ];

    /**
     * @param array<string, string> $typedefs typedef name => what it is a typedef of, as clang spells it
     * @param array<string, string> $records how C names a struct or union (a tag, or a typedef for an anonymous one) => its id
     * @param list<string> $ambiguous names that are two or more different structs in different files (both have `anim_t`
     *                                as a private typedef), which can't be told apart by name, unless it is said which file
     * @param array<string, array<string, string>> $local name => file => id, for the ambiguous names
     */
    public function __construct(private array $typedefs, private array $records, private array $ambiguous = [], private array $local = []) {}

    /**
     * @param string|null $file the file whose code spells it, which decides what a name two files both use means
     */
    public function spell(string $type, string $parentType, string $field, ?string $file = null): Spelled
    {
        [$base, $dims] = $this->dimensions($this->strip($type), $type);

        return $this->leaf($base, $dims, $parentType, $field, 0, $file);
    }

    /**
     * The record a typedef is another name for, if it is one.
     */
    public function aliasOf(string $typedef): ?string
    {
        if (!isset($this->typedefs[$typedef]))
            return null;

        try
        {
            $spelled = $this->spell($typedef, '', '');
        }
        catch (TransformException)
        {
            return null;
        }

        return $spelled->kind === SpelledKind::Record && $spelled->dims === [] ? $spelled->recordId : null;
    }

    /**
     * @param list<int> $dims
     */
    private function leaf(string $type, array $dims, string $parentType, string $field, int $depth, ?string $file = null): Spelled
    {
        if ($depth > 32)
            throw new TransformException("Typedefs of $type go round in a circle");

        $type = $this->strip($type);

        if (in_array($type, $this->ambiguous, true))
        {
            $id = $file === null ? null : ($this->local[$type][$file] ?? null);

            if ($id !== null)
                return new Spelled(SpelledKind::Record, $dims, $id);

            throw new TransformException("'$type' is the name of more than one struct in the program, so it can't be told which one, for $parentType.$field");
        }

        // NB: "int (*)[3]" is a pointer to an array, "int (*[6])(int)" an array of function pointers
        if (str_ends_with($type, '*') || str_contains($type, '(*'))
            return new Spelled(SpelledKind::Pointer, $dims);

        if (preg_match('/^(struct|union)\b/', $type) === 1)
        {
            $id = $this->records[$type] ?? $this->records["__typeof__((($parentType *) 0)->$field)"] ?? null;

            if ($id === null)
                throw new TransformException("Can't tell which struct or union '$type' is, for $parentType.$field");

            return new Spelled(SpelledKind::Record, $dims, $id);
        }

        if (isset($this->records[$type]))
            return new Spelled(SpelledKind::Record, $dims, $this->records[$type]);

        if (preg_match('/^enum\b/', $type) === 1 || in_array($type, self::INTEGERS, true))
            return new Spelled(SpelledKind::Integer, $dims);

        if (in_array($type, ['float', 'double', 'long double'], true))
            throw new TransformException("Floating point ($type) is not supported, for $parentType.$field");

        if (isset($this->typedefs[$type]))
        {
            $target = $this->typedefs[$type];

            // NB: A typedef of an enum or an anonymous struct is spelled as its own name
            if ($target === $type)
                return new Spelled(SpelledKind::Integer, $dims);

            [$base, $inner] = $this->dimensions($this->strip($target), $target);

            return $this->leaf($base, [...$dims, ...$inner], $parentType, $field, $depth + 1, $file);
        }

        throw new TransformException("Don't know what '$type' is, for $parentType.$field. If it is from a system header, it isn't kept");
    }

    /**
     * Splits "fixed_t[2][4]" into "fixed_t" and [2, 4].
     *
     * @return array{string, list<int>}
     */
    private function dimensions(string $type, string $original): array
    {
        $dims = [];

        // NB: An array of function pointers has its dimension inside the brackets: "void (*[3])(int)"
        if (preg_match('/\(\*+\[(\d+)\]\)/', $type, $m) === 1)
            return [preg_replace('/\(\*+\[\d+\]\)/', '(*)', $type) ?? $type, [(int) $m[1]]];

        // NB: "int (*)[3]" is a pointer to an array, which has no dimensions of its own
        if (str_contains($type, '(*'))
            return [$type, []];

        if (str_contains($type, '[]'))
            throw new TransformException("'$original' has no size, so can't be laid out");

        while (preg_match('/^(.*)\[(\d+)\]$/', $type, $m) === 1)
        {
            array_unshift($dims, (int) $m[2]);

            $type = trim($m[1]);
        }

        return [$type, $dims];
    }

    private function strip(string $type): string
    {
        return trim((string) preg_replace('/\s+/', ' ', (string) preg_replace('/\b(const|volatile|restrict)\b/', '', $type)));
    }
}
