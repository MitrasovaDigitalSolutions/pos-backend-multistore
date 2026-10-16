<?php

use Illuminate\Support\Facades\Route;

Route::get('/', function () {
    return view('welcome');
});

Route::view('/docs', 'swagger')->name('docs.swagger');

Route::get('/docs/openapi.json', function () {
    // ponytail: merge split domain files at runtime so /docs stays a single URL for Swagger UI
    $base = base_path('openapi');
    $index = json_decode(file_get_contents("$base/index.json"), true, flags: JSON_THROW_ON_ERROR);
    $schemas = json_decode(file_get_contents("$base/schemas.json"), true, flags: JSON_THROW_ON_ERROR);

    $paths = [];
    foreach (glob("$base/paths/*.json") as $file) {
        $domain = json_decode(file_get_contents($file), true, flags: JSON_THROW_ON_ERROR);
        $paths = array_merge($paths, $domain);
    }

    $index['paths'] = $paths;
    $index['components']['schemas'] = $schemas;

    return response()->json($index);
})->name('docs.openapi');

Route::get('/login', function () {
    return response()->json([
        'message' => 'Unauthenticated.'
    ], 401);
})->name('login');

Route::get('/storage/{path}', function (string $path) {
    if (!\Illuminate\Support\Facades\Storage::disk('public')->exists($path)) {
        abort(404);
    }
    return \Illuminate\Support\Facades\Storage::disk('public')->response($path);
})->where('path', '.*')->name('public.storage');


