<?php

declare(strict_types=1);

namespace Tests\Feature\Recovery;

use App\Models\Project;
use App\Models\Task;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\Group;
use Tests\TestCase;
use Tests\Traits\RecoveryTenantFixtures;

/**
 * OWN-2026-024 S0.12 (Owner choice 2026-12-16 "API xóa/tạo", S0.10 review F5).
 *
 * The API routes that S0.10 left open follow the same rule as the Operator pages:
 * - DELETE api/zena/tasks/{id}, api/tasks/{task} and api/v1/tasks/{task} act only on a task the user may see (VisibleTaskScope,
 *   as /app/tasks: its projects plus tasks really assigned to it); the Owner still deletes anywhere in its company. A hidden
 *   task is answered exactly like a missing one (404), so the answer no longer tells that it exists.
 * - POST api/zena/site-diaries and api/zena/design-items accept only a project the user may see; a hidden project is answered
 *   exactly like a project that does not exist (422 on project_id) and nothing is stored.
 * No grant; with the canonical grants only the Owner holds task.delete, site_diary.create and design-item.manage.
 */
#[Group('uat-recovery-17')]
class UatRecovery17mS12ApiWritesTest extends TestCase
{
    use RefreshDatabase;
    use RecoveryTenantFixtures;

    private const DELETE_ROUTES = ['/api/zena/tasks/', '/api/tasks/', '/api/v1/tasks/'];

    private Tenant $a;

    private User $owner;

    private User $pm;

    /** Role super_admin moved to a copy without admin.company.manage: holds task.delete, but is not the Owner. Leads "SA". */
    private User $superAdmin;

    /** @var array<string, Project> */
    private array $projects = [];

    protected function setUp(): void
    {
        parent::setUp();
        Artisan::call('production:rbac');
        Cache::flush();
        $this->a = Tenant::factory()->create();
        $b = Tenant::factory()->create();
        $this->owner = $this->persona($this->a, ['super_admin']);
        $this->superAdmin = $this->persona($this->a, ['super_admin']);
        $this->pm = $this->persona($this->a, ['Project Manager']);
        $this->projects['Chung'] = $this->makeProject($this->a, 'Dự án Chung Zm', ['pm_id' => (string) $this->pm->id, 'code' => 'ZM-CHUNG']);
        $this->projects['Riêng'] = $this->makeProject($this->a, 'Dự án Riêng Zm', ['code' => 'ZM-RIENG']);
        $this->projects['SA'] = $this->makeProject($this->a, 'Dự án SA Zm', ['pm_id' => (string) $this->superAdmin->id, 'code' => 'ZM-SA']);
        $this->projects['Công ty B'] = $this->makeProject($b, 'Dự án Công ty B Zm', ['code' => 'ZM-B']);
        $this->revoke('super_admin', 'admin.company.manage', $this->superAdmin);
    }

    /** Revocations apply to a whole role; to take one code from one user only, move it to a copy of the role without that code. */
    private function revoke(string $role, string $code, User $only): void
    {
        $copy = (string) Str::ulid();
        DB::table('roles')->insert(['id' => $copy, 'name' => "S12 $role copy", 'scope' => 'system', 'is_active' => true, 'created_at' => now(), 'updated_at' => now()]);
        $original = (string) DB::table('roles')->where('name', $role)->value('id');
        foreach (DB::table('role_permissions')->where('role_id', $original)->pluck('permission_id') as $permissionId) {
            if (DB::table('permissions')->where('id', $permissionId)->value('name') !== $code) {
                DB::table('role_permissions')->insert(['role_id' => $copy, 'permission_id' => $permissionId, 'created_at' => now(), 'updated_at' => now()]);
            }
        }
        DB::table('user_roles')->where('user_id', $only->id)->where('role_id', $original)->delete();
        DB::table('user_roles')->insert(['user_id' => (string) $only->id, 'role_id' => $copy, 'created_at' => now(), 'updated_at' => now()]);
        Cache::flush();
    }

    /** A test-owned role giving $u the create codes the canonical grants keep for the Owner. */
    private function grantCreate(User $u): void
    {
        $roleId = (string) Str::ulid();
        DB::table('roles')->insert(['id' => $roleId, 'name' => 'S12 test creator', 'scope' => 'system', 'is_active' => true, 'created_at' => now(), 'updated_at' => now()]);
        foreach (['site_diary.create', 'site_diary.view', 'design-item.manage', 'design-item.view'] as $code) {
            DB::table('role_permissions')->insert([
                'role_id' => $roleId, 'permission_id' => (string) DB::table('permissions')->where('name', $code)->value('id'),
                'created_at' => now(), 'updated_at' => now(),
            ]);
        }
        DB::table('user_roles')->insert(['user_id' => (string) $u->id, 'role_id' => $roleId, 'created_at' => now(), 'updated_at' => now()]);
        Cache::flush();
    }

    private function task(string $key, array $attributes = []): string
    {
        $project = $this->projects[$key];

        return (string) Task::factory()->create($attributes + [
            'tenant_id' => $project->tenant_id, 'project_id' => $project->id, 'name' => "Zm việc $key", 'title' => "Zm việc $key",
            'status' => 'pending', 'progress_percent' => 0, 'assigned_to' => null, 'assignee_id' => null,
            'start_date' => now()->toDateString(), 'end_date' => now()->addDays(5)->toDateString(),
        ])->id;
    }

    private function api(User $u): self
    {
        Sanctum::actingAs($u);
        // api/v1 authenticates with the 'api' guard, the others with sanctum.
        $this->actingAs($u, 'api');

        return $this->withHeaders(['X-Tenant-ID' => (string) $u->tenant_id, 'Accept' => 'application/json']);
    }

    private function exists(string $taskId): bool
    {
        // Not Task::query(): its TenantScope would hide another company's task from the check itself.
        return DB::table('tasks')->where('id', $taskId)->whereNull('deleted_at')->exists();
    }

    public function test_a_super_admin_without_owner_authority_cannot_delete_hidden_tasks_and_learns_nothing(): void
    {
        $this->assertFalse(\App\Support\Rbac\RbacProtection::hasOwnerAuthority($this->superAdmin->fresh()));
        $this->assertTrue($this->superAdmin->fresh()->hasPermission('task.delete'), 'fixture: it still holds task.delete');

        foreach (self::DELETE_ROUTES as $route) {
            $hidden = $this->task('Riêng');
            $missing = $this->api($this->superAdmin)->deleteJson($route . Str::ulid());
            $res = $this->api($this->superAdmin)->deleteJson($route . $hidden);
            $this->assertTrue($this->exists($hidden), "$route: a task of a hidden project must survive");
            $this->assertSame($missing->getStatusCode(), $res->getStatusCode(), "$route: hidden answered like missing");
            $this->assertSame(404, $res->getStatusCode(), "$route");

            // Control: in the project it leads, deleting works.
            $own = $this->task('SA');
            $this->api($this->superAdmin)->deleteJson($route . $own)->assertSuccessful();
            $this->assertFalse($this->exists($own), "$route: own project's task is deleted");
        }
    }

    public function test_a_task_really_assigned_to_it_stays_deletable_as_on_app_tasks(): void
    {
        foreach (self::DELETE_ROUTES as $route) {
            $assigned = $this->task('Riêng', ['assigned_to' => (string) $this->superAdmin->id, 'assignee_id' => (string) $this->superAdmin->id]);
            $this->api($this->superAdmin)->deleteJson($route . $assigned)->assertSuccessful();
            $this->assertFalse($this->exists($assigned), "$route: T1, the task is assigned to it");
        }
    }

    public function test_the_owner_still_deletes_anywhere_in_its_company_but_never_in_another(): void
    {
        foreach (self::DELETE_ROUTES as $route) {
            $other = $this->task('Riêng');
            $this->api($this->owner)->deleteJson($route . $other)->assertSuccessful();
            $this->assertFalse($this->exists($other), "$route: Owner, a project it is not on");

            $foreign = $this->task('Công ty B');
            $this->api($this->owner)->deleteJson($route . $foreign);
            $this->assertTrue($this->exists($foreign), "$route: never another company");
        }
    }

    public function test_the_owner_also_deletes_a_task_of_a_soft_deleted_project(): void
    {
        // The Owner branch of VisibleTaskScope::allowsFor: such a task is outside apply() (DashboardProjectScope skips deleted
        // projects), yet the Owner keeps the delete it had before S0.12.
        $tasks = [];
        foreach (self::DELETE_ROUTES as $route) {
            $tasks[$route] = $this->task('Riêng');
        }
        DB::table('projects')->where('id', (string) $this->projects['Riêng']->id)->update(['deleted_at' => now()]);
        foreach ($tasks as $route => $taskId) {
            $this->api($this->owner)->deleteJson($route . $taskId)->assertSuccessful();
            $this->assertFalse($this->exists($taskId), "$route: Owner, task of a soft-deleted project");
        }
    }

    /** @return array{0: TestResponse, 1: TestResponse} [hidden project, no such project] */
    private function createTwice(string $uri, array $body): array
    {
        $hidden = $this->api($this->pm)->postJson($uri, ['project_id' => (string) $this->projects['Riêng']->id] + $body);
        $missing = $this->api($this->pm)->postJson($uri, ['project_id' => (string) Str::ulid()] + $body);

        return [$hidden, $missing];
    }

    /** The validation errors this API returns (under error.details.data; there is no top-level "errors"). */
    private function errors(TestResponse $res): array
    {
        $errors = $res->json('error.details.data');
        $this->assertIsArray($errors, 'errors present: ' . substr((string) $res->getContent(), 0, 300));
        $this->assertArrayHasKey('project_id', $errors);

        return $errors;
    }

    /** Hidden and missing must also match when another field is invalid too (one error set, not one more for "missing"). */
    private function assertHiddenLikeMissing(string $uri, array $body, array $alsoInvalid): void
    {
        foreach ([$body, $alsoInvalid + $body] as $case) {
            [$hidden, $missing] = $this->createTwice($uri, $case);
            $this->assertSame(422, $hidden->getStatusCode(), substr((string) $hidden->getContent(), 0, 300));
            $this->assertSame($this->errors($missing), $this->errors($hidden), 'hidden answered like missing');
        }
    }

    public function test_api_site_diary_create_refuses_a_hidden_project_like_a_missing_one(): void
    {
        $this->grantCreate($this->pm);
        $body = ['diary_date' => now()->toDateString(), 'work_performed' => 'Zm ghi lén'];
        $this->assertHiddenLikeMissing('/api/zena/site-diaries', $body, ['diary_date' => 'not-a-date']);
        $this->assertFalse(DB::table('site_diaries')->where('work_performed', 'Zm ghi lén')->exists(), 'hidden project: nothing saved');

        $this->api($this->pm)->postJson('/api/zena/site-diaries', [
            'project_id' => (string) $this->projects['Chung']->id, 'diary_date' => now()->toDateString(), 'work_performed' => 'Zm ghi đúng',
        ])->assertStatus(201);
        $this->assertTrue(DB::table('site_diaries')->where('work_performed', 'Zm ghi đúng')->exists(), 'control: own project saves');
    }

    public function test_api_design_item_create_refuses_a_hidden_project_like_a_missing_one(): void
    {
        $this->grantCreate($this->pm);
        $this->assertHiddenLikeMissing('/api/zena/design-items', ['name' => 'Zm hạng mục lén'], ['item_type' => 'not-a-type']);
        $this->assertFalse(DB::table('design_items')->where('name', 'Zm hạng mục lén')->exists(), 'hidden project: nothing saved');

        $this->api($this->pm)->postJson('/api/zena/design-items', ['project_id' => (string) $this->projects['Chung']->id, 'name' => 'Zm hạng mục đúng'])
            ->assertStatus(201);
        $this->assertTrue(DB::table('design_items')->where('name', 'Zm hạng mục đúng')->exists(), 'control: own project saves');
    }

    public function test_the_owner_still_creates_in_any_project_of_its_company(): void
    {
        $this->api($this->owner)->postJson('/api/zena/site-diaries', [
            'project_id' => (string) $this->projects['Riêng']->id, 'diary_date' => now()->toDateString(), 'work_performed' => 'Zm Owner ghi',
        ])->assertStatus(201);
        $this->api($this->owner)->postJson('/api/zena/design-items', ['project_id' => (string) $this->projects['Riêng']->id, 'name' => 'Zm Owner hạng mục'])
            ->assertStatus(201);
    }
}
