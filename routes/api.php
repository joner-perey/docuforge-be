<?php

use App\Http\Controllers\Api\V1\AuthController;
use App\Http\Controllers\Api\V1\DocumentController;
use App\Http\Controllers\Api\V1\RepositoryController;
use App\Http\Controllers\Api\V1\SystemStatusController;
use Illuminate\Support\Facades\Route;

Route::prefix('v1')->group(function (): void {
    Route::get('/health', function () {
        return response()->json([
            'success' => true,
            'message' => 'DocuForgeAI API v1 is healthy.',
            'data' => [
                'status' => 'ok',
                'timestamp' => now()->toIso8601String(),
            ],
            'errors' => null,
        ]);
    })->name('api.v1.health');

    Route::get('/system/status', [SystemStatusController::class, 'status'])
        ->name('api.v1.system.status');

    // Authentication Endpoints
    Route::prefix('auth')->group(function (): void {
        Route::post('/register', [AuthController::class, 'register'])
            ->name('api.v1.auth.register');
        Route::post('/login', [AuthController::class, 'login'])
            ->name('api.v1.auth.login');

        Route::middleware('auth:sanctum')->group(function (): void {
            Route::get('/me', [AuthController::class, 'me'])
                ->name('api.v1.auth.me');
            Route::post('/logout', [AuthController::class, 'logout'])
                ->name('api.v1.auth.logout');
        });
    });

    // Public / Instant Repository Inspection & File Preview
    Route::post('/repositories/inspect', [RepositoryController::class, 'inspect'])
        ->name('api.v1.repositories.inspect');
    Route::post('/repositories/file-preview', [RepositoryController::class, 'previewFileByUrl'])
        ->name('api.v1.repositories.file-preview');

    // Authenticated User, Saved Repositories & AI Documentation Studio
    Route::middleware('auth:sanctum')->group(function (): void {
        Route::get('/user', [AuthController::class, 'me'])
            ->name('api.v1.user');

        // Saved Repositories
        Route::get('/repositories', [RepositoryController::class, 'index'])
            ->name('api.v1.repositories.index');
        Route::post('/repositories', [RepositoryController::class, 'store'])
            ->name('api.v1.repositories.store');
        Route::get('/repositories/{repository}', [RepositoryController::class, 'show'])
            ->name('api.v1.repositories.show');
        Route::post('/repositories/{repository}/sync', [RepositoryController::class, 'sync'])
            ->name('api.v1.repositories.sync');
        Route::get('/repositories/{repository}/file', [RepositoryController::class, 'file'])
            ->name('api.v1.repositories.file');
        Route::delete('/repositories/{repository}', [RepositoryController::class, 'destroy'])
            ->name('api.v1.repositories.destroy');

        // AI Documentation Studio & Exports
        Route::get('/documents', [DocumentController::class, 'index'])
            ->name('api.v1.documents.index');
        Route::post('/repositories/{repository}/documents/generate', [DocumentController::class, 'generate'])
            ->name('api.v1.documents.generate');
        Route::get('/documents/{document}', [DocumentController::class, 'show'])
            ->name('api.v1.documents.show');
        Route::put('/documents/{document}', [DocumentController::class, 'update'])
            ->name('api.v1.documents.update');
        Route::get('/documents/{document}/download', [DocumentController::class, 'download'])
            ->name('api.v1.documents.download');
        Route::delete('/documents/{document}', [DocumentController::class, 'destroy'])
            ->name('api.v1.documents.destroy');
    });
});
