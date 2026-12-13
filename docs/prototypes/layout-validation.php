<?php
// PROTOTYPE (throwaway): checks layouts.json against sizes known independently of clang.
// Run: docker run -i --rm php-doom bash -c 'composer reduce >/dev/null 2>&1; composer layout >/dev/null 2>&1; php' < docs/prototypes/layout-validation.php
$layouts = [];
foreach (json_decode(file_get_contents('/app/build/index/layouts.json')) as $l) $layouts[$l->type] = $l;
// WAD on-disk structs: shorts and chars only, so the sizes are the documented lump entry sizes
// i386 values worked out by hand from the declarations (4-byte int/long/pointer). NB: patch_t has int columnofs[8]; maptexture_t's columndirectory is a pointer here but an int on disk
$expected = [
    'mapvertex_t' => 4, 'mapsidedef_t' => 30, 'maplinedef_t' => 14, 'mapseg_t' => 12, 'mapsubsector_t' => 4,
    'mapnode_t' => 28, 'mapthing_t' => 10, 'mapsector_t' => 26, 'maptexture_t' => 32, 'mappatch_t' => 10, 'patch_t' => 40,
    'state_t' => 28, 'wadinfo_t' => 12, 'filelump_t' => 16, 'lumpinfo_t' => 20, 'ticcmd_t' => 8,
];
$bad = 0;
foreach ($expected as $t => $size) {
    $got = isset($layouts[$t]) ? $layouts[$t]->size : null;
    $ok = $got === $size; if (!$ok) $bad++;
    printf("%-16s expected %3d  got %s  %s\n", $t, $size, $got ?? 'MISSING', $ok ? 'ok' : '<<<<<< MISMATCH');
}
echo $bad ? "$bad mismatches\n" : "all match\n";
foreach (['mobj_t','player_t','sector_t','line_t','seg_t'] as $t) if (isset($layouts[$t])) printf("%-10s size %d align %d (%d fields)\n", $t, $layouts[$t]->size, $layouts[$t]->align, count($layouts[$t]->fields));
$max=0; foreach ($layouts as $l) $max=max($max,$l->align); echo "max alignment: $max\n";
