<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('repositories', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->unsignedBigInteger('github_id')->nullable();
            $table->string('owner');
            $table->string('name');
            $table->string('full_name');
            $table->text('description')->nullable();
            $table->string('html_url');
            $table->string('homepage')->nullable();
            $table->string('visibility')->default('public');
            $table->string('default_branch')->default('main');
            $table->string('primary_language')->nullable();
            $table->json('topics')->nullable();
            $table->boolean('is_fork')->default(false);
            $table->boolean('is_archived')->default(false);
            $table->unsignedInteger('size_kb')->default(0);
            $table->unsignedInteger('stars_count')->default(0);
            $table->unsignedInteger('forks_count')->default(0);
            $table->unsignedInteger('open_issues_count')->default(0);
            $table->unsignedInteger('watchers_count')->default(0);
            $table->string('owner_avatar_url')->nullable();
            $table->string('owner_html_url')->nullable();
            $table->string('owner_type')->default('User');
            $table->string('license_key')->nullable();
            $table->string('license_name')->nullable();
            $table->string('license_spdx_id')->nullable();
            $table->json('languages')->nullable();
            $table->json('structure')->nullable();
            $table->json('deep_context')->nullable();
            $table->timestamp('github_created_at')->nullable();
            $table->timestamp('github_updated_at')->nullable();
            $table->timestamp('github_pushed_at')->nullable();
            $table->timestamp('last_synced_at')->nullable();
            $table->timestamps();

            $table->unique(['user_id', 'full_name']);
            $table->index(['user_id', 'last_synced_at']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('repositories');
    }
};

