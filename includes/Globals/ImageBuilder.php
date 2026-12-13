<?php

namespace PerryRylance\PhpDoom\Globals;

use PerryRylance\PhpDoom\Elf\Relocation;
use PerryRylance\PhpDoom\Elf\Symbol;
use PerryRylance\PhpDoom\Exceptions\TransformException;
use PerryRylance\PhpDoom\Memory\DataSegment;

/**
 * Builds the initial memory: every tier 3 global placed in the data segment with its initial bytes, and every
 * address in those bytes turned into an address in this memory.
 *
 * A relocation is "the address of this symbol, plus that", which is what the C initialiser meant by `&table[2]`,
 * `"hello"`, or a function's name, and what it points at decides what it becomes:
 *
 *  - a variable in memory (tier 3): its address, plus the offset
 *  - a string literal (a merged string section): the literal, interned in the segment, so one literal has one address
 *  - a function: its index in the function table
 *  - a variable that is not in memory (tier 1 or 2): an error, because nothing can point at it by design. If this
 *    happens, the escape analysis is wrong, which is worth knowing rather than papering over
 *
 * The initial bytes of tier 1 and 2 variables get the same treatment, since a pointer in one (`finecosine`,
 * `char *name = "..."`) is an address in this memory too, and they come back in the image for decoding.
 */
final class ImageBuilder
{
    private DataSegment $segment;

    /** @var array<string, int> */
    private array $addresses = [];

    /** @var array<string, GlobalData> symbol name => the global data defined with that name */
    private array $globalsByName = [];

    /** @var array<string, GlobalData> object id and symbol index => its data, for locals */
    private array $bySymbol = [];

    /** @var array<string, true> */
    private array $functions = [];

    public function __construct(private FunctionTable $functionTable) {}

    /**
     * @param list<string> $literals the string literals in function bodies, which have no relocation to bring them in, so are interned after the data
     */
    public function build(GlobalMatch $match, array $literals = []): DataImage
    {
        $this->segment = new DataSegment();
        $this->addresses = [];
        $this->globalsByName = [];
        $this->bySymbol = [];
        $this->functions = [];

        $data = $match->data;
        ksort($data);

        foreach ($data as $item)
        {
            if ($item->symbol->isGlobal)
                $this->globalsByName[$item->symbol->name] = $item;

            $this->bySymbol[spl_object_id($item->object) . '/' . $item->symbol->index] = $item;
        }

        foreach ($data as $key => $item)
            if ($item->variable->tier() === 3)
                $this->addresses[$key] = $this->segment->reserve($item->size(), $item->object->alignOf($item->symbol));

        $values = [];

        foreach ($data as $key => $item)
        {
            $bytes = $this->patched($item);

            if ($item->variable->tier() === 3)
            {
                if (!$item->isZero() || $item->relocations() !== [])
                    $this->segment->set($this->addresses[$key], $bytes);
            }
            else
                $values[$key] = $bytes;
        }

        foreach ($literals as $literal)
            $this->segment->string($literal);

        return new DataImage($this->addresses, $values, $this->segment->image(), $this->segment->end(), $this->segment->chunks(), $this->functions, $this->segment->strings());
    }

    /**
     * The variable's initial bytes with every address in them filled in.
     */
    private function patched(GlobalData $item): string
    {
        $bytes = $item->bytes();

        foreach ($item->relocations() as $relocation)
        {
            $address = $this->resolve($item, $relocation);

            $bytes = substr_replace($bytes, pack('V', $address & 0xFFFFFFFF), $relocation->offset, 4);
        }

        return $bytes;
    }

    private function resolve(GlobalData $from, Relocation $relocation): int
    {
        $symbol = $relocation->symbol;
        $where = "{$from->variable->name} at +{$relocation->offset}";

        if ($symbol->type === Symbol::FUNC || ($symbol->isUndefined && !isset($this->globalsByName[$symbol->name])))
        {
            if (!$this->functionTable->has($symbol->name))
                throw new TransformException("$where points at {$symbol->name}, which is neither a variable nor a function we know");

            $this->functions[$symbol->name] = true;

            return $this->functionTable->indexOf($symbol->name) + $relocation->addend;
        }

        if ($symbol->type === Symbol::SECTION && str_starts_with($symbol->name, '.rodata.str'))
            return $this->segment->string($this->literal($from, $symbol, $relocation->addend));

        $target = $this->target($from, $symbol, $relocation->addend, $where);
        $address = $this->addresses[$target[0]->variable->key] ?? throw new TransformException(
            "$where points at {$target[0]->variable->name}, which is not in memory (tier {$target[0]->variable->tier()}): nothing should be able to point at it"
        );

        return $address + $target[1];
    }

    /**
     * @return array{GlobalData, int} the data a relocation lands in, and how far in
     */
    private function target(GlobalData $from, Symbol $symbol, int $addend, string $where): array
    {
        if ($symbol->isUndefined)
            return [$this->globalsByName[$symbol->name], $addend];

        // NB: A global defined in another object is undefined here, and found by name. In this object it is found by symbol
        $item = $this->bySymbol[spl_object_id($from->object) . '/' . $symbol->index] ?? null;

        if ($item !== null)
            return [$item, $addend];

        if ($symbol->type === Symbol::SECTION)
        {
            // NB: A section symbol stands for the start of a section, which for -fdata-sections is one variable
            foreach ($this->bySymbol as $candidate)
            {
                if ($candidate->object !== $from->object || $candidate->symbol->section !== $symbol->section)
                    continue;

                $inside = $addend - $candidate->symbol->value;

                if ($inside >= 0 && $inside < $candidate->size())
                    return [$candidate, $inside];
            }
        }

        throw new TransformException("$where points at {$symbol->name}, which is not a variable we know");
    }

    /**
     * The C string at an offset in a merged string section, without its terminator.
     */
    private function literal(GlobalData $from, Symbol $section, int $offset): string
    {
        // NB: A merged string section is only strings, a few kilobytes of them
        $all = $from->object->bytesAt($section, 0, $from->object->sectionSize($section));
        $end = strpos($all, "\0", $offset);

        if ($offset < 0 || $end === false)
            throw new TransformException("There is no string at +$offset in {$section->name}");

        return substr($all, $offset, $end - $offset);
    }
}
