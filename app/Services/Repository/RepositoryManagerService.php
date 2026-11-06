<?php

declare(strict_types=1);

namespace App\Services\Repository;

use App\Http\Requests\InspectRepositoryRequest;
use App\Models\Repository;
use App\Models\User;
use App\Services\GitHub\GitHubRepositoryService;
use Illuminate\Support\Carbon;

class RepositoryManagerService
{
    public function __construct(
        private readonly GitHubRepositoryService $gitHubRepositoryService,
    ) {}

    /**
     * List all saved repositories for the given user.
     *
     * @return array<int, array<string, mixed>>
     */
    public function listForUser(User $user, ?string $search = null): array
    {
        $query = $user->repositories()->orderByDesc('last_synced_at')->orderByDesc('id');

        if ($search !== null && trim($search) !== '') {
            $term = '%'.trim($search).'%';
            $query->where(function ($q) use ($term): void {
                $q->where('full_name', 'like', $term)
                    ->orWhere('description', 'like', $term)
                    ->orWhere('primary_language', 'like', $term);
            });
        }

        return $query
            ->get()
            ->map(fn (Repository $repo) => $repo->toApiPayload(includeDeepContext: false))
            ->all();
    }

    /**
     * Inspect a repository URL with deep context and persist it to MySQL for the given user.
     * Reuses existing extracted files by SHA if the repository was previously saved.
     */
    public function saveFromUrl(User $user, string $url): Repository
    {
        $existingFiles = [];
        $coords = InspectRepositoryRequest::extractOwnerAndRepo($url);
        if ($coords !== null) {
            $existingRepo = $user->repositories()
                ->whereRaw('LOWER(full_name) = ?', [strtolower("{$coords['owner']}/{$coords['repo']}")])
                ->first();

            if ($existingRepo !== null && is_array($existingRepo->source_inventory['extracted_files'] ?? null)) {
                $existingFiles = $existingRepo->source_inventory['extracted_files'];
            }
        }

        $inspection = $this->gitHubRepositoryService->inspectByUrl(
            $url,
            includeDeepContext: true,
            existingExtractedFiles: $existingFiles
        );

        return $this->upsertFromInspection($user, $inspection);
    }

    /**
     * Re-sync an existing saved repository with GitHub (including deep context),
     * reusing unchanged source files via SHA comparison.
     */
    public function syncRepository(Repository $repository): Repository
    {
        $existingFiles = is_array($repository->source_inventory['extracted_files'] ?? null)
            ? $repository->source_inventory['extracted_files']
            : [];

        $inspection = $this->gitHubRepositoryService->inspectRepository(
            $repository->owner,
            $repository->name,
            includeDeepContext: true,
            existingExtractedFiles: $existingFiles
        );

        /** @var User $user */
        $user = $repository->user;

        return $this->upsertFromInspection($user, $inspection);
    }

    /**
     * Upsert the Repository model from a normalized GitHub inspection payload.
     *
     * @param  array<string, mixed>  $inspection
     */
    private function upsertFromInspection(User $user, array $inspection): Repository
    {
        /** @var array<string, mixed> $repoMeta */
        $repoMeta = $inspection['repository'];
        /** @var array<string, int> $stats */
        $stats = $repoMeta['stats'] ?? [];
        /** @var array<string, mixed> $owner */
        $owner = $repoMeta['owner'] ?? [];
        /** @var array<string, mixed>|null $license */
        $license = $repoMeta['license'] ?? null;
        /** @var array<string, string|null> $timestamps */
        $timestamps = $repoMeta['timestamps'] ?? [];
        /** @var array<string, mixed>|null $deepContext */
        $deepContext = is_array($inspection['deep_context'] ?? null) ? $inspection['deep_context'] : null;

        return Repository::updateOrCreate(
            [
                'user_id' => $user->id,
                'full_name' => (string) $repoMeta['full_name'],
            ],
            [
                'github_id' => $repoMeta['id'] ?? null,
                'owner' => (string) ($owner['login'] ?? explode('/', (string) $repoMeta['full_name'])[0]),
                'name' => (string) $repoMeta['name'],
                'description' => $repoMeta['description'] ?? null,
                'html_url' => (string) $repoMeta['html_url'],
                'homepage' => $repoMeta['homepage'] ?? null,
                'visibility' => (string) ($repoMeta['visibility'] ?? 'public'),
                'default_branch' => (string) ($repoMeta['default_branch'] ?? 'main'),
                'primary_language' => $repoMeta['primary_language'] ?? null,
                'topics' => $repoMeta['topics'] ?? [],
                'is_fork' => (bool) ($repoMeta['is_fork'] ?? false),
                'is_archived' => (bool) ($repoMeta['is_archived'] ?? false),
                'size_kb' => (int) ($repoMeta['size_kb'] ?? 0),
                'stars_count' => (int) ($stats['stars'] ?? 0),
                'forks_count' => (int) ($stats['forks'] ?? 0),
                'open_issues_count' => (int) ($stats['open_issues'] ?? 0),
                'watchers_count' => (int) ($stats['watchers'] ?? 0),
                'owner_avatar_url' => $owner['avatar_url'] ?? null,
                'owner_html_url' => $owner['html_url'] ?? null,
                'owner_type' => (string) ($owner['type'] ?? 'User'),
                'license_key' => $license['key'] ?? null,
                'license_name' => $license['name'] ?? null,
                'license_spdx_id' => $license['spdx_id'] ?? null,
                'languages' => $inspection['languages'] ?? null,
                'structure' => $inspection['structure'] ?? null,
                'deep_context' => $deepContext,
                'detected_stack' => $inspection['detected_stack'] ?? ($deepContext['detected_stack'] ?? null),
                'source_inventory' => $inspection['source_inventory'] ?? ($deepContext['source_inventory'] ?? null),
                'ai_analysis' => $inspection['ai_analysis'] ?? ($deepContext['ai_analysis'] ?? null),
                'github_created_at' => isset($timestamps['created_at']) ? Carbon::parse($timestamps['created_at']) : null,
                'github_updated_at' => isset($timestamps['updated_at']) ? Carbon::parse($timestamps['updated_at']) : null,
                'github_pushed_at' => isset($timestamps['pushed_at']) ? Carbon::parse($timestamps['pushed_at']) : null,
                'last_synced_at' => Carbon::now(),
            ]
        );
    }
}
