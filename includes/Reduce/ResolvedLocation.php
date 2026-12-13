<?php

namespace PerryRylance\PhpDoom\Reduce;

/**
 * Where a node really is, with the file and line that clang left out resolved.
 *
 * For something that came from a macro expansion, file, offset and line are where the text is
 * spelled, and the expansion fields are where it was expanded.
 */
final readonly class ResolvedLocation
{
    public function __construct(
        public string $file,
        public int $offset,
        public int $line,
        public ?string $expansionFile = null,
        public ?int $expansionOffset = null
    ) {}

    /**
     * Clang's name for the buffer that holds tokens made by macro pasting (##) and stringizing. It isn't a file,
     * and offsets in it depend on everything pasted earlier in the translation unit.
     */
    public const SCRATCH = '<scratch space>';

    /**
     * Where the code actually is in the translation unit. For something a macro generated that's where the
     * macro was used, which is what says whether it's the project's or a system header's.
     */
    public function originFile(): string
    {
        return $this->expansionFile ?? $this->file;
    }

    public function originOffset(): int
    {
        return $this->expansionOffset ?? $this->offset;
    }

    public function key(): string
    {
        // NB: Offsets in the scratch buffer are different in every translation unit, so only say where it was used
        if ($this->file === self::SCRATCH && $this->expansionOffset !== null)
            return self::SCRATCH . '@' . $this->expansionFile . ':' . $this->expansionOffset;

        $key = $this->file . ':' . $this->offset;

        if ($this->expansionOffset !== null)
            $key .= '@' . $this->expansionFile . ':' . $this->expansionOffset;

        return $key;
    }
}
