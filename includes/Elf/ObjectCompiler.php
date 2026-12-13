<?php

namespace PerryRylance\PhpDoom\Elf;

use PerryRylance\PhpDoom\Exceptions\TransformException;

/**
 * Compiles a C file to an i386 object, so that the compiler's own idea of the initial data can be read back.
 *
 * `-fdata-sections` gives every variable a section of its own, so each one's bytes and relocations are separate.
 * `-fno-common` makes a tentative definition (`int x;`) a real symbol, and `-fno-jump-tables` keeps switch tables out of
 * the read-only data, where they would be addresses of code that has no meaning here.
 */
final class ObjectCompiler
{
    /**
     * @param list<string> $clangArguments the target and defines (see scripts/clang-flags.sh)
     */
    public function __construct(private array $clangArguments, private string $clang = 'clang') {}

    public function compile(string $source, string $object): void
    {
        $command = [
            $this->clang, ...$this->clangArguments,
            '-w', '-O0', '-g0', '-fno-common', '-fno-pic', '-fno-pie', '-fdata-sections', '-fno-jump-tables',
            '-c', $source, '-o', $object
        ];

        $process = proc_open($command, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);

        if (!is_resource($process))
            throw new TransformException("Couldn't run {$this->clang}");

        stream_get_contents($pipes[1]);
        $err = (string) stream_get_contents($pipes[2]);

        fclose($pipes[1]);
        fclose($pipes[2]);

        if (proc_close($process) !== 0)
            throw new TransformException("Clang couldn't compile $source:\n" . trim($err));
    }
}
