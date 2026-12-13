<?php

namespace PerryRylance\PhpDoom\Layout;

use PerryRylance\PhpDoom\Exceptions\TransformException;
use PerryRylance\PhpDoom\Reduce\Json;
use stdClass;

/**
 * Has clang evaluate constants for us. A C file defines enum constants called phpdoom_something, clang is asked
 * for its JSON AST, and the values it worked out come back. Anything that doesn't compile is an error.
 */
final class ConstantEvaluator
{
    /**
     * @param list<string> $clangArguments the target and defines, as for the ASTs (see scripts/clang-flags.sh)
     */
    public function __construct(private array $clangArguments, private string $clang = 'clang') {}

    /**
     * Compiles a C file and returns every enum constant in it whose name starts with phpdoom_.
     *
     * @return array<string, int>
     */
    public function evaluate(string $probe): array
    {
        $command = [$this->clang, ...$this->clangArguments, '-Xclang', '-ast-dump=json', '-fsyntax-only', $probe];

        $process = proc_open($command, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);

        if (!is_resource($process))
            throw new TransformException("Couldn't run {$this->clang}");

        // NB: stderr is only read once stdout is closed, which is fine as clang's diagnostics are small
        $out = stream_get_contents($pipes[1]);
        $err = stream_get_contents($pipes[2]);

        fclose($pipes[1]);
        fclose($pipes[2]);

        $status = proc_close($process);

        if ($status !== 0 || $out === false || $out === '')
            throw new TransformException("Clang couldn't compile $probe:\n" . trim((string) $err));

        $ast = json_decode($out, false, 1024, JSON_THROW_ON_ERROR);

        if (!$ast instanceof stdClass)
            throw new TransformException("Clang's AST for $probe is not an object");

        unset($out);

        $constants = [];

        foreach (Json::children($ast) as $node)
        {
            if (Json::optString($node, 'kind') !== 'EnumDecl')
                continue;

            foreach (Json::children($node) as $constant)
            {
                $name = Json::optString($constant, 'name');

                if ($name !== null && str_starts_with($name, 'phpdoom_'))
                    $constants[$name] = $this->value($constant, $name);
            }
        }

        return $constants;
    }

    /**
     * Clang records what it evaluated on a ConstantExpr somewhere under the enumerator.
     */
    private function value(stdClass $node, string $name): int
    {
        foreach (Json::children($node) as $child)
        {
            if (Json::optString($child, 'kind') === 'ConstantExpr')
            {
                $value = Json::string($child, 'value');

                if (preg_match('/^-?\d+$/', $value) !== 1)
                    throw new TransformException("$name is '$value', not a number");

                return (int) $value;
            }

            try
            {
                return $this->value($child, $name);
            }
            catch (TransformException)
            {
                // NB: Not under this child. Try the next
            }
        }

        throw new TransformException("Clang didn't evaluate $name");
    }
}
