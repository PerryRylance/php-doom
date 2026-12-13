<?php

namespace PerryRylance\PhpDoom\Elf;

use PerryRylance\PhpDoom\Exceptions\TransformException;

/**
 * Reads a relocatable 32-bit little-endian x86 ELF object (what `clang -c` makes for the target): its sections, its
 * symbols, and the relocations in its data. That is everything needed to know what a global's initial bytes are, and
 * which of them are addresses of something else.
 *
 * i386 uses REL relocations, so the addend is not in the relocation but in the bytes it applies to, and is read
 * from there.
 */
final class ElfObject
{
    private const R_386_32 = 1;

    /** @var array<int, Section> */
    private array $sections = [];

    /** @var array<int, Symbol> */
    private array $symbols = [];

    /** @var array<string, Symbol> */
    private array $byName = [];

    /** @var array<int, list<array{int, int, int}>> target section => [offset, symbol index, type] */
    private array $relocations = [];

    private function __construct(private string $bytes) {}

    public static function parse(string $bytes): self
    {
        if (strlen($bytes) < 52 || !str_starts_with($bytes, "\x7FELF"))
            throw new TransformException('Not an ELF file');

        if ($bytes[4] !== "\x01")
            throw new TransformException('Only 32-bit ELF is supported (the target is i386)');

        if ($bytes[5] !== "\x01")
            throw new TransformException('Only little-endian ELF is supported');

        $object = new self($bytes);
        $object->read();

        return $object;
    }

    /**
     * @return array<string|int, int>
     */
    private function unpackAt(string $format, int $offset): array
    {
        $values = unpack($format, $this->bytes, $offset);

        if ($values === false)
            throw new TransformException("The ELF file is truncated at $offset");

        return array_map(fn(mixed $v) => is_int($v) ? $v : 0, $values);
    }

    private function read(): void
    {
        $header = $this->unpackAt('vtype/vmachine/x4/Ventry/Vphoff/Vshoff', 16);

        if ($header['type'] !== 1)
            throw new TransformException('Only relocatable ELF objects are supported');

        if ($header['machine'] !== 3)
            throw new TransformException('Only i386 ELF objects are supported');

        $more = $this->unpackAt('vshentsize/vshnum/vshstrndx', 46);

        $raw = [];

        for ($i = 0; $i < $more['shnum']; $i++)
            $raw[$i] = $this->unpackAt('Vname/Vtype/Vflags/Vaddr/Voffset/Vsize/Vlink/Vinfo/Valign/Ventsize', $header['shoff'] + $i * $more['shentsize']);

        $names = $raw[$more['shstrndx']] ?? throw new TransformException('The ELF file has no section names');

        foreach ($raw as $i => $s)
            $this->sections[$i] = new Section($i, $this->string($names['offset'] + $s['name']), $s['type'], $s['flags'], $s['offset'], $s['size'], $s['link'], $s['info'], $s['align']);

        foreach ($raw as $i => $s)
        {
            if ($s['type'] === 2)
                $this->readSymbols($s);
        }

        foreach ($raw as $s)
        {
            if ($s['type'] === 9)
                $this->readRelocations($s);
        }
    }

    /**
     * @param array<string|int, int> $table
     */
    private function readSymbols(array $table): void
    {
        $strings = $this->sections[$table['link']] ?? throw new TransformException('The symbol table has no string table');

        for ($i = 0; $i < intdiv($table['size'], 16); $i++)
        {
            $s = $this->unpackAt('Vname/Vvalue/Vsize/Cinfo/Cother/vshndx', $table['offset'] + $i * 16);
            $type = $s['info'] & 0xF;

            $name = $type === Symbol::SECTION
                ? ($this->sections[$s['shndx']]->name ?? '')
                : $this->string($strings->offset + $s['name']);

            $symbol = new Symbol($i, $name, $s['value'], $s['size'], $type, ($s['info'] >> 4) !== 0, $s['shndx'] >= 0xFF00 ? 0 : $s['shndx']);

            $this->symbols[$i] = $symbol;

            if ($type !== Symbol::SECTION && $name !== '')
                $this->byName[$name] = $symbol;
        }
    }

    /**
     * @param array<string|int, int> $section
     */
    private function readRelocations(array $section): void
    {
        $target = $section['info'];

        for ($i = 0; $i < intdiv($section['size'], 8); $i++)
        {
            $r = $this->unpackAt('Voffset/Vinfo', $section['offset'] + $i * 8);

            $this->relocations[$target] []= [$r['offset'], $r['info'] >> 8, $r['info'] & 0xFF];
        }
    }

    private function string(int $offset): string
    {
        $end = strpos($this->bytes, "\0", $offset);

        if ($end === false)
            throw new TransformException("An unterminated string in the ELF file at $offset");

        return substr($this->bytes, $offset, $end - $offset);
    }

    public function symbol(string $name): Symbol
    {
        return $this->byName[$name] ?? throw new TransformException("No symbol called $name in the object");
    }

    /**
     * Every named variable defined in this object, in the order of its symbol table.
     *
     * @return list<Symbol>
     */
    public function dataSymbols(): array
    {
        $data = [];

        foreach ($this->symbols as $symbol)
            if ($symbol->type === Symbol::OBJECT && !$symbol->isUndefined && ($this->sections[$symbol->section]->isData ?? false))
                $data []= $symbol;

        return $data;
    }

    public function isZeroInitialised(string $name): bool
    {
        return $this->isZero($this->symbol($name));
    }

    public function isZero(Symbol $symbol): bool
    {
        return $this->sectionOf($symbol)->type === Section::NOBITS;
    }

    /**
     * What is at the symbol: its initial bytes, which are zeros for anything the compiler left to the zeroed section.
     */
    public function bytesOf(string $name): string
    {
        return $this->bytesOfSymbol($this->symbol($name));
    }

    public function bytesOfSymbol(Symbol $symbol): string
    {
        return $this->bytesAt($symbol, 0, $symbol->size);
    }

    /**
     * @param int $offset from the start of the symbol (a section symbol is the start of its section)
     */
    public function bytesAt(Symbol $symbol, int $offset, int $length): string
    {
        $section = $this->sectionOf($symbol);

        if ($length === 0)
            return '';

        if ($section->type === Section::NOBITS)
            return str_repeat("\0", $length);

        $start = $section->offset + $symbol->value + $offset;

        if ($symbol->value + $offset + $length > $section->size)
            throw new TransformException("{$symbol->name}+$offset for $length bytes is outside {$section->name}");

        return substr($this->bytes, $start, $length);
    }

    /**
     * The relocations inside a symbol's bytes, at offsets from the start of the symbol.
     *
     * @return list<Relocation>
     */
    public function relocationsOf(string $name): array
    {
        return $this->relocationsOfSymbol($this->symbol($name));
    }

    /**
     * @return list<Relocation>
     */
    public function relocationsOfSymbol(Symbol $symbol): array
    {
        $name = $symbol->name;
        $section = $this->sectionOf($symbol);

        $result = [];

        foreach ($this->relocations[$section->index] ?? [] as [$offset, $index, $type])
        {
            if ($offset < $symbol->value || $offset >= $symbol->value + $symbol->size)
                continue;

            if ($type !== self::R_386_32)
                throw new TransformException("The data of $name has a relocation of type $type, and only absolute 32-bit addresses are supported");

            $target = $this->symbols[$index] ?? throw new TransformException("A relocation in $name names a symbol that isn't there");
            $addend = $this->unpackAt('Vaddend', $section->offset + $offset)['addend'];

            // NB: PHP's V is unsigned, and an addend is signed
            $result []= new Relocation($offset - $symbol->value, $target, $addend >= 0x80000000 ? $addend - 0x100000000 : $addend);
        }

        return $result;
    }

    /**
     * How the section a symbol is in is aligned, which is how its variable has to be.
     */
    public function alignOf(Symbol $symbol): int
    {
        return max(1, $this->sectionOf($symbol)->align);
    }

    public function sectionSize(Symbol $symbol): int
    {
        return $this->sectionOf($symbol)->size;
    }

    public function sectionNameOf(Symbol $symbol): string
    {
        return $this->sectionOf($symbol)->name;
    }

    /**
     * @return list<Symbol> every symbol, for finding what a relocation's section symbol stands for
     */
    public function symbols(): array
    {
        return array_values($this->symbols);
    }

    private function sectionOf(Symbol $symbol): Section
    {
        return $this->sections[$symbol->section] ?? throw new TransformException("{$symbol->name} is in no section");
    }
}
