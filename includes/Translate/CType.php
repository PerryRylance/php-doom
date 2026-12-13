<?php

namespace PerryRylance\PhpDoom\Translate;

use PerryRylance\PhpDoom\Exceptions\TransformException;

/**
 * A C type as the translator needs it: what a value of it is in PHP, and so how arithmetic on it must wrap.
 *
 *  - an integer is held in a PHP int in its own range (signed types sign-extended, unsigned ones non-negative),
 *    so comparisons and bitwise operations are PHP's own, and wrapping is done after arithmetic that can leave the range
 *  - a double is a PHP float
 *  - a pointer is an int, an address in emulated memory (see docs/CONVENTIONS.md)
 *
 * Clang has already applied C's promotions and usual arithmetic conversions: every operand's type in the AST is the
 * type the operation is done in, with the conversions as explicit nodes. So this only has to say what a type *is*.
 */
final readonly class CType
{
    private function __construct(
        public TypeKind $kind,
        public int $bits = 0,
        public bool $signed = false,
        public ?CType $element = null,
        public ?int $count = null,
        public string $text = ''
    ) {}

    public static function int(int $bits, bool $signed): self
    {
        if (!in_array($bits, [8, 16, 32, 64], true))
            throw new TransformException("There is no $bits-bit integer");

        if ($bits === 64 && !$signed)
            throw new TransformException('An unsigned 64-bit integer cannot be held in a PHP int');

        return new self(TypeKind::Int, $bits, $signed, text: ($signed ? '' : 'unsigned ') . "int$bits");
    }

    public static function double(): self
    {
        return new self(TypeKind::Float, 64, true, text: 'double');
    }

    public static function pointer(?CType $to = null): self
    {
        return new self(TypeKind::Pointer, 32, false, $to, text: 'pointer');
    }

    public static function void(): self
    {
        return new self(TypeKind::Void, text: 'void');
    }

    public static function record(string $text): self
    {
        return new self(TypeKind::Record, text: $text);
    }

    public static function array(CType $element, ?int $count): self
    {
        return new self(TypeKind::Array, 0, false, $element, $count, "array of $element->text");
    }

    public static function function(string $text): self
    {
        return new self(TypeKind::Function, text: $text);
    }

    /**
     * @param array<string, mixed> $node a clang type object: {"qualType": ..., "desugaredQualType": ...}
     */
    public static function fromNode(array $node, TypeContext $context): self
    {
        $spelled = $node['desugaredQualType'] ?? $node['qualType'] ?? null;

        // NB: A typedef of an anonymous enum or struct desugars to a description, not a name, so the typedef's own name is used
        if (is_string($spelled) && preg_match('/\((unnamed|anonymous)\b/', $spelled) === 1 && is_string($node['qualType'] ?? null))
            $spelled = $node['qualType'];

        if (!is_string($spelled))
            throw new TransformException('A type has no qualType: ' . json_encode($node));

        return self::parse($spelled, $context);
    }

    public static function parse(string $spelled, TypeContext $context, int $depth = 0): self
    {
        if ($depth > 32)
            throw new TransformException("Typedefs of $spelled go round in a circle");

        $type = trim(preg_replace('/\b(const|volatile|restrict)\b/', '', $spelled) ?? $spelled);
        $type = preg_replace('/\s+/', ' ', $type) ?? $type;

        // NB: "int (*)(int)" and "void (*[3])()" are pointers, "int (int)" is a function
        // NB: "void (*[3])(int)" is an array of three function pointers, "int (*)(int)" one, and "int (*)[3]" is a pointer to an array
        if (preg_match('/^(.*?)\s*\(\*\[(\d*)\]\)\s*\(.*\)$/', $type, $m) === 1)
            return self::array(self::pointer(self::function($m[1] . ' ()')), $m[2] === '' ? null : (int) $m[2]);

        if (preg_match('/^(.*?)\s*\(\*\)\s*\(.*\)$/', $type, $m) === 1)
            return self::pointer(self::function($m[1] . ' ()'));

        if (str_contains($type, '(*'))
            return self::pointer();

        if (preg_match('/^(enum|struct|union)\b/', $type) === 0 && preg_match('/^(.*?)\s*\(.*\)$/', $type) === 1 && !str_ends_with($type, ']') && !str_ends_with($type, '*'))
            return self::function($type);

        // NB: `int[3][4]` is three arrays of four ints: the first dimension is the outer one
        if (preg_match('/^([^\[\]]*?)\s*\[(\d*)\]((?:\[\d*\])*)$/', $type, $m) === 1)
            return self::array(self::parse($m[1] . $m[3], $context, $depth + 1), $m[2] === '' ? null : (int) $m[2]);

        if (str_ends_with($type, '*'))
            return self::pointer(self::parse(rtrim(substr($type, 0, -1)), $context, $depth + 1));

        $int = match ($type)
        {
            'char', 'signed char' => [8, true],
            'unsigned char' => [8, false],
            'short', 'short int', 'signed short', 'signed short int' => [16, true],
            'unsigned short', 'unsigned short int' => [16, false],
            'int', 'signed', 'signed int' => [32, true],
            'unsigned', 'unsigned int' => [32, false],
            'long', 'long int', 'signed long', 'signed long int' => [32, true],
            'unsigned long', 'unsigned long int' => [32, false],
            'long long', 'long long int', 'signed long long' => [64, true],
            'unsigned long long', 'unsigned long long int' => [64, false],
            '_Bool' => [8, false],
            default => null
        };

        if ($int !== null)
            return self::int($int[0], $int[1]);

        if ($type === 'double')
            return self::double();

        if ($type === 'void')
            return self::void();

        // NB: A stdio stream is only ever passed around by pointer, so what is in it is nobody's business here
        if ($type === 'FILE')
            return self::record('struct _IO_FILE');

        if ($type === 'float' || $type === 'long double')
            throw new TransformException("$type is not supported: only double is (it is the only one Doom uses)");

        if (preg_match('/^enum (\S+)$/', $type, $m) === 1)
            return self::int(32, $context->enumIsSigned($m[1]));

        if (preg_match('/^(struct|union)\b/', $type) === 1)
            return self::record($type);

        $target = $context->typedef($type);

        if ($target !== null)
        {
            if ($target !== $type)
                return self::parse($target, $context, $depth + 1);

            return $context->isRecord($type) ? self::record($type) : self::int(32, $context->enumIsSigned($type));
        }

        throw new TransformException("Don't know what the type '$spelled' is");
    }

    public function isInteger(): bool
    {
        return $this->kind === TypeKind::Int;
    }

    public function isFloat(): bool
    {
        return $this->kind === TypeKind::Float;
    }

    public function isPointer(): bool
    {
        return $this->kind === TypeKind::Pointer;
    }

    /**
     * Held in a PHP int: an integer or a pointer.
     */
    public function isIntLike(): bool
    {
        return $this->kind === TypeKind::Int || $this->kind === TypeKind::Pointer;
    }

    public function min(): int
    {
        return match (true)
        {
            $this->kind === TypeKind::Pointer => 0,
            !$this->isInteger() => throw new TransformException("$this->text has no integer range"),
            !$this->signed => 0,
            $this->bits === 64 => PHP_INT_MIN,
            default => -(1 << ($this->bits - 1))
        };
    }

    public function max(): int
    {
        return match (true)
        {
            $this->kind === TypeKind::Pointer => 0xFFFFFFFF,
            !$this->isInteger() => throw new TransformException("$this->text has no integer range"),
            $this->bits === 64 => PHP_INT_MAX,
            $this->signed => (1 << ($this->bits - 1)) - 1,
            default => (1 << $this->bits) - 1
        };
    }

    public function sameAs(CType $other): bool
    {
        return $this->kind === $other->kind && $this->bits === $other->bits && $this->signed === $other->signed;
    }
}
