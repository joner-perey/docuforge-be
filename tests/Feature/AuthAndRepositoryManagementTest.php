<?php

declare(strict_types=1);

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;

uses(RefreshDatabase::class);

function fakeGitHubRepoInspection(): void
{
    Http::fake([
        'https://api.github.com/repos/joner-student-acc/mir4-timings-beta' => Http::response([
            'id' => 999111,
            'name' => 'mir4-timings-beta',
            'full_name' => 'joner-student-acc/mir4-timings-beta',
            'private' => false,
            'visibility' => 'public',
            'description' => 'MIR4 Boss & Mystery Timings Tracker',
            'html_url' => 'https://github.com/joner-student-acc/mir4-timings-beta',
            'homepage' => null,
            'default_branch' => 'main',
            'language' => 'TypeScript',
            'topics' => ['react', 'typescript'],
            'fork' => false,
            'archived' => false,
            'size' => 284,
            'stargazers_count' => 3,
            'forks_count' => 1,
            'open_issues_count' => 0,
            'subscribers_count' => 1,
            'owner' => [
                'login' => 'joner-student-acc',
                'avatar_url' => 'https://avatars.githubusercontent.com/u/1?v=4',
                'html_url' => 'https://github.com/joner-student-acc',
                'type' => 'User',
            ],
            'license' => [
                'key' => 'mit',
                'name' => 'MIT License',
                'spdx_id' => 'MIT',
            ],
            'created_at' => '2026-02-10T00:00:00Z',
            'updated_at' => '2026-09-03T00:00:00Z',
            'pushed_at' => '2026-09-03T00:00:00Z',
        ], 200),
        'https://api.github.com/repos/joner-student-acc/mir4-timings-beta/languages' => Http::response([
            'TypeScript' => 80000,
            'CSS' => 20000,
        ], 200),
        'https://api.github.com/repos/joner-student-acc/mir4-timings-beta/contents?*' => Http::response([
            [
                'name' => 'src',
                'path' => 'src',
                'type' => 'dir',
                'size' => 0,
                'html_url' => 'https://github.com/joner-student-acc/mir4-timings-beta/tree/main/src',
            ],
            [
                'name' => 'package.json',
                'path' => 'package.json',
                'type' => 'file',
                'size' => 640,
                'html_url' => 'https://github.com/joner-student-acc/mir4-timings-beta/blob/main/package.json',
            ],
            [
                'name' => 'README.md',
                'path' => 'README.md',
                'type' => 'file',
                'size' => 120,
                'html_url' => 'https://github.com/joner-student-acc/mir4-timings-beta/blob/main/README.md',
            ],
        ], 200),
        'https://api.github.com/repos/joner-student-acc/mir4-timings-beta/git/trees/*' => Http::response([
            'sha' => 'tree123',
            'truncated' => false,
            'tree' => [
                ['path' => 'src', 'type' => 'tree'],
                ['path' => 'src/App.tsx', 'type' => 'blob', 'size' => 1500],
                ['path' => 'package.json', 'type' => 'blob', 'size' => 640],
                ['path' => 'README.md', 'type' => 'blob', 'size' => 120],
            ],
        ], 200),
        'https://api.github.com/repos/joner-student-acc/mir4-timings-beta/contents/package.json*' => Http::response([
            'name' => 'package.json',
            'path' => 'package.json',
            'type' => 'file',
            'size' => 45,
            'encoding' => 'base64',
            'content' => base64_encode('{"name":"mir4-timings-beta","private":true}'),
        ], 200),
        'https://api.github.com/repos/joner-student-acc/mir4-timings-beta/contents/README.md*' => Http::response([
            'name' => 'README.md',
            'path' => 'README.md',
            'type' => 'file',
            'size' => 30,
            'encoding' => 'base64',
            'content' => base64_encode("# MIR4 Timings Beta\nWelcome!"),
        ], 200),
    ]);
}

test('user can register, login, fetch profile, and logout via Sanctum', function () {
    $registerResponse = $this->postJson('/api/v1/auth/register', [
        'name' => 'Joner Dev',
        'email' => 'joner@example.com',
        'password' => 'password123',
        'password_confirmation' => 'password123',
    ]);

    $registerResponse->assertCreated()
        ->assertJsonPath('success', true)
        ->assertJsonPath('data.user.email', 'joner@example.com')
        ->assertJsonStructure(['data' => ['user', 'token']]);

    $token = $registerResponse->json('data.token');

    $meResponse = $this->withHeader('Authorization', "Bearer {$token}")
        ->getJson('/api/v1/auth/me');

    $meResponse->assertOk()
        ->assertJsonPath('data.name', 'Joner Dev');

    $logoutResponse = $this->withHeader('Authorization', "Bearer {$token}")
        ->postJson('/api/v1/auth/logout');

    $logoutResponse->assertOk()
        ->assertJsonPath('success', true);
});

test('authenticated user can save, list, view, sync, preview file, and delete a repository', function () {
    fakeGitHubRepoInspection();

    $user = User::factory()->create();

    // Save repository
    $saveResponse = $this->actingAs($user, 'sanctum')
        ->postJson('/api/v1/repositories', [
            'url' => 'https://github.com/joner-student-acc/mir4-timings-beta',
        ]);

    $saveResponse->assertCreated()
        ->assertJsonPath('success', true)
        ->assertJsonPath('data.repository.full_name', 'joner-student-acc/mir4-timings-beta')
        ->assertJsonPath('data.deep_context.tree_summary.total_files', 3)
        ->assertJsonPath('data.deep_context.decoded_files.0.name', 'package.json');

    $repoId = $saveResponse->json('data.id');

    // List saved repositories
    $listResponse = $this->actingAs($user, 'sanctum')
        ->getJson('/api/v1/repositories');

    $listResponse->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.repository.full_name', 'joner-student-acc/mir4-timings-beta');

    // Show single repository
    $showResponse = $this->actingAs($user, 'sanctum')
        ->getJson("/api/v1/repositories/{$repoId}");

    $showResponse->assertOk()
        ->assertJsonPath('data.id', $repoId)
        ->assertJsonPath('data.deep_context.tree_summary.architectural_directories.0.path', 'src');

    // Preview single file content
    $fileResponse = $this->actingAs($user, 'sanctum')
        ->getJson("/api/v1/repositories/{$repoId}/file?path=README.md");

    $fileResponse->assertOk()
        ->assertJsonPath('data.name', 'README.md')
        ->assertJsonPath('data.content', "# MIR4 Timings Beta\nWelcome!");

    // Sync repository
    $syncResponse = $this->actingAs($user, 'sanctum')
        ->postJson("/api/v1/repositories/{$repoId}/sync");

    $syncResponse->assertOk()
        ->assertJsonPath('message', 'Repository synced with GitHub successfully.');

    // Delete repository
    $deleteResponse = $this->actingAs($user, 'sanctum')
        ->deleteJson("/api/v1/repositories/{$repoId}");

    $deleteResponse->assertOk()
        ->assertJsonPath('success', true);

    $this->assertDatabaseMissing('repositories', ['id' => $repoId]);
});

test('user cannot access or delete another users saved repository', function () {
    fakeGitHubRepoInspection();

    $owner = User::factory()->create();
    $intruder = User::factory()->create();

    $saveResponse = $this->actingAs($owner, 'sanctum')
        ->postJson('/api/v1/repositories', [
            'url' => 'https://github.com/joner-student-acc/mir4-timings-beta',
        ]);

    $repoId = $saveResponse->json('data.id');

    $this->actingAs($intruder, 'sanctum')
        ->getJson("/api/v1/repositories/{$repoId}")
        ->assertStatus(403);

    $this->actingAs($intruder, 'sanctum')
        ->deleteJson("/api/v1/repositories/{$repoId}")
        ->assertStatus(403);
});
