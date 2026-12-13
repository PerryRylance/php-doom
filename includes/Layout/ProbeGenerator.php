<?php

namespace PerryRylance\PhpDoom\Layout;

use PerryRylance\PhpDoom\Exceptions\TransformException;
use PerryRylance\PhpDoom\Reduce\Json;
use stdClass;

/**
 * Writes the C that gets clang to tell us how it lays out each struct and union.
 *
 * The JSON AST has no layout in it, and `-fdump-record-layouts` is lazy and unnamed, so instead we ask with
 * constants: `enum { phpdoom_3_size = sizeof(foo_t) };`. Clang evaluates those, and what it can't evaluate is
 * a compile error rather than a silent gap.
 *
 * Records have to be named in C to be asked about. A record defined in a header is probed from one file that
 * includes all the headers. One defined in a C file is only visible inside that translation unit, so it is probed
 * by a file that includes the C file and then asks. Nested records without a name are reached through the field
 * that has their type.
 */
final class ProbeGenerator
{
    private const PREFIX = 'phpdoom_';

    /** @var array<string, string> record id => the typedef that gives it its only name */
    private array $typedefNames = [];

    /** @var array<string, string> typedef name => what it is a typedef of */
    private array $typedefs = [];

    private ?TypeResolver $resolver = null;

    private int $index = 0;

    /**
     * @param string $base prepended to the project-relative paths in the includes
     */
    public function __construct(private string $base = '') {}

    /**
     * @param list<stdClass> $declarations
     * @return list<Probe>
     */
    public function generate(array $declarations): array
    {
        $this->typedefNames = [];
        $this->typedefs = [];
        $this->resolver = null;
        $this->index = 0;

        foreach ($declarations as $declaration)
            if (Json::optString($declaration, 'kind') === 'TypedefDecl')
                $this->noteTypedef($declaration);

        /** @var array<string, list<array{stdClass, string, string, bool, string}>> $found defining file => [record, id, type, isUnion, parent type] */
        $found = [];

        foreach ($declarations as $declaration)
            if (Json::optString($declaration, 'kind') === 'RecordDecl')
                $this->collect($declaration, null, $found);

        // NB: Now that everything has a name in C, fields can be told apart as integers, pointers and records
        $records = [];
        $ambiguous = [];
        $local = [];

        foreach ($found as $file => $entries)
            foreach ($entries as [, $id, $type])
            {
                if (isset($records[$type]) && $records[$type] !== $id)
                    $ambiguous[$type] = $type;

                $records[$type] = $id;
                $local[$type][$file] = $id;
            }

        // NB: Only the names two files share need to know which file, and only a C file can have a private one
        $local = array_intersect_key($local, $ambiguous);

        $this->resolver = new TypeResolver($this->typedefs, $records, array_values($ambiguous), $local);

        /** @var array<string, list<ProbedRecord>> $byFile */
        $byFile = [];

        foreach ($found as $file => $entries)
            foreach ($entries as [$node, $id, $type, $isUnion])
                $byFile[$file] []= $this->probed($node, $id, $type, $isUnion);

        $headers = [];
        $headerRecords = [];
        $probes = [];

        foreach ($byFile as $file => $records)
        {
            if (str_ends_with($file, '.h'))
            {
                $headers []= $file;
                array_push($headerRecords, ...$records);

                continue;
            }

            $probes []= new Probe(
                $this->probeName($file),
                $this->source([$file], $records),
                $records
            );
        }

        if ($headers !== [])
            array_unshift($probes, new Probe('headers.c', $this->source($headers, $headerRecords), $headerRecords));

        return $probes;
    }

    /**
     * Knows every typedef and record after generate(), to say what a type is, and which typedefs are names for a record.
     */
    public function resolver(): TypeResolver
    {
        return $this->resolver ?? throw new TransformException('generate() comes first');
    }

    /**
     * @return list<string>
     */
    public function typedefNames(): array
    {
        return array_keys($this->typedefs);
    }

    private function noteTypedef(stdClass $typedef): void
    {
        $type = Json::optObject($typedef, 'type');

        if ($type !== null)
            $this->typedefs[Json::string($typedef, 'name')] = Json::string($type, 'qualType');

        $first = Json::children($typedef)[0] ?? null;
        $owned = $first === null ? null : Json::optObject($first, 'ownedTagDecl');

        if ($owned !== null && Json::optString($owned, 'kind') === 'RecordDecl')
            $this->typedefNames[Json::string($owned, 'id')] ??= Json::string($typedef, 'name');
    }

    /**
     * @param array<string, list<array{stdClass, string, string, bool, string}>> $found
     */
    private function collect(stdClass $record, ?string $parentType, array &$found, ?stdClass $parent = null): void
    {
        if (Json::optBool($record, 'completeDefinition') !== true)
            return;

        $id = Json::string($record, 'id');
        $type = $this->typeOf($record, $parentType, $parent);

        foreach (Json::children($record) as $child)
        {
            if (Json::optString($child, 'kind') !== 'FieldDecl')
                continue;

            $name = Json::optString($child, 'name');

            if ($name === null || $name === '')
                throw new TransformException("A field of $id has no name, so it can't be measured");

            if (Json::optBool($child, 'isBitfield') === true)
                throw new TransformException("$id.$name is a bit-field, which offsetof can't measure");
        }

        $found[$this->fileOf($id)] []= [$record, $id, $type, Json::optString($record, 'tagUsed') === 'union', $parentType ?? ''];

        foreach (Json::children($record) as $child)
            if (Json::optString($child, 'kind') === 'RecordDecl')
                $this->collect($child, $type, $found, $record);
    }

    private function probed(stdClass $record, string $id, string $type, bool $isUnion): ProbedRecord
    {
        $fields = [];

        foreach (Json::children($record) as $child)
        {
            if (Json::optString($child, 'kind') !== 'FieldDecl')
                continue;

            $name = Json::string($child, 'name');
            $spelled = $this->resolver()->spell(Json::string(Json::optObject($child, 'type') ?? throw new TransformException("$id.$name has no type"), 'qualType'), $type, $name);

            $fields []= new ProbedField($name, $spelled);
        }

        return new ProbedRecord($this->index++, $id, $type, $isUnion, $fields);
    }

    private function typeOf(stdClass $record, ?string $parentType, ?stdClass $parent): string
    {
        $id = Json::string($record, 'id');
        $name = Json::optString($record, 'name');

        if ($name !== null && $name !== '')
            return Json::string($record, 'tagUsed') . ' ' . $name;

        if (isset($this->typedefNames[$id]))
            return $this->typedefNames[$id];

        if ($parentType !== null && $parent !== null)
        {
            $field = $this->fieldOfType($parent, $record);

            if ($field !== null)
                return "__typeof__((($parentType *) 0)->$field)";
        }

        throw new TransformException("Can't name $id in C, so can't ask clang about it. It has no tag, no typedef and no field of its type");
    }

    /**
     * The field of $parent whose type is the unnamed $record. Clang spells that type
     * `union (unnamed union at file:line:col)`, with the position of the nested record.
     */
    private function fieldOfType(stdClass $parent, stdClass $record): ?string
    {
        $loc = Json::optObject($record, 'loc');

        if ($loc === null)
            return null;

        $suffix = ':' . Json::optInt($loc, 'line') . ':' . Json::optInt($loc, 'col') . ')';

        foreach (Json::children($parent) as $child)
        {
            if (Json::optString($child, 'kind') !== 'FieldDecl')
                continue;

            $type = Json::optObject($child, 'type');

            if ($type !== null && str_contains(Json::string($type, 'qualType'), '(unnamed') && str_ends_with(preg_replace('/\[.*$/', '', Json::string($type, 'qualType')) ?? '', $suffix))
            {
                if (str_contains(Json::string($type, 'qualType'), '['))
                    throw new TransformException('An array of unnamed records is not supported: ' . Json::string($child, 'id'));

                return Json::string($child, 'name');
            }
        }

        return null;
    }

    /**
     * @param list<string> $includes project-relative paths
     * @param list<ProbedRecord> $records
     */
    private function source(array $includes, array $records): string
    {
        $source = "// Generated by the layout stage. Compiled so that clang tells us how it lays out these records.\n";

        foreach ($includes as $include)
            $source .= '#include "' . ($this->base === '' ? '' : rtrim($this->base, '/') . '/') . $include . "\"\n";

        $source .= "\n";

        foreach ($records as $record)
        {
            $p = self::PREFIX . $record->index;

            $source .= "enum { {$p}_size = sizeof({$record->type}), {$p}_align = _Alignof({$record->type}) };\n";

            foreach ($record->fields as $k => $field)
            {
                $source .= "enum { {$p}_{$k}_offset = __builtin_offsetof({$record->type}, {$field->name}), {$p}_{$k}_size = sizeof((({$record->type} *) 0)->{$field->name}) };\n";

                // NB: Whether an integer is signed is clang's to say. An enum is unsigned unless an enumerator is negative
                if ($field->spelled->kind === SpelledKind::Integer)
                {
                    $leaf = "(({$record->type} *) 0)->{$field->name}" . str_repeat('[0]', count($field->spelled->dims));

                    $source .= "enum { {$p}_{$k}_signed = ((__typeof__($leaf)) -1) < 0 };\n";
                }
            }
        }

        return $source;
    }

    private function probeName(string $file): string
    {
        return 'c_' . preg_replace('/[^A-Za-z0-9]+/', '_', $file) . '.c';
    }

    private function fileOf(string $id): string
    {
        if (preg_match('/^(.*):\d+:[A-Za-z]+:/', $id, $matches) !== 1)
            throw new TransformException("Not a stable identity: $id");

        return $matches[1];
    }
}
