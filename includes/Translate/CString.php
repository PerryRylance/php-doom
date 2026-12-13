<?php

namespace PerryRylance\PhpDoom\Translate;

use PerryRylance\PhpDoom\Exceptions\TransformException;

/**
 * A C string or character literal as clang spells it in the AST (quoted, with C escapes) back to its bytes.
 */
final class CString
{
    private const SIMPLE = ['n' => "\n", 't' => "\t", 'r' => "\r", 'a' => "\x07", 'b' => "\x08", 'f' => "\f", 'v' => "\v", '\\' => '\\', "'" => "'", '"' => '"', '?' => '?', 'e' => "\x1b"];

    /**
     * @param string $literal e.g. "\"a\\n\"", with its quotes
     */
    public static function decode(string $literal): string
    {
        if (strlen($literal) < 2 || $literal[0] !== '"' || !str_ends_with($literal, '"'))
            throw new TransformException("Not a string literal: $literal");

        $body = substr($literal, 1, -1);
        $out = '';
        $n = strlen($body);

        for ($i = 0; $i < $n; $i++)
        {
            $c = $body[$i];

            if ($c !== '\\')
            {
                $out .= $c;

                continue;
            }

            if (++$i >= $n)
                throw new TransformException("A string literal ends in a backslash: $literal");

            $c = $body[$i];

            if (isset(self::SIMPLE[$c]))
                $out .= self::SIMPLE[$c];
            else if ($c === 'x')
            {
                $hex = '';

                while ($i + 1 < $n && ctype_xdigit($body[$i + 1]))
                    $hex .= $body[++$i];

                if ($hex === '')
                    throw new TransformException("\\x with no digits in $literal");

                $out .= chr((int) hexdec($hex) & 0xFF);
            }
            else if ($c >= '0' && $c <= '7')
            {
                $oct = $c;

                while (strlen($oct) < 3 && $i + 1 < $n && $body[$i + 1] >= '0' && $body[$i + 1] <= '7')
                    $oct .= $body[++$i];

                $out .= chr((int) octdec($oct) & 0xFF);
            }
            else
                throw new TransformException("Unknown escape \\$c in $literal");
        }

        return $out;
    }
}
