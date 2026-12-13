<?php

namespace Tests\Unit\Layout;

use PerryRylance\PhpDoom\Exceptions\TransformException;
use PerryRylance\PhpDoom\Layout\ProbeGenerator;
use stdClass;
use Tests\TestCase;

class ProbeGeneratorTest extends TestCase
{
    private function record(string $id, ?string $name, bool $complete = true, bool $bitfield = false): stdClass
    {
        $field = (object) ['id' => "$id.f", 'kind' => 'FieldDecl', 'name' => 'f', 'type' => (object) ['qualType' => 'int']];

        if ($bitfield)
            $field->isBitfield = true;

        $record = (object) ['id' => $id, 'kind' => 'RecordDecl', 'tagUsed' => 'struct'];

        if ($name !== null)
            $record->name = $name;

        if ($complete)
        {
            $record->completeDefinition = true;
            $record->inner = [$field];
        }

        return $record;
    }

    public function testABitfieldIsAnErrorBecauseOffsetofCannotMeasureIt(): void
    {
        $this->expectException(TransformException::class);
        $this->expectExceptionMessageMatches('/bit-?field/i');

        (new ProbeGenerator())->generate([$this->record('a.h:1:RecordDecl:s', 's', bitfield: true)]);
    }

    public function testAnAnonymousStructNothingNamesIsAnError(): void
    {
        $this->expectException(TransformException::class);
        $this->expectExceptionMessageMatches('/name/');

        (new ProbeGenerator())->generate([$this->record('a.h:1:RecordDecl:', null)]);
    }

    public function testRecordsAreGroupedByTheFileThatDefinesThem(): void
    {
        $probes = (new ProbeGenerator())->generate([
            $this->record('dir/a.h:1:RecordDecl:one', 'one'),
            $this->record('dir/b.h:1:RecordDecl:two', 'two'),
            $this->record('dir/c.c:1:RecordDecl:three', 'three')
        ]);

        $this->assertCount(2, $probes, 'one for all the headers, one for the C file');

        $sources = array_map(fn($probe) => $probe->source, $probes);
        $headers = array_values(array_filter($sources, fn(string $s) => str_contains($s, 'a.h')));

        $this->assertCount(1, $headers);

        $headers = $headers[0];

        $this->assertStringContainsString('b.h', $headers);
        $this->assertStringNotContainsString('c.c', $headers);
        $this->assertStringContainsString('struct one', $headers);
        $this->assertStringContainsString('sizeof(struct two)', $headers);
    }

    public function testAForwardDeclarationIsNotProbed(): void
    {
        $probes = (new ProbeGenerator())->generate([$this->record('a.h:1:RecordDecl:fwd', 'fwd', complete: false)]);

        $this->assertSame([], $probes);
    }
}
