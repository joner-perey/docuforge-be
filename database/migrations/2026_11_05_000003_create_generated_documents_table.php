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
        Schema::create('generated_documents', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('repository_id')->constrained()->cascadeOnDelete();
            $table->string('title');
            $table->string('doc_type')->default('readme');
            $table->text('custom_instructions')->nullable();
            $table->longText('content');
            $table->string('ai_provider')->default('openrouter');
            $table->string('ai_model');
            $table->unsignedInteger('generation_time_ms')->default(0);
            $table->string('file_path')->nullable();
            $table->timestamps();

            $table->index(['user_id', 'created_at']);
            $table->index(['repository_id', 'doc_type']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('generated_documents');
    }
};

