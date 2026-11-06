<?php

declare(strict_types=1);

namespace App\Services\GitHub;

use App\Exceptions\GitHubApiException;
use App\Http\Requests\InspectRepositoryRequest;
use App\Services\AI\RepositoryCodeAnalyzerService;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;

class GitHubRepositoryService
{
    private readonly RepositoryFileDiscoveryService $fileDiscoveryService;

    private readonly GitHubSourceExtractorService $sourceExtractorService;

    private readonly RepositoryCodeAnalyzerService $codeAnalyzerService;

    public function __construct(
        ?RepositoryFileDiscoveryService $fileDiscoveryService = null,
        ?GitHubSourceExtractorService $sourceExtractorService = null,
        ?RepositoryCodeAnalyzerService $codeAnalyzerService = null,
    ) {
        $this->fileDiscoveryService = $fileDiscoveryService ?? new RepositoryFileDiscoveryService;
        $this->sourceExtractorService = $sourceExtractorService ?? new GitHubSourceExtractorService;
        $this->codeAnalyzerService = $codeAnalyzerService ?? new RepositoryCodeAnalyzerService;
    }

    /**
     * Key manifest and documentation filenames used to highlight project tech stack & readiness.
     *
     * @var array<string, string>
     */
    private const KEY_FILE_LABELS = [
        'readme.md' => 'README Documentation',
        'readme.rst' => 'README Documentation',
        'readme.txt' => 'README Documentation',
        'composer.json' => 'PHP / Composer Manifest',
        'package.json' => 'Node.js / Package Manifest',
        'tsconfig.json' => 'TypeScript Configuration',
        'vite.config.ts' => 'Vite Build Configuration',
        'vite.config.js' => 'Vite Build Configuration',
        'pyproject.toml' => 'Python Project Manifest',
        'requirements.txt' => 'Python Dependencies',
        'cargo.toml' => 'Rust / Cargo Manifest',
        'go.mod' => 'Go Module Manifest',
        'pom.xml' => 'Java / Maven Manifest',
        'build.gradle' => 'Gradle Build Script',
        'gemfile' => 'Ruby / Bundler Manifest',
        'dockerfile' => 'Docker Container Definition',
        'docker-compose.yml' => 'Docker Compose Stack',
        'docker-compose.yaml' => 'Docker Compose Stack',
        'makefile' => 'Build Makefile',
        'license' => 'License File',
        'license.md' => 'License File',
        'contributing.md' => 'Contribution Guidelines',
        'changelog.md' => 'Changelog History',
    ];

    /**
     * Known architectural directory names to highlight for pre-AI analysis.
     *
     * @var array<string, string>
     */
    private const ARCHITECTURAL_DIRS = [
        'src' => 'Application Source Code',
        'app' => 'Core Application Layer',
        'routes' => 'Routing Definitions',
        'database' => 'Database Migrations & Models',
        'config' => 'Configuration Files',
        'components' => 'UI Components',
        'src/components' => 'UI Components',
        'src/pages' => 'Frontend Pages / Views',
        'pages' => 'Frontend Pages / Views',
        'tests' => 'Automated Test Suite',
        'docs' => 'Project Documentation',
        'public' => 'Public Static Assets',
        'scripts' => 'Utility & Build Scripts',
        '.github/workflows' => 'GitHub Actions CI/CD Workflows',
    ];

    /**
     * Inspect a public GitHub repository by its URL and return structured metadata.
     *
     * @param  array<int, array<string, mixed>>  $existingExtractedFiles
     * @return array<string, mixed>
     */
    public function inspectByUrl(
        string $url,
        bool $includeDeepContext = false,
        array $existingExtractedFiles = []
    ): array {
        $coordinates = InspectRepositoryRequest::extractOwnerAndRepo($url);

        if ($coordinates === null) {
            throw new GitHubApiException(
                'Invalid GitHub repository URL. Expected format: https://github.com/{owner}/{repo}',
                422,
                ['url' => ['Invalid GitHub repository URL format.']]
            );
        }

        return $this->inspectRepository(
            $coordinates['owner'],
            $coordinates['repo'],
            $includeDeepContext,
            $existingExtractedFiles
        );
    }

    /**
     * Fetch and assemble repository metadata, languages, root file structure, and optional deep context.
     *
     * @param  array<int, array<string, mixed>>  $existingExtractedFiles
     * @return array<string, mixed>
     */
    public function inspectRepository(
        string $owner,
        string $repo,
        bool $includeDeepContext = false,
        array $existingExtractedFiles = []
    ): array {
        $repoResponse = $this->sendGetRequest("/repos/{$owner}/{$repo}");

        if ($repoResponse->status() === 404) {
            throw new GitHubApiException(
                "Repository '{$owner}/{$repo}' was not found or is private. Please verify the URL points to a public GitHub repository.",
                404,
                ['url' => ['Repository not found or is private.']]
            );
        }

        $this->ensureSuccessfulResponse($repoResponse, $owner, $repo);

        /** @var array<string, mixed> $repoData */
        $repoData = $repoResponse->json() ?? [];

        if (($repoData['private'] ?? false) === true) {
            throw new GitHubApiException(
                "Repository '{$owner}/{$repo}' is private. Only public repositories are supported in this milestone.",
                403,
                ['url' => ['Private repositories are not supported yet.']]
            );
        }

        $defaultBranch = (string) ($repoData['default_branch'] ?? 'main');
        $primaryLanguage = isset($repoData['language']) ? (string) $repoData['language'] : null;
        $languages = $this->fetchLanguages($owner, $repo);
        $contents = $this->fetchRootContents($owner, $repo, $defaultBranch);

        /** @var array<string, mixed> $ownerData */
        $ownerData = is_array($repoData['owner'] ?? null) ? $repoData['owner'] : [];
        /** @var array<string, mixed>|null $licenseData */
        $licenseData = is_array($repoData['license'] ?? null) ? $repoData['license'] : null;

        $result = [
            'repository' => [
                'id' => $repoData['id'] ?? null,
                'name' => (string) ($repoData['name'] ?? $repo),
                'full_name' => (string) ($repoData['full_name'] ?? "{$owner}/{$repo}"),
                'description' => $repoData['description'] ?? null,
                'html_url' => (string) ($repoData['html_url'] ?? "https://github.com/{$owner}/{$repo}"),
                'homepage' => ! empty($repoData['homepage']) ? (string) $repoData['homepage'] : null,
                'visibility' => (string) ($repoData['visibility'] ?? 'public'),
                'default_branch' => $defaultBranch,
                'primary_language' => $primaryLanguage,
                'topics' => array_values(is_array($repoData['topics'] ?? null) ? $repoData['topics'] : []),
                'is_fork' => (bool) ($repoData['fork'] ?? false),
                'is_archived' => (bool) ($repoData['archived'] ?? false),
                'size_kb' => (int) ($repoData['size'] ?? 0),
                'stats' => [
                    'stars' => (int) ($repoData['stargazers_count'] ?? 0),
                    'forks' => (int) ($repoData['forks_count'] ?? 0),
                    'open_issues' => (int) ($repoData['open_issues_count'] ?? 0),
                    'watchers' => (int) ($repoData['subscribers_count'] ?? $repoData['watchers_count'] ?? 0),
                ],
                'owner' => [
                    'login' => (string) ($ownerData['login'] ?? $owner),
                    'avatar_url' => $ownerData['avatar_url'] ?? null,
                    'html_url' => (string) ($ownerData['html_url'] ?? "https://github.com/{$owner}"),
                    'type' => (string) ($ownerData['type'] ?? 'User'),
                ],
                'license' => $licenseData ? [
                    'key' => $licenseData['key'] ?? null,
                    'name' => $licenseData['name'] ?? null,
                    'spdx_id' => $licenseData['spdx_id'] ?? null,
                ] : null,
                'timestamps' => [
                    'created_at' => $repoData['created_at'] ?? null,
                    'updated_at' => $repoData['updated_at'] ?? null,
                    'pushed_at' => $repoData['pushed_at'] ?? null,
                ],
            ],
            'languages' => $languages,
            'structure' => $contents,
            'inspected_at' => now()->toIso8601String(),
        ];

        if ($includeDeepContext) {
            $deepContext = $this->fetchDeepContext(
                $owner,
                $repo,
                $defaultBranch,
                $contents['detected_key_files'],
                $primaryLanguage,
                $languages['breakdown'] ?? [],
                $existingExtractedFiles
            );

            $result['deep_context'] = $deepContext;
            $result['detected_stack'] = $deepContext['detected_stack'] ?? null;
            $result['source_inventory'] = $deepContext['source_inventory'] ?? null;
            $result['ai_analysis'] = $deepContext['ai_analysis'] ?? null;
        }

        return $result;
    }

    /**
     * Fetch deep repository context:
     * 1. Recursive Git tree + architectural directory insights
     * 2. Intelligent multi-framework file discovery & prioritization across subdirectories
     * 3. Actual source code extraction with SHA caching, Base64 decoding & budget controls
     * 4. Static code symbol & architecture analysis with file path citations
     *
     * @param  array<int, array{name: string, path: string, label: string}>  $detectedKeyFiles
     * @param  array<int, array<string, mixed>>  $languageBreakdown
     * @param  array<int, array<string, mixed>>  $existingExtractedFiles
     * @return array<string, mixed>
     */
    public function fetchDeepContext(
        string $owner,
        string $repo,
        string $branch,
        array $detectedKeyFiles = [],
        ?string $primaryLanguage = null,
        array $languageBreakdown = [],
        array $existingExtractedFiles = []
    ): array {
        $treeData = $this->fetchRecursiveTreeWithRawNodes($owner, $repo, $branch);
        $treeSummary = $treeData['summary'];
        $rawTree = $treeData['raw_tree'];

        // 1. Discover & prioritize relevant source files across subdirectories
        $discovery = $this->fileDiscoveryService->discover(
            $rawTree,
            $primaryLanguage,
            $languageBreakdown
        );

        // 2. Ensure root key manifest/README files are included in extraction candidates
        $selectedFiles = $discovery['selected_files'];
        $selectedByPath = [];
        foreach ($selectedFiles as $sf) {
            $selectedByPath[$sf['path']] = $sf;
        }

        foreach (array_slice($detectedKeyFiles, 0, 6) as $keyFile) {
            $kfPath = $keyFile['path'];
            if (! isset($selectedByPath[$kfPath])) {
                $candidate = [
                    'path' => $kfPath,
                    'name' => $keyFile['name'],
                    'extension' => strtolower(pathinfo($kfPath, PATHINFO_EXTENSION)),
                    'size' => 0,
                    'sha' => null,
                    'category' => 'manifest_and_config',
                    'role' => $keyFile['label'],
                    'priority' => 98,
                    'reason' => $keyFile['label'],
                ];
                array_unshift($selectedFiles, $candidate);
                $selectedByPath[$kfPath] = $candidate;
            }
        }

        // 3. Extract actual source code from subdirectories & root manifests
        $extraction = $this->sourceExtractorService->extractFiles(
            $owner,
            $repo,
            $branch,
            $selectedFiles,
            $existingExtractedFiles
        );

        $extractedFiles = $extraction['extracted_files'];
        $extractedByPath = [];
        foreach ($extractedFiles as $ef) {
            $extractedByPath[$ef['path']] = $ef;
        }

        // 4. Build backward-compatible decoded_files list (starting with root detected_key_files in order)
        $decodedFiles = [];
        $addedDecodedPaths = [];

        foreach (array_slice($detectedKeyFiles, 0, 6) as $keyFile) {
            $kfPath = $keyFile['path'];
            if (isset($extractedByPath[$kfPath])) {
                $ef = $extractedByPath[$kfPath];
                $decodedFiles[] = [
                    'name' => $keyFile['name'],
                    'path' => $kfPath,
                    'label' => $keyFile['label'],
                    'category' => $ef['category'] ?? 'manifest_and_config',
                    'size' => $ef['size'],
                    'sha' => $ef['sha'] ?? null,
                    'truncated' => $ef['truncated'],
                    'content' => $ef['content'],
                ];
                $addedDecodedPaths[$kfPath] = true;
            } else {
                try {
                    $fileData = $this->fetchFileContent($owner, $repo, $kfPath, $branch, 15000);
                    $decodedFile = [
                        'name' => $keyFile['name'],
                        'path' => $kfPath,
                        'label' => $keyFile['label'],
                        'category' => 'manifest_and_config',
                        'size' => $fileData['size'],
                        'sha' => $fileData['sha'] ?? null,
                        'truncated' => $fileData['truncated'],
                        'content' => $fileData['content'],
                    ];
                    $decodedFiles[] = $decodedFile;
                    $addedDecodedPaths[$kfPath] = true;

                    // Also ensure it is present in extractedFiles for static & AI analysis
                    $extractedFiles[] = [
                        'name' => $keyFile['name'],
                        'path' => $kfPath,
                        'category' => 'manifest_and_config',
                        'role' => $keyFile['label'],
                        'reason' => $keyFile['label'],
                        'priority' => 98,
                        'size' => $fileData['size'],
                        'sha' => $fileData['sha'] ?? null,
                        'truncated' => $fileData['truncated'],
                        'cached' => false,
                        'content' => $fileData['content'],
                    ];
                } catch (GitHubApiException) {
                    continue;
                }
            }
        }

        foreach ($extractedFiles as $ef) {
            $efPath = $ef['path'];
            if (isset($addedDecodedPaths[$efPath])) {
                continue;
            }
            $decodedFiles[] = [
                'name' => $ef['name'],
                'path' => $efPath,
                'label' => $ef['role'] ?? 'Extracted Source File',
                'category' => $ef['category'] ?? 'business_logic',
                'size' => $ef['size'],
                'sha' => $ef['sha'] ?? null,
                'truncated' => $ef['truncated'],
                'content' => $ef['content'],
            ];
            $addedDecodedPaths[$efPath] = true;
        }

        // 5. Run static code analysis over all extracted source files
        $aiAnalysis = $this->codeAnalyzerService->analyzeStaticCode(
            $extractedFiles,
            $discovery['detected_stack'],
            $treeSummary
        );

        $sourceInventory = [
            'stats' => $discovery['stats'],
            'extraction_stats' => $extraction['stats'],
            'categorized_inventory' => $discovery['categorized_inventory'],
            'extracted_files' => $extractedFiles,
            'files_by_category' => $extraction['files_by_category'],
            'skipped_files' => $extraction['skipped_files'],
        ];

        return [
            'tree_summary' => $treeSummary,
            'decoded_files' => $decodedFiles,
            'detected_stack' => $discovery['detected_stack'],
            'source_inventory' => $sourceInventory,
            'ai_analysis' => $aiAnalysis,
            'analyzed_at' => now()->toIso8601String(),
        ];
    }

    /**
     * Fetch and decode a single file's text content from GitHub.
     *
     * @return array{name: string, path: string, size: int, sha: string|null, html_url: string|null, truncated: bool, content: string}
     */
    public function fetchFileContent(
        string $owner,
        string $repo,
        string $path,
        string $branch = 'main',
        int $maxChars = 50000
    ): array {
        $cleanPath = ltrim(trim($path), '/');
        if ($cleanPath === '' || str_contains($cleanPath, '..')) {
            throw new GitHubApiException('Invalid file path requested.', 422);
        }

        $response = $this->sendGetRequest("/repos/{$owner}/{$repo}/contents/{$cleanPath}", [
            'ref' => $branch,
        ]);

        if ($response->status() === 404) {
            throw new GitHubApiException("File '{$cleanPath}' was not found on branch '{$branch}'.", 404);
        }

        $this->ensureSuccessfulResponse($response, $owner, $repo);

        $data = $response->json();
        if (! is_array($data) || ($data['type'] ?? '') !== 'file') {
            throw new GitHubApiException("Path '{$cleanPath}' is a directory, not a readable file.", 422);
        }

        $encoding = (string) ($data['encoding'] ?? '');
        $rawContent = (string) ($data['content'] ?? '');

        if ($encoding === 'base64' && $rawContent !== '') {
            $decoded = base64_decode(str_replace(["\r", "\n"], '', $rawContent), true);
            $text = $decoded !== false ? $decoded : '';
        } else {
            $text = $rawContent;
        }

        if ($text !== '' && ! mb_check_encoding($text, 'UTF-8')) {
            throw new GitHubApiException("File '{$cleanPath}' appears to be a binary file and cannot be previewed as text.", 422);
        }

        $truncated = false;
        if (mb_strlen($text) > $maxChars) {
            $text = mb_substr($text, 0, $maxChars)."\n\n... [Content truncated at {$maxChars} characters]";
            $truncated = true;
        }

        return [
            'name' => (string) ($data['name'] ?? basename($cleanPath)),
            'path' => (string) ($data['path'] ?? $cleanPath),
            'size' => (int) ($data['size'] ?? strlen($text)),
            'sha' => isset($data['sha']) ? (string) $data['sha'] : null,
            'html_url' => isset($data['html_url']) ? (string) $data['html_url'] : null,
            'truncated' => $truncated,
            'content' => $text,
        ];
    }

    /**
     * Fetch the recursive Git tree and return both the normalized summary and raw tree nodes.
     *
     * @return array{summary: array<string, mixed>, raw_tree: array<int, array<string, mixed>>}
     */
    private function fetchRecursiveTreeWithRawNodes(string $owner, string $repo, string $branch): array
    {
        $emptySummary = [
            'total_files' => 0,
            'total_directories' => 0,
            'truncated_by_github' => false,
            'extensions' => [],
            'architectural_directories' => [],
            'paths' => [],
        ];

        try {
            $response = $this->sendGetRequest("/repos/{$owner}/{$repo}/git/trees/{$branch}", [
                'recursive' => '1',
            ]);

            if (! $response->successful()) {
                return ['summary' => $emptySummary, 'raw_tree' => []];
            }

            /** @var array<string, mixed> $payload */
            $payload = $response->json() ?? [];
            $tree = $payload['tree'] ?? null;

            if (! is_array($tree)) {
                return ['summary' => $emptySummary, 'raw_tree' => []];
            }

            $totalFiles = 0;
            $totalDirs = 0;
            $extensions = [];
            $archDirs = [];
            $paths = [];
            $rawNodes = [];

            foreach ($tree as $node) {
                if (! is_array($node)) {
                    continue;
                }

                $path = (string) ($node['path'] ?? '');
                $type = (string) ($node['type'] ?? 'blob');
                $size = (int) ($node['size'] ?? 0);

                if ($path === '') {
                    continue;
                }

                $rawNodes[] = $node;
                $lowerPath = strtolower($path);

                if ($type === 'tree') {
                    $totalDirs++;
                    if (isset(self::ARCHITECTURAL_DIRS[$lowerPath])) {
                        $archDirs[] = [
                            'path' => $path,
                            'purpose' => self::ARCHITECTURAL_DIRS[$lowerPath],
                        ];
                    }
                } else {
                    $totalFiles++;
                    $ext = strtolower(pathinfo($path, PATHINFO_EXTENSION));
                    if ($ext !== '') {
                        $extKey = '.'.$ext;
                        $extensions[$extKey] = ($extensions[$extKey] ?? 0) + 1;
                    }
                }

                if (count($paths) < 250) {
                    $paths[] = [
                        'path' => $path,
                        'type' => $type === 'tree' ? 'dir' : 'file',
                        'size' => $size,
                    ];
                }
            }

            arsort($extensions);
            $extensionList = [];
            foreach (array_slice($extensions, 0, 10, true) as $ext => $count) {
                $extensionList[] = [
                    'extension' => $ext,
                    'count' => $count,
                ];
            }

            return [
                'summary' => [
                    'total_files' => $totalFiles,
                    'total_directories' => $totalDirs,
                    'truncated_by_github' => (bool) ($payload['truncated'] ?? false),
                    'extensions' => $extensionList,
                    'architectural_directories' => $archDirs,
                    'paths' => $paths,
                ],
                'raw_tree' => $rawNodes,
            ];
        } catch (GitHubApiException) {
            return ['summary' => $emptySummary, 'raw_tree' => []];
        }
    }

    /**
     * Fetch language breakdown and compute byte percentages.
     *
     * @return array{total_bytes: int, breakdown: array<int, array{name: string, bytes: int, percentage: float}>}
     */
    private function fetchLanguages(string $owner, string $repo): array
    {
        try {
            $response = $this->sendGetRequest("/repos/{$owner}/{$repo}/languages");
            if (! $response->successful()) {
                return ['total_bytes' => 0, 'breakdown' => []];
            }

            /** @var array<string, int> $raw */
            $raw = $response->json() ?? [];
            $totalBytes = array_sum($raw);

            if ($totalBytes <= 0) {
                return ['total_bytes' => 0, 'breakdown' => []];
            }

            arsort($raw);

            $breakdown = [];
            foreach ($raw as $language => $bytes) {
                $breakdown[] = [
                    'name' => (string) $language,
                    'bytes' => (int) $bytes,
                    'percentage' => round(($bytes / $totalBytes) * 100, 1),
                ];
            }

            return [
                'total_bytes' => $totalBytes,
                'breakdown' => $breakdown,
            ];
        } catch (GitHubApiException) {
            return ['total_bytes' => 0, 'breakdown' => []];
        }
    }

    /**
     * Fetch top-level repository files/directories and detect documentation & manifest files.
     *
     * @return array{
     *     has_readme: bool,
     *     detected_key_files: array<int, array{name: string, path: string, label: string}>,
     *     counts: array{files: int, directories: int, total: int},
     *     entries: array<int, array{name: string, path: string, type: string, size: int, html_url: string|null}>
     * }
     */
    private function fetchRootContents(string $owner, string $repo, string $branch): array
    {
        $empty = [
            'has_readme' => false,
            'detected_key_files' => [],
            'counts' => ['files' => 0, 'directories' => 0, 'total' => 0],
            'entries' => [],
        ];

        try {
            $response = $this->sendGetRequest("/repos/{$owner}/{$repo}/contents", ['ref' => $branch]);
            if (! $response->successful()) {
                return $empty;
            }

            $rawItems = $response->json();
            if (! is_array($rawItems) || array_is_list($rawItems) === false) {
                return $empty;
            }

            $entries = [];
            $detectedKeyFiles = [];
            $hasReadme = false;
            $fileCount = 0;
            $dirCount = 0;

            foreach ($rawItems as $item) {
                if (! is_array($item)) {
                    continue;
                }

                $name = (string) ($item['name'] ?? '');
                $path = (string) ($item['path'] ?? $name);
                $type = (string) ($item['type'] ?? 'file');
                $size = (int) ($item['size'] ?? 0);
                $htmlUrl = isset($item['html_url']) ? (string) $item['html_url'] : null;

                if ($name === '') {
                    continue;
                }

                if ($type === 'dir') {
                    $dirCount++;
                } else {
                    $fileCount++;
                }

                $lowerName = strtolower($name);
                if (str_starts_with($lowerName, 'readme')) {
                    $hasReadme = true;
                }

                if (isset(self::KEY_FILE_LABELS[$lowerName])) {
                    $detectedKeyFiles[] = [
                        'name' => $name,
                        'path' => $path,
                        'label' => self::KEY_FILE_LABELS[$lowerName],
                    ];
                }

                $entries[] = [
                    'name' => $name,
                    'path' => $path,
                    'type' => $type,
                    'size' => $size,
                    'html_url' => $htmlUrl,
                ];
            }

            usort($entries, function (array $a, array $b): int {
                if ($a['type'] !== $b['type']) {
                    return $a['type'] === 'dir' ? -1 : 1;
                }

                return strcasecmp($a['name'], $b['name']);
            });

            return [
                'has_readme' => $hasReadme,
                'detected_key_files' => $detectedKeyFiles,
                'counts' => [
                    'files' => $fileCount,
                    'directories' => $dirCount,
                    'total' => $fileCount + $dirCount,
                ],
                'entries' => $entries,
            ];
        } catch (GitHubApiException) {
            return $empty;
        }
    }

    /**
     * Execute a GET request against the GitHub REST API.
     *
     * @param  array<string, mixed>  $query
     */
    private function sendGetRequest(string $endpoint, array $query = []): Response
    {
        try {
            return $this->client()->get($endpoint, $query);
        } catch (ConnectionException) {
            throw new GitHubApiException(
                'Unable to reach the GitHub API. Please check your network connection and try again.',
                503
            );
        }
    }

    /**
     * Build a configured PendingRequest for the GitHub REST API.
     */
    private function client(): PendingRequest
    {
        $baseUrl = rtrim((string) config('services.github.api_url', 'https://api.github.com'), '/');
        $timeout = (int) config('services.github.timeout', 15);
        $token = config('services.github.token');

        $request = Http::baseUrl($baseUrl)
            ->timeout($timeout)
            ->withHeaders([
                'Accept' => 'application/vnd.github+json',
                'X-GitHub-Api-Version' => '2022-11-28',
                'User-Agent' => config('app.name', 'DocuForgeAI').'-API',
            ]);

        if (is_string($token) && trim($token) !== '') {
            $request = $request->withToken(trim($token));
        }

        return $request;
    }

    /**
     * Validate non-2xx GitHub responses and throw descriptive domain exceptions.
     */
    private function ensureSuccessfulResponse(Response $response, string $owner, string $repo): void
    {
        if ($response->successful()) {
            return;
        }

        $status = $response->status();
        $remaining = $response->header('X-RateLimit-Remaining');

        if ($status === 429 || ($status === 403 && $remaining === '0')) {
            throw new GitHubApiException(
                'GitHub API rate limit exceeded. Configure a GITHUB_TOKEN in the backend .env file or try again shortly.',
                429
            );
        }

        if ($status === 403) {
            throw new GitHubApiException(
                "Access to repository '{$owner}/{$repo}' was forbidden by GitHub.",
                403
            );
        }

        if ($status === 401) {
            throw new GitHubApiException(
                'GitHub API authentication failed. Please verify the configured GITHUB_TOKEN in the backend .env file.',
                502
            );
        }

        throw new GitHubApiException(
            "GitHub API returned an unexpected status ({$status}) while inspecting '{$owner}/{$repo}'.",
            502
        );
    }
}
