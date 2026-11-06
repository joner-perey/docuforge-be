<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     *
     * Adds structured columns to `repositories` for:
     * - `detected_stack`: Detected frameworks, project types, and ecosystem signals.
     * - `source_inventory`: Categorized file inventory, extraction metrics, and SHA-indexed extracted source code.
     * - `ai_analysis`: Cached staged AI & static code analysis results (architecture, schema, APIs, workflows).
     */
    public function up(): void
    {
        Schema::table('repositories', function (Blueprint $table) {
            $table->json('detected_stack')->nullable()->after('structure');
            $table->json('source_inventory')->nullable()->after('deep_context');
            $table->json('ai_analysis')->nullable()->after('source_inventory');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('repositories', function (Blueprint $table) {
            $table->dropColumn(['detected_stack', 'source_inventory', 'ai_analysis']);
        });
    }
};

