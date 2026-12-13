<?php

namespace Tests\Unit\Reduce;

use PerryRylance\PhpDoom\Exceptions\TransformException;
use PerryRylance\PhpDoom\Reduce\Json;
use PerryRylance\PhpDoom\Reduce\Locations;
use stdClass;
use Tests\TestCase;

class LocationsTest extends TestCase
{
    private function node(string $json): stdClass
    {
        $node = json_decode($json);

        $this->assertInstanceOf(stdClass::class, $node);

        return $node;
    }

    private function loc(stdClass $node, string $key = 'loc'): stdClass
    {
        $loc = Json::optObject($node, $key);

        $this->assertNotNull($loc);

        return $loc;
    }

    public function testOmittedFileAndLineAreFilledInFromTheEarlierLocation(): void
    {
        $locations = new Locations();

        $first = $this->node('{"loc": {"offset": 5, "file": "a.c", "line": 3, "col": 1, "tokLen": 1}}');
        $sameLine = $this->node('{"loc": {"offset": 9, "col": 5, "tokLen": 1}}');
        $newLine = $this->node('{"loc": {"offset": 40, "line": 4, "col": 1, "tokLen": 1}}');

        $locations->visit($first, null);
        $resolved = $locations->visit($sameLine, null);
        $locations->visit($newLine, null);

        $this->assertSame('a.c', Json::string($this->loc($sameLine), 'file'));
        $this->assertSame(3, Json::optInt($this->loc($sameLine), 'line'));
        $this->assertSame('a.c:9', $resolved?->key());

        $this->assertSame('a.c', Json::string($this->loc($newLine), 'file'));
        $this->assertSame(4, Json::optInt($this->loc($newLine), 'line'));
    }

    public function testAFileChangeIsTracked(): void
    {
        $locations = new Locations();

        $locations->visit($this->node('{"loc": {"offset": 5, "file": "a.c", "line": 3}}'), null);
        $locations->visit($this->node('{"loc": {"offset": 1, "file": "b.h", "line": 9}}'), null);

        $later = $this->node('{"loc": {"offset": 7, "col": 2}}');
        $locations->visit($later, null);

        $this->assertSame('b.h', Json::string($this->loc($later), 'file'));
        $this->assertSame(9, Json::optInt($this->loc($later), 'line'));
    }

    public function testLocationsAreReadInClangsWriteOrder(): void
    {
        // NB: loc, then range.begin, then range.end. Each one's omissions refer to the one before it
        $locations = new Locations();

        $node = $this->node('{
            "loc": {"offset": 10, "file": "a.c", "line": 5},
            "range": {"begin": {"offset": 10}, "end": {"offset": 30, "line": 6}}
        }');

        $locations->visit($node, null);

        $range = Json::optObject($node, 'range');
        $this->assertNotNull($range);

        $this->assertSame(5, Json::optInt($this->loc($range, 'begin'), 'line'));
        $this->assertSame(6, Json::optInt($this->loc($range, 'end'), 'line'));
        $this->assertSame('a.c', Json::string($this->loc($range, 'end'), 'file'));
    }

    public function testNestedLocationsInTheContextFileOmitTheirFile(): void
    {
        $locations = new Locations();

        $same = $this->node('{"loc": {"offset": 5, "file": "a.c", "line": 3}}');
        $other = $this->node('{"loc": {"offset": 1, "file": "b.h", "line": 2}}');

        $locations->visit($same, 'a.c');
        $locations->visit($other, 'a.c');

        $this->assertNull(Json::optString($this->loc($same), 'file'));
        $this->assertSame(3, Json::optInt($this->loc($same), 'line'));
        $this->assertSame('b.h', Json::string($this->loc($other), 'file'));
    }

    public function testAMacroResolvesToWhereItIsSpelledAndWhereItIsExpanded(): void
    {
        $locations = new Locations();

        $node = $this->node('{"loc": {
            "spellingLoc": {"offset": 10, "file": "h.h", "line": 2},
            "expansionLoc": {"offset": 99, "file": "a.c", "line": 7, "isMacroArgExpansion": false}
        }}');

        $resolved = $locations->visit($node, 'a.c');

        $this->assertSame('h.h:10@a.c:99', $resolved?->key());

        $this->assertSame('h.h', Json::string($this->loc($this->loc($node), 'spellingLoc'), 'file'));
        $this->assertNull(Json::optString($this->loc($this->loc($node), 'expansionLoc'), 'file'));
        $this->assertSame(7, Json::optInt($this->loc($this->loc($node), 'expansionLoc'), 'line'));
    }

    public function testAResolvedLocationHasTheSameKeysInTheSameOrderHoweverClangWroteIt(): void
    {
        // NB: Otherwise the same declaration is not byte-identical in different translation units, only because
        // clang left 'file' and 'line' out of one and not the other
        $explicit = $this->node('{"loc": {"offset": 990, "file": "a.h", "line": 41, "col": 6, "tokLen": 11}}');
        $omitted = $this->node('{"loc": {"offset": 990, "col": 6, "tokLen": 11}}');

        (new Locations())->visit($explicit, null);

        $locations = new Locations();
        $locations->visit($this->node('{"loc": {"offset": 1, "file": "a.h", "line": 41}}'), null);
        $locations->visit($omitted, null);

        $this->assertSame(['offset', 'file', 'line', 'col', 'tokLen'], array_keys(get_object_vars($this->loc($explicit))));
        $this->assertSame(array_keys(get_object_vars($this->loc($explicit))), array_keys(get_object_vars($this->loc($omitted))));
    }

    public function testIncludeStacksAreDropped(): void
    {
        $node = $this->node('{"loc": {"offset": 5, "file": "a.c", "line": 3, "includedFrom": {"file": "b.c"}}}');

        (new Locations())->visit($node, null);

        $this->assertNull(Json::optObject($this->loc($node), 'includedFrom'));
    }

    public function testAnEmptyLocationIsLeftAloneAndDoesNotDisturbTheState(): void
    {
        $locations = new Locations();

        $locations->visit($this->node('{"loc": {"offset": 5, "file": "a.c", "line": 3}}'), null);

        $implicit = $this->node('{"loc": {}}');

        $this->assertNull($locations->visit($implicit, null));
        $this->assertEquals(new stdClass(), $this->loc($implicit));

        $after = $this->node('{"loc": {"offset": 8}}');
        $locations->visit($after, null);

        $this->assertSame('a.c', Json::string($this->loc($after), 'file'));
    }

    public function testALocationBeforeAnyFileIsAnError(): void
    {
        $this->expectException(TransformException::class);

        (new Locations())->visit($this->node('{"loc": {"offset": 5}}'), null);
    }
}
