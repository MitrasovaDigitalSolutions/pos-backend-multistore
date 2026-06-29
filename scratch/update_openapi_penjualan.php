<?php

$filePath = 'g:/work/Random/pos-app/backend/public/openapi.json';
if (!file_exists($filePath)) {
    die("Error: openapi.json not found at $filePath\n");
}

$json = json_decode(file_get_contents($filePath), true);

$commonParams = [
    [
        "name" => "from",
        "in" => "query",
        "required" => false,
        "schema" => ["type" => "string", "format" => "date"],
        "description" => "Start date (YYYY-MM-DD)"
    ],
    [
        "name" => "to",
        "in" => "query",
        "required" => false,
        "schema" => ["type" => "string", "format" => "date"],
        "description" => "End date (YYYY-MM-DD)"
    ]
];

$penjualanParams = array_merge($commonParams, [
    [
        "name" => "include_items",
        "in" => "query",
        "required" => false,
        "schema" => [
            "type" => "boolean",
            "default" => true
        ],
        "description" => "Whether to include list of products in each sale"
    ],
    [
        "name" => "include_payments",
        "in" => "query",
        "required" => false,
        "schema" => [
            "type" => "boolean",
            "default" => true
        ],
        "description" => "Whether to include list of payment history in each sale"
    ]
]);

$printParams = array_merge($commonParams, [
    [
        "name" => "paper_size",
        "in" => "query",
        "required" => false,
        "schema" => ["type" => "string", "enum" => ["A4", "Letter", "F4"]],
        "description" => "Paper size format"
    ],
    [
        "name" => "orientation",
        "in" => "query",
        "required" => false,
        "schema" => ["type" => "string", "enum" => ["portrait", "landscape"]],
        "description" => "Layout orientation"
    ],
    [
        "name" => "include_items",
        "in" => "query",
        "required" => false,
        "schema" => [
            "type" => "boolean",
            "default" => true
        ],
        "description" => "Whether to include list of products in each sale"
    ],
    [
        "name" => "include_payments",
        "in" => "query",
        "required" => false,
        "schema" => [
            "type" => "boolean",
            "default" => true
        ],
        "description" => "Whether to include list of payment history in each sale"
    ]
]);

// 1. JSON Endpoint /api/v1/reports/penjualan
$json['paths']['/api/v1/reports/penjualan'] = [
    "get" => [
        "tags" => ["Reports"],
        "summary" => "Get Penjualan Report Data",
        "description" => "Returns JSON data listing sales invoice details.",
        "security" => [["BearerAuth" => []]],
        "parameters" => $penjualanParams,
        "responses" => [
            "200" => [
                "description" => "Success",
                "content" => [
                    "application/json" => [
                        "schema" => [
                            "type" => "object",
                            "properties" => [
                                "status" => [
                                    "type" => "string",
                                    "example" => "success"
                                ],
                                "message" => [
                                    "type" => "string",
                                    "example" => "Data penjualan berhasil diambil."
                                ],
                                "data" => [
                                    "type" => "object",
                                    "properties" => [
                                        "from" => ["type" => "string", "format" => "date", "example" => "2026-05-20"],
                                        "to" => ["type" => "string", "format" => "date", "example" => "2026-06-19"],
                                        "sales" => [
                                            "type" => "array",
                                            "items" => [
                                                "type" => "object",
                                                "properties" => [
                                                    "no" => ["type" => "integer", "example" => 1],
                                                    "tanggal" => ["type" => "string", "example" => "19/06/2026"],
                                                    "tanggal_raw" => ["type" => "string", "format" => "date", "example" => "2026-06-19"],
                                                    "no_faktur" => ["type" => "string", "example" => "TRX-202606190001"],
                                                    "supplier" => ["type" => "string", "example" => "Umum"],
                                                    "operator" => ["type" => "string", "example" => "Admin POS"],
                                                    "pembayaran" => ["type" => "string", "example" => "LUNAS"],
                                                    "jumlah" => ["type" => "integer", "example" => 15000],
                                                    "retur" => ["type" => "integer", "example" => 0],
                                                    "total_net" => ["type" => "integer", "example" => 15000],
                                                    "hutang" => ["type" => "integer", "example" => 0],
                                                    "daftar_barang" => [
                                                        "type" => "array",
                                                        "items" => [
                                                            "type" => "object",
                                                            "properties" => [
                                                                "nama_barang" => ["type" => "string", "example" => "BAN DALAM ASPIRA 60014"],
                                                                "satuan" => ["type" => "string", "example" => "PCS"],
                                                                "qty_beli" => ["type" => "integer", "example" => 1],
                                                                "qty_retur" => ["type" => "integer", "example" => 0],
                                                                "net_qty" => ["type" => "integer", "example" => 1],
                                                                "harga_beli" => ["type" => "integer", "example" => 15000],
                                                                "subtotal_net" => ["type" => "integer", "example" => 15000]
                                                            ]
                                                        ]
                                                    ],
                                                    "riwayat_pembayaran" => [
                                                        "type" => "object",
                                                        "properties" => [
                                                            "history" => [
                                                                "type" => "array",
                                                                "items" => [
                                                                    "type" => "object",
                                                                    "properties" => [
                                                                        "tanggal" => ["type" => "string", "example" => "19/06/2026"],
                                                                        "no_pembayaran_ref" => ["type" => "string", "example" => "TRX-202606190001"],
                                                                        "metode_akun" => ["type" => "string", "example" => "CASH"],
                                                                        "keterangan" => ["type" => "string", "example" => "Pembayaran Tunai"],
                                                                        "jumlah_bayar" => ["type" => "integer", "example" => 15000]
                                                                    ]
                                                                ]
                                                            ],
                                                            "total_dibayar_kotor" => ["type" => "integer", "example" => 15000],
                                                            "pengembalian_dana_refund" => ["type" => "integer", "example" => 0],
                                                            "total_dibayar_bersih" => ["type" => "integer", "example" => 15000],
                                                            "sisa_hutang" => ["type" => "integer", "example" => 0]
                                                        ]
                                                    ]
                                                ]
                                            ]
                                        ],
                                        "receivings" => [
                                            "type" => "array",
                                            "description" => "Alias for sales array to keep frontend components compatible",
                                            "items" => [
                                                "type" => "object"
                                            ]
                                        ],
                                        "total_amount" => ["type" => "integer", "example" => 15000],
                                        "total_retur" => ["type" => "integer", "example" => 0],
                                        "total_net" => ["type" => "integer", "example" => 15000],
                                        "total_hutang" => ["type" => "integer", "example" => 0],
                                        "include_items" => ["type" => "boolean", "example" => true],
                                        "include_payments" => ["type" => "boolean", "example" => true]
                                    ]
                                ]
                            ]
                        ]
                    ]
                ]
            ]
        ]
    ]
];

// 2. Print PDF Endpoint /api/v1/reports/print/penjualan
$json['paths']['/api/v1/reports/print/penjualan'] = [
    "get" => [
        "tags" => ["Reports"],
        "summary" => "Print Penjualan Report",
        "description" => "Returns a print-ready HTML / streamed PDF layout listing sales invoice details.",
        "security" => [["BearerAuth" => []]],
        "parameters" => $printParams,
        "responses" => [
            "200" => [
                "description" => "PDF streamed successfully.",
                "content" => ["application/pdf" => ["schema" => ["type" => "string"]]]
            ]
        ]
    ]
];

file_put_contents($filePath, json_encode($json, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
echo "Successfully updated openapi.json with /api/v1/reports/penjualan endpoints!\n";
