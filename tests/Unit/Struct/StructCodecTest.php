<?php

namespace Tests\Unit\Struct;

use InvalidArgumentException;
use PerryRylance\PhpDoom\Layout\ArrayType;
use PerryRylance\PhpDoom\Layout\IntegerType;
use PerryRylance\PhpDoom\Layout\PointerType;
use PerryRylance\PhpDoom\Layout\RecordType;
use PerryRylance\PhpDoom\Memory\Memory;
use PerryRylance\PhpDoom\Struct\StructCodec;
use Tests\Unit\Memory\ByteModel;

class StructCodecTest extends StructTestCase
{
    private function codec(): StructCodec
    {
        return new StructCodec(self::layouts());
    }

    private function offset(string $path): int
    {
        return self::layouts()->offsetof('mixed_t', $path);
    }

    /**
     * @return array<int|string, mixed>
     */
    private function decodeMixed(ByteModel $model): array
    {
        return $this->codec()->decodeBytes('mixed_t', $model->string());
    }

    private function model(int $seed = 3): ByteModel
    {
        return ByteModel::random(self::layouts()->sizeof('mixed_t'), $seed);
    }

    public function testIntegersDecodeAtTheirWidthAndSignedness(): void
    {
        foreach ([1, 2, 3] as $seed)
        {
            $model = $this->model($seed);
            $value = $this->decodeMixed($model);

            foreach ([
                'sc' => [1, true], 'uc' => [1, false], 'c' => [1, true], 's' => [2, true], 'us' => [2, false],
                'i' => [4, true], 'ui' => [4, false], 'l' => [4, true], 'ul' => [4, false], 'wide' => [8, true],
            ] as $field => [$width, $signed])
                $this->assertSame($model->read($this->offset($field), $width, $signed), $value[$field], "$field (seed $seed)");
        }
    }

    public function testEveryByteOfAnIntegerFieldComesBack(): void
    {
        $model = new ByteModel(self::layouts()->sizeof('mixed_t'));

        foreach (['sc', 'uc', 'c'] as $field)
            $model->write($this->offset($field), 1, 0xFF);

        $model->write($this->offset('s'), 2, 0xFFFF);
        $model->write($this->offset('us'), 2, 0xFFFF);
        $model->write($this->offset('i'), 4, 0xFFFFFFFF);
        $model->write($this->offset('ui'), 4, 0xFFFFFFFF);
        $model->write($this->offset('wide'), 8, -1);

        $value = $this->decodeMixed($model);

        $this->assertSame([-1, 255, -1, -1, 65535, -1, 4294967295, -1], [$value['sc'], $value['uc'], $value['c'], $value['s'], $value['us'], $value['i'], $value['ui'], $value['wide']]);
    }

    public function testEnumsAreSignedAsClangSaid(): void
    {
        $model = new ByteModel(self::layouts()->sizeof('mixed_t'));

        $model->write($this->offset('se'), 4, 0xFFFFFFFF);
        $model->write($this->offset('ue'), 4, 0xFFFFFFFF);

        $value = $this->decodeMixed($model);

        $this->assertSame(-1, $value['se']);
        $this->assertSame(4294967295, $value['ue']);
    }

    public function testPointersAreUnsignedAddresses(): void
    {
        $model = new ByteModel(self::layouts()->sizeof('mixed_t'));

        foreach (['ptr', 'cb', 'raw_cb', 'str'] as $field)
            $model->write($this->offset($field), 4, 0x80000001);

        $value = $this->decodeMixed($model);

        foreach (['ptr', 'cb', 'raw_cb', 'str'] as $field)
            $this->assertSame(0x80000001, $value[$field], $field);
    }

    public function testArraysComeBackAsListsAndTwoDimensionalOnesAsListsOfLists(): void
    {
        $model = $this->model();
        $value = $this->decodeMixed($model);

        $bytes = $this->offset('bytes');

        $this->assertSame(array_map(fn(int $i) => $model->read($bytes + $i, 1, false), range(0, 4)), $value['bytes']);

        $grid = $this->offset('grid');

        for ($row = 0; $row < 2; $row++)
            for ($column = 0; $column < 3; $column++)
                $this->assertSame($model->read($grid + 4 * ($row * 3 + $column), 4, true), $this->at($value, 'grid', $row, $column), "grid[$row][$column]");

        $this->assertCount(3, (array) $value['vec']);
        $this->assertSame($model->read($this->offset('vec[2]'), 4, true), $this->at($value, 'vec', 2));
    }

    public function testRecordsAndArraysOfRecordsAreNested(): void
    {
        $model = $this->model();
        $value = $this->decodeMixed($model);

        $this->assertSame($model->read($this->offset('pads[1].i'), 4, true), $this->at($value, 'pads', 1, 'i'));
        $this->assertSame($model->read($this->offset('pads[0].c'), 1, true), $this->at($value, 'pads', 0, 'c'));
        $this->assertSame($model->read($this->offset('nested.named.y'), 2, true), $this->at($value, 'nested', 'named', 'y'));
        $this->assertSame($model->read($this->offset('nested.array[2].i'), 4, true), $this->at($value, 'nested', 'array', 2, 'i'));
        $this->assertSame(['kind', 'u', 'named', 'padded', 'array', 'which', 'callback'], array_keys((array) $value['nested']));
    }

    public function testAUnionShowsEveryMemberOverTheSameBytes(): void
    {
        $model = new ByteModel(self::layouts()->sizeof('mixed_t'));
        $model->write($this->offset('overlay'), 4, 0x80017FFF);

        $value = $this->decodeMixed($model);

        $this->assertSame(['whole' => 0x80017FFF - 0x100000000, 'halves' => [0x7FFF, -0x7FFF]], $value['overlay']);
    }

    public function testDecodingFromAnOffsetInALongerString(): void
    {
        $model = $this->model();
        $bytes = "junk" . $model->string() . "more";

        $this->assertSame($this->codec()->decodeBytes('mixed_t', $model->string()), $this->codec()->decodeBytes('mixed_t', $bytes, 4));
    }

    public function testTooLittleDataIsAnError(): void
    {
        $this->expectException(InvalidArgumentException::class);

        $this->codec()->decodeBytes('padded_t', "\x01\x02\x03");
    }

    public function testEncodingThenDecodingGivesBackWhatWentIn(): void
    {
        $value = $this->decodeMixed($this->model(9));

        $bytes = $this->codec()->encodeBytes('mixed_t', $value);

        $this->assertSame(self::layouts()->sizeof('mixed_t'), strlen($bytes));
        $this->assertSame($value, $this->codec()->decodeBytes('mixed_t', $bytes));
    }

    public function testPaddingIsLeftZero(): void
    {
        $bytes = $this->codec()->encodeBytes('padded_t', ['c' => 1, 'i' => 2]);

        $this->assertSame("\x01\x00\x00\x00\x02\x00\x00\x00", $bytes);
    }

    public function testEncodingOnlySomeFieldsLeavesTheRestOfAnExistingBufferAlone(): void
    {
        $model = $this->model(5);
        $original = $model->string();

        $bytes = $this->codec()->encodeBytes('mixed_t', ['s' => -2, 'pads' => [1 => ['i' => 7]]], $original);

        $expected = clone $model;
        $expected->write($this->offset('s'), 2, -2);
        $expected->write($this->offset('pads[1].i'), 4, 7);

        $this->assertSame($expected->string(), $bytes);
    }

    public function testEncodingIntoMemoryTouchesOnlyWhatWasGiven(): void
    {
        $size = self::layouts()->sizeof('mixed_t');
        $memory = new Memory(256, 0);
        $model = ByteModel::random(256, 11);
        $memory->writeBytes(0, $model->string());

        // NB: Odd addresses, so that nothing is aligned
        $at = 33;

        $this->codec()->write($memory, 'mixed_t', $at, ['s' => -2, 'wide' => -5, 'nested' => ['named' => ['x' => 300]], 'bytes' => [9, 8]]);

        $model->write($at + $this->offset('s'), 2, -2);
        $model->write($at + $this->offset('wide'), 8, -5);
        $model->write($at + $this->offset('nested.named.x'), 2, 300);
        $model->write($at + $this->offset('bytes[0]'), 1, 9);
        $model->write($at + $this->offset('bytes[1]'), 1, 8);

        $this->assertSame($model->string(), $memory->readBytes(0, 256));
        $this->assertGreaterThan($at + $size - 1, 255);
    }

    public function testReadingFromMemoryAtAnAddressMatchesDecodingTheBytes(): void
    {
        $size = self::layouts()->sizeof('mixed_t');
        $memory = new Memory(256, 0);
        $model = ByteModel::random(256, 12);
        $memory->writeBytes(0, $model->string());

        foreach ([0, 1, 2, 3, 37] as $at)
            $this->assertSame($this->codec()->decodeBytes('mixed_t', substr($model->string(), $at, $size)), $this->codec()->read($memory, 'mixed_t', $at), "at $at");
    }

    public function testAValueMustFitTheField(): void
    {
        $codec = $this->codec();

        foreach ([['uc', 256], ['uc', -129], ['s', 70000], ['us', -40000], ['i', 0x100000000], ['ptr', -1], ['ptr', 0x100000000]] as [$field, $value])
        {
            try
            {
                $codec->encodeBytes('mixed_t', [$field => $value]);

                $this->fail("$field = $value should have been refused");
            }
            catch (InvalidArgumentException $e)
            {
                $this->assertStringContainsString($field, $e->getMessage());
            }
        }
    }

    public function testEitherSignOfAValueThatFitsIsAccepted(): void
    {
        $codec = $this->codec();

        // NB: As C would have it: unsigned char c = -1 and unsigned int u = -1 are fine, if rarely wise
        $this->assertSame(255, $codec->decodeBytes('mixed_t', $codec->encodeBytes('mixed_t', ['uc' => -1]))['uc']);
        $this->assertSame(4294967295, $codec->decodeBytes('mixed_t', $codec->encodeBytes('mixed_t', ['ui' => -1]))['ui']);
        $this->assertSame(-1, $codec->decodeBytes('mixed_t', $codec->encodeBytes('mixed_t', ['sc' => 255]))['sc']);
    }

    public function testMistakesInTheShapeOfAValueAreNamed(): void
    {
        $codec = $this->codec();

        foreach ([
            [['nosuchfield' => 1], 'nosuchfield'],
            [['s' => [1]], 's'],
            [['bytes' => 5], 'bytes'],
            [['bytes' => [1, 2, 3, 4, 5, 6]], 'bytes'],
            [['bytes' => [5 => 1]], 'bytes'],
            [['pads' => [0 => 5]], 'pads'],
            [['nested' => 'x'], 'nested'],
            [['s' => 1.5], 's'],
            [['s' => '1'], 's'],
        ] as [$value, $mentions])
        {
            try
            {
                $codec->encodeBytes('mixed_t', $value);

                $this->fail(json_encode($value) . ' should have been refused');
            }
            catch (InvalidArgumentException $e)
            {
                $this->assertStringContainsString($mentions, $e->getMessage(), json_encode($value) ?: '');
            }
        }
    }

    public function testDecodingThenEncodingThenDecodingIsStableForEveryStruct(): void
    {
        $codec = $this->codec();

        foreach (self::layouts()->all() as $layout)
            foreach ([1, 2, 3] as $seed)
            {
                $bytes = ByteModel::random($layout->size, $seed)->string();

                $value = $codec->decodeBytes($layout->id, $bytes);

                $this->assertSame($value, $codec->decodeBytes($layout->id, $codec->encodeBytes($layout->id, $value)), "$layout->type, seed $seed");
            }
    }

    public function testAStructWithNoPaddingEncodesBackToExactlyTheBytes(): void
    {
        $codec = $this->codec();

        foreach (['struct inner_s', 'struct tagged_s'] as $name)
        {
            $layout = self::layouts()->find($name);

            if ($name === 'struct tagged_s')
                continue; // NB: Has padding after b

            $bytes = ByteModel::random($layout->size, 4)->string();

            $this->assertSame($bytes, $codec->encodeBytes($name, $codec->decodeBytes($name, $bytes)), $name);
        }
    }

    public function testNonStructTypesDecodeToTheirValue(): void
    {
        $codec = $this->codec();

        $this->assertSame(-2, $codec->decodeType(new IntegerType(2, true), pack('v', 0xFFFE)));
        $this->assertSame(65534, $codec->decodeType(new IntegerType(2, false), pack('v', 0xFFFE)));
        $this->assertSame(0x80000000, $codec->decodeType(new PointerType(), pack('V', 0x80000000)));
        $this->assertSame([1, 2, 3], $codec->decodeType(new ArrayType(new IntegerType(1, false), 3), "\x01\x02\x03"));
        $this->assertSame([[1, 2, 3], [4, 5, 6]], $codec->decodeType(new ArrayType(new ArrayType(new IntegerType(1, false), 3), 2), "\x01\x02\x03\x04\x05\x06"));
        $this->assertSame([-1, 7], $codec->decodeType(new ArrayType(new IntegerType(4, true), 2), pack('V2', 0xFFFFFFFF, 7)));
    }

    public function testAnArrayOfStructsDecodesToAListOfArrays(): void
    {
        $codec = $this->codec();
        $padded = self::layouts()->find('padded_t');
        $bytes = ByteModel::random($padded->size * 2, 21)->string();

        $value = $codec->decodeType(new ArrayType(new RecordType($padded->id), 2), $bytes);

        $this->assertSame([$codec->decodeBytes('padded_t', substr($bytes, 0, $padded->size)), $codec->decodeBytes('padded_t', substr($bytes, $padded->size))], $value);
    }

    public function testTooFewBytesForATypeIsAnError(): void
    {
        $this->expectException(InvalidArgumentException::class);

        $this->codec()->decodeType(new ArrayType(new IntegerType(4, true), 3), "\0\0\0\0");
    }

    public function testItIsConstructedOnALittleEndianHost(): void
    {
        // NB: unpack's s, l and q are in the machine's byte order, so the codec refuses to be made on a big-endian one
        $this->assertSame("\x01\x00\x00\x00", pack('l', 1));
        $this->codec();
    }
}
