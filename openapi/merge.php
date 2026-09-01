<?php

$outDir = __DIR__;
$index = json_decode(file_get_contents("$outDir/index.json"), true);
$schemas = json_decode(file_get_contents("$outDir/schemas.json"), true);
$index['components']['schemas'] = $schemas;

$paths = [];
foreach (glob("$outDir/paths/*.json") as $file) {
    $domainPaths = json_decode(file_get_contents($file), true);
    if ($domainPaths) {
        $paths = array_merge($paths, $domainPaths);
    }
}
$index['paths'] = $paths;

file_put_contents(
    __DIR__ . '/../public/openapi.json',
    json_encode($index, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n"
);

echo "Merged " . count($paths) . " paths into public/openapi.json\n";
