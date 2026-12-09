<?php

declare(strict_types=1);

namespace Tests\Feature\Recovery;

use App\Models\Document;
use App\Models\Project;
use App\Models\Task;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use Tests\TestCase;
use Tests\Traits\RecoveryTenantFixtures;

/**
 * OWN-2026-024 DOC-TASK-1 follow-up (owner 2026-12-09: "Kiểm tra ngay").
 *
 * The legacy JSON sub-routes GET /app/tasks/{task}/documents and GET /app/tasks/{task}/history looked the task up by id
 * with no company filter, so a signed-in user of company B could read a task of company A (name, project, dates, status).
 * They now resolve the task exactly like the task page: same company, exact stored id; anything else is a plain 404.
 */
#[Group('uat-recovery-16')]
class UatRecovery16LegacyTaskSubroutesTenantTest extends TestCase
{
    use RefreshDatabase;
    use RecoveryTenantFixtures;

    private Tenant $a;

    private Tenant $b;

    private User $pmA;

    private User $pmB;

    private Task $taskA;

    protected function setUp(): void
    {
        parent::setUp();
        Artisan::call('production:rbac');
        Cache::flush();
        $this->a = Tenant::factory()->create();
        $this->b = Tenant::factory()->create();
        $this->pmA = $this->persona($this->a, ['Project Manager']);
        $this->pmB = $this->persona($this->b, ['Project Manager']);
        $project = $this->makeProject($this->a, 'Nhà phố Quận 7', ['pm_id' => (string) $this->pmA->id]);
        $this->taskA = Task::factory()->create([
            'tenant_id' => $this->a->id, 'project_id' => $project->id, 'title' => 'Việc bí mật công ty A',
            'name' => 'Việc bí mật công ty A', 'status' => 'pending', 'created_by' => $this->pmA->id,
        ]);
    }

    /** @return array<string, array{string}> */
    public static function subroutes(): array
    {
        return ['documents' => ['documents'], 'history' => ['history']];
    }

    #[DataProvider('subroutes')]
    public function test_a_user_of_another_company_cannot_read_the_task(string $sub): void
    {
        $res = $this->actingAs($this->pmB)->getJson('/app/tasks/' . $this->taskA->id . '/' . $sub);

        $this->assertSame(404, $res->getStatusCode(), (string) $res->getContent());
        $this->assertStringNotContainsString('Việc bí mật công ty A', (string) $res->getContent());
        $this->assertStringNotContainsString((string) $this->taskA->project_id, (string) $res->getContent());
    }

    #[DataProvider('subroutes')]
    public function test_a_case_changed_or_unknown_id_is_not_found(string $sub): void
    {
        $id = (string) $this->taskA->id;
        $variant = strtolower($id) !== $id ? strtolower($id) : strtoupper($id);
        foreach ([$variant, '01JZZZZZZZZZZZZZZZZZZZZZZZ'] as $probe) {
            $res = $this->actingAs($this->pmA)->getJson('/app/tasks/' . $probe . '/' . $sub);
            $this->assertSame(404, $res->getStatusCode(), $probe . ' ' . $res->getContent());
            $this->assertStringNotContainsString('Việc bí mật công ty A', (string) $res->getContent());
        }
    }

    #[DataProvider('subroutes')]
    public function test_the_same_company_still_reads_the_task(string $sub): void
    {
        $res = $this->actingAs($this->pmA)->getJson('/app/tasks/' . $this->taskA->id . '/' . $sub);

        $this->assertSame(200, $res->getStatusCode(), (string) $res->getContent());
        $this->assertSame((string) $this->taskA->id, (string) $res->json('data.task.id'));
    }

    public function test_the_documents_route_lists_only_this_tasks_documents(): void
    {
        $other = Task::factory()->create([
            'tenant_id' => $this->a->id, 'project_id' => $this->taskA->project_id, 'title' => 'Việc khác',
            'name' => 'Việc khác', 'status' => 'pending', 'created_by' => $this->pmA->id,
        ]);
        $link = fn (string $title, string $taskId, string $type = Document::ENTITY_TYPE_TASK) => Document::factory()->create([
            'tenant_id' => (string) $this->a->id, 'project_id' => (string) $this->taskA->project_id,
            'uploaded_by' => (string) $this->pmA->id, 'title' => $title,
            'linked_entity_type' => $type, 'linked_entity_id' => $taskId,
        ]);
        $mine = $link('Bản vẽ của việc này', (string) $this->taskA->id);
        $link('Bản vẽ việc khác', (string) $other->id);
        $link('Không phải liên kết công việc', (string) $this->taskA->id, 'project');

        $res = $this->actingAs($this->pmA)->getJson('/app/tasks/' . $this->taskA->id . '/documents');

        $this->assertSame(200, $res->getStatusCode(), (string) $res->getContent());
        $this->assertSame([(string) $mine->id], array_map('strval', array_column((array) $res->json('data.documents'), 'id')));
    }

    /**
     * Pre-existing L-2 (DOC-TASK-1 review): the API link stored the task id as typed. MySQL matches a case-changed ULID,
     * so the stored link could differ from the task's id and the task page would not list the document. It now stores the
     * task's own id; on a case-sensitive database the case-changed id is simply not found.
     */
    public function test_the_api_link_stores_the_tasks_own_id_never_the_typed_variant(): void
    {
        $doc = Document::factory()->create([
            'tenant_id' => (string) $this->a->id, 'project_id' => (string) $this->taskA->project_id,
            'uploaded_by' => (string) $this->pmA->id, 'created_by' => (string) $this->pmA->id,
        ]);
        $id = (string) $this->taskA->id;
        $variant = strtolower($id) !== $id ? strtolower($id) : strtoupper($id);
        Sanctum::actingAs($this->pmA);

        $res = $this->postJson('/api/zena/documents/' . $doc->id . '/link', [
            'linked_entity_type' => Document::ENTITY_TYPE_TASK, 'linked_entity_id' => $variant,
        ]);

        $stored = DB::table('documents')->where('id', $doc->id)->value('linked_entity_id');
        if ($res->getStatusCode() === 200) {
            $this->assertSame($id, (string) $stored);
            $this->assertSame($id, (string) $res->json('data.linked_entity_id'));
        } else {
            $this->assertSame(404, $res->getStatusCode(), (string) $res->getContent());
            $this->assertNull($stored);
        }
        $this->assertNotSame($variant, (string) $stored);
    }

    public function test_the_api_link_with_the_exact_id_still_works(): void
    {
        $doc = Document::factory()->create([
            'tenant_id' => (string) $this->a->id, 'project_id' => (string) $this->taskA->project_id,
            'uploaded_by' => (string) $this->pmA->id, 'created_by' => (string) $this->pmA->id,
        ]);
        Sanctum::actingAs($this->pmA);

        $res = $this->postJson('/api/zena/documents/' . $doc->id . '/link', [
            'linked_entity_type' => Document::ENTITY_TYPE_TASK, 'linked_entity_id' => (string) $this->taskA->id,
        ]);

        $this->assertSame(200, $res->getStatusCode(), (string) $res->getContent());
        $this->assertSame((string) $this->taskA->id, (string) DB::table('documents')->where('id', $doc->id)->value('linked_entity_id'));
    }
}
