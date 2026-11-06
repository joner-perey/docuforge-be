<?php

declare(strict_types=1);

use App\Models\User;
use App\Services\AI\RepositoryCodeAnalyzerService;
use App\Services\GitHub\GitHubSourceExtractorService;
use App\Services\GitHub\RepositoryFileDiscoveryService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;

uses(RefreshDatabase::class);

test('it discovers, extracts, decodes, and analyzes nested source files from a Laravel repository while excluding vendor and lock files', function () {
    Cache::flush();

    $routesApiContent = <<<'PHP'
<?php
use App\Http\Controllers\Api\OrderController;
use Illuminate\Support\Facades\Route;

Route::get('/v1/orders', [OrderController::class, 'index']);
Route::post('/v1/orders', [OrderController::class, 'store']);
PHP;

    $orderModelContent = <<<'PHP'
<?php
namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

#[Fillable(['user_id', 'total_cents', 'status'])]
class Order extends Model
{
    public function user()
    {
        return $this->belongsTo(User::class);
    }

    public function items()
    {
        return $this->hasMany(OrderItem::class);
    }
}
PHP;

    $migrationContent = <<<'PHP'
<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('orders', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained();
            $table->integer('total_cents');
            $table->string('status');
            $table->timestamps();
        });
    }
};
PHP;

    $controllerContent = <<<'PHP'
<?php
namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\Billing\OrderProcessingService;

class OrderController extends Controller
{
    public function index() {}
    public function store() {}
}
PHP;

    $serviceContent = <<<'PHP'
<?php
namespace App\Services\Billing;

class OrderProcessingService
{
    public function createOrder(array $payload): array
    {
        return $payload;
    }

    public function capturePayment(int $orderId): bool
    {
        return true;
    }
}
PHP;

    Http::fake([
        'https://api.github.com/repos/acme/laravel-commerce' => Http::response([
            'id' => 5001,
            'name' => 'laravel-commerce',
            'full_name' => 'acme/laravel-commerce',
            'private' => false,
            'visibility' => 'public',
            'description' => 'Laravel E-Commerce API',
            'html_url' => 'https://github.com/acme/laravel-commerce',
            'default_branch' => 'main',
            'language' => 'PHP',
            'topics' => ['laravel', 'php', 'api'],
            'size' => 1420,
            'stargazers_count' => 120,
            'forks_count' => 18,
            'open_issues_count' => 2,
            'subscribers_count' => 10,
            'owner' => [
                'login' => 'acme',
                'avatar_url' => null,
                'html_url' => 'https://github.com/acme',
                'type' => 'Organization',
            ],
        ], 200),
        'https://api.github.com/repos/acme/laravel-commerce/languages' => Http::response([
            'PHP' => 92000,
        ], 200),
        'https://api.github.com/repos/acme/laravel-commerce/contents?*' => Http::response([
            ['name' => 'app', 'path' => 'app', 'type' => 'dir', 'size' => 0],
            ['name' => 'routes', 'path' => 'routes', 'type' => 'dir', 'size' => 0],
            ['name' => 'database', 'path' => 'database', 'type' => 'dir', 'size' => 0],
            ['name' => 'composer.json', 'path' => 'composer.json', 'type' => 'file', 'size' => 450],
        ], 200),
        'https://api.github.com/repos/acme/laravel-commerce/git/trees/*' => Http::response([
            'sha' => 'tree-laravel-1',
            'truncated' => false,
            'tree' => [
                ['path' => 'app', 'type' => 'tree'],
                ['path' => 'routes', 'type' => 'tree'],
                ['path' => 'database', 'type' => 'tree'],
                ['path' => 'composer.json', 'type' => 'blob', 'size' => 450, 'sha' => 'sha-composer'],
                ['path' => 'composer.lock', 'type' => 'blob', 'size' => 240000, 'sha' => 'sha-lock'],
                ['path' => 'vendor/autoload.php', 'type' => 'blob', 'size' => 1200, 'sha' => 'sha-vendor-1'],
                ['path' => 'vendor/laravel/framework/src/Illuminate/Foundation/Application.php', 'type' => 'blob', 'size' => 45000, 'sha' => 'sha-vendor-2'],
                ['path' => 'node_modules/vite/index.js', 'type' => 'blob', 'size' => 8000, 'sha' => 'sha-nm'],
                ['path' => 'public/logo.png', 'type' => 'blob', 'size' => 15000, 'sha' => 'sha-png'],
                ['path' => 'routes/api.php', 'type' => 'blob', 'size' => strlen($routesApiContent), 'sha' => 'sha-routes-api'],
                ['path' => 'app/Models/Order.php', 'type' => 'blob', 'size' => strlen($orderModelContent), 'sha' => 'sha-model-order'],
                ['path' => 'database/migrations/2026_01_01_000001_create_orders_table.php', 'type' => 'blob', 'size' => strlen($migrationContent), 'sha' => 'sha-mig-orders'],
                ['path' => 'app/Http/Controllers/Api/OrderController.php', 'type' => 'blob', 'size' => strlen($controllerContent), 'sha' => 'sha-ctrl-order'],
                ['path' => 'app/Services/Billing/OrderProcessingService.php', 'type' => 'blob', 'size' => strlen($serviceContent), 'sha' => 'sha-svc-order'],
            ],
        ], 200),
        'https://api.github.com/repos/acme/laravel-commerce/contents/composer.json*' => Http::response([
            'name' => 'composer.json',
            'path' => 'composer.json',
            'type' => 'file',
            'size' => 120,
            'sha' => 'sha-composer',
            'encoding' => 'base64',
            'content' => base64_encode('{"name":"acme/laravel-commerce","require":{"php":"^8.3","laravel/framework":"^13.0","laravel/sanctum":"^4.0","stripe/stripe-php":"^16.0"}}'),
        ], 200),
        'https://api.github.com/repos/acme/laravel-commerce/contents/routes/api.php*' => Http::response([
            'name' => 'api.php',
            'path' => 'routes/api.php',
            'type' => 'file',
            'size' => strlen($routesApiContent),
            'sha' => 'sha-routes-api',
            'encoding' => 'base64',
            'content' => base64_encode($routesApiContent),
        ], 200),
        'https://api.github.com/repos/acme/laravel-commerce/contents/app/Models/Order.php*' => Http::response([
            'name' => 'Order.php',
            'path' => 'app/Models/Order.php',
            'type' => 'file',
            'size' => strlen($orderModelContent),
            'sha' => 'sha-model-order',
            'encoding' => 'base64',
            'content' => base64_encode($orderModelContent),
        ], 200),
        'https://api.github.com/repos/acme/laravel-commerce/contents/database/migrations/2026_01_01_000001_create_orders_table.php*' => Http::response([
            'name' => '2026_01_01_000001_create_orders_table.php',
            'path' => 'database/migrations/2026_01_01_000001_create_orders_table.php',
            'type' => 'file',
            'size' => strlen($migrationContent),
            'sha' => 'sha-mig-orders',
            'encoding' => 'base64',
            'content' => base64_encode($migrationContent),
        ], 200),
        'https://api.github.com/repos/acme/laravel-commerce/contents/app/Http/Controllers/Api/OrderController.php*' => Http::response([
            'name' => 'OrderController.php',
            'path' => 'app/Http/Controllers/Api/OrderController.php',
            'type' => 'file',
            'size' => strlen($controllerContent),
            'sha' => 'sha-ctrl-order',
            'encoding' => 'base64',
            'content' => base64_encode($controllerContent),
        ], 200),
        'https://api.github.com/repos/acme/laravel-commerce/contents/app/Services/Billing/OrderProcessingService.php*' => Http::response([
            'name' => 'OrderProcessingService.php',
            'path' => 'app/Services/Billing/OrderProcessingService.php',
            'type' => 'file',
            'size' => strlen($serviceContent),
            'sha' => 'sha-svc-order',
            'encoding' => 'base64',
            'content' => base64_encode($serviceContent),
        ], 200),
    ]);

    $user = User::factory()->create();

    $response = $this->actingAs($user, 'sanctum')
        ->postJson('/api/v1/repositories', [
            'url' => 'https://github.com/acme/laravel-commerce',
        ]);

    $response->assertCreated()
        ->assertJsonPath('success', true)
        ->assertJsonPath('data.detected_stack.project_type', 'Laravel Application');

    $extractedFiles = collect($response->json('data.source_inventory.extracted_files'));
    $extractedPaths = $extractedFiles->pluck('path')->all();

    // Verify nested subdirectory files were retrieved and decoded
    expect($extractedPaths)->toContain('routes/api.php')
        ->and($extractedPaths)->toContain('app/Models/Order.php')
        ->and($extractedPaths)->toContain('database/migrations/2026_01_01_000001_create_orders_table.php')
        ->and($extractedPaths)->toContain('app/Http/Controllers/Api/OrderController.php')
        ->and($extractedPaths)->toContain('app/Services/Billing/OrderProcessingService.php');

    // Verify vendor, node_modules, lock files, and binary images were excluded
    expect($extractedPaths)->not->toContain('vendor/autoload.php')
        ->and($extractedPaths)->not->toContain('composer.lock')
        ->and($extractedPaths)->not->toContain('node_modules/vite/index.js')
        ->and($extractedPaths)->not->toContain('public/logo.png');

    // Verify Base64 decoded content is exact
    $orderFile = $extractedFiles->firstWhere('path', 'app/Models/Order.php');
    expect($orderFile['content'])->toContain('class Order extends Model')
        ->and($orderFile['content'])->toContain('$this->belongsTo(User::class)');

    // Verify static code analysis extracted confirmed endpoints, models, controllers, and services with source file paths
    $confirmed = $response->json('data.ai_analysis.confirmed_findings');
    expect(collect($confirmed['api_endpoints'])->pluck('uri')->all())->toContain('/v1/orders')
        ->and(collect($confirmed['database_entities'])->pluck('name')->all())->toContain('Order', 'orders')
        ->and(collect($confirmed['controllers'])->pluck('name')->all())->toContain('OrderController')
        ->and(collect($confirmed['services_and_business_logic'])->pluck('name')->all())->toContain('OrderProcessingService');
});

test('it discovers and extracts nested React components, pages, hooks, and API clients', function () {
    Cache::flush();

    $hookContent = <<<'TS'
import { useState, useEffect } from "react"
export function useAuthSession() {
  const [user, setUser] = useState(null)
  return { user, setUser }
}
TS;

    $apiClientContent = <<<'TS'
import axios from "axios"
export const apiClient = axios.create({ baseURL: "/api" })
export async function fetchProjects() {
  return apiClient.get("/v1/projects")
}
TS;

    $pageContent = <<<'TSX'
import { useAuthSession } from "../hooks/useAuthSession"
export function ProjectsDashboardPage() {
  const { user } = useAuthSession()
  return <div>{user}</div>
}
TSX;

    Http::fake([
        'https://api.github.com/repos/acme/react-saas-ui' => Http::response([
            'id' => 5002,
            'name' => 'react-saas-ui',
            'full_name' => 'acme/react-saas-ui',
            'private' => false,
            'visibility' => 'public',
            'description' => 'React TypeScript Dashboard',
            'html_url' => 'https://github.com/acme/react-saas-ui',
            'default_branch' => 'main',
            'language' => 'TypeScript',
            'topics' => ['react', 'vite'],
            'size' => 620,
            'stargazers_count' => 45,
            'forks_count' => 4,
            'open_issues_count' => 0,
            'subscribers_count' => 5,
            'owner' => ['login' => 'acme', 'html_url' => 'https://github.com/acme', 'type' => 'Organization'],
        ], 200),
        'https://api.github.com/repos/acme/react-saas-ui/languages' => Http::response([
            'TypeScript' => 88000,
            'CSS' => 12000,
        ], 200),
        'https://api.github.com/repos/acme/react-saas-ui/contents?*' => Http::response([
            ['name' => 'src', 'path' => 'src', 'type' => 'dir', 'size' => 0],
            ['name' => 'package.json', 'path' => 'package.json', 'type' => 'file', 'size' => 500],
        ], 200),
        'https://api.github.com/repos/acme/react-saas-ui/git/trees/*' => Http::response([
            'sha' => 'tree-react-1',
            'truncated' => false,
            'tree' => [
                ['path' => 'src', 'type' => 'tree'],
                ['path' => 'package.json', 'type' => 'blob', 'size' => 500, 'sha' => 'sha-pkg'],
                ['path' => 'pnpm-lock.yaml', 'type' => 'blob', 'size' => 95000, 'sha' => 'sha-pnpm'],
                ['path' => 'dist/assets/index-abc.js', 'type' => 'blob', 'size' => 350000, 'sha' => 'sha-dist'],
                ['path' => 'src/hooks/useAuthSession.ts', 'type' => 'blob', 'size' => strlen($hookContent), 'sha' => 'sha-hook'],
                ['path' => 'src/lib/apiClient.ts', 'type' => 'blob', 'size' => strlen($apiClientContent), 'sha' => 'sha-api'],
                ['path' => 'src/pages/ProjectsDashboardPage.tsx', 'type' => 'blob', 'size' => strlen($pageContent), 'sha' => 'sha-page'],
            ],
        ], 200),
        'https://api.github.com/repos/acme/react-saas-ui/contents/package.json*' => Http::response([
            'name' => 'package.json',
            'path' => 'package.json',
            'type' => 'file',
            'size' => 100,
            'sha' => 'sha-pkg',
            'encoding' => 'base64',
            'content' => base64_encode('{"name":"react-saas-ui","dependencies":{"react":"^19.0.0","axios":"^1.8.0"}}'),
        ], 200),
        'https://api.github.com/repos/acme/react-saas-ui/contents/src/hooks/useAuthSession.ts*' => Http::response([
            'name' => 'useAuthSession.ts',
            'path' => 'src/hooks/useAuthSession.ts',
            'type' => 'file',
            'size' => strlen($hookContent),
            'sha' => 'sha-hook',
            'encoding' => 'base64',
            'content' => base64_encode($hookContent),
        ], 200),
        'https://api.github.com/repos/acme/react-saas-ui/contents/src/lib/apiClient.ts*' => Http::response([
            'name' => 'apiClient.ts',
            'path' => 'src/lib/apiClient.ts',
            'type' => 'file',
            'size' => strlen($apiClientContent),
            'sha' => 'sha-api',
            'encoding' => 'base64',
            'content' => base64_encode($apiClientContent),
        ], 200),
        'https://api.github.com/repos/acme/react-saas-ui/contents/src/pages/ProjectsDashboardPage.tsx*' => Http::response([
            'name' => 'ProjectsDashboardPage.tsx',
            'path' => 'src/pages/ProjectsDashboardPage.tsx',
            'type' => 'file',
            'size' => strlen($pageContent),
            'sha' => 'sha-page',
            'encoding' => 'base64',
            'content' => base64_encode($pageContent),
        ], 200),
    ]);

    $response = $this->postJson('/api/v1/repositories/inspect', [
        'url' => 'https://github.com/acme/react-saas-ui',
    ]);

    $response->assertOk()
        ->assertJsonPath('data.detected_stack.project_type', 'React Application');

    $extractedPaths = collect($response->json('data.source_inventory.extracted_files'))
        ->pluck('path')
        ->all();

    expect($extractedPaths)->toContain(
        'src/hooks/useAuthSession.ts',
        'src/lib/apiClient.ts',
        'src/pages/ProjectsDashboardPage.tsx'
    )->and($extractedPaths)->not->toContain(
        'pnpm-lock.yaml',
        'dist/assets/index-abc.js'
    );

    $feModules = collect($response->json('data.ai_analysis.confirmed_findings.frontend_modules'));
    expect($feModules->pluck('name')->all())->toContain(
        'useAuthSession',
        'apiClient',
        'ProjectsDashboardPage'
    );
});

test('it handles large file trees, multi-language nested directories, SHA caching on re-sync, and rate limit resilience', function () {
    Cache::flush();
    Storage::fake('local');

    // Configure strict extraction limits to verify budget protection on large trees
    config()->set('services.github.max_extracted_files', 8);
    config()->set('services.github.max_total_extracted_chars', 25000);

    $discovery = new RepositoryFileDiscoveryService;

    // Build a synthetic 600-node tree with deeply nested Python, Java, C#, and 500 node_modules/vendor files
    $largeTree = [
        ['path' => 'pyproject.toml', 'type' => 'blob', 'size' => 400, 'sha' => 'sha-pyproj'],
        ['path' => 'services/billing/app/routers/invoices.py', 'type' => 'blob', 'size' => 1200, 'sha' => 'sha-py-route'],
        ['path' => 'services/billing/app/models/invoice.py', 'type' => 'blob', 'size' => 1100, 'sha' => 'sha-py-model'],
        ['path' => 'services/catalog/src/main/java/com/acme/catalog/controller/ProductController.java', 'type' => 'blob', 'size' => 1800, 'sha' => 'sha-java-ctrl'],
        ['path' => 'services/identity/Controllers/AuthController.cs', 'type' => 'blob', 'size' => 1500, 'sha' => 'sha-cs-ctrl'],
        ['path' => 'tests/test_invoices.py', 'type' => 'blob', 'size' => 900, 'sha' => 'sha-py-test'],
    ];

    for ($i = 1; $i <= 500; $i++) {
        $largeTree[] = [
            'path' => "node_modules/pkg-{$i}/index.js",
            'type' => 'blob',
            'size' => 4000,
            'sha' => "sha-nm-{$i}",
        ];
    }

    for ($i = 1; $i <= 40; $i++) {
        $largeTree[] = [
            'path' => "services/billing/app/services/worker_{$i}.py",
            'type' => 'blob',
            'size' => 1200,
            'sha' => "sha-worker-{$i}",
        ];
    }

    $result = $discovery->discover($largeTree, 'Python', [['name' => 'Python', 'percentage' => 70]]);

    expect($result['stats']['excluded_files'])->toBe(500)
        ->and($result['stats']['eligible_files'])->toBe(46)
        ->and(count($result['selected_files']))->toBeLessThanOrEqual(8);

    $selectedPaths = collect($result['selected_files'])->pluck('path')->all();
    expect($selectedPaths)->toContain(
        'pyproject.toml',
        'services/billing/app/routers/invoices.py',
        'services/billing/app/models/invoice.py',
        'services/catalog/src/main/java/com/acme/catalog/controller/ProductController.java',
        'services/identity/Controllers/AuthController.cs'
    );

    // Verify SHA-based reuse without making HTTP calls when unchanged files are passed in
    $existingExtracted = [
        [
            'name' => 'invoices.py',
            'path' => 'services/billing/app/routers/invoices.py',
            'sha' => 'sha-py-route',
            'size' => 84,
            'truncated' => false,
            'content' => "@router.get('/v1/invoices')\ndef list_invoices():\n    return []",
        ],
    ];

    Http::fake([
        'https://api.github.com/*' => Http::response(['message' => 'API rate limit exceeded'], 429),
    ]);

    $extractor = new GitHubSourceExtractorService;
    $extraction = $extractor->extractFiles(
        'acme',
        'polyglot-platform',
        'main',
        $result['selected_files'],
        $existingExtracted
    );

    // Even when GitHub returns 429 for uncached files, the SHA-matched file is preserved and rate_limited is flagged gracefully
    expect($extraction['stats']['cached_hits'])->toBe(1)
        ->and($extraction['stats']['rate_limited'])->toBeTrue()
        ->and($extraction['extracted_files'][0]['path'])->toBe('services/billing/app/routers/invoices.py');

    // Verify static code analyzer extracts FastAPI route from the cached Python file
    $analyzer = new RepositoryCodeAnalyzerService;
    $analysis = $analyzer->analyzeStaticCode($extraction['extracted_files'], $result['detected_stack']);
    expect($analysis['confirmed_findings']['api_endpoints'][0]['uri'])->toBe('/v1/invoices')
        ->and($analysis['confirmed_findings']['api_endpoints'][0]['source_file'])->toBe('services/billing/app/routers/invoices.py');
});

