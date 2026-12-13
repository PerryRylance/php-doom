<?php

namespace PerryRylance\PhpDoom\Translate;

/**
 * A C expression translated: PHP code for its value, its C type, and what is known about the value.
 *
 * `code` can be embedded anywhere (a compound expression is already bracketed). For an integer, `min` and `max` bound the
 * value, which is how the translator knows an addition cannot overflow and needs no wrapping. `unwrapped` is the same
 * value before its final wrap to the type, kept for the one consumer that can use it: `x & mask` only looks at the low bits,
 * which wrapping doesn't change.
 */
final readonly class Expr
{
    public int $min;
    public int $max;

    /**
     * @param bool $isBool the code is a PHP bool (from a comparison or logical operator): 1 or 0 in C, and used as a condition as it is
     */
    public function __construct(
        public string $code,
        public CType $type,
        public bool $isBool = false,
        ?int $min = null,
        ?int $max = null,
        public ?string $unwrapped = null
    ) {
        $this->min = $min ?? ($type->isIntLike() ? $type->min() : 0);
        $this->max = $max ?? ($type->isIntLike() ? $type->max() : 0);
    }

    public static function constant(int $value, CType $type): self
    {
        // NB: A negative number is bracketed, so `-` in front of it is not read as `--`
        return new self($value < 0 ? "($value)" : (string) $value, $type, false, $value, $value);
    }

    public function isConstant(): bool
    {
        return $this->type->isIntLike() && !$this->isBool && $this->min === $this->max;
    }

    /**
     * The value, as a PHP int, float or (for a pointer) int.
     */
    public function value(): string
    {
        return $this->isBool ? "(int) $this->code" : $this->code;
    }

    /**
     * For `if (...)`, `&&`, `!` and so on.
     */
    public function condition(): string
    {
        return $this->code;
    }
}
