<?php

$filePath = 'g:/work/Random/pos-app/backend/public/openapi.json';
if (!file_exists($filePath)) {
    die("Error: openapi.json not found at $filePath\n");
}

$json = json_decode(file_get_contents($filePath), true);

$sortingParams = [
    [
        "name" => "sort_by",
        "in" => "query",
        "required" => false,
        "schema" => [
            "type" => "string"
        ],
        "description" => "Field to sort the records by (e.g. date, amount, transaction number)."
    ],
    [
        "name" => "sort_order",
        "in" => "query",
        "required" => false,
        "schema" => [
            "type" => "string",
            "enum" => ["asc", "desc"],
            "default" => "asc"
        ],
        "description" => "Sorting order: asc (ascending) or desc (descending)."
    ]
];

$pathsToUpdate = [
    '/api/v1/reports/penjualan',
    '/api/v1/reports/pembelian',
    '/api/v1/reports/pengeluaran'
];

foreach ($pathsToUpdate as $path) {
    if (isset($json['paths'][$path]['get']['parameters'])) {
        $json['paths'][$path]['get']['parameters'] = array_merge(
            $json['paths'][$path]['get']['parameters'],
            $sortingParams
        );
    }
}

file_put_contents($filePath, json_encode($json, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
echo "Successfully updated openapi.json with sorting parameters!\n";
