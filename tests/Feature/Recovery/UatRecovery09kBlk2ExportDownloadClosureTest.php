<?php

declare(strict_types=1);

namespace Tests\Feature\Recovery;

use App\Http\Controllers\Api\CloudStorageController;
use App\Models\Project;
use App\Models\Task;
use App\Models\Tenant;
use App\Models\User;
use App\Models\UserRole;
use App\Services\BulkOperationsService;
use App\Services\ImportExportService;
use App\Services\SecureAuditService;
use App\Support\BulkExportFiles;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Group;
use Src\RBAC\Models\Role;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Tests\TestCase;
use Tests\Traits\RecoveryTenantFixtures;

/**
 * UAT RECOVERY 09k — OWN-2026-024 BLK-2 closure: every HTTP-reachable export / download path, not only the one route 09j pins.
 *
 * Companies A and B are synthetic. The contract for each path:
 *  - `api/auth/bulk/download/{filename}`: only the caller's own company folder; the folder itself must be the real company folder
 *    (a symlinked company folder is refused); missing, revoked or never-held `auth.bulk.manage` is a 403.
 *  - `api/auth/bulk/export/*`: rows of the caller's company only, whatever `filters.tenant_id` says; the `download_url` it returns
 *    is the route above and serves exactly the file that was written; no absolute server path in the answer; when the spreadsheet
 *    library is absent the answer is an error, never a 200.
 *  - `api/tasks|projects/bulk/export` (ExportController): the company is the authenticated user's, never the `X-Tenant-ID` of a
 *    user without a company; two exports in the same second get distinct files; no route serves these files, so no URL is returned.
 *  - `api/integrations/storage/*` (CloudStorageController) and `api/performance/cdn/url/{path}`: dead today; pinned as never 200
 *    and never touching storage (they have no company binding and must not be revived as they are).
 *  - Legacy download paths (`api/v1/bulk/download/*`, the unrouted web bulk controllers) never answer 200.
 */
#[Group('uat-recovery-09')]
class UatRecovery09kBlk2ExportDownloadClosureTest extends TestCase
{
    use RefreshDatabase;
    use RecoveryTenantFixtures;

    private const EXPORT_URIS = [
        'users' => '/api/auth/bulk/export/users',
        'projects' => '/api/auth/bulk/export/projects',
        'tasks' => '/api/auth/bulk/export/tasks',
    ];

    private Tenant $a;

    private Tenant $b;

    /** @var list<string> */
    private array $created = [];

    protected function setUp(): void
    {
        parent::setUp();
        Artisan::call('production:rbac');
        $this->a = Tenant::factory()->create();
        $this->b = Tenant::factory()->create();
    }

    protected function tearDown(): void
    {
        foreach (array_reverse($this->created) as $path) {
            is_link($path) || is_file($path) ? @unlink($path) : File::deleteDirectory($path);
        }
        foreach ([$this->a->id ?? null, $this->b->id ?? null] as $tenantId) {
            if (is_string($tenantId)) {
                $dir = storage_path('app/exports/bulk/' . $tenantId);
                is_link($dir) ? @unlink($dir) : File::deleteDirectory($dir);
            }
        }
        Carbon::setTestNow();
        parent::tearDown();
    }

    // ---- api/auth/bulk/download/{filename} -------------------------------------------------------------------------------

    public function test_a_renamed_or_recased_foreign_name_is_still_missing(): void
    {
        $ownerA = $this->persona($this->a, ['super_admin']);
        $name = BulkExportFiles::newFilename('projects', 'csv');
        $this->plant(BulkExportFiles::directory((string) $this->b->id), $name, 'B-SECRET-ROW');
        // B's file renamed to look like an A export, still in B's folder.
        $this->plant(BulkExportFiles::directory((string) $this->b->id), 'users_export_a_lookalike.csv', 'B-SECRET-RENAMED');

        $missing = $this->callAs($ownerA, 'GET', '/api/auth/bulk/download/users_export_absent.csv');
        foreach ([$name, strtoupper($name), 'users_export_a_lookalike.csv', rawurlencode($name), $name . '%20'] as $candidate) {
            $res = $this->callAs($ownerA, 'GET', "/api/auth/bulk/download/{$candidate}");
            $this->assertSame(404, $res->getStatusCode(), $candidate);
            $this->assertSame($this->responseShape($missing), $this->responseShape($res), $candidate);
            $this->assertStringNotContainsString('B-SECRET', (string) $res->getContent());
        }
    }

    public function test_files_outside_the_export_folders_are_unreachable(): void
    {
        $ownerA = $this->persona($this->a, ['super_admin']);
        $this->plant(storage_path('app'), 'blk2-outside-' . Str::lower(Str::random(8)) . '.csv', 'OUTSIDE-SECRET');
        $outside = basename(end($this->created));
        $this->plant(storage_path('app/exports/bulk'), 'loose.csv', 'LOOSE-SECRET');

        foreach ([$outside, '..%2F..%2F' . $outside, '%2E%2E%2F..%2F' . $outside, '..%2Floose.csv', 'loose.csv', '%2Fetc%2Fpasswd', '..%5C..%5C' . $outside] as $candidate) {
            $res = $this->callAs($ownerA, 'GET', "/api/auth/bulk/download/{$candidate}");
            $this->assertContains($res->getStatusCode(), [400, 404], $candidate);
            $this->assertStringNotContainsString('SECRET', (string) $res->getContent(), $candidate);
        }
    }

    public function test_a_symlinked_file_or_company_folder_is_refused_over_http(): void
    {
        $ownerA = $this->persona($this->a, ['super_admin']);
        $theirs = $this->plant(BulkExportFiles::directory((string) $this->b->id), 'theirs.csv', 'B-SECRET-ROW');
        $own = BulkExportFiles::directory((string) $this->a->id);
        File::ensureDirectoryExists($own);
        symlink($theirs, $own . '/link.csv');
        $this->created[] = $own . '/link.csv';
        $res = $this->callAs($ownerA, 'GET', '/api/auth/bulk/download/link.csv');
        $this->assertSame(404, $res->getStatusCode());
        $this->assertStringNotContainsString('B-SECRET', (string) $res->getContent());

        // The whole company folder of A replaced by a link to B's folder: still nothing of B's.
        File::deleteDirectory($own);
        symlink(BulkExportFiles::directory((string) $this->b->id), $own);
        $this->assertTrue(is_link($own));
        $res = $this->callAs($ownerA, 'GET', '/api/auth/bulk/download/theirs.csv');
        $this->assertSame(404, $res->getStatusCode());
        $this->assertStringNotContainsString('B-SECRET', (string) $res->getContent());
        $this->assertNull(BulkExportFiles::resolve((string) $this->a->id, 'theirs.csv'));
    }

    public function test_a_user_without_a_company_cannot_borrow_one_through_the_header(): void
    {
        $this->plant(BulkExportFiles::directory((string) $this->b->id), 'theirs.csv', 'B-SECRET-ROW');
        $nobody = $this->persona($this->a, ['super_admin'], null, ['tenant_id' => null]);
        $this->assertNull($nobody->tenant_id);

        $this->app['auth']->forgetGuards();
        \Laravel\Sanctum\Sanctum::actingAs($nobody);
        $res = $this->withHeaders(['X-Tenant-ID' => (string) $this->b->id, 'Accept' => 'application/json'])->getJson('/api/auth/bulk/download/theirs.csv');
        $this->assertNotSame(200, $res->getStatusCode());
        $this->assertStringNotContainsString('B-SECRET', (string) $res->getContent());
    }

    public function test_missing_and_revoked_permission_are_refused(): void
    {
        $this->plant(BulkExportFiles::directory((string) $this->a->id), 'own.csv', 'A-OWN-ROW');

        // Never held: a plain member of A.
        $member = $this->persona($this->a, ['Project Member']);
        $this->assertFalse($member->hasPermission('auth.bulk.manage'));
        $this->assertSame(403, $this->callAs($member, 'GET', '/api/auth/bulk/download/own.csv')->getStatusCode());

        // Held, then the role is taken away.
        $owner = $this->persona($this->a, ['super_admin']);
        $this->assertSame(200, $this->callAs($owner, 'GET', '/api/auth/bulk/download/own.csv')->getStatusCode());
        UserRole::query()->where('user_id', (string) $owner->id)->delete();
        $this->assertSame(403, $this->callAs($owner->fresh(), 'GET', '/api/auth/bulk/download/own.csv')->getStatusCode());

        // Held, then the code is durably revoked from the role (the H2b revocation ledger).
        $owner2 = $this->persona($this->a, ['super_admin']);
        $this->assertSame(200, $this->callAs($owner2, 'GET', '/api/auth/bulk/download/own.csv')->getStatusCode());
        $role = Role::query()->where('name', 'super_admin')->firstOrFail();
        DB::table('role_permission_revocations')->insert([
            'id' => (string) Str::ulid(),
            'role_id' => (string) $role->id,
            'permission_id' => (string) DB::table('permissions')->where('code', 'auth.bulk.manage')->value('id'),
            'permission_code' => 'auth.bulk.manage',
            'tenant_id' => null,
            'revoked_by_actor' => 'test',
            'reason' => 'UAT 09k revoked-permission case',
            'revoked_at' => now(),
        ]);
        $res = $this->callAs($owner2->fresh(), 'GET', '/api/auth/bulk/download/own.csv');
        $this->assertSame(403, $res->getStatusCode());
        $this->assertStringNotContainsString('A-OWN-ROW', (string) $res->getContent());
    }

    public function test_a_user_without_a_company_cannot_enter_one_through_the_header_anywhere(): void
    {
        // TNT-HDR-1: the tenant middleware placed a user without a company in whatever company `X-Tenant-ID` named.
        $this->makeProject($this->b, 'B-SECRET-PROJECT');
        foreach ([['super_admin'], ['Project Manager']] as $roles) {
            $nobody = $this->persona($this->a, $roles, null, ['tenant_id' => null]);
            foreach (['/api/zena/projects', '/api/projects'] as $uri) {
                $this->app['auth']->forgetGuards();
                \Laravel\Sanctum\Sanctum::actingAs($nobody);
                $res = $this->withHeaders(['X-Tenant-ID' => (string) $this->b->id, 'Accept' => 'application/json'])->getJson($uri);
                $this->assertSame(403, $res->getStatusCode(), implode('+', $roles) . ' ' . $uri);
                $this->assertStringNotContainsString('B-SECRET', (string) $res->getContent());
            }
        }
        // The header still confirms one's own company, and a user of a company still works without it.
        $ownerB = $this->persona($this->b, ['super_admin']);
        $this->assertSame(200, $this->callAs($ownerB, 'GET', '/api/zena/projects')->getStatusCode());
        $this->app['auth']->forgetGuards();
        \Laravel\Sanctum\Sanctum::actingAs($ownerB);
        $this->assertSame(200, $this->withHeaders(['Accept' => 'application/json'])->getJson('/api/zena/projects')->getStatusCode());
    }

    // ---- api/auth/bulk/export/* (BulkOperationsController + ImportExportService) ----------------------------------------------

    public function test_the_bulk_export_download_url_serves_exactly_the_written_file_and_hides_server_paths(): void
    {
        $ownerA = $this->persona($this->a, ['super_admin']);
        $this->persona($this->b, ['super_admin'], null, ['email' => 'b-secret-user@example.test']);
        $service = $this->exporterWithoutSpreadsheetLibrary();
        $this->app->instance(ImportExportService::class, $service);

        $res = $this->callAs($ownerA, 'GET', '/api/auth/bulk/export/users?format=csv');
        $this->assertSame(200, $res->getStatusCode(), (string) $res->getContent());
        $this->assertStringNotContainsString(storage_path(), (string) $res->getContent());
        $this->assertStringNotContainsString(str_replace('/', '\\/', storage_path()), (string) $res->getContent());

        $url = (string) $res->json('data.download_url');
        $path = (string) parse_url($url, PHP_URL_PATH);
        $this->assertSame("/api/auth/bulk/download/{$service->writtenName}", $path);

        $download = $this->callAs($ownerA, 'GET', $path);
        $this->assertSame(200, $download->getStatusCode(), (string) $download->getContent());
        $this->assertInstanceOf(BinaryFileResponse::class, $download->baseResponse);
        $served = (string) file_get_contents($download->baseResponse->getFile()->getPathname());
        $this->assertSame($service->written, $served);
        $this->assertStringNotContainsString('b-secret-user', $served);

        // The same URL is a 404 for B's Owner.
        $ownerB = $this->persona($this->b, ['super_admin']);
        $this->assertSame(404, $this->callAs($ownerB, 'GET', $path)->getStatusCode());
    }

    public function test_bulk_exports_contain_only_the_callers_company_whatever_the_filters_say(): void
    {
        $ownerA = $this->persona($this->a, ['super_admin']);
        $userB = $this->persona($this->b, ['Project Member']);
        $projectA = $this->makeProject($this->a, 'A project');
        $projectB = $this->makeProject($this->b, 'B project');
        $taskA = Task::factory()->create(['tenant_id' => $this->a->id, 'project_id' => $projectA->id]);
        $taskB = Task::factory()->create(['tenant_id' => $this->b->id, 'project_id' => $projectB->id]);
        // A row stamped with A but hanging off B's project (stale or planted): not A's to export.
        $stale = Task::factory()->create(['tenant_id' => $this->a->id, 'project_id' => $projectA->id]);
        DB::table('tasks')->where('id', $stale->id)->update(['project_id' => $projectB->id]);
        $service = $this->exporterWithoutSpreadsheetLibrary();
        $this->app->instance(ImportExportService::class, $service);

        $cases = [
            'users' => [(string) $ownerA->id, (string) $userB->id],
            'projects' => [(string) $projectA->id, (string) $projectB->id],
            'tasks' => [(string) $taskA->id, (string) $taskB->id],
            'stale tasks' => [(string) $taskA->id, (string) $stale->id],
        ];
        foreach ($cases as $label => [$own, $foreign]) {
            $type = explode(' ', $label)[1] ?? $label;
            foreach (['', '&filters[tenant_id]=' . $this->b->id, '&filters[project_id]=' . $projectB->id] as $query) {
                $res = $this->callAs($ownerA, 'GET', self::EXPORT_URIS[$type] . "?format=csv{$query}");
                $this->assertSame(200, $res->getStatusCode(), $type . $query . ' ' . $res->getContent());
                $this->assertNotContains($foreign, $service->ids, $type . $query);
                if ($query === '') {
                    $this->assertContains($own, $service->ids, $type);
                }
            }
        }
    }

    public function test_bulk_export_without_the_spreadsheet_library_is_an_error_not_a_file(): void
    {
        $this->assertFalse(class_exists(\PhpOffice\PhpSpreadsheet\Spreadsheet::class), 'this case pins the library-less install');
        $ownerA = $this->persona($this->a, ['super_admin']);
        foreach (['users', 'projects', 'tasks'] as $type) {
            $res = $this->callAs($ownerA, 'GET', self::EXPORT_URIS[$type] . '?format=xlsx');
            // A handled refusal (400), not the 500 of a missing class after every row was read.
            $this->assertSame(400, $res->getStatusCode(), $type . ' ' . $res->getContent());
            $this->assertStringContainsString('not available', (string) $res->json('message'), $type);
            $this->assertNull($res->json('data.download_url'), $type);
        }
        // The registered template route is `template/{type}`; its validation reads `type` from the input, so it is sent there too.
        $res = $this->callAs($ownerA, 'GET', '/api/auth/bulk/template/users?type=users');
        $this->assertSame(400, $res->getStatusCode(), (string) $res->getContent());
        $this->assertStringContainsString('not available', (string) $res->json('message'));
        $this->assertDirectoryDoesNotExist(BulkExportFiles::directory((string) $this->a->id));
    }

    // ---- api/tasks|projects/bulk/export (ExportController) ------------------------------------------------------------------

    public function test_two_exports_in_the_same_second_do_not_overwrite_each_other(): void
    {
        Carbon::setTestNow('2026-12-02 10:00:00');
        $userA = $this->persona($this->a, ['super_admin']);
        $userB = $this->persona($this->b, ['super_admin']);
        $this->makeProject($this->a, 'A-ONLY-PROJECT');
        $this->makeProject($this->b, 'B-ONLY-PROJECT');

        $first = $this->callAs($userA, 'POST', '/api/projects/bulk/export', ['format' => 'csv']);
        $second = $this->callAs($userB, 'POST', '/api/projects/bulk/export', ['format' => 'csv']);
        $first->assertOk();
        $second->assertOk();
        $nameA = (string) $first->json('data.filename');
        $nameB = (string) $second->json('data.filename');
        $this->assertNotSame($nameA, $nameB);
        $this->created[] = storage_path('app/exports/' . $nameA);
        $this->created[] = storage_path('app/exports/' . $nameB);
        $this->assertStringContainsString('A-ONLY-PROJECT', Storage::get('exports/' . $nameA));
        $this->assertStringNotContainsString('B-ONLY-PROJECT', Storage::get('exports/' . $nameA));
        $this->assertStringContainsString('B-ONLY-PROJECT', Storage::get('exports/' . $nameB));
        // No route serves these files: no URL is handed out, and the bulk download route does not serve them either.
        $this->assertNull($first->json('data.download_url'));
        $this->assertSame(404, $this->callAs($userA, 'GET', "/api/auth/bulk/download/{$nameA}")->getStatusCode());
    }

    public function test_the_export_company_is_the_authenticated_users_never_a_header(): void
    {
        $this->makeProject($this->b, 'B-SECRET-PROJECT');
        $nobody = $this->persona($this->a, ['super_admin'], null, ['tenant_id' => null]);

        foreach (['/api/projects/bulk/export', '/api/tasks/bulk/export'] as $uri) {
            foreach (['csv', 'json'] as $format) {
                $this->app['auth']->forgetGuards();
                \Laravel\Sanctum\Sanctum::actingAs($nobody);
                $res = $this->withHeaders(['X-Tenant-ID' => (string) $this->b->id, 'Accept' => 'application/json'])
                    ->postJson($uri, ['format' => $format]);
                $this->assertNotSame(200, $res->getStatusCode(), $uri . ' ' . $format . ' ' . $res->getContent());
                $this->assertStringNotContainsString('B-SECRET', (string) $res->getContent());
                $written = (string) $res->json('data.filename');
                $this->assertSame('', $written, 'nothing may be written for a borrowed company');
            }
        }
    }

    public function test_export_errors_do_not_reveal_internals(): void
    {
        $userA = $this->persona($this->a, ['super_admin']);
        Storage::shouldReceive('put')->andReturn(false);
        Storage::shouldReceive('exists')->andReturn(false);
        $res = $this->callAs($userA, 'POST', '/api/projects/bulk/export', ['format' => 'csv']);
        $this->assertSame(500, $res->getStatusCode());
        $body = (string) $res->getContent();
        $this->assertStringNotContainsString(storage_path(), $body);
        $this->assertStringNotContainsString((string) $this->b->id, $body);
    }

    public function test_each_layer_holds_on_its_own_without_the_middleware_context(): void
    {
        // The tenant middleware and the models' global company scope also filter; these checks call the layers directly, with no
        // company context bound, so each one is proven on its own (mutation testing showed the outer layers masked them).
        $ownerA = $this->persona($this->a, ['super_admin']);
        $userB = $this->persona($this->b, ['Project Member']);
        $projectA = $this->makeProject($this->a, 'A project');
        $projectB = $this->makeProject($this->b, 'B project');
        $taskA = Task::factory()->create(['tenant_id' => $this->a->id, 'project_id' => $projectA->id]);
        $taskB = Task::factory()->create(['tenant_id' => $this->b->id, 'project_id' => $projectA->id]);
        $this->app->forgetInstance('tenant');
        $this->app->forgetInstance('current_tenant_id');
        $this->assertFalse($this->app->bound('current_tenant_id'));

        $service = $this->exporterWithoutSpreadsheetLibrary();
        $this->actingAs($ownerA);
        $service->exportUsers([]);
        $this->assertContains((string) $ownerA->id, $service->ids);
        $this->assertNotContains((string) $userB->id, $service->ids);
        $service->exportProjects([]);
        $this->assertSame([(string) $projectA->id], $service->ids);
        $service->exportTasks([]);
        $this->assertSame([(string) $taskA->id], $service->ids, 'a task of B under A\'s project is not A\'s');
        $this->assertNotContains((string) $taskB->id, $service->ids);

        // No signed-in user of a company: nothing is read.
        $nobody = $this->persona($this->a, ['super_admin'], null, ['tenant_id' => null]);
        $this->actingAs($nobody);
        foreach (['exportUsers', 'exportProjects', 'exportTasks'] as $method) {
            $service->ids = ['untouched'];

            try {
                $service->{$method}([]);
                $this->fail($method . ' ran without a company');
            } catch (\RuntimeException $e) {
                $this->assertSame(['untouched'], $service->ids, $method);
            }
        }

        // The export controller cross-checks the context against the user: a context naming B for a user of A is refused.
        $request = \Illuminate\Http\Request::create('/api/projects/bulk/export', 'POST', ['format' => 'json']);
        $request->setUserResolver(fn () => $ownerA);
        $request->attributes->set('tenant_id', (string) $this->b->id);
        $response = app(\App\Http\Controllers\Api\ExportController::class)->exportProjects($request);
        $this->assertSame(403, $response->getStatusCode());
        $this->assertStringNotContainsString('B project', (string) $response->getContent());
    }

    public function test_a_folder_inside_the_company_folder_is_not_a_file(): void
    {
        $ownerA = $this->persona($this->a, ['super_admin']);
        $this->plant(BulkExportFiles::directory((string) $this->a->id) . '/sub.csv', 'inner.csv', 'A-INNER');
        $missing = $this->callAs($ownerA, 'GET', '/api/auth/bulk/download/absent.csv');
        $res = $this->callAs($ownerA, 'GET', '/api/auth/bulk/download/sub.csv');
        $this->assertSame($this->responseShape($missing), $this->responseShape($res));
        $this->assertNull(BulkExportFiles::resolve((string) $this->a->id, 'sub.csv'));
    }

    // ---- api/integrations/storage/* (CloudStorageController) -----------------------------------------------------------------

    public function test_cloud_storage_routes_stay_dead_and_touch_nothing(): void
    {
        // CST-1: these handlers take any object path, with no company prefix, behind only the parameterless gate. They are unusable
        // today (the controller type-hints a `Request` class it never imports, so every action answers 500 before running). They must
        // not be revived as they are: this pins that nothing is signed, written or deleted. Repair or retire is an Owner option.
        Storage::fake('s3');
        $userA = $this->persona($this->a, ['super_admin']);
        $foreign = 'tenants/' . $this->b->id . '/uploads/b-secret.pdf';
        $legacy = 'uploads/1700000000_b-secret.pdf';
        Storage::disk('s3')->put($foreign, 'B-SECRET');
        Storage::disk('s3')->put($legacy, 'B-SECRET-LEGACY');

        $calls = [
            ['POST', '/api/integrations/storage/upload/s3', ['file' => UploadedFile::fake()->createWithContent('x.pdf', 'A-OWN'), 'folder' => 'tenants/' . $this->b->id]],
            ['POST', '/api/integrations/storage/upload/multiple', ['files' => [UploadedFile::fake()->createWithContent('y.pdf', 'A-OWN')], 'providers' => ['s3']]],
            ['GET', '/api/integrations/storage/s3/url/' . $this->encodePath($foreign), []],
            ['GET', '/api/integrations/storage/s3/url/' . $this->encodePath($legacy), []],
            ['DELETE', "/api/integrations/storage/s3/{$this->encodePath($foreign)}", []],
            ['DELETE', "/api/integrations/storage/s3/{$this->encodePath($legacy)}", []],
        ];
        foreach ($calls as [$method, $uri, $body]) {
            $res = $this->callAs($userA, $method, $uri, $body);
            $this->assertNotSame(200, $res->getStatusCode(), $method . ' ' . $uri);
            $this->assertStringNotContainsString('B-SECRET', (string) $res->getContent());
            $this->assertStringNotContainsString('signed', strtolower((string) $res->getContent()));
        }
        Storage::disk('s3')->assertExists($foreign);
        Storage::disk('s3')->assertExists($legacy);
        $this->assertCount(2, Storage::disk('s3')->allFiles());
    }

    // ---- legacy download paths ---------------------------------------------------------------------------------------------

    public function test_legacy_download_paths_never_answer_200(): void
    {
        $ownerA = $this->persona($this->a, ['super_admin']);
        $this->plant(BulkExportFiles::directory((string) $this->a->id), 'own.csv', 'A-OWN-ROW');
        $this->plant(storage_path('app/exports'), 'shared-legacy.csv', 'B-SECRET-SHARED');
        $legacy = [
            '/api/v1/bulk/download/own.csv', // SSOT_ALLOW_ORPHAN(reason=NEGATIVE_PROBE_LEGACY_SURFACE)
            '/api/v1/bulk/download/shared-legacy.csv', // SSOT_ALLOW_ORPHAN(reason=NEGATIVE_PROBE_LEGACY_SURFACE)
            '/api/reports/download/shared-legacy.csv', // SSOT_ALLOW_ORPHAN(reason=NEGATIVE_PROBE_LEGACY_SURFACE)
            '/api/performance/cdn/url/exports%252Fshared-legacy.csv',
        ];
        foreach ($legacy as $uri) {
            $res = $this->callAs($ownerA, 'GET', $uri);
            $this->assertNotSame(200, $res->getStatusCode(), $uri);
            $this->assertStringNotContainsString('SECRET', (string) $res->getContent(), $uri);
        }
        // The web bulk controllers read the shared folder by name; they must stay unrouted.
        $this->assertSame([], $this->routedActions(\App\Http\Controllers\Web\TaskBulkController::class));
        $this->assertSame([], $this->routedActions(\App\Http\Controllers\Web\ProjectBulkController::class));
        $this->assertSame([], $this->routedActions(\App\Http\Controllers\Api\ReportingController::class));
        // Globs documents/{tasks,projects}/*/<name> across every company: must stay unrouted.
        $this->assertSame([], $this->routedActions(\App\Http\Controllers\Web\DocumentManagementController::class));
        // Every route that takes a free-form file name or path is one of the reviewed handlers.
        $free = [];
        foreach (app('router')->getRoutes() as $route) {
            // Any parameter whose name suggests a file, a path, a name or a storage key.
            if (preg_match('/\{[A-Za-z_]*(file|path|name|key)[A-Za-z_]*\??\}/i', $route->uri()) === 1) {
                $free[] = $route->getActionName();
            }
        }
        sort($free);
        $this->assertSame([
            'App\Http\Controllers\Api\BulkOperationsController@downloadFile',
            CloudStorageController::class . '@deleteFromGCS',
            CloudStorageController::class . '@deleteFromS3',
            CloudStorageController::class . '@getGCSUrl',
            CloudStorageController::class . '@getS3Url',
            // Both name methods the controller does not have (the routes answer 500); neither reads a file.
            'App\\Http\\Controllers\\Api\\PerformanceController@deleteCacheKey',
            'App\\Http\\Controllers\\Api\\PerformanceController@generateCDNUrl',
        ], array_values(array_unique($free)));
        $this->assertFalse(method_exists(\App\Http\Controllers\Api\PerformanceController::class, 'generateCDNUrl'));
        $this->assertFalse(method_exists(\App\Http\Controllers\Api\PerformanceController::class, 'deleteCacheKey'));
    }

    // ---- helpers ------------------------------------------------------------------------------------------------------------

    private function encodePath(string $path): string
    {
        return rawurlencode(rawurlencode($path));
    }

    private function plant(string $directory, string $name, string $content): string
    {
        File::ensureDirectoryExists($directory);
        $path = $directory . '/' . $name;
        file_put_contents($path, $content);
        $this->created[] = $path;

        return $path;
    }

    /** The real exporter (queries, scoping, audit, file naming), with only the spreadsheet writer replaced by a plain id list. */
    private function exporterWithoutSpreadsheetLibrary(): ImportExportService
    {
        return new class (app(SecureAuditService::class), app(BulkOperationsService::class)) extends ImportExportService {
            /** @var list<string> */
            public array $ids = [];

            public string $written = '';

            public string $writtenName = '';

            protected function spreadsheetAvailable(): bool
            {
                return true;
            }

            protected function exportToExcel(Collection $data, string $filename, array $columns): string
            {
                $this->ids = $data->map(fn ($row) => (string) $row->getKey())->values()->all();
                $user = Auth::user();
                $directory = BulkExportFiles::directory($user instanceof User ? (string) $user->tenant_id : '');
                File::ensureDirectoryExists($directory);
                $this->written = implode("\n", $this->ids) . "\n";
                $this->writtenName = rawurlencode($filename);
                file_put_contents($directory . '/' . $filename, $this->written);

                return $directory . '/' . $filename;
            }
        };
    }
}
