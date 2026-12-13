<?php

namespace Tests\Unit\Translate;

use PhpToken;
use Tests\TestCase;

/**
 * Translated code calls `fopen(...)` and means the C library's, which is `Doom\fopen` in runtime/libc.php: PHP resolves an
 * unqualified call in namespace Doom to that before PHP's own. The catch is inside the runtime itself, where `fopen($name, 'rb')`
 * would also be `Doom\fopen`, and a call meant for PHP's gets ours (and a TypeError at run time, in the middle of a game). So a
 * runtime file that calls a name that is both has to say which: `\fopen` for PHP's.
 */
class RuntimeShadowingTest extends TestCase
{
    public function testNoRuntimeCodeCallsOnePhpFunctionWhereItMeansTheOther(): void
    {
        $root = dirname(__DIR__, 3);
        $files = array_merge(glob("$root/runtime/*.php") ?: [], glob("$root/runtime/headless/*.php") ?: []);
        $defined = [];

        foreach ($files as $file)
        {
            $tokens = PhpToken::tokenize((string) file_get_contents($file));

            foreach ($tokens as $i => $token)
                if ($token->id === T_FUNCTION)
                    for ($j = $i + 1; $j < count($tokens); $j++)
                        if ($tokens[$j]->id === T_STRING)
                        {
                            // NB: Only top level ones: a method is `function name` inside a class, but those are never called unqualified
                            $defined[$tokens[$j]->text] = true;

                            break;
                        }
                        else if (!$tokens[$j]->isIgnorable() && $tokens[$j]->text !== '&')
                            break;
        }

        $shadowed = array_filter(array_keys($defined), fn(string $name) => function_exists($name));
        $found = [];

        foreach ($files as $file)
        {
            $tokens = array_values(array_filter(PhpToken::tokenize((string) file_get_contents($file)), fn(PhpToken $t) => !$t->isIgnorable()));

            foreach ($tokens as $i => $token)
            {
                if ($token->id !== T_STRING || !in_array($token->text, $shadowed, true) || ($tokens[$i + 1]->text ?? '') !== '(')
                    continue;

                $before = $tokens[$i - 1] ?? null;

                // NB: A definition, a method call, a static call, `new`, or already qualified
                if ($before !== null && (in_array($before->id, [T_FUNCTION, T_OBJECT_OPERATOR, T_DOUBLE_COLON, T_NEW, T_NS_SEPARATOR, T_NULLSAFE_OBJECT_OPERATOR], true) || $before->text === '&'))
                    continue;

                $found []= basename($file) . ":{$token->line} {$token->text}()";
            }
        }

        $this->assertSame([], $found, 'These call a name that is both PHP\'s and ours: write \\name( for PHP\'s');
    }
}
