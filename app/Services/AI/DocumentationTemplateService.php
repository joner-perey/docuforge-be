<?php

declare(strict_types=1);

namespace App\Services\AI;

use App\Models\Repository;

class DocumentationTemplateService
{
    /**
     * Supported documentation template specifications.
     */
    public const TEMPLATES = [
        'readme' => [
            'id' => 'readme',
            'label' => 'Comprehensive README.md',
            'short_label' => 'README.md',
            'purpose' => 'Help readers quickly understand, set up, configure, and run the project.',
            'default_audience' => 'developers',
            'required_sections' => [
                'Project Overview & Purpose',
                'Key Features & Capabilities',
                'Technology Stack & Toolchain',
                'Prerequisites & Environment Requirements',
                'Installation & Local Setup',
                'Environment Configuration',
                'Running the Application',
                'Available Commands & Scripts',
            ],
            'relevant_categories' => ['manifest_and_config', 'api_and_routes', 'business_logic'],
        ],
        'architecture' => [
            'id' => 'architecture',
            'label' => 'System Architecture & Design Guide',
            'short_label' => 'Architecture',
            'purpose' => 'Explain the internal technical structure, component relationships, data flow, and design patterns.',
            'default_audience' => 'architects',
            'required_sections' => [
                'System Architecture Overview',
                'Application Layers & Directory Responsibilities',
                'Component & Module Relationships',
                'Database & Persistence Architecture',
                'External Integrations & Third-Party Services',
                'Authentication, Authorization & Security Architecture',
                'Deployment & Runtime Architecture',
                'Architectural Inferences vs. Confirmed Source Evidence',
            ],
            'relevant_categories' => ['manifest_and_config', 'database_and_models', 'business_logic', 'api_and_routes'],
        ],
        'api_reference' => [
            'id' => 'api_reference',
            'label' => 'API & Endpoint Reference',
            'short_label' => 'API Reference',
            'purpose' => 'Provide accurate technical API information for discovered endpoints, handlers, and clients.',
            'default_audience' => 'developers',
            'required_sections' => [
                'API Overview & Protocol Standards',
                'Authentication & Header Specifications',
                'Discovered Endpoints Catalog',
                'Endpoint Parameter & Response Details',
                'Frontend API Client & State Hooks',
                'Source Evidence & Accuracy Verification',
            ],
            'relevant_categories' => ['api_and_routes', 'manifest_and_config'],
        ],
        'onboarding_guide' => [
            'id' => 'onboarding_guide',
            'label' => 'Developer Onboarding & Contribution Guide',
            'short_label' => 'Onboarding',
            'purpose' => 'Help a new software engineer understand the project, run tests, and make their first contribution.',
            'default_audience' => 'developers',
            'required_sections' => [
                '60-Second Mental Model of the Application',
                'Prerequisites & Toolchain Setup Checklist',
                'Codebase Navigation Map',
                'Application Execution Flow & Communication',
                'Step-by-Step Feature Implementation Guide',
                'Automated Testing Guide',
                'Debugging Scenarios & Common Issues',
            ],
            'relevant_categories' => ['manifest_and_config', 'business_logic', 'frontend', 'tests'],
        ],
        'business_logic' => [
            'id' => 'business_logic',
            'label' => 'Business Logic & Workflow Documentation',
            'short_label' => 'Business Logic',
            'purpose' => 'Explain what the software actually does from a business, operational, and domain perspective.',
            'default_audience' => 'stakeholders',
            'required_sections' => [
                'Business Domain & Operational Objectives',
                'User Roles, Actors & Permissions',
                'Core Business Entities & Status Lifecycles',
                'Step-by-Step Business Workflows',
                'Business Rules & Validation Gates',
                'Automated Background Actions & Notifications',
                'Exception Handling & Business Failure Modes',
                'Confirmed Business Rules vs. Inferred Intent',
            ],
            'relevant_categories' => ['business_logic', 'database_and_models', 'api_and_routes'],
        ],
    ];

    /**
     * Generation profile options and their instructions.
     */
    public const PROFILE_AUDIENCES = [
        'developers' => [
            'label' => 'Software Developers',
            'instruction' => 'Write for software engineers. Emphasize concrete code symbols, directory paths, CLI commands, implementation mechanics, technical constraints, and developer ergonomics.',
        ],
        'architects' => [
            'label' => 'Technical Leads / Architects',
            'instruction' => 'Write for principal architects and engineering leads. Emphasize system boundaries, data contracts, modularity, design trade-offs, security invariants, scalability factors, and component interactions.',
        ],
        'stakeholders' => [
            'label' => 'Business Analysts / Stakeholders',
            'instruction' => 'Write for product managers and stakeholders. Focus on business value, user journeys, operational rules, entity lifecycles, and capabilities. Keep technical jargon minimal and translate code constructs into domain logic.',
        ],
        'mixed' => [
            'label' => 'Mixed Audience',
            'instruction' => 'Provide a balanced presentation: begin sections with high-level conceptual summaries accessible to business readers, followed by precise technical specifications, tables, and file references for developers.',
        ],
    ];

    public const PROFILE_DEPTHS = [
        'concise' => [
            'label' => 'Concise',
            'instruction' => 'Produce a tight, high-density document. Use compact bullet points and summary tables. Omit conversational filler. Prioritize immediate facts and essential instructions.',
            'max_length_hint' => 'Target around 800-1200 words.',
        ],
        'balanced' => [
            'label' => 'Balanced',
            'instruction' => 'Produce a balanced standard document. Provide complete conceptual coverage with structured tables, representative examples where useful, and clear section progression without overwhelming length.',
            'max_length_hint' => 'Target around 1500-2200 words.',
        ],
        'comprehensive' => [
            'label' => 'Comprehensive',
            'instruction' => 'Produce an exhaustive, in-depth technical manual. Include thorough parameter tables, full edge-case descriptions, detailed step-by-step procedures, Mermaid diagrams, and explicit file citations.',
            'max_length_hint' => 'Target around 2500-3500 words.',
        ],
    ];

    public const PROFILE_STYLES = [
        'direct' => [
            'label' => 'Direct and Straightforward',
            'instruction' => 'Use active voice and direct declarative prose. State facts immediately without introductory throat-clearing (never say "Welcome to this document" or "In this section we will examine"). Focus on what the system does and how to work with it.',
        ],
        'tutorial' => [
            'label' => 'Step-by-Step Tutorial',
            'instruction' => 'Adopt an instructional walkthrough tone. Structure procedures into sequential numbered steps with clear actions ("1. Verify prerequisites", "2. Execute migration", "3. Confirm output"). Highlight practical tips and verification steps.',
        ],
        'formal' => [
            'label' => 'Formal Technical Documentation',
            'instruction' => 'Adopt an objective, third-person engineering specification style. Use formal technical terminology, structured tables, rigorous definitions, and explicit interface contracts.',
        ],
    ];

    /**
     * Resolve and normalize the documentation generation profile.
     *
     * @param  array{target_audience?: string|null, documentation_depth?: string|null, writing_style?: string|null}|null  $customProfile
     * @return array{target_audience: string, documentation_depth: string, writing_style: string}
     */
    public function resolveProfile(string $docType, ?array $customProfile = null): array
    {
        $template = self::TEMPLATES[$docType] ?? self::TEMPLATES['readme'];

        $audience = $customProfile['target_audience'] ?? null;
        if (! is_string($audience) || ! array_key_exists($audience, self::PROFILE_AUDIENCES)) {
            $audience = $template['default_audience'];
        }

        $depth = $customProfile['documentation_depth'] ?? null;
        if (! is_string($depth) || ! array_key_exists($depth, self::PROFILE_DEPTHS)) {
            $depth = 'balanced';
        }

        $style = $customProfile['writing_style'] ?? null;
        if (! is_string($style) || ! array_key_exists($style, self::PROFILE_STYLES)) {
            $style = $docType === 'onboarding_guide' ? 'tutorial' : 'direct';
        }

        return [
            'target_audience' => $audience,
            'documentation_depth' => $depth,
            'writing_style' => $style,
        ];
    }

    /**
     * Build the specialized system prompt for the chosen template, profile, and universal writing standards.
     *
     * @param  array{target_audience: string, documentation_depth: string, writing_style: string}  $profile
     */
    public function buildSystemPrompt(string $docType, array $profile): string
    {
        $template = self::TEMPLATES[$docType] ?? self::TEMPLATES['readme'];
        $audienceInfo = self::PROFILE_AUDIENCES[$profile['target_audience']];
        $depthInfo = self::PROFILE_DEPTHS[$profile['documentation_depth']];
        $styleInfo = self::PROFILE_STYLES[$profile['writing_style']];

        $requiredSectionsList = implode("\n- ", $template['required_sections']);

        return <<<PROMPT
You are DocuForgeAI, an elite software architect and principal technical documentation engineer.
Your task is to generate a distinct, production-grade **{$template['label']}** based strictly on analyzed source code and repository facts.

## TEMPLATE SPECIFICATION
- **Template ID**: `{$template['id']}`
- **Purpose**: {$template['purpose']}
- **Mandatory Sections to Include**:
- {$requiredSectionsList}

## DOCUMENTATION PROFILE SETTINGS
- **Target Audience**: {$audienceInfo['label']} — {$audienceInfo['instruction']}
- **Documentation Depth**: {$depthInfo['label']} — {$depthInfo['instruction']} ({$depthInfo['max_length_hint']})
- **Writing Style**: {$styleInfo['label']} — {$styleInfo['instruction']}

## UNIVERSAL WRITING STANDARDS (STRICT RULES)
1. **Directness Over Fluff**: Never write empty filler intros like "Welcome to this guide", "This document aims to explain...", or "In the modern software landscape...". Start immediately with the first substantive heading and concrete facts.
2. **Short, Focused Paragraphs**: Write 2 to 4 concise sentences per paragraph. Explain one concept per paragraph.
3. **Tables for Structured Data**: Use Markdown tables for tech stack components, configuration keys, API parameters, database fields, and command options.
4. **Numbered Steps for Procedures**: Use `1.`, `2.`, `3.` numbered lists for workflows, setup sequences, and tutorials.
5. **Accurate Evidence & Citations**: Cite real file paths in backticks (e.g. `routes/api.php`, `app/Models/Order.php`, `src/pages/Dashboard.tsx`) whenever mentioning endpoints, models, services, or configurations.
6. **Zero Hallucination / Unsupported Assumptions**: NEVER invent endpoints, database columns, configuration flags, or business rules not verified in the source files or manifests.
7. **Confirmed vs. Inferred Demarcation**: If describing behavior not 100% verified in code, prefix it explicitly with:
   > **Note (Inferred)**: [Brief explanation of inferred behavior from structure/manifests]
8. **Mermaid Diagrams**: For Architecture and Business Logic templates, provide valid Mermaid diagrams (```mermaid ... ```) illustrating the component flow or business sequence.
9. **Raw Markdown Output**: Output ready-to-render Markdown directly. Do not wrap the entire response in an outer ```markdown block.
PROMPT;
    }

    /**
     * Curate only the repository knowledge relevant to the requested template.
     * Prevents dumping monolithic, irrelevant source code into every prompt.
     *
     * @param  array<string, mixed>  $aiAnalysis
     * @param  array<int, array<string, mixed>>  $extractedFiles
     * @return array{
     *     curated_findings_summary: string,
     *     curated_files: array<int, array<string, mixed>>,
     *     omitted_categories: array<int, string>
     * }
     */
    public function curateKnowledgeForTemplate(
        string $docType,
        array $aiAnalysis,
        array $extractedFiles
    ): array {
        $template = self::TEMPLATES[$docType] ?? self::TEMPLATES['readme'];
        $relevantCats = $template['relevant_categories'];

        $confirmed = $aiAnalysis['confirmed_findings'] ?? [];
        $summaryLines = [];

        // Curate static findings based on template focus
        switch ($docType) {
            case 'api_reference':
                $summaryLines[] = "### Verified API Route Endpoints (".count($confirmed['api_endpoints'] ?? []).' found)';
                foreach (array_slice($confirmed['api_endpoints'] ?? [], 0, 45) as $ep) {
                    $handler = ! empty($ep['handler']) ? " -> `{$ep['handler']}`" : '';
                    $summaryLines[] = "- `{$ep['method']} {$ep['uri']}`{$handler} (Source: `{$ep['source_file']}`)";
                }
                $summaryLines[] = "\n### Supporting Controllers & Form Requests";
                foreach (array_slice($confirmed['controllers'] ?? [], 0, 20) as $c) {
                    $actions = ! empty($c['methods']) ? ' — Actions: `'.implode('()`, `', $c['methods']).'()`' : '';
                    $summaryLines[] = "- `{$c['name']}`{$actions} (`{$c['source_file']}`)";
                }
                $summaryLines[] = "\n### Frontend API Clients";
                foreach (array_slice($confirmed['frontend_modules'] ?? [], 0, 15) as $fe) {
                    if (str_contains($fe['type'], 'API Client') || ! empty($fe['details'])) {
                        $summaryLines[] = "- `{$fe['name']}` [{$fe['type']}] — {$fe['details']} (`{$fe['source_file']}`)";
                    }
                }
                break;

            case 'architecture':
                $summaryLines[] = "### Database Entities, Tables & Relationships (".count($confirmed['database_entities'] ?? []).' found)';
                foreach (array_slice($confirmed['database_entities'] ?? [], 0, 30) as $ent) {
                    $fields = ! empty($ent['fields']) ? ' | Fields: `'.implode('`, `', array_slice($ent['fields'], 0, 10)).'`' : '';
                    $rels = ! empty($ent['relationships']) ? ' | Relationships: '.implode(', ', $ent['relationships']) : '';
                    $summaryLines[] = "- **{$ent['type']} `{$ent['name']}`**{$fields}{$rels} (`{$ent['source_file']}`)";
                }
                $summaryLines[] = "\n### Controllers & Core Services";
                foreach (array_slice($confirmed['controllers'] ?? [], 0, 15) as $c) {
                    $summaryLines[] = "- Controller `{$c['name']}` (`{$c['source_file']}`)";
                }
                foreach (array_slice($confirmed['services_and_business_logic'] ?? [], 0, 20) as $s) {
                    $summaryLines[] = "- {$s['role']} `{$s['name']}` (`{$s['source_file']}`)";
                }
                $summaryLines[] = "\n### External Integrations & SDKs";
                foreach ($confirmed['external_integrations'] ?? [] as $ext) {
                    $summaryLines[] = "- **{$ext['name']}**: {$ext['evidence']} (`{$ext['source_file']}`)";
                }
                break;

            case 'business_logic':
                $summaryLines[] = "### Core Services, Jobs & Domain Logic (".count($confirmed['services_and_business_logic'] ?? []).' found)';
                foreach (array_slice($confirmed['services_and_business_logic'] ?? [], 0, 30) as $s) {
                    $methods = ! empty($s['methods']) ? ' — Methods: `'.implode('()`, `', array_slice($s['methods'], 0, 10)).'()`' : '';
                    $summaryLines[] = "- **{$s['name']}** ({$s['role']}){$methods} (`{$s['source_file']}`)";
                }
                $summaryLines[] = "\n### Domain Entities & Potential Status Lifecycles";
                foreach (array_slice($confirmed['database_entities'] ?? [], 0, 20) as $ent) {
                    $fields = ! empty($ent['fields']) ? 'Fields: `'.implode('`, `', array_slice($ent['fields'], 0, 8)).'`' : '';
                    $summaryLines[] = "- **{$ent['name']}** ({$ent['type']}) — {$fields} (`{$ent['source_file']}`)";
                }
                $summaryLines[] = "\n### Key Route Handlers & Controllers";
                foreach (array_slice($confirmed['api_endpoints'] ?? [], 0, 25) as $ep) {
                    $summaryLines[] = "- `{$ep['method']} {$ep['uri']}` -> {$ep['handler']} (`{$ep['source_file']}`)";
                }
                break;

            case 'onboarding_guide':
                $summaryLines[] = "### Available Scripts & Commands (".count($confirmed['scripts'] ?? []).' found)';
                foreach ($confirmed['scripts'] ?? [] as $sc) {
                    $summaryLines[] = "- `{$sc['name']}`: `{$sc['command']}` (Source: `{$sc['source_file']}`)";
                }
                $summaryLines[] = "\n### Core Automated Tests (".count($confirmed['test_cases'] ?? []).' found)';
                foreach (array_slice($confirmed['test_cases'] ?? [], 0, 20) as $tc) {
                    $summaryLines[] = "- [{$tc['framework']}] `{$tc['name']}` (`{$tc['source_file']}`)";
                }
                $summaryLines[] = "\n### Core Dependencies";
                $deps = array_slice($confirmed['dependencies'] ?? [], 0, 25);
                $summaryLines[] = '- '.implode(', ', array_map(fn ($d) => "`{$d}`", $deps));
                break;

            case 'readme':
            default:
                $summaryLines[] = "### Project Dependencies & Manifests";
                $deps = array_slice($confirmed['dependencies'] ?? [], 0, 20);
                $summaryLines[] = '- '.implode(', ', array_map(fn ($d) => "`{$d}`", $deps));
                $summaryLines[] = "\n### Available Commands";
                foreach ($confirmed['scripts'] ?? [] as $sc) {
                    $summaryLines[] = "- `{$sc['name']}`: `{$sc['command']}` (`{$sc['source_file']}`)";
                }
                $summaryLines[] = "\n### Confirmed Features & Entry Points";
                foreach (array_slice($confirmed['api_endpoints'] ?? [], 0, 15) as $ep) {
                    $summaryLines[] = "- Endpoint: `{$ep['method']} {$ep['uri']}` (`{$ep['source_file']}`)";
                }
                foreach (array_slice($confirmed['frontend_modules'] ?? [], 0, 10) as $fe) {
                    $summaryLines[] = "- UI Module: `{$fe['name']}` [{$fe['type']}] (`{$fe['source_file']}`)";
                }
                break;
        }

        // Filter extracted source files to only relevant categories
        $curatedFiles = [];
        $omittedCategories = [];
        $curatedChars = 0;
        $maxCharsBudget = 45000;

        foreach ($extractedFiles as $file) {
            if (! is_array($file)) {
                continue;
            }

            $cat = (string) ($file['category'] ?? 'manifest_and_config');
            if (! in_array($cat, $relevantCats, true)) {
                $omittedCategories[$cat] = true;

                continue;
            }

            $content = (string) ($file['content'] ?? '');
            $len = mb_strlen($content);

            if ($curatedChars + $len > $maxCharsBudget) {
                $remaining = $maxCharsBudget - $curatedChars;
                if ($remaining > 600) {
                    $fileCopy = $file;
                    $fileCopy['content'] = mb_substr($content, 0, $remaining)."\n// ... [Curated context limit reached]";
                    $fileCopy['truncated'] = true;
                    $curatedFiles[] = $fileCopy;
                    $curatedChars += $remaining;
                }
                break;
            }

            $curatedFiles[] = $file;
            $curatedChars += $len;
        }

        return [
            'curated_findings_summary' => implode("\n", $summaryLines),
            'curated_files' => $curatedFiles,
            'omitted_categories' => array_keys($omittedCategories),
        ];
    }

    /**
     * Build the curated user prompt containing metadata, profile parameters, and filtered code context.
     *
     * @param  array{target_audience: string, documentation_depth: string, writing_style: string}  $profile
     * @param  array<string, mixed>  $knowledge
     */
    public function buildUserPrompt(
        Repository $repository,
        string $docType,
        array $profile,
        array $knowledge,
        ?string $customInstructions = null
    ): string {
        $template = self::TEMPLATES[$docType] ?? self::TEMPLATES['readme'];
        $audienceInfo = self::PROFILE_AUDIENCES[$profile['target_audience']];
        $depthInfo = self::PROFILE_DEPTHS[$profile['documentation_depth']];
        $styleInfo = self::PROFILE_STYLES[$profile['writing_style']];

        $deep = $repository->deep_context ?? [];
        $treeSummary = $deep['tree_summary'] ?? ['total_files' => 0, 'total_directories' => 0, 'architectural_directories' => []];
        $detectedStack = $repository->detected_stack ?? $deep['detected_stack'] ?? [];
        $projectType = (string) ($detectedStack['project_type'] ?? ($repository->primary_language ?: 'Software Application'));
        $frameworks = ! empty($detectedStack['frameworks']) ? implode(', ', $detectedStack['frameworks']) : ($repository->primary_language ?: 'Standard Stack');

        $archDirs = collect($treeSummary['architectural_directories'] ?? [])
            ->map(fn (array $d) => "- `/{$d['path']}`: {$d['purpose']}")
            ->implode("\n");

        $curatedSourceCode = '';
        foreach ($knowledge['curated_files'] as $f) {
            $role = $f['role'] ?? $f['reason'] ?? 'Source File';
            $curatedSourceCode .= "\n#### File: `{$f['path']}` ({$role})\n```\n{$f['content']}\n```\n";
        }

        $instructionsBlock = ($customInstructions !== null && trim($customInstructions) !== '')
            ? "\n## Custom Focus Instructions\n".trim($customInstructions)."\n"
            : '';

        $requiredSectionsPrompt = implode("\n- ", $template['required_sections']);

        return <<<PROMPT
Generate the **{$template['label']}** for `{$repository->full_name}`.

## Execution Requirements
- **Template Focus**: {$template['purpose']}
- **Target Audience**: {$audienceInfo['label']} ({$audienceInfo['instruction']})
- **Depth**: {$depthInfo['label']} ({$depthInfo['instruction']})
- **Writing Style**: {$styleInfo['label']} ({$styleInfo['instruction']})
{$instructionsBlock}
## Mandatory Document Sections
Your output MUST contain dedicated headings for each of these sections (do not merge or omit them):
- {$requiredSectionsPrompt}

## Repository Identity & Stack
- **Full Name**: `{$repository->full_name}`
- **Repository URL**: {$repository->html_url}
- **Description**: {$repository->description}
- **Default Branch**: `{$repository->default_branch}`
- **Detected Project Type**: {$projectType}
- **Detected Frameworks**: {$frameworks}
- **Primary Language**: {$repository->primary_language}
- **License**: {$repository->license_name}

## Architectural Directories
{$archDirs}

## Curated Technical Findings for {$template['label']}
{$knowledge['curated_findings_summary']}

## Extracted Source Code Context
{$curatedSourceCode}
PROMPT;
    }
}

