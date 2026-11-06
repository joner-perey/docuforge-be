<?php

declare(strict_types=1);

namespace App\Services\GitHub;

use Illuminate\Http\Client\Pool;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Throwable;

class GitHubSourceExtractorService
{
    /**
     * Extract actual source code for a prioritized list of repository files,
     * utilizing SHA-based caching, concurrent HTTP pooling, and strict memory/character budgets.
     *
     * @param  array<int, array{path: string, category: string, size: int, sha: string|null, priority: int, reason: string}>  $selectedFiles
     * @param  array<int, array<string, mixed>>  $existingExtractedFiles
     * @return array{
     *     extraction_stats: array{
     *         requested_files_count: int,
     *         extracted_files_count: int,
     *         cached_hits_count: int,
     *         skipped_or_failed_count: int,
     *         rate_limited: bool,
     *         total_extracted_bytes: int,
     *         total_extracted_chars: int,
     *         max_total_chars_budget: int
     *     },
     *     extracted_files: array<int, array{
     *         name: string,
     *         path: string,
     *         category: string,
     *         sha: string|null,
     *         size: int,
     *         line_count: int,
     *         truncated: bool,
     *         from_cache: bool,
     *         priority: int,
     *         reason: string,
     *         content: string
     *     }>,
     *     files_by_category: array<string, array<int, string>>
     * }
     */
    public function extractFiles(
        string $owner,
        string $repo,
        string $branch,
        array $selectedFiles,
        array $existingExtractedFiles = [],
        ?int $maxFilesOverride = null,
        ?int $maxFileCharsOverride = null,
        ?int $maxTotalCharsOverride = null
    ): array {
        $maxFiles = $maxFilesOverride ?? (int) config('services.github.max_extracted_files', 28);
        $maxFileChars = $maxFileCharsOverride ?? (int) config('services.github.max_file_chars', 12000);
        $maxTotalChars = $maxTotalCharsOverride ?? (int) config('services.github.max_total_extracted_chars', 180000);
        $concurrency = max(1, (int) config('services.github.concurrency', 6));

        $candidates = array_slice($selectedFiles, 0, $maxFiles);

        // Index previously persisted files by SHA for zero-network reuse when unchanged
        $existingBySha = [];
        foreach ($existingExtractedFiles as $existing) {
            if (
                is_array($existing)
                && ! empty($existing['sha'])
                && isset($existing['content'])
                && is_string($existing['content'])
            ) {
                $existingBySha[(string) $existing['sha']] = $existing;
            }
        }

        $extractedFiles = [];
        $toFetchFromGitHub = [];
        $cachedHits = 0;
        $skippedOrFailed = 0;
        $totalBytes = 0;
        $totalChars = 0;
        $rateLimited = false;

        // Step 1: Check existing persisted SHA map and Laravel Cache
        foreach ($candidates as $candidate) {
            if ($totalChars >= $maxTotalChars) {
                break;
            }

            $sha = $candidate['sha'] ?? null;

            if ($sha !== null && isset($existingBySha[$sha])) {
                $reused = $this->formatExtractedRecord(
                    candidate: $candidate,
                    rawText: (string) $existingBySha[$sha]['content'],
                    sha: $sha,
                    size: (int) ($existingBySha[$sha]['size'] ?? $candidate['size']),
                    maxFileChars: $maxFileChars,
                    remainingBudget: $maxTotalChars - $totalChars,
                    fromCache: true
                );

                if ($reused !== null) {
                    $extractedFiles[] = $reused;
                    $totalBytes += $reused['size'];
                    $totalChars += mb_strlen($reused['content']);
                    $cachedHits++;

                    continue;
                }
            }

            if ($sha !== null) {
                $cacheKey = $this->blobCacheKey($owner, $repo, $sha);
                $cachedContent = Cache::get($cacheKey);

                if (is_string($cachedContent) && $cachedContent !== '') {
                    $reused = $this->formatExtractedRecord(
                        candidate: $candidate,
                        rawText: $cachedContent,
                        sha: $sha,
                        size: $candidate['size'],
                        maxFileChars: $maxFileChars,
                        remainingBudget: $maxTotalChars - $totalChars,
                        fromCache: true
                    );

                    if ($reused !== null) {
                        $extractedFiles[] = $reused;
                        $totalBytes += $reused['size'];
                        $totalChars += mb_strlen($reused['content']);
                        $cachedHits++;

                        continue;
                    }
                }
            }

            $toFetchFromGitHub[] = $candidate;
        }

        // Step 2: Fetch uncached files from GitHub in concurrent batches
        $batches = array_chunk($toFetchFromGitHub, $concurrency);

        foreach ($batches as $batch) {
            if ($totalChars >= $maxTotalChars || $rateLimited) {
                break;
            }

            $responses = $this->fetchBatchFromGitHub($owner, $repo, $branch, $batch);

            foreach ($batch as $candidate) {
                if ($totalChars >= $maxTotalChars) {
                    break;
                }

                $path = $candidate['path'];
                $response = $responses[$path] ?? null;

                if (! $response instanceof Response) {
                    $skippedOrFailed++;

                    continue;
                }

                if ($this->isRateLimitedResponse($response)) {
                    $rateLimited = true;
                    $skippedOrFailed++;

                    break;
                }

                if (! $response->successful()) {
                    $skippedOrFailed++;

                    continue;
                }

                $decodedText = $this->decodeGitHubContentResponse(
                    $owner,
                    $repo,
                    $response,
                    $candidate['sha']
                );

                if ($decodedText === null) {
                    $skippedOrFailed++;

                    continue;
                }

                $data = $response->json();
                $resolvedSha = is_array($data) && isset($data['sha'])
                    ? (string) $data['sha']
                    : $candidate['sha'];
                $resolvedSize = is_array($data) && isset($data['size'])
                    ? (int) $data['size']
                    : $candidate['size'];

                if ($resolvedSha !== null && $resolvedSha !== '') {
                    try {
                        Cache::put(
                            $this->blobCacheKey($owner, $repo, $resolvedSha),
                            $decodedText,
                            now()->addHours(24)
                        );
                    } catch (Throwable) {
                        // Ignore cache write errors if cache driver is unavailable
                    }
                }

                $record = $this->formatExtractedRecord(
                    candidate: $candidate,
                    rawText: $decodedText,
                    sha: $resolvedSha,
                    size: $resolvedSize,
                    maxFileChars: $maxFileChars,
                    remainingBudget: $maxTotalChars - $totalChars,
                    fromCache: false
                );

                if ($record === null) {
                    $skippedOrFailed++;

                    continue;
                }

                $extractedFiles[] = $record;
                $totalBytes += $record['size'];
                $totalChars += mb_strlen($record['content']);
            }
        }

        // Preserve priority ordering of extracted files
        usort($extractedFiles, fn (array $a, array $b): int => $b['priority'] <=> $a['priority']);

        $filesByCategory = [
            'manifest_and_config' => [],
            'api_and_routes' => [],
            'database_and_models' => [],
            'business_logic' => [],
            'frontend' => [],
            'tests' => [],
        ];

        foreach ($extractedFiles as $file) {
            $cat = $file['category'];
            $filesByCategory[$cat][] = $file['path'];
        }

        $statsPayload = [
            'candidates_count' => count($candidates),
            'extracted_count' => count($extractedFiles),
            'cached_hits' => $cachedHits,
            'api_requests' => count($toFetchFromGitHub),
            'skipped_count' => $skippedOrFailed,
            'total_chars' => $totalChars,
            'rate_limited' => $rateLimited,
            'requested_files_count' => count($candidates),
            'extracted_files_count' => count($extractedFiles),
            'cached_hits_count' => $cachedHits,
            'skipped_or_failed_count' => $skippedOrFailed,
            'total_extracted_bytes' => $totalBytes,
            'total_extracted_chars' => $totalChars,
            'max_total_chars_budget' => $maxTotalChars,
        ];

        return [
            'stats' => $statsPayload,
            'extraction_stats' => $statsPayload,
            'extracted_files' => $extractedFiles,
            'files_by_category' => $filesByCategory,
            'skipped_files' => [],
        ];
    }

    /**
     * Execute a concurrent batch of GET requests to the GitHub contents endpoint.
     *
     * @param  array<int, array{path: string, category: string, size: int, sha: string|null, priority: int, reason: string}>  $batch
     * @return array<string, mixed>
     */
    private function fetchBatchFromGitHub(string $owner, string $repo, string $branch, array $batch): array
    {
        $baseUrl = rtrim((string) config('services.github.api_url', 'https://api.github.com'), '/');
        $timeout = (int) config('services.github.timeout', 15);
        $token = config('services.github.token');

        $headers = [
            'Accept' => 'application/vnd.github+json',
            'X-GitHub-Api-Version' => '2022-11-28',
            'User-Agent' => config('app.name', 'DocuForgeAI').'-API',
        ];

        try {
            return Http::pool(function (Pool $pool) use ($owner, $repo, $branch, $batch, $baseUrl, $timeout, $token, $headers) {
                $requests = [];
                foreach ($batch as $item) {
                    $cleanPath = ltrim($item['path'], '/');
                    $req = $pool->as($item['path'])
                        ->baseUrl($baseUrl)
                        ->timeout($timeout)
                        ->withHeaders($headers);

                    if (is_string($token) && trim($token) !== '') {
                        $req = $req->withToken(trim($token));
                    }

                    $requests[] = $req->get("/repos/{$owner}/{$repo}/contents/{$cleanPath}", [
                        'ref' => $branch,
                    ]);
                }

                return $requests;
            });
        } catch (Throwable) {
            return [];
        }
    }

    /**
     * Decode a GitHub file content response (or fallback to git/blobs/{sha} if content is omitted).
     */
    private function decodeGitHubContentResponse(
        string $owner,
        string $repo,
        Response $response,
        ?string $fallbackSha
    ): ?string {
        $data = $response->json();
        if (! is_array($data)) {
            return null;
        }

        // If the endpoint returned a directory listing array instead of a file object, skip it
        if (array_is_list($data) || (($data['type'] ?? 'file') !== 'file' && ($data['type'] ?? '') !== 'blob')) {
            return null;
        }

        $encoding = (string) ($data['encoding'] ?? '');
        $rawContent = (string) ($data['content'] ?? '');

        // If GitHub contents API omitted inline content for a larger blob, try git/blobs/{sha}
        if ($rawContent === '' && ($data['sha'] ?? $fallbackSha)) {
            $blobSha = (string) ($data['sha'] ?? $fallbackSha);

            return $this->fetchBlobBySha($owner, $repo, $blobSha);
        }

        if ($encoding === 'base64' && $rawContent !== '') {
            $decoded = base64_decode(str_replace(["\r", "\n"], '', $rawContent), true);
            $text = $decoded !== false ? $decoded : '';
        } else {
            $text = $rawContent;
        }

        if ($text === '' || ! mb_check_encoding($text, 'UTF-8') || str_contains($text, "\0")) {
            return null;
        }

        return $text;
    }

    /**
     * Fallback retrieval via GitHub's Git Blob API (/repos/{owner}/{repo}/git/blobs/{sha}).
     */
    private function fetchBlobBySha(string $owner, string $repo, string $sha): ?string
    {
        try {
            $baseUrl = rtrim((string) config('services.github.api_url', 'https://api.github.com'), '/');
            $timeout = (int) config('services.github.timeout', 15);
            $token = config('services.github.token');

            $req = Http::baseUrl($baseUrl)
                ->timeout($timeout)
                ->withHeaders([
                    'Accept' => 'application/vnd.github+json',
                    'X-GitHub-Api-Version' => '2022-11-28',
                    'User-Agent' => config('app.name', 'DocuForgeAI').'-API',
                ]);

            if (is_string($token) && trim($token) !== '') {
                $req = $req->withToken(trim($token));
            }

            $response = $req->get("/repos/{$owner}/{$repo}/git/blobs/{$sha}");
            if (! $response->successful()) {
                return null;
            }

            $data = $response->json();
            if (! is_array($data) || ($data['encoding'] ?? '') !== 'base64') {
                return null;
            }

            $decoded = base64_decode(str_replace(["\r", "\n"], '', (string) ($data['content'] ?? '')), true);
            if ($decoded === false || $decoded === '' || ! mb_check_encoding($decoded, 'UTF-8') || str_contains($decoded, "\0")) {
                return null;
            }

            return $decoded;
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * Format and safely truncate an extracted source file record within character budgets.
     *
     * @param  array{path: string, category: string, size: int, sha: string|null, priority: int, reason: string}  $candidate
     * @return array{
     *     name: string,
     *     path: string,
     *     category: string,
     *     sha: string|null,
     *     size: int,
     *     line_count: int,
     *     truncated: bool,
     *     from_cache: bool,
     *     priority: int,
     *     reason: string,
     *     content: string
     * }|null
     */
    private function formatExtractedRecord(
        array $candidate,
        string $rawText,
        ?string $sha,
        int $size,
        int $maxFileChars,
        int $remainingBudget,
        bool $fromCache
    ): ?array {
        $trimmed = trim($rawText);
        if ($trimmed === '' || $remainingBudget <= 100) {
            return null;
        }

        $effectiveLimit = min($maxFileChars, $remainingBudget);
        $truncated = false;
        $content = $rawText;

        if (mb_strlen($content) > $effectiveLimit) {
            $content = mb_substr($content, 0, $effectiveLimit)
                ."\n\n// ... [Truncated at {$effectiveLimit} characters by DocuForgeAI; original size: {$size} bytes]";
            $truncated = true;
        }

        $lineCount = substr_count($rawText, "\n") + 1;

        return [
            'name' => basename($candidate['path']),
            'path' => $candidate['path'],
            'category' => $candidate['category'],
            'role' => $candidate['reason'],
            'sha' => $sha,
            'size' => $size,
            'line_count' => $lineCount,
            'truncated' => $truncated,
            'cached' => $fromCache,
            'from_cache' => $fromCache,
            'priority' => $candidate['priority'],
            'reason' => $candidate['reason'],
            'content' => $content,
        ];
    }

    private function isRateLimitedResponse(Response $response): bool
    {
        $status = $response->status();
        $remaining = $response->header('X-RateLimit-Remaining');

        return $status === 429 || ($status === 403 && $remaining === '0');
    }

    private function blobCacheKey(string $owner, string $repo, string $sha): string
    {
        return "github_blob:{$owner}:{$repo}:{$sha}";
    }
}
