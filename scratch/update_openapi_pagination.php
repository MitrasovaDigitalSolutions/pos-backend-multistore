<?php

$filePath = 'g:/work/Random/pos-app/backend/public/openapi.json';
if (!file_exists($filePath)) {
    die("Error: openapi.json not found at $filePath\n");
}

$json = json_decode(file_get_contents($filePath), true);

$paginationParams = [
    [
        "name" => "per_page",
        "in" => "query",
        "required" => false,
        "schema" => [
            "type" => "integer",
            "default" => 15
        ],
        "description" => "Number of items per page. If omitted, pagination is disabled and the full list is returned for backward compatibility."
    ],
    [
        "name" => "page",
        "in" => "query",
        "required" => false,
        "schema" => [
            "type" => "integer",
            "default" => 1
        ],
        "description" => "Page number to retrieve."
    ]
];

$pathsToUpdate = [
    '/api/v1/reports/penjualan',
    '/api/v1/reports/pembelian',
    '/api/v1/reports/pengeluaran'
];

foreach ($pathsToUpdate as $path) {
    if (isset($json['paths'][$path]['get']['parameters'])) {
        // Merge existing params with pagination params
        $json['paths'][$path]['get']['parameters'] = array_merge(
            $json['paths'][$path]['get']['parameters'],
            $paginationParams
        );
    }
}

file_put_contents($filePath, json_encode($json, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
echo "Successfully updated openapi.json with pagination parameters!\n";
