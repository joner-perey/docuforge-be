<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Traits\ApiResponse;
use App\Models\GeneratedDocument;
use App\Models\Repository;
use App\Models\User;
use App\Services\AI\DocumentationGeneratorService;
use App\Services\AI\DocumentationTemplateService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\StreamedResponse;

class DocumentController extends Controller
{
    use ApiResponse;

    public function __construct(
        private readonly DocumentationGeneratorService $documentationGeneratorService,
    ) {}

    /**
     * List all generated documents for the authenticated user.
     */
    public function index(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        $query = $user->documents()
            ->with('repository:id,name,full_name,html_url,primary_language')
            ->orderByDesc('created_at')
            ->orderByDesc('id');

        if ($request->filled('repository_id')) {
            $query->where('repository_id', (int) $request->query('repository_id'));
        }

        if ($request->filled('doc_type')) {
            $query->where('doc_type', (string) $request->query('doc_type'));
        }

        $documents = $query
            ->get()
            ->map(fn (GeneratedDocument $doc) => $doc->toApiPayload())
            ->all();

        return $this->successResponse(
            data: $documents,
            message: 'Generated documents retrieved successfully.',
        );
    }

    /**
     * Generate AI documentation for a saved repository.
     */
    public function generate(Request $request, Repository $repository): JsonResponse
    {
        /** @var User|null $user */
        $user = $request->user();

        if ($user === null || $repository->user_id !== $user->id) {
            return $this->errorResponse('You do not have permission to generate documentation for this repository.', 403);
        }

        /** @var array{doc_type: string, custom_instructions?: string|null, model?: string|null, target_audience?: string|null, documentation_depth?: string|null, writing_style?: string|null} $validated */
        $validated = $request->validate([
            'doc_type' => [
                'required',
                'string',
                Rule::in(array_keys(DocumentationGeneratorService::DOC_TYPES)),
            ],
            'custom_instructions' => ['nullable', 'string', 'max:2000'],
            'model' => ['nullable', 'string', 'max:150'],
            'target_audience' => [
                'nullable',
                'string',
                Rule::in(array_keys(DocumentationTemplateService::PROFILE_AUDIENCES)),
            ],
            'documentation_depth' => [
                'nullable',
                'string',
                Rule::in(array_keys(DocumentationTemplateService::PROFILE_DEPTHS)),
            ],
            'writing_style' => [
                'nullable',
                'string',
                Rule::in(array_keys(DocumentationTemplateService::PROFILE_STYLES)),
            ],
        ]);

        $customProfile = array_filter([
            'target_audience' => $validated['target_audience'] ?? null,
            'documentation_depth' => $validated['documentation_depth'] ?? null,
            'writing_style' => $validated['writing_style'] ?? null,
        ]);

        $document = $this->documentationGeneratorService->generateForRepository(
            user: $user,
            repository: $repository,
            docType: $validated['doc_type'],
            customInstructions: $validated['custom_instructions'] ?? null,
            requestedModel: $validated['model'] ?? null,
            customProfile: $customProfile !== [] ? $customProfile : null,
        );

        $document->load('repository:id,name,full_name,html_url,primary_language');

        return $this->successResponse(
            data: $document->toApiPayload(),
            message: 'Documentation generated and saved successfully.',
            status: 201,
        );
    }

    /**
     * Retrieve a single generated document owned by the authenticated user.
     */
    public function show(Request $request, GeneratedDocument $document): JsonResponse
    {
        if ($document->user_id !== $request->user()?->id) {
            return $this->errorResponse('You do not have permission to view this document.', 403);
        }

        $document->load('repository:id,name,full_name,html_url,primary_language');

        return $this->successResponse(
            data: $document->toApiPayload(),
            message: 'Document retrieved successfully.',
        );
    }

    /**
     * Update a generated document's title and Markdown content.
     */
    public function update(Request $request, GeneratedDocument $document): JsonResponse
    {
        if ($document->user_id !== $request->user()?->id) {
            return $this->errorResponse('You do not have permission to edit this document.', 403);
        }

        /** @var array{title: string, content: string} $validated */
        $validated = $request->validate([
            'title' => ['required', 'string', 'min:2', 'max:255'],
            'content' => ['required', 'string'],
        ]);

        $updated = $this->documentationGeneratorService->updateDocument(
            document: $document,
            title: $validated['title'],
            content: $validated['content'],
        );

        $updated->load('repository:id,name,full_name,html_url,primary_language');

        return $this->successResponse(
            data: $updated->toApiPayload(),
            message: 'Document saved successfully.',
        );
    }

    /**
     * Download the generated document as a Markdown (.md) file.
     */
    public function download(Request $request, GeneratedDocument $document): StreamedResponse|JsonResponse
    {
        if ($document->user_id !== $request->user()?->id) {
            return $this->errorResponse('You do not have permission to download this document.', 403);
        }

        $filename = (Str::slug($document->title) ?: 'documentation').'.md';

        if ($document->file_path && Storage::disk('local')->exists($document->file_path)) {
            return Storage::disk('local')->download($document->file_path, $filename, [
                'Content-Type' => 'text/markdown; charset=UTF-8',
            ]);
        }

        return response()->streamDownload(function () use ($document): void {
            echo $document->content;
        }, $filename, [
            'Content-Type' => 'text/markdown; charset=UTF-8',
        ]);
    }

    /**
     * Delete a generated document and remove its file from storage.
     */
    public function destroy(Request $request, GeneratedDocument $document): JsonResponse
    {
        if ($document->user_id !== $request->user()?->id) {
            return $this->errorResponse('You do not have permission to delete this document.', 403);
        }

        $this->documentationGeneratorService->deleteDocument($document);

        return $this->successResponse(
            data: null,
            message: 'Document deleted successfully.',
        );
    }
}

