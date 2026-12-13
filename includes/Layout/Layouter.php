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

        $probes = (new ProbeGenerator($this->absolute(getcwd())))->generate($nodes);

        unset($declarations, $nodes);

        $report = new LayoutReport();

        if (!is_dir($probeDirectory) && !mkdir($probeDirectory, 0777, true) && !is_dir($probeDirectory))
            throw new TransformException("Couldn't create $probeDirectory");

        foreach ($probes as $probe)
        {
            $path = "$probeDirectory/$probe->name";

            if (file_put_contents($path, $probe->source) === false)
                throw new TransformException("Couldn't write $path");

            $constants = $this->evaluate($path);

            foreach ($probe->records as $record)
                $report->layouts[$record->id] = $this->layout($record, $constants, $path);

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
     */
    private function layout(ProbedRecord $record, array $constants, string $probe): Layout
    {
        $p = "phpdoom_$record->index";

        $get = fn(string $name): int => $constants[$name]
            ?? throw new TransformException("$probe didn't produce $name");

        $fields = [];

        foreach ($record->fields as $k => $name)
            $fields []= new LayoutField($name, $get("{$p}_{$k}_offset"), $get("{$p}_{$k}_size"));

        return new Layout($record->id, $record->type, $record->isUnion, $get("{$p}_size"), $get("{$p}_align"), $fields);
    }

    /**
     * Compiles the probe and returns every constant it defined.
     *
     * @return array<string, int>
     */
    private function evaluate(string $probe): array
    {
        $command = [$this->clang, ...$this->clangArguments, '-Xclang', '-ast-dump=json', '-fsyntax-only', $probe];

        $process = proc_open($command, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);

        if (!is_resource($process))
            throw new TransformException("Couldn't run {$this->clang}");

        // NB: stderr is only read once stdout is closed, which is fine as clang's diagnostics are small
        $out = stream_get_contents($pipes[1]);
        $err = stream_get_contents($pipes[2]);

        fclose($pipes[1]);
        fclose($pipes[2]);

        $status = proc_close($process);

        if ($status !== 0 || $out === false || $out === '')
            throw new TransformException("Clang couldn't compile $probe:\n" . trim((string) $err));

        $ast = json_decode($out, false, 1024, JSON_THROW_ON_ERROR);

        if (!$ast instanceof stdClass)
            throw new TransformException("Clang's AST for $probe is not an object");

        unset($out);

        $constants = [];

        foreach (Json::children($ast) as $node)
        {
            if (Json::optString($node, 'kind') !== 'EnumDecl')
                continue;

            foreach (Json::children($node) as $constant)
            {
                $name = Json::optString($constant, 'name');

                if ($name !== null && str_starts_with($name, 'phpdoom_'))
                    $constants[$name] = $this->value($constant, $name);
            }
        }

        return $constants;
    }

    /**
     * Clang records what it evaluated on a ConstantExpr somewhere under the enumerator.
     */
    private function value(stdClass $node, string $name): int
    {
        foreach (Json::children($node) as $child)
        {
            if (Json::optString($child, 'kind') === 'ConstantExpr')
            {
                $value = Json::string($child, 'value');

                if (preg_match('/^\d+$/', $value) !== 1)
                    throw new TransformException("$name is '$value', not a number");

                return (int) $value;
            }

            try
            {
                return $this->value($child, $name);
            }
            catch (TransformException)
            {
                // NB: Not under this child. Try the next
            }
        }

        throw new TransformException("Clang didn't evaluate $name");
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
        $lines = array_map(fn(Layout $l) => json_encode([
            'id' => $l->id,
            'type' => $l->type,
            'kind' => $l->isUnion ? 'union' : 'struct',
            'size' => $l->size,
            'align' => $l->align,
            'fields' => array_map(fn(LayoutField $f) => ['name' => $f->name, 'offset' => $f->offset, 'size' => $f->size], $l->fields)
        ], self::JSON_FLAGS), array_values($layouts));

        if (file_put_contents($path, "[\n" . implode(",\n", $lines) . "\n]\n") === false)
            throw new TransformException("Couldn't write $path");
    }
}
