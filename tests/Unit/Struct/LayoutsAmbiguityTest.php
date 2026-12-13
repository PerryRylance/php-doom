<?php

namespace Tests\Unit\Struct;

use InvalidArgumentException;
use PerryRylance\PhpDoom\Layout\Layout;
use PerryRylance\PhpDoom\Layout\Layouts;
use Tests\TestCase;

class LayoutsAmbiguityTest extends TestCase
{
    private function layouts(): Layouts
    {
        // NB: Doom's p_spec.c and wi_stuff.c each have their own private `typedef struct {...} anim_t`
        return new Layouts([
            new Layout('p_spec.c:68:RecordDecl:', 'anim_t', false, 24, 4, []),
            new Layout('wi_stuff.c:174:RecordDecl:', 'anim_t', false, 40, 4, []),
            new Layout('a.h:1:RecordDecl:s', 'struct s', false, 4, 4, [], ['s_t']),
        ]);
    }

    public function testAnAmbiguousNameIsRefusedAndNamesTheCandidates(): void
    {
        try
        {
            $this->layouts()->find('anim_t');

            $this->fail('Should have been refused');
        }
        catch (InvalidArgumentException $e)
        {
            $this->assertStringContainsString('p_spec.c:68', $e->getMessage());
            $this->assertStringContainsString('wi_stuff.c:174', $e->getMessage());
        }
    }

    public function testAnIdStillWorksAndSoDoUnambiguousNames(): void
    {
        $this->assertSame(40, $this->layouts()->sizeof('wi_stuff.c:174:RecordDecl:'));
        $this->assertSame(4, $this->layouts()->sizeof('s_t'));
    }
}
