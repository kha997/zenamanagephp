<?php

declare(strict_types=1);

namespace Tests\Feature\Recovery;

use App\Enums\DocumentDecision;
use App\Models\Document;
use App\Models\Project;
use App\Models\Task;
use App\Models\Tenant;
use App\Models\User;
use App\Services\DocumentLifecycleService;
use App\Services\DocumentWorkflowService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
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
 * OWN-2026-024 S0.15 (Owner instruction 2026-12-17, relayed: "Làm tiếp việc còn mở").
 *
 * Acting on a document by its address (edit, delete, link, unlink, submit, approve or reject, publish, archive, reopen,
 * reactivate, set the approver, add a version) follows the same rule as opening it (S0.13, VisibleRecordScope::document):
 * a document the user may not open is answered exactly like a missing one and is not changed. The Owner (canonical Owner
 * authority) still acts on any document of its company. No grant: the permission each route needs is unchanged.
 */
#[Group('uat-recovery-17')]
class UatRecovery17pS15DocumentActByIdTest extends TestCase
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
        Storage::fake('local');
        $this->a = Tenant::factory()->create();
        $b = Tenant::factory()->create();
        $this->owner = $this->persona($this->a, ['super_admin']);
        $this->pm = $this->persona($this->a, ['Project Manager']);
        $this->projects['Chung'] = $this->makeProject($this->a, 'Dự án Chung Zp', ['pm_id' => (string) $this->pm->id, 'code' => 'ZP-CHUNG']);
        $this->projects['Riêng'] = $this->makeProject($this->a, 'Dự án Riêng Zp', ['code' => 'ZP-RIENG']);
        $this->projects['Công ty B'] = $this->makeProject($b, 'Dự án Công ty B Zp', ['code' => 'ZP-B']);
        // A test-owned role holding every code these routes need, so the test shows the visibility rule, not a missing permission.
        $this->grant($this->pm, ['document.view', 'document.update', 'document.approve', 'project.view']);
    }

    /** @param list<string> $codes */
    private function grant(User $u, array $codes): void
    {
        $roleId = (string) Str::ulid();
        DB::table('roles')->insert(['id' => $roleId, 'name' => 'S15 test actor ' . Str::random(6), 'scope' => 'system', 'is_active' => true, 'created_at' => now(), 'updated_at' => now()]);
        foreach ($codes as $code) {
            $permissionId = DB::table('permissions')->where('name', $code)->value('id');
            $this->assertNotNull($permissionId, "permission $code exists");
            DB::table('role_permissions')->insert([
                'role_id' => $roleId, 'permission_id' => (string) $permissionId, 'created_at' => now(), 'updated_at' => now(),
            ]);
        }
        DB::table('user_roles')->insert(['user_id' => (string) $u->id, 'role_id' => $roleId, 'created_at' => now(), 'updated_at' => now()]);
        Cache::flush();
    }

    private function api(User $u): self
    {
        $this->flushHeaders();
        Sanctum::actingAs($u);
        $this->actingAs($u, 'api');

        return $this->withHeaders(['X-Tenant-ID' => (string) $u->tenant_id, 'Accept' => 'application/json']);
    }

    /** A web form post with a valid session CSRF token, without the API's JSON headers. */
    private function web(User $u, string $uri, array $data = [], bool $json = false): TestResponse
    {
        $this->flushHeaders();
        if ($json) {
            $this->withHeaders(['Accept' => 'application/json']);
        }

        return $this->actingAs($u)->withSession(['_token' => 'uat-s15'])->from('/app/documents')->post($uri, $data + ['_token' => 'uat-s15']);
    }

    private function pdf(): UploadedFile
    {
        return UploadedFile::fake()->createWithContent('zp.pdf', '%PDF-1.4 zp ' . Str::random(32));
    }

    /** A real document with a current version, created by the Owner through the web form, then moved to $state through the services. */
    private function document(string $key, string $state = 'draft'): string
    {
        $title = 'Zp tài liệu ' . $key . ' ' . Str::random(8);
        $this->web($this->owner, '/app/documents', [
            'title' => $title, 'project_id' => (string) $this->projects[$key]->id, 'document_type' => 'drawing', 'file' => $this->pdf(),
        ])->assertStatus(302);
        $doc = Document::withoutGlobalScopes()->where('title', $title)->firstOrFail();
        $tenantId = (string) $doc->tenant_id;
        $id = (string) $doc->id;
        $by = (string) $this->owner->id;
        $workflow = app(DocumentWorkflowService::class);
        $lifecycle = app(DocumentLifecycleService::class);

        match ($state) {
            'draft' => null,
            'submitted' => $workflow->submit($tenantId, $id, $by),
            'rejected' => [$workflow->submit($tenantId, $id, $by), $workflow->decide($tenantId, $id, $by, DocumentDecision::REJECTED, 'Zp thiếu')],
            'published' => $lifecycle->publish($tenantId, $id, $by),
            'archived' => [$lifecycle->publish($tenantId, $id, $by), $lifecycle->archive($tenantId, $id, $by)],
            'with-approver' => Document::withoutGlobalScopes()->whereKey($id)->update(['approver_id' => (string) $this->owner->id]),
            'linked' => Document::withoutGlobalScopes()->whereKey($id)->update(['linked_entity_type' => Document::ENTITY_TYPE_TASK, 'linked_entity_id' => $this->task($key)]),
        };

        return $id;
    }

    private function keyOf(string $documentId): string
    {
        $projectId = (string) DB::table('documents')->where('id', $documentId)->value('project_id');
        foreach ($this->projects as $key => $project) {
            if ((string) $project->id === $projectId) {
                return $key;
            }
        }

        return 'Chung';
    }

    private function task(string $key): string
    {
        $project = $this->projects[$key];

        return (string) Task::factory()->create([
            'tenant_id' => $project->tenant_id, 'project_id' => $project->id, 'name' => "Zp việc $key", 'title' => "Zp việc $key",
            'status' => 'pending', 'progress_percent' => 0, 'assigned_to' => null, 'assignee_id' => null,
        ])->id;
    }

    /** The document row and how many versions, approval events and files it has; compared before and after. */
    private function row(string $id): array
    {
        $row = (array) DB::table('documents')->where('id', $id)->first();
        unset($row['updated_at']);

        return [
            $row,
            DB::table('document_versions')->where('document_id', $id)->count(),
            DB::table('document_approval_events')->where('document_id', $id)->count(),
            count(Storage::disk(config('filesystems.default', 'local'))->allFiles()),
        ];
    }

    /** Status and body with per-request ids and the requested id masked, so "hidden" and "missing" can be compared. */
    private function shape(TestResponse $res, string $requestedId): array
    {
        $body = str_replace($requestedId, '{ID}', (string) $res->getContent());
        $json = json_decode($body, true);
        if (is_array($json)) {
            array_walk_recursive($json, static function (&$value, $key): void {
                if (in_array($key, ['id', 'request_id', 'trace_id', 'timestamp', 'correlation_id', 'error_id'], true)) {
                    $value = '{X}';
                }
            });
            $body = $json;
        }

        return [$res->getStatusCode(), $body];
    }

    /**
     * $act(User, id) on a hidden document must answer exactly like a missing one and leave it unchanged; the same action by the
     * PM on a document it may see (when $pmControl) and by the Owner on the hidden one must change it.
     *
     * @param callable(User, string): TestResponse $act
     */
    private function assertActs(string $label, callable $act, string $state, bool $pmControl = true): void
    {
        $missing = (string) Str::ulid();
        $hidden = $this->document('Riêng', $state);
        $foreign = (string) Document::factory()->create([
            'tenant_id' => (string) $this->projects['Công ty B']->tenant_id, 'project_id' => (string) $this->projects['Công ty B']->id,
            'uploaded_by' => null, 'approver_id' => null, 'name' => 'Zp tài liệu Công ty B',
        ])->id;
        $before = $this->row($hidden);

        // The whole answer is compared, with debug off and on. With debug on, an error answer carries a stack trace, which names
        // the test line that made the request: all three requests are made from the one line below, so their traces can match
        // in full only if the hidden and foreign documents take the same path as the missing one.
        $debug = config('app.debug');
        foreach ([false, true] as $on) {
            config(['app.debug' => $on]);
            $shapes = [];
            foreach (['missing' => $missing, 'hidden' => $hidden, 'foreign' => $foreign] as $which => $id) {
                $shapes[$which] = $this->shape($act($this->pm, $id), $id);
            }
            $mode = $on ? 'debug on' : 'debug off';
            $this->assertSame($shapes['missing'], $shapes['hidden'], "$label ($mode): hidden answered like missing");
            $this->assertSame($shapes['missing'], $shapes['foreign'], "$label ($mode): another company's document answered like missing");
        }
        config(['app.debug' => $debug]);
        $this->assertSame($before, $this->row($hidden), "$label: the hidden document is not changed");

        if ($pmControl) {
            $visible = $this->document('Chung', $state);
            $before = $this->row($visible);
            $ok = $act($this->pm, $visible);
            $this->assertTrue($ok->isSuccessful() || $ok->isRedirection(), "$label: PM acts on a document it may see: " . $ok->getStatusCode() . ' ' . substr((string) $ok->getContent(), 0, 300));
            $this->assertNotSame($before, $this->row($visible), "$label: control, the visible document changes");
        }

        $ownerOn = $this->document('Riêng', $state);
        $before = $this->row($ownerOn);
        $ok = $act($this->owner, $ownerOn);
        $this->assertTrue($ok->isSuccessful() || $ok->isRedirection(), "$label: the Owner acts on any document of its company: " . $ok->getStatusCode() . ' ' . substr((string) $ok->getContent(), 0, 300));
        $this->assertNotSame($before, $this->row($ownerOn), "$label: the Owner's action changes it");
    }

    public function test_zena_document_api_acts_only_on_a_document_the_user_may_open(): void
    {
        $actions = [
            'zena update' => [fn (User $u, string $id) => $this->api($u)->putJson("/api/zena/documents/$id", ['title' => 'Zp sửa ' . Str::random(4)]), 'draft'],
            // The task is in the document's own project (a link may not cross projects), or in Chung for a missing document.
            'zena link' => [fn (User $u, string $id) => $this->api($u)->postJson("/api/zena/documents/$id/link", ['linked_entity_type' => Document::ENTITY_TYPE_TASK, 'linked_entity_id' => $this->task($this->keyOf($id))]), 'draft'],
            'zena unlink' => [fn (User $u, string $id) => $this->api($u)->deleteJson("/api/zena/documents/$id/link"), 'linked'],
            'zena submit' => [fn (User $u, string $id) => $this->api($u)->postJson("/api/zena/documents/$id/submit"), 'draft'],
            'zena decision' => [fn (User $u, string $id) => $this->api($u)->postJson("/api/zena/documents/$id/decision", ['decision' => DocumentDecision::APPROVED->value]), 'submitted'],
            'zena publish' => [fn (User $u, string $id) => $this->api($u)->postJson("/api/zena/documents/$id/publish"), 'draft'],
            'zena archive' => [fn (User $u, string $id) => $this->api($u)->postJson("/api/zena/documents/$id/archive"), 'published'],
            'zena reopen' => [fn (User $u, string $id) => $this->api($u)->postJson("/api/zena/documents/$id/reopen"), 'rejected'],
            'zena reactivate' => [fn (User $u, string $id) => $this->api($u)->postJson("/api/zena/documents/$id/reactivate"), 'archived'],
            'zena approver' => [fn (User $u, string $id) => $this->api($u)->postJson("/api/zena/documents/$id/approver", ['approver_id' => null]), 'with-approver'],
            'zena versions' => [fn (User $u, string $id) => $this->api($u)->post("/api/zena/documents/$id/versions", ['file' => $this->pdf(), 'change_notes' => 'Zp']), 'draft'],
            // Deleting needs Owner authority (DocumentPolicy::delete); the PM is refused on any document, so only hidden vs missing and the Owner are shown.
            'zena delete' => [fn (User $u, string $id) => $this->api($u)->deleteJson("/api/zena/documents/$id"), 'draft', false],
        ];
        foreach ($actions as $label => $spec) {
            $this->assertActs($label, $spec[0], $spec[1], $spec[2] ?? true);
        }
    }

    public function test_linking_a_visible_document_still_works_for_the_pm(): void
    {
        $visible = $this->document('Chung');
        $task = $this->task('Chung');
        $this->api($this->pm)->postJson("/api/zena/documents/$visible/link", ['linked_entity_type' => Document::ENTITY_TYPE_TASK, 'linked_entity_id' => $task])->assertOk();
        $this->assertSame($task, (string) DB::table('documents')->where('id', $visible)->value('linked_entity_id'));
    }

    public function test_legacy_document_api_acts_only_on_a_document_the_user_may_open(): void
    {
        // api/documents/*, api/v1/documents/* and api/documents-simple/* sit behind the legacy role-name `rbac` gate, which rejects the canonical PM
        // (register Part 11). A user with a legacy users.role value passes it; that is the path that reaches these actions.
        DB::table('users')->where('id', (string) $this->pm->id)->update(['role' => 'project_manager']);
        $this->pm->refresh();
        Cache::flush();
        $actions = [
            'documents update' => [fn (User $u, string $id) => $this->api($u)->putJson("/api/documents/$id", ['title' => 'Zp sửa ' . Str::random(4)]), 'draft'],
            'documents patch' => [fn (User $u, string $id) => $this->api($u)->patchJson("/api/documents/$id", ['title' => 'Zp sửa ' . Str::random(4)]), 'draft'],
            'documents publish' => [fn (User $u, string $id) => $this->api($u)->postJson("/api/documents/$id/publish"), 'draft'],
            'documents archive' => [fn (User $u, string $id) => $this->api($u)->postJson("/api/documents/$id/archive"), 'published'],
            'documents reopen' => [fn (User $u, string $id) => $this->api($u)->postJson("/api/documents/$id/reopen"), 'rejected'],
            'documents reactivate' => [fn (User $u, string $id) => $this->api($u)->postJson("/api/documents/$id/reactivate"), 'archived'],
            'documents versions' => [fn (User $u, string $id) => $this->api($u)->post("/api/documents/$id/versions", ['file' => $this->pdf()]), 'draft'],
            'documents delete' => [fn (User $u, string $id) => $this->api($u)->deleteJson("/api/documents/$id"), 'draft'],
            'v1 update' => [fn (User $u, string $id) => $this->api($u)->putJson("/api/v1/documents/$id", ['title' => 'Zp sửa ' . Str::random(4)]), 'draft'],
            'v1 patch' => [fn (User $u, string $id) => $this->api($u)->patchJson("/api/v1/documents/$id", ['title' => 'Zp sửa ' . Str::random(4)]), 'draft'],
            'v1 versions' => [fn (User $u, string $id) => $this->api($u)->post("/api/v1/documents/$id/versions", ['file' => $this->pdf()]), 'draft'],
            'v1 delete' => [fn (User $u, string $id) => $this->api($u)->deleteJson("/api/v1/documents/$id"), 'draft'],
            'documents-simple update' => [fn (User $u, string $id) => $this->api($u)->putJson("/api/documents-simple/$id", ['title' => 'Zp sửa ' . Str::random(4)]), 'draft'],
            'documents-simple delete' => [fn (User $u, string $id) => $this->api($u)->deleteJson("/api/documents-simple/$id"), 'draft'],
        ];
        foreach ($actions as $label => [$act, $state]) {
            $this->assertActs($label, $act, $state, !str_ends_with($label, 'delete'));
        }
    }

    public function test_web_document_workflow_acts_only_on_a_document_the_user_may_open(): void
    {
        $actions = [
            'web submit' => [fn (User $u, string $id, bool $j) => $this->web($u, "/app/documents/$id/submit", [], $j), 'draft'],
            'web approve' => [fn (User $u, string $id, bool $j) => $this->web($u, "/app/documents/$id/approve", ['decision_note' => 'Zp ok'], $j), 'submitted'],
            'web reject' => [fn (User $u, string $id, bool $j) => $this->web($u, "/app/documents/$id/reject", ['decision_note' => 'Zp thiếu'], $j), 'submitted'],
            'web publish' => [fn (User $u, string $id, bool $j) => $this->web($u, "/app/documents/$id/publish", [], $j), 'draft'],
            'web archive' => [fn (User $u, string $id, bool $j) => $this->web($u, "/app/documents/$id/archive", [], $j), 'published'],
            'web reopen' => [fn (User $u, string $id, bool $j) => $this->web($u, "/app/documents/$id/reopen", [], $j), 'rejected'],
            'web reactivate' => [fn (User $u, string $id, bool $j) => $this->web($u, "/app/documents/$id/reactivate", [], $j), 'archived'],
            'web approver' => [fn (User $u, string $id, bool $j) => $this->web($u, "/app/documents/$id/approver", ['approver_id' => ''], $j), 'with-approver'],
        ];
        foreach ($actions as $label => [$act, $state]) {
            $this->assertActs("$label (html)", fn (User $u, string $id) => $act($u, $id, false), $state);
            $this->assertActs("$label (json)", fn (User $u, string $id) => $act($u, $id, true), $state, false);
        }
    }

    public function test_the_approver_outside_the_project_still_decides(): void
    {
        // The designated approver may open the document (S0.9/S0.13), so it may also decide on it.
        $approver = $this->persona($this->a, ['Project Manager']);
        $this->grant($approver, ['document.view', 'document.approve']);
        $doc = $this->document('Riêng', 'submitted');
        Document::withoutGlobalScopes()->whereKey($doc)->update(['approver_id' => (string) $approver->id]);
        $this->api($approver)->postJson("/api/zena/documents/$doc/decision", ['decision' => DocumentDecision::APPROVED->value])->assertOk();
        $this->assertSame('approved', DB::table('documents')->where('id', $doc)->value('approval_status'));
    }
}
