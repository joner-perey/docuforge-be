<?php

declare(strict_types=1);

use App\Models\Repository;
use App\Models\User;
use App\Services\AI\DocumentationGeneratorService;
use App\Services\AI\DocumentationQualityValidatorService;
use App\Services\AI\DocumentationTemplateService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;

uses(RefreshDatabase::class);

function createComprehensiveSavedRepository(User $user): Repository
{
    return Repository::create([
        'user_id' => $user->id,
        'github_id' => 98765,
        'owner' => 'acme-corp',
        'name' => 'billing-platform',
        'full_name' => 'acme-corp/billing-platform',
        'description' => 'Enterprise Billing and Invoicing Engine',
        'html_url' => 'https://github.com/acme-corp/billing-platform',
        'visibility' => 'public',
        'default_branch' => 'main',
        'primary_language' => 'PHP',
        'topics' => ['laravel', 'billing', 'api'],
        'size_kb' => 1240,
        'stars_count' => 88,
        'forks_count' => 12,
        'detected_stack' => [
            'project_type' => 'Laravel Application',
            'primary_language' => 'PHP',
            'frameworks' => ['Laravel'],
            'languages' => ['PHP'],
            'project_types' => ['Laravel Application'],
            'primary_ecosystems' => ['PHP'],
            'signals' => ['composer.json', 'routes/api.php'],
        ],
        'source_inventory' => [
            'stats' => [
                'total_tree_nodes' => 120,
                'total_blobs' => 85,
                'excluded_files' => 20,
                'eligible_files' => 65,
                'selected_for_extraction' => 20,
            ],
            'extraction_stats' => [
                'candidates_count' => 20,
                'extracted_count' => 20,
                'cached_hits' => 0,
                'api_requests' => 20,
                'skipped_count' => 0,
                'total_chars' => 45000,
                'rate_limited' => false,
            ],
            'categorized_inventory' => [],
            'extracted_files' => [
                [
                    'name' => 'composer.json',
                    'path' => 'composer.json',
                    'category' => 'manifest_and_config',
                    'role' => 'PHP / Composer Manifest',
                    'reason' => 'Package manifest',
                    'priority' => 98,
                    'size' => 450,
                    'sha' => 'sha-composer',
                    'truncated' => false,
                    'cached' => false,
                    'content' => '{"name":"acme-corp/billing-platform","scripts":{"test":"pest","lint":"pint"},"require":{"php":"^8.3","laravel/framework":"^13.0","stripe/stripe-php":"^16.0"}}',
                ],
                [
                    'name' => 'api.php',
                    'path' => 'routes/api.php',
                    'category' => 'api_and_routes',
                    'role' => 'API Route Table',
                    'reason' => 'API Routes',
                    'priority' => 98,
                    'size' => 650,
                    'sha' => 'sha-routes',
                    'truncated' => false,
                    'cached' => false,
                    'content' => "Route::get('/v1/invoices', [InvoiceController::class, 'index']);\nRoute::post('/v1/invoices', [InvoiceController::class, 'store']);",
                ],
                [
                    'name' => 'InvoiceController.php',
                    'path' => 'app/Http/Controllers/Api/InvoiceController.php',
                    'category' => 'api_and_routes',
                    'role' => 'Controller',
                    'reason' => 'HTTP Controller',
                    'priority' => 95,
                    'size' => 1200,
                    'sha' => 'sha-ctrl',
                    'truncated' => false,
                    'cached' => false,
                    'content' => 'class InvoiceController extends Controller { public function index() {} public function store() {} }',
                ],
                [
                    'name' => 'Invoice.php',
                    'path' => 'app/Models/Invoice.php',
                    'category' => 'database_and_models',
                    'role' => 'Eloquent Model',
                    'reason' => 'Data Model',
                    'priority' => 94,
                    'size' => 900,
                    'sha' => 'sha-model',
                    'truncated' => false,
                    'cached' => false,
                    'content' => 'class Invoice extends Model { public function customer() { return $this->belongsTo(Customer::class); } }',
                ],
                [
                    'name' => 'InvoiceProcessingService.php',
                    'path' => 'app/Services/Billing/InvoiceProcessingService.php',
                    'category' => 'business_logic',
                    'role' => 'Business Service',
                    'reason' => 'Domain Logic',
                    'priority' => 94,
                    'size' => 1800,
                    'sha' => 'sha-svc',
                    'truncated' => false,
                    'cached' => false,
                    'content' => 'class InvoiceProcessingService { public function finalizeInvoice(int $id): bool { return true; } public function triggerStripePayment(int $id): bool { return true; } }',
                ],
                [
                    'name' => 'InvoiceTest.php',
                    'path' => 'tests/Feature/InvoiceTest.php',
                    'category' => 'tests',
                    'role' => 'Feature Test',
                    'reason' => 'Automated Test',
                    'priority' => 78,
                    'size' => 1100,
                    'sha' => 'sha-test',
                    'truncated' => false,
                    'cached' => false,
                    'content' => "test('user can create invoice', function() {});",
                ],
            ],
            'files_by_category' => [],
        ],
        'ai_analysis' => [
            'analyzed_files_count' => 6,
            'confirmed_findings' => [
                'api_endpoints' => [
                    ['method' => 'GET', 'uri' => '/v1/invoices', 'handler' => 'InvoiceController@index', 'source_file' => 'routes/api.php'],
                    ['method' => 'POST', 'uri' => '/v1/invoices', 'handler' => 'InvoiceController@store', 'source_file' => 'routes/api.php'],
                ],
                'database_entities' => [
                    ['type' => 'Eloquent Model', 'name' => 'Invoice', 'fields' => ['customer_id', 'amount_cents', 'status'], 'relationships' => ['customer() (belongsTo -> Customer)'], 'source_file' => 'app/Models/Invoice.php'],
                ],
                'controllers' => [
                    ['name' => 'InvoiceController', 'methods' => ['index', 'store'], 'source_file' => 'app/Http/Controllers/Api/InvoiceController.php'],
                ],
                'services_and_business_logic' => [
                    ['name' => 'InvoiceProcessingService', 'role' => 'Service Class', 'methods' => ['finalizeInvoice', 'triggerStripePayment'], 'source_file' => 'app/Services/Billing/InvoiceProcessingService.php'],
                ],
                'frontend_modules' => [],
                'external_integrations' => [
                    ['name' => 'Stripe API', 'evidence' => 'Stripe payment SDK in composer.json', 'source_file' => 'composer.json'],
                ],
                'test_cases' => [
                    ['name' => 'user can create invoice', 'framework' => 'Pest PHP', 'source_file' => 'tests/Feature/InvoiceTest.php'],
                ],
                'scripts' => [
                    ['name' => 'test', 'command' => 'pest', 'source_file' => 'composer.json'],
                    ['name' => 'lint', 'command' => 'pint', 'source_file' => 'composer.json'],
                ],
                'dependencies' => ['laravel/framework', 'stripe/stripe-php'],
            ],
            'inferred_observations' => [
                'Inferred Stack Profile: Laravel Application detected via composer.json.',
            ],
            'summary_counts' => [
                'api_endpoints' => 2,
                'database_entities' => 1,
                'controllers' => 1,
                'services_and_logic' => 1,
                'frontend_modules' => 0,
                'external_integrations' => 1,
                'test_cases' => 1,
            ],
            'analyzed_at' => now()->toIso8601String(),
        ],
        'deep_context' => [
            'tree_summary' => [
                'total_files' => 65,
                'total_directories' => 14,
                'truncated_by_github' => false,
                'extensions' => [['extension' => '.php', 'count' => 50]],
                'architectural_directories' => [
                    ['path' => 'app/Http/Controllers', 'purpose' => 'HTTP Controllers'],
                    ['path' => 'app/Models', 'purpose' => 'Eloquent Models'],
                    ['path' => 'app/Services', 'purpose' => 'Domain Services'],
                    ['path' => 'routes', 'purpose' => 'Routing Definitions'],
                    ['path' => 'tests', 'purpose' => 'Automated Test Suite'],
                ],
                'paths' => [
                    ['path' => 'composer.json', 'type' => 'file', 'size' => 450],
                    ['path' => 'routes/api.php', 'type' => 'file', 'size' => 650],
                    ['path' => 'app/Http/Controllers/Api/InvoiceController.php', 'type' => 'file', 'size' => 1200],
                    ['path' => 'app/Models/Invoice.php', 'type' => 'file', 'size' => 900],
                    ['path' => 'app/Services/Billing/InvoiceProcessingService.php', 'type' => 'file', 'size' => 1800],
                    ['path' => 'tests/Feature/InvoiceTest.php', 'type' => 'file', 'size' => 1100],
                ],
            ],
            'decoded_files' => [],
            'analyzed_at' => now()->toIso8601String(),
        ],
        'last_synced_at' => now(),
    ]);
}

test('every documentation template produces a clearly differentiated structure and purpose for the same repository', function () {
    Storage::fake('local');
    config()->set('services.openrouter.api_key', ''); // Test Smart Context Synthesizer v3

    $user = User::factory()->create();
    $repository = createComprehensiveSavedRepository($user);

    $templates = ['readme', 'architecture', 'api_reference', 'onboarding_guide', 'business_logic'];
    $generatedDocs = [];

    foreach ($templates as $docType) {
        $response = $this->actingAs($user, 'sanctum')
            ->postJson("/api/v1/repositories/{$repository->id}/documents/generate", [
                'doc_type' => $docType,
            ]);

        $response->assertCreated()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.doc_type', $docType)
            ->assertJsonPath('data.ai_provider', 'smart-synthesizer');

        $docData = $response->json('data');
        $generatedDocs[$docType] = $docData;

        // Verify quality validation passed and quality score is high (>= 75)
        expect($docData['quality_validation']['passed'])->toBeTrue()
            ->and($docData['quality_validation']['quality_score'])->toBeGreaterThanOrEqual(75)
            ->and($docData['quality_validation']['metrics']['tables_count'])->toBeGreaterThanOrEqual(1)
            ->and($docData['quality_validation']['metrics']['verified_citations_count'])->toBeGreaterThanOrEqual(1);
    }

    // 1. Verify README has installation, environment, setup, and scripts
    $readmeContent = $generatedDocs['readme']['content'];
    expect($readmeContent)->toContain('## Project Overview & Purpose')
        ->and($readmeContent)->toContain('## Installation & Local Setup')
        ->and($readmeContent)->toContain('git clone')
        ->and($readmeContent)->toContain('## Running the Application')
        ->and($readmeContent)->toContain('Available Commands & Scripts')
        ->and($readmeContent)->not->toContain('```mermaid');

    // 2. Verify Architecture has layer breakdown, component relations, database architecture, and Mermaid diagram
    $archContent = $generatedDocs['architecture']['content'];
    expect($archContent)->toContain('## System Architecture Overview')
        ->and($archContent)->toContain('## Component & Module Relationships')
        ->and($archContent)->toContain('```mermaid')
        ->and($archContent)->toContain('graph TD')
        ->and($archContent)->toContain('## Database & Persistence Architecture')
        ->and($archContent)->toContain('External Integrations & Third-Party Services')
        ->and($archContent)->toContain('Stripe API')
        ->and($archContent)->not->toContain('## Installation & Local Setup');

    // 3. Verify API Reference has exact endpoints table, handlers, and parameter details without fictional endpoints
    $apiContent = $generatedDocs['api_reference']['content'];
    expect($apiContent)->toContain('## Discovered Endpoints Catalog')
        ->and($apiContent)->toContain('GET')
        ->and($apiContent)->toContain('/v1/invoices')
        ->and($apiContent)->toContain('InvoiceController@index')
        ->and($apiContent)->toContain('## Authentication & Header Specifications')
        ->and($apiContent)->toContain('Bearer <token>')
        ->and($apiContent)->toContain('Zero fictional endpoints were documented')
        ->and($apiContent)->not->toContain('```mermaid');

    // 4. Verify Onboarding Guide has 60-second mental model, navigation map, feature implementation guide, and testing instructions
    $onboardingContent = $generatedDocs['onboarding_guide']['content'];
    expect($onboardingContent)->toContain('## 60-Second Mental Model of the Application')
        ->and($onboardingContent)->toContain('## Codebase Navigation Map')
        ->and($onboardingContent)->toContain('## Step-by-Step Feature Implementation Guide')
        ->and($onboardingContent)->toContain('Step 1: Database Migration')
        ->and($onboardingContent)->toContain('Step 2: Model & Entity')
        ->and($onboardingContent)->toContain('## Automated Testing Guide')
        ->and($onboardingContent)->toContain('pest');

    // 5. Verify Business Logic has domain objectives, user roles, core workflows, status lifecycles, and Mermaid sequence diagram
    $businessContent = $generatedDocs['business_logic']['content'];
    expect($businessContent)->toContain('## Business Domain & Operational Objectives')
        ->and($businessContent)->toContain('## User Roles, Actors & Permissions')
        ->and($businessContent)->toContain('## Step-by-Step Business Workflows')
        ->and($businessContent)->toContain('```mermaid')
        ->and($businessContent)->toContain('sequenceDiagram')
        ->and($businessContent)->toContain('## Business Rules & Validation Gates')
        ->and($businessContent)->toContain('InvoiceProcessingService');

    // Verify all 5 contents are structurally unique and non-repetitive
    $allContents = array_map(fn ($d) => $d['content'], $generatedDocs);
    expect(count(array_unique($allContents)))->toBe(5);
});

test('generation profiles configure target audience, documentation depth, and writing style', function () {
    Storage::fake('local');
    config()->set('services.openrouter.api_key', '');

    $user = User::factory()->create();
    $repository = createComprehensiveSavedRepository($user);

    $response = $this->actingAs($user, 'sanctum')
        ->postJson("/api/v1/repositories/{$repository->id}/documents/generate", [
            'doc_type' => 'business_logic',
            'target_audience' => 'stakeholders',
            'documentation_depth' => 'comprehensive',
            'writing_style' => 'formal',
            'custom_instructions' => 'Include regulatory audit compliance checks.',
        ]);

    $response->assertCreated()
        ->assertJsonPath('data.generation_profile.target_audience', 'stakeholders')
        ->assertJsonPath('data.generation_profile.documentation_depth', 'comprehensive')
        ->assertJsonPath('data.generation_profile.writing_style', 'formal');

    $doc = $response->json('data');
    expect(strtolower($doc['content']))->toContain('regulatory audit compliance checks')
        ->and($doc['quality_validation']['quality_score'])->toBeGreaterThanOrEqual(80);
});

test('quality validation detects missing sections and verifies real source citations', function () {
    $validator = new DocumentationQualityValidatorService;
    $user = User::factory()->create();
    $repository = createComprehensiveSavedRepository($user);

    $profile = [
        'target_audience' => 'developers',
        'documentation_depth' => 'balanced',
        'writing_style' => 'direct',
    ];

    // Valid README with citations and tables
    $goodMarkdown = <<<MD
# billing-platform

## Project Overview & Purpose
billing-platform manages invoicing.

## Key Features & Capabilities
- Manages invoices.

## Technology Stack & Toolchain
| Tool | Purpose |
| :--- | :--- |
| PHP | Language |

## Prerequisites & Environment Requirements
1. PHP 8.3

## Installation & Local Setup
```bash
git clone repo.git
```

## Environment Configuration
Configure `.env`.

## Running the Application
`routes/api.php` handles incoming traffic.

## Available Commands & Scripts
| Command | Details |
| :--- | :--- |
| test | pest |
MD;

    $goodResult = $validator->validate($goodMarkdown, 'readme', $profile, $repository);
    expect($goodResult['passed'])->toBeTrue()
        ->and($goodResult['quality_score'])->toBeGreaterThanOrEqual(85)
        ->and($goodResult['metrics']['verified_citations_count'])->toBeGreaterThanOrEqual(1);

    // Bad markdown containing conversational filler and missing sections
    $badMarkdown = <<<MD
# Some document
Welcome to this guide! In this document we will explore things without further ado.
MD;

    $badResult = $validator->validate($badMarkdown, 'architecture', $profile, $repository);
    expect($badResult['passed'])->toBeFalse()
        ->and($badResult['quality_score'])->toBeLessThan(70)
        ->and(count($badResult['warnings']))->toBeGreaterThan(0);
});

test('openrouter integration curates knowledge and passes profile into prompts', function () {
    Storage::fake('local');
    config()->set('services.openrouter.api_key', 'sk-or-dummy-key');
    config()->set('services.openrouter.model', 'google/gemini-2.0-flash-001');

    Http::fake([
        'https://openrouter.ai/api/v1/chat/completions' => function (\Illuminate\Http\Client\Request $request) {
            $body = $request->data();
            $systemMsg = $body['messages'][0]['content'] ?? '';
            $userMsg = $body['messages'][1]['content'] ?? '';

            // Verify system prompt received universal writing standards and profile instructions
            expect($systemMsg)->toContain('TEMPLATE SPECIFICATION')
                ->and($systemMsg)->toContain('UNIVERSAL WRITING STANDARDS')
                ->and($systemMsg)->toContain('Directness Over Fluff');

            // Verify user prompt received curated template focus
            expect($userMsg)->toContain('Provide accurate technical API information')
                ->and($userMsg)->toContain('/v1/invoices');

            return Http::response([
                'choices' => [
                    [
                        'message' => [
                            'role' => 'assistant',
                            'content' => "# billing-platform — API & Endpoint Reference\n\n## Discovered Endpoints Catalog\n| Method | URI |\n| :--- | :--- |\n| GET | `/v1/invoices` |\n\nVerified in `routes/api.php`.",
                        ],
                    ],
                ],
            ], 200);
        },
    ]);

    $user = User::factory()->create();
    $repository = createComprehensiveSavedRepository($user);

    $response = $this->actingAs($user, 'sanctum')
        ->postJson("/api/v1/repositories/{$repository->id}/documents/generate", [
            'doc_type' => 'api_reference',
            'target_audience' => 'developers',
            'documentation_depth' => 'concise',
            'writing_style' => 'direct',
        ]);

    $response->assertCreated()
        ->assertJsonPath('data.ai_provider', 'openrouter')
        ->assertJsonPath('data.doc_type', 'api_reference');
});
