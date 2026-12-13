<?php

namespace PerryRylance\PhpDoom\Analyse;

use PerryRylance\PhpDoom\Translate\IndexedEnvironment;
use PhpParser\Node\Expr;
use PhpParser\Node\Expr\ArrayDimFetch;
use PhpParser\Node\Expr\Variable;
use PHPStan\Analyser\Scope;
use PHPStan\Type\ArrayType;
use PHPStan\Type\Constant\ConstantArrayTypeBuilder;
use PHPStan\Type\Constant\ConstantStringType;
use PHPStan\Type\ExpressionTypeResolverExtension;
use PHPStan\Type\FloatType;
use PHPStan\Type\IntegerType;
use PHPStan\Type\MixedType;
use PHPStan\Type\Type;

/**
 * Tells PHPStan what is in `$GLOBALS[G::X]` in the generated code. To it `$GLOBALS` is an array of mixed, so every
 * C global would make everything that touches it mixed, and the analysis of the generated code would find nothing.
 *
 * The types come from the program's own index (build/index), the same that the translator uses: a C integer is an int, a
 * double a float, and an array of them a list.
 */
final class GlobalsTypeExtension implements ExpressionTypeResolverExtension
{
    /** @var array<string, string>|null key => type spec */
    private ?array $specs = null;

    public function __construct(private string $index = 'build/index') {}

    public function getType(Expr $expr, Scope $scope): ?Type
    {
        if (!$expr instanceof ArrayDimFetch || $expr->dim === null)
            return null;

        // NB: `$GLOBALS[G::X]` is the global. After a comparison PHPStan keeps a narrowed type for `$GLOBALS[G::X][1]` and
        // uses it in place of what is known, and what it started from was mixed, so a fetch from the global is answered here too
        if ($expr->var instanceof Variable && $expr->var->name === 'GLOBALS')
            return $this->global($expr, $scope);

        $inner = $this->rootedInGlobals($expr->var) ? $this->getType($expr->var, $scope) : null;

        if ($inner === null || $inner instanceof MixedType)
            return null;

        $offset = $scope->getType($expr->dim);

        return $inner->hasOffsetValueType($offset)->no() ? null : $inner->getOffsetValueType($offset);
    }

    private function global(ArrayDimFetch $expr, Scope $scope): ?Type
    {
        if ($expr->dim === null)
            return null;

        $strings = $scope->getType($expr->dim)->getConstantStrings();

        if (count($strings) !== 1)
            return null;

        $spec = $this->specs()[$strings[0]->getValue()] ?? null;

        return $spec === null ? null : $this->type($spec);
    }

    private function rootedInGlobals(Expr $expr): bool
    {
        while ($expr instanceof ArrayDimFetch)
        {
            if ($expr->var instanceof Variable && $expr->var->name === 'GLOBALS')
                return true;

            $expr = $expr->var;
        }

        return false;
    }

    /**
     * @return array<string, string>
     */
    private function specs(): array
    {
        if ($this->specs === null)
            $this->specs = is_file("$this->index/globals.json") ? IndexedEnvironment::load($this->index)->globalTypeSpecs() : [];

        return $this->specs;
    }

    private function record(string $fields): Type
    {
        $builder = ConstantArrayTypeBuilder::createEmpty();
        $decoded = json_decode($fields, true);

        foreach (is_array($decoded) ? $decoded : [] as $name => $spec)
            if (is_string($spec))
                $builder->setOffsetValueType(new ConstantStringType((string) $name), $this->type($spec));

        return $builder->getArray();
    }

    private function type(string $spec): Type
    {
        return match (true)
        {
            $spec === 'int' => new IntegerType(),
            $spec === 'float' => new FloatType(),
            str_starts_with($spec, 'list:') => new ArrayType(new IntegerType(), $this->type(substr($spec, 5))),
            str_starts_with($spec, 'rec:') => $this->record(substr($spec, 4)),
            default => new MixedType()
        };
    }
}
