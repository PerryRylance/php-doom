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
        $this->index = 0;

        foreach ($declarations as $declaration)
            if (Json::optString($declaration, 'kind') === 'TypedefDecl')
                $this->noteTypedef($declaration);

        /** @var array<string, list<ProbedRecord>> $byFile defining file => records */
        $byFile = [];

        foreach ($declarations as $declaration)
            if (Json::optString($declaration, 'kind') === 'RecordDecl')
                $this->collect($declaration, null, $byFile);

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

    private function noteTypedef(stdClass $typedef): void
    {
        $first = Json::children($typedef)[0] ?? null;
        $owned = $first === null ? null : Json::optObject($first, 'ownedTagDecl');

        if ($owned !== null && Json::optString($owned, 'kind') === 'RecordDecl')
            $this->typedefNames[Json::string($owned, 'id')] ??= Json::string($typedef, 'name');
    }

    /**
     * @param array<string, list<ProbedRecord>> $byFile
     */
    private function collect(stdClass $record, ?string $parentType, array &$byFile, ?stdClass $parent = null): void
    {
        if (Json::optBool($record, 'completeDefinition') !== true)
            return;

        $id = Json::string($record, 'id');
        $type = $this->typeOf($record, $parentType, $parent);

        $fields = [];

        foreach (Json::children($record) as $child)
        {
            if (Json::optString($child, 'kind') !== 'FieldDecl')
                continue;

            $name = Json::optString($child, 'name');

            if ($name === null || $name === '')
                throw new TransformException("A field of $id has no name, so it can't be measured");

            if (Json::optBool($child, 'isBitfield') === true)
                throw new TransformException("$id.$name is a bit-field, which offsetof can't measure");

            $fields []= $name;
        }

        $byFile[$this->fileOf($id)] []= new ProbedRecord($this->index++, $id, $type, Json::optString($record, 'tagUsed') === 'union', $fields);

        foreach (Json::children($record) as $child)
            if (Json::optString($child, 'kind') === 'RecordDecl')
                $this->collect($child, $type, $byFile, $record);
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
                $source .= "enum { {$p}_{$k}_offset = __builtin_offsetof({$record->type}, $field), {$p}_{$k}_size = sizeof((({$record->type} *) 0)->$field) };\n";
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
