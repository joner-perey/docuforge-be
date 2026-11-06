<?php

use Illuminate\Support\Facades\Route;

Route::get('/', function () {
    return response()->json([
        'success' => true,
        'message' => 'DocuForgeAI API is running.',
        'data' => [
            'service' => config('app.name', 'DocuForgeAI'),
            'version' => 'v1',
            'status' => 'operational',
        ],
        'errors' => null,
    ]);
})->name('home');
