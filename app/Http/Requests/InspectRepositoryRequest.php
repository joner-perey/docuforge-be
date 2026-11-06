<?php

declare(strict_types=1);

namespace App\Http\Requests;

use Closure;
use Illuminate\Foundation\Http\FormRequest;

class InspectRepositoryRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        if (is_string($this->input('url'))) {
            $this->merge([
                'url' => trim($this->input('url')),
            ]);
        }
    }

    /**
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        return [
            'url' => [
                'required',
                'string',
                'max:500',
                'url:http,https',
                function (string $attribute, mixed $value, Closure $fail): void {
                    if (! is_string($value) || self::extractOwnerAndRepo($value) === null) {
                        $fail('Please provide a valid public GitHub repository URL (e.g., https://github.com/owner/repository).');
                    }
                },
            ],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'url.required' => 'Please enter a GitHub repository URL.',
            'url.url' => 'The repository URL must be a valid HTTP or HTTPS URL.',
        ];
    }

    /**
     * Extract owner and repository name from a GitHub URL.
     *
     * @return array{owner: string, repo: string}|null
     */
    public static function extractOwnerAndRepo(string $url): ?array
    {
        $parsed = parse_url(trim($url));

        if (! is_array($parsed) || ! isset($parsed['host'], $parsed['path'])) {
            return null;
        }

        $host = strtolower($parsed['host']);
        if (! in_array($host, ['github.com', 'www.github.com'], true)) {
            return null;
        }

        $path = trim($parsed['path'], '/');
        if ($path === '') {
            return null;
        }

        $segments = explode('/', $path);
        if (count($segments) < 2) {
            return null;
        }

        $owner = $segments[0];
        $repo = preg_replace('/\.git$/i', '', $segments[1]) ?? $segments[1];

        if ($owner === '' || $repo === '') {
            return null;
        }

        if (
            ! preg_match('/^[a-zA-Z0-9](?:[a-zA-Z0-9._-]{0,38})$/', $owner)
            || ! preg_match('/^[a-zA-Z0-9._-]{1,100}$/', $repo)
        ) {
            return null;
        }

        $reservedOwners = ['settings', 'orgs', 'organizations', 'explore', 'topics', 'trending', 'collections', 'events', 'sponsors', 'login', 'join', 'pricing', 'features', 'marketplace', 'notifications', 'new', 'search'];
        if (in_array(strtolower($owner), $reservedOwners, true)) {
            return null;
        }

        return [
            'owner' => $owner,
            'repo' => $repo,
        ];
    }
}

