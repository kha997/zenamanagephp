<?php

declare(strict_types=1);

namespace Tests\Feature\Recovery;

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
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\Group;
use Src\RBAC\Models\Permission;
use Src\RBAC\Models\Role;
use Tests\TestCase;
use Tests\Traits\JoinsProjects;
use Tests\Traits\RecoveryTenantFixtures;

/**
 * OWN-2026-024 S0.27 (Owner instruction 2026-12-24: "Làm tiếp việc còn mở"): the last places that showed or betrayed a task
 * the user may not see (VisibleTaskScope): the task web page and its sub-pages, the dependencies of a visible task, the
 * assignment count, removing a dependency, and the block and assignee forms. No grant.
 */
#[Group('uat-recovery-18')]
class UatRecovery18iS27HiddenTasksTest extends TestCase
{
    use JoinsProjects;
    use RefreshDatabase;
    use RecoveryTenantFixtures;

    private Tenant $company;

    private User $owner;

    private User $pm;

    private User $member;

    private Project $project;

    private Project $hidden;

    private Task $mine;

    private Task $sibling;

    private Task $closed;

    private Task $foreign;

    protected function setUp(): void
    {
        parent::setUp();
        Artisan::call('production:rbac');
        Cache::flush();
        $this->company = Tenant::factory()->create();
        $other = Tenant::factory()->create();
        $this->owner = $this->persona($this->company, ['super_admin']);
        // No canonical role holds the dependency codes: a test-owned role adds them, so the visibility rule is what is tested.
        $extra = Role::query()->create(['name' => 'Zt dependencies', 'scope' => 'system', 'tenant_id' => (string) $this->company->id]);
        $extra->permissions()->sync(Permission::query()->where('code', 'like', 'task.dependencies.%')->pluck('id')->all());
        $this->pm = $this->persona($this->company, ['Project Manager', 'Zt dependencies']);
        $this->member = $this->persona($this->company, ['Project Member']);
        $this->project = $this->makeProject($this->company, 'Dự án Zt', ['pm_id' => (string) $this->pm->id, 'code' => 'ZT-1']);
        $this->hidden = $this->makeProject($this->company, 'Dự án kín Zt', ['code' => 'ZT-2']);
        $this->addParticipant($this->project, $this->member);
        $this->mine = $this->task('Zt việc mở', $this->project);
        $this->sibling = $this->task('Zt việc cạnh', $this->project);
        $this->closed = $this->task('ZTKIN việc', $this->hidden);
        $this->foreign = $this->task('ZTKIN công ty khác', $this->makeProject($other, 'Dự án khác Zt', ['code' => 'ZT-3']));
    }

    private function task(string $name, Project $project): Task
    {
        return Task::factory()->create([
            'tenant_id' => (string) $project->tenant_id, 'project_id' => (string) $project->id, 'name' => $name, 'title' => $name,
            'description' => $name . ' mô tả', 'status' => 'pending', 'assigned_to' => null, 'assignee_id' => null,
        ]);
    }

    private function depends(Task $task, Task $on): void
    {
        DB::table('task_dependencies')->insert([
            'task_id' => (string) $task->id, 'dependency_id' => (string) $on->id,
            'tenant_id' => (string) $task->tenant_id, 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    private function web(User $user, string $method, string $path, array $body = [], bool $json = false): TestResponse
    {
        $this->app['auth']->forgetGuards();
        $this->actingAs($user);
        $this->app['session']->flush();
        $this->withSession(['_token' => 'zt']);
        $headers = ['Referer' => url('/app/tasks'), 'X-CSRF-TOKEN' => 'zt'] + ($json ? ['Accept' => 'application/json'] : []);

        // call() ignores withHeaders(), so the headers go in as server values.
        $res = $this->flushHeaders()->call($method, $path, $body, [], [], $this->transformHeadersToServerVars($headers));
        $this->assertSame($json, $this->app['request']->expectsJson(), 'the request is really sent as ' . ($json ? 'JSON' : 'a page'));

        return $res;
    }

    /** What a caller can tell apart: the status, where it is sent, what is flashed and the body, without the id asked for. */
    private function answer(TestResponse $res, string $id): array
    {
        $flash = ['error' => session('error'), 'errors' => session('errors')?->getMessages(), 'success' => session('success')];
        $body = (string) preg_replace(
            ['/name="(_token|csrf-token)"[^>]*>/', '/"_token":"[^"]*"/', '/nonce="[^"]*"/', '/req_[A-Za-z0-9]+/', '/"(timestamp|request_id)":"[^"]*"/', '/[A-Za-z0-9]{40}/'],
            '*',
            (string) $res->getContent()
        );
        $text = (string) json_encode([$res->headers->get('Location'), $flash, $body], JSON_UNESCAPED_UNICODE);

        return [$res->getStatusCode(), str_replace($id, '{ID}', $text)];
    }

    /** @param callable(User, string): TestResponse $call */
    private function assertLikeMissing(string $label, int $status, callable $call): void
    {
        $answers = [];
        $before = $this->snapshotTables('tasks', 'task_dependencies', 'task_assignments');
        foreach (['missing' => (string) Str::ulid(), 'hidden' => (string) $this->closed->id, 'foreign' => (string) $this->foreign->id] as $kind => $id) {
            $res = $call($this->pm, $id);
            $answers[$kind] = $this->answer($res, $id);
            $this->assertStringNotContainsString('ZTKIN', $answers[$kind][1], "$label $kind");
        }
        $this->assertSame($status, $answers['missing'][0], $label);
        $this->assertSame($answers['missing'], $answers['hidden'], "$label: hidden like missing");
        $this->assertSame($answers['missing'], $answers['foreign'], "$label: another company's like missing");
        $this->assertSame($before, $this->snapshotTables('tasks', 'task_dependencies', 'task_assignments'), "$label: nothing written");
    }

    public function test_the_task_pages_open_only_for_who_may_see_the_task(): void
    {
        $nobody = $this->persona($this->company);
        $assignee = $this->persona($this->company, ['Project Member']);
        $assigned = $this->task('Zt việc giao', $this->hidden);
        $assigned->forceFill(['assigned_to' => (string) $assignee->id])->save();
        Document::factory()->create([
            'tenant_id' => (string) $this->company->id, 'project_id' => (string) $this->hidden->id, 'title' => 'ZTKIN bản vẽ',
            'linked_entity_type' => Document::ENTITY_TYPE_TASK, 'linked_entity_id' => (string) $this->closed->id,
        ]);

        foreach (['', '/edit', '/documents', '/history'] as $page) {
            foreach ([false, true] as $json) {
                $this->assertLikeMissing("GET task$page", ['' => 302, '/edit' => 200][$page] ?? 404, fn (User $user, string $id) => $this->web($user, 'GET', "/app/tasks/$id$page", [], $json));
            }
            foreach ([$this->member, $nobody] as $user) {
                $this->assertStringNotContainsString('ZTKIN', (string) $this->web($user, 'GET', "/app/tasks/{$this->closed->id}$page")->getContent());
            }
            foreach ([[$this->owner, $this->closed], [$this->pm, $this->mine], [$this->member, $this->mine], [$assignee, $assigned]] as [$user, $task]) {
                $this->web($user, 'GET', "/app/tasks/{$task->id}$page")->assertOk()->assertSee((string) ($page === '/documents' || $page === '/history' ? $task->id : $task->name));
            }
        }
        $this->web($this->owner, 'GET', "/app/tasks/{$this->closed->id}")->assertSee('ZTKIN bản vẽ');
        // Who may not open it is told so on the Tasks page.
        $this->web($this->member, 'GET', "/app/tasks/{$this->closed->id}")->assertRedirect(route('app.tasks'))
            ->assertSessionHas('error', 'Công việc không tồn tại hoặc bạn không có quyền truy cập.');
        $this->web($this->member, 'GET', "/app/tasks/{$this->closed->id}/edit")->assertSee('Công việc không tồn tại hoặc bạn không có quyền truy cập.');
    }

    public function test_the_forms_of_the_task_page_answer_a_hidden_task_like_a_missing_one(): void
    {
        $forms = [
            '/block' => ['blocker_note' => 'chờ vật tư'],
            '/unblock' => [],
            '/assignee' => ['assignee_id' => (string) $this->member->id],
        ];
        foreach ($forms as $form => $body) {
            foreach ([false, true] as $json) {
                $this->assertLikeMissing("POST task$form", 404, fn (User $user, string $id) => $this->web($user, 'POST', "/app/tasks/$id$form", $body, $json));
            }
        }
        // The PM still uses all three on a task of its project.
        $this->web($this->pm, 'POST', "/app/tasks/{$this->mine->id}/block", $forms['/block'])->assertSessionHas('success');
        $this->assertSame('chờ vật tư', $this->mine->refresh()->blocker_note);
        $this->web($this->pm, 'POST', "/app/tasks/{$this->mine->id}/unblock")->assertSessionHas('success');
        $this->assertNull($this->mine->refresh()->blocked_at);
        $this->web($this->pm, 'POST', "/app/tasks/{$this->mine->id}/assignee", $forms['/assignee'])->assertSessionHas('status');
        $this->assertSame((string) $this->member->id, $this->mine->refresh()->assigned_to);
        // A participant sees the task but may still not block or assign it.
        $outsider = $this->persona($this->company, ['Project Manager']);
        $this->addParticipant($this->project, $outsider);
        $this->web($outsider, 'POST', "/app/tasks/{$this->mine->id}/block", $forms['/block'])->assertForbidden();
        $this->web($outsider, 'POST', "/app/tasks/{$this->mine->id}/assignee", $forms['/assignee'])->assertSessionHasErrors('assignee_id');
    }

    /** @return list<string> */
    private function dependencyIds(TestResponse $res, string $at = 'data.dependencies'): array
    {
        $res->assertOk();
        $ids = array_column($res->json($at), 'id');
        sort($ids);

        return $ids;
    }

    public function test_the_dependencies_of_a_visible_task_leave_out_the_hidden_ones(): void
    {
        $this->depends($this->mine, $this->sibling);
        $this->depends($this->mine, $this->closed);
        $id = (string) $this->mine->id;
        $all = [(string) $this->sibling->id, (string) $this->closed->id];
        sort($all);

        foreach (["/api/zena/tasks/$id" => 'data.dependencies', "/api/zena/tasks/$id/dependencies" => 'data'] as $url => $at) {
            $res = $this->callAs($this->pm, 'GET', $url);
            $this->assertSame([(string) $this->sibling->id], $this->dependencyIds($res, $at), $url);
            $this->assertStringNotContainsString('ZTKIN', (string) $res->getContent());
        }
        $this->assertSame($all, $this->dependencyIds($this->callAs($this->owner, 'GET', "/api/zena/tasks/$id")));

        $next = $this->task('Zt việc sau', $this->project);
        $expected = [(string) $this->sibling->id, (string) $next->id];
        sort($expected);
        $res = $this->callAs($this->pm, 'POST', "/api/zena/tasks/$id/dependencies", ['dependency_id' => (string) $next->id]);
        $this->assertSame($expected, $this->dependencyIds($res));
        $res = $this->deleteLink($this->pm, $id, (string) $next->id);
        $this->assertSame([(string) $this->sibling->id], $this->dependencyIds($res));
        // The link to the hidden task is left out of the answers, not removed.
        $this->assertDatabaseHas('task_dependencies', ['task_id' => $id, 'dependency_id' => (string) $this->closed->id]);
    }

    private function deleteLink(User $user, string $task, string $dependency): TestResponse
    {
        $this->app['auth']->forgetGuards();
        $this->actingAs($user, 'sanctum');

        return $this->withHeaders(['X-Tenant-ID' => (string) $user->tenant_id, 'Accept' => 'application/json'])
            ->deleteJson("/api/zena/tasks/$task/dependencies/$dependency", ['dependency_id' => $dependency]);
    }

    public function test_removing_a_dependency_does_not_tell_whether_a_task_exists(): void
    {
        foreach ([false, true] as $linked) {
            if ($linked) {
                $this->depends($this->mine, $this->closed);
            }
            $this->assertLikeMissing('dependency', 422, fn (User $user, string $id) => $this->deleteLink($user, (string) $this->mine->id, $id));
            $this->assertLikeMissing('task', 404, fn (User $user, string $id) => $this->deleteLink($user, $id, (string) $this->sibling->id));
        }
        // A visible task that is no dependency keeps its answer.
        $this->deleteLink($this->pm, (string) $this->mine->id, (string) $this->sibling->id)->assertStatus(400);
    }

    public function test_the_assignment_count_leaves_out_hidden_tasks(): void
    {
        $outsider = $this->persona($this->company, ['Project Member']);
        foreach ([$this->mine, $this->sibling, $this->closed] as $task) {
            TaskAssignment::factory()->create([
                'task_id' => (string) $task->id, 'tenant_id' => (string) $this->company->id, 'user_id' => (string) $this->member->id,
                'assigned_by' => (string) $this->owner->id, 'role' => 'reviewer', 'split_percent' => 10,
            ]);
        }
        foreach (['/api/dashboard', '/api/v1/dashboard'] as $base) {
            foreach ([[$this->pm, 2], [$this->member, 2], [$outsider, 0], [$this->owner, 3]] as [$user, $count]) {
                $res = $this->callAs($user, 'GET', "$base/users/{$this->member->id}/assignments/stats")->assertOk();
                $this->assertSame($count, $res->json('data.total_assignments'), $base);
            }
        }
    }

    public function test_the_v1_project_answers_leave_out_hidden_projects_and_tasks(): void
    {
        $names = static fn (TestResponse $res, string $at): array => collect($res->assertOk()->json($at))->pluck('name')->sort()->values()->all();
        $assignee = $this->persona($this->company, ['Project Member']);
        $this->task('Zt việc giao', $this->hidden)->forceFill(['assigned_to' => (string) $assignee->id])->save();
        $trashed = $this->makeProject($this->company, 'Dự án đã xoá Zt', ['code' => 'ZT-4']);
        DB::table('projects')->where('id', $trashed->id)->update(['deleted_at' => now()]);

        // A row stamped with another company inside a visible project stays out as well.
        DB::table('tasks')->where('id', $this->task('ZTKIN lạc công ty', $this->project)->id)->update(['tenant_id' => (string) $this->foreign->tenant_id]);

        $list = '/api/v1/projects?per_page=100';
        foreach ([[$this->pm, ['Dự án Zt']], [$this->member, ['Dự án Zt']], [$assignee, []], [$this->owner, ['Dự án Zt', 'Dự án kín Zt']]] as [$user, $projects]) {
            $res = $this->callAs($user, 'GET', $list);
            sort($projects);
            $this->assertSame($projects, $names($res, 'data.projects'));
            $this->assertSame(count($projects), $res->json('data.pagination.total'));
            $user === $this->owner
                ? $res->assertSee('ZTKIN')
                : $this->assertStringNotContainsString('ZTKIN', (string) $res->getContent());
        }
        $this->assertSame(['Zt việc cạnh', 'Zt việc mở'], $names($this->callAs($this->pm, 'GET', $list), 'data.projects.0.tasks'));

        // One project by its id: only who may see the project (S0.29, Owner "Chọn Giới hạn"), with the tasks the reader may see.
        $one = '/api/v1/projects/';
        $this->assertSame(['Zt việc cạnh', 'Zt việc mở'], $names($this->callAs($this->member, 'GET', $one . $this->project->id), 'data.project.tasks'));
        foreach ([$this->pm, $assignee] as $user) {
            $this->assertStringNotContainsString('ZTKIN', (string) $this->callAs($user, 'GET', $one . $this->hidden->id)->assertNotFound()->getContent());
        }
        $this->assertSame(['ZTKIN việc', 'Zt việc giao'], $names($this->callAs($this->owner, 'GET', $one . $this->hidden->id), 'data.project.tasks'));

        // So does the answer after a change.
        $extra = Role::query()->create(['name' => 'Zt project update', 'scope' => 'system', 'tenant_id' => (string) $this->company->id]);
        $extra->permissions()->sync(Permission::query()->where('code', 'project.update')->pluck('id')->all());
        $editor = $this->persona($this->company, ['Project Member', 'Zt project update']);
        $change = fn (Project $project): TestResponse => $this->callAs($editor, 'PATCH', $one . $project->id, ['description' => 'zt']);
        $this->assertStringNotContainsString('ZTKIN', (string) $change($this->hidden)->assertNotFound()->getContent()); // S0.29 "Giới hạn sửa"
        $this->joinProject($this->project, $editor);
        $this->assertSame(['Zt việc cạnh', 'Zt việc mở'], $names($change($this->project), 'data.project.tasks'));
    }
}
