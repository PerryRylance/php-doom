<?php

namespace PerryRylance\PhpDoom\Globals;

use PerryRylance\PhpDoom\Exceptions\TransformException;
use PerryRylance\PhpDoom\Layout\ArrayType;
use PerryRylance\PhpDoom\Layout\ConstantEvaluator;
use PerryRylance\PhpDoom\Layout\FieldType;
use PerryRylance\PhpDoom\Layout\IntegerType;
use PerryRylance\PhpDoom\Layout\Layouts;
use PerryRylance\PhpDoom\Layout\PointerType;
use PerryRylance\PhpDoom\Layout\RecordType;
use PerryRylance\PhpDoom\Layout\SpelledKind;
use PerryRylance\PhpDoom\Layout\TypeResolver;

/**
 * What a global holds, as a FieldType the codec can decode: an integer of some width and signedness, a pointer, a
 * struct, or arrays of those.
 *
 * Width comes from the size of the variable the compiler made. Whether an integer is signed is clang's to say for
 * anything that isn't a plain builtin (an enum is unsigned unless it has a negative enumerator), so it is asked, in a
 * file that includes the C file the variable is in, because that is the only place a file's private typedefs are known.
 */
final class ValueTypes
{
    private const SIGNED = ['char', 'signed char', 'short', 'short int', 'signed short', 'int', 'signed', 'signed int', 'long', 'long int', 'long long', 'long long int'];
    private const UNSIGNED = ['unsigned char', 'unsigned short', 'unsigned short int', 'unsigned', 'unsigned int', 'unsigned long', 'unsigned long int', 'unsigned long long', 'unsigned long long int', '_Bool'];

    public function __construct(
        private TypeResolver $resolver,
        private Layouts $layouts,
        private ConstantEvaluator $evaluator,
        private string $probeDirectory,
        private string $base = ''
    ) {}

    /**
     * @param iterable<GlobalData> $items
     * @return array<string, FieldType> variable key => type
     */
    public function resolve(iterable $items): array
    {
        $spelled = [];

        /** @var array<string, array<string, int>> $questions source => element type => question number */
        $questions = [];

        foreach ($items as $item)
        {
            $variable = $item->variable;
            $s = $this->resolver->spell($variable->type, '', $variable->name, $item->source);

            $spelled[$variable->key] = [$item, $s, $this->element($variable->type)];

            if ($s->kind === SpelledKind::Integer && $this->builtinSign($this->element($variable->type)) === null)
            {
                $element = $this->subject($item, $s->dims);

                $questions[$item->source][$element] ??= count($questions[$item->source] ?? []);
                $spelled[$variable->key][2] = $element;
            }
        }

        $signs = $this->ask($questions);

        $types = [];

        foreach ($spelled as $key => [$item, $s, $element])
        {
            $count = $s->count();
            $size = $item->size();

            if ($size % $count !== 0)
                throw new TransformException("{$item->variable->name} is $size bytes, which {$count} elements don't divide into");

            $each = intdiv($size, $count);

            $type = match ($s->kind)
            {
                SpelledKind::Integer => new IntegerType($each, $this->builtinSign($element) ?? ($signs[$item->source][$element] ?? throw new TransformException("No answer for $element in {$item->source}"))),
                SpelledKind::Pointer => $each === PointerType::SIZE ? new PointerType() : throw new TransformException("{$item->variable->name} is a pointer of $each bytes"),
                SpelledKind::Record => $this->record($item, $s->recordId ?? '', $each)
            };

            foreach (array_reverse($s->dims) as $dimension)
                $type = new ArrayType($type, $dimension);

            $types[$key] = $type;
        }

        return $types;
    }

    /**
     * What to ask about: the type, or for a type that has no name in C (an unnamed enum) the variable itself,
     * `__typeof__(name[0])`, which only a variable that can be named from outside its function can do.
     *
     * @param list<int> $dims
     */
    private function subject(GlobalData $item, array $dims): string
    {
        $type = $this->element($item->variable->type);

        if (!str_contains($type, '(unnamed'))
            return $type;

        if ($item->variable->scope === \PerryRylance\PhpDoom\Index\Scope::StaticLocal)
            throw new TransformException("{$item->variable->name} in {$item->variable->function} is of a type with no name ($type), and a static local can't be named from outside");

        return '__typeof__(' . $item->variable->name . str_repeat('[0]', count($dims)) . ')';
    }

    private function record(GlobalData $item, string $id, int $each): RecordType
    {
        $size = $this->layouts->get($id)->size;

        if ($size !== $each)
            throw new TransformException("{$item->variable->name} is made of elements of $each bytes, but {$this->layouts->get($id)->type} is $size");

        return new RecordType($id);
    }

    /**
     * `fixed_t[2][4]` is made of `fixed_t`; `const char[49]` of `char`.
     */
    private function element(string $type): string
    {
        $type = (string) preg_replace('/(\[\d+\])+$/', '', $type);

        return trim((string) preg_replace('/\s+/', ' ', (string) preg_replace('/\b(const|volatile)\b/', '', $type)));
    }

    private function builtinSign(string $element): ?bool
    {
        if (str_starts_with($element, '__typeof__('))
            return null;

        if (in_array($element, self::SIGNED, true))
            return true;

        return in_array($element, self::UNSIGNED, true) ? false : null;
    }

    /**
     * @param array<string, array<string, int>> $questions
     * @return array<string, array<string, bool>> source => element type => signed
     */
    private function ask(array $questions): array
    {
        $answers = [];

        if ($questions !== [] && !is_dir($this->probeDirectory) && !mkdir($this->probeDirectory, 0777, true) && !is_dir($this->probeDirectory))
            throw new TransformException("Couldn't create {$this->probeDirectory}");

        foreach ($questions as $source => $types)
        {
            $text = "// Generated by the data stage. Whether each type is signed, as clang says.\n";
            $text .= '#include "' . ($this->base === '' ? '' : rtrim($this->base, '/') . '/') . "$source\"\n\n";

            foreach ($types as $type => $n)
                $text .= "enum { phpdoom_$n = (($type) -1) < 0 };\n";

            $path = $this->probeDirectory . '/' . preg_replace('/[^A-Za-z0-9]+/', '_', $source) . '.c';

            if (file_put_contents($path, $text) === false)
                throw new TransformException("Couldn't write $path");

            $constants = $this->evaluator->evaluate($path);

            foreach ($types as $type => $n)
                $answers[$source][$type] = ($constants["phpdoom_$n"] ?? throw new TransformException("$path didn't answer for $type")) === 1;
        }

        return $answers;
    }
}
