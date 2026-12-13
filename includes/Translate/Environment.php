<?php

namespace PerryRylance\PhpDoom\Translate;

/**
 * What the translator has to ask the rest of the program about: what a name outside the function is, and where it lives.
 */
interface Environment
{
    public function types(): TypeContext;

    /**
     * The sizes and alignments of types, and where the fields of structs are.
     */
    public function sizes(): Sizes;

    /**
     * A variable that is not a local of the function being translated: a global, a file-level static or a static local.
     *
     * @param array<string, mixed> $declaration the `referencedDecl` of a DeclRefExpr
     */
    public function variable(array $declaration): Binding;

    /**
     * Whether a local variable or parameter is held in emulated memory (its address is taken), which is not yet translated.
     */
    public function localInMemory(string $id): bool;

    public function enumerator(string $name): ?int;

    /**
     * The PHP name of a function, as it is called.
     *
     * @param array<string, mixed> $declaration the `referencedDecl` of a DeclRefExpr
     */
    public function functionName(array $declaration): string;

    /**
     * A function's index in the function table, which is what a pointer to it is (and 0 is NULL).
     *
     * @param array<string, mixed> $declaration the `referencedDecl` of a DeclRefExpr
     */
    public function functionIndex(array $declaration): int;

    /**
     * The address of a string literal's bytes (NUL-terminated) in emulated memory.
     */
    public function string(string $bytes): int;
}
