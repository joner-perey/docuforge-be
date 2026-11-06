<?php

declare(strict_types=1);

namespace App\Services\AI;

use App\Models\Repository;

class DocumentationQualityValidatorService
{
    /**
     * Banned filler and conversational throat-clearing phrases.
     */
    private const FILLER_PHRASES = [
        'welcome to this',
        'in this document, we will',
        'in this document we will',
        'in this guide, we will',
        'in this guide we will',
        'this guide aims to',
        'this document aims to',
        'the purpose of this document is to',
        'without further ado',
        'as a software developer, you',
        'in the modern software landscape',
        'it is worth noting that',
    ];

    public function __construct(
        private readonly DocumentationTemplateService $templateService = new DocumentationTemplateService,
    ) {}

    /**
     * Validate generated Markdown documentation against template specifications,
     * repository facts, and universal writing standards.
     *
     * @param  array{target_audience: string, documentation_depth: string, writing_style: string}  $profile
     * @return array{
     *     quality_score: int,
     *     passed: bool,
     *     checks: array<int, array{name: string, passed: bool, message: string}>,
     *     metrics: array{
     *         word_count: int,
     *         reading_time_min: int,
     *         tables_count: int,
     *         code_blocks_count: int,
     *         diagrams_count: int,
     *         verified_citations_count: int,
     *         unverified_citations_count: int
     *     },
     *     warnings: array<int, string>,
     *     inferred_notes: array<int, string>
     * }
     */
    public function validate(
        string $markdown,
        string $docType,
        array $profile,
        Repository $repository
    ): array {
        $template = DocumentationTemplateService::TEMPLATES[$docType] ?? DocumentationTemplateService::TEMPLATES['readme'];

        $checks = [];
        $warnings = [];
        $score = 100;

        $wordCount = str_word_count(strip_tags($markdown));
        $readingTimeMin = max(1, (int) ceil($wordCount / 220));

        // 1. Check: Required Template Sections
        $requiredSections = $template['required_sections'];
        $missingSections = [];
        $lowerMarkdown = strtolower($markdown);

        foreach ($requiredSections as $sec) {
            $words = explode(' ', strtolower(preg_replace('/[^a-zA-Z0-9\s]/', '', $sec)));
            $keyWords = array_filter($words, fn ($w) => strlen($w) > 3 && ! in_array($w, ['guide', 'overview', 'reference', 'documentation'], true));

            $found = false;
            foreach ($keyWords as $kw) {
                if (str_contains($lowerMarkdown, $kw)) {
                    $found = true;
                    break;
                }
            }
            if (! $found) {
                $missingSections[] = $sec;
            }
        }

        if (count($missingSections) === 0) {
            $checks[] = [
                'name' => 'Template Section Coverage',
                'passed' => true,
                'message' => 'All mandatory template sections are represented.',
            ];
        } else {
            $penalty = min(25, count($missingSections) * 8);
            $score -= $penalty;
            $missingList = implode(', ', array_slice($missingSections, 0, 3));
            $checks[] = [
                'name' => 'Template Section Coverage',
                'passed' => false,
                'message' => "Potential missing focus areas: {$missingList}.",
            ];
            $warnings[] = "Template coverage incomplete: missing headings for {$missingList}.";
        }

        // 2. Check: Absence of Conversational Filler / Throat-Clearing
        $foundFillers = [];
        foreach (self::FILLER_PHRASES as $filler) {
            if (str_contains($lowerMarkdown, $filler)) {
                $foundFillers[] = "\"{$filler}\"";
            }
        }

        if (empty($foundFillers)) {
            $checks[] = [
                'name' => 'Direct Writing Standards',
                'passed' => true,
                'message' => 'No conversational filler or throat-clearing phrases detected.',
            ];
        } else {
            $score -= min(15, count($foundFillers) * 5);
            $checks[] = [
                'name' => 'Direct Writing Standards',
                'passed' => false,
                'message' => 'Detected filler phrases: '.implode(', ', $foundFillers),
            ];
            $warnings[] = 'Violates direct writing standard: remove introductory filler sentences.';
        }

        // 3. Check: Markdown Tables & Structured Technical Formatting
        $tablesCount = preg_match_all('/\|[^\r\n]+\|\r?\n\|[\s\-:|]+\|\r?\n\|[^\r\n]+\|/', $markdown);
        if ($tablesCount > 0) {
            $checks[] = [
                'name' => 'Structured Data Presentation',
                'passed' => true,
                'message' => "Document contains {$tablesCount} structured technical Markdown tables.",
            ];
        } else {
            $score -= 10;
            $checks[] = [
                'name' => 'Structured Data Presentation',
                'passed' => false,
                'message' => 'No Markdown tables detected. Structured technical information should use tables.',
            ];
            $warnings[] = 'Consider presenting configurations, tech stacks, or endpoint parameters in Markdown tables.';
        }

        // 4. Check: Code Blocks & Diagrams
        $codeBlocksCount = preg_match_all('/```[a-z0-9_-]*\r?\n[\s\S]*?\r?\n```/i', $markdown);
        $diagramsCount = preg_match_all('/```mermaid\r?\n[\s\S]*?\r?\n```/i', $markdown);

        if (in_array($docType, ['architecture', 'business_logic'], true)) {
            if ($diagramsCount > 0) {
                $checks[] = [
                    'name' => 'Architecture / Workflow Diagram',
                    'passed' => true,
                    'message' => "Document includes {$diagramsCount} visual Mermaid architecture/workflow diagram(s).",
                ];
            } else {
                $score -= 8;
                $checks[] = [
                    'name' => 'Architecture / Workflow Diagram',
                    'passed' => false,
                    'message' => 'No Mermaid diagram found. Architecture and workflow guides benefit from a visual diagram.',
                ];
                $warnings[] = 'A Mermaid diagram is strongly recommended for architecture and workflow documentation.';
            }
        }

        // 5. Check: Citation Accuracy & File Path Verification
        $allKnownPaths = $this->buildKnownPathsSet($repository);
        $extractedCitations = [];
        if (preg_match_all('/(?:`|\()([a-zA-Z0-9_\-\.\/]+?\.[a-zA-Z0-9]{1,8})(?:`|\))/m', $markdown, $matches)) {
            foreach ($matches[1] as $match) {
                if (! str_contains($match, ' ') && (str_contains($match, '/') || str_contains($match, '.'))) {
                    $clean = trim($match, '/');
                    $extractedCitations[$clean] = true;
                }
            }
        }

        $verifiedCitations = 0;
        $unverifiedCitations = 0;
        foreach (array_keys($extractedCitations) as $path) {
            $lower = strtolower($path);
            if (isset($allKnownPaths[$lower])) {
                $verifiedCitations++;
            } else {
                // Ignore standard manifest/tool names like package.json, docker-compose.yml
                if (in_array(basename($lower), ['package.json', 'composer.json', 'readme.md', 'dockerfile', 'vite.config.ts', 'tsconfig.json'], true)) {
                    $verifiedCitations++;
                } else {
                    $unverifiedCitations++;
                }
            }
        }

        if ($verifiedCitations > 0) {
            $checks[] = [
                'name' => 'Source Evidence & File Citations',
                'passed' => true,
                'message' => "Verified {$verifiedCitations} concrete file path citations from the repository tree.",
            ];
        } else {
            $score -= 10;
            $checks[] = [
                'name' => 'Source Evidence & File Citations',
                'passed' => false,
                'message' => 'Document contains few or no verified file path citations.',
            ];
            $warnings[] = 'Cite exact source file paths in backticks to ground technical claims in reality.';
        }

        // 6. Check: Duplicated Section Headers
        $duplicateHeaders = [];
        if (preg_match_all('/^(#{1,4}\s+[^\n]+)/m', $markdown, $headerMatches)) {
            $seen = [];
            foreach ($headerMatches[1] as $h) {
                $normH = strtolower(trim($h));
                if (isset($seen[$normH])) {
                    $duplicateHeaders[] = $h;
                }
                $seen[$normH] = true;
            }
        }

        if (empty($duplicateHeaders)) {
            $checks[] = [
                'name' => 'Section Duplication Check',
                'passed' => true,
                'message' => 'No duplicate section headings detected.',
            ];
        } else {
            $score -= min(15, count($duplicateHeaders) * 5);
            $checks[] = [
                'name' => 'Section Duplication Check',
                'passed' => false,
                'message' => 'Duplicate section headings detected: '.implode(', ', array_slice($duplicateHeaders, 0, 3)),
            ];
            $warnings[] = 'Remove duplicate section headings and consolidate repetitive content.';
        }

        // 7. Check: Confirmed vs. Inferred Demarcation
        $inferredNotes = [];
        if (preg_match_all('/>\s*\*\*Note\s*\((?:Inferred|Unconfirmed)\)\*\*:\s*([^\n]+)/i', $markdown, $infMatches)) {
            foreach ($infMatches[1] as $im) {
                $inferredNotes[] = trim($im);
            }
        }

        $finalScore = max(10, min(100, $score));

        return [
            'quality_score' => $finalScore,
            'passed' => $finalScore >= 70,
            'checks' => $checks,
            'metrics' => [
                'word_count' => $wordCount,
                'reading_time_min' => $readingTimeMin,
                'tables_count' => $tablesCount,
                'code_blocks_count' => $codeBlocksCount,
                'diagrams_count' => $diagramsCount,
                'verified_citations_count' => $verifiedCitations,
                'unverified_citations_count' => $unverifiedCitations,
            ],
            'warnings' => array_values(array_unique($warnings)),
            'inferred_notes' => array_values(array_unique($inferredNotes)),
        ];
    }

    /**
     * Build a lowercase hashset of all known file and directory paths in the repository.
     *
     * @return array<string, bool>
     */
    private function buildKnownPathsSet(Repository $repository): array
    {
        $paths = [];

        $deep = $repository->deep_context ?? [];
        $treeSummary = $deep['tree_summary'] ?? [];

        foreach ($treeSummary['paths'] ?? [] as $p) {
            if (is_array($p) && ! empty($p['path'])) {
                $paths[strtolower((string) $p['path'])] = true;
            }
        }

        foreach ($deep['decoded_files'] ?? [] as $df) {
            if (is_array($df) && ! empty($df['path'])) {
                $paths[strtolower((string) $df['path'])] = true;
            }
        }

        $inv = $repository->source_inventory ?? $deep['source_inventory'] ?? [];
        foreach ($inv['extracted_files'] ?? [] as $ef) {
            if (is_array($ef) && ! empty($ef['path'])) {
                $paths[strtolower((string) $ef['path'])] = true;
            }
        }

        return $paths;
    }
}
