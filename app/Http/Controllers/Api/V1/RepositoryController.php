<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\InspectRepositoryRequest;
use App\Http\Traits\ApiResponse;
use App\Models\Repository;
use App\Models\User;
use App\Services\GitHub\GitHubRepositoryService;
use App\Services\Repository\RepositoryManagerService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class RepositoryController extends Controller
{
    use ApiResponse;

    public function __construct(
        private readonly GitHubRepositoryService $gitHubRepositoryService,
        private readonly RepositoryManagerService $repositoryManagerService,
    ) {}

    /**
     * Inspect a public GitHub repository URL and return its metadata, languages, root structure,
     * and optional deep repository context (recursive tree + decoded key manifests).
     */
    public function inspect(InspectRepositoryRequest $request): JsonResponse
    {
        /** @var string $url */
        $url = $request->validated('url');
        $includeDeepContext = $request->boolean('include_deep_context', true);

        $inspectionData = $this->gitHubRepositoryService->inspectByUrl($url, $includeDeepContext);

        return $this->successResponse(
            data: $inspectionData,
            message: 'Repository inspected successfully.',
        );
    }

    /**
     * Preview a single file's decoded content from a public GitHub repository URL.
     */
    public function previewFileByUrl(InspectRepositoryRequest $request): JsonResponse
    {
        $request->validate([
            'path' => ['required', 'string', 'max:500'],
            'branch' => ['nullable', 'string', 'max:120'],
        ]);

        /** @var string $url */
        $url = $request->validated('url');
        $coordinates = InspectRepositoryRequest::extractOwnerAndRepo($url);

        if ($coordinates === null) {
            return $this->errorResponse('Invalid GitHub repository URL.', 422);
        }

        $path = (string) $request->input('path');
        $branch = (string) ($request->input('branch') ?: 'main');

        $fileData = $this->gitHubRepositoryService->fetchFileContent(
            $coordinates['owner'],
            $coordinates['repo'],
            $path,
            $branch
        );

        return $this->successResponse(
            data: $fileData,
            message: 'File content retrieved successfully.',
        );
    }

    /**
     * List all saved repositories for the authenticated user.
     */
    public function index(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $search = $request->query('search');

        $repositories = $this->repositoryManagerService->listForUser(
            $user,
            is_string($search) ? $search : null
        );

        return $this->successResponse(
            data: $repositories,
            message: 'Saved repositories retrieved successfully.',
        );
    }

    /**
     * Inspect and persist a GitHub repository (including deep context) for the authenticated user.
     */
    public function store(InspectRepositoryRequest $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        /** @var string $url */
        $url = $request->validated('url');

        $repository = $this->repositoryManagerService->saveFromUrl($user, $url);

        return $this->successResponse(
            data: $repository->toApiPayload(includeDeepContext: true),
            message: 'Repository saved and analyzed successfully.',
            status: 201,
        );
    }

    /**
     * Retrieve a single saved repository owned by the authenticated user.
     */
    public function show(Request $request, Repository $repository): JsonResponse
    {
        if ($repository->user_id !== $request->user()?->id) {
            return $this->errorResponse('You do not have permission to view this repository.', 403);
        }

        return $this->successResponse(
            data: $repository->toApiPayload(includeDeepContext: true),
            message: 'Repository retrieved successfully.',
        );
    }

    /**
     * Re-sync a saved repository with GitHub and refresh its deep context.
     */
    public function sync(Request $request, Repository $repository): JsonResponse
    {
        if ($repository->user_id !== $request->user()?->id) {
            return $this->errorResponse('You do not have permission to sync this repository.', 403);
        }

        $synced = $this->repositoryManagerService->syncRepository($repository);

        return $this->successResponse(
            data: $synced->toApiPayload(includeDeepContext: true),
            message: 'Repository synced with GitHub successfully.',
        );
    }

    /**
     * Fetch and decode a file's content from a saved repository.
     */
    public function file(Request $request, Repository $repository): JsonResponse
    {
        if ($repository->user_id !== $request->user()?->id) {
            return $this->errorResponse('You do not have permission to access this repository.', 403);
        }

        $request->validate([
            'path' => ['required', 'string', 'max:500'],
        ]);

        $path = (string) $request->query('path', '');
        $fileData = $this->gitHubRepositoryService->fetchFileContent(
            $repository->owner,
            $repository->name,
            $path,
            $repository->default_branch
        );

        return $this->successResponse(
            data: $fileData,
            message: 'File content retrieved successfully.',
        );
    }

    /**
     * Delete a saved repository owned by the authenticated user.
     */
    public function destroy(Request $request, Repository $repository): JsonResponse
    {
        if ($repository->user_id !== $request->user()?->id) {
            return $this->errorResponse('You do not have permission to delete this repository.', 403);
        }

        $repository->delete();

        return $this->successResponse(
            data: null,
            message: 'Repository removed from your workspace.',
        );
    }
}
