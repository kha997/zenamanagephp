<?php

declare(strict_types=1);

namespace Tests\Feature\Recovery;

use App\Models\DesignItem;
use App\Models\Document;
use App\Models\Project;
use App\Models\Task;
use App\Models\TaskAssignment;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\Group;
use Tests\TestCase;
use Tests\Traits\RecoveryTenantFixtures;

/**
 * OWN-2026-024 S0.13 (Owner instruction 2026-12-16, relayed: "Làm tiếp").
 *
 * Opening one record by its address follows the rule of its list page (S0.9), and a record the user may not see is answered
 * exactly like a missing one:
 * - a site diary: its project is one the user leads or takes part in (DashboardProjectScope);
 * - a design item: as a site diary, or it is assigned to the user;
 * - a document: as a site diary, or the user uploaded it or is its designated approver.
 * The Owner (canonical Owner authority) opens anything of its company. Deleting a task assignment or a task dependency acts
 * only on a task the user may see (VisibleTaskScope); a hidden task is answered like a missing one. No grant.
 */
#[Group('uat-recovery-17')]
class UatRecovery17nS13OpenByIdTest extends TestCase
{
    use RefreshDatabase;
    use RecoveryTenantFixtures;

    private Tenant $a;

    private User $owner;

    private User $pm;

    /** @var array<string, Project> */
    private array $projects = [];

    protected function setUp(): void
    {
        parent::setUp();
        Artisan::call('production:rbac');
        Cache::flush();
        Storage::fake(config('filesystems.default', 'local'));
        $this->a = Tenant::factory()->create();
        $b = Tenant::factory()->create();
        $this->owner = $this->persona($this->a, ['super_admin']);
        $this->pm = $this->persona($this->a, ['Project Manager']);
        $this->projects['Chung'] = $this->makeProject($this->a, 'Dự án Chung Zn', ['pm_id' => (string) $this->pm->id, 'code' => 'ZN-CHUNG']);
        $this->projects['Riêng'] = $this->makeProject($this->a, 'Dự án Riêng Zn', ['code' => 'ZN-RIENG']);
        $this->projects['Công ty B'] = $this->makeProject($b, 'Dự án Công ty B Zn', ['code' => 'ZN-B']);
        // A test-owned role with the view codes the canonical PM lacks for documents (document.view), so the PM can open what
        // it may see and the test shows the visibility rule, not a missing permission.
        $this->grant($this->pm, ['document.view', 'site_diary.view', 'design-item.view', 'task.dependencies.remove']);
    }

    /** @param list<string> $codes */
    private function grant(User $u, array $codes): void
    {
        $roleId = (string) Str::ulid();
        // Named 'viewer' (when free): the legacy parameterless RBAC gate on api/documents/* admits only listed role names, and
        // the canonical "Project Manager" is not one of them (recorded in register Part 11, not changed here).
        $name = DB::table('roles')->where('name', 'viewer')->exists() ? 'S13 test viewer' : 'viewer';
        DB::table('roles')->insert(['id' => $roleId, 'name' => $name, 'scope' => 'system', 'is_active' => true, 'created_at' => now(), 'updated_at' => now()]);
        foreach ($codes as $code) {
            DB::table('role_permissions')->insert([
                'role_id' => $roleId, 'permission_id' => (string) DB::table('permissions')->where('name', $code)->value('id'),
                'created_at' => now(), 'updated_at' => now(),
            ]);
        }
        DB::table('user_roles')->insert(['user_id' => (string) $u->id, 'role_id' => $roleId, 'created_at' => now(), 'updated_at' => now()]);
        Cache::flush();
    }

    private function api(User $u): self
    {
        Sanctum::actingAs($u);
        // api/v1 authenticates with the 'api' guard, the others with sanctum.
        $this->actingAs($u, 'api');

        return $this->withHeaders(['X-Tenant-ID' => (string) $u->tenant_id, 'Accept' => 'application/json']);
    }

    private function diary(string $key): string
    {
        $id = (string) Str::ulid();
        DB::table('site_diaries')->insert([
            'id' => $id, 'tenant_id' => (string) $this->projects[$key]->tenant_id, 'project_id' => (string) $this->projects[$key]->id,
            'diary_number' => 'ZND-' . strtoupper(Str::random(6)), 'diary_date' => now()->subDays(random_int(1, 300))->toDateString(),
            'work_performed' => "Zn nhật ký $key", 'status' => 'draft', 'created_by' => (string) $this->owner->id,
            'created_at' => now(), 'updated_at' => now(),
        ]);

        return $id;
    }

    private function designItem(string $key, array $attributes = []): string
    {
        return (string) DesignItem::factory()->create($attributes + [
            'tenant_id' => (string) $this->projects[$key]->tenant_id, 'project_id' => (string) $this->projects[$key]->id,
            'name' => "Zn hạng mục $key", 'created_by' => (string) $this->owner->id, 'assigned_to' => null,
        ])->id;
    }

    private function document(string $key, array $attributes = []): string
    {
        $path = 'documents/zn-' . Str::random(8) . '.pdf';
        Storage::disk(config('filesystems.default', 'local'))->put($path, 'zn');

        return (string) Document::factory()->create($attributes + [
            'tenant_id' => (string) $this->projects[$key]->tenant_id, 'project_id' => (string) $this->projects[$key]->id,
            'uploaded_by' => (string) $this->owner->id, 'approver_id' => null, 'file_path' => $path, 'name' => "Zn tài liệu $key",
        ])->id;
    }

    private function task(string $key): Task
    {
        $project = $this->projects[$key];

        return Task::factory()->create([
            'tenant_id' => $project->tenant_id, 'project_id' => $project->id, 'name' => "Zn việc $key", 'title' => "Zn việc $key",
            'status' => 'pending', 'progress_percent' => 0, 'assigned_to' => null, 'assignee_id' => null,
        ]);
    }

    /** Status and body, with per-request ids and the requested id itself masked, so "hidden" and "missing" can be compared. */
    private function shape(TestResponse $res, string $requestedId): array
    {
        $body = (string) $res->getContent();
        $body = str_replace($requestedId, '{ID}', $body);
        $json = json_decode($body, true);
        if (is_array($json)) {
            array_walk_recursive($json, static function (&$value, $key): void {
                if (in_array($key, ['id', 'request_id', 'trace_id', 'timestamp', 'correlation_id', 'error_id'], true)) {
                    $value = '{X}';
                }
            });
            $body = $json;
        } elseif (str_contains($body, '<html')) {
            $body = 'html';
        }

        return [$res->getStatusCode(), $body];
    }

    /**
     * $open(User, id) must answer a hidden record exactly like a missing one, and 2xx for one the user may see.
     *
     * @param callable(User, string): TestResponse $open
     */
    private function assertOpens(string $label, callable $open, string $visible, string $hidden, string $foreign): void
    {
        $missing = (string) Str::ulid();
        $ok = $open($this->pm, $visible);
        $this->assertTrue($ok->isSuccessful(), "$label: PM opens its own project's record: " . $ok->getStatusCode() . ' ' . substr((string) $ok->getContent(), 0, 300));
        $this->assertSame($this->shape($open($this->pm, $missing), $missing), $this->shape($open($this->pm, $hidden), $hidden), "$label: hidden answered like missing");
        $this->assertSame(404, $open($this->pm, $hidden)->getStatusCode(), "$label: hidden is 404");
        $this->assertTrue($open($this->owner, $hidden)->isSuccessful(), "$label: the Owner opens any record of its company");
        $this->assertSame(404, $open($this->owner, $foreign)->getStatusCode(), "$label: never another company");
    }

    public function test_a_site_diary_opens_only_when_its_project_is_visible(): void
    {
        [$visible, $hidden, $foreign] = [$this->diary('Chung'), $this->diary('Riêng'), $this->diary('Công ty B')];
        $this->assertOpens('web', fn (User $u, string $id) => $this->actingAs($u)->get("/operator/site-diaries/$id"), $visible, $hidden, $foreign);
        // The web page asked for JSON must not tell hidden from missing either (review F1).
        $this->assertOpens('web json', fn (User $u, string $id) => $this->actingAs($u)->getJson("/operator/site-diaries/$id"), $visible, $hidden, $foreign);
        $this->assertOpens('api', fn (User $u, string $id) => $this->api($u)->getJson("/api/zena/site-diaries/$id"), $visible, $hidden, $foreign);
    }

    public function test_a_design_item_opens_when_its_project_is_visible_or_it_is_assigned_to_the_user(): void
    {
        [$visible, $hidden, $foreign] = [$this->designItem('Chung'), $this->designItem('Riêng'), $this->designItem('Công ty B')];
        $routes = [
            'web' => fn (User $u, string $id) => $this->actingAs($u)->get("/operator/design-items/$id"),
            'web json' => fn (User $u, string $id) => $this->actingAs($u)->getJson("/operator/design-items/$id"),
            'api' => fn (User $u, string $id) => $this->api($u)->getJson("/api/zena/design-items/$id"),
            'api documents' => fn (User $u, string $id) => $this->api($u)->getJson("/api/zena/design-items/$id/documents"),
        ];
        $assigned = $this->designItem('Riêng', ['assigned_to' => (string) $this->pm->id]);
        foreach ($routes as $label => $open) {
            $this->assertOpens($label, $open, $visible, $hidden, $foreign);
            $this->assertTrue($open($this->pm, $assigned)->isSuccessful(), "$label: assigned to the PM, as on the list page");
        }
    }

    public function test_a_document_opens_when_its_project_is_visible_or_the_user_uploaded_or_approves_it(): void
    {
        [$visible, $hidden, $foreign] = [$this->document('Chung'), $this->document('Riêng'), $this->document('Công ty B')];
        $uploaded = $this->document('Riêng', ['uploaded_by' => (string) $this->pm->id]);
        $approver = $this->document('Riêng', ['approver_id' => (string) $this->pm->id]);
        $routes = [];
        foreach (['/api/documents/', '/api/v1/documents/', '/api/zena/documents/', '/api/documents-simple/'] as $base) {
            $routes[$base] = fn (User $u, string $id) => $this->api($u)->getJson($base . $id);
        }
        foreach (['/api/documents/', '/api/v1/documents/'] as $base) {
            $routes[$base . '{id}/download'] = fn (User $u, string $id) => $this->api($u)->get($base . $id . '/download');
        }
        foreach (['/api/documents/', '/api/v1/documents/', '/api/zena/documents/'] as $base) {
            $routes[$base . '{id}/versions'] = fn (User $u, string $id) => $this->api($u)->getJson($base . $id . '/versions');
        }
        foreach ($routes as $label => $open) {
            $this->assertOpens($label, $open, $visible, $hidden, $foreign);
            $this->assertTrue($open($this->pm, $uploaded)->isSuccessful(), "$label: uploaded by the PM, as on the list page");
            $this->assertTrue($open($this->pm, $approver)->isSuccessful(), "$label: the PM is its approver, as on the list page");
        }
    }

    public function test_the_owner_still_opens_records_of_a_soft_deleted_project(): void
    {
        // The Owner branch of VisibleRecordScope is the only path to these records: a soft-deleted project is not a live
        // project, so the project rule no longer admits it (review F2).
        // The document is uploaded by a third user of the company, so the Owner reaches it only through the Owner rule (re-review R1).
        $uploader = $this->persona($this->a, ['Project Member']);
        [$diary, $item, $document] = [$this->diary('Riêng'), $this->designItem('Riêng'), $this->document('Riêng', ['uploaded_by' => (string) $uploader->id])];
        $this->projects['Riêng']->delete();
        $this->assertSoftDeleted('projects', ['id' => (string) $this->projects['Riêng']->id]);
        $routes = [
            'web diary' => fn (User $u) => $this->actingAs($u)->get("/operator/site-diaries/$diary"),
            'api diary' => fn (User $u) => $this->api($u)->getJson("/api/zena/site-diaries/$diary"),
            'web design item' => fn (User $u) => $this->actingAs($u)->get("/operator/design-items/$item"),
            'api design item' => fn (User $u) => $this->api($u)->getJson("/api/zena/design-items/$item"),
            'api document' => fn (User $u) => $this->api($u)->getJson("/api/v1/documents/$document"),
        ];
        foreach ($routes as $label => $open) {
            $res = $open($this->owner);
            $this->assertTrue($res->isSuccessful(), "$label: the Owner opens it: " . $res->getStatusCode());
            $this->assertSame(404, $open($this->pm)->getStatusCode(), "$label: nobody else does");
        }
    }

    public function test_deleting_a_task_assignment_acts_only_on_a_task_the_user_may_see(): void
    {
        foreach (['/api/dashboard/assignments/{id}', '/api/v1/dashboard/assignments/{id}', '/api/task-assignments/{id}', '/api/v1/task-assignments/{id}'] as $route) {
            $url = static fn (string $id): string => str_replace('{id}', $id, $route);
            $rows = [];
            foreach (['Chung', 'Riêng'] as $key) {
                $rows[$key] = (string) TaskAssignment::factory()->create([
                    'task_id' => (string) $this->task($key)->id, 'tenant_id' => (string) $this->a->id, 'user_id' => (string) $this->owner->id,
                    'assigned_by' => (string) $this->owner->id, 'role' => 'assignee',
                ])->id;
            }
            $missing = (string) Str::ulid();
            $this->assertSame(
                $this->shape($this->api($this->pm)->deleteJson($url($missing)), $missing),
                $this->shape($this->api($this->pm)->deleteJson($url($rows['Riêng'])), $rows['Riêng']),
                "$route: hidden task's assignment answered like a missing one"
            );
            $this->assertTrue(DB::table('task_assignments')->where('id', $rows['Riêng'])->exists(), "$route: it survives");
            $this->api($this->pm)->deleteJson($url($rows['Chung']))->assertSuccessful();
            $this->assertFalse(DB::table('task_assignments')->where('id', $rows['Chung'])->exists(), "$route: control, own project");
        }
    }

    public function test_deleting_a_task_dependency_acts_only_on_a_task_the_user_may_see(): void
    {
        $pairs = [];
        foreach (['Chung', 'Riêng'] as $key) {
            [$task, $before] = [$this->task($key), $this->task($key)];
            $this->assertTrue($task->addDependency((string) $before->id), "fixture $key");
            $pairs[$key] = [(string) $task->id, (string) $before->id];
        }
        $remove = fn (string $taskId, string $dependencyId) => $this->api($this->pm)
            ->deleteJson("/api/zena/tasks/$taskId/dependencies/$dependencyId", ['dependency_id' => $dependencyId]);

        $missing = (string) Str::ulid();
        $this->assertSame(
            $this->shape($remove($missing, $pairs['Riêng'][1]), $missing),
            $this->shape($remove($pairs['Riêng'][0], $pairs['Riêng'][1]), $pairs['Riêng'][0]),
            'hidden task answered like a missing one'
        );
        $this->assertTrue(DB::table('task_dependencies')->where('task_id', $pairs['Riêng'][0])->exists(), 'it survives');
        $remove(...$pairs['Chung'])->assertSuccessful();
        $this->assertFalse(DB::table('task_dependencies')->where('task_id', $pairs['Chung'][0])->exists(), 'control, own project');
    }
}
