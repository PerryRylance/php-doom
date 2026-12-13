<?php

namespace PerryRylance\PhpDoom\Layout;

use PerryRylance\PhpDoom\Exceptions\TransformException;
use PerryRylance\PhpDoom\Reduce\Json;
use stdClass;

/**
 * The layout stage: asks clang for the size, alignment and field offsets of every struct and union in
 * the declaration index (see ProbeGenerator), and writes layouts.json beside it.
 */
final class Layouter
{
    private const JSON_FLAGS = JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR;

    /**
     * @param list<string> $clangArguments the target and defines, as for the ASTs (see scripts/clang-flags.sh)
     */
    public function __construct(private array $clangArguments, private string $clang = 'clang') {}

    public function run(string $indexDirectory, string $probeDirectory): LayoutReport
    {
        $declarations = $this->read("$indexDirectory/declarations.json");

        if (!is_array($declarations))
            throw new TransformException("$indexDirectory/declarations.json is not a list");

        $nodes = array_values(array_filter($declarations, fn(mixed $d) => $d instanceof stdClass));

        $generator = new ProbeGenerator($this->absolute(getcwd()));
        $probes = $generator->generate($nodes);

        unset($declarations, $nodes);

        $aliases = [];

        foreach ($generator->typedefNames() as $typedef)
        {
            $id = $generator->resolver()->aliasOf($typedef);

            if ($id !== null)
                $aliases[$id] []= $typedef;
        }

        $report = new LayoutReport();
        $evaluator = new ConstantEvaluator($this->clangArguments, $this->clang);

        if (!is_dir($probeDirectory) && !mkdir($probeDirectory, 0777, true) && !is_dir($probeDirectory))
            throw new TransformException("Couldn't create $probeDirectory");

        foreach ($probes as $probe)
        {
            $path = "$probeDirectory/$probe->name";

            if (file_put_contents($path, $probe->source) === false)
                throw new TransformException("Couldn't write $path");

            $constants = $evaluator->evaluate($path);

            foreach ($probe->records as $record)
                $report->layouts[$record->id] = $this->layout($record, $constants, $path, $aliases[$record->id] ?? []);

            $report->probes++;
        }

        $report->localRecords = $this->localRecords($indexDirectory);

        $this->write("$indexDirectory/layouts.json", $report->layouts);

        return $report;
    }

    private function absolute(string|false $directory): string
    {
        if ($directory === false)
            throw new TransformException("Couldn't tell what the current directory is");

        return $directory;
    }

    /**
     * @param array<string, int> $constants
     * @param list<string> $aliases
     */
    private function layout(ProbedRecord $record, array $constants, string $probe, array $aliases): Layout
    {
        $p = "phpdoom_$record->index";

        $get = fn(string $name): int => $constants[$name]
            ?? throw new TransformException("$probe didn't produce $name");

        $fields = [];

        foreach ($record->fields as $k => $field)
        {
            $size = $get("{$p}_{$k}_size");

            $signed = $field->spelled->kind === SpelledKind::Integer ? $get("{$p}_{$k}_signed") === 1 : false;

            $fields []= new LayoutField($field->name, $get("{$p}_{$k}_offset"), $size, $this->fieldType($record, $field, $size, $signed));
        }

        sort($aliases);

        return new Layout($record->id, $record->type, $record->isUnion, $get("{$p}_size"), $get("{$p}_align"), $fields, $aliases);
    }

    private function fieldType(ProbedRecord $record, ProbedField $field, int $size, bool $signed): FieldType
    {
        $spelled = $field->spelled;
        $count = $spelled->count();

        if ($size % $count !== 0)
            throw new TransformException("$record->type.$field->name is $size bytes, which $count elements don't divide into");

        $each = intdiv($size, $count);

        $type = match ($spelled->kind)
        {
            SpelledKind::Integer => new IntegerType($each, $signed),
            SpelledKind::Pointer => $each === PointerType::SIZE ? new PointerType() : throw new TransformException("$record->type.$field->name is a pointer of $each bytes"),
            SpelledKind::Record => new RecordType($spelled->recordId ?? throw new TransformException("$record->type.$field->name is a record with no id"))
        };

        foreach (array_reverse($spelled->dims) as $dimension)
            $type = new ArrayType($type, $dimension);

        return $type;
    }

    /**
     * Records declared inside a function can't be named from outside it, so can't be probed.
     *
     * @return list<string>
     */
    private function localRecords(string $indexDirectory): array
    {
        $files = glob("$indexDirectory/functions/*/*.json") ?: [];

        sort($files);

        $found = [];

        foreach ($files as $file)
        {
            $node = $this->read($file);

            if ($node instanceof stdClass)
                foreach ($this->recordsIn($node) as $id)
                    $found []= Json::string($node, 'name') . ": $id";
        }

        return $found;
    }

    /**
     * @return list<string>
     */
    private function recordsIn(stdClass $node): array
    {
        $found = [];

        foreach (Json::children($node) as $child)
        {
            if (Json::optString($child, 'kind') === 'RecordDecl')
                $found []= Json::string($child, 'id');

            array_push($found, ...$this->recordsIn($child));
        }

        return $found;
    }

    private function read(string $file): mixed
    {
        $data = is_file($file) ? file_get_contents($file) : false;

        if ($data === false)
            throw new TransformException("Couldn't read $file. Has the reduce stage been run?");

        return json_decode($data, false, 1024, JSON_THROW_ON_ERROR);
    }

    /**
     * @param array<string, Layout> $layouts
     */
    private function write(string $path, array $layouts): void
    {
        $lines = array_map(fn(Layout $l) => json_encode($l->toArray(), self::JSON_FLAGS), array_values($layouts));

        if (file_put_contents($path, "[\n" . implode(",\n", $lines) . "\n]\n") === false)
            throw new TransformException("Couldn't write $path");
    }
}
