<?php

namespace PerryRylance\PhpDoom\Trace;

final readonly class Comparison
{
    /**
     * @param list<Divergence> $divergences the first of each kind, earliest tic first
     * @param list<string> $detail the fields that differ at the tic that was dumped, if both have it
     * @param bool $detailAvailable whether both traces have a dump of the state at the first state difference
     */
    public function __construct(
        public array $divergences,
        public array $detail,
        public bool $detailAvailable
    ) {}

    public function matches(): bool
    {
        return $this->divergences === [];
    }

    public function first(): ?Divergence
    {
        return $this->divergences[0] ?? null;
    }

    /**
     * @return list<Divergence>
     */
    public function all(): array
    {
        return $this->divergences;
    }

    public function report(): string
    {
        if ($this->matches())
            return "The traces match.\n";

        $lines = ['The traces differ. The first of each kind, earliest first:'];

        foreach ($this->divergences as $d)
            $lines []= "  [$d->kind] $d->message";

        if ($this->detail !== [])
        {
            $lines []= 'Fields that differ at the tic that was dumped:';

            foreach ($this->detail as $line)
                $lines []= "  $line";
        }
        else if (!$this->detailAvailable)
        {
            $state = array_values(array_filter($this->divergences, fn(Divergence $d) => $d->kind === 'state'))[0] ?? null;

            if ($state !== null)
                $lines []= sprintf('For which fields differ, run both with PHPDOOM_DETAIL_TIC=%x and compare again.', $state->tic);
        }

        return implode("\n", $lines) . "\n";
    }
}
