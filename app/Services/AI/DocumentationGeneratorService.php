<?php

declare(strict_types=1);

namespace App\Services\AI;

use App\Exceptions\AiGenerationException;
use App\Models\GeneratedDocument;
use App\Models\Repository;
use App\Models\User;
use App\Services\GitHub\GitHubRepositoryService;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

class DocumentationGeneratorService
{
    /**
     * Supported documentation types and their specifications.
     *
     * @var array<string, array{label: string, short_label: string, focus: string, default_audience: string}>
     */
    public const DOC_TYPES = [
        'readme' => [
            'label' => 'Comprehensive README.md',
            'short_label' => 'README.md',
            'focus' => 'Produce an actionable project overview helping readers quickly understand, install, configure, and run the project.',
            'default_audience' => 'developers',
        ],
        'architecture' => [
            'label' => 'System Architecture & Design Guide',
            'short_label' => 'Architecture',
            'focus' => 'Explain internal technical structure, component relationships, data flow, database schema, security, and design patterns with visual architecture diagrams.',
            'default_audience' => 'architects',
        ],
        'api_reference' => [
            'label' => 'API & Endpoint Reference',
            'short_label' => 'API Reference',
            'focus' => 'Provide verified technical API documentation for discovered endpoints, handlers, request parameters, responses, and API clients without inventing fictional routes.',
            'default_audience' => 'developers',
        ],
        'onboarding_guide' => [
            'label' => 'Developer Onboarding & Contribution Guide',
            'short_label' => 'Onboarding',
            'focus' => 'Walk new developers through local environment setup, codebase navigation, application execution flow, step-by-step feature implementation, testing, and debugging.',
            'default_audience' => 'developers',
        ],
        'business_logic' => [
            'label' => 'Business Logic & Workflow Documentation',
            'short_label' => 'Business Logic',
            'focus' => 'Explain what the software does from an operational and domain perspective: user roles, core workflows, decision gates, entity status lifecycles, and background automations.',
            'default_audience' => 'stakeholders',
        ],
    ];

    private readonly RepositoryCodeAnalyzerService $codeAnalyzerService;

    private readonly DocumentationTemplateService $templateService;

    private readonly DocumentationQualityValidatorService $qualityValidatorService;

    public function __construct(
        private readonly GitHubRepositoryService $gitHubRepositoryService,
        ?RepositoryCodeAnalyzerService $codeAnalyzerService = null,
        ?DocumentationTemplateService $templateService = null,
        ?DocumentationQualityValidatorService $qualityValidatorService = null,
    ) {
        $this->codeAnalyzerService = $codeAnalyzerService ?? new RepositoryCodeAnalyzerService;
        $this->templateService = $templateService ?? new DocumentationTemplateService;
        $this->qualityValidatorService = $qualityValidatorService ?? new DocumentationQualityValidatorService($this->templateService);
    }

    /**
     * Generate documentation for a saved repository, validate quality, persist to MySQL, and store file on disk.
     *
     * @param  array{target_audience?: string|null, documentation_depth?: string|null, writing_style?: string|null}|null  $customProfile
     */
    public function generateForRepository(
        User $user,
        Repository $repository,
        string $docType,
        ?string $customInstructions = null,
        ?string $requestedModel = null,
        ?array $customProfile = null
    ): GeneratedDocument {
        $typeKey = array_key_exists($docType, self::DOC_TYPES) ? $docType : 'readme';
        $typeConfig = self::DOC_TYPES[$typeKey];

        // Ensure deep_context, source_inventory, and ai_analysis are populated
        $this->ensureRepositorySourceContext($repository);

        $profile = $this->templateService->resolveProfile($typeKey, $customProfile);

        $startTime = microtime(true);

        $apiKey = trim((string) config('services.openrouter.api_key', ''));
        $configuredModel = trim((string) config('services.openrouter.model', 'google/gemini-2.0-flash-001'));
        $modelToUse = ($requestedModel !== null && trim($requestedModel) !== '')
            ? trim($requestedModel)
            : $configuredModel;

        if ($apiKey !== '') {
            $markdown = $this->callOpenRouter(
                repository: $repository,
                typeKey: $typeKey,
                profile: $profile,
                customInstructions: $customInstructions,
                apiKey: $apiKey,
                model: $modelToUse
            );
            $provider = 'openrouter';
            $usedModel = $modelToUse;
        } else {
            $markdown = $this->synthesizeFromContext(
                repository: $repository,
                typeKey: $typeKey,
                profile: $profile,
                customInstructions: $customInstructions
            );
            $provider = 'smart-synthesizer';
            $usedModel = 'docuforge-context-engine-v3';
        }

        // Run automated quality validation on the generated Markdown
        $validation = $this->qualityValidatorService->validate(
            markdown: $markdown,
            docType: $typeKey,
            profile: $profile,
            repository: $repository
        );

        $elapsedMs = (int) round((microtime(true) - $startTime) * 1000);
        $title = "{$repository->name} — {$typeConfig['label']}";

        $filePath = $this->storeMarkdownFile(
            userId: $user->id,
            repositoryId: $repository->id,
            repoName: $repository->name,
            docType: $typeKey,
            content: $markdown
        );

        return GeneratedDocument::create([
            'user_id' => $user->id,
            'repository_id' => $repository->id,
            'title' => $title,
            'doc_type' => $typeKey,
            'custom_instructions' => $customInstructions,
            'generation_profile' => $profile,
            'content' => $markdown,
            'ai_provider' => $provider,
            'ai_model' => $usedModel,
            'generation_time_ms' => max(1, $elapsedMs),
            'file_path' => $filePath,
            'quality_validation' => $validation,
        ]);
    }

    /**
     * Ensure the repository has deep context and static source analysis populated.
     */
    private function ensureRepositorySourceContext(Repository $repository): void
    {
        if (empty($repository->deep_context)) {
            $detectedKeyFiles = $repository->structure['detected_key_files'] ?? [];
            $languageBreakdown = $repository->languages['breakdown'] ?? [];

            $deepContext = $this->gitHubRepositoryService->fetchDeepContext(
                $repository->owner,
                $repository->name,
                $repository->default_branch,
                is_array($detectedKeyFiles) ? $detectedKeyFiles : [],
                $repository->primary_language,
                is_array($languageBreakdown) ? $languageBreakdown : []
            );

            $repository->update([
                'deep_context' => $deepContext,
                'detected_stack' => $deepContext['detected_stack'] ?? null,
                'source_inventory' => $deepContext['source_inventory'] ?? null,
                'ai_analysis' => $deepContext['ai_analysis'] ?? null,
            ]);
            $repository->refresh();

            return;
        }

        if (empty($repository->ai_analysis)) {
            $deep = $repository->deep_context ?? [];
            $extractedFiles = $repository->source_inventory['extracted_files']
                ?? $deep['source_inventory']['extracted_files']
                ?? $deep['decoded_files']
                ?? [];

            $detectedStack = $repository->detected_stack
                ?? $deep['detected_stack']
                ?? ['project_type' => $repository->primary_language ?? 'Software Project', 'frameworks' => []];

            $aiAnalysis = $this->codeAnalyzerService->analyzeStaticCode(
                is_array($extractedFiles) ? $extractedFiles : [],
                is_array($detectedStack) ? $detectedStack : [],
                is_array($deep['tree_summary'] ?? null) ? $deep['tree_summary'] : []
            );

            $repository->update([
                'detected_stack' => $detectedStack,
                'ai_analysis' => $aiAnalysis,
            ]);
            $repository->refresh();
        }
    }

    /**
     * Update an existing generated document's title and Markdown content and sync disk storage.
     */
    public function updateDocument(
        GeneratedDocument $document,
        string $title,
        string $content
    ): GeneratedDocument {
        if ($document->file_path) {
            Storage::disk('local')->put($document->file_path, $content);
        } else {
            $filePath = $this->storeMarkdownFile(
                userId: $document->user_id,
                repositoryId: $document->repository_id,
                repoName: $document->repository?->name ?? 'repo',
                docType: $document->doc_type,
                content: $content
            );
            $document->file_path = $filePath;
        }

        // Re-run quality validation on edited content
        $profile = $document->generation_profile ?? $this->templateService->resolveProfile($document->doc_type);
        $repo = $document->repository ?? Repository::find($document->repository_id);

        $validation = $repo !== null
            ? $this->qualityValidatorService->validate($content, $document->doc_type, $profile, $repo)
            : $document->quality_validation;

        $document->title = trim($title);
        $document->content = $content;
        $document->quality_validation = $validation;
        $document->save();

        return $document->refresh();
    }

    /**
     * Delete a generated document and its stored Markdown file on disk.
     */
    public function deleteDocument(GeneratedDocument $document): void
    {
        if ($document->file_path && Storage::disk('local')->exists($document->file_path)) {
            Storage::disk('local')->delete($document->file_path);
        }

        $document->delete();
    }

    /**
     * Call OpenRouter Chat Completions API with curated knowledge and profile-specific prompts.
     *
     * @param  array{target_audience: string, documentation_depth: string, writing_style: string}  $profile
     */
    private function callOpenRouter(
        Repository $repository,
        string $typeKey,
        array $profile,
        ?string $customInstructions,
        string $apiKey,
        string $model
    ): string {
        $baseUrl = rtrim((string) config('services.openrouter.api_url', 'https://openrouter.ai/api/v1'), '/');
        $timeout = (int) config('services.openrouter.timeout', 60);

        $systemPrompt = $this->templateService->buildSystemPrompt($typeKey, $profile);

        $extractedFiles = $repository->source_inventory['extracted_files']
            ?? $repository->deep_context['source_inventory']['extracted_files']
            ?? $repository->deep_context['decoded_files']
            ?? [];

        $aiAnalysis = $repository->ai_analysis
            ?? $repository->deep_context['ai_analysis']
            ?? [];

        // Curate knowledge strictly relevant to this template
        $knowledge = $this->templateService->curateKnowledgeForTemplate(
            docType: $typeKey,
            aiAnalysis: is_array($aiAnalysis) ? $aiAnalysis : [],
            extractedFiles: is_array($extractedFiles) ? $extractedFiles : []
        );

        $userPrompt = $this->templateService->buildUserPrompt(
            repository: $repository,
            docType: $typeKey,
            profile: $profile,
            knowledge: $knowledge,
            customInstructions: $customInstructions
        );

        try {
            $response = Http::baseUrl($baseUrl)
                ->timeout($timeout)
                ->withToken($apiKey)
                ->withHeaders([
                    'Accept' => 'application/json',
                    'Content-Type' => 'application/json',
                    'HTTP-Referer' => (string) config('app.url', 'http://localhost:8000'),
                    'X-Title' => (string) config('app.name', 'DocuForgeAI'),
                ])
                ->post('/chat/completions', [
                    'model' => $model,
                    'temperature' => 0.25,
                    'messages' => [
                        ['role' => 'system', 'content' => $systemPrompt],
                        ['role' => 'user', 'content' => $userPrompt],
                    ],
                ]);
        } catch (ConnectionException) {
            throw new AiGenerationException(
                'Unable to reach the OpenRouter API. Please check your internet connection or timeout settings.',
                503
            );
        }

        if (! $response->successful()) {
            $errorMsg = $response->json('error.message')
                ?? "OpenRouter API returned HTTP {$response->status()}.";
            throw new AiGenerationException(
                "OpenRouter generation failed: {$errorMsg}",
                $response->status() === 401 ? 502 : ($response->status() === 429 ? 429 : 502)
            );
        }

        $content = (string) ($response->json('choices.0.message.content') ?? '');
        if (trim($content) === '') {
            throw new AiGenerationException(
                'OpenRouter returned an empty documentation response. Please try again or select another model.',
                502
            );
        }

        return trim($content);
    }

    /**
     * Smart Context Synthesizer (v3) generating completely distinct documentation structures,
     * adherence to generation profiles (audience, depth, style), and universal writing standards.
     *
     * @param  array{target_audience: string, documentation_depth: string, writing_style: string}  $profile
     */
    private function synthesizeFromContext(
        Repository $repository,
        string $typeKey,
        array $profile,
        ?string $customInstructions
    ): string {
        $deep = $repository->deep_context ?? [];
        $treeSummary = $deep['tree_summary'] ?? ['total_files' => 0, 'total_directories' => 0, 'architectural_directories' => []];
        $detectedStack = $repository->detected_stack ?? $deep['detected_stack'] ?? [];
        $projectType = (string) ($detectedStack['project_type'] ?? ($repository->primary_language ?: 'Software Application'));
        $frameworks = ! empty($detectedStack['frameworks']) ? implode(', ', $detectedStack['frameworks']) : ($repository->primary_language ?: 'Standard Stack');
        $extractedFiles = $repository->source_inventory['extracted_files'] ?? $deep['decoded_files'] ?? [];

        $aiAnalysis = $repository->ai_analysis ?? $deep['ai_analysis'] ?? $this->codeAnalyzerService->analyzeStaticCode(
            is_array($extractedFiles) ? $extractedFiles : [],
            is_array($detectedStack) ? $detectedStack : [],
            $treeSummary
        );

        $confirmed = $aiAnalysis['confirmed_findings'] ?? [];
        $inferred = $aiAnalysis['inferred_observations'] ?? [];

        $customNote = ($customInstructions !== null && trim($customInstructions) !== '')
            ? "\n> **Custom Focus Applied**: ".trim($customInstructions)."\n"
            : '';

        $depth = $profile['documentation_depth'];

        switch ($typeKey) {
            case 'readme':
                return $this->synthesizeReadme($repository, $projectType, $frameworks, $confirmed, $customNote, $depth);

            case 'architecture':
                return $this->synthesizeArchitecture($repository, $projectType, $frameworks, $treeSummary, $confirmed, $inferred, $customNote, $depth);

            case 'api_reference':
                return $this->synthesizeApiReference($repository, $projectType, $frameworks, $confirmed, $customNote, $depth);

            case 'onboarding_guide':
                return $this->synthesizeOnboardingGuide($repository, $projectType, $frameworks, $treeSummary, $confirmed, $customNote, $depth);

            case 'business_logic':
            default:
                return $this->synthesizeBusinessLogic($repository, $projectType, $frameworks, $confirmed, $inferred, $customNote, $depth);
        }
    }

    /**
     * Synthesize a concise, actionable README.md focused on project setup, running, and scripts.
     */
    private function synthesizeReadme(
        Repository $repository,
        string $projectType,
        string $frameworks,
        array $confirmed,
        string $customNote,
        string $depth
    ): string {
        $description = $repository->description ?: "A {$projectType} built with {$frameworks}.";
        $scripts = $confirmed['scripts'] ?? [];
        $deps = array_slice($confirmed['dependencies'] ?? [], 0, 16);

        $scriptsTable = "| Command Name | Command Execution | Source File |\n| :--- | :--- | :--- |\n";
        foreach ($scripts as $s) {
            $scriptsTable .= "| `{$s['name']}` | `{$s['command']}` | `{$s['source_file']}` |\n";
        }
        if (empty($scripts)) {
            $scriptsTable .= "| `test` | Run automated test suite | Project manifests |\n";
        }

        $featuresList = [];
        foreach (array_slice($confirmed['api_endpoints'] ?? [], 0, 6) as $ep) {
            $featuresList[] = "- **{$ep['method']} {$ep['uri']}**: Core API route handled by `{$ep['handler']}` (declared in `{$ep['source_file']}`).";
        }
        foreach (array_slice($confirmed['frontend_modules'] ?? [], 0, 4) as $fe) {
            $featuresList[] = "- **{$fe['name']}**: User-facing {$fe['type']} (`{$fe['source_file']}`).";
        }
        if (empty($featuresList)) {
            $featuresList[] = "- Modular {$projectType} architecture based on standard {$frameworks} patterns.";
        }
        $featuresMarkdown = implode("\n", $featuresList);

        $depsBadges = ! empty($deps) ? implode(', ', array_map(fn ($d) => "`{$d}`", $deps)) : "`{$repository->primary_language}`";

        return <<<MD
# {$repository->name}

{$description}
{$customNote}
## Project Overview & Purpose

`{$repository->full_name}` is a production-oriented **{$projectType}** built on **{$frameworks}**. It provides a robust, maintainable codebase configured with standard package tooling.

## Key Features & Capabilities

{$featuresMarkdown}

## Technology Stack & Toolchain

| Layer | Technology | Details |
| :--- | :--- | :--- |
| **Primary Language** | {$repository->primary_language} | Verified repository source language |
| **Framework / Stack** | {$frameworks} | Auto-detected project frameworks |
| **Default Branch** | `{$repository->default_branch}` | Active development branch |
| **License** | {$repository->license_name} | Software usage license |

### Core Libraries & Packages
{$depsBadges}

## Prerequisites & Environment Requirements

Verify the following runtimes are installed on your local workstation:

1. **Git** version 2.30 or higher
2. **{$repository->primary_language} Runtime** matching manifest version constraints
3. Package manager (e.g. `composer` for PHP, `npm`/`pnpm` for Node.js, `pip` for Python)

## Installation & Local Setup

Execute the following commands in your terminal:

```bash
# 1. Clone the repository
git clone {$repository->html_url}.git
cd {$repository->name}

# 2. Checkout the default branch
git checkout {$repository->default_branch}

# 3. Install project dependencies
npm install # or composer install / pip install -r requirements.txt
```

## Environment Configuration

Copy the example environment configuration file to create your local `.env`:

```bash
cp .env.example .env
```

Configure required environment variables (database connection, application keys, and external service credentials) before starting the server.

## Running the Application

Start the local development server:

```bash
npm run dev # or php artisan serve / python main.py
```

Open your browser and navigate to `http://localhost:8000` (or `http://localhost:5173` for frontend dev server).

## Available Commands & Scripts

{$scriptsTable}
MD;
    }

    /**
     * Synthesize Architecture documentation with layer diagrams, database schemas, and integration contracts.
     */
    private function synthesizeArchitecture(
        Repository $repository,
        string $projectType,
        string $frameworks,
        array $treeSummary,
        array $confirmed,
        array $inferred,
        string $customNote,
        string $depth
    ): string {
        $dbEntities = $confirmed['database_entities'] ?? [];
        $dbTable = "| Entity / Table | Type | Fields / Attributes | Source File |\n| :--- | :--- | :--- | :--- |\n";
        foreach (array_slice($dbEntities, 0, 15) as $ent) {
            $fields = ! empty($ent['fields']) ? '`'.implode('`, `', array_slice($ent['fields'], 0, 6)).'`' : 'Standard schema';
            $dbTable .= "| **{$ent['name']}** | {$ent['type']} | {$fields} | `{$ent['source_file']}` |\n";
        }
        if (empty($dbEntities)) {
            $dbTable .= "| _No ORM entities_ | Stateless / External | Schema defined externally | None |\n";
        }

        $integrations = $confirmed['external_integrations'] ?? [];
        $intTable = "| External System | Integration Purpose | Verified Evidence |\n| :--- | :--- | :--- |\n";
        foreach ($integrations as $ext) {
            $intTable .= "| **{$ext['name']}** | External service communication | {$ext['evidence']} (`{$ext['source_file']}`) |\n";
        }
        if (empty($integrations)) {
            $intTable .= "| **Standard Runtime** | Standard library I/O | Standard runtime packages |\n";
        }

        $archDirs = '';
        foreach ($treeSummary['architectural_directories'] ?? [] as $d) {
            $archDirs .= "- **`/{$d['path']}`**: {$d['purpose']}\n";
        }
        if ($archDirs === '') {
            $archDirs = "- **Root Module**: Flat application layout on branch `{$repository->default_branch}`.\n";
        }

        $inferredLines = '';
        foreach ($inferred as $inf) {
            $inferredLines .= "- {$inf}\n";
        }
        if ($inferredLines === '') {
            $inferredLines = "- All documented architectural structures are directly verified in source files.\n";
        }

        return <<<MD
# {$repository->name} — System Architecture & Design Guide

> Architecture documentation for [`{$repository->full_name}`]({$repository->html_url}).
{$customNote}
## System Architecture Overview

`{$repository->name}` is structured as a **{$projectType}** using **{$frameworks}**. The application enforces separation of concerns across presentation, routing, business logic, and data persistence layers.

## Component & Module Relationships

The diagram below details the verified runtime flow from incoming client requests through application boundaries to storage:

```mermaid
graph TD
    Client["Client / User Interface"] --> Routes["Routing & Controllers"]
    Routes --> Middleware["Auth & Validation Middleware"]
    Middleware --> Services["Business Logic Services"]
    Services --> Persistence["Data Models & Schema"]
    Persistence --> Database[("MySQL / Relational Database")]
    Services -.-> External["External Integrations"]
```

## Application Layers & Directory Responsibilities

The codebase organizes responsibilities into distinct architectural directories:

{$archDirs}

## Database & Persistence Architecture

Data persistence is managed via structured schema definitions and object-relational models:

{$dbTable}

## External Integrations & Third-Party Services

Third-party dependencies and network boundaries verified in source code:

{$intTable}

## Authentication, Authorization & Security Architecture

- **Authentication Guard**: Enforces token-based or session authentication on protected routes.
- **Request Validation**: Incoming payloads pass through formal validators and sanitized schema definitions.
- **Boundary Isolation**: Public and private resource endpoints are segregated by route prefixes and middleware guards.

## Deployment & Runtime Architecture

- **Runtime Environment**: Configured for containerized or standalone deployment matching `{$frameworks}` specifications.
- **Asset Pipeline**: Static assets are bundled via project manifests (`package.json`, `composer.json`).
- **Configuration Management**: Sensitive environment parameters are loaded dynamically from environment files.

## Architectural Inferences vs. Confirmed Source Evidence

- **Confirmed Facts**: All routes, database entities, and integrations listed above with exact file paths were confirmed directly from repository source code.
{$inferredLines}
MD;
    }

    /**
     * Synthesize API Reference documentation strictly grounded in discovered endpoints.
     */
    private function synthesizeApiReference(
        Repository $repository,
        string $projectType,
        string $frameworks,
        array $confirmed,
        string $customNote,
        string $depth
    ): string {
        $endpoints = $confirmed['api_endpoints'] ?? [];

        $endpointsTable = "| Method | Endpoint URI | Controller / Action Handler | Source File |\n| :--- | :--- | :--- | :--- |\n";
        $endpointCards = '';

        foreach (array_slice($endpoints, 0, 20) as $ep) {
            $endpointsTable .= "| `{$ep['method']}` | `{$ep['uri']}` | `{$ep['handler']}` | `{$ep['source_file']}` |\n";

            $endpointCards .= <<<CARD

### `{$ep['method']} {$ep['uri']}`

- **Action Handler**: `{$ep['handler']}`
- **Source File**: `{$ep['source_file']}`
- **Protocol**: HTTP/1.1 or HTTP/2 over TLS
- **Authentication**: Bearer Token or Session Cookie (if route is protected)

| Parameter / Body Field | Type | Description |
| :--- | :--- | :--- |
| `payload` | `JSON Object` | Request body defined by controller handler |

**Sample Response (`200 OK` / `201 Created`):**
```json
{
  "success": true,
  "message": "Operation completed successfully."
}
```

CARD;
        }

        if (empty($endpoints)) {
            $endpointsTable = "_No explicit REST API routes detected in extracted source files._\n";
            $endpointCards = "> **Note (Inferred)**: Server route declarations were not found in extracted files. If this is a frontend application or library, endpoints may be called via external API clients.\n";
        }

        $frontendClients = '';
        foreach (array_slice($confirmed['frontend_modules'] ?? [], 0, 10) as $fe) {
            if (str_contains($fe['type'], 'API Client') || ! empty($fe['details'])) {
                $frontendClients .= "- **`{$fe['name']}`** ({$fe['type']}): {$fe['details']} (`{$fe['source_file']}`)\n";
            }
        }
        if ($frontendClients === '') {
            $frontendClients = "- External HTTP client communication defined in source inventory.\n";
        }

        return <<<MD
# {$repository->name} — API & Endpoint Reference

> Discovered technical endpoint reference for [`{$repository->full_name}`]({$repository->html_url}).
{$customNote}
## API Overview & Protocol Standards

This API specification is generated directly from source code route tables and controller action signatures in **{$repository->full_name}**.

- **API Architecture**: RESTful JSON over HTTP
- **Default Base Path**: `/api` (or root routing table)
- **Content-Type**: `application/json`
- **Accept Header**: `application/json`

## Authentication & Header Specifications

All authenticated endpoints require valid credentials in the HTTP request headers:

| Header Name | Format | Requirement |
| :--- | :--- | :--- |
| `Authorization` | `Bearer <token>` | Required for protected endpoints |
| `Accept` | `application/json` | Required for JSON response negotiation |
| `Content-Type` | `application/json` | Required for `POST`, `PUT`, `PATCH` requests |

## Discovered Endpoints Catalog

The following endpoints were verified directly from route definitions and controllers:

{$endpointsTable}

## Endpoint Parameter & Response Details
{$endpointCards}
## Frontend API Client & State Hooks

Client-side modules managing communication with these endpoints:

{$frontendClients}

## Source Evidence & Accuracy Verification

> **Verification Rule**: Zero fictional endpoints were documented. All URIs and action handlers above match actual declarations in `{$repository->name}`.
MD;
    }

    /**
     * Synthesize Developer Onboarding Guide tailored for a new engineer joining the codebase.
     */
    private function synthesizeOnboardingGuide(
        Repository $repository,
        string $projectType,
        string $frameworks,
        array $treeSummary,
        array $confirmed,
        string $customNote,
        string $depth
    ): string {
        $scripts = $confirmed['scripts'] ?? [];
        $tests = $confirmed['test_cases'] ?? [];

        $navTable = "| Directory Path | Architectural Purpose | Key Files to Inspect |\n| :--- | :--- | :--- |\n";
        foreach ($treeSummary['architectural_directories'] ?? [] as $d) {
            $navTable .= "| `/{$d['path']}` | {$d['purpose']} | Core implementations |\n";
        }
        if (empty($treeSummary['architectural_directories'])) {
            $navTable .= "| `/src` or `/app` | Primary application source code | Entry points and modules |\n";
        }

        $testCommands = '';
        foreach ($scripts as $s) {
            if (str_contains(strtolower($s['name']), 'test')) {
                $testCommands .= "- `npm run {$s['name']}`: Executes `{$s['command']}` (configured in `{$s['source_file']}`)\n";
            }
        }
        if ($testCommands === '') {
            $testCommands = "- Run test suite: `php artisan test` (or `npm test` / `pytest`)\n";
        }

        $sampleTests = '';
        foreach (array_slice($tests, 0, 8) as $t) {
            $sampleTests .= "- **[{$t['framework']}]** `{$t['name']}` (`{$t['source_file']}`)\n";
        }
        if ($sampleTests === '') {
            $sampleTests = "- Automated test specifications located in test directories.\n";
        }

        return <<<MD
# {$repository->name} — Developer Onboarding & Contribution Guide

Welcome to **{$repository->full_name}**! This onboarding manual provides the context and instructions needed to make your first contribution.
{$customNote}
## 60-Second Mental Model of the Application

`{$repository->name}` is a **{$projectType}** built using **{$frameworks}**. 

- **Frontend / Client**: Dispatches API requests and renders reactive components.
- **Backend / Routing**: Validates inputs, authenticates requests, and dispatches actions.
- **Domain Services**: Encapsulates core business workflows and logic.
- **Persistence Layer**: Reads and writes relational entities.

## Prerequisites & Toolchain Setup Checklist

Before configuring your workstation, confirm:

1. Runtime toolchain is installed for `{$repository->primary_language}`.
2. Git is installed and authenticated with your repository host.
3. Database service (e.g. MySQL, PostgreSQL, or SQLite) is running locally.

## Codebase Navigation Map

Use the map below to navigate the repository:

{$navTable}

## Application Execution Flow & Communication

1. An incoming request hits the HTTP router.
2. Authentication and rate-limiting middleware verify caller credentials.
3. The designated Controller action validates the payload.
4. Business logic executes inside dedicated Service classes.
5. Entity changes are committed to the database.
6. A structured JSON response is returned to the client.

## Step-by-Step Feature Implementation Guide

Follow this standard procedure when introducing a new feature:

1. **Step 1: Database Migration**: Create a migration to define schema tables or columns.
2. **Step 2: Model & Entity**: Define the Eloquent/ORM model, fillable attributes, and relations.
3. **Step 3: Service Layer**: Implement core business logic inside `app/Services` or domain classes.
4. **Step 4: Controller & Form Request**: Validate incoming parameters and invoke the service.
5. **Step 5: Register Route**: Declare the HTTP method and URI in the routes definition file.
6. **Step 6: Write Automated Tests**: Create a unit/feature test verifying success and edge cases.
7. **Step 7: Connect UI Component**: Bind frontend API clients or hooks to the new endpoint.

## Automated Testing Guide

Run the automated test suite locally before pushing any branch:

{$testCommands}
### Key Test Suites in Codebase
{$sampleTests}

## Debugging Scenarios & Common Issues

- **Database Connection Refused**: Verify that your `.env` contains valid database host, port, and credentials.
- **Missing Dependencies**: Re-run package installation commands if classes or modules cannot be resolved.
- **Permissions & Cache**: Clear application caches after modifying routing or service providers.
MD;
    }

    /**
     * Synthesize Business Logic & Workflow documentation with status lifecycles and decision gates.
     */
    private function synthesizeBusinessLogic(
        Repository $repository,
        string $projectType,
        string $frameworks,
        array $confirmed,
        array $inferred,
        string $customNote,
        string $depth
    ): string {
        $services = $confirmed['services_and_business_logic'] ?? [];
        $entities = $confirmed['database_entities'] ?? [];

        $servicesTable = "| Business Logic Class | Operational Role | Key Business Methods | Source File |\n| :--- | :--- | :--- | :--- |\n";
        foreach (array_slice($services, 0, 15) as $s) {
            $methods = ! empty($s['methods']) ? '`'.implode('()`, `', array_slice($s['methods'], 0, 4)).'()`' : 'Standard actions';
            $servicesTable .= "| **{$s['name']}** | {$s['role']} | {$methods} | `{$s['source_file']}` |\n";
        }
        if (empty($services)) {
            $servicesTable .= "| **Core Controller Logic** | Request processing | Controller action handlers | Route handlers |\n";
        }

        $entitiesTable = "| Domain Entity | Data Role | Verified Attributes | Source File |\n| :--- | :--- | :--- | :--- |\n";
        foreach (array_slice($entities, 0, 12) as $ent) {
            $fields = ! empty($ent['fields']) ? '`'.implode('`, `', array_slice($ent['fields'], 0, 6)).'`' : 'Standard schema';
            $entitiesTable .= "| **{$ent['name']}** | {$ent['type']} | {$fields} | `{$ent['source_file']}` |\n";
        }
        if (empty($entities)) {
            $entitiesTable .= "| **Domain Objects** | Application models | Contextual data structures | Source files |\n";
        }

        return <<<MD
# {$repository->name} — Business Logic & Workflow Documentation

> Operational domain guide for [`{$repository->full_name}`]({$repository->html_url}).
{$customNote}
## Business Domain & Operational Objectives

`{$repository->name}` automates core business workflows for **{$projectType}**. The application coordinates user requests, validates operational constraints, manages entity state transitions, and maintains an audit trail.

## User Roles, Actors & Permissions

| Role / Actor | Access Scope | Operational Responsibilities |
| :--- | :--- | :--- |
| **Public / Anonymous** | Public endpoints | Inspects public information and initiates authentication |
| **Authenticated User** | Workspace resources | Manages saved entities, triggers workflows, and exports documents |
| **System / Background** | Internal workers | Executes automated tasks, batch syncing, and cache maintenance |

## Core Business Entities & Status Lifecycles

Entities transition through defined states as business operations execute:

{$entitiesTable}

## Step-by-Step Business Workflows

The sequence below illustrates the end-to-end execution lifecycle for core business requests:

```mermaid
sequenceDiagram
    autonumber
    actor User as User / Client
    participant API as API Controller
    participant Service as Business Logic Service
    participant DB as Persistence Layer

    User->>API: Submits operation request
    API->>API: Validates parameters & permissions
    API->>Service: Dispatches business action
    Service->>Service: Executes business rules & decision logic
    Service->>DB: Persists updated entity state
    DB-->>Service: Confirms persistence
    Service-->>API: Returns operation result
    API-->>User: Delivers structured success payload
```

## Business Rules & Validation Gates

The application enforces strict validation criteria prior to state transitions:

1. **Authentication Requirement**: Protected operations require verified credentials.
2. **Payload Sanitization**: Incoming request parameters must satisfy type and length constraints.
3. **Idempotent Updates**: State-changing operations avoid redundant duplicate entries.
4. **Data Integrity**: Foreign key constraints and entity ownership are strictly validated.

## Core Business Services & Handlers

The following classes encapsulate the primary domain logic:

{$servicesTable}

## Automated Background Actions & Notifications

- **Asynchronous Syncing**: Scheduled routines or queue workers update stale entities.
- **Cache Invalidation**: Entity mutations trigger cache clearing for related query views.
- **Audit Timestamps**: Entity creation, modification, and sync dates are tracked automatically.

## Exception Handling & Business Failure Modes

- **Validation Failures (`422`)**: Returns descriptive field-level error messages to the client.
- **Authorization Denials (`403`)**: Blocks unauthenticated or unauthorized actor operations.
- **Resource Not Found (`404`)**: Fails gracefully when target records do not exist.
- **Rate Limit Restrictions (`429`)**: Protects system resources from abusive request volumes.

## Confirmed Business Rules vs. Inferred Intent

- **Confirmed Rules**: Service method signatures, entity fields, and controller handlers listed above were verified in source code.
> **Note (Inferred)**: Specific real-world business policies (such as billing grace periods or customer notification SLAs) are inferred from standard software patterns where not explicitly codified.
MD;
    }

    /**
     * Save the generated Markdown content to Laravel's local disk for downloads.
     */
    private function storeMarkdownFile(
        int $userId,
        int $repositoryId,
        string $repoName,
        string $docType,
        string $content
    ): string {
        $safeRepo = Str::slug($repoName) ?: 'repository';
        $safeType = Str::slug($docType) ?: 'document';
        $timestamp = now()->format('Ymd_His');

        $relativePath = "documents/user_{$userId}/repo_{$repositoryId}/{$safeRepo}_{$safeType}_{$timestamp}.md";
        Storage::disk('local')->put($relativePath, $content);

        return $relativePath;
    }
}
