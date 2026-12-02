<?php

declare(strict_types=1);

namespace Tests\Feature\Recovery;

use App\Models\Tenant;
use App\Models\User;
use App\Services\BulkOperationsService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Group;
use Tests\TestCase;
use Tests\Traits\RecoveryTenantFixtures;
use Tests\Traits\TenantUserFactoryTrait;

/**
 * UAT RECOVERY 09h — OWN-2026-024 BLK-1 (Owner-approved scope: bulk user create, update, delete and bulk project create).
 *
 * Before the repair company A's Owner could create users (with a role and an SSO binding) and projects inside company B, change
 * the password and email of B's accounts, and delete them.
 *
 * Contract: the company is the authenticated actor's, never a value in the request; only listed profile fields are written; a
 * foreign user id behaves like a missing one; privileged accounts need Owner authority; nobody removes or locks themselves, and
 * the last active Owner stays.
 */
#[Group('uat-recovery-09')]
class UatRecovery09hBlk1BulkOperationsIsolationTest extends TestCase
{
    use RefreshDatabase;
    use RecoveryTenantFixtures;
    use TenantUserFactoryTrait;

    private const CREATE = '/api/auth/bulk/users/create';
    private const UPDATE = '/api/auth/bulk/users/update';
    private const DELETE = '/api/auth/bulk/users/delete';
    private const PROJECTS = '/api/auth/bulk/projects/create';

    private Tenant $a;

    private Tenant $b;

    private User $ownerA;

    private User $memberA;

    private User $ownerB;

    protected function setUp(): void
    {
        parent::setUp();
        Artisan::call('production:rbac');
        $this->a = Tenant::factory()->create();
        $this->b = Tenant::factory()->create();
        $this->ownerA = $this->persona($this->a, ['super_admin']);
        $this->memberA = $this->persona($this->a, ['Project Member']);
        $this->ownerB = $this->persona($this->b, ['super_admin'], null, ['email' => 'b-owner@example.test', 'name' => 'B-SECRET-OWNER']);
    }

    /** The request was processed and exactly $failed rows were refused: a gate 403 or a crash does not count. */
    private function assertRefused(\Illuminate\Testing\TestResponse $response, int $failed = 1): void
    {
        $this->assertSame(200, $response->getStatusCode(), (string) $response->getContent());
        $this->assertSame([0, $failed], [$response->json('data.success'), $response->json('data.failed')], (string) $response->getContent());
    }

    /** A request naming another company is refused as a whole. */
    private function assertOtherCompanyRefused(\Illuminate\Testing\TestResponse $response): void
    {
        $this->assertSame(400, $response->getStatusCode(), (string) $response->getContent());
        $this->assertStringContainsString('does not match the authenticated tenant', (string) $response->json('message'));
    }

    public function test_users_cannot_be_created_in_another_company(): void
    {
        $before = $this->snapshotTables('users');
        $row = ['name' => 'planted', 'email' => 'planted@example.test', 'password' => 'Passw0rd!xyz'];
        $this->assertOtherCompanyRefused($this->callAs($this->ownerA, 'POST', self::CREATE, ['tenant_id' => (string) $this->b->id, 'users' => [$row]]));
        $this->assertOtherCompanyRefused($this->callAs($this->ownerA, 'POST', self::CREATE, ['tenant_id' => (string) Str::ulid(), 'users' => [$row]]));
        $this->assertRefused($this->callAs($this->ownerA, 'POST', self::CREATE, ['users' => [$row + ['tenant_id' => (string) $this->b->id]]]));
        $this->assertSame($before, $this->snapshotTables('users'));
    }

    public function test_only_profile_fields_are_taken_from_a_new_user_row(): void
    {
        $id = (string) Str::ulid();
        $res = $this->callAs($this->ownerA, 'POST', self::CREATE, ['users' => [[
            'name' => 'new user', 'email' => 'new@example.test', 'password' => 'Passw0rd!xyz', 'department' => 'QS', 'tenant_id' => (string) $this->a->id,
            'id' => $id, 'role' => 'super_admin', 'is_active' => false, 'status' => 'suspended', 'email_verified_at' => '2020-01-01 00:00:00',
            'oidc_provider' => 'g', 'oidc_subject_id' => 'victim', 'oidc_data' => ['a' => 1], 'saml_provider' => 's', 'saml_name_id' => 'victim', 'saml_data' => ['a' => 1],
        ]]]);
        $this->assertSame(1, (int) $res->json('data.success'), (string) $res->getContent());
        $row = DB::table('users')->where('email', 'new@example.test')->first();
        $this->assertSame((string) $this->a->id, $row->tenant_id);
        $this->assertSame('QS', $row->department);
        $this->assertNotSame(strtolower($id), strtolower((string) $row->id));
        $this->assertNotSame('super_admin', $row->role);
        $this->assertEquals(1, $row->is_active);
        $this->assertNotSame('suspended', $row->status);
        foreach (['email_verified_at', 'oidc_provider', 'oidc_subject_id', 'oidc_data', 'saml_provider', 'saml_name_id', 'saml_data'] as $column) {
            $this->assertNull($row->{$column}, $column);
        }
        $this->assertTrue(password_verify('Passw0rd!xyz', (string) $row->password));
        $this->assertSame(0, DB::table('user_roles')->where('user_id', $row->id)->count());
    }

    public function test_a_foreign_user_cannot_be_updated_and_looks_missing(): void
    {
        $before = $this->snapshotTables('users');
        $missing = (string) Str::ulid();
        $errors = [];
        foreach ([(string) $this->ownerB->id, $missing] as $target) {
            $res = $this->callAs($this->ownerA, 'POST', self::UPDATE, ['updates' => [['id' => $target, 'data' => ['name' => 'taken over']]]]);
            $this->assertRefused($res);
            $this->assertStringNotContainsString('B-SECRET', (string) $res->getContent());
            $errors[] = str_replace($target, '{id}', (string) $res->json('data.errors.0.error'));
        }
        $this->assertSame($errors[1], $errors[0]);
        $this->assertSame($before, $this->snapshotTables('users'));
    }

    public function test_an_update_never_writes_identity_or_authority_fields(): void
    {
        $before = $this->snapshotTables('users', 'user_roles');
        $forbidden = [
            'password' => bcrypt('Hijack123!'), 'email' => 'attacker@example.test', 'tenant_id' => (string) $this->b->id, 'role' => 'super_admin',
            'id' => (string) Str::ulid(), 'oidc_provider' => 'g', 'oidc_subject_id' => 'x', 'saml_name_id' => 'x', 'email_verified_at' => '2020-01-01 00:00:00',
            'remember_token' => 'x', 'deleted_at' => '2020-01-01 00:00:00', 'preferences' => ['x' => 1],
        ];
        foreach ($forbidden as $field => $value) {
            $res = $this->callAs($this->ownerA, 'POST', self::UPDATE, ['updates' => [['id' => $this->memberA->id, 'data' => ['name' => 'mixed', $field => $value]]]]);
            $this->assertRefused($res);
            $this->assertStringContainsString("Fields not allowed in a bulk update: {$field}", (string) $res->json('data.errors.0.error'));
        }
        $this->assertSame($before, $this->snapshotTables('users', 'user_roles'));
    }

    public function test_an_own_profile_update_and_deactivation_still_work(): void
    {
        $res = $this->callAs($this->ownerA, 'POST', self::UPDATE, ['updates' => [[
            'id' => $this->memberA->id, 'data' => ['name' => 'renamed', 'department' => 'QS', 'status' => 'inactive', 'is_active' => false],
        ]]]);
        $this->assertSame(1, (int) $res->json('data.success'), (string) $res->getContent());
        $row = DB::table('users')->where('id', $this->memberA->id)->first();
        $this->assertSame(['renamed', 'QS', 'inactive', 0], [$row->name, $row->department, $row->status, (int) $row->is_active]);
    }

    public function test_a_foreign_user_cannot_be_deleted_and_looks_missing(): void
    {
        $before = $this->snapshotTables('users');
        $foreign = $this->callAs($this->ownerA, 'POST', self::DELETE, ['user_ids' => [$this->ownerB->id]]);
        $absent = $this->callAs($this->ownerA, 'POST', self::DELETE, ['user_ids' => [(string) Str::ulid()]]);
        $this->assertRefused($foreign, 0);
        $this->assertSame($this->responseShape($absent), $this->responseShape($foreign));
        $this->assertSame($before, $this->snapshotTables('users'));
    }

    public function test_a_mixed_delete_removes_only_own_users(): void
    {
        $res = $this->callAs($this->ownerA, 'POST', self::DELETE, ['user_ids' => [$this->memberA->id, $this->ownerB->id]]);
        $this->assertSame(1, (int) $res->json('data.success'), (string) $res->getContent());
        $this->assertNotNull(DB::table('users')->where('id', $this->memberA->id)->value('deleted_at'));
        $this->assertNull(DB::table('users')->where('id', $this->ownerB->id)->value('deleted_at'));
    }

    public function test_privileged_accounts_need_owner_authority_and_nobody_removes_themselves_or_the_last_owner(): void
    {
        // Passes the parameterless gate by the legacy role name; holds the bulk permission and nothing else.
        $bulkOnly = $this->persona($this->a, [], 'admin');
        $this->grantThroughTestRole($bulkOnly, ['auth.bulk.manage'], 'blk-only-' . Str::ulid());
        $secondOwner = $this->persona($this->a, ['super_admin']);
        $before = $this->snapshotTables('users');

        // Without Owner authority an Owner account is untouchable, in every way.
        foreach ([['name' => 'x'], ['status' => 'inactive'], ['is_active' => false]] as $data) {
            $res = $this->callAs($bulkOnly, 'POST', self::UPDATE, ['updates' => [['id' => $secondOwner->id, 'data' => $data]]]);
            $this->assertRefused($res);
        }
        $this->assertRefused($this->callAs($bulkOnly, 'POST', self::DELETE, ['user_ids' => [$secondOwner->id]]));

        // Nobody deletes or locks their own account.
        foreach ([['status' => 'inactive'], ['is_active' => false]] as $data) {
            $this->assertRefused($this->callAs($this->ownerA, 'POST', self::UPDATE, ['updates' => [['id' => $this->ownerA->id, 'data' => $data]]]));
        }
        $this->assertRefused($this->callAs($this->ownerA, 'POST', self::DELETE, ['user_ids' => [$this->ownerA->id]]));
        $this->assertSame($before, $this->snapshotTables('users'));

        // A user without a privileged role is within the bulk permission's reach.
        $res = $this->callAs($bulkOnly, 'POST', self::UPDATE, ['updates' => [['id' => $this->persona($this->a)->id, 'data' => ['name' => 'renamed']]]]);
        $this->assertSame(1, (int) $res->json('data.success'), (string) $res->getContent());

        // An Owner may manage another Owner while one active Owner remains.
        $res = $this->callAs($this->ownerA, 'POST', self::UPDATE, ['updates' => [['id' => $secondOwner->id, 'data' => ['is_active' => false]]]]);
        $this->assertSame(1, (int) $res->json('data.success'), (string) $res->getContent());
    }

    public function test_one_request_cannot_remove_every_owner(): void
    {
        $secondOwner = $this->persona($this->a, ['super_admin']);
        // The only way to reach "last active Owner" past the self rule is an inactive Owner, who has no Owner authority.
        DB::table('users')->where('id', $this->ownerA->id)->update(['is_active' => false]);
        $this->assertRefused($this->callAs($this->ownerA->fresh(), 'POST', self::DELETE, ['user_ids' => [$secondOwner->id]]));
        $this->assertNull(DB::table('users')->where('id', $secondOwner->id)->value('deleted_at'));
    }

    public function test_a_bulk_edit_cannot_move_a_project_to_another_company_or_change_a_foreign_one(): void
    {
        $own = $this->makeProject($this->a, 'A-OWN');
        $foreign = $this->makeProject($this->b, 'B-SECRET');
        $before = $this->snapshotTables('projects');
        $url = '/api/auth/bulk/projects/update';
        foreach (['tenant_id' => (string) $this->b->id, 'created_by' => (string) $this->ownerB->id, 'id' => (string) Str::ulid()] as $field => $value) {
            $this->assertRefused($this->callAs($this->ownerA, 'POST', $url, ['updates' => [['id' => $own->id, 'data' => ['name' => 'moved', $field => $value]]]]));
        }
        $this->assertRefused($this->callAs($this->ownerA, 'POST', $url, ['updates' => [['id' => $foreign->id, 'data' => ['name' => 'taken']]]]));
        $this->assertSame($before, $this->snapshotTables('projects'));
        $ok = $this->callAs($this->ownerA, 'POST', $url, ['updates' => [['id' => $own->id, 'data' => ['name' => 'A-RENAMED']]]]);
        $this->assertSame(1, (int) $ok->json('data.success'), (string) $ok->getContent());
    }

    public function test_projects_cannot_be_created_in_another_company_or_with_borrowed_people(): void
    {
        $row = ['name' => 'planted project', 'description' => 'd'];
        $before = $this->snapshotTables('projects');
        $this->assertOtherCompanyRefused($this->callAs($this->ownerA, 'POST', self::PROJECTS, ['tenant_id' => (string) $this->b->id, 'projects' => [$row]]));
        $this->assertRefused($this->callAs($this->ownerA, 'POST', self::PROJECTS, ['projects' => [$row + ['tenant_id' => (string) $this->b->id]]]));
        $this->assertSame($before, $this->snapshotTables('projects'));

        $id = (string) Str::ulid();
        $res = $this->callAs($this->ownerA, 'POST', self::PROJECTS, ['projects' => [$row + [
            'id' => $id, 'status' => 'planning', 'created_by' => (string) $this->ownerB->id, 'pm_id' => (string) $this->ownerB->id, 'manager_id' => (string) $this->ownerB->id,
        ]]]);
        $this->assertSame(1, (int) $res->json('data.success'), (string) $res->getContent());
        $project = DB::table('projects')->where('name', 'planted project')->first();
        $this->assertSame((string) $this->a->id, $project->tenant_id);
        $this->assertSame((string) $this->ownerA->id, $project->created_by);
        $this->assertNull($project->pm_id);
        $this->assertNotSame(strtolower($id), strtolower((string) $project->id));
    }

    public function test_the_service_stays_inside_the_company_without_any_request_scope(): void
    {
        $service = app(BulkOperationsService::class);
        $this->actingAs($this->ownerA);
        $foreign = $this->makeProject($this->b, 'B-SECRET');
        $before = $this->snapshotTables('users', 'projects');
        $this->assertSame(0, $service->bulkUpdateProjects([['id' => $foreign->id, 'data' => ['name' => 'taken']]])['success']);
        $this->assertSame(0, $service->bulkUpdateUsers([['id' => $this->ownerB->id, 'data' => ['name' => 'taken']]])['success']);
        $this->assertSame(0, $service->bulkDeleteUsers([$this->ownerB->id])['success']);
        foreach ([
            fn () => $service->bulkCreateUsers([['name' => 'x', 'email' => 'x@example.test', 'password' => 'password123']], (string) $this->b->id),
            fn () => $service->bulkCreateProjects([['name' => 'x', 'description' => 'd']], (string) $this->b->id),
        ] as $call) {
            try {
                $call();
                $this->fail('accepted another company');
            } catch (\InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
        $this->assertSame($before, $this->snapshotTables('users', 'projects'));
    }

    public function test_the_service_refuses_to_act_without_an_authenticated_company(): void
    {
        $service = app(BulkOperationsService::class);
        $this->app['auth']->forgetGuards();
        $before = $this->snapshotTables('users', 'projects');
        $calls = [
            fn () => $service->bulkCreateUsers([['name' => 'x', 'email' => 'x@example.test', 'password' => 'password123']], (string) $this->b->id),
            fn () => $service->bulkUpdateUsers([['id' => $this->ownerB->id, 'data' => ['name' => 'x']]]),
            fn () => $service->bulkDeleteUsers([$this->ownerB->id]),
            fn () => $service->bulkCreateProjects([['name' => 'x', 'description' => 'd']], (string) $this->b->id),
            fn () => $service->bulkUpdateProjects([['id' => (string) Str::ulid(), 'data' => ['name' => 'x']]]),
        ];
        foreach ($calls as $call) {
            try {
                $call();
                $this->fail('accepted without an authenticated user');
            } catch (AuthorizationException) {
                $this->addToAssertionCount(1);
            }
        }
        $this->assertSame($before, $this->snapshotTables('users', 'projects'));
    }
}
