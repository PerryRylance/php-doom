<?php

namespace PerryRylance\PhpDoom\Trace;

/**
 * Compares the port's trace with the reference's, and says where they first part ways, in each of the things recorded:
 * the state after each tic, the sequence of random calls (which names the function that made the first wrong one), and
 * the frames. When both have a dump of the state at the first tic that differs, it says which fields.
 */
final class TraceComparer
{
    private const DETAIL_LIMIT = 20;

    public function compare(Trace $expected, Trace $actual): Comparison
    {
        $found = array_values(array_filter([
            $this->states($expected, $actual),
            $this->randoms('random', $expected->randoms, $actual->randoms),
            $this->randoms('menu-random', $expected->menuRandoms, $actual->menuRandoms),
            $this->frames($expected, $actual),
            $this->length($expected, $actual),
        ]));

        usort($found, fn(Divergence $a, Divergence $b) => $a->tic <=> $b->tic);

        $state = null;

        foreach ($found as $d)
            if ($d->kind === 'state')
                $state = $d;

        $detail = [];
        $available = false;

        if ($state !== null && isset($expected->details[$state->tic], $actual->details[$state->tic]))
        {
            $available = true;
            $detail = $this->detail($expected->details[$state->tic], $actual->details[$state->tic]);
        }

        return new Comparison($found, $detail, $available);
    }

    private function states(Trace $expected, Trace $actual): ?Divergence
    {
        foreach ($expected->states as $tic => $hash)
        {
            if (!isset($actual->states[$tic]))
                return null; // NB: reported as a length difference

            if ($actual->states[$tic] !== $hash)
                return new Divergence('state', $tic, sprintf('the state after tic %d differs: expected %016x, actual %016x', $tic, $hash, $actual->states[$tic]));
        }

        return null;
    }

    /**
     * @param list<array{int, int, string}> $expected
     * @param list<array{int, int, string}> $actual
     */
    private function randoms(string $kind, array $expected, array $actual): ?Divergence
    {
        $count = max(count($expected), count($actual));

        for ($i = 0; $i < $count; $i++)
        {
            $e = $expected[$i] ?? null;
            $a = $actual[$i] ?? null;

            if ($e === $a)
                continue;

            $tic = $e[0] ?? $a[0] ?? 0;
            $context = $i > 0 && isset($expected[$i - 1]) ? sprintf(' (the call before: %x from %s at tic %d)', $expected[$i - 1][1], $expected[$i - 1][2], $expected[$i - 1][0]) : '';

            return new Divergence($kind, $tic, sprintf(
                'call %d at tic %d: expected %s, actual %s%s',
                $i,
                $tic,
                $e === null ? 'no call' : sprintf('%x from %s', $e[1], $e[2]),
                $a === null ? 'no call' : sprintf('%x from %s', $a[1], $a[2]),
                $context
            ));
        }

        return null;
    }

    private function frames(Trace $expected, Trace $actual): ?Divergence
    {
        $count = min(count($expected->frames), count($actual->frames));

        for ($i = 0; $i < $count; $i++)
        {
            if ($expected->frames[$i] === $actual->frames[$i])
                continue;

            [$tic, $hash] = $expected->frames[$i];
            [$atic, $ahash] = $actual->frames[$i];

            return new Divergence('frame', $tic, $atic !== $tic
                ? sprintf('frame %d is at tic %d in the reference and tic %d in the port', $i, $tic, $atic)
                : sprintf('frame %d (tic %d) differs: expected %016x, actual %016x', $i, $tic, $hash, $ahash));
        }

        return null;
    }

    private function length(Trace $expected, Trace $actual): ?Divergence
    {
        $e = $expected->states === [] ? -1 : max(array_keys($expected->states));
        $a = $actual->states === [] ? -1 : max(array_keys($actual->states));

        if ($e === $a && $expected->end === $actual->end)
            return null;

        if ($a < $e)
            return new Divergence('length', $a + 1, "actual stops after tic $a, the reference goes to tic $e");

        if ($a > $e)
            return new Divergence('length', $e + 1, "the reference stops after tic $e, actual goes to tic $a");

        return new Divergence('length', $e, sprintf('the end differs: expected %s, actual %s', $expected->end ?? 'none', $actual->end ?? 'none'));
    }

    /**
     * @param array<string, int> $expected
     * @param array<string, int> $actual
     * @return list<string>
     */
    private function detail(array $expected, array $actual): array
    {
        $lines = [];
        $more = 0;

        foreach ($expected as $field => $value)
        {
            if (!array_key_exists($field, $actual))
                $line = "$field: missing from actual (expected $value)";
            else if ($actual[$field] !== $value)
                $line = "$field: expected $value, actual {$actual[$field]}";
            else
                continue;

            if (count($lines) < self::DETAIL_LIMIT)
                $lines []= $line;
            else
                $more++;
        }

        foreach ($actual as $field => $value)
        {
            if (array_key_exists($field, $expected))
                continue;

            $line = "$field: missing from expected (actual $value)";

            if (count($lines) < self::DETAIL_LIMIT)
                $lines []= $line;
            else
                $more++;
        }

        if ($more > 0)
            $lines []= "... and $more more";

        return $lines;
    }
}
