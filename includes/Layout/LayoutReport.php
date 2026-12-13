<?php

namespace PerryRylance\PhpDoom\Layout;

final class LayoutReport
{
    /** @var array<string, Layout> record id => layout */
    public array $layouts = [];

    /** @var list<string> records declared inside a function, which can't be probed: "<function>: <id>" */
    public array $localRecords = [];

    public int $probes = 0;
}
