<?php

namespace PerryRylance\PhpDoom\Translate;

use PerryRylance\PhpDoom\Globals\FunctionTable;

/**
 * Writes the PHP that function pointers need: the function table (`Doom\Funcs::$table`, an index to a closure of the function),
 * and one `ptrcall_<return>_<parameters>` helper for each signature that is called through a pointer.
 *
 * A helper exists so that the call, and its result, have types PHP and PHPStan can check: the table itself can only hold
 * closures. The table is filled at load, so the file has to be loaded after the translated functions it points at.
 */
final class FunctionTableWriter
{
    /**
     * @param array<string, string> $php the PHP name of each function by its name in the table, for those that exist
     * @param list<string> $static the PHP names of functions private to their file (a tracer reports these as `?`, as the reference does)
     * @param bool $guarded declare each helper only if it isn't already (for tests that load more than one set)
     * @param array<string, array{string, string}> $calls helper name => [return, parameters] as letters: v void, i integer or pointer, f double
     */
    public function source(FunctionTable $table, array $php, array $calls, array $static = [], string $header = '', bool $guarded = false): string
    {
        $entries = ["        0 => static function (): never { throw new \\RuntimeException('A call through a NULL function pointer'); },"];

        foreach ($table->names() as $i => $name)
        {
            $entries []= isset($php[$name])
                ? '        ' . ($i + 1) . ' => ' . $php[$name] . '(...),'
                : '        ' . ($i + 1) . ' => static function (): never { throw new \\RuntimeException(' . var_export("$name is not translated yet", true) . '); },';
        }

        $index = [];

        foreach ($table->names() as $i => $name)
            $index []= '    ' . var_export($name, true) . ' => ' . ($i + 1) . ',';

        $source = "<?php\n\n" . $header . "declare(strict_types=1);\n\nnamespace Doom;\n\nFuncs::\$table = [\n" . implode("\n", $entries) . "\n];\n\nFuncs::\$index = [\n" . implode("\n", $index) . "\n];\n\nFuncs::\$static = " . var_export(array_fill_keys($static, true), true) . ";\n";

        ksort($calls);

        foreach ($calls as $helper => [$return, $parameters])
        {
            $names = [];
            $declared = [];

            foreach (str_split($parameters) as $i => $letter)
            {
                $names []= '$a' . $i;
                $declared []= ($letter === 'f' ? 'float' : 'int') . ' $a' . $i;
            }

            $type = match ($return)
            {
                'v' => 'void',
                'f' => 'float',
                default => 'int'
            };

            $call = '(Funcs::$table[$f])(' . implode(', ', $names) . ')';

            $body = $return === 'v'
                ? "    $call;"
                : "    /** @var $type \$result */\n    \$result = $call;\n\n    return \$result;";

            $function = "function $helper(int \$f" . ($declared === [] ? '' : ', ' . implode(', ', $declared)) . "): $type\n{\n$body\n}";

            // NB: Tests load more than one set of functions into a process, which can use the same helper
            $source .= $guarded ? "\nif (!function_exists(__NAMESPACE__ . '\\\\$helper'))\n{\n$function\n}\n" : "\n$function\n";
        }

        return $source;
    }
}
