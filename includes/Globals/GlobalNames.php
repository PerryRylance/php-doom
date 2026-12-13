<?php

namespace PerryRylance\PhpDoom\Globals;

use PerryRylance\PhpDoom\Exceptions\TransformException;
use PerryRylance\PhpDoom\Index\Scope;
use PerryRylance\PhpDoom\Index\Variable;

/**
 * What each global is called in the generated PHP: a constant in capitals, and as a key the same in lower case
 * (`G::DC_X = 'dc_x'`, and for a tier 3 global in memory `A::DC_X` is its address).
 *
 * A global is its own name. A file-level static is prefixed with its file (`plr` is in both `am_map.c` and `hu_stuff.c`),
 * and a static local with its function; two static locals of one name in a function are numbered in declaration order.
 * C is case-sensitive and PHP constants too, but the lower-case keys are not, so two names the same in capitals are an
 * error rather than one silently replacing the other.
 */
final class GlobalNames
{
    /** @var array<string, string> variable key => constant name */
    private array $constants = [];

    /**
     * @param iterable<Variable> $variables
     */
    public function __construct(iterable $variables)
    {
        /** @var array<string, string> $owners constant => the variable key that has it */
        $owners = [];

        $staticLocals = [];

        foreach ($variables as $variable)
            if ($variable->scope === Scope::StaticLocal)
                $staticLocals[$variable->key] = $variable;

        // NB: The numbering of same-named static locals depends on declaration order, which is the offset in the key
        uasort($staticLocals, fn(Variable $a, Variable $b) => $this->offset($a->key) <=> $this->offset($b->key));

        $variables = is_array($variables) ? $variables : iterator_to_array($variables, false);

        $seen = [];

        foreach ($variables as $variable)
        {
            $base = match ($variable->scope)
            {
                Scope::Global => $variable->name,
                Scope::FileStatic => $this->stem($variable->key) . '_' . $variable->name,
                Scope::StaticLocal => null,
                default => null
            };

            if ($base === null)
                continue;

            $this->claim(strtoupper($base), $variable->key, $owners);
        }

        foreach ($staticLocals as $key => $variable)
        {
            $base = strtoupper($variable->function . '_' . $variable->name);
            $seen[$base] = ($seen[$base] ?? 0) + 1;

            $this->claim($seen[$base] === 1 ? $base : $base . '_' . $seen[$base], $key, $owners);
        }
    }

    /**
     * @param array<string, string> $owners
     */
    private function claim(string $constant, string $key, array &$owners): void
    {
        if (isset($owners[$constant]))
            throw new TransformException("$key and {$owners[$constant]} would both be called $constant");

        $owners[$constant] = $key;
        $this->constants[$key] = $constant;
    }

    public function constantOf(string $key): string
    {
        return $this->constants[$key] ?? throw new TransformException("$key has no global name (it is a local or a parameter)");
    }

    public function keyOf(string $key): string
    {
        return strtolower($this->constantOf($key));
    }

    private function stem(string $key): string
    {
        return pathinfo(explode('::', $key)[0], PATHINFO_FILENAME);
    }

    private function offset(string $key): int
    {
        return (int) (explode(':', $key)[1] ?? 0);
    }
}
