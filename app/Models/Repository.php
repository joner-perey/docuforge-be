<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

#[Fillable([
    'user_id',
    'github_id',
    'owner',
    'name',
    'full_name',
    'description',
    'html_url',
    'homepage',
    'visibility',
    'default_branch',
    'primary_language',
    'topics',
    'is_fork',
    'is_archived',
    'size_kb',
    'stars_count',
    'forks_count',
    'open_issues_count',
    'watchers_count',
    'owner_avatar_url',
    'owner_html_url',
    'owner_type',
    'license_key',
    'license_name',
    'license_spdx_id',
    'languages',
    'structure',
    'detected_stack',
    'deep_context',
    'source_inventory',
    'ai_analysis',
    'github_created_at',
    'github_updated_at',
    'github_pushed_at',
    'last_synced_at',
])]
class Repository extends Model
{
    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'github_id' => 'integer',
            'topics' => 'array',
            'is_fork' => 'boolean',
            'is_archived' => 'boolean',
            'size_kb' => 'integer',
            'stars_count' => 'integer',
            'forks_count' => 'integer',
            'open_issues_count' => 'integer',
            'watchers_count' => 'integer',
            'languages' => 'array',
            'structure' => 'array',
            'detected_stack' => 'array',
            'deep_context' => 'array',
            'source_inventory' => 'array',
            'ai_analysis' => 'array',
            'github_created_at' => 'datetime',
            'github_updated_at' => 'datetime',
            'github_pushed_at' => 'datetime',
            'last_synced_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * @return HasMany<GeneratedDocument, $this>
     */
    public function documents(): HasMany
    {
        return $this->hasMany(GeneratedDocument::class);
    }

    /**
     * Transform the stored model into the normalized inspection payload structure.
     *
     * @return array<string, mixed>
     */
    public function toApiPayload(bool $includeDeepContext = true): array
    {
        $payload = [
            'id' => $this->id,
            'repository' => [
                'id' => $this->github_id,
                'name' => $this->name,
                'full_name' => $this->full_name,
                'description' => $this->description,
                'html_url' => $this->html_url,
                'homepage' => $this->homepage,
                'visibility' => $this->visibility,
                'default_branch' => $this->default_branch,
                'primary_language' => $this->primary_language,
                'topics' => $this->topics ?? [],
                'is_fork' => $this->is_fork,
                'is_archived' => $this->is_archived,
                'size_kb' => $this->size_kb,
                'stats' => [
                    'stars' => $this->stars_count,
                    'forks' => $this->forks_count,
                    'open_issues' => $this->open_issues_count,
                    'watchers' => $this->watchers_count,
                ],
                'owner' => [
                    'login' => $this->owner,
                    'avatar_url' => $this->owner_avatar_url,
                    'html_url' => $this->owner_html_url ?? "https://github.com/{$this->owner}",
                    'type' => $this->owner_type,
                ],
                'license' => $this->license_name ? [
                    'key' => $this->license_key,
                    'name' => $this->license_name,
                    'spdx_id' => $this->license_spdx_id,
                ] : null,
                'timestamps' => [
                    'created_at' => $this->github_created_at?->toIso8601String(),
                    'updated_at' => $this->github_updated_at?->toIso8601String(),
                    'pushed_at' => $this->github_pushed_at?->toIso8601String(),
                ],
            ],
            'languages' => $this->languages ?? [
                'total_bytes' => 0,
                'breakdown' => [],
            ],
            'structure' => $this->structure ?? [
                'has_readme' => false,
                'detected_key_files' => [],
                'counts' => ['files' => 0, 'directories' => 0, 'total' => 0],
                'entries' => [],
            ],
            'detected_stack' => $this->detected_stack,
            'inspected_at' => ($this->last_synced_at ?? $this->updated_at ?? Carbon::now())->toIso8601String(),
            'last_synced_at' => $this->last_synced_at?->toIso8601String(),
            'created_at' => $this->created_at?->toIso8601String(),
        ];

        if ($includeDeepContext) {
            $payload['deep_context'] = $this->deep_context;
            $payload['source_inventory'] = $this->source_inventory;
            $payload['ai_analysis'] = $this->ai_analysis;
        }

        return $payload;
    }
}
