<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Traits\ApiResponse;
use App\Services\AI\DocumentationGeneratorService;
use App\Services\AI\DocumentationTemplateService;
use Illuminate\Http\JsonResponse;

class SystemStatusController extends Controller
{
    use ApiResponse;

    /**
     * Return safe, non-sensitive backend configuration status for the Settings page.
     */
    public function status(): JsonResponse
    {
        $githubToken = trim((string) config('services.github.token', ''));
        $openRouterKey = trim((string) config('services.openrouter.api_key', ''));
        $openRouterModel = trim((string) config('services.openrouter.model', 'google/gemini-2.0-flash-001'));

        return $this->successResponse(
            data: [
                'app_name' => config('app.name', 'DocuForgeAI'),
                'environment' => config('app.env', 'local'),
                'database_driver' => config('database.default', 'mysql'),
                'github' => [
                    'api_url' => config('services.github.api_url', 'https://api.github.com'),
                    'token_configured' => $githubToken !== '',
                    'rate_limit_tier' => $githubToken !== '' ? 'Authenticated (5,000 req/hr)' : 'Unauthenticated (60 req/hr)',
                ],
                'ai' => [
                    'provider' => 'OpenRouter',
                    'api_url' => config('services.openrouter.api_url', 'https://openrouter.ai/api/v1'),
                    'api_key_configured' => $openRouterKey !== '',
                    'default_model' => $openRouterModel,
                    'active_engine' => $openRouterKey !== ''
                        ? "OpenRouter ({$openRouterModel})"
                        : 'DocuForge Smart Context Synthesizer (Fallback active until OPENROUTER_API_KEY is set)',
                    'supported_doc_types' => DocumentationGeneratorService::DOC_TYPES,
                    'supported_profiles' => [
                        'audiences' => DocumentationTemplateService::PROFILE_AUDIENCES,
                        'depths' => DocumentationTemplateService::PROFILE_DEPTHS,
                        'styles' => DocumentationTemplateService::PROFILE_STYLES,
                    ],
                ],
            ],
            message: 'System configuration status retrieved.',
        );
    }
}

