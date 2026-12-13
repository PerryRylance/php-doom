<?php

namespace PerryRylance\PhpDoom\Index;

use PerryRylance\PhpDoom\Exceptions\TransformException;
use PerryRylance\PhpDoom\Log;
use PerryRylance\PhpDoom\Reduce\Json;
use stdClass;

/**
 * The index stage. Works from the reduced artefacts (see Reducer) and decides, for every variable, which of
 * the three homes in "Where variables live" (docs/CONVENTIONS.md) it has. Writes variables.json beside them.
 *
 * Function bodies and initialisers are read one at a time, so memory use is that of the largest one.
 */
final class VariableIndexer
{
    private const MAX_REASONS = 5;

    private const JSON_FLAGS = JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR;

    private TypeClassifier $types;

    /** @var array<string, string> declaration id => variable key */
    private array $keys = [];

    /** @var array<string, array{name: string, scope: Scope, function: ?string, type: string, reasons: list<string>, escapes: bool}> */
    private array $entities = [];

    private string $context = '';

    public function run(string $directory): IndexReport
    {
        $this->types = new TypeClassifier();
        $this->keys = [];
        $this->entities = [];

        $declarations = $this->read("$directory/declarations.json");

        if (!is_array($declarations))
            throw new TransformException("$directory/declarations.json is not a list");

        foreach ($declarations as $declaration)
            if ($declaration instanceof stdClass && Json::optString($declaration, 'kind') === 'TypedefDecl')
                $this->types->addTypedef($declaration);

        foreach ($declarations as $declaration)
            if ($declaration instanceof stdClass && Json::optString($declaration, 'kind') === 'VarDecl')
                $this->declareTopLevel($declaration);

        unset($declarations);

        $walker = new EscapeWalker(
            $this->types,
            $this->declareNested(...),
            $this->escape(...)
        );

        $report = new IndexReport();

        foreach (['functions', 'initialisers'] as $kind)
        {
            $files = glob("$directory/$kind/*/*.json");

            if ($files === false)
                throw new TransformException("Couldn't list $directory/$kind");

            sort($files);

            foreach ($files as $file)
            {
                $node = $this->read($file);

                if (!$node instanceof stdClass)
                    throw new TransformException("$file is not a node");

                $this->context = ($kind === 'initialisers' ? 'the initialiser of ' : '') . Json::string($node, 'name');

                $walker->walk($node);

                $kind === 'functions' ? $report->functions++ : $report->initialisers++;

                unset($node);
            }
        }

        $report->variables = $this->variables();

        foreach ($report->variables as $variable)
            $report->tiers[$variable->tier()]++;

        $report->peakMemory = memory_get_peak_usage(true);

        $this->write("$directory/variables.json", $report->variables);

        return $report;
    }

    private function declareTopLevel(stdClass $declaration): void
    {
        $id = Json::string($declaration, 'id');
        $name = Json::string($declaration, 'name');

        if (Json::optString($declaration, 'storageClass') === 'static')
        {
            $key = $this->fileOf($id) . '::' . $name;
            $scope = Scope::FileStatic;
        }
        else
        {
            $key = $name;
            $scope = Scope::Global;
        }

        $this->keys[$id] = $key;

        $this->entities[$key] ??= $this->entity($declaration, $scope, null);
    }

    private function declareNested(stdClass $declaration): void
    {
        // NB: Nothing can refer to a parameter that has no name
        if (Json::optString($declaration, 'name') === null)
            return;

        $id = Json::string($declaration, 'id');

        if (isset($this->keys[$id]))
            return; // NB: A top level one, seen again as the root of its initialiser

        $name = Json::string($declaration, 'name');
        $storage = Json::optString($declaration, 'storageClass');

        // NB: `extern int x;` inside a function names the global
        if ($storage === 'extern')
        {
            $this->keys[$id] = $name;

            return;
        }

        $scope = match (true)
        {
            Json::optString($declaration, 'kind') === 'ParmVarDecl' => Scope::Parameter,
            $storage === 'static' => Scope::StaticLocal,
            default => Scope::Local
        };

        $this->keys[$id] = $id;
        $this->entities[$id] = $this->entity($declaration, $scope, $this->context);
    }

    /**
     * @return array{name: string, scope: Scope, function: ?string, type: string, reasons: list<string>, escapes: bool}
     */
    private function entity(stdClass $declaration, Scope $scope, ?string $function): array
    {
        $type = Json::optObject($declaration, 'type');

        return [
            'name' => Json::string($declaration, 'name'),
            'scope' => $scope,
            'function' => $function,
            'type' => $type === null ? '' : Json::string($type, 'qualType'),
            'reasons' => [],
            'escapes' => false
        ];
    }

    private function escape(string $id, string $why): void
    {
        $key = $this->keys[$id] ?? null;

        // NB: Not one of the project's variables, e.g. something from a system header
        if ($key === null || !isset($this->entities[$key]))
            return;

        $this->entities[$key]['escapes'] = true;

        $reason = "$why in {$this->context}";

        if (count($this->entities[$key]['reasons']) < self::MAX_REASONS && !in_array($reason, $this->entities[$key]['reasons'], true))
            $this->entities[$key]['reasons'] []= $reason;
    }

    /**
     * @return array<string, Variable>
     */
    private function variables(): array
    {
        ksort($this->entities);

        $variables = [];

        foreach ($this->entities as $key => $entity)
            $variables[$key] = new Variable(
                (string) $key,
                $entity['name'],
                $entity['scope'],
                $entity['function'],
                $entity['type'],
                $this->types->shape($entity['type']),
                $entity['escapes'],
                $entity['reasons']
            );

        return $variables;
    }

    /**
     * The file in a stable identity, `<file>:<offset>:<kind>:<name>`.
     */
    private function fileOf(string $id): string
    {
        if (preg_match('/^(.*):\d+:[A-Za-z]+:/', $id, $matches) !== 1)
            throw new TransformException("Not a stable identity: $id");

        return $matches[1];
    }

    private function read(string $file): mixed
    {
        $data = is_file($file) ? file_get_contents($file) : false;

        if ($data === false)
            throw new TransformException("Couldn't read $file. Has the reduce stage been run?");

        return json_decode($data, false, 1024, JSON_THROW_ON_ERROR);
    }

    /**
     * @param array<string, Variable> $variables
     */
    private function write(string $path, array $variables): void
    {
        $lines = array_map(fn(Variable $v) => json_encode([
            'key' => $v->key,
            'name' => $v->name,
            'scope' => $v->scope->value,
            'function' => $v->function,
            'type' => $v->type,
            'shape' => $v->shape->value,
            'tier' => $v->tier(),
            'reasons' => $v->reasons
        ], self::JSON_FLAGS), array_values($variables));

        if (file_put_contents($path, "[\n" . implode(",\n", $lines) . "\n]\n") === false)
            throw new TransformException("Couldn't write $path");
    }
}
