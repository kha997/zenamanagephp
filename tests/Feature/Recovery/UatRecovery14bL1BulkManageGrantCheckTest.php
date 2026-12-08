<?php

declare(strict_types=1);

namespace Tests\Feature\Recovery;

use App\Models\Tenant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Group;
use Src\RBAC\Models\Role;
use Tests\TestCase;
use Tests\Traits\RecoveryTenantFixtures;

/**
 * OWN-2026-024 L-1 follow-up (owner: "làm tiếp các việc còn mở"): no role or user may hold auth.bulk.manage without an active
 * project.create, or L-1 would silently take bulk project creation away from them. Checked locally, read-only, with the exact
 * SELECTs of docs/audits/UAT-RECOVERY-01/evidence/l1-bulk-manage-without-project-create-readonly.sql (the pre-release check),
 * after every repository path that grants auth.bulk.manage: production:rbac and DatabaseSeeder. (A probe of each seeder in
 * database/seeders showed no other one grants it.) The check itself is proven to detect a violating role, user and revocation.
 */
#[Group('uat-recovery-14')]
class UatRecovery14bL1BulkManageGrantCheckTest extends TestCase
{
    use RefreshDatabase;
    use RecoveryTenantFixtures;

    private const SQL = __DIR__ . '/../../../docs/audits/UAT-RECOVERY-01/evidence/l1-bulk-manage-without-project-create-readonly.sql';

    private function check(string $name): string
    {
        $this->assertSame(1, preg_match('/-- BEGIN CHECK ' . $name . '\n(.*)-- END CHECK ' . $name . '/s', (string) file_get_contents(self::SQL), $m));

        return $m[1];
    }

    /** @return list<string> */
    private function violatingRoles(): array
    {
        return array_map(static fn (object $r): string => (string) $r->role_name, DB::select($this->check('roles')));
    }

    private function violatingUsers(): int
    {
        return (int) DB::selectOne($this->check('users'))->users_with_bulk_but_no_project_create;
    }

    private function bulkHolders(): int
    {
        return DB::table('role_permissions')->join('permissions', 'permissions.id', '=', 'role_permissions.permission_id')
            ->where('permissions.name', 'auth.bulk.manage')->count();
    }

    public function test_production_rbac_grants_no_bulk_role_without_project_create(): void
    {
        Artisan::call('production:rbac');
        $tenant = Tenant::factory()->create();
        $this->persona($tenant, ['super_admin']);

        $this->assertSame(1, $this->bulkHolders(), 'precondition: production:rbac grants auth.bulk.manage');
        $this->assertSame([], $this->violatingRoles());
        $this->assertSame(0, $this->violatingUsers());
    }

    public function test_database_seeder_grants_no_bulk_role_without_project_create(): void
    {
        $this->seed(\Database\Seeders\DatabaseSeeder::class);

        $this->assertGreaterThan(0, $this->bulkHolders(), 'precondition: DatabaseSeeder grants auth.bulk.manage');
        $this->assertSame([], $this->violatingRoles());
        $this->assertSame(0, $this->violatingUsers());
    }

    public function test_the_check_detects_a_bulk_only_role_and_its_holder(): void
    {
        Artisan::call('production:rbac');
        $tenant = Tenant::factory()->create();
        $role = Role::query()->create(['name' => 'f9-bulk-only', 'scope' => 'system', 'is_active' => true]);
        $role->permissions()->syncWithoutDetaching([(string) DB::table('permissions')->where('name', 'auth.bulk.manage')->value('id')]);
        $this->persona($tenant, ['f9-bulk-only']);
        $this->persona($tenant, ['f9-bulk-only', 'Project Manager']); // project.create through another role: not a violation

        $this->assertSame(['f9-bulk-only'], $this->violatingRoles());
        $this->assertSame(1, $this->violatingUsers());
    }

    public function test_the_check_honours_a_revoked_project_create(): void
    {
        Artisan::call('production:rbac');
        $tenant = Tenant::factory()->create();
        $this->persona($tenant, ['super_admin']);
        DB::table('role_permission_revocations')->insert([
            'id' => (string) Str::ulid(),
            'role_id' => (string) Role::query()->where('name', 'super_admin')->value('id'),
            'permission_id' => (string) DB::table('permissions')->where('name', 'project.create')->value('id'),
            'permission_code' => 'project.create', 'tenant_id' => null, 'revoked_by_actor' => 'test',
            'reason' => 'UAT 14b revoked-permission case', 'revoked_at' => now(),
        ]);
        Cache::flush();

        $this->assertSame(['super_admin'], $this->violatingRoles());
        $this->assertSame(1, $this->violatingUsers());
    }
}
