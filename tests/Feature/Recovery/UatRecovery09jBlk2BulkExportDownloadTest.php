<?php

declare(strict_types=1);

namespace Tests\Feature\Recovery;

use App\Models\Tenant;
use App\Support\BulkExportFiles;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\File;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Tests\TestCase;
use Tests\Traits\RecoveryTenantFixtures;
use Tests\Traits\TenantUserFactoryTrait;

/**
 * UAT RECOVERY 09j — OWN-2026-024 BLK-2: `GET api/auth/bulk/download/{filename}` served any file of the shared export folder, and
 * other export writers name their files by timestamp only: company A's Owner downloaded company B's project export.
 *
 * Contract: the route serves only files of the caller's own company, from that company's folder `exports/bulk/{company}/`
 * (the only folder the bulk exporter writes to); a file name is a plain name, never a path; anything else is a 404 that looks
 * the same for a missing file, a file of another company and a file in the shared folder.
 */
#[Group('uat-recovery-09')]
class UatRecovery09jBlk2BulkExportDownloadTest extends TestCase
{
    use RefreshDatabase;
    use RecoveryTenantFixtures;
    use TenantUserFactoryTrait;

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
        foreach ($this->created as $path) {
            File::delete($path);
        }
        foreach ([$this->a->id ?? null, $this->b->id ?? null] as $tenantId) {
            if (is_string($tenantId)) {
                File::deleteDirectory(storage_path('app/exports/bulk/' . $tenantId));
            }
        }
        parent::tearDown();
    }

    public function test_a_company_downloads_its_own_export_only(): void
    {
        $ownerA = $this->persona($this->a, ['super_admin']);
        $own = $this->plant(BulkExportFiles::directory((string) $this->a->id), 'users_export_own.csv', 'A-OWN-ROW');
        $theirs = $this->plant(BulkExportFiles::directory((string) $this->b->id), 'users_export_theirs.csv', 'B-SECRET-ROW');

        $ok = $this->callAs($ownerA, 'GET', '/api/auth/bulk/download/users_export_own.csv');
        $this->assertSame(200, $ok->getStatusCode(), (string) $ok->getContent());
        $this->assertInstanceOf(BinaryFileResponse::class, $ok->baseResponse);
        $this->assertSame('A-OWN-ROW', (string) file_get_contents($ok->baseResponse->getFile()->getPathname()));

        $foreign = $this->callAs($ownerA, 'GET', '/api/auth/bulk/download/users_export_theirs.csv');
        $absent = $this->callAs($ownerA, 'GET', '/api/auth/bulk/download/users_export_nothing.csv');
        $this->assertSame(404, $foreign->getStatusCode());
        $this->assertSame($this->responseShape($absent), $this->responseShape($foreign));
        $this->assertStringNotContainsString('B-SECRET', (string) $foreign->getContent());
        $this->assertFileExists($theirs);
        $this->assertFileExists($own);
    }

    public function test_the_shared_export_folder_is_not_served(): void
    {
        $ownerA = $this->persona($this->a, ['super_admin']);
        // What the task and project exporters write: a timestamp name straight into the shared folder.
        $this->plant(storage_path('app/exports'), 'projects_export_2026-12-01_09-15-02.csv', 'B-SECRET-PROJECT');

        foreach (['projects_export_2026-12-01_09-15-02.csv', 'projects_export_2026-12-01_09-15-02.csv.part'] as $name) {
            $res = $this->callAs($ownerA, 'GET', "/api/auth/bulk/download/{$name}");
            $this->assertSame(404, $res->getStatusCode(), $name);
            $this->assertStringNotContainsString('B-SECRET', (string) $res->getContent());
        }
    }

    public function test_a_hidden_file_of_the_own_folder_is_not_served_and_a_foreign_header_changes_nothing(): void
    {
        $ownerA = $this->persona($this->a, ['super_admin']);
        $this->plant(BulkExportFiles::directory((string) $this->a->id), '.hidden', 'A-HIDDEN');
        $this->plant(BulkExportFiles::directory((string) $this->b->id), 'theirs.csv', 'B-SECRET-ROW');
        $this->assertSame(404, $this->callAs($ownerA, 'GET', '/api/auth/bulk/download/.hidden')->getStatusCode());

        $this->app['auth']->forgetGuards();
        \Laravel\Sanctum\Sanctum::actingAs($ownerA);
        $res = $this->withHeaders(['X-Tenant-ID' => (string) $this->b->id, 'Accept' => 'application/json'])->getJson('/api/auth/bulk/download/theirs.csv');
        $this->assertNotSame(200, $res->getStatusCode());
        $this->assertStringNotContainsString('B-SECRET', (string) $res->getContent());
    }

    public function test_a_file_name_is_never_a_path(): void
    {
        $ownerA = $this->persona($this->a, ['super_admin']);
        $this->plant(storage_path('app/exports'), 'shared.csv', 'B-SECRET-SHARED');
        $this->plant(BulkExportFiles::directory((string) $this->b->id), 'theirs.csv', 'B-SECRET-ROW');
        foreach (['..%2Fshared.csv', '..%2F..%2F..%2F.env', '%2e%2e%2fshared.csv', "bulk%2F{$this->b->id}%2Ftheirs.csv", '.hidden', '..', 'a%00b.csv'] as $name) {
            $res = $this->callAs($ownerA, 'GET', "/api/auth/bulk/download/{$name}");
            $this->assertContains($res->getStatusCode(), [404, 400], $name . ': ' . $res->getContent());
            $this->assertStringNotContainsString('B-SECRET', (string) $res->getContent(), $name);
        }
        $this->assertNull(BulkExportFiles::resolve((string) $this->a->id, '../shared.csv'));
        $this->assertNull(BulkExportFiles::resolve('../exports', 'shared.csv'));
        $this->assertNull(BulkExportFiles::resolve('', 'shared.csv'));
    }

    public function test_a_file_of_another_company_is_unreachable_even_through_a_symlink(): void
    {
        $directory = BulkExportFiles::directory((string) $this->a->id);
        File::ensureDirectoryExists($directory);
        $target = $this->plant(BulkExportFiles::directory((string) $this->b->id), 'theirs.csv', 'B-SECRET-ROW');
        $link = $directory . '/link.csv';
        symlink($target, $link);
        $this->created[] = $link;
        $this->assertNull(BulkExportFiles::resolve((string) $this->a->id, 'link.csv'));
    }

    public function test_new_export_names_cannot_be_guessed_and_stay_in_the_company_folder(): void
    {
        $names = [BulkExportFiles::newFilename('projects', 'csv'), BulkExportFiles::newFilename('projects', 'csv')];
        $this->assertNotSame($names[0], $names[1]);
        foreach ($names as $name) {
            $this->assertMatchesRegularExpression('/^projects_export_\d{4}-\d{2}-\d{2}_\d{2}-\d{2}-\d{2}_[0-9a-f]{16}\.csv$/', $name);
        }
        $this->assertSame(storage_path('app/exports/bulk/' . $this->a->id), BulkExportFiles::directory((string) $this->a->id));
        $this->expectException(\InvalidArgumentException::class);
        BulkExportFiles::directory('../x');
    }

    private function plant(string $directory, string $name, string $content): string
    {
        File::ensureDirectoryExists($directory);
        $path = $directory . '/' . $name;
        file_put_contents($path, $content);
        $this->created[] = $path;

        return $path;
    }
}
