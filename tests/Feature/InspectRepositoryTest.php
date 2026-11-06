<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Http;

test('it inspects a valid public GitHub repository and returns normalized metadata and deep context', function () {
    Http::fake([
        'https://api.github.com/repos/laravel/framework' => Http::response([
            'id' => 1863329,
            'name' => 'framework',
            'full_name' => 'laravel/framework',
            'private' => false,
            'visibility' => 'public',
            'description' => 'The Laravel Framework.',
            'html_url' => 'https://github.com/laravel/framework',
            'homepage' => 'https://laravel.com',
            'default_branch' => '13.x',
            'language' => 'PHP',
            'topics' => ['framework', 'laravel', 'php'],
            'fork' => false,
            'archived' => false,
            'size' => 245000,
            'stargazers_count' => 33200,
            'forks_count' => 11200,
            'open_issues_count' => 45,
            'subscribers_count' => 980,
            'owner' => [
                'login' => 'laravel',
                'avatar_url' => 'https://avatars.githubusercontent.com/u/958072?v=4',
                'html_url' => 'https://github.com/laravel',
                'type' => 'Organization',
            ],
            'license' => [
                'key' => 'mit',
                'name' => 'MIT License',
                'spdx_id' => 'MIT',
            ],
            'created_at' => '2011-06-08T03:06:08Z',
            'updated_at' => '2026-11-04T12:00:00Z',
            'pushed_at' => '2026-11-04T15:30:00Z',
        ], 200),
        'https://api.github.com/repos/laravel/framework/languages' => Http::response([
            'PHP' => 95000,
            'Blade' => 5000,
        ], 200),
        'https://api.github.com/repos/laravel/framework/contents?*' => Http::response([
            [
                'name' => 'src',
                'path' => 'src',
                'type' => 'dir',
                'size' => 0,
                'html_url' => 'https://github.com/laravel/framework/tree/13.x/src',
            ],
            [
                'name' => 'composer.json',
                'path' => 'composer.json',
                'type' => 'file',
                'size' => 4820,
                'html_url' => 'https://github.com/laravel/framework/blob/13.x/composer.json',
            ],
            [
                'name' => 'README.md',
                'path' => 'README.md',
                'type' => 'file',
                'size' => 3100,
                'html_url' => 'https://github.com/laravel/framework/blob/13.x/README.md',
            ],
        ], 200),
        'https://api.github.com/repos/laravel/framework/git/trees/*' => Http::response([
            'sha' => 'abc123',
            'truncated' => false,
            'tree' => [
                ['path' => 'src', 'type' => 'tree'],
                ['path' => 'tests', 'type' => 'tree'],
                ['path' => 'composer.json', 'type' => 'blob', 'size' => 4820],
                ['path' => 'README.md', 'type' => 'blob', 'size' => 3100],
            ],
        ], 200),
        'https://api.github.com/repos/laravel/framework/contents/composer.json*' => Http::response([
            'name' => 'composer.json',
            'path' => 'composer.json',
            'type' => 'file',
            'size' => 42,
            'encoding' => 'base64',
            'content' => base64_encode('{"name":"laravel/framework"}'),
        ], 200),
        'https://api.github.com/repos/laravel/framework/contents/README.md*' => Http::response([
            'name' => 'README.md',
            'path' => 'README.md',
            'type' => 'file',
            'size' => 24,
            'encoding' => 'base64',
            'content' => base64_encode('# Laravel Framework'),
        ], 200),
    ]);

    $response = $this->postJson('/api/v1/repositories/inspect', [
        'url' => 'https://github.com/laravel/framework.git',
    ]);

    $response->assertOk()
        ->assertJsonPath('success', true)
        ->assertJsonPath('message', 'Repository inspected successfully.')
        ->assertJsonPath('data.repository.full_name', 'laravel/framework')
        ->assertJsonPath('data.repository.default_branch', '13.x')
        ->assertJsonPath('data.repository.stats.stars', 33200)
        ->assertJsonPath('data.languages.breakdown.0.name', 'PHP')
        ->assertJsonPath('data.languages.breakdown.0.percentage', 95)
        ->assertJsonPath('data.structure.has_readme', true)
        ->assertJsonPath('data.structure.counts.directories', 1)
        ->assertJsonPath('data.structure.counts.files', 2)
        ->assertJsonPath('data.deep_context.tree_summary.total_files', 2)
        ->assertJsonPath('data.deep_context.tree_summary.total_directories', 2)
        ->assertJsonPath('data.deep_context.decoded_files.0.name', 'composer.json')
        ->assertJsonPath('errors', null);
});

test('it rejects non-github or malformed repository URLs', function (string $invalidUrl) {
    $response = $this->postJson('/api/v1/repositories/inspect', [
        'url' => $invalidUrl,
    ]);

    $response->assertStatus(422)
        ->assertJsonPath('success', false)
        ->assertJsonStructure([
            'success',
            'message',
            'data',
            'errors' => ['url'],
        ]);
})->with([
    'empty string' => [''],
    'non-github domain' => ['https://gitlab.com/laravel/framework'],
    'missing repository segment' => ['https://github.com/laravel'],
    'reserved github path' => ['https://github.com/settings/profile'],
]);

test('it returns 404 when a GitHub repository does not exist or is private', function () {
    Http::fake([
        'https://api.github.com/repos/unknown-owner/missing-repo' => Http::response([
            'message' => 'Not Found',
        ], 404),
    ]);

    $response = $this->postJson('/api/v1/repositories/inspect', [
        'url' => 'https://github.com/unknown-owner/missing-repo',
    ]);

    $response->assertStatus(404)
        ->assertJsonPath('success', false)
        ->assertJsonPath('data', null);
});

test('it returns 429 when GitHub API rate limit is exceeded', function () {
    Http::fake([
        'https://api.github.com/repos/facebook/react' => Http::response([
            'message' => 'API rate limit exceeded',
        ], 403, [
            'X-RateLimit-Remaining' => '0',
        ]),
    ]);

    $response = $this->postJson('/api/v1/repositories/inspect', [
        'url' => 'https://github.com/facebook/react',
    ]);

    $response->assertStatus(429)
        ->assertJsonPath('success', false);
});
