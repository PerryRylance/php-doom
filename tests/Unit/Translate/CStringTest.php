<?php

namespace Tests\Unit\Translate;

use PerryRylance\PhpDoom\Exceptions\TransformException;
use PerryRylance\PhpDoom\Translate\CString;
use Tests\TestCase;

class CStringTest extends TestCase
{
    /**
     * @return array<string, array{string, string}>
     */
    public static function literals(): array
    {
        return [
            'plain' => ['"hello"', 'hello'],
            'empty' => ['""', ''],
            'newline and tab' => ['"a\\nb\\tc"', "a\nb\tc"],
            'quote and backslash' => ['"say \\"hi\\" \\\\"', 'say "hi" \\'],
            'hex' => ['"\\x41\\x7f"', "A\x7f"],
            'octal' => ['"\\101\\0"', "A\0"],
            'octal stops after three digits' => ['"\\1013"', 'A3'],
            'hex takes every digit' => ['"\\x41"', 'A'],
            'a percent is not special' => ['"%s: %d\\n"', "%s: %d\n"],
            'high bytes' => ['"\\377\\200"', "\xff\x80"],
            'dollar' => ['"$Id: m_bbox.c,v 1.1 $"', '$Id: m_bbox.c,v 1.1 $']
        ];
    }

    /**
     * @dataProvider literals
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('literals')]
    public function testItDecodes(string $literal, string $bytes): void
    {
        $this->assertSame($bytes, CString::decode($literal));
    }

    /**
     * @return array<string, array{string}>
     */
    public static function bad(): array
    {
        return ['no quotes' => ['hello'], 'one quote' => ['"hello'], 'a trailing backslash' => ['"abc\\"'], 'an unknown escape' => ['"\\q"'], 'hex with no digits' => ['"\\xg"']];
    }

    /**
     * @dataProvider bad
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('bad')]
    public function testItRefusesWhatItDoesNotUnderstand(string $literal): void
    {
        $this->expectException(TransformException::class);

        CString::decode($literal);
    }
}
