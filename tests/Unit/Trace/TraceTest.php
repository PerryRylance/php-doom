<?php

namespace Tests\Unit\Trace;

use PerryRylance\PhpDoom\Exceptions\TransformException;
use PerryRylance\PhpDoom\Trace\Trace;
use PerryRylance\PhpDoom\Trace\TraceComparer;
use Tests\TestCase;

class TraceTest extends TestCase
{
    private function trace(string ...$lines): Trace
    {
        return Trace::parse(implode("\n", $lines) . "\n");
    }

    /**
     * @return list<string>
     */
    private function good(): array
    {
        return [
            'R 0 8 P_SpawnMobj',
            'R 0 6d P_SpawnMapThing',
            'T 0 00000000000000a1',
            'F 1 00000000000000f1',
            'R 1 4b A_Chase',
            'r 1 10 M_Whatever',
            'T 1 00000000000000a2',
            'T 2 00000000000000a3',
            'F 2 00000000000000f2',
            'E 3',
        ];
    }

    public function testItParsesEveryKindOfLine(): void
    {
        $trace = $this->trace(...$this->good());

        $this->assertSame([0 => 0xa1, 1 => 0xa2, 2 => 0xa3], $trace->states);
        $this->assertSame([[0, 8, 'P_SpawnMobj'], [0, 0x6d, 'P_SpawnMapThing'], [1, 0x4b, 'A_Chase']], $trace->randoms);
        $this->assertSame([[1, 0x10, 'M_Whatever']], $trace->menuRandoms);
        $this->assertSame([[1, 0xf1], [2, 0xf2]], $trace->frames);
        $this->assertSame(3, $trace->end);
    }

    public function testAHashOfSixtyFourBitsIsKeptWithoutLosingItsTopBit(): void
    {
        $trace = $this->trace('T 0 ffffffffffffffff', 'T 1 8000000000000000');

        $this->assertSame(-1, $trace->states[0]);
        $this->assertSame(PHP_INT_MIN, $trace->states[1]);
    }

    public function testDetailLinesAreKeptByTheirTic(): void
    {
        $trace = $this->trace('T a 01', 'D a mobj 3 x -5', 'D a player 0 health 100', 'D a sector 2 floorheight 8');

        $this->assertSame(['mobj 3 x' => -5, 'player 0 health' => 100, 'sector 2 floorheight' => 8], $trace->details[10]);
    }

    public function testAMalformedLineIsAnErrorThatSaysWhich(): void
    {
        $this->expectException(TransformException::class);
        $this->expectExceptionMessageMatches('/line 2/');

        $this->trace('T 0 01', 'T nonsense');
    }

    public function testAnUnknownKindIsAnError(): void
    {
        $this->expectException(TransformException::class);

        $this->trace('X 0 01');
    }

    public function testTheSameTraceMatches(): void
    {
        $c = (new TraceComparer())->compare($this->trace(...$this->good()), $this->trace(...$this->good()));

        $this->assertTrue($c->matches());
        $this->assertNull($c->first());
        $this->assertStringContainsString('match', $c->report());
    }

    public function testADifferentStateHashIsFoundAtItsTic(): void
    {
        $bad = $this->good();
        $bad[7] = 'T 2 00000000000000ff';

        $c = (new TraceComparer())->compare($this->trace(...$this->good()), $this->trace(...$bad));

        $this->assertFalse($c->matches());
        $this->assertSame('state', $c->first()?->kind);
        $this->assertSame(2, $c->first()->tic);
        $this->assertStringContainsString('tic 2', $c->report());
    }

    public function testADifferentRandomValueNamesTheCallAndItsCaller(): void
    {
        $bad = $this->good();
        $bad[4] = 'R 1 4c A_Chase';

        $c = (new TraceComparer())->compare($this->trace(...$this->good()), $this->trace(...$bad));

        $first = $c->first();

        $this->assertSame('random', $first?->kind);
        $this->assertSame(1, $first->tic);
        $this->assertStringContainsString('A_Chase', $c->report());
        $this->assertStringContainsString('call 2', $c->report(), 'the third call, counting from 0');
    }

    public function testTheSameValueFromADifferentCallerIsStillADifference(): void
    {
        $bad = $this->good();
        $bad[4] = 'R 1 4b P_Something';

        $c = (new TraceComparer())->compare($this->trace(...$this->good()), $this->trace(...$bad));

        $this->assertSame('random', $c->first()?->kind);
        $this->assertStringContainsString('P_Something', $c->report());
        $this->assertStringContainsString('A_Chase', $c->report());
    }

    public function testAnExtraRandomCallIsAnExtraCall(): void
    {
        $extra = $this->good();
        array_splice($extra, 5, 0, ['R 1 99 A_Extra']);

        $c = (new TraceComparer())->compare($this->trace(...$this->good()), $this->trace(...$extra));

        $this->assertSame('random', $c->first()?->kind);
        $this->assertStringContainsString('A_Extra', $c->report());
    }

    public function testTheEarliestTicWinsWhenSeveralStreamsDiffer(): void
    {
        $bad = $this->good();
        $bad[4] = 'R 1 4c A_Chase';    // random, tic 1
        $bad[8] = 'F 2 00000000000000ee'; // frame, tic 2
        $bad[7] = 'T 2 00000000000000ff'; // state, tic 2

        $c = (new TraceComparer())->compare($this->trace(...$this->good()), $this->trace(...$bad));

        $this->assertSame('random', $c->first()?->kind);
        $this->assertCount(3, $c->all());
    }

    public function testATraceThatEndsEarlyIsReported(): void
    {
        $short = array_slice($this->good(), 0, 7);

        $c = (new TraceComparer())->compare($this->trace(...$this->good()), $this->trace(...$short));

        $this->assertFalse($c->matches());
        $this->assertSame('length', $c->first()?->kind);
        $this->assertStringContainsString('actual stops', $c->report());
    }

    public function testADifferentFrameIsReportedButIsNotTheOnlyThingChecked(): void
    {
        $bad = $this->good();
        $bad[3] = 'F 1 00000000000000ee';

        $c = (new TraceComparer())->compare($this->trace(...$this->good()), $this->trace(...$bad));

        $this->assertSame('frame', $c->first()?->kind);
    }

    public function testDetailIsComparedFieldByFieldWhenBothHaveIt(): void
    {
        $expected = $this->trace('T 5 01', 'D 5 mobj 0 x 10', 'D 5 mobj 0 y 20', 'D 5 sector 1 lightlevel 160');
        $actual = $this->trace('T 5 02', 'D 5 mobj 0 x 10', 'D 5 mobj 0 y 21', 'D 5 sector 2 lightlevel 160');

        $c = (new TraceComparer())->compare($expected, $actual);
        $report = $c->report();

        $this->assertStringContainsString('mobj 0 y', $report);
        $this->assertStringContainsString('expected 20', $report);
        $this->assertStringContainsString('actual 21', $report);
        $this->assertStringContainsString('sector 1 lightlevel', $report);
        $this->assertStringContainsString('missing', $report);
        $this->assertStringNotContainsString('mobj 0 x', $report, 'what matches is not listed');
    }

    public function testDetailIsNotRequired(): void
    {
        $c = (new TraceComparer())->compare($this->trace('T 5 01'), $this->trace('T 5 02'));

        $this->assertStringContainsString('PHPDOOM_DETAIL_TIC', $c->report(), 'it says how to get detail for the tic that differs');
    }
}
