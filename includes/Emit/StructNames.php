<?php

namespace PerryRylance\PhpDoom\Emit;

use PerryRylance\PhpDoom\Exceptions\TransformException;
use PerryRylance\PhpDoom\Layout\Layout;
use PerryRylance\PhpDoom\Layout\Layouts;

/**
 * What each struct and union is called in the generated PHP. The name is the one C code reads as, so that
 * `mobj_t` is `mobj_s` when the generated code says `mobj_s::MOMX`: the tag if it has one, else its typedef.
 * An unnamed record nested in another is named `<parent>_<field>`.
 *
 * Two different structs with one name (a private `typedef struct {...} anim_t` in each of two files) are told apart
 * by the file's name: `p_spec_anim_t`. A name that PHP couldn't tell apart (it is case-insensitive) is an error.
 */
final class StructNames
{
    /** @var array<string, string> id => class name */
    private array $names = [];

    /** @var array<string, string> C name or alias => class name, where it is not ambiguous */
    private array $byC = [];

    public function __construct(private Layouts $layouts)
    {
        $bases = [];

        foreach ($layouts->all() as $layout)
            $bases[$layout->id] = $this->base($layout, 0);

        $count = array_count_values($bases);

        foreach ($layouts->all() as $layout)
        {
            $name = $bases[$layout->id];

            if ($count[$name] > 1)
                $name = $this->stem($layout->id) . '_' . $name;

            $this->names[$layout->id] = $name;
        }

        /** @var array<string, string> $seen lowercase name => the name */
        $seen = [];

        foreach ($this->names as $name)
        {
            $lower = strtolower($name);

            if (isset($seen[$lower]))
                throw new TransformException("The struct names $name and {$seen[$lower]} are the same to PHP, which doesn't tell classes apart by case");

            $seen[$lower] = $name;
        }

        $ambiguous = [];

        foreach ($layouts->all() as $layout)
            foreach ([$layout->type, ...$layout->aliases] as $c)
            {
                if (isset($this->byC[$c]) && $this->byC[$c] !== $this->names[$layout->id])
                    $ambiguous[$c] = true;

                $this->byC[$c] = $this->names[$layout->id];
            }

        $this->byC = array_diff_key($this->byC, $ambiguous);
    }

    public function of(Layout $layout): string
    {
        return $this->names[$layout->id] ?? throw new TransformException("No name for $layout->type");
    }

    /**
     * By any name C has for it: `struct mobj_s`, `mobj_s`, `mobj_t`.
     */
    public function named(string $c): string
    {
        return $this->byC[$c] ?? $this->byC["struct $c"] ?? $this->byC["union $c"] ?? throw new TransformException("No struct is known as '$c', or it is known by more than one");
    }

    private function base(Layout $layout, int $depth): string
    {
        if ($depth > 8)
            throw new TransformException("Records nested too deep to name: $layout->type");

        if (preg_match('/^(?:struct|union) (\w+)$/', $layout->type, $m) === 1)
            return $m[1];

        if (preg_match('/^__typeof__\(\(\((.+) \*\) 0\)->(\w+)\)$/', $layout->type, $m) === 1)
            return $this->base($this->layouts->find($m[1]), $depth + 1) . '_' . $m[2];

        // NB: The typedef an anonymous struct was probed by is the name it was declared with
        if (preg_match('/^\w+$/', $layout->type) === 1)
            return $layout->type;

        throw new TransformException("Can't make a name for $layout->type");
    }

    private function stem(string $id): string
    {
        return pathinfo(explode(':', $id)[0], PATHINFO_FILENAME);
    }
}
