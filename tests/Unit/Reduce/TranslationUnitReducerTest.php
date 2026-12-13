<?php

namespace Tests\Unit\Reduce;

use PerryRylance\PhpDoom\Reduce\Json;
use PerryRylance\PhpDoom\Reduce\ReducedUnit;
use PerryRylance\PhpDoom\Reduce\TranslationUnitReducer;
use stdClass;
use Tests\TestCase;

/**
 * Uses two real clang ASTs, a.ast.json and b.ast.json, of a.c and b.c in Fixtures/reduce. Both include
 * shared.h, which includes <stddef.h>. b.c also uses a macro.
 */
class TranslationUnitReducerTest extends TestCase
{
    private const ROOT = 'tests/Fixtures/reduce/';

    private function raw(string $unit): stdClass
    {
        $json = file_get_contents(self::ROOT . "$unit.ast.json");
        $this->assertNotFalse($json);

        $decoded = json_decode($json);
        $this->assertInstanceOf(stdClass::class, $decoded);

        return $decoded;
    }

    private function reduce(string $unit): ReducedUnit
    {
        return (new TranslationUnitReducer([self::ROOT]))->reduce($this->raw($unit));
    }

    /**
     * The identity of the first declaration of the given kind and name.
     */
    private function identityOf(ReducedUnit $unit, string $kind, string $name, bool $hasBody = false): string
    {
        foreach ($unit->declarations as $id => $node)
            if (str_ends_with($id, ":$kind:$name") && (property_exists($node, 'hasBody') === $hasBody))
                return $id;

        $this->fail("No $kind named $name" . ($hasBody ? ' with a body' : ''));
    }

    /**
     * @return list<stdClass> every object under the node, itself included
     */
    private function everyObject(stdClass $node): array
    {
        $found = [$node];

        foreach (get_object_vars($node) as $value)
        {
            if ($value instanceof stdClass)
                $found = array_merge($found, $this->everyObject($value));
            elseif (is_array($value))
                foreach ($value as $item)
                    if ($item instanceof stdClass)
                        $found = array_merge($found, $this->everyObject($item));
        }

        return $found;
    }

    public function testClangsOwnIdsDifferBetweenTranslationUnits(): void
    {
        // NB: This is why we can't dedupe on them
        $ids = [];

        foreach (['a', 'b'] as $unit)
            foreach (Json::children($this->raw($unit)) as $node)
                if (Json::optString($node, 'name') === 'point_t' && Json::optString($node, 'kind') === 'TypedefDecl')
                    $ids []= Json::string($node, 'id');

        $this->assertCount(2, $ids);
        $this->assertNotSame($ids[0], $ids[1]);
    }

    public function testTheSameDeclarationHasTheSameIdentityInEveryTranslationUnit(): void
    {
        $a = $this->reduce('a');
        $b = $this->reduce('b');

        foreach ([['TypedefDecl', 'fixed_t'], ['TypedefDecl', 'point_t'], ['EnumDecl', ''], ['FunctionDecl', 'add']] as [$kind, $name])
            $this->assertSame($this->identityOf($a, $kind, $name), $this->identityOf($b, $kind, $name), "$kind $name");

        $this->assertSame(
            'tests/Fixtures/reduce/shared.h:61:TypedefDecl:fixed_t',
            $this->identityOf($a, 'TypedefDecl', 'fixed_t')
        );
    }

    public function testOnlyTheProjectsDeclarationsAreKept(): void
    {
        $names = [];

        foreach ($this->reduce('a')->declarations as $node)
            $names []= Json::optString($node, 'name') ?? '';

        $this->assertContains('fixed_t', $names);
        $this->assertContains('counter', $names);
        $this->assertNotContains('size_t', $names);       // from <stddef.h>
        $this->assertNotContains('__builtin_va_list', $names); // implicit
    }

    public function testEveryKeptDeclarationHasAnExplicitFileAndLine(): void
    {
        foreach ($this->reduce('a')->declarations as $id => $node)
        {
            $loc = Json::optObject($node, 'loc');

            $this->assertNotNull($loc, $id);

            // NB: Where a macro generated it, the location is where it is spelled and where it was used
            $loc = Json::optObject($loc, 'expansionLoc') ?? $loc;

            $this->assertNotNull(Json::optString($loc, 'file'), $id);
            $this->assertGreaterThanOrEqual(1, Json::optInt($loc, 'line'), $id);
        }
    }

    public function testFilesClangLeftOutAreResolvedToTheRightOnes(): void
    {
        // NB: In the raw AST only fixed_t has a 'file'. The rest of shared.h's declarations rely on it
        $unit = $this->reduce('a');

        $loc = Json::optObject($unit->declarations[$this->identityOf($unit, 'FunctionDecl', 'size_of_point')], 'loc');
        $this->assertNotNull($loc);

        $this->assertSame('tests/Fixtures/reduce/shared.h', Json::string($loc, 'file'));
        $this->assertSame(23, Json::optInt($loc, 'line'));
    }

    public function testNoClangIdsRemain(): void
    {
        foreach (['a', 'b'] as $name)
        {
            $unit = $this->reduce($name);

            $this->assertDoesNotMatchRegularExpression(
                '/"0x[0-9a-f]{6,16}"/',
                json_encode([$unit->declarations, $unit->functions, $unit->initialisers], JSON_THROW_ON_ERROR)
            );
        }
    }

    public function testAFunctionDefinitionIsSplitFromItsBody(): void
    {
        $unit = $this->reduce('a');

        $id = $this->identityOf($unit, 'FunctionDecl', 'add', hasBody: true);

        $stubKinds = array_map(fn(stdClass $child) => Json::optString($child, 'kind'), Json::children($unit->declarations[$id]));
        $bodyKinds = array_map(fn(stdClass $child) => Json::optString($child, 'kind'), Json::children($unit->functions[$id]));

        $this->assertSame(['ParmVarDecl', 'ParmVarDecl'], $stubKinds);
        $this->assertSame(['ParmVarDecl', 'ParmVarDecl', 'CompoundStmt'], $bodyKinds);
    }

    public function testAPrototypeIsNotAFunctionBody(): void
    {
        $unit = $this->reduce('a');

        $this->assertNotContains($this->identityOf($unit, 'FunctionDecl', 'size_of_point'), array_keys($unit->functions));
    }

    public function testAVariableIsSplitFromItsInitialiser(): void
    {
        $unit = $this->reduce('a');

        $id = $this->identityOf($unit, 'VarDecl', 'table', hasBody: false);

        // NB: The header's 'extern' declaration has no initialiser. The definition in a.c does
        $this->assertArrayNotHasKey($id, $unit->initialisers);

        $definitions = array_filter(array_keys($unit->initialisers), fn(string $key) => str_ends_with($key, ':VarDecl:table'));

        $this->assertCount(1, $definitions);

        $definition = reset($definitions);

        $this->assertNull(Json::optObject($unit->declarations[$definition], 'inner'));
        $this->assertCount(1, Json::children($unit->initialisers[$definition]));
        $this->assertSame('InitListExpr', Json::optString(Json::children($unit->initialisers[$definition])[0], 'kind'));
    }

    public function testReferencesPointToTheStableIdentityOfTheDeclaration(): void
    {
        $unit = $this->reduce('b');

        $use = null;

        foreach ($unit->functions as $id => $node)
            if (str_ends_with($id, ':FunctionDecl:use'))
                $use = $node;

        $this->assertNotNull($use);

        $addReferences = array_filter(
            $this->everyObject($use),
            fn(stdClass $object) => Json::optString($object, 'kind') === 'DeclRefExpr'
                && Json::optString(Json::optObject($object, 'referencedDecl') ?? new stdClass(), 'name') === 'add'
        );

        $this->assertCount(1, $addReferences);

        $reference = Json::optObject(reset($addReferences), 'referencedDecl');
        $this->assertNotNull($reference);

        $this->assertSame($this->identityOf($unit, 'FunctionDecl', 'add'), Json::string($reference, 'id'));
    }

    public function testADefinitionLinksBackToItsDeclarationOnlyWhereItBelongsToOneTranslationUnit(): void
    {
        $unit = $this->reduce('a');

        $definition = $this->identityOf($unit, 'FunctionDecl', 'add', hasBody: true);
        $previous = Json::optString($unit->functions[$definition], 'previousDecl');

        $this->assertSame($this->identityOf($unit, 'FunctionDecl', 'add'), $previous);
        $this->assertArrayHasKey((string) $previous, $unit->declarations);

        // NB: The declarations are shared between translation units, and the link depends on include order
        foreach ($unit->declarations as $id => $declaration)
            $this->assertNull(Json::optString($declaration, 'previousDecl'), $id);
    }

    /**
     * @return list<stdClass> the locations that have an offset, i.e. real ones, under a node's loc and range, looking inside macros
     */
    private function locationsOf(stdClass $node): array
    {
        $candidates = [];

        $loc = Json::optObject($node, 'loc');
        $range = Json::optObject($node, 'range');

        if ($loc !== null)
            $candidates []= $loc;

        if ($range !== null)
            foreach (['begin', 'end'] as $key)
                if (($end = Json::optObject($range, $key)) !== null)
                    $candidates []= $end;

        $locations = [];

        foreach ($candidates as $candidate)
            foreach ([$candidate, Json::optObject($candidate, 'spellingLoc'), Json::optObject($candidate, 'expansionLoc')] as $location)
                if ($location !== null && Json::optInt($location, 'offset') !== null)
                    $locations []= $location;

        return $locations;
    }

    public function testEveryLocationInsideABodyHasALineAndOnlyNamesAFileWhenItIsNotTheFunctionsOwn(): void
    {
        $unit = $this->reduce('b');

        $this->assertNotEmpty($unit->functions);

        $sawOtherFile = false;

        foreach ($unit->functions as $id => $function)
        {
            // NB: The function itself is a top-level node, so always has an explicit file
            $file = Json::string(Json::optObject($function, 'loc') ?? new stdClass(), 'file');

            foreach ($this->locationsOf($function) as $location)
                $this->assertSame($file, Json::string($location, 'file'), "$id top-level location");

            foreach ($this->everyObject($function) as $object)
            {
                if ($object === $function)
                    continue;

                foreach ($this->locationsOf($object) as $location)
                {
                    $this->assertNotNull(Json::optInt($location, 'line'), "$id has a location without a line");
                    $this->assertNotSame($file, Json::optString($location, 'file'), "$id names its own file");

                    $sawOtherFile = $sawOtherFile || Json::optString($location, 'file') !== null;
                }
            }
        }

        $this->assertTrue($sawOtherFile, 'Expected the macro to give a location in another file');
    }

    public function testAPartlyInitialisedArrayKeepsItsInitialisersUnderInner(): void
    {
        // NB: Clang names a node's child array after the label of its first child. For a partly initialised array that
        // is the implicit filler, 'array_filler', so in the raw AST the explicit initialisers (1 and 2) are under that
        // key too, and there is no 'inner'. Reading 'inner' alone would silently lose them
        $raw = null;

        foreach (Json::children($this->raw('a')) as $node)
            if (Json::optString($node, 'name') === 'partial' && property_exists($node, 'inner'))
                $raw = Json::children($node)[0];

        $this->assertNotNull($raw);
        $this->assertFalse(property_exists($raw, 'inner'));
        $this->assertCount(3, (array) $raw->array_filler);

        $unit = $this->reduce('a');
        $id = array_values(array_filter(array_keys($unit->initialisers), fn(string $key) => str_ends_with($key, ':VarDecl:partial')))[0];

        $list = Json::children($unit->initialisers[$id])[0];

        $this->assertFalse(property_exists($list, 'array_filler'));
        $this->assertSame(['1', '2'], array_map(fn(stdClass $child) => Json::optString($child, 'value'), Json::children($list)));

        $filler = Json::optObject($list, 'arrayFiller');
        $this->assertNotNull($filler);
        $this->assertSame('ImplicitValueInitExpr', Json::optString($filler, 'kind'));
    }

    public function testNodesClangWritesOutsideInnerAreResolvedToo(): void
    {
        // NB: Those under 'array_filler' have locations, so skipping them would throw off the file and line of
        // everything clang writes after them
        $unit = $this->reduce('a');

        $id = array_values(array_filter(array_keys($unit->initialisers), fn(string $key) => str_ends_with($key, ':VarDecl:partial')))[0];
        $list = Json::children($unit->initialisers[$id])[0];

        foreach (array_merge(Json::children($list), [Json::optObject($list, 'arrayFiller') ?? new stdClass()]) as $node)
        {
            $this->assertNull(Json::optString($node, 'id'));

            foreach ($this->locationsOf($node) as $location)
                $this->assertNotNull(Json::optInt($location, 'line'));
        }
    }

    public function testAKeyHoldingLocationsThatWeDoNotKnowAboutIsAnError(): void
    {
        $tu = $this->raw('a');

        foreach (Json::children($tu) as $node)
            if (Json::optString($node, 'name') === 'counter' && property_exists($node, 'type'))
            {
                $node->surprise = json_decode('{"kind": "Surprise", "range": {"begin": {"offset": 1}, "end": {"offset": 2}}}');
                break;
            }

        $this->expectException(\PerryRylance\PhpDoom\Exceptions\TransformException::class);

        (new TranslationUnitReducer([self::ROOT]))->reduce($tu);
    }

    public function testADeclarationWhoseNameIsPastedTogetherByAProjectMacroIsKept(): void
    {
        // NB: MAKE_VAR(one) pastes 'var_' and 'one' into a token that lives in clang's '<scratch space>' buffer, which is
        // not the project's. Whether to keep it has to be decided by where the macro was used, not where it is spelled
        $unit = $this->reduce('a');

        $matches = array_filter(array_keys($unit->declarations), fn(string $key) => str_ends_with($key, ':VarDecl:var_one'));

        $this->assertCount(1, $matches);
        $this->assertStringStartsWith('<scratch space>', (string) reset($matches), 'The fixture should exercise the scratch buffer');
    }

    public function testAPastedDeclarationHasTheSameIdentityWhicheverTranslationUnitItIsSeenFrom(): void
    {
        // NB: Offsets in the scratch buffer depend on everything pasted earlier in that translation unit
        $identity = fn(ReducedUnit $unit) => array_values(array_filter(array_keys($unit->declarations), fn(string $key) => str_ends_with($key, ':VarDecl:var_one')));

        $first = $identity($this->reduce('a'));
        $again = $identity((new TranslationUnitReducer([self::ROOT]))->reduce($this->rawWithEarlierPaste()));

        $this->assertCount(1, $first);
        $this->assertSame($first, $again);
    }

    private function rawWithEarlierPaste(): stdClass
    {
        // NB: Shifts every scratch offset, as an earlier paste in the same translation unit would
        $raw = json_encode($this->raw('a'), JSON_THROW_ON_ERROR);

        $shifted = preg_replace_callback(
            '/("spellingLoc":\{"offset":)(\d+)(,"file":"<scratch space>")/',
            fn(array $m) => $m[1] . ((int) $m[2] + 1000) . $m[3],
            $raw
        );

        $decoded = json_decode((string) $shifted);
        $this->assertInstanceOf(stdClass::class, $decoded);

        return $decoded;
    }

    public function testAMacroExpansionKeepsBothWhereItIsSpelledAndWhereItIsUsed(): void
    {
        $unit = $this->reduce('b');

        $use = null;

        foreach ($unit->functions as $id => $node)
            if (str_ends_with($id, ':FunctionDecl:use'))
                $use = $node;

        $this->assertNotNull($use);

        $expansions = array_filter(
            $this->everyObject($use),
            fn(stdClass $object) => Json::optObject($object, 'spellingLoc') !== null
        );

        $this->assertNotEmpty($expansions);

        $loc = reset($expansions);
        $spelling = Json::optObject($loc, 'spellingLoc');
        $expansion = Json::optObject($loc, 'expansionLoc');

        $this->assertNotNull($spelling);
        $this->assertNotNull($expansion);

        $this->assertSame('tests/Fixtures/reduce/shared.h', Json::string($spelling, 'file'));
        $this->assertNull(Json::optString($expansion, 'file')); // NB: Same file as the function, so omitted
        $this->assertNotNull(Json::optInt($expansion, 'line'));
    }
}
