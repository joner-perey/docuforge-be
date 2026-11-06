<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable([
    'user_id',
    'repository_id',
    'title',
    'doc_type',
    'custom_instructions',
    'generation_profile',
    'content',
    'ai_provider',
    'ai_model',
    'generation_time_ms',
    'file_path',
    'quality_validation',
])]
class GeneratedDocument extends Model
{
    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'user_id' => 'integer',
            'repository_id' => 'integer',
            'generation_time_ms' => 'integer',
            'generation_profile' => 'array',
            'quality_validation' => 'array',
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
     * @return BelongsTo<Repository, $this>
     */
    public function repository(): BelongsTo
    {
        return $this->belongsTo(Repository::class);
    }

    /**
     * Transform the document into a consistent API payload.
     *
     * @return array<string, mixed>
     */
    public function toApiPayload(): array
    {
        return [
            'id' => $this->id,
            'repository_id' => $this->repository_id,
            'repository_full_name' => $this->repository?->full_name,
            'repository_html_url' => $this->repository?->html_url,
            'title' => $this->title,
            'doc_type' => $this->doc_type,
            'custom_instructions' => $this->custom_instructions,
            'generation_profile' => $this->generation_profile,
            'content' => $this->content,
            'ai_provider' => $this->ai_provider,
            'ai_model' => $this->ai_model,
            'generation_time_ms' => $this->generation_time_ms,
            'file_path' => $this->file_path,
            'quality_validation' => $this->quality_validation,
            'created_at' => $this->created_at?->toIso8601String(),
            'updated_at' => $this->updated_at?->toIso8601String(),
        ];
    }
}
