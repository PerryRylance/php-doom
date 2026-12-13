<?php

namespace PerryRylance\PhpDoom\Translate;

use PerryRylance\PhpDoom\Enum\Enumerations;
use PerryRylance\PhpDoom\Exceptions\TransformException;
use PerryRylance\PhpDoom\Globals\FunctionTable;
use PerryRylance\PhpDoom\Index\Variable;
use PerryRylance\PhpDoom\Layout\Layouts;

/**
 * The environment of the real program, from what the earlier stages wrote to build/index:
 * where each variable lives (`variables.json`, `globals.json`), what the enumerators and typedefs are (`enums.json`,
 * `declarations.json`), and the address of each string literal (`strings.json`).
 */
final class IndexedEnvironment implements Environment
{
    private TypeContext $types;

    private Sizes $sizes;

    /** @var array<string, Variable> key => variable */
    private array $variables = [];

    /** @var array<string, array{constant: string, tier: int}> */
    private array $globals = [];

    /** @var array<string, int> */
    private array $enumerators = [];

    /** @var array<string, int> literal => address */
    private array $strings = [];

    /** @var array<string, string> function id => file stem, for the functions that are `static` */
    private array $staticFunctions = [];

    private ?FunctionTable $functionTable = null;

    private function __construct() {}

    public static function load(string $directory): self
    {
        $environment = new self();

        $variables = self::json("$directory/variables.json");

        foreach ($variables as $entry)
        {
            if (!is_array($entry))
                throw new TransformException('variables.json has an entry that is not a variable');

            $variable = Variable::fromArray($entry);
            $environment->variables[$variable->key] = $variable;
        }

        foreach (self::json("$directory/globals.json") as $key => $entry)
        {
            if (!is_string($key) || !is_array($entry) || !is_string($entry['constant'] ?? null) || !is_int($entry['tier'] ?? null))
                throw new TransformException('globals.json has a bad entry');

            $environment->globals[$key] = ['constant' => $entry['constant'], 'tier' => $entry['tier']];
        }

        foreach (self::json("$directory/strings.json") as $entry)
        {
            if (!is_array($entry) || !is_string($entry[0] ?? null) || !is_int($entry[1] ?? null))
                throw new TransformException('strings.json has a bad entry');

            $environment->strings[(string) base64_decode($entry[0], true)] = $entry[1];
        }

        // NB: The same numbering the data stage used for the function pointers in the initial data
        $names = [];

        foreach (glob("$directory/functions/*/*.json") ?: [] as $file)
            $names []= basename($file, '.json');

        $environment->functionTable = new FunctionTable($names);

        $enums = [];
        $enumerations = Enumerations::load("$directory/enums.json");

        foreach ($enumerations->all() as $enumeration)
        {
            $signed = false;

            foreach ($enumeration->constants as $constant)
            {
                $environment->enumerators[$constant->name] = $constant->value;
                $signed = $signed || $constant->value < 0;
            }

            // NB: Clang makes an enum unsigned unless one of its enumerators is negative
            if ($enumeration->name !== null)
            {
                $enums[$enumeration->name] = $signed;
                $enums[preg_replace('/^enum /', '', $enumeration->name) ?? $enumeration->name] = $signed;
            }
        }

        $typedefs = [];
        $records = [];

        foreach (self::json("$directory/declarations.json") as $declaration)
        {
            if (!is_array($declaration))
                continue;

            $kind = $declaration['kind'] ?? null;
            $name = $declaration['name'] ?? null;

            if ($kind === 'TypedefDecl' && is_string($name) && is_array($declaration['type'] ?? null) && is_string($declaration['type']['qualType'] ?? null))
            {
                $target = $declaration['type']['qualType'];

                // NB: A typedef of an anonymous enum or struct is its own name
                if (preg_match('/\((unnamed|anonymous)\b/', $target) === 1)
                {
                    $typedefs[$name] = $name;

                    if (!isset($enums[$name]))
                        $records []= $name;
                }
                else
                    $typedefs[$name] = $target;
            }

            $loc = $declaration['loc'] ?? null;

            if ($kind === 'FunctionDecl' && ($declaration['storageClass'] ?? null) === 'static' && is_string($declaration['id'] ?? null) && is_array($loc) && is_string($loc['file'] ?? null))
                $environment->staticFunctions[$declaration['id']] = pathinfo($loc['file'], PATHINFO_FILENAME);
        }

        $environment->types = new TypeContext($enums, $typedefs, $records);
        $environment->sizes = new Sizes(Layouts::load("$directory/layouts.json"));

        return $environment;
    }

    /**
     * @return array<mixed>
     */
    private static function json(string $path): array
    {
        $text = is_file($path) ? file_get_contents($path) : false;

        if ($text === false)
            throw new TransformException("Couldn't read $path. Has the earlier stage been run?");

        $decoded = json_decode($text, true, 1024, JSON_THROW_ON_ERROR);

        if (!is_array($decoded))
            throw new TransformException("$path is not a list or an object");

        return $decoded;
    }

    /**
     * What each global in `$GLOBALS` holds, for the analysis of the generated code: `int`, `float`, `list:<spec>` or `mixed`.
     *
     * @return array<string, string> the key in `$GLOBALS` => the type
     */
    public function globalTypeSpecs(): array
    {
        $specs = [];

        foreach ($this->globals as $key => $global)
        {
            $variable = $this->variables[$key] ?? null;

            if ($variable === null || $global['tier'] === 3)
                continue;

            try
            {
                $specs[strtolower($global['constant'])] = $this->spec(CType::parse($variable->type, $this->types));
            }
            catch (TransformException)
            {
                // NB: A platform global of a system type (a Display, a FILE), written by hand
                $specs[strtolower($global['constant'])] = 'mixed';
            }
        }

        return $specs;
    }

    private function spec(CType $type): string
    {
        return match (true)
        {
            $type->isIntLike() => 'int',
            $type->isFloat() => 'float',
            $type->kind === TypeKind::Array && $type->element !== null => 'list:' . $this->spec($type->element),
            $type->kind === TypeKind::Record => $this->recordSpec($type),
            default => 'mixed'
        };
    }

    /**
     * A struct held as a plain array is its fields by name: `rec:` and a JSON object of the specs of the fields.
     */
    private function recordSpec(CType $type): string
    {
        try
        {
            $layout = $this->sizes->layoutOf($type);

            if ($layout->isUnion)
                return 'mixed';

            $fields = [];

            foreach ($layout->fields as $field)
                $fields[$field->name] = $this->fieldSpec($field->type);

            return 'rec:' . json_encode($fields, JSON_THROW_ON_ERROR);
        }
        catch (TransformException)
        {
            return 'mixed';
        }
    }

    private function fieldSpec(\PerryRylance\PhpDoom\Layout\FieldType $type): string
    {
        return match (true)
        {
            $type instanceof \PerryRylance\PhpDoom\Layout\IntegerType, $type instanceof \PerryRylance\PhpDoom\Layout\PointerType => 'int',
            $type instanceof \PerryRylance\PhpDoom\Layout\ArrayType => 'list:' . $this->fieldSpec($type->element),
            $type instanceof \PerryRylance\PhpDoom\Layout\RecordType => $this->recordSpecOf($type->id),
            default => 'mixed'
        };
    }

    private function recordSpecOf(string $id): string
    {
        $layout = $this->sizes->layouts()->get($id);

        if ($layout->isUnion)
            return 'mixed';

        $fields = [];

        foreach ($layout->fields as $field)
            $fields[$field->name] = $this->fieldSpec($field->type);

        return 'rec:' . json_encode($fields, JSON_THROW_ON_ERROR);
    }

    public function types(): TypeContext
    {
        return $this->types;
    }

    public function sizes(): Sizes
    {
        return $this->sizes;
    }

    public function variable(array $declaration): Binding
    {
        $id = $declaration['id'] ?? null;
        $name = $declaration['name'] ?? null;

        if (!is_string($id) || !is_string($name))
            throw new TransformException('A variable reference with no id or name: ' . json_encode($declaration));

        // NB: A static local's key is its declaration, a file-level static's is its file and name, and a global's is its name
        $file = explode(':', $id)[0];
        $variable = $this->variables[$id] ?? $this->variables["$file::$name"] ?? $this->variables[$name] ?? null;

        // NB: The standard streams are FILE pointers the C library owns, and here they are constants of the runtime (runtime/libc.php)
        if ($variable === null && in_array($name, ['stdin', 'stdout', 'stderr'], true))
            return new Binding('\\Doom\\C_' . strtoupper($name), 1, CType::pointer(CType::record('struct _IO_FILE')));

        if ($variable === null)
            throw new TransformException("Nothing is known of the variable $name ($id)");

        $global = $this->globals[$variable->key] ?? null;

        if ($global === null)
            throw new TransformException("$name has no storage (it is declared and never defined) or is a platform global that is written by hand");

        $type = CType::parse($variable->type, $this->types);

        return $global['tier'] === 3
            ? new Binding("A::{$global['constant']}", 3, $type, 'A::' . $global['constant'])
            : new Binding('$GLOBALS[G::' . $global['constant'] . ']', $global['tier'], $type);
    }

    public function localInMemory(string $id): bool
    {
        $variable = $this->variables[$id] ?? null;

        return $variable !== null && $variable->tier() === 3;
    }

    public function enumerator(string $name): ?int
    {
        return $this->enumerators[$name] ?? null;
    }

    public function functionName(array $declaration): string
    {
        $name = $declaration['name'] ?? null;
        $id = $declaration['id'] ?? null;

        if (!is_string($name))
            throw new TransformException('A function with no name');

        // NB: A static function is private to its file, and another file may have a function of the same name
        $stem = is_string($id) ? ($this->staticFunctions[$id] ?? null) : null;

        return $stem === null ? $name : "{$stem}_$name";
    }

    public function functionIndex(array $declaration): int
    {
        $name = $declaration['name'] ?? null;

        if (!is_string($name))
            throw new TransformException('A function with no name');

        try
        {
            return ($this->functionTable ?? throw new TransformException('The function table was not loaded'))->indexOf($name);
        }
        catch (\InvalidArgumentException $e)
        {
            throw new TransformException("$name has no place in the function table (it isn't one of the functions translated)", 0, $e);
        }
    }

    public function string(string $bytes): int
    {
        return $this->strings[$bytes] ?? throw new TransformException('The string ' . json_encode($bytes) . ' has no address. Has the data stage been run?');
    }
}
