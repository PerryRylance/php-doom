<?php

namespace PerryRylance\PhpDoom\Reduce;

use Closure;
use PerryRylance\PhpDoom\Exceptions\TransformException;
use stdClass;

/**
 * Reduces one clang JSON AST (one translation unit) to the parts we want:
 *
 *  A. resolve the file and line of every location (see Locations), and give every declaration
 *     a stable identity. Clang's own ids are heap addresses, different in every translation
 *     unit, so they're useless for telling that two units contain the same declaration.
 *  B. rewrite every id and reference to those stable identities.
 *  C. keep only the project's own top-level declarations, and split out function bodies and
 *     variable initialisers, which are by far the bulk of the AST.
 *
 * The stable identity of a declaration is its location, kind and name, e.g.
 * 'external/doom/linuxdoom-1.10/m_fixed.h:924:TypedefDecl:fixed_t'. Where that isn't enough (declarations
 * a macro generates; clang's implicit built-ins, which have no location) see identity() and unique().
 */
final class TranslationUnitReducer
{
    /**
     * Keys whose value is a clang id, or a reference to one.
     */
    /**
     * Keys that hold child nodes. 'array_filler' is a quirk, see normaliseArrayFiller().
     */
    private const NODE_KEYS = ['inner', 'array_filler'];

    private const ID_KEYS = ['id', 'typeAliasDeclId', 'previousDecl', 'referencedMemberDecl', 'parentDeclContextId', 'targetLabelDeclId', 'declId'];

    private Locations $locations;

    /** @var array<string, string> clang id => stable identity, for this translation unit */
    private array $stableIds = [];

    /** @var array<string, string> stable identity => clang id, to catch two declarations sharing one */
    private array $clangIds = [];

    /**
     * @param list<string> $projectRoots path prefixes of the files whose declarations to keep
     * @param ?Closure(string, int, int, string, string): void $observer called for every declaration as (file, offset, line, kind, name), for validation
     */
    public function __construct(
        private array $projectRoots,
        private ?Closure $observer = null
    ) {}

    private function isProject(?string $file): bool
    {
        if ($file === null)
            return false;

        foreach ($this->projectRoots as $root)
            if (str_starts_with($file, $root))
                return true;

        return false;
    }

    public function reduce(stdClass $translationUnit): ReducedUnit
    {
        if (Json::optString($translationUnit, 'kind') !== 'TranslationUnitDecl')
            throw new TransformException("Expected a TranslationUnitDecl");

        $this->locations = new Locations();
        $this->stableIds = [];
        $this->clangIds = [];

        // NB: Some declarations refer to the translation unit itself as their parent (parentDeclContextId)
        $rootId = Json::optString($translationUnit, 'id');

        if ($rootId !== null)
            $this->stableIds[$rootId] = '<translation-unit>';

        // A.
        $tops = [];

        foreach (Json::children($translationUnit) as $top)
            $tops []= [$top, $this->annotate($top, null)];

        // B. and C.
        $unit = new ReducedUnit();

        foreach ($tops as [$top, $location])
        {
            if (!$this->isProject($location?->originFile()))
                continue;

            $this->remap($top);
            $this->split($top, $location, $unit);
        }

        return $unit;
    }

    /**
     * @param ?string $scope the identity of the declaration this one is inside, if any
     * @param int $index this node's position among its siblings
     */
    private function identity(stdClass $node, ?ResolvedLocation $location, ?string $scope, int $index): string
    {
        $kind = Json::string($node, 'kind');
        $name = Json::optString($node, 'name') ?? '';

        if ($location !== null)
        {
            // NB: For library functions it knows (e.g. fopen), clang first makes an implicit declaration, and gives
            // it the location of the first real one, which then refers back to it as its previousDecl
            $implicit = ($node->isImplicit ?? false) === true ? ':implicit' : '';

            return $location->key() . ":$kind:$name" . $implicit;
        }

        // NB: Implicit declarations (clang's built-ins) have no location, and their parameters have no name
        // either, so a nested one is told apart by what it's inside and where
        return ($scope === null ? '<implicit>' : "$scope/<implicit#$index>") . ":$kind:$name";
    }

    /**
     * Pass A, for a node and everything under it.
     */
    private function annotate(stdClass $node, ?string $contextFile, ?string $scope = null, int $index = 0): ?ResolvedLocation
    {
        $location = $this->locations->visit($node, $contextFile);

        $kind = Json::optString($node, 'kind') ?? '';
        $id = Json::optString($node, 'id');
        $childScope = $scope;

        if ($id !== null)
        {
            if (str_ends_with($kind, 'Decl'))
            {
                $stable = $this->unique($this->identity($node, $location, $scope, $index), $id);
                $childScope = $stable;

                $this->stableIds[$id] = $stable;
                $this->clangIds[$stable] = $id;

                $node->id = $stable;

                // NB: These depend on what else the translation unit happened to contain
                unset($node->isUsed, $node->isReferenced);

                if ($this->observer !== null && $location !== null)
                    ($this->observer)($location->file, $location->offset, $location->line, $kind, Json::optString($node, 'name') ?? '');
            }
            else
                unset($node->id); // NB: Statements and types aren't referred to, and their ids are only noise
        }

        // NB: A label isn't a declaration node. The LabelStmt defines it (declId) and a goto refers to it (targetLabelDeclId)
        $labelId = Json::optString($node, 'declId');

        if ($labelId !== null && $kind === 'LabelStmt')
        {
            $stable = $this->unique(($scope ?? '<translation-unit>') . '/LabelDecl:' . (Json::optString($node, 'name') ?? ''), $labelId);

            $this->stableIds[$labelId] = $stable;
            $this->clangIds[$stable] = $labelId;

            $node->declId = $stable;
        }

        $childContext = $contextFile ?? $location?->file;

        // NB: In the order clang wrote them, which is what the location tracking depends on
        foreach (get_object_vars($node) as $key => $value)
        {
            if ($key === 'loc' || $key === 'range')
                continue; // NB: Done above

            if (!in_array($key, self::NODE_KEYS, true))
            {
                $this->assertHoldsNoLocations($key, $value);

                continue;
            }

            if (!is_array($value))
                throw new TransformException("Expected '$key' to be an array");

            foreach (array_values($value) as $position => $child)
            {
                if (!$child instanceof stdClass)
                    throw new TransformException("Expected every '$key' entry to be an object");

                $this->annotate($child, $childContext, $childScope, $position);
            }
        }

        $this->normaliseArrayFiller($node);

        return $location;
    }

    /**
     * Declarations that a macro generates from one use (e.g. glibc's __MATHCALL, which declares
     * several functions) share both the location they are spelled at and where they are expanded, so
     * those can't tell them apart. They get an ordinal instead, in the order clang wrote them, which
     * is the same in every translation unit because it only depends on the macro and its use.
     */
    private function unique(string $identity, string $clangId): string
    {
        $candidate = $identity;

        for ($ordinal = 1; isset($this->clangIds[$candidate]) && $this->clangIds[$candidate] !== $clangId; $ordinal++)
            $candidate = $identity . '#' . $ordinal;

        return $candidate;
    }

    private function describe(stdClass $object): string
    {
        $type = Json::optObject($object, 'type');

        return json_encode(array_filter([
            'kind' => Json::optString($object, 'kind'),
            'name' => Json::optString($object, 'name'),
            'type' => $type === null ? null : Json::optString($type, 'qualType')
        ]), JSON_THROW_ON_ERROR);
    }

    /**
     * Clang's JSON names the array of a node's children after the label of the first child. Normally
     * that's 'inner'. For a partly initialised array, the first child is the implicit filler, labelled
     * 'array_filler', so the filler *and the explicit initialisers* are all under that key, and there is
     * no 'inner'. Anything that only read 'inner' would silently miss the initialisers.
     *
     * So the filler becomes 'arrayFiller' and the initialisers become 'inner', as they are everywhere else.
     */
    private function normaliseArrayFiller(stdClass $node): void
    {
        if (!property_exists($node, 'array_filler'))
            return;

        if (property_exists($node, 'inner'))
            throw new TransformException("Didn't expect both 'array_filler' and 'inner'");

        $children = Json::children((object) ['inner' => $node->array_filler]);

        if ($children === [])
            throw new TransformException("Expected 'array_filler' to start with the filler");

        $node->arrayFiller = array_shift($children);

        unset($node->array_filler);

        if ($children !== [])
            $node->inner = $children;
    }

    /**
     * Nodes can only be reached through the keys in NODE_KEYS. Anything else that has locations would
     * be missed by the location tracking, which would then quietly go wrong, so say so instead.
     */
    private function assertHoldsNoLocations(string $key, mixed $value): void
    {
        $candidates = is_array($value) ? $value : [$value];

        foreach ($candidates as $candidate)
            if ($candidate instanceof stdClass && (property_exists($candidate, 'range') || property_exists($candidate, 'loc')))
                throw new TransformException("'$key' holds something with a location, which we don't walk. Add it to NODE_KEYS if it is a node");
    }

    private static function looksLikeClangId(string $value): bool
    {
        return preg_match('/^0x[0-9a-f]{6,16}$/', $value) === 1;
    }

    /**
     * Pass B, for an object and everything under it.
     */
    private function remap(stdClass $object): void
    {
        foreach (get_object_vars($object) as $key => $value)
        {
            if (is_string($value))
            {
                if (!self::looksLikeClangId($value))
                    continue;

                if (!in_array($key, self::ID_KEYS, true))
                    throw new TransformException("Found what looks like a clang id in '$key', which we don't know to be an id");

                $object->$key = $this->stableIds[$value]
                    ?? throw new TransformException("'$key' refers to $value, which is not a declaration in this translation unit (from " . $this->describe($object) . ')');
            }
            elseif ($value instanceof stdClass)
                $this->remap($value);
            elseif (is_array($value))
                foreach ($value as $item)
                {
                    if ($item instanceof stdClass)
                        $this->remap($item);
                    elseif (is_array($item) || (is_string($item) && self::looksLikeClangId($item)))
                        throw new TransformException("Unexpected value in the array '$key'");
                }
        }
    }

    /**
     * Pass C, for one kept top-level node.
     */
    private function split(stdClass $top, ?ResolvedLocation $location, ReducedUnit $unit): void
    {
        if ($location === null)
            throw new TransformException('A kept declaration has no location');

        $kind = Json::string($top, 'kind');
        $id = Json::string($top, 'id');
        $children = Json::children($top);

        $unit->locations[$id] = $location;

        $last = $children === [] ? null : $children[array_key_last($children)];

        if ($kind === 'FunctionDecl' && $last !== null && Json::optString($last, 'kind') === 'CompoundStmt')
        {
            $stub = clone $top;
            $stub->inner = array_slice($children, 0, -1);

            if ($stub->inner === [])
                unset($stub->inner);

            $stub->hasBody = true;

            $unit->functions[$id] = $top;
            $unit->declarations[$id] = $stub;
        }
        elseif ($kind === 'VarDecl' && property_exists($top, 'init'))
        {
            $stub = clone $top;
            unset($stub->inner); // NB: The initialiser expression

            $unit->initialisers[$id] = $top;
            $unit->declarations[$id] = $stub;
        }
        else
            $unit->declarations[$id] = $top;

        // NB: A declaration is the same whichever translation unit it is seen from, but whether a redeclaration
        // links back to an earlier one depends on which headers that translation unit included first. Names say
        // which declarations are one entity (external linkage is program-wide; internal is name and file), so
        // the link isn't needed. It stays on the function and initialiser, which belong to one translation unit.
        unset($unit->declarations[$id]->previousDecl);
    }
}
