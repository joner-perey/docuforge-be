<?php

declare(strict_types=1);

use App\Models\Repository;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;

uses(RefreshDatabase::class);

function createSampleSavedRepository(User $user): Repository
{
    return Repository::create([
        'user_id' => $user->id,
        'github_id' => 12345,
        'owner' => 'joner-student-acc',
        'name' => 'mir4-timings-beta',
        'full_name' => 'joner-student-acc/mir4-timings-beta',
        'description' => 'MIR4 Boss & Mystery Timings Tracker',
        'html_url' => 'https://github.com/joner-student-acc/mir4-timings-beta',
        'visibility' => 'public',
        'default_branch' => 'main',
        'primary_language' => 'TypeScript',
        'topics' => ['react', 'typescript'],
        'size_kb' => 284,
        'stars_count' => 3,
        'forks_count' => 1,
        'languages' => [
            'total_bytes' => 100000,
            'breakdown' => [
                ['name' => 'TypeScript', 'bytes' => 85000, 'percentage' => 85.0],
                ['name' => 'CSS', 'bytes' => 15000, 'percentage' => 15.0],
            ],
        ],
        'structure' => [
            'has_readme' => true,
            'detected_key_files' => [
                ['name' => 'package.json', 'path' => 'package.json', 'label' => 'Node.js / Package Manifest'],
            ],
            'counts' => ['files' => 2, 'directories' => 1, 'total' => 3],
            'entries' => [
                ['name' => 'src', 'path' => 'src', 'type' => 'dir', 'size' => 0, 'html_url' => null],
                ['name' => 'package.json', 'path' => 'package.json', 'type' => 'file', 'size' => 500, 'html_url' => null],
            ],
        ],
        'deep_context' => [
            'tree_summary' => [
                'total_files' => 12,
                'total_directories' => 4,
                'truncated_by_github' => false,
                'extensions' => [['extension' => '.tsx', 'count' => 8]],
                'architectural_directories' => [
                    ['path' => 'src', 'purpose' => 'Application Source Code'],
                ],
                'paths' => [
                    ['path' => 'src', 'type' => 'dir', 'size' => 0],
                    ['path' => 'package.json', 'type' => 'file', 'size' => 500],
                ],
            ],
            'decoded_files' => [
                [
                    'name' => 'package.json',
                    'path' => 'package.json',
                    'label' => 'Node.js / Package Manifest',
                    'size' => 120,
                    'truncated' => false,
                    'content' => '{"name":"mir4-timings-beta","scripts":{"dev":"vite","build":"vite build"},"dependencies":{"react":"^19.0.0"}}',
                ],
            ],
            'analyzed_at' => now()->toIso8601String(),
        ],
        'last_synced_at' => now(),
    ]);
}

test('it generates documentation using OpenRouter API, stores file on disk, and supports edit, download, and delete', function () {
    Storage::fake('local');

    config()->set('services.openrouter.api_key', 'sk-or-test-key');
    config()->set('services.openrouter.model', 'google/gemini-2.0-flash-001');

    Http::fake([
        'https://openrouter.ai/api/v1/chat/completions' => Http::response([
            'id' => 'gen-123',
            'choices' => [
                [
                    'message' => [
                        'role' => 'assistant',
                        'content' => "# mir4-timings-beta\n\nGenerated via OpenRouter AI.",
                    ],
                ],
            ],
        ], 200),
    ]);

    $user = User::factory()->create();
    $repository = createSampleSavedRepository($user);

    // 1. Generate documentation
    $genResponse = $this->actingAs($user, 'sanctum')
        ->postJson("/api/v1/repositories/{$repository->id}/documents/generate", [
            'doc_type' => 'readme',
            'custom_instructions' => 'Highlight React 19 and Vite.',
        ]);

    $genResponse->assertCreated()
        ->assertJsonPath('success', true)
        ->assertJsonPath('data.ai_provider', 'openrouter')
        ->assertJsonPath('data.ai_model', 'google/gemini-2.0-flash-001')
        ->assertJsonPath('data.doc_type', 'readme');

    $docId = $genResponse->json('data.id');
    $filePath = $genResponse->json('data.file_path');

    Storage::disk('local')->assertExists($filePath);

    // 2. List documents
    $this->actingAs($user, 'sanctum')
        ->getJson('/api/v1/documents')
        ->assertOk()
        ->assertJsonCount(1, 'data');

    // 3. Edit document content
    $updateResponse = $this->actingAs($user, 'sanctum')
        ->putJson("/api/v1/documents/{$docId}", [
            'title' => 'mir4-timings-beta — Updated README',
            'content' => "# Updated Title\n\nEdited in studio.",
        ]);

    $updateResponse->assertOk()
        ->assertJsonPath('data.title', 'mir4-timings-beta — Updated README')
        ->assertJsonPath('data.content', "# Updated Title\n\nEdited in studio.");

    // 4. Download .md file
    $downloadResponse = $this->actingAs($user, 'sanctum')
        ->get("/api/v1/documents/{$docId}/download");

    $downloadResponse->assertOk();
    expect($downloadResponse->streamedContent())->toBe("# Updated Title\n\nEdited in studio.");

    // 5. Delete document
    $this->actingAs($user, 'sanctum')
        ->deleteJson("/api/v1/documents/{$docId}")
        ->assertOk();

    Storage::disk('local')->assertMissing($filePath);
});

test('it synthesizes documentation using Smart Context Synthesizer when OPENROUTER_API_KEY is empty', function () {
    Storage::fake('local');
    config()->set('services.openrouter.api_key', '');

    $user = User::factory()->create();
    $repository = createSampleSavedRepository($user);

    $response = $this->actingAs($user, 'sanctum')
        ->postJson("/api/v1/repositories/{$repository->id}/documents/generate", [
            'doc_type' => 'architecture',
        ]);

    $response->assertCreated()
        ->assertJsonPath('data.ai_provider', 'smart-synthesizer')
        ->assertJsonPath('data.doc_type', 'architecture');

    expect($response->json('data.content'))->toContain('mir4-timings-beta — System Architecture');
});

test('system status endpoint returns non-sensitive configuration summary', function () {
    $this->getJson('/api/v1/system/status')
        ->assertOk()
        ->assertJsonPath('success', true)
        ->assertJsonStructure([
            'data' => [
                'app_name',
                'github' => ['token_configured', 'rate_limit_tier'],
                'ai' => ['provider', 'api_key_configured', 'default_model', 'active_engine'],
            ],
        ]);
});

