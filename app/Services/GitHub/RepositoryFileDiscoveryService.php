<?php

declare(strict_types=1);

namespace App\Services\GitHub;

class RepositoryFileDiscoveryService
{
    /**
     * Directories that must always be excluded from source code extraction.
     *
     * @var array<int, string>
     */
    private const EXCLUDED_DIRECTORIES = [
        'node_modules',
        'vendor',
        'dist',
        'build',
        'out',
        '.git',
        '.github/ISSUE_TEMPLATE',
        '.next',
        '.nuxt',
        '.output',
        '.svelte-kit',
        '.cache',
        '.parcel-cache',
        '.turbo',
        '.idea',
        '.vscode',
        '.fleet',
        'coverage',
        'storage/framework',
        'storage/logs',
        'storage/app',
        'bootstrap/cache',
        'public/build',
        'public/hot',
        'public/vendor',
        'public/storage',
        'target',
        'bin',
        'obj',
        'packages',
        '__pycache__',
        '.pytest_cache',
        '.mypy_cache',
        '.ruff_cache',
        '.tox',
        '.venv',
        'venv',
        'env',
        'bower_components',
        '.gradle',
        '.mvn',
        '.terraform',
    ];

    /**
     * Lock files and generated artifacts excluded by default.
     *
     * @var array<int, string>
     */
    private const EXCLUDED_FILENAMES = [
        'package-lock.json',
        'pnpm-lock.yaml',
        'yarn.lock',
        'bun.lockb',
        'composer.lock',
        'poetry.lock',
        'pipfile.lock',
        'cargo.lock',
        'gemfile.lock',
        'mix-manifest.json',
        '.ds_store',
        'thumbs.db',
    ];

    /**
     * Binary, media, archive, and compiled file extensions excluded from text extraction.
     *
     * @var array<int, string>
     */
    private const EXCLUDED_EXTENSIONS = [
        'png', 'jpg', 'jpeg', 'gif', 'svg', 'ico', 'webp', 'bmp', 'tiff', 'avif',
        'woff', 'woff2', 'ttf', 'eot', 'otf',
        'mp4', 'webm', 'mov', 'avi', 'mp3', 'wav', 'ogg',
        'pdf', 'doc', 'docx', 'xls', 'xlsx', 'ppt', 'pptx',
        'zip', 'tar', 'gz', 'tgz', 'rar', '7z', 'bz2',
        'exe', 'dll', 'so', 'dylib', 'bin', 'o', 'a', 'lib',
        'jar', 'war', 'ear', 'class', 'pyc', 'pyo', 'pyd',
        'sqlite', 'sqlite3', 'db', 'mdb',
        'lock', 'map', 'wasm',
    ];

    /**
     * Supported source and configuration file extensions.
     *
     * @var array<int, string>
     */
    private const SOURCE_EXTENSIONS = [
        'php', 'ts', 'tsx', 'js', 'jsx', 'mjs', 'cjs', 'vue',
        'py', 'java', 'kt', 'cs', 'go', 'rs', 'rb',
        'json', 'yaml', 'yml', 'toml', 'xml', 'sql', 'prisma', 'graphql', 'gql',
        'md', 'rst', 'txt', 'css', 'scss',
    ];

    /**
     * Category quotas to ensure balanced architectural representation when selecting files.
     *
     * @var array<string, int>
     */
    private const CATEGORY_QUOTAS = [
        'manifest_and_config' => 5,
        'api_and_routes' => 7,
        'database_and_models' => 6,
        'business_logic' => 6,
        'frontend' => 6,
        'tests' => 3,
    ];

    /**
     * Discover frameworks/stack, filter the recursive Git tree, categorize eligible files,
     * and select the highest-priority files for source code extraction.
     *
     * @param  array<int, array<string, mixed>>  $rawTree
     * @param  array<string, mixed>  $languages
     * @param  array<int, array<string, mixed>>  $decodedManifests
     * @return array{
     *     detected_stack: array{
     *         project_types: array<int, string>,
     *         frameworks: array<int, string>,
     *         primary_ecosystems: array<int, string>,
     *         signals: array<int, string>
     *     },
     *     stats: array{
     *         total_tree_entries: int,
     *         total_files: int,
     *         total_directories: int,
     *         excluded_files_count: int,
     *         eligible_source_files_count: int,
     *         selected_for_extraction_count: int
     *     },
     *     categorized_inventory: array<string, array<int, array{path: string, size: int, sha: string|null, priority: int, reason: string}>>,
     *     selected_files: array<int, array{path: string, category: string, size: int, sha: string|null, priority: int, reason: string}>
     * }
     */
    public function discover(
        array $rawTree,
        ?string $primaryLanguage = null,
        array $languageBreakdown = [],
        array $decodedManifests = [],
        ?int $maxFiles = null,
        ?int $maxFileSizeBytes = null
    ): array {
        $effectiveMaxFiles = $maxFiles ?? (int) config('services.github.max_extracted_files', 28);
        $effectiveMaxSize = $maxFileSizeBytes ?? (int) config('services.github.max_file_size_bytes', 100000);

        $detectedStack = $this->detectStack(
            $rawTree,
            ['primary' => $primaryLanguage, 'breakdown' => $languageBreakdown],
            $decodedManifests
        );

        $categorized = [
            'manifest_and_config' => [],
            'api_and_routes' => [],
            'database_and_models' => [],
            'business_logic' => [],
            'frontend' => [],
            'tests' => [],
        ];

        $totalFiles = 0;
        $totalDirs = 0;
        $excludedCount = 0;
        $eligibleCount = 0;

        foreach ($rawTree as $node) {
            if (! is_array($node)) {
                continue;
            }

            $path = trim((string) ($node['path'] ?? ''), '/');
            $type = (string) ($node['type'] ?? 'blob');
            $size = (int) ($node['size'] ?? 0);
            $sha = isset($node['sha']) ? (string) $node['sha'] : null;

            if ($path === '') {
                continue;
            }

            if ($type === 'tree') {
                $totalDirs++;

                continue;
            }

            $totalFiles++;

            if ($this->shouldExcludePath($path, $size, $effectiveMaxSize)) {
                $excludedCount++;

                continue;
            }

            $classification = $this->classifyAndScoreFile($path, $size, $detectedStack['frameworks']);
            if ($classification === null) {
                $excludedCount++;

                continue;
            }

            $eligibleCount++;
            $category = $classification['category'];

            $categorized[$category][] = [
                'path' => $path,
                'name' => basename($path),
                'role' => $classification['reason'],
                'size' => $size,
                'sha' => $sha,
                'priority' => $classification['priority'],
                'reason' => $classification['reason'],
            ];
        }

        // Sort each category descending by priority score, then prefers shallower paths
        foreach ($categorized as $cat => &$items) {
            usort($items, function (array $a, array $b): int {
                if ($b['priority'] !== $a['priority']) {
                    return $b['priority'] <=> $a['priority'];
                }
                $depthA = substr_count($a['path'], '/');
                $depthB = substr_count($b['path'], '/');
                if ($depthA !== $depthB) {
                    return $depthA <=> $depthB;
                }

                return strcmp($a['path'], $b['path']);
            });
        }
        unset($items);

        $selectedFiles = $this->selectBalancedFiles($categorized, $effectiveMaxFiles);

        // Trim inventory per category to top 40 entries for clean JSON persistence
        $trimmedInventory = [];
        foreach ($categorized as $cat => $items) {
            $trimmedInventory[$cat] = array_slice($items, 0, 40);
        }

        return [
            'detected_stack' => $detectedStack,
            'stats' => [
                'total_tree_nodes' => count($rawTree),
                'total_blobs' => $totalFiles,
                'excluded_files' => $excludedCount,
                'eligible_files' => $eligibleCount,
                'selected_for_extraction' => count($selectedFiles),
                'total_tree_entries' => count($rawTree),
                'total_files' => $totalFiles,
                'total_directories' => $totalDirs,
                'excluded_files_count' => $excludedCount,
                'eligible_source_files_count' => $eligibleCount,
                'selected_for_extraction_count' => count($selectedFiles),
            ],
            'categorized_inventory' => $trimmedInventory,
            'selected_files' => $selectedFiles,
        ];
    }

    /**
     * Determine whether a file path should be excluded from source code extraction.
     */
    public function shouldExcludePath(string $path, int $size = 100, int $maxFileSizeBytes = 100000): bool
    {
        if ($size <= 0 || $size > $maxFileSizeBytes) {
            return true;
        }

        $normalized = strtolower(str_replace('\\', '/', trim($path, '/')));
        $basename = basename($normalized);

        if (in_array($basename, self::EXCLUDED_FILENAMES, true)) {
            return true;
        }

        // Exclude minified and bundle files
        if (
            str_ends_with($basename, '.min.js')
            || str_ends_with($basename, '.min.css')
            || str_ends_with($basename, '.bundle.js')
            || str_ends_with($basename, '.chunk.js')
            || (str_ends_with($basename, '.d.ts') && ! str_contains($basename, 'vite-env'))
        ) {
            return true;
        }

        // Check excluded directory segments anywhere in the path
        $segments = explode('/', $normalized);
        $dirSegments = array_slice($segments, 0, -1);

        foreach ($dirSegments as $segment) {
            if (in_array($segment, self::EXCLUDED_DIRECTORIES, true)) {
                return true;
            }
        }

        foreach (self::EXCLUDED_DIRECTORIES as $excludedDir) {
            if (str_contains($excludedDir, '/') && (
                str_starts_with($normalized, $excludedDir.'/')
                || str_contains($normalized, '/'.$excludedDir.'/')
            )) {
                return true;
            }
        }

        $ext = strtolower(pathinfo($basename, PATHINFO_EXTENSION));
        if ($ext !== '' && in_array($ext, self::EXCLUDED_EXTENSIONS, true)) {
            return true;
        }

        // Allow known extensionless files like Dockerfile or Makefile, otherwise require a supported source extension
        $allowedExtensionless = ['dockerfile', 'makefile', 'artisan', 'gemfile', 'procfile'];
        if ($ext === '') {
            return ! in_array($basename, $allowedExtensionless, true);
        }

        return ! in_array($ext, self::SOURCE_EXTENSIONS, true);
    }

    /**
     * Detect frameworks, project types, and ecosystems from the file tree, languages, and manifests.
     *
     * @param  array<int, array<string, mixed>>  $rawTree
     * @param  array<string, mixed>  $languages
     * @param  array<int, array<string, mixed>>  $decodedManifests
     * @return array{
     *     project_types: array<int, string>,
     *     frameworks: array<int, string>,
     *     primary_ecosystems: array<int, string>,
     *     signals: array<int, string>
     * }
     */
    public function detectStack(array $rawTree, array $languages = [], array $decodedManifests = []): array
    {
        $frameworks = [];
        $projectTypes = [];
        $ecosystems = [];
        $signals = [];

        $allPathsLower = [];
        foreach ($rawTree as $node) {
            if (is_array($node) && isset($node['path'])) {
                $allPathsLower[] = strtolower((string) $node['path']);
            }
        }

        $hasPathMatch = function (string $needle) use ($allPathsLower): bool {
            $needleLower = strtolower($needle);
            foreach ($allPathsLower as $p) {
                if ($p === $needleLower || str_ends_with($p, '/'.$needleLower) || str_contains($p, $needleLower)) {
                    return true;
                }
            }

            return false;
        };

        // Inspect decoded manifest contents if available
        $manifestBlob = '';
        foreach ($decodedManifests as $manifest) {
            if (is_array($manifest) && isset($manifest['content'])) {
                $manifestBlob .= "\n".strtolower((string) $manifest['content']);
            }
        }

        // 1. Laravel / PHP Detection
        if (
            $hasPathMatch('artisan')
            || $hasPathMatch('bootstrap/app.php')
            || $hasPathMatch('routes/api.php')
            || $hasPathMatch('routes/web.php')
            || $hasPathMatch('app/http/controllers')
            || str_contains($manifestBlob, 'laravel/framework')
        ) {
            $frameworks[] = 'Laravel';
            $projectTypes[] = 'Laravel Application';
            $ecosystems[] = 'PHP';
            $signals[] = 'Detected Laravel structure (artisan / routes / controllers / composer.json)';
        } elseif ($hasPathMatch('composer.json')) {
            $ecosystems[] = 'PHP';
            if (str_contains($manifestBlob, 'symfony/')) {
                $frameworks[] = 'Symfony';
                $projectTypes[] = 'Symfony Application';
                $signals[] = 'Detected Symfony packages in composer.json';
            } else {
                $frameworks[] = 'PHP Application';
                $projectTypes[] = 'PHP Application';
            }
        }

        // 2. React / Next.js / TypeScript / Node.js Detection
        if (
            str_contains($manifestBlob, '"react"')
            || str_contains($manifestBlob, '"react-dom"')
            || $hasPathMatch('src/app.tsx')
            || $hasPathMatch('src/main.tsx')
            || $hasPathMatch('src/app.jsx')
            || $this->hasExtensionInTree($allPathsLower, '.tsx')
            || $this->hasExtensionInTree($allPathsLower, '.jsx')
        ) {
            $frameworks[] = 'React';
            $projectTypes[] = 'React Application';
            $ecosystems[] = 'Node.js / TypeScript';
            $signals[] = 'Detected React components & entry points';
        }

        if (str_contains($manifestBlob, '"next"') || $hasPathMatch('next.config.js') || $hasPathMatch('next.config.mjs') || $hasPathMatch('next.config.ts')) {
            $frameworks[] = 'Next.js';
            $projectTypes[] = 'Full-Stack React Framework';
            $signals[] = 'Detected Next.js configuration';
        }

        // 3. Vue / Nuxt Detection
        if (
            str_contains($manifestBlob, '"vue"')
            || $hasPathMatch('src/app.vue')
            || $hasPathMatch('nuxt.config.ts')
            || $hasPathMatch('vite.config.ts') && $this->hasExtensionInTree($allPathsLower, '.vue')
        ) {
            $frameworks[] = 'Vue';
            $projectTypes[] = 'Frontend Vue Application';
            $ecosystems[] = 'Node.js / JavaScript';
            $signals[] = 'Detected Vue (.vue) components';
        }

        // 4. Angular Detection
        if ($hasPathMatch('angular.json') || str_contains($manifestBlob, '@angular/core')) {
            $frameworks[] = 'Angular';
            $projectTypes[] = 'Frontend Angular Application';
            $ecosystems[] = 'Node.js / TypeScript';
            $signals[] = 'Detected angular.json / @angular/core';
        }

        // 5. Node.js Backend (Express / NestJS / Fastify)
        if (str_contains($manifestBlob, '"@nestjs/core"') || $hasPathMatch('nest-cli.json')) {
            $frameworks[] = 'NestJS';
            $projectTypes[] = 'Node.js Backend Service';
            $ecosystems[] = 'Node.js / TypeScript';
            $signals[] = 'Detected NestJS configuration';
        } elseif (str_contains($manifestBlob, '"express"') || str_contains($manifestBlob, '"fastify"')) {
            $frameworks[] = 'Node.js (Express/Fastify)';
            $projectTypes[] = 'Node.js API Server';
            $ecosystems[] = 'Node.js';
            $signals[] = 'Detected Express/Fastify in package.json';
        } elseif ($hasPathMatch('package.json') && empty($frameworks)) {
            $frameworks[] = 'Node.js';
            $ecosystems[] = 'Node.js / JavaScript';
        }

        // 6. Python (Django / FastAPI / Flask / Python)
        if ($hasPathMatch('manage.py') || str_contains($manifestBlob, 'django')) {
            $frameworks[] = 'Django';
            $projectTypes[] = 'Python Web Application';
            $ecosystems[] = 'Python';
            $signals[] = 'Detected Django (manage.py / dependencies)';
        } elseif (str_contains($manifestBlob, 'fastapi')) {
            $frameworks[] = 'FastAPI';
            $projectTypes[] = 'Python Async REST API';
            $ecosystems[] = 'Python';
            $signals[] = 'Detected FastAPI dependency';
        } elseif (str_contains($manifestBlob, 'flask')) {
            $frameworks[] = 'Flask';
            $projectTypes[] = 'Python Microservice / Web App';
            $ecosystems[] = 'Python';
            $signals[] = 'Detected Flask dependency';
        } elseif ($hasPathMatch('pyproject.toml') || $hasPathMatch('requirements.txt') || $this->hasExtensionInTree($allPathsLower, '.py')) {
            $frameworks[] = 'Python';
            $ecosystems[] = 'Python';
            $signals[] = 'Detected Python source files / manifests';
        }

        // 7. Java (Spring Boot / Maven / Gradle)
        if ($hasPathMatch('pom.xml') || $hasPathMatch('build.gradle') || $hasPathMatch('build.gradle.kts')) {
            $ecosystems[] = 'Java / JVM';
            if (str_contains($manifestBlob, 'spring-boot') || $hasPathMatch('src/main/java')) {
                $frameworks[] = 'Java (Spring / Maven / Gradle)';
                $projectTypes[] = 'JVM Enterprise / Backend Service';
                $signals[] = 'Detected Maven/Gradle & src/main/java layout';
            } else {
                $frameworks[] = 'Java';
            }
        }

        // 8. C# / .NET Detection
        if ($this->hasExtensionInTree($allPathsLower, '.csproj') || $this->hasExtensionInTree($allPathsLower, '.sln') || $hasPathMatch('program.cs')) {
            $frameworks[] = 'ASP.NET Core / .NET';
            $projectTypes[] = 'C# / .NET Application';
            $ecosystems[] = 'C# / .NET';
            $signals[] = 'Detected .csproj / .sln / Program.cs';
        }

        // Include GitHub reported languages in ecosystems
        $languageNames = [];
        $primaryLang = isset($languages['primary']) && is_string($languages['primary']) ? $languages['primary'] : null;
        if ($primaryLang !== null && $primaryLang !== '') {
            $languageNames[] = $primaryLang;
            $ecosystems[] = $primaryLang;
        }

        foreach ($languages['breakdown'] ?? [] as $langItem) {
            if (is_array($langItem) && ! empty($langItem['name'])) {
                $languageNames[] = (string) $langItem['name'];
                $ecosystems[] = (string) $langItem['name'];
            }
        }

        $resolvedTypes = array_values(array_unique($projectTypes ?: [
            $primaryLang ? "{$primaryLang} Application" : 'Software Repository',
        ]));

        $resolvedFrameworks = array_values(array_unique($frameworks ?: ($languageNames ?: ['General Software Project'])));

        return [
            'project_type' => $resolvedTypes[0] ?? 'Software Repository',
            'primary_language' => $primaryLang ?? ($languageNames[0] ?? null),
            'frameworks' => $resolvedFrameworks,
            'languages' => array_values(array_unique($languageNames)),
            'project_types' => $resolvedTypes,
            'primary_ecosystems' => array_values(array_unique($ecosystems)),
            'signals' => array_values(array_unique($signals)),
        ];
    }

    /**
     * Classify a file path into one of the 6 semantic categories and assign an architectural priority score (1-100).
     *
     * @param  array<int, string>  $detectedFrameworks
     * @return array{category: string, priority: int, reason: string}|null
     */
    private function classifyAndScoreFile(string $path, int $size, array $detectedFrameworks = []): ?array
    {
        $normalized = strtolower(str_replace('\\', '/', trim($path, '/')));
        $basename = basename($normalized);
        $ext = strtolower(pathinfo($basename, PATHINFO_EXTENSION));

        // 1. Manifests, Entry Points & Configuration
        $manifestScores = [
            'composer.json' => [98, 'PHP / Laravel Composer package manifest'],
            'package.json' => [97, 'Node.js / Frontend package manifest'],
            'pyproject.toml' => [97, 'Python project & dependency manifest'],
            'requirements.txt' => [95, 'Python dependency specification'],
            'pom.xml' => [96, 'Java Maven project object model'],
            'build.gradle' => [95, 'Gradle build configuration'],
            'cargo.toml' => [95, 'Rust Cargo manifest'],
            'go.mod' => [95, 'Go module definition'],
            'angular.json' => [94, 'Angular workspace configuration'],
            'readme.md' => [93, 'Primary repository README documentation'],
            'bootstrap/app.php' => [96, 'Laravel 11+ application bootstrap & middleware/exception configuration'],
            'app/providers/appserviceprovider.php' => [85, 'Laravel application service provider'],
            'program.cs' => [95, '.NET application entry point & DI configuration'],
            'startup.cs' => [94, '.NET startup & middleware pipeline'],
            'manage.py' => [90, 'Django management entry point'],
            'settings.py' => [92, 'Django / Python application settings'],
            'dockerfile' => [82, 'Container build definition'],
            'docker-compose.yml' => [82, 'Multi-container service topology'],
            'docker-compose.yaml' => [82, 'Multi-container service topology'],
            'vite.config.ts' => [80, 'Vite bundler configuration'],
            'vite.config.js' => [80, 'Vite bundler configuration'],
            'tsconfig.json' => [75, 'TypeScript compiler configuration'],
        ];

        foreach ($manifestScores as $pattern => [$score, $reason]) {
            if ($normalized === $pattern || str_ends_with($normalized, '/'.$pattern)) {
                return [
                    'category' => 'manifest_and_config',
                    'priority' => $score,
                    'reason' => $reason,
                ];
            }
        }

        if (str_ends_with($basename, '.csproj') || str_ends_with($basename, 'appsettings.json')) {
            return [
                'category' => 'manifest_and_config',
                'priority' => 92,
                'reason' => '.NET project manifest / configuration',
            ];
        }

        if (preg_match('#(^|/)config/[^/]+\.(php|ts|js|py|json|ya?ml)$#', $normalized)) {
            $boost = in_array($basename, ['services.php', 'auth.php', 'database.php', 'cors.php', 'sanctum.php'], true) ? 10 : 0;

            return [
                'category' => 'manifest_and_config',
                'priority' => 76 + $boost,
                'reason' => 'Application configuration file',
            ];
        }

        // 2. Automated Tests
        if (
            preg_match('#(^|/)(tests?|__tests__|spec)/#', $normalized)
            || preg_match('/(test|spec)\.(php|ts|tsx|js|jsx|py|java|cs)$/', $basename)
            || str_starts_with($basename, 'test_')
        ) {
            $isFeatureTest = str_contains($normalized, 'feature') || str_contains($normalized, 'integration') || str_contains($normalized, 'e2e');

            return [
                'category' => 'tests',
                'priority' => $isFeatureTest ? 78 : 68,
                'reason' => $isFeatureTest ? 'Feature / integration test suite' : 'Unit test specification',
            ];
        }

        // 3. Database Migrations, Models, Entities & Repositories
        if (
            preg_match('#(^|/)(database/migrations|migrations|alembic/versions|prisma)/#', $normalized)
            || $ext === 'prisma'
            || $ext === 'sql'
        ) {
            return [
                'category' => 'database_and_models',
                'priority' => 91,
                'reason' => 'Database schema migration / definition',
            ];
        }

        if (
            preg_match('#(^|/)(app/models|models|entities|domain/entities|src/models|src/entities)/#', $normalized)
            || preg_match('/(model|entity|schema|dbcontext|repository)\.(php|ts|js|py|java|cs)$/', $basename)
        ) {
            return [
                'category' => 'database_and_models',
                'priority' => 94,
                'reason' => 'Data model / ORM entity / repository definition',
            ];
        }

        // 4. API Routes, Controllers, Middleware, Requests & API Clients
        if (
            preg_match('#(^|/)routes/[^/]+\.(php|ts|js)$#', $normalized)
            || in_array($basename, ['urls.py', 'routes.py', 'router.ts', 'router.js', 'routes.ts'], true)
        ) {
            $isApiRoute = str_contains($basename, 'api') || str_contains($basename, 'web') || str_contains($basename, 'urls');

            return [
                'category' => 'api_and_routes',
                'priority' => $isApiRoute ? 98 : 92,
                'reason' => 'Application route table definition',
            ];
        }

        if (
            preg_match('#(^|/)(controllers|http/controllers|api/controllers)/#', $normalized)
            || str_contains($basename, 'controller.')
            || in_array($basename, ['views.py', 'endpoints.py', 'handlers.py'], true)
        ) {
            return [
                'category' => 'api_and_routes',
                'priority' => 95,
                'reason' => 'HTTP / API controller handler',
            ];
        }

        if (
            preg_match('#(^|/)(middleware|http/middleware|requests|http/requests)/#', $normalized)
            || str_contains($basename, 'request.php')
            || str_contains($basename, 'middleware.')
        ) {
            return [
                'category' => 'api_and_routes',
                'priority' => 86,
                'reason' => 'Request validation / HTTP middleware',
            ];
        }

        if (
            preg_match('#(^|/)(lib/api|services/api|api/client|utils/api)[a-z0-9_\-]*\.(ts|tsx|js|jsx)$#', $normalized)
            || $basename === 'api.ts'
            || $basename === 'api.js'
            || str_contains($basename, 'apiclient.')
        ) {
            return [
                'category' => 'frontend',
                'priority' => 93,
                'reason' => 'Frontend HTTP / REST API client module',
            ];
        }

        // 5. Business Logic (Services, Jobs, Actions, UseCases, Events, Exceptions, Commands)
        if (
            preg_match('#(^|/)(services|app/services|src/services|domain|usecases|actions|jobs|queues|workers|commands|events|listeners|exceptions)/#', $normalized)
            || preg_match('/(service|manager|generator|analyzer|extractor|job|worker|action|usecase|handler|exception)\.(php|ts|js|py|java|cs|go|rs)$/', $basename)
        ) {
            return [
                'category' => 'business_logic',
                'priority' => 94,
                'reason' => 'Core service / domain business logic class',
            ];
        }

        // 6. Frontend (Entry points, Pages, Views, Components, Hooks, Contexts, Types)
        if (
            in_array($basename, ['app.tsx', 'app.jsx', 'app.vue', 'main.tsx', 'main.jsx', 'main.ts', 'index.tsx'], true)
            || preg_match('#(^|/)(pages|views|screens|app)/[^/]+\.(tsx|jsx|vue|ts|js)$#', $normalized)
        ) {
            return [
                'category' => 'frontend',
                'priority' => 91,
                'reason' => 'Frontend application entry point / page view',
            ];
        }

        if (
            preg_match('#(^|/)(context|contexts|store|stores|state|hooks|composables)/#', $normalized)
            || preg_match('/^use[a-z0-9_]+\.(ts|tsx|js|jsx)$/i', $basename)
        ) {
            return [
                'category' => 'frontend',
                'priority' => 88,
                'reason' => 'Frontend state context / custom hook',
            ];
        }

        if (
            preg_match('#(^|/)(types|interfaces)/#', $normalized)
            || str_ends_with($basename, '.types.ts')
        ) {
            return [
                'category' => 'frontend',
                'priority' => 86,
                'reason' => 'TypeScript domain type definitions',
            ];
        }

        if (
            preg_match('#(^|/)components/#', $normalized)
            || in_array($ext, ['tsx', 'jsx', 'vue'], true)
            || str_ends_with($basename, '.component.ts')
        ) {
            // Deprioritize generic low-level UI primitives (e.g. components/ui/button.tsx) in favor of feature components
            $isUiPrimitive = str_contains($normalized, '/components/ui/');

            return [
                'category' => 'frontend',
                'priority' => $isUiPrimitive ? 65 : 85,
                'reason' => $isUiPrimitive ? 'UI design-system primitive' : 'Feature UI component',
            ];
        }

        // 7. General source code fallback in src/, app/, lib/, etc.
        if (in_array($ext, ['php', 'ts', 'js', 'py', 'java', 'kt', 'cs', 'go', 'rs', 'rb'], true)) {
            return [
                'category' => 'business_logic',
                'priority' => 72,
                'reason' => 'Application source module',
            ];
        }

        return null;
    }

    /**
     * Select up to $maxFiles balanced across categories first, then fill remaining slots by highest overall priority.
     *
     * @param  array<string, array<int, array{path: string, size: int, sha: string|null, priority: int, reason: string}>>  $categorized
     * @return array<int, array{path: string, category: string, size: int, sha: string|null, priority: int, reason: string}>
     */
    private function selectBalancedFiles(array $categorized, int $maxFiles): array
    {
        $selected = [];
        $selectedPaths = [];

        // Pass 1: Take up to each category's quota of high-priority files
        foreach (self::CATEGORY_QUOTAS as $category => $quota) {
            $items = $categorized[$category] ?? [];
            $taken = 0;

            foreach ($items as $item) {
                if (count($selected) >= $maxFiles || $taken >= $quota) {
                    break;
                }

                $selected[] = [
                    'path' => $item['path'],
                    'category' => $category,
                    'size' => $item['size'],
                    'sha' => $item['sha'],
                    'priority' => $item['priority'],
                    'reason' => $item['reason'],
                ];
                $selectedPaths[$item['path']] = true;
                $taken++;
            }
        }

        if (count($selected) >= $maxFiles) {
            return array_slice($selected, 0, $maxFiles);
        }

        // Pass 2: Collect remaining unselected files across all categories and sort by priority
        $remaining = [];
        foreach ($categorized as $category => $items) {
            foreach ($items as $item) {
                if (! isset($selectedPaths[$item['path']])) {
                    $remaining[] = [
                        'path' => $item['path'],
                        'category' => $category,
                        'size' => $item['size'],
                        'sha' => $item['sha'],
                        'priority' => $item['priority'],
                        'reason' => $item['reason'],
                    ];
                }
            }
        }

        usort($remaining, fn (array $a, array $b): int => $b['priority'] <=> $a['priority']);

        foreach ($remaining as $item) {
            if (count($selected) >= $maxFiles) {
                break;
            }
            $selected[] = $item;
        }

        return $selected;
    }

    /**
     * @param  array<int, string>  $pathsLower
     */
    private function hasExtensionInTree(array $pathsLower, string $extWithDot): bool
    {
        foreach ($pathsLower as $path) {
            if (str_ends_with($path, $extWithDot)) {
                return true;
            }
        }

        return false;
    }
}
