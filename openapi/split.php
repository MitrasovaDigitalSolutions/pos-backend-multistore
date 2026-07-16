<?php

/**
 * Splits public/openapi.json into per-domain files under openapi/.
 * Run: php openapi/split.php
 * Re-run anytime the source spec is regenerated.
 */

$src = __DIR__ . '/../public/openapi.json';
$spec = json_decode(file_get_contents($src), true);

if (!$spec || !isset($spec['paths'])) {
    fwrite(STDERR, "Cannot read openapi.json\n");
    exit(1);
}

$outDir = __DIR__;
$pathsDir = $outDir . '/paths';
if (!is_dir($pathsDir)) mkdir($pathsDir, 0755, true);

// --- Group paths by first tag ---
$domainPaths = [];
foreach ($spec['paths'] as $path => $methods) {
    $tag = null;
    foreach ($methods as $method => $op) {
        if (is_array($op) && isset($op['tags'][0])) {
            $tag = $op['tags'][0];
            break;
        }
    }
    if (!$tag) $tag = 'Misc';
    $key = slug($tag);
    $domainPaths[$key][$path] = $methods;
}

// --- Write per-domain path files ---
$count = 0;
foreach ($domainPaths as $key => $paths) {
    file_put_contents(
        "$pathsDir/{$key}.json",
        json_encode($paths, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n"
    );
    $count++;
}
fwrite(STDOUT, "Wrote $count domain path files to openapi/paths/\n");

// --- Write index.json (meta + shared components, no paths/schemas) ---
$index = [
    'openapi' => $spec['openapi'],
    'info' => $spec['info'],
    'servers' => $spec['servers'],
    'tags' => $spec['tags'],
    'components' => [
        'securitySchemes' => $spec['components']['securitySchemes'] ?? [],
        'parameters' => $spec['components']['parameters'] ?? [],
        'responses' => $spec['components']['responses'] ?? [],
    ],
];
file_put_contents(
    "$outDir/index.json",
    json_encode($index, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n"
);
fwrite(STDOUT, "Wrote openapi/index.json\n");

// --- Write schemas.json (all component schemas) ---
$schemas = $spec['components']['schemas'] ?? [];
file_put_contents(
    "$outDir/schemas.json",
    json_encode($schemas, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n"
);
fwrite(STDOUT, "Wrote openapi/schemas.json (" . count($schemas) . " schemas)\n");

// --- Summary ---
fwrite(STDOUT, "\nDomain files:\n");
foreach ($domainPaths as $key => $paths) {
    fwrite(STDOUT, "  $key.json — " . count($paths) . " paths\n");
}

function slug(string $tag): string
{
    $s = strtolower($tag);
    $s = preg_replace('/[^a-z0-9]+/', '-', $s);
    return trim($s, '-');
}