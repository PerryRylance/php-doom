<?php

namespace PerryRylance\PhpDoom\Globals;

use PerryRylance\PhpDoom\Elf\ElfObject;
use PerryRylance\PhpDoom\Elf\Symbol;
use PerryRylance\PhpDoom\Index\Scope;
use PerryRylance\PhpDoom\Index\Variable;

/**
 * Pairs every variable that has storage (a global, a file-level static, a static local) with the symbol the compiler
 * gave it, which is also the cross-check of the index against the C: a symbol nothing accounts for is a variable the
 * index missed.
 *
 * How the compiler names them: a global by its own name, a file-level static by its own name but as a local symbol
 * of the object, and a static local as `function.name`, with a numeric suffix (`.3`) for a second one of the same name
 * in the function. The suffix is a counter, so the order of the numbers is the order of declaration.
 *
 * What it doesn't account for are two things that have no storage: a variable that is only declared `extern` and
 * never defined (Doom has twelve of those, none used), and a static the compiler left out because nothing used it
 * (`rcsid`). They are reported, not treated as errors.
 */
final class GlobalMatcher
{
    /**
     * @param list<Variable> $variables all of the index's variables (locals and parameters are ignored)
     * @param array<string, ElfObject> $objects source file => its object
     */
    public function match(array $variables, array $objects): GlobalMatch
    {
        /** @var array<string, Variable> $globals */
        $globals = [];

        /** @var array<string, Variable> $statics file::name => variable */
        $statics = [];

        /** @var array<string, list<Variable>> $staticLocals file|function.name => variables in declaration order */
        $staticLocals = [];

        $interesting = [];

        foreach ($variables as $variable)
        {
            switch ($variable->scope)
            {
                case Scope::Global:
                    $globals[$variable->name] = $variable;
                    break;

                case Scope::FileStatic:
                    $statics[$variable->key] = $variable;
                    break;

                case Scope::StaticLocal:
                    $staticLocals[$this->file($variable->key) . '|' . $variable->function . '.' . $variable->name] []= $variable;
                    break;

                default:
                    continue 2;
            }

            $interesting[$variable->key] = $variable;
        }

        foreach ($staticLocals as &$list)
            usort($list, fn(Variable $a, Variable $b) => $this->offset($a->key) <=> $this->offset($b->key));

        unset($list);

        /** @var array<string, GlobalData> $data */
        $data = [];
        $unmatched = [];

        /** @var array<string, list<array{int, string, ElfObject, Symbol}>> $pending static local group => [suffix, source, object, symbol] */
        $pending = [];

        foreach ($objects as $source => $object)
        {
            foreach ($object->dataSymbols() as $symbol)
            {
                // NB: Constants the compiler made to copy into a local array from (.L__const.f.name) belong to the function, not to a variable
                if (str_starts_with($symbol->name, '.L'))
                    continue;

                if ($symbol->isGlobal)
                {
                    $variable = $globals[$symbol->name] ?? null;

                    if ($variable === null || isset($data[$variable->key]))
                        $unmatched []= "$source: {$symbol->name}";
                    else
                        $data[$variable->key] = new GlobalData($variable, $source, $object, $symbol);

                    continue;
                }

                if (!str_contains($symbol->name, '.'))
                {
                    $variable = $statics["$source::{$symbol->name}"] ?? null;

                    if ($variable === null)
                        $unmatched []= "$source: {$symbol->name} (a static)";
                    else
                        $data[$variable->key] = new GlobalData($variable, $source, $object, $symbol);

                    continue;
                }

                $suffix = 0;
                $base = $symbol->name;

                if (preg_match('/^(.+)\.(\d+)$/', $symbol->name, $m) === 1 && str_contains($m[1], '.'))
                {
                    $base = $m[1];
                    $suffix = (int) $m[2];
                }

                $pending["$source|$base"] []= [$suffix, $source, $object, $symbol];
            }
        }

        foreach ($pending as $group => $symbols)
        {
            $variables = $staticLocals[$group] ?? [];

            if (count($variables) !== count($symbols))
            {
                foreach ($symbols as [, $source, , $symbol])
                    $unmatched []= "$source: {$symbol->name} (static local; the index has " . count($variables) . ' for it, the compiler ' . count($symbols) . ')';

                continue;
            }

            usort($symbols, fn(array $a, array $b) => $a[0] <=> $b[0]);

            foreach ($symbols as $i => [, $source, $object, $symbol])
                $data[$variables[$i]->key] = new GlobalData($variables[$i], $source, $object, $symbol);
        }

        $undefined = array_values(array_filter($interesting, fn(Variable $v) => !isset($data[$v->key])));

        // NB: A static local group that the compiler made nothing for is simply unused, which is in $undefined
        return new GlobalMatch($data, $unmatched, $undefined);
    }

    private function file(string $key): string
    {
        return explode(':', $key)[0];
    }

    private function offset(string $key): int
    {
        return (int) (explode(':', $key)[1] ?? 0);
    }
}
