<?php

namespace PerryRylance\PhpDoom\Struct;

use InvalidArgumentException;
use PerryRylance\PhpDoom\Layout\ArrayType;
use PerryRylance\PhpDoom\Layout\FieldType;
use PerryRylance\PhpDoom\Layout\IntegerType;
use PerryRylance\PhpDoom\Layout\Layouts;
use PerryRylance\PhpDoom\Layout\PointerType;
use PerryRylance\PhpDoom\Layout\RecordType;
use PerryRylance\PhpDoom\Memory\Memory;

/**
 * Turns whole structs into PHP values and back, driven by the layouts clang gave us.
 *
 * This is for the paths that aren't hot: tests, debugging, building the initial memory image from C initialisers,
 * and anything that wants a struct as a value. Translated code that reads one field doesn't come through here: it
 * uses the offset and the inline forms in Memory\Access.
 *
 * A struct is an array of its fields by name. An array is a list (a multi-dimensional one a list of lists), an
 * integer is an int (signed or unsigned as its type is, so it is never wrapped), a pointer is the address as an
 * unsigned int, and a union is an array with every member, all of them over the same bytes. Decoding gives every
 * field. Encoding takes any of them, and leaves the rest alone, so that a struct can be filled in a piece at a time.
 */
final class StructCodec
{
    /** @var array<string, array{string, list<array{list<string|int>, int, int, bool, list<int>}>}> id => unpack format and the runs it reads */
    private array $plans = [];

    public function __construct(private Layouts $layouts)
    {
        // NB: unpack's s, l and q are in the machine's byte order. The target is little-endian
        if (pack('l', 1) !== "\x01\x00\x00\x00")
            throw new InvalidArgumentException('The struct codec needs a little-endian host');
    }

    /**
     * @param string $record a name or an id
     * @return array<int|string, mixed>
     */
    public function decodeBytes(string $record, string $bytes, int $offset = 0): array
    {
        $layout = $this->layouts->resolve($record);
        $size = $layout->size;

        if ($offset < 0 || strlen($bytes) < $offset + $size)
            throw new InvalidArgumentException("$layout->type is $size bytes, but only " . max(0, strlen($bytes) - $offset) . ' are there');

        $result = $this->decode(new RecordType($layout->id), $layout->id, $bytes, $offset, $layout->type);

        if (!is_array($result))
            throw new InvalidArgumentException("$layout->type didn't decode to an array");

        return $result;
    }

    /**
     * Decodes something that isn't a struct: an integer, a pointer, or an array of either of them or of structs. This is
     * what a global of such a type holds.
     */
    public function decodeType(FieldType $type, string $bytes, int $offset = 0): mixed
    {
        $size = $this->layouts->sizeOfType($type);

        if ($offset < 0 || strlen($bytes) < $offset + $size)
            throw new InvalidArgumentException("The type is $size bytes, but only " . max(0, strlen($bytes) - $offset) . ' are there');

        return $this->decode($type, json_encode($type->toArray(), JSON_THROW_ON_ERROR), $bytes, $offset, 'the type');
    }

    private function decode(FieldType $root, string $cacheKey, string $bytes, int $offset, string $what): mixed
    {
        [$format, $runs] = $this->plan($cacheKey, $root);

        $values = unpack($format, $bytes, $offset);

        if ($values === false)
            throw new InvalidArgumentException("Couldn't unpack $what");

        /** @var array<int|string, mixed> $result */
        $result = [];

        foreach ($runs as $i => [$path, , , , $dims])
        {
            if ($dims === [])
                $value = $values["r{$i}_"];
            else
            {
                $flat = [];

                for ($k = 1, $count = (int) array_product($dims); $k <= $count; $k++)
                    $flat []= $values["r{$i}_$k"];

                $value = $this->shape($flat, $dims);
            }

            // NB: A root that is a lone integer or array of them has no path, and is the value itself
            if ($path === [])
                return $value;

            $this->assign($result, $path, $value);
        }

        return $result;
    }

    /**
     * @param string $record a name or an id
     * @param array<mixed> $value the fields to set
     * @param string|null $into existing bytes to fill in, or null to start from zeros
     */
    public function encodeBytes(string $record, array $value, ?string $into = null): string
    {
        $layout = $this->layouts->resolve($record);
        $bytes = $into ?? str_repeat("\0", $layout->size);

        if (strlen($bytes) < $layout->size)
            throw new InvalidArgumentException("$layout->type is {$layout->size} bytes, but the buffer is " . strlen($bytes));

        $this->put(new RecordType($layout->id), 0, $value, $layout->type, function (int $offset, int $width, int $number) use (&$bytes): void {
            $bytes = substr_replace($bytes, pack($width === 1 ? 'C' : ($width === 2 ? 'v' : ($width === 4 ? 'V' : 'P')), $number), $offset, $width);
        });

        return $bytes;
    }

    /**
     * @param string $record a name or an id
     * @return array<int|string, mixed>
     */
    public function read(Memory $memory, string $record, int $address): array
    {
        $layout = $this->layouts->resolve($record);

        return $this->decodeBytes($layout->id, $memory->readBytes($address, $layout->size));
    }

    /**
     * @param string $record a name or an id
     * @param array<mixed> $value the fields to set
     */
    public function write(Memory $memory, string $record, int $address, array $value): void
    {
        $layout = $this->layouts->resolve($record);

        $this->put(new RecordType($layout->id), $address, $value, $layout->type, function (int $at, int $width, int $number) use ($memory): void {
            match ($width)
            {
                1 => $memory->write8($at, $number),
                2 => $memory->write16($at, $number),
                4 => $memory->write32($at, $number),
                default => $this->writeWide($memory, $at, $number)
            };
        });
    }

    private function writeWide(Memory $memory, int $address, int $number): void
    {
        $memory->write32($address, $number);
        $memory->write32($address + 4, $number >> 32);
    }

    /**
     * Walks a value alongside its type, handing every integer to $put with where it goes.
     *
     * @param callable(int, int, int): void $put offset, width, value
     */
    private function put(FieldType $type, int $offset, mixed $value, string $where, callable $put): void
    {
        if ($type instanceof IntegerType || $type instanceof PointerType)
        {
            $width = $type instanceof IntegerType ? $type->width : PointerType::SIZE;
            $signed = $type instanceof IntegerType && $type->signed;

            if (!is_int($value))
                throw new InvalidArgumentException("$where must be an int, not " . get_debug_type($value));

            // NB: Anything either signedness could hold, which is what C accepts of a constant. Every PHP int fits 8 bytes
            if ($width < 8)
            {
                $bits = $width * 8;
                $low = $type instanceof PointerType ? 0 : -(1 << ($bits - 1));
                $high = (1 << $bits) - 1;

                if ($value < $low || $value > $high)
                    throw new InvalidArgumentException("$where = $value doesn't fit in " . ($type instanceof PointerType ? 'an address' : (($signed ? 'a signed' : 'an unsigned') . " $width-byte field")));
            }

            $put($offset, $width, $value);

            return;
        }

        if (!is_array($value))
            throw new InvalidArgumentException("$where must be an array, not " . get_debug_type($value));

        if ($type instanceof ArrayType)
        {
            $each = $this->layouts->sizeOfType($type->element);

            foreach ($value as $index => $element)
            {
                if (!is_int($index) || $index < 0 || $index >= $type->count)
                    throw new InvalidArgumentException("$where has no element " . (string) $index . " (it holds {$type->count})");

                $this->put($type->element, $offset + $index * $each, $element, "{$where}[$index]", $put);
            }

            return;
        }

        if (!$type instanceof RecordType)
            throw new InvalidArgumentException("$where has a type that can't be encoded");

        $layout = $this->layouts->get($type->id);
        $fields = [];

        foreach ($layout->fields as $field)
            $fields[$field->name] = $field;

        foreach ($value as $name => $fieldValue)
        {
            $field = $fields[$name] ?? throw new InvalidArgumentException("$where has no field " . (string) $name);

            $this->put($field->type, $offset + $field->offset, $fieldValue, "$where.$name", $put);
        }
    }

    /**
     * Where each run of integers is, and the unpack format that reads them all.
     *
     * A run is the integers of one field: [path to it, offset, width, signed, dimensions]. Arrays of integers are
     * one run, since they're contiguous. Structs and arrays of structs are taken apart into the runs of their fields.
     *
     * @return array{string, list<array{list<string|int>, int, int, bool, list<int>}>}
     */
    private function plan(string $cacheKey, FieldType $root): array
    {
        if (isset($this->plans[$cacheKey]))
            return $this->plans[$cacheKey];

        $runs = [];

        $this->collect($root, 0, [], $runs);

        $format = [];
        $position = 0;

        foreach ($runs as $i => [, $offset, $width, $signed, $dims])
        {
            if ($offset > $position)
                $format []= 'x' . ($offset - $position);
            elseif ($offset < $position)
                $format []= 'X' . ($position - $offset);

            $count = $dims === [] ? 1 : (int) array_product($dims);

            $code = match ($width)
            {
                1 => $signed ? 'c' : 'C',
                2 => $signed ? 's' : 'v',
                4 => $signed ? 'l' : 'V',
                default => 'q'
            };

            $format []= "$code$count" . "r{$i}_";

            $position = $offset + $width * $count;
        }

        return $this->plans[$cacheKey] = [implode('/', $format), $runs];
    }

    /**
     * @param list<string|int> $path
     * @param list<array{list<string|int>, int, int, bool, list<int>}> $runs
     */
    private function collect(FieldType $type, int $offset, array $path, array &$runs): void
    {
        if ($type instanceof IntegerType)
        {
            $runs []= [$path, $offset, $type->width, $type->signed, []];

            return;
        }

        if ($type instanceof PointerType)
        {
            $runs []= [$path, $offset, PointerType::SIZE, false, []];

            return;
        }

        if ($type instanceof ArrayType)
        {
            $dims = [];
            $element = $type;

            while ($element instanceof ArrayType)
            {
                $dims []= $element->count;
                $element = $element->element;
            }

            if ($element instanceof IntegerType || $element instanceof PointerType)
            {
                $runs []= [$path, $offset, $element instanceof IntegerType ? $element->width : PointerType::SIZE, $element instanceof IntegerType && $element->signed, $dims];

                return;
            }

            $each = $this->layouts->sizeOfType($type->element);

            for ($i = 0; $i < $type->count; $i++)
                $this->collect($type->element, $offset + $i * $each, [...$path, $i], $runs);

            return;
        }

        if (!$type instanceof RecordType)
            throw new InvalidArgumentException('Unknown type ' . $type::class);

        foreach ($this->layouts->get($type->id)->fields as $field)
            $this->collect($field->type, $offset + $field->offset, [...$path, $field->name], $runs);
    }

    /**
     * @param array<string|int, mixed> $target
     * @param list<string|int> $path
     */
    private function assign(array &$target, array $path, mixed $value): void
    {
        $key = array_shift($path);

        if ($key === null)
            return;

        if ($path === [])
        {
            $target[$key] = $value;

            return;
        }

        $inner = $target[$key] ?? [];

        if (!is_array($inner))
            throw new InvalidArgumentException("Can't put a value inside $key, which is not an array");

        $this->assign($inner, $path, $value);

        $target[$key] = $inner;
    }

    /**
     * Folds a flat list into lists of lists, outermost dimension first.
     *
     * @param list<mixed> $flat
     * @param list<int> $dims
     * @return list<mixed>
     */
    private function shape(array $flat, array $dims): array
    {
        if (count($dims) === 1)
            return $flat;

        $first = (int) array_shift($dims);
        $size = intdiv(count($flat), max(1, $first));

        $result = [];

        for ($i = 0; $i < $first; $i++)
            $result []= $this->shape(array_slice($flat, $i * $size, $size), $dims);

        return $result;
    }
}
