<?php

declare(strict_types=1);

namespace Tests\Feature\Recovery;

use App\Http\Middleware\VerifyCsrfToken;
use App\Models\Project;
use App\Models\Task;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Group;
use Tests\TestCase;
use Tests\Traits\RecoveryTenantFixtures;

/**
 * OWN-2026-024 backlog S0.10 (Owner instruction 2026-12-15, relayed: "Làm S0.10").
 *
 * The Operator schedule's write routes act only on what the user may see: a new task only in a project it leads or takes
 * part in (already the O-17 rule of Api\TaskController::store), an edit or delete only on a task it may see (VisibleTaskScope,
 * as /app/tasks: its projects plus tasks assigned to it). Before, deleting needed only task.delete, held by the role
 * super_admin company-wide, so a super_admin without Owner authority could delete tasks of projects it cannot see. The
 * site-diary and design-item create forms list only visible projects (and the diary autofill comes only from them); saving
 * into a hidden project is refused. The Owner (canonical Owner authority) still acts on the whole company. No grant.
 */
#[Group('uat-recovery-17')]
class UatRecovery17lS10ScheduleWritesAndCreateFormsTest extends TestCase
{
    use RefreshDatabase;
    use RecoveryTenantFixtures;

    private Tenant $a;

    private User $owner;

    private User $pm;

    private User $member;

    /** Role super_admin, but its admin.company.manage is revoked: not the Owner. It leads project "SA". */
    private User $superAdmin;

    /** @var array<string, Project> */
    private array $projects = [];

    /** @var array<string, Task> */
    private array $tasks = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware(VerifyCsrfToken::class);
        Artisan::call('production:rbac');
        Cache::flush();
        $this->a = Tenant::factory()->create();
        $b = Tenant::factory()->create();
        $this->owner = $this->persona($this->a, ['super_admin']);
        $this->superAdmin = $this->persona($this->a, ['super_admin']);
        $this->pm = $this->persona($this->a, ['Project Manager']);
        $this->member = $this->persona($this->a, ['Project Member']);
        $this->projects['Chung'] = $this->makeProject($this->a, 'Dự án Chung Zs', ['pm_id' => (string) $this->pm->id, 'code' => 'ZS-CHUNG']);
        $this->addParticipant($this->projects['Chung'], $this->member);
        $this->projects['Riêng'] = $this->makeProject($this->a, 'Dự án Riêng Zs', ['code' => 'ZS-RIENG']);
        $this->projects['SA'] = $this->makeProject($this->a, 'Dự án SA Zs', ['pm_id' => (string) $this->superAdmin->id, 'code' => 'ZS-SA']);
        $this->projects['Công ty B'] = $this->makeProject($b, 'Dự án Công ty B Zs', ['code' => 'ZS-B']);
        foreach ($this->projects as $key => $project) {
            $this->tasks[$key] = Task::factory()->create([
                'tenant_id' => $project->tenant_id, 'project_id' => $project->id, 'name' => "Zs việc $key", 'title' => "Zs việc $key",
                'status' => 'pending', 'progress_percent' => 0, 'assigned_to' => null, 'assignee_id' => null,
                'start_date' => now()->toDateString(), 'end_date' => now()->addDays(5)->toDateString(),
            ]);
        }
        $this->revoke('super_admin', 'admin.company.manage', $this->superAdmin);
    }

    /** Revocations apply to a whole role; to take one code from one user only, move it to a copy of the role without that code. */
    private function revoke(string $role, string $code, User $only): void
    {
        $copy = (string) Str::ulid();
        DB::table('roles')->insert(['id' => $copy, 'name' => "S10 $role copy", 'scope' => 'system', 'is_active' => true, 'created_at' => now(), 'updated_at' => now()]);
        $original = (string) DB::table('roles')->where('name', $role)->value('id');
        foreach (DB::table('role_permissions')->where('role_id', $original)->pluck('permission_id') as $permissionId) {
            $name = DB::table('permissions')->where('id', $permissionId)->value('name');
            if ($name !== $code) {
                DB::table('role_permissions')->insert(['role_id' => $copy, 'permission_id' => $permissionId, 'created_at' => now(), 'updated_at' => now()]);
            }
        }
        DB::table('user_roles')->where('user_id', $only->id)->where('role_id', $original)->delete();
        DB::table('user_roles')->insert(['user_id' => (string) $only->id, 'role_id' => $copy, 'created_at' => now(), 'updated_at' => now()]);
        // Owner authority needs the role super_admin AND admin.company.manage; the copy has neither, while keeping every other
        // code of the original role (task.delete included). Other holders of the original role are untouched.
        Cache::flush();
    }

    private function taskExists(string $key): bool
    {
        // Not Task::query(): its TenantScope would hide another company's task from the check itself.
        return DB::table('tasks')->where('id', (string) $this->tasks[$key]->id)->exists();
    }

    public function test_a_super_admin_without_owner_authority_cannot_delete_a_task_of_a_project_it_cannot_see(): void
    {
        $this->assertFalse(\App\Support\Rbac\RbacProtection::hasOwnerAuthority($this->superAdmin->fresh()));
        $this->assertTrue($this->superAdmin->fresh()->hasPermission('task.delete'), 'fixture: it still holds task.delete');

        $this->actingAs($this->superAdmin)->delete('/operator/schedule/tasks/' . $this->tasks['Riêng']->id, ['project_id' => (string) $this->projects['Riêng']->id]);
        $this->assertTrue($this->taskExists('Riêng'), 'hidden project: the task must survive');

        // Control: in the project it leads, deleting works.
        $this->actingAs($this->superAdmin)->delete('/operator/schedule/tasks/' . $this->tasks['SA']->id, ['project_id' => (string) $this->projects['SA']->id]);
        $this->assertFalse($this->taskExists('SA'), 'own project: the task is deleted');
    }

    public function test_the_owner_still_deletes_anywhere_in_its_company_but_never_in_another(): void
    {
        $this->actingAs($this->owner)->delete('/operator/schedule/tasks/' . $this->tasks['Riêng']->id, ['project_id' => (string) $this->projects['Riêng']->id]);
        $this->assertFalse($this->taskExists('Riêng'));

        $this->actingAs($this->owner)->delete('/operator/schedule/tasks/' . $this->tasks['Công ty B']->id, ['project_id' => (string) $this->projects['Công ty B']->id]);
        $this->assertTrue($this->taskExists('Công ty B'));
    }

    public function test_edits_stay_limited_to_the_project_pm_and_the_assignee(): void
    {
        // Guard. TaskPolicy::update already refuses these edits; the S0.10 visibility check on edit is a second layer
        // that no test can isolate (removing it keeps this test green). What is pinned: no edit is widened or lost.
        $payload = fn (string $key) => ['project_id' => (string) $this->projects[$key]->id, 'name' => "Zs sửa $key"];

        // The PM edits its own project's task; not a task of a project it cannot see.
        $this->actingAs($this->pm)->post('/operator/schedule/tasks/' . $this->tasks['Chung']->id, $payload('Chung'));
        $this->assertSame('Zs sửa Chung', Task::query()->whereKey($this->tasks['Chung']->id)->value('name'));
        $this->actingAs($this->pm)->post('/operator/schedule/tasks/' . $this->tasks['Riêng']->id, $payload('Riêng'));
        $this->assertSame('Zs việc Riêng', Task::query()->whereKey($this->tasks['Riêng']->id)->value('name'));

        // A task really assigned to the Member in a project it is not in stays editable by it (T1, as /app/tasks).
        DB::table('tasks')->where('id', $this->tasks['Riêng']->id)->update(['assigned_to' => (string) $this->member->id, 'assignee_id' => (string) $this->member->id]);
        $this->actingAs($this->member)->post('/operator/schedule/tasks/' . $this->tasks['Riêng']->id, $payload('Riêng'));
        $this->assertSame('Zs sửa Riêng', Task::query()->whereKey($this->tasks['Riêng']->id)->value('name'));
    }

    public function test_creating_stays_limited_to_projects_the_user_leads_or_takes_part_in(): void
    {
        // Guard, unchanged by S0.10: the schedule's create route reaches Api\TaskController::store, whose O-17 rule
        // (TaskCreationAuthority) already allows only the project's PM or an active participant holding task.create.
        $new = fn (string $key, string $name) => ['project_id' => (string) $this->projects[$key]->id, 'name' => $name, 'start_date' => '2026-12-20', 'end_date' => '2026-12-22'];

        $this->actingAs($this->pm)->post('/operator/schedule/tasks', $new('Chung', 'Zs mới 1'));
        $this->assertTrue(DB::table('tasks')->where('name', 'Zs mới 1')->exists(), 'control: the PM creates in its project');
        $this->actingAs($this->pm)->post('/operator/schedule/tasks', $new('Riêng', 'Zs mới 2'));
        $this->assertFalse(DB::table('tasks')->where('name', 'Zs mới 2')->exists(), 'a project it is not in');
        $this->actingAs($this->superAdmin)->post('/operator/schedule/tasks', $new('Riêng', 'Zs mới 3'));
        $this->assertFalse(DB::table('tasks')->where('name', 'Zs mới 3')->exists(), 'super_admin without Owner authority, project it is not in');
    }

    /** A test-owned role giving the PM the two create codes the canonical grants keep for the Owner. */
    private function grantCreateForms(User $u): void
    {
        $roleId = (string) Str::ulid();
        DB::table('roles')->insert(['id' => $roleId, 'name' => 'S10 test creator', 'scope' => 'system', 'is_active' => true, 'created_at' => now(), 'updated_at' => now()]);
        foreach (['site_diary.create', 'site_diary.view', 'design-item.manage', 'design-item.view'] as $code) {
            DB::table('role_permissions')->insert([
                'role_id' => $roleId, 'permission_id' => (string) DB::table('permissions')->where('name', $code)->value('id'),
                'created_at' => now(), 'updated_at' => now(),
            ]);
        }
        DB::table('user_roles')->insert(['user_id' => (string) $u->id, 'role_id' => $roleId, 'created_at' => now(), 'updated_at' => now()]);
        Cache::flush();
    }

    /**
     * @param list<string> $needles
     * @return list<string>
     */
    private function shown(User $u, string $uri, array $needles): array
    {
        $res = $this->actingAs($u)->get($uri);
        $this->assertSame(200, $res->getStatusCode(), "$uri " . substr((string) $res->getContent(), 0, 200));
        $html = html_entity_decode((string) $res->getContent(), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $seen = array_values(array_filter($needles, static fn (string $n) => str_contains($html, $n)));
        sort($seen);

        return $seen;
    }

    private const NAMES = ['Dự án Chung Zs', 'Dự án Riêng Zs', 'Dự án SA Zs', 'Dự án Công ty B Zs'];

    public function test_site_diary_create_form_and_save_follow_the_rule(): void
    {
        $this->grantCreateForms($this->pm);
        // ASCII weather markers: the autofill is emitted as JSON (@js), where Vietnamese letters are escaped.
        foreach (['Chung' => 'ZsWeatherChung', 'Riêng' => 'ZsWeatherRieng'] as $key => $weather) {
            DB::table('site_diaries')->insert([
                'id' => (string) Str::ulid(), 'tenant_id' => (string) $this->a->id, 'project_id' => (string) $this->projects[$key]->id,
                'diary_number' => 'ZSD-' . strtoupper(substr(md5($key), 0, 6)), 'diary_date' => now()->subDay()->toDateString(),
                'work_performed' => "Zs nhật ký $key", 'weather' => $weather, 'created_by' => (string) $this->owner->id,
                'created_at' => now(), 'updated_at' => now(),
            ]);
        }
        $needles = array_merge(self::NAMES, ['ZsWeatherChung', 'ZsWeatherRieng']);
        $this->assertSame(['Dự án Chung Zs', 'ZsWeatherChung'], $this->shown($this->pm, '/operator/site-diaries/create', $needles), 'PM: own project and its autofill');
        $this->assertSame(
            ['Dự án Chung Zs', 'Dự án Riêng Zs', 'Dự án SA Zs', 'ZsWeatherChung', 'ZsWeatherRieng'],
            $this->shown($this->owner, '/operator/site-diaries/create', $needles),
            'Owner: whole company'
        );

        $before = DB::table('site_diaries')->count();
        $this->actingAs($this->pm)->post('/operator/site-diaries', [
            'project_id' => (string) $this->projects['Riêng']->id, 'diary_date' => now()->toDateString(), 'work_performed' => 'Zs ghi lén',
        ]);
        $this->assertSame($before, DB::table('site_diaries')->count(), 'hidden project: nothing saved');
        $this->actingAs($this->pm)->post('/operator/site-diaries', [
            'project_id' => (string) $this->projects['Chung']->id, 'diary_date' => now()->toDateString(), 'work_performed' => 'Zs ghi đúng',
        ]);
        $this->assertTrue(DB::table('site_diaries')->where('work_performed', 'Zs ghi đúng')->exists(), 'control: own project saves');
    }

    public function test_design_item_create_form_and_save_follow_the_rule(): void
    {
        $this->grantCreateForms($this->pm);
        $this->assertSame(['Dự án Chung Zs'], $this->shown($this->pm, '/operator/design-items/create', self::NAMES), 'PM');
        $this->assertSame(['Dự án Chung Zs', 'Dự án Riêng Zs', 'Dự án SA Zs'], $this->shown($this->owner, '/operator/design-items/create', self::NAMES), 'Owner');

        $this->actingAs($this->pm)->post('/operator/design-items', ['project_id' => (string) $this->projects['Riêng']->id, 'name' => 'Zs hạng mục lén']);
        $this->assertFalse(DB::table('design_items')->where('name', 'Zs hạng mục lén')->exists(), 'hidden project: nothing saved');
        $this->actingAs($this->pm)->post('/operator/design-items', ['project_id' => (string) $this->projects['Chung']->id, 'name' => 'Zs hạng mục đúng']);
        $this->assertTrue(DB::table('design_items')->where('name', 'Zs hạng mục đúng')->exists(), 'control: own project saves');
    }
}
