<?php

declare(strict_types=1);

namespace Tests\Feature\Recovery;

use App\Http\Middleware\VerifyCsrfToken;
use App\Models\Project;
use App\Models\Task;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\Group;
use Src\RBAC\Models\Role;
use Tests\TestCase;
use Tests\Traits\RecoveryTenantFixtures;

/**
 * OWN-2026-024 DOC-TASK-1 (owner 2026-12-08: "Đồng ý đề xuất"; backlog S2.5).
 *
 * The web document form can link a new document to one task of the chosen project, through the existing S2.2 link contract
 * (documents.linked_entity_type = task, linked_entity_id = the task's exact stored id); the link is audited. The task must be
 * a task of the same company and the same project — anything else is refused and nothing is stored. The task page lists the
 * documents linked to it; default rule: whoever can see the task can see its documents. No new permission or grant.
 */
#[Group('uat-recovery-15')]
class UatRecovery15DocTask1TaskDocumentsTest extends TestCase
{
    use RefreshDatabase;
    use RecoveryTenantFixtures;

    private const FIXTURE = 'tests/Fixtures/uploads/pilot-drawing-macos.pdf';

    private Tenant $a;

    private Tenant $b;

    private User $pm;

    private User $staff;

    private Project $project;

    private Project $other;

    private Task $task;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        $this->withoutMiddleware(VerifyCsrfToken::class);
        Artisan::call('production:rbac');
        Cache::flush();
        $this->a = Tenant::factory()->create();
        $this->b = Tenant::factory()->create();
        $this->pm = $this->persona($this->a, ['Project Manager']);
        $this->staff = $this->persona($this->a, ['Project Member']);
        $this->project = $this->makeProject($this->a, 'Nhà phố Quận 7', ['pm_id' => (string) $this->pm->id]);
        $this->other = $this->makeProject($this->a, 'Văn phòng Thủ Đức', ['pm_id' => (string) $this->pm->id]);
        $this->task = $this->task($this->project, 'Lắp trần thạch cao tầng 1');
    }

    private function task(Project $project, string $title): Task
    {
        return Task::factory()->create([
            'tenant_id' => $project->tenant_id, 'project_id' => $project->id, 'title' => $title, 'name' => $title,
            'status' => 'pending', 'created_by' => $this->pm->id,
        ]);
    }

    /** @param array<string, string> $extra */
    private function upload(User $actor, string $title, array $extra = []): TestResponse
    {
        $file = new UploadedFile(base_path(self::FIXTURE), 'tran-tang-1.pdf', 'application/pdf', null, true);

        return $this->actingAs($actor)->post('/app/documents', $extra + [
            'title' => $title, 'project_id' => (string) $this->project->id, 'document_type' => 'drawing', 'file' => $file,
        ]);
    }

    private function errors(): array
    {
        return session('errors')?->getBag('default')->toArray() ?? [];
    }

    private function linkAudits(): int
    {
        return DB::table('audit_logs')->where('action', 'document.task.linked')->count();
    }

    private function caseVariant(string $id): string
    {
        return strtolower($id) !== $id ? strtolower($id) : strtoupper($id);
    }

    public function test_a_document_uploaded_for_a_task_is_linked_to_it_and_audited(): void
    {
        $res = $this->upload($this->pm, 'Bản vẽ trần tầng 1', ['task_id' => (string) $this->task->id]);

        $this->assertSame(302, $res->getStatusCode());
        $this->assertSame([], $this->errors());
        $doc = DB::table('documents')->where('title', 'Bản vẽ trần tầng 1')->sole();
        $this->assertSame('task', (string) $doc->linked_entity_type);
        $this->assertSame((string) $this->task->id, (string) $doc->linked_entity_id);
        $this->assertSame((string) $this->project->id, (string) $doc->project_id);
        $audit = DB::table('audit_logs')->where('action', 'document.task.linked')->sole();
        $this->assertSame((string) $this->pm->id, (string) $audit->user_id);
        $this->assertSame((string) $this->a->id, (string) $audit->tenant_id);
        $this->assertSame((string) $doc->id, (string) $audit->entity_id);
        $this->assertSame((string) $this->task->id, (string) json_decode((string) $audit->new_data, true)['task_id']);
    }

    public function test_without_a_task_the_upload_is_unchanged(): void
    {
        $this->upload($this->pm, 'Hợp đồng thi công', ['task_id' => '']);

        $doc = DB::table('documents')->where('title', 'Hợp đồng thi công')->sole();
        $this->assertNull($doc->linked_entity_type);
        $this->assertNull($doc->linked_entity_id);
        $this->assertSame(0, $this->linkAudits());
    }

    public function test_a_task_outside_the_company_or_the_project_is_refused_and_nothing_is_stored(): void
    {
        $projectB = $this->makeProject($this->b, 'Dự án công ty B', []);
        $cases = [
            'task of another project' => (string) $this->task($this->other, 'Việc dự án khác')->id,
            'task of another company' => (string) $this->task($projectB, 'Việc công ty B')->id,
            'case-changed id' => $this->caseVariant((string) $this->task->id),
            'unknown id' => (string) Str::ulid(),
        ];
        foreach ($cases as $label => $taskId) {
            $res = $this->upload($this->pm, 'Từ chối: ' . $label, ['task_id' => $taskId]);

            $this->assertSame(302, $res->getStatusCode(), $label);
            $this->assertArrayHasKey('task_id', $this->errors(), $label);
            $this->assertSame(0, DB::table('documents')->where('title', 'Từ chối: ' . $label)->count(), "{$label}: nothing stored");
        }
        $this->assertSame(0, DB::table('documents')->count());
        $this->assertSame([], Storage::disk('local')->allFiles(), 'no file is kept');
        $this->assertSame(0, $this->linkAudits());
    }

    public function test_a_revoked_document_create_refuses_the_linked_upload(): void
    {
        DB::table('role_permission_revocations')->insert([
            'id' => (string) Str::ulid(),
            'role_id' => (string) Role::query()->where('name', 'Project Manager')->value('id'),
            'permission_id' => (string) DB::table('permissions')->where('name', 'document.create')->value('id'),
            'permission_code' => 'document.create', 'tenant_id' => null, 'revoked_by_actor' => 'test',
            'reason' => 'UAT 15 revoked-permission case', 'revoked_at' => now(),
        ]);
        Cache::flush();

        $this->upload($this->pm, 'Bị thu hồi', ['task_id' => (string) $this->task->id]);

        $this->assertSame(0, DB::table('documents')->count());
        $this->assertSame(0, $this->linkAudits());
    }

    public function test_the_task_page_lists_its_documents_for_whoever_can_see_the_task(): void
    {
        $this->addParticipant($this->project, $this->staff); // OWN-2026-024 S0.27: the task page opens for who may see the task
        $this->upload($this->pm, 'Bản vẽ trần tầng 1', ['task_id' => (string) $this->task->id]);
        $this->upload($this->pm, 'Bản vẽ việc khác', ['task_id' => (string) $this->task($this->project, 'Sơn tường')->id]);
        $this->upload($this->pm, 'Tài liệu chung dự án');

        foreach ([$this->pm, $this->staff] as $viewer) {
            $page = $this->actingAs($viewer)->get('/app/tasks/' . $this->task->id);

            $page->assertOk();
            $page->assertSee('data-task-documents', false);
            $page->assertSee('Bản vẽ trần tầng 1');
            $page->assertDontSee('Bản vẽ việc khác');
            $page->assertDontSee('Tài liệu chung dự án');
        }

        // Another company never reaches the task page, so never its documents.
        $ownerB = $this->persona($this->b, ['super_admin']);
        $foreign = $this->actingAs($ownerB)->get('/app/tasks/' . $this->task->id);
        $this->assertNotSame(200, $foreign->getStatusCode());
        $this->assertStringNotContainsString('Bản vẽ trần tầng 1', (string) $foreign->getContent());
    }

    public function test_the_task_page_offers_an_upload_for_this_task_and_the_form_preselects_it(): void
    {
        $page = $this->actingAs($this->pm)->get('/app/tasks/' . $this->task->id);
        $page->assertSee('/app/documents/create?project_id=' . $this->project->id . '&amp;task_id=' . $this->task->id, false);

        $foreignTask = $this->task($this->makeProject($this->b, 'Dự án công ty B', []), 'Việc công ty B');
        $form = $this->actingAs($this->pm)->get('/app/documents/create?project_id=' . $this->project->id . '&task_id=' . $this->task->id);

        $form->assertOk();
        $form->assertSee('name="task_id"', false);
        $form->assertSee('value="' . $this->task->id . '" selected', false);
        $form->assertDontSee('Việc công ty B');
        $this->assertNotNull($foreignTask);
    }
}
