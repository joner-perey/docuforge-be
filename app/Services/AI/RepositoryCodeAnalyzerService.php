<?php

declare(strict_types=1);

namespace App\Services\AI;

use Illuminate\Support\Facades\Http;

class RepositoryCodeAnalyzerService
{
    /**
     * Perform deterministic static analysis on extracted source files to extract
     * confirmed routes, models/tables, relationships, controllers, services,
     * frontend components/hooks, external integrations, and tests — each with
     * its exact originating source file path.
     *
     * @param  array<int, array<string, mixed>>  $extractedFiles
     * @param  array<string, mixed>  $detectedStack
     * @param  array<string, mixed>  $treeSummary
     * @return array<string, mixed>
     */
    public function analyzeStaticCode(
        array $extractedFiles,
        array $detectedStack = [],
        array $treeSummary = []
    ): array {
        $apiEndpoints = [];
        $databaseEntities = [];
        $controllers = [];
        $servicesAndLogic = [];
        $frontendModules = [];
        $externalIntegrations = [];
        $testCases = [];
        $scripts = [];
        $dependencies = [];

        foreach ($extractedFiles as $file) {
            if (! is_array($file)) {
                continue;
            }

            $path = (string) ($file['path'] ?? '');
            $content = (string) ($file['content'] ?? '');
            $category = (string) ($file['category'] ?? 'general');
            $ext = strtolower(pathinfo($path, PATHINFO_EXTENSION));
            $lowerName = strtolower(basename($path));

            if ($path === '' || $content === '') {
                continue;
            }

            // 1. Manifests (package.json, composer.json, requirements.txt, pyproject.toml, pom.xml, .csproj)
            if ($lowerName === 'package.json' || $lowerName === 'composer.json') {
                $this->parseJsonManifest($path, $content, $scripts, $dependencies, $externalIntegrations);
            } elseif ($lowerName === 'requirements.txt' || $lowerName === 'pyproject.toml') {
                $this->parsePythonManifest($path, $content, $dependencies, $externalIntegrations);
            }

            // 2. PHP / Laravel source analysis
            if ($ext === 'php') {
                $this->analyzePhpFile(
                    $path,
                    $content,
                    $category,
                    $apiEndpoints,
                    $databaseEntities,
                    $controllers,
                    $servicesAndLogic,
                    $externalIntegrations,
                    $testCases
                );
            }

            // 3. TypeScript / JavaScript / React / Vue / Angular / Node.js analysis
            if (in_array($ext, ['ts', 'tsx', 'js', 'jsx', 'mjs', 'vue'], true)) {
                $this->analyzeJsTsFile(
                    $path,
                    $content,
                    $category,
                    $apiEndpoints,
                    $controllers,
                    $servicesAndLogic,
                    $frontendModules,
                    $externalIntegrations,
                    $testCases
                );
            }

            // 4. Python source analysis (Django / FastAPI / Flask)
            if ($ext === 'py') {
                $this->analyzePythonFile(
                    $path,
                    $content,
                    $category,
                    $apiEndpoints,
                    $databaseEntities,
                    $servicesAndLogic,
                    $testCases
                );
            }

            // 5. Java / Spring & C# / .NET analysis
            if (in_array($ext, ['java', 'kt', 'cs'], true)) {
                $this->analyzeJvmDotNetFile(
                    $path,
                    $content,
                    $ext,
                    $apiEndpoints,
                    $databaseEntities,
                    $controllers,
                    $servicesAndLogic,
                    $testCases
                );
            }

            // 6. SQL / Prisma / GraphQL schema files
            if (in_array($ext, ['sql', 'prisma', 'graphql', 'gql'], true)) {
                $this->analyzeSchemaFile($path, $content, $ext, $databaseEntities);
            }
        }

        $inferredNotes = $this->buildInferredObservations(
            $detectedStack,
            $treeSummary,
            $apiEndpoints,
            $databaseEntities,
            $controllers,
            $servicesAndLogic,
            $frontendModules
        );

        return [
            'analyzed_files_count' => count($extractedFiles),
            'confirmed_findings' => [
                'api_endpoints' => array_slice($apiEndpoints, 0, 60),
                'database_entities' => array_slice($databaseEntities, 0, 50),
                'controllers' => array_slice($controllers, 0, 40),
                'services_and_business_logic' => array_slice($servicesAndLogic, 0, 50),
                'frontend_modules' => array_slice($frontendModules, 0, 60),
                'external_integrations' => array_values($externalIntegrations),
                'test_cases' => array_slice($testCases, 0, 40),
                'scripts' => array_slice($scripts, 0, 25),
                'dependencies' => array_slice(array_values(array_unique($dependencies)), 0, 40),
            ],
            'inferred_observations' => $inferredNotes,
            'summary_counts' => [
                'api_endpoints' => count($apiEndpoints),
                'database_entities' => count($databaseEntities),
                'controllers' => count($controllers),
                'services_and_logic' => count($servicesAndLogic),
                'frontend_modules' => count($frontendModules),
                'external_integrations' => count($externalIntegrations),
                'test_cases' => count($testCases),
            ],
            'analyzed_at' => now()->toIso8601String(),
        ];
    }

    /**
     * Group extracted files into size-bounded domain batches so large repositories
     * are processed in structured stages rather than a single unorganized payload.
     *
     * @param  array<int, array<string, mixed>>  $extractedFiles
     * @return array<int, array{batch_id: string, label: string, categories: array<int, string>, file_count: int, total_chars: int, files: array<int, array<string, mixed>>}>
     */
    public function buildBatchedContextForAi(array $extractedFiles, int $maxBatchChars = 55000): array
    {
        $batchDefinitions = [
            [
                'batch_id' => 'architecture_and_backend',
                'label' => 'Batch 1: Manifests, Database Schema, API Routes, Controllers & Business Logic',
                'categories' => ['manifest_and_config', 'database_and_models', 'api_and_routes', 'business_logic'],
            ],
            [
                'batch_id' => 'frontend_and_tests',
                'label' => 'Batch 2: Frontend Components, Pages, Hooks, API Clients & Automated Tests',
                'categories' => ['frontend', 'tests'],
            ],
        ];

        $batches = [];

        foreach ($batchDefinitions as $def) {
            $batchFiles = [];
            $batchChars = 0;

            foreach ($extractedFiles as $file) {
                if (! is_array($file)) {
                    continue;
                }

                $cat = (string) ($file['category'] ?? 'manifest_and_config');
                if (! in_array($cat, $def['categories'], true)) {
                    continue;
                }

                $content = (string) ($file['content'] ?? '');
                $len = mb_strlen($content);

                if ($batchChars + $len > $maxBatchChars) {
                    $remaining = $maxBatchChars - $batchChars;
                    if ($remaining > 800) {
                        $fileCopy = $file;
                        $fileCopy['content'] = mb_substr($content, 0, $remaining)."\n// ... [Batch context limit reached]";
                        $fileCopy['truncated'] = true;
                        $batchFiles[] = $fileCopy;
                        $batchChars += $remaining;
                    }
                    break;
                }

                $batchFiles[] = $file;
                $batchChars += $len;
            }

            if ($batchFiles !== []) {
                $batches[] = [
                    'batch_id' => $def['batch_id'],
                    'label' => $def['label'],
                    'categories' => $def['categories'],
                    'file_count' => count($batchFiles),
                    'total_chars' => $batchChars,
                    'files' => $batchFiles,
                ];
            }
        }

        return $batches;
    }

    /**
     * Format the static analysis findings into a clear Markdown reference block
     * that grounds AI generation and distinguishes Confirmed vs. Inferred findings.
     *
     * @param  array<string, mixed>  $aiAnalysis
     */
    public function formatAnalysisForPrompt(array $aiAnalysis): string
    {
        $confirmed = $aiAnalysis['confirmed_findings'] ?? [];
        $inferred = $aiAnalysis['inferred_observations'] ?? [];

        $lines = [];
        $lines[] = '### Confirmed Static Code Analysis (Verified from Extracted Source Files)';

        // API Endpoints
        $endpoints = is_array($confirmed['api_endpoints'] ?? null) ? $confirmed['api_endpoints'] : [];
        if ($endpoints !== []) {
            $lines[] = "\n#### Confirmed API Routes & Endpoints";
            foreach (array_slice($endpoints, 0, 30) as $ep) {
                $handler = ! empty($ep['handler']) ? " -> `{$ep['handler']}`" : '';
                $lines[] = "- **`{$ep['method']} {$ep['uri']}`**{$handler} (Source: `{$ep['source_file']}`)";
            }
        }

        // Database Entities & Relationships
        $entities = is_array($confirmed['database_entities'] ?? null) ? $confirmed['database_entities'] : [];
        if ($entities !== []) {
            $lines[] = "\n#### Confirmed Database Tables, Models & Relationships";
            foreach (array_slice($entities, 0, 25) as $entity) {
                $cols = ! empty($entity['fields']) ? ' | Fields: `'.implode('`, `', array_slice($entity['fields'], 0, 12)).'`' : '';
                $rels = ! empty($entity['relationships']) ? ' | Relationships: '.implode(', ', $entity['relationships']) : '';
                $lines[] = "- **{$entity['type']}: `{$entity['name']}`**{$cols}{$rels} (Source: `{$entity['source_file']}`)";
            }
        }

        // Controllers
        $controllers = is_array($confirmed['controllers'] ?? null) ? $confirmed['controllers'] : [];
        if ($controllers !== []) {
            $lines[] = "\n#### Confirmed Controllers & Action Handlers";
            foreach (array_slice($controllers, 0, 20) as $ctrl) {
                $methods = ! empty($ctrl['methods']) ? ' — Actions: `'.implode('()`, `', $ctrl['methods']).'()`' : '';
                $lines[] = "- **`{$ctrl['name']}`**{$methods} (Source: `{$ctrl['source_file']}`)";
            }
        }

        // Services & Business Logic
        $services = is_array($confirmed['services_and_business_logic'] ?? null) ? $confirmed['services_and_business_logic'] : [];
        if ($services !== []) {
            $lines[] = "\n#### Confirmed Services, Jobs, Middleware & Business Logic";
            foreach (array_slice($services, 0, 25) as $svc) {
                $methods = ! empty($svc['methods']) ? ' — Methods: `'.implode('()`, `', array_slice($svc['methods'], 0, 10)).'()`' : '';
                $lines[] = "- **`{$svc['name']}`** ({$svc['role']}){$methods} (Source: `{$svc['source_file']}`)";
            }
        }

        // Frontend Modules
        $frontend = is_array($confirmed['frontend_modules'] ?? null) ? $confirmed['frontend_modules'] : [];
        if ($frontend !== []) {
            $lines[] = "\n#### Confirmed Frontend Components, Pages, Hooks & API Clients";
            foreach (array_slice($frontend, 0, 25) as $fe) {
                $details = ! empty($fe['details']) ? " — {$fe['details']}" : '';
                $lines[] = "- **`{$fe['name']}`** [{$fe['type']}]{$details} (Source: `{$fe['source_file']}`)";
            }
        }

        // External Integrations
        $integrations = is_array($confirmed['external_integrations'] ?? null) ? $confirmed['external_integrations'] : [];
        if ($integrations !== []) {
            $lines[] = "\n#### Confirmed External Integrations & SDKs";
            foreach ($integrations as $ext) {
                $lines[] = "- **{$ext['name']}**: {$ext['evidence']} (Source: `{$ext['source_file']}`)";
            }
        }

        // Inferred Observations
        if (is_array($inferred) && $inferred !== []) {
            $lines[] = "\n### Inferred Architectural Observations (From Directory Layout & Manifests)";
            foreach ($inferred as $note) {
                $lines[] = "- {$note}";
            }
        }

        return implode("\n", $lines);
    }

    /**
     * Run a staged pre-analysis pass over Batch 1 when multiple large batches exist,
     * condensing the first batch's findings before the final synthesis call.
     *
     * @param  array<string, mixed>  $batch
     */
    public function summarizeBatchViaOpenRouter(
        array $batch,
        string $repoFullName,
        string $apiKey,
        string $model
    ): ?string {
        $files = $batch['files'] ?? [];
        if (! is_array($files) || $files === []) {
            return null;
        }

        $baseUrl = rtrim((string) config('services.openrouter.api_url', 'https://openrouter.ai/api/v1'), '/');
        $timeout = (int) config('services.openrouter.timeout', 60);

        $codeBlocks = '';
        foreach ($files as $file) {
            $codeBlocks .= "\n### File: `{$file['path']}` ({$file['role']})\n```\n{$file['content']}\n```\n";
        }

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
                    'temperature' => 0.2,
                    'messages' => [
                        [
                            'role' => 'system',
                            'content' => 'You are a technical code analyzer for DocuForgeAI. Summarize the exact technical facts (routes, database schemas, models, controllers, services, and workflows) found in this source batch. Cite the exact `[file_path]` for every finding. Never invent features not present in the source code.',
                        ],
                        [
                            'role' => 'user',
                            'content' => "Repository: `{$repoFullName}`\nBatch: {$batch['label']}\n\n{$codeBlocks}",
                        ],
                    ],
                ]);

            if ($response->successful()) {
                $summary = trim((string) ($response->json('choices.0.message.content') ?? ''));

                return $summary !== '' ? $summary : null;
            }
        } catch (\Throwable) {
            return null;
        }

        return null;
    }

    /**
     * Parse package.json or composer.json for scripts, dependencies, and external integrations.
     *
     * @param  array<int, array{name: string, command: string, source_file: string}>  $scripts
     * @param  array<int, string>  $dependencies
     * @param  array<string, array{name: string, evidence: string, source_file: string}>  $externalIntegrations
     */
    private function parseJsonManifest(
        string $path,
        string $content,
        array &$scripts,
        array &$dependencies,
        array &$externalIntegrations
    ): void {
        $json = json_decode($content, true);
        if (! is_array($json)) {
            return;
        }

        if (is_array($json['scripts'] ?? null)) {
            foreach ($json['scripts'] as $name => $cmd) {
                if (is_string($cmd)) {
                    $scripts[] = [
                        'name' => (string) $name,
                        'command' => $cmd,
                        'source_file' => $path,
                    ];
                }
            }
        }

        $depGroups = [
            $json['dependencies'] ?? [],
            $json['devDependencies'] ?? [],
            $json['require'] ?? [],
            $json['require-dev'] ?? [],
        ];

        $knownIntegrations = [
            'laravel/sanctum' => ['Laravel Sanctum', 'Token & SPA authentication package in composer.json'],
            'laravel/passport' => ['Laravel Passport', 'OAuth2 server authentication package in composer.json'],
            'laravel/horizon' => ['Laravel Horizon', 'Redis queue supervisor in composer.json'],
            'laravel/cashier' => ['Stripe / Cashier', 'Subscription billing integration in composer.json'],
            'stripe/stripe-php' => ['Stripe API', 'Stripe payment SDK in composer.json'],
            'stripe' => ['Stripe API', 'Stripe SDK in package.json'],
            'openai' => ['OpenAI SDK', 'OpenAI client library in manifest'],
            '@tanstack/react-query' => ['TanStack Query', 'Async server-state caching & synchronization in package.json'],
            'axios' => ['Axios HTTP Client', 'Promise-based HTTP client in package.json'],
            'prisma' => ['Prisma ORM', 'Prisma database toolkit in package.json'],
            '@prisma/client' => ['Prisma Client', 'Type-safe database client in package.json'],
            '@supabase/supabase-js' => ['Supabase', 'Supabase client SDK in package.json'],
            'firebase' => ['Firebase', 'Google Firebase SDK in package.json'],
            'redis' => ['Redis', 'Redis client dependency in manifest'],
            'predis/predis' => ['Redis (Predis)', 'Redis PHP client in composer.json'],
            'guzzlehttp/guzzle' => ['Guzzle HTTP', 'PHP HTTP client in composer.json'],
        ];

        foreach ($depGroups as $group) {
            if (! is_array($group)) {
                continue;
            }
            foreach ($group as $pkg => $version) {
                $pkgName = (string) $pkg;
                if ($pkgName === 'php' || str_starts_with($pkgName, 'ext-')) {
                    continue;
                }
                $dependencies[] = $pkgName;

                $lowerPkg = strtolower($pkgName);
                if (isset($knownIntegrations[$lowerPkg])) {
                    [$label, $evidence] = $knownIntegrations[$lowerPkg];
                    $externalIntegrations[$lowerPkg] = [
                        'name' => $label,
                        'evidence' => "{$evidence} (`{$pkgName}: {$version}`)",
                        'source_file' => $path,
                    ];
                }
            }
        }
    }

    /**
     * Parse requirements.txt or pyproject.toml for Python dependencies.
     *
     * @param  array<int, string>  $dependencies
     * @param  array<string, array{name: string, evidence: string, source_file: string}>  $externalIntegrations
     */
    private function parsePythonManifest(
        string $path,
        string $content,
        array &$dependencies,
        array &$externalIntegrations
    ): void {
        if (preg_match_all('/^([a-zA-Z0-9_\-\.]+)\s*(?:[=<>!~]=|\s*$)/m', $content, $matches)) {
            foreach (array_slice($matches[1], 0, 25) as $pkg) {
                $pkgName = trim($pkg);
                if ($pkgName !== '' && ! in_array(strtolower($pkgName), ['name', 'version', 'description', 'python'], true)) {
                    $dependencies[] = $pkgName;
                }
            }
        }
    }

    /**
     * Extract confirmed routes, migrations, models, relationships, controllers, services, and tests from PHP files.
     *
     * @param  array<int, array<string, mixed>>  $apiEndpoints
     * @param  array<int, array<string, mixed>>  $databaseEntities
     * @param  array<int, array<string, mixed>>  $controllers
     * @param  array<int, array<string, mixed>>  $servicesAndLogic
     * @param  array<string, array{name: string, evidence: string, source_file: string}>  $externalIntegrations
     * @param  array<int, array<string, mixed>>  $testCases
     */
    private function analyzePhpFile(
        string $path,
        string $content,
        string $category,
        array &$apiEndpoints,
        array &$databaseEntities,
        array &$controllers,
        array &$servicesAndLogic,
        array &$externalIntegrations,
        array &$testCases
    ): void {
        $lowerPath = strtolower($path);

        // 1. Laravel Routes: Route::get('/path', [Controller::class, 'method'])
        if (preg_match_all(
            '/Route::(get|post|put|patch|delete|options|any|apiResource|resource)\s*\(\s*[\'"]([^\'"]+)[\'"](?:\s*,\s*(?:\[\s*([A-Za-z0-9_\\\\]+)::class\s*,\s*[\'"]([A-Za-z0-9_]+)[\'"]\s*\]|[\'"]([^\'"]+)[\'"]))?/i',
            $content,
            $routeMatches,
            PREG_SET_ORDER
        )) {
            foreach ($routeMatches as $m) {
                $verb = strtoupper($m[1]);
                $uri = $m[2];
                $handler = '';
                if (! empty($m[3]) && ! empty($m[4])) {
                    $shortClass = basename(str_replace('\\', '/', $m[3]));
                    $handler = "{$shortClass}@{$m[4]}";
                } elseif (! empty($m[5])) {
                    $handler = $m[5];
                }

                $apiEndpoints[] = [
                    'method' => $verb,
                    'uri' => $uri,
                    'handler' => $handler ?: 'Closure / Route Group',
                    'source_file' => $path,
                ];
            }
        }

        // 2. Database Migrations: Schema::create('table_name', ...)
        if (preg_match_all('/Schema::create\s*\(\s*[\'"]([^\'"]+)[\'"]\s*,\s*function[^{]*\{([\s\S]*?)\}\s*\)/i', $content, $tableMatches, PREG_SET_ORDER)) {
            foreach ($tableMatches as $tm) {
                $tableName = $tm[1];
                $body = $tm[2];
                $columns = [];
                $relationships = [];

                if (preg_match_all('/\$table->([a-zA-Z]+)\s*\(\s*[\'"]([^\'"]+)[\'"]/i', $body, $colMatches, PREG_SET_ORDER)) {
                    foreach ($colMatches as $cm) {
                        $colType = $cm[1];
                        $colName = $cm[2];
                        if (in_array($colType, ['index', 'unique', 'primary', 'foreign'], true)) {
                            continue;
                        }
                        $columns[] = "{$colName} ({$colType})";
                        if ($colType === 'foreignId' || str_ends_with($colName, '_id')) {
                            $relationships[] = "FK `{$colName}`";
                        }
                    }
                }

                $databaseEntities[] = [
                    'type' => 'Migration Table',
                    'name' => $tableName,
                    'fields' => array_slice(array_values(array_unique($columns)), 0, 18),
                    'relationships' => array_values(array_unique($relationships)),
                    'source_file' => $path,
                ];
            }
        }

        // 3. PHP Class Extraction
        $className = null;
        $extendsClass = null;
        if (preg_match('/class\s+([A-Za-z0-9_]+)(?:\s+extends\s+([A-Za-z0-9_\\\\]+))?/i', $content, $classMatch)) {
            $className = $classMatch[1];
            $extendsClass = isset($classMatch[2]) ? basename(str_replace('\\', '/', $classMatch[2])) : null;
        }

        // Public methods
        $publicMethods = [];
        if (preg_match_all('/public\s+function\s+([A-Za-z0-9_]+)\s*\(/i', $content, $methodMatches)) {
            foreach ($methodMatches[1] as $fn) {
                if ($fn !== '__construct') {
                    $publicMethods[] = $fn;
                }
            }
        }

        // Eloquent Models & Relationships
        if ($className !== null && (
            in_array($extendsClass, ['Model', 'Authenticatable', 'Pivot'], true) ||
            str_contains($lowerPath, '/models/')
        )) {
            $relationships = [];
            if (preg_match_all('/function\s+([A-Za-z0-9_]+)\s*\([^)]*\)[^{]*\{\s*return\s+\$this->(hasMany|belongsTo|belongsToMany|hasOne|morphMany|morphTo|hasManyThrough)\s*\(\s*([A-Za-z0-9_\\\\]+)::class/i', $content, $relMatches, PREG_SET_ORDER)) {
                foreach ($relMatches as $rm) {
                    $relMethod = $rm[1];
                    $relType = $rm[2];
                    $targetModel = basename(str_replace('\\', '/', $rm[3]));
                    $relationships[] = "`{$relMethod}()` ({$relType} -> `{$targetModel}`)";
                }
            }

            $fillable = [];
            if (preg_match('/#\[Fillable\(\[([^\]]+)\]\)\]/i', $content, $attrMatch) ||
                preg_match('/\$fillable\s*=\s*\[([^\]]+)\]/i', $content, $attrMatch)) {
                if (preg_match_all('/[\'"]([^\'"]+)[\'"]/', $attrMatch[1], $fieldMatches)) {
                    $fillable = $fieldMatches[1];
                }
            }

            $databaseEntities[] = [
                'type' => 'Eloquent Model',
                'name' => $className,
                'fields' => array_slice($fillable, 0, 18),
                'relationships' => $relationships,
                'source_file' => $path,
            ];

            return;
        }

        // Controllers
        if ($className !== null && (str_ends_with($className, 'Controller') || str_contains($lowerPath, '/controllers/'))) {
            $controllers[] = [
                'name' => $className,
                'methods' => array_slice($publicMethods, 0, 15),
                'source_file' => $path,
            ];

            return;
        }

        // Services, Jobs, Middleware, Requests, Exceptions
        if ($className !== null && $category === 'business_logic') {
            $role = 'Business Logic Class';
            if (str_ends_with($className, 'Service')) {
                $role = 'Service Class';
            } elseif (str_ends_with($className, 'Job') || str_contains($lowerPath, '/jobs/')) {
                $role = 'Background Job';
            } elseif (str_contains($lowerPath, '/middleware/')) {
                $role = 'HTTP Middleware';
            } elseif (str_ends_with($className, 'Request') || str_contains($lowerPath, '/requests/')) {
                $role = 'Form Request Validator';
            }

            $servicesAndLogic[] = [
                'name' => $className,
                'role' => $role,
                'methods' => array_slice($publicMethods, 0, 12),
                'source_file' => $path,
            ];
        }

        // External HTTP integrations in PHP services/config
        if (str_contains($content, 'api.github.com') || str_contains($content, "config('services.github")) {
            $externalIntegrations['github_rest_api'] = [
                'name' => 'GitHub REST API',
                'evidence' => 'HTTP client integration targeting api.github.com',
                'source_file' => $path,
            ];
        }
        if (str_contains($content, 'openrouter.ai') || str_contains($content, "config('services.openrouter")) {
            $externalIntegrations['openrouter_ai'] = [
                'name' => 'OpenRouter AI API',
                'evidence' => 'Chat Completions integration targeting openrouter.ai/api/v1',
                'source_file' => $path,
            ];
        }

        // Pest / PHPUnit Tests
        if ($category === 'tests') {
            if (preg_match_all('/(?:test|it)\s*\(\s*[\'"]([^\'"]+)[\'"]/i', $content, $pestMatches)) {
                foreach (array_slice($pestMatches[1], 0, 10) as $testTitle) {
                    $testCases[] = [
                        'name' => $testTitle,
                        'framework' => 'Pest PHP',
                        'source_file' => $path,
                    ];
                }
            } elseif ($className !== null) {
                foreach ($publicMethods as $fn) {
                    if (str_starts_with($fn, 'test')) {
                        $testCases[] = [
                            'name' => "{$className}::{$fn}",
                            'framework' => 'PHPUnit',
                            'source_file' => $path,
                        ];
                    }
                }
            }
        }
    }

    /**
     * Extract confirmed components, pages, hooks, API clients, Express/NestJS routes, and tests from JS/TS/Vue files.
     *
     * @param  array<int, array<string, mixed>>  $apiEndpoints
     * @param  array<int, array<string, mixed>>  $controllers
     * @param  array<int, array<string, mixed>>  $servicesAndLogic
     * @param  array<int, array<string, mixed>>  $frontendModules
     * @param  array<string, array{name: string, evidence: string, source_file: string}>  $externalIntegrations
     * @param  array<int, array<string, mixed>>  $testCases
     */
    private function analyzeJsTsFile(
        string $path,
        string $content,
        string $category,
        array &$apiEndpoints,
        array &$controllers,
        array &$servicesAndLogic,
        array &$frontendModules,
        array &$externalIntegrations,
        array &$testCases
    ): void {
        $lowerPath = strtolower($path);
        $baseName = pathinfo($path, PATHINFO_FILENAME);

        // 1. Express / Fastify / Hono route definitions: router.get('/path', ...) or app.post('/path', ...)
        if (preg_match_all('/\b(?:app|router|server|api)\.(get|post|put|patch|delete)\s*\(\s*[\'"`]([^\'"`]+)[\'"`]/i', $content, $expressMatches, PREG_SET_ORDER)) {
            foreach ($expressMatches as $em) {
                $uri = $em[2];
                // Distinguish backend route declaration from frontend axios.get('/v1/...')
                if (str_contains($lowerPath, 'route') || str_contains($lowerPath, 'server') || str_contains($lowerPath, 'controller') || $category === 'api_and_routes') {
                    $apiEndpoints[] = [
                        'method' => strtoupper($em[1]),
                        'uri' => $uri,
                        'handler' => $baseName,
                        'source_file' => $path,
                    ];
                }
            }
        }

        // 2. NestJS Decorators: @Controller('prefix') + @Get('path')
        if (preg_match('/@Controller\s*\(\s*[\'"`]?([^\'"`\)]*)[\'"`]?\s*\)/', $content, $nestCtrl)) {
            $prefix = trim($nestCtrl[1], '/');
            if (preg_match_all('/@(Get|Post|Put|Patch|Delete)\s*\(\s*[\'"`]?([^\'"`\)]*)[\'"`]?\s*\)\s*(?:async\s+)?([A-Za-z0-9_]+)\s*\(/', $content, $nestRoutes, PREG_SET_ORDER)) {
                $methods = [];
                foreach ($nestRoutes as $nr) {
                    $verb = strtoupper($nr[1]);
                    $subPath = trim($nr[2], '/');
                    $fullUri = '/'.trim($prefix.'/'.$subPath, '/');
                    $methods[] = $nr[3];
                    $apiEndpoints[] = [
                        'method' => $verb,
                        'uri' => $fullUri,
                        'handler' => "{$baseName}.{$nr[3]}()",
                        'source_file' => $path,
                    ];
                }
                $controllers[] = [
                    'name' => $baseName,
                    'methods' => $methods,
                    'source_file' => $path,
                ];
            }
        }

        // 3. Frontend API Client calls (axios / fetch / apiClient)
        $clientCalls = [];
        if (preg_match_all('/(?:apiClient|axios|http|api)\.(get|post|put|patch|delete)\s*(?:<[^>]+>)?\s*\(\s*[\'"`]([^\'"`]+)[\'"`]/i', $content, $clientMatches, PREG_SET_ORDER)) {
            foreach ($clientMatches as $cm) {
                $clientCalls[] = strtoupper($cm[1]).' '.$cm[2];
            }
        }

        // 4. Exported symbols (functions, components, hooks, types)
        $exports = [];
        if (preg_match_all('/export\s+(?:default\s+)?(?:async\s+)?(?:function|const|class)\s+([A-Za-z0-9_]+)/', $content, $exportMatches)) {
            $exports = array_values(array_unique($exportMatches[1]));
        }

        // Classify Frontend module
        if ($category === 'frontend' || $clientCalls !== [] || str_ends_with($lowerPath, '.tsx') || str_ends_with($lowerPath, '.jsx') || str_ends_with($lowerPath, '.vue')) {
            $moduleType = 'UI Component';
            if (str_contains($lowerPath, '/pages/') || str_contains($lowerPath, '/views/') || str_ends_with($baseName, 'Page')) {
                $moduleType = 'Page / Route View';
            } elseif (str_starts_with($baseName, 'use') || str_contains($lowerPath, '/hooks/')) {
                $moduleType = 'Custom Hook';
            } elseif (str_contains($lowerPath, '/context') || str_ends_with($baseName, 'Context') || str_ends_with($baseName, 'Provider')) {
                $moduleType = 'State Context / Provider';
            } elseif (str_contains($lowerPath, '/api/') || str_contains($lowerPath, '/services/') || $clientCalls !== []) {
                $moduleType = 'API Client Module';
            } elseif (str_contains($lowerPath, '/store') || str_contains($lowerPath, '/slices/')) {
                $moduleType = 'State Store';
            }

            $detailParts = [];
            if ($exports !== []) {
                $detailParts[] = 'Exports: `'.implode('`, `', array_slice($exports, 0, 6)).'`';
            }
            if ($clientCalls !== []) {
                $detailParts[] = 'API Calls: `'.implode('`, `', array_slice(array_unique($clientCalls), 0, 6)).'`';
            }

            $frontendModules[] = [
                'name' => $baseName,
                'type' => $moduleType,
                'details' => implode(' | ', $detailParts),
                'source_file' => $path,
            ];
        } elseif ($category === 'business_logic' && $exports !== []) {
            $servicesAndLogic[] = [
                'name' => $baseName,
                'role' => 'TypeScript/JavaScript Module',
                'methods' => array_slice($exports, 0, 10),
                'source_file' => $path,
            ];
        }

        // 5. JS/TS Tests (Vitest / Jest / Playwright)
        if ($category === 'tests') {
            if (preg_match_all('/\b(?:it|test|describe)\s*\(\s*[\'"`]([^\'"`]+)[\'"`]/', $content, $jsTests)) {
                foreach (array_slice($jsTests[1], 0, 10) as $title) {
                    $testCases[] = [
                        'name' => $title,
                        'framework' => 'Jest / Vitest',
                        'source_file' => $path,
                    ];
                }
            }
        }
    }

    /**
     * Extract confirmed routes, models, and services from Python files (FastAPI / Flask / Django).
     *
     * @param  array<int, array<string, mixed>>  $apiEndpoints
     * @param  array<int, array<string, mixed>>  $databaseEntities
     * @param  array<int, array<string, mixed>>  $servicesAndLogic
     * @param  array<int, array<string, mixed>>  $testCases
     */
    private function analyzePythonFile(
        string $path,
        string $content,
        string $category,
        array &$apiEndpoints,
        array &$databaseEntities,
        array &$servicesAndLogic,
        array &$testCases
    ): void {
        // FastAPI / Flask decorators: @app.get('/path') or @router.post('/path')
        if (preg_match_all('/@(?:app|router|bp|api)\.(get|post|put|patch|delete|route)\s*\(\s*[\'"]([^\'"]+)[\'"]/i', $content, $pyRoutes, PREG_SET_ORDER)) {
            foreach ($pyRoutes as $pr) {
                $apiEndpoints[] = [
                    'method' => strtoupper($pr[1]),
                    'uri' => $pr[2],
                    'handler' => basename($path),
                    'source_file' => $path,
                ];
            }
        }

        // Django urlpatterns: path('users/', views.user_list)
        if (preg_match_all('/\bpath\s*\(\s*[\'"]([^\'"]+)[\'"]\s*,\s*([A-Za-z0-9_\.]+)/', $content, $djRoutes, PREG_SET_ORDER)) {
            foreach ($djRoutes as $dr) {
                $apiEndpoints[] = [
                    'method' => 'ANY',
                    'uri' => '/'.ltrim($dr[1], '/'),
                    'handler' => $dr[2],
                    'source_file' => $path,
                ];
            }
        }

        // Django / SQLAlchemy / Pydantic Models
        if (preg_match_all('/class\s+([A-Za-z0-9_]+)\s*\(\s*([^)]*(?:Model|Base|BaseModel)[^)]*)\s*\)\s*:/', $content, $pyModels, PREG_SET_ORDER)) {
            foreach ($pyModels as $pm) {
                $databaseEntities[] = [
                    'type' => 'Python Model ('.$pm[2].')',
                    'name' => $pm[1],
                    'fields' => [],
                    'relationships' => [],
                    'source_file' => $path,
                ];
            }
        }

        // Python functions / classes in business logic
        if ($category === 'business_logic') {
            $fns = [];
            if (preg_match_all('/def\s+([a-zA-Z0-9_]+)\s*\(/', $content, $fnMatches)) {
                foreach ($fnMatches[1] as $fn) {
                    if (! str_starts_with($fn, '_')) {
                        $fns[] = $fn;
                    }
                }
            }
            if ($fns !== []) {
                $servicesAndLogic[] = [
                    'name' => basename($path),
                    'role' => 'Python Service / Module',
                    'methods' => array_slice($fns, 0, 12),
                    'source_file' => $path,
                ];
            }
        }

        if ($category === 'tests' && preg_match_all('/def\s+(test_[a-zA-Z0-9_]+)\s*\(/', $content, $pyTests)) {
            foreach (array_slice($pyTests[1], 0, 10) as $testFn) {
                $testCases[] = [
                    'name' => $testFn,
                    'framework' => 'Pytest / Unittest',
                    'source_file' => $path,
                ];
            }
        }
    }

    /**
     * Extract confirmed controllers, endpoints, entities, and services from Java/Spring and C#/.NET files.
     *
     * @param  array<int, array<string, mixed>>  $apiEndpoints
     * @param  array<int, array<string, mixed>>  $databaseEntities
     * @param  array<int, array<string, mixed>>  $controllers
     * @param  array<int, array<string, mixed>>  $servicesAndLogic
     * @param  array<int, array<string, mixed>>  $testCases
     */
    private function analyzeJvmDotNetFile(
        string $path,
        string $content,
        string $ext,
        array &$apiEndpoints,
        array &$databaseEntities,
        array &$controllers,
        array &$servicesAndLogic,
        array &$testCases
    ): void {
        $baseName = pathinfo($path, PATHINFO_FILENAME);

        // Java Spring @GetMapping / @PostMapping
        if (preg_match_all('/@(Get|Post|Put|Patch|Delete|Request)Mapping\s*\(\s*(?:value\s*=\s*)?[\'"]([^\'"]+)[\'"]/i', $content, $springRoutes, PREG_SET_ORDER)) {
            foreach ($springRoutes as $sr) {
                $apiEndpoints[] = [
                    'method' => strtoupper($sr[1]),
                    'uri' => $sr[2],
                    'handler' => $baseName,
                    'source_file' => $path,
                ];
            }
        }

        // C# ASP.NET [HttpGet("route")] or app.MapGet("/route", ...)
        if (preg_match_all('/\[Http(Get|Post|Put|Patch|Delete)\s*(?:\(\s*[\'"]([^\'"]*)[\'"]\s*\))?\]/i', $content, $csRoutes, PREG_SET_ORDER)) {
            foreach ($csRoutes as $cr) {
                $apiEndpoints[] = [
                    'method' => strtoupper($cr[1]),
                    'uri' => $cr[2] ?? '/'.strtolower(str_replace('Controller', '', $baseName)),
                    'handler' => $baseName,
                    'source_file' => $path,
                ];
            }
        }

        if (str_ends_with($baseName, 'Controller')) {
            $controllers[] = [
                'name' => $baseName,
                'methods' => [],
                'source_file' => $path,
            ];
        } elseif (str_ends_with($baseName, 'Service') || str_ends_with($baseName, 'Repository')) {
            $servicesAndLogic[] = [
                'name' => $baseName,
                'role' => $ext === 'cs' ? '.NET Service/Repository' : 'Spring Service/Repository',
                'methods' => [],
                'source_file' => $path,
            ];
        } elseif (str_contains($content, '@Entity') || str_contains($content, 'DbSet<')) {
            $databaseEntities[] = [
                'type' => $ext === 'cs' ? 'EF Core Entity' : 'JPA Entity',
                'name' => $baseName,
                'fields' => [],
                'relationships' => [],
                'source_file' => $path,
            ];
        }
    }

    /**
     * Extract tables and models from SQL, Prisma, or GraphQL schema files.
     *
     * @param  array<int, array<string, mixed>>  $databaseEntities
     */
    private function analyzeSchemaFile(
        string $path,
        string $content,
        string $ext,
        array &$databaseEntities
    ): void {
        if ($ext === 'prisma' && preg_match_all('/model\s+([A-Za-z0-9_]+)\s*\{([\s\S]*?)\}/', $content, $prismaModels, PREG_SET_ORDER)) {
            foreach ($prismaModels as $pm) {
                $fields = [];
                foreach (explode("\n", trim($pm[2])) as $line) {
                    $trimmed = trim($line);
                    if ($trimmed !== '' && ! str_starts_with($trimmed, '//') && ! str_starts_with($trimmed, '@@')) {
                        $parts = preg_split('/\s+/', $trimmed);
                        if (! empty($parts[0]) && ! empty($parts[1])) {
                            $fields[] = "{$parts[0]} ({$parts[1]})";
                        }
                    }
                }
                $databaseEntities[] = [
                    'type' => 'Prisma Model',
                    'name' => $pm[1],
                    'fields' => array_slice($fields, 0, 15),
                    'relationships' => [],
                    'source_file' => $path,
                ];
            }
        } elseif ($ext === 'sql' && preg_match_all('/CREATE\s+TABLE\s+(?:IF\s+NOT\s+EXISTS\s+)?[`"\']?([A-Za-z0-9_]+)[`"\']?/i', $content, $sqlTables)) {
            foreach ($sqlTables[1] as $tableName) {
                $databaseEntities[] = [
                    'type' => 'SQL Table',
                    'name' => $tableName,
                    'fields' => [],
                    'relationships' => [],
                    'source_file' => $path,
                ];
            }
        }
    }

    /**
     * Build explicit notes distinguishing what was inferred from repository structure
     * vs. what was directly confirmed in extracted source files.
     *
     * @param  array<string, mixed>  $detectedStack
     * @param  array<string, mixed>  $treeSummary
     * @param  array<int, mixed>  $apiEndpoints
     * @param  array<int, mixed>  $databaseEntities
     * @param  array<int, mixed>  $controllers
     * @param  array<int, mixed>  $servicesAndLogic
     * @param  array<int, mixed>  $frontendModules
     * @return array<int, string>
     */
    private function buildInferredObservations(
        array $detectedStack,
        array $treeSummary,
        array $apiEndpoints,
        array $databaseEntities,
        array $controllers,
        array $servicesAndLogic,
        array $frontendModules
    ): array {
        $notes = [];
        $projectType = (string) ($detectedStack['project_type'] ?? 'General Software Repository');
        $frameworks = is_array($detectedStack['frameworks'] ?? null) ? $detectedStack['frameworks'] : [];

        if ($frameworks !== []) {
            $notes[] = 'Inferred Stack Profile: **'.$projectType.'** detected via project manifests and directory conventions ('.implode(', ', $frameworks).').';
        }

        if ($apiEndpoints === [] && $frontendModules !== []) {
            $notes[] = 'No backend server route declarations were found in the extracted files; repository appears to be a client-side SPA or frontend library communicating with external APIs.';
        }

        if ($databaseEntities === [] && ($apiEndpoints !== [] || $servicesAndLogic !== [])) {
            $notes[] = 'No database migration or ORM model files were present in the extracted source set; persistence may be handled externally, statelessly, or in non-standard paths.';
        }

        if ((bool) ($treeSummary['truncated_by_github'] ?? false)) {
            $notes[] = 'GitHub reported the recursive tree as truncated due to extreme repository size; analysis reflects the highest-priority architectural files discovered.';
        }

        return $notes;
    }
}
