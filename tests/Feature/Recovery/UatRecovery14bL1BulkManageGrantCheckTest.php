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
 * after the repository paths that grant auth.bulk.manage on their own: production:rbac and DatabaseSeeder. (Run alone, no other
 * seeder in database/seeders grants it; RolePermissionSeeder does once production:rbac has created the code — review F-5 — and
 * the check stays empty then too.) The check is proven to detect a violating role, user and active revocation, and to ignore a
 * superseded revocation.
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

    private function revokeGrant(string $role, string $code, bool $superseded): void
    {
        DB::table('role_permission_revocations')->insert([
            'id' => (string) Str::ulid(),
            'role_id' => (string) Role::query()->where('name', $role)->value('id'),
            'permission_id' => (string) DB::table('permissions')->where('name', $code)->value('id'),
            'permission_code' => $code, 'tenant_id' => null, 'revoked_by_actor' => 'test',
            'reason' => 'UAT 14b revocation case', 'revoked_at' => now()->subDay(),
            'superseded_at' => $superseded ? now() : null, 'superseded_by_actor' => $superseded ? 'test' : null,
        ]);
        Cache::flush();
    }

    /** Review F-4: a superseded revocation is history, not a revocation — on either side of the check. */
    public function test_the_check_ignores_superseded_revocations(): void
    {
        Artisan::call('production:rbac');
        $tenant = Tenant::factory()->create();
        $this->persona($tenant, ['super_admin']);
        $role = Role::query()->create(['name' => 'f9-bulk-only', 'scope' => 'system', 'is_active' => true]);
        $role->permissions()->syncWithoutDetaching([(string) DB::table('permissions')->where('name', 'auth.bulk.manage')->value('id')]);
        $this->persona($tenant, ['f9-bulk-only']);

        // project.create of super_admin revoked, then restored: super_admin still holds it.
        $this->revokeGrant('super_admin', 'project.create', true);
        // auth.bulk.manage of the bulk-only role revoked, then restored: it still holds it, so it is still a violation.
        $this->revokeGrant('f9-bulk-only', 'auth.bulk.manage', true);

        $this->assertSame(['f9-bulk-only'], $this->violatingRoles());
        $this->assertSame(1, $this->violatingUsers());
    }

    /** Review F-4: an active revocation of auth.bulk.manage removes the role (and its holders) from the check. */
    public function test_the_check_honours_a_revoked_bulk_grant(): void
    {
        Artisan::call('production:rbac');
        $tenant = Tenant::factory()->create();
        $role = Role::query()->create(['name' => 'f9-bulk-only', 'scope' => 'system', 'is_active' => true]);
        $role->permissions()->syncWithoutDetaching([(string) DB::table('permissions')->where('name', 'auth.bulk.manage')->value('id')]);
        $this->persona($tenant, ['f9-bulk-only']);

        $this->revokeGrant('f9-bulk-only', 'auth.bulk.manage', false);

        $this->assertSame([], $this->violatingRoles());
        $this->assertSame(0, $this->violatingUsers());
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
