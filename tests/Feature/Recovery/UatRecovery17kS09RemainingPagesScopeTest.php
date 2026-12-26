<?php

declare(strict_types=1);

namespace Tests\Feature\Recovery;

use App\Enums\DocumentApprovalStatus;
use App\Models\DesignItem;
use App\Models\Document;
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
use PHPUnit\Framework\Attributes\Group;
use Tests\TestCase;
use Tests\Traits\RecoveryTenantFixtures;

/**
 * OWN-2026-024 backlog S0.9 (Owner instruction 2026-12-15, relayed: "làm luôn cả 3 việc bạn vừa đề cập"): the S0.5 rule on
 * the remaining pages that listed other projects' data to non-Owners. The Owner (canonical Owner authority) sees every
 * project of its company; everyone else only the projects it leads or takes part in (DashboardProjectScope), plus its own
 * work where a page lists work: design items assigned to it (as Workload, S0.6), documents it uploaded or must approve.
 * Another company never appears. No grant.
 */
#[Group('uat-recovery-17')]
class UatRecovery17kS09RemainingPagesScopeTest extends TestCase
{
    use RefreshDatabase;
    use RecoveryTenantFixtures;

    private Tenant $a;

    private Tenant $b;

    private User $owner;

    private User $pm;

    private User $member;

    /** A Project Manager (holds document.approve and change-request.create) who leads and takes part in no project. */
    private User $idlePm;

    /** @var array<string, Project> */
    private array $projects = [];

    protected function setUp(): void
    {
        parent::setUp();
        Artisan::call('production:rbac');
        Cache::flush();
        $this->a = Tenant::factory()->create();
        $this->b = Tenant::factory()->create();
        $this->owner = $this->persona($this->a, ['super_admin']);
        $this->pm = $this->persona($this->a, ['Project Manager']);
        $this->member = $this->persona($this->a, ['Project Member']);
        $this->idlePm = $this->persona($this->a, ['Project Manager']);
        $this->projects['Chung'] = $this->makeProject($this->a, 'Dự án Chung Zk', ['pm_id' => (string) $this->pm->id, 'code' => 'ZK-CHUNG']);
        $this->addParticipant($this->projects['Chung'], $this->member);
        $this->projects['Riêng'] = $this->makeProject($this->a, 'Dự án Riêng Zk', ['code' => 'ZK-RIENG']);
        $this->projects['Công ty B'] = $this->makeProject($this->b, 'Dự án Công ty B Zk', ['code' => 'ZK-B']);
    }

    private const PROJECT_NAMES = ['Dự án Chung Zk', 'Dự án Riêng Zk', 'Dự án Công ty B Zk'];

    private function page(User $u, string $uri): TestResponse
    {
        $res = $this->actingAs($u)->get($uri);
        $this->assertSame(200, $res->getStatusCode(), "$uri " . substr((string) $res->getContent(), 0, 200));

        return $res;
    }

    /**
     * @param list<string> $names
     * @return list<string>
     */
    private function shown(User $u, string $uri, array $names): array
    {
        $html = html_entity_decode((string) $this->page($u, $uri)->getContent(), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $seen = array_values(array_filter($names, static fn (string $n) => str_contains($html, $n)));
        sort($seen);

        return $seen;
    }

    /** @param list<string> $names */
    private function sorted(array $names): array
    {
        sort($names);

        return $names;
    }

    public function test_site_diaries_list_and_its_project_filter(): void
    {
        foreach ($this->projects as $key => $project) {
            DB::table('site_diaries')->insert([
                'id' => (string) Str::ulid(), 'tenant_id' => (string) $project->tenant_id, 'project_id' => (string) $project->id,
                'diary_number' => 'ZKD-' . strtoupper(substr(md5($key), 0, 6)), 'diary_date' => now()->toDateString(),
                'work_performed' => "Zk nhật ký $key", 'created_by' => (string) $this->owner->id, 'created_at' => now(), 'updated_at' => now(),
            ]);
        }
        $names = array_merge(['Zk nhật ký Chung', 'Zk nhật ký Riêng', 'Zk nhật ký Công ty B'], self::PROJECT_NAMES);

        foreach (['PM' => $this->pm, 'Member' => $this->member] as $label => $u) {
            $this->assertSame($this->sorted(['Zk nhật ký Chung', 'Dự án Chung Zk']), $this->shown($u, '/operator/site-diaries', $names), $label);
        }
        $this->assertSame([], $this->shown($this->idlePm, '/operator/site-diaries', $names), 'PM in no project');
        $this->assertSame(
            $this->sorted(['Zk nhật ký Chung', 'Zk nhật ký Riêng', 'Dự án Chung Zk', 'Dự án Riêng Zk']),
            $this->shown($this->owner, '/operator/site-diaries', $names),
            'Owner: whole company, never company B'
        );
        // Asking for a hidden project by filter shows none of its diaries.
        $diaries = ['Zk nhật ký Chung', 'Zk nhật ký Riêng', 'Zk nhật ký Công ty B'];
        $this->assertSame([], $this->shown($this->member, '/operator/site-diaries?project_id=' . $this->projects['Riêng']->id, $diaries));
    }

    public function test_design_items_board_follows_the_rule_plus_items_assigned_to_the_user(): void
    {
        foreach ($this->projects as $key => $project) {
            DesignItem::factory()->create([
                'tenant_id' => (string) $project->tenant_id, 'project_id' => (string) $project->id, 'name' => "Zk hạng mục $key",
                'review_status' => 'draft', 'created_by' => (string) $this->owner->id, 'assigned_to' => null,
            ]);
        }
        DesignItem::factory()->create([
            'tenant_id' => (string) $this->a->id, 'project_id' => (string) $this->projects['Riêng']->id, 'name' => 'Zk hạng mục giao tôi',
            'review_status' => 'draft', 'created_by' => (string) $this->owner->id, 'assigned_to' => (string) $this->member->id,
        ]);
        $names = ['Zk hạng mục Chung', 'Zk hạng mục Riêng', 'Zk hạng mục Công ty B', 'Zk hạng mục giao tôi'];

        $this->assertSame($this->sorted(['Zk hạng mục Chung', 'Zk hạng mục giao tôi']), $this->shown($this->member, '/operator/design-items', $names), 'Member: own project + assigned to it');
        $this->assertSame(['Zk hạng mục Chung'], $this->shown($this->pm, '/operator/design-items', $names), 'PM: own project');
        $this->assertSame([], $this->shown($this->idlePm, '/operator/design-items', $names), 'PM in no project');
        $this->assertSame(
            $this->sorted(['Zk hạng mục Chung', 'Zk hạng mục Riêng', 'Zk hạng mục giao tôi']),
            $this->shown($this->owner, '/operator/design-items', $names),
            'Owner: whole company, never company B'
        );
    }

    /** @return array<string, Document> */
    private function documents(): array
    {
        $docs = [];
        foreach ($this->projects as $key => $project) {
            $docs[$key] = Document::factory()->create([
                'tenant_id' => (string) $project->tenant_id, 'project_id' => (string) $project->id, 'uploaded_by' => (string) $this->owner->id,
                'name' => "Zk tài liệu $key", 'title' => "Zk tài liệu $key", 'approval_status' => DocumentApprovalStatus::AWAITING_APPROVAL->value,
                'approver_id' => null,
            ]);
        }
        // Own work in a project the user is not in: a document the Member uploaded, and one the idle PM was designated to approve.
        $docs['mine'] = Document::factory()->create([
            'tenant_id' => (string) $this->a->id, 'project_id' => (string) $this->projects['Riêng']->id, 'uploaded_by' => (string) $this->member->id,
            'name' => 'Zk tài liệu tôi tải', 'title' => 'Zk tài liệu tôi tải', 'approval_status' => DocumentApprovalStatus::AWAITING_APPROVAL->value,
            'approver_id' => null,
        ]);
        $docs['approve'] = Document::factory()->create([
            'tenant_id' => (string) $this->a->id, 'project_id' => (string) $this->projects['Riêng']->id, 'uploaded_by' => (string) $this->owner->id,
            'name' => 'Zk tài liệu tôi duyệt', 'title' => 'Zk tài liệu tôi duyệt', 'approval_status' => DocumentApprovalStatus::AWAITING_APPROVAL->value,
            'approver_id' => (string) $this->idlePm->id,
        ]);

        return $docs;
    }

    private const DOC_NAMES = ['Zk tài liệu Chung', 'Zk tài liệu Riêng', 'Zk tài liệu Công ty B', 'Zk tài liệu tôi tải', 'Zk tài liệu tôi duyệt'];

    public function test_documents_list_and_its_project_filter(): void
    {
        $this->documents();
        $names = array_merge(self::DOC_NAMES, self::PROJECT_NAMES);

        $this->assertSame(
            $this->sorted(['Zk tài liệu Chung', 'Zk tài liệu tôi tải', 'Dự án Chung Zk', 'Dự án Riêng Zk']),
            $this->shown($this->member, '/app/documents', $names),
            'Member: own project documents + its own upload (whose row names project Riêng); the filter lists only Chung'
        );
        $memberFilter = $this->shown($this->member, '/app/documents?project_id=' . $this->projects['Chung']->id, ['<option value="' . $this->projects['Riêng']->id . '"']);
        $this->assertSame([], $memberFilter, 'Member: project filter does not offer Riêng');
        $this->assertSame(
            $this->sorted(['Zk tài liệu tôi duyệt', 'Dự án Riêng Zk']),
            $this->shown($this->idlePm, '/app/documents', $names),
            'PM in no project: only the document it must approve'
        );
        $this->assertSame(
            $this->sorted(['Zk tài liệu Chung', 'Zk tài liệu Riêng', 'Zk tài liệu tôi tải', 'Zk tài liệu tôi duyệt', 'Dự án Chung Zk', 'Dự án Riêng Zk']),
            $this->shown($this->owner, '/app/documents', $names),
            'Owner: whole company, never company B'
        );
    }

    public function test_document_approvals_for_a_pm_in_no_project_and_for_the_project_pm(): void
    {
        $this->documents();
        $names = self::DOC_NAMES;

        $this->assertSame(['Zk tài liệu tôi duyệt'], $this->shown($this->idlePm, '/app/documents/approvals', $names), 'PM in no project: only its designated document');
        $this->assertSame(['Zk tài liệu Chung'], $this->shown($this->pm, '/app/documents/approvals', $names), 'PM: its own project');
        $this->assertSame(
            $this->sorted(['Zk tài liệu Chung', 'Zk tài liệu Riêng', 'Zk tài liệu tôi tải', 'Zk tài liệu tôi duyệt']),
            $this->shown($this->owner, '/app/documents/approvals', $names),
            'Owner: whole company'
        );
        $options = array_map(fn (Project $p) => '<option value="' . $p->id . '"', array_values($this->projects));
        $this->assertSame([], $this->shown($this->idlePm, '/app/documents/approvals', $options), 'PM in no project: project filter offers no project');
        $this->assertSame([$options[0]], $this->shown($this->pm, '/app/documents/approvals', $options), 'PM: project filter offers its own project only');
    }

    public function test_document_create_lists_only_visible_projects_and_their_tasks(): void
    {
        foreach ($this->projects as $key => $project) {
            Task::factory()->create([
                'tenant_id' => $project->tenant_id, 'project_id' => $project->id, 'name' => "Zk việc $key", 'title' => "Zk việc $key",
                'status' => 'pending', 'progress_percent' => 0, 'assigned_to' => null, 'assignee_id' => null,
            ]);
        }
        $names = array_merge(['Zk việc Chung', 'Zk việc Riêng', 'Zk việc Công ty B'], self::PROJECT_NAMES);

        $this->assertSame($this->sorted(['Zk việc Chung', 'Dự án Chung Zk']), $this->shown($this->member, '/app/documents/create', $names), 'Member');
        $this->assertSame(
            $this->sorted(['Zk việc Chung', 'Zk việc Riêng', 'Dự án Chung Zk', 'Dự án Riêng Zk']),
            $this->shown($this->owner, '/app/documents/create', $names),
            'Owner'
        );
    }

    public function test_task_create_and_change_request_create_list_only_visible_projects(): void
    {
        $this->assertSame(['Dự án Chung Zk'], $this->shown($this->pm, '/app/tasks/create', self::PROJECT_NAMES), 'PM: task create');
        $this->assertSame(['Dự án Chung Zk'], $this->shown($this->member, '/app/tasks/create', self::PROJECT_NAMES), 'Member: task create');
        $this->assertSame(['Dự án Chung Zk'], $this->shown($this->pm, '/operator/change-requests/create', self::PROJECT_NAMES), 'PM: CR create');
        $this->assertSame([], $this->shown($this->idlePm, '/operator/change-requests/create', self::PROJECT_NAMES), 'PM in no project: CR create');
        $this->assertSame([], $this->shown($this->idlePm, '/app/tasks/create', self::PROJECT_NAMES), 'PM in no project: task create');
        foreach (['/app/tasks/create', '/operator/change-requests/create'] as $uri) {
            $this->assertSame($this->sorted(['Dự án Chung Zk', 'Dự án Riêng Zk']), $this->shown($this->owner, $uri, self::PROJECT_NAMES), "Owner: $uri");
        }
    }
}
