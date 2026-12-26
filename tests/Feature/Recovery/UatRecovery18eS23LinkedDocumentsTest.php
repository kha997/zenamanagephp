<?php

declare(strict_types=1);

namespace Tests\Feature\Recovery;

use App\Models\ChangeRequest;
use App\Models\Document;
use App\Models\Project;
use App\Models\Submittal;
use App\Models\Tenant;
use App\Models\User;
use App\Support\VisibleRecordScope;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Group;
use Tests\TestCase;
use Tests\Traits\RecoveryTenantFixtures;

/**
 * OWN-2026-024 S0.23 (Owner, 2026-12-23, relayed: "Làm phần tài liệu").
 *
 * Documents shown inside a project (list and detail), a change request or a submittal are exactly those the API would open for
 * the user: `document.view` plus VisibleRecordScope (S0.13, S0.17). The record around them is answered as before. No grant.
 */
#[Group('uat-recovery-18')]
class UatRecovery18eS23LinkedDocumentsTest extends TestCase
{
    use RefreshDatabase;
    use RecoveryTenantFixtures;

    private const PROJECT_PAGES = ['/api/projects/', '/api/zena/projects/'];

    private const PROJECT_LISTS = ['/api/projects', '/api/zena/projects'];

    private User $owner;

    private User $pm;

    /** Takes part in Chung; was removed from Riêng. */
    private User $member;

    /** As $member, without document.view. */
    private User $noDocuments;

    /** @var array<string, Project> */
    private array $projects = [];

    protected function setUp(): void
    {
        parent::setUp();
        Artisan::call('production:rbac');
        Cache::flush();
        $a = Tenant::factory()->create();
        $b = Tenant::factory()->create();
        $this->owner = $this->persona($a, ['super_admin']);
        $this->pm = $this->persona($a, ['Project Manager']);
        $this->member = $this->persona($a, ['Project Member']);
        $this->noDocuments = $this->persona($a, ['Project Member']);
        $this->projects['Chung'] = $this->makeProject($a, 'Dự án Chung Ze', ['pm_id' => (string) $this->pm->id, 'code' => 'ZE-CHUNG']);
        $this->projects['Riêng'] = $this->makeProject($a, 'Dự án Riêng Ze', ['code' => 'ZE-RIENG']);
        $this->projects['Công ty B'] = $this->makeProject($b, 'Dự án Công ty B Ze', ['code' => 'ZE-B']);
        foreach ([$this->pm, $this->member, $this->noDocuments] as $user) {
            $this->addParticipant($this->projects['Chung'], $user);
            $this->addParticipant($this->projects['Riêng'], $user, removed: true);
        }
        // GET a project asks for a team row, also from the Owner (existed before, register Part 4a).
        $this->addParticipant($this->projects['Chung'], $this->owner);
        $this->addParticipant($this->projects['Riêng'], $this->owner);
        // The route codes, so an empty document list shows the document rule and not a refused page.
        $this->grant('zt_linked_pages', ['project.view', 'change-request.view', 'submittal.view'], [$this->owner, $this->pm, $this->member, $this->noDocuments]);
        $this->grant('zt_linked_documents', ['document.view'], [$this->pm, $this->member]);
    }

    /**
     * @param list<string> $codes
     * @param list<User> $users
     */
    private function grant(string $role, array $codes, array $users): void
    {
        $roleId = (string) Str::ulid();
        DB::table('roles')->insert(['id' => $roleId, 'name' => $role, 'scope' => 'system', 'is_active' => true, 'created_at' => now(), 'updated_at' => now()]);
        foreach ($codes as $code) {
            $permissionId = (string) DB::table('permissions')->where('code', $code)->value('id');
            $this->assertNotSame('', $permissionId, "permission $code exists");
            DB::table('role_permissions')->insert(['role_id' => $roleId, 'permission_id' => $permissionId, 'created_at' => now(), 'updated_at' => now()]);
        }
        foreach ($users as $user) {
            DB::table('user_roles')->insert(['user_id' => (string) $user->id, 'role_id' => $roleId, 'created_at' => now(), 'updated_at' => now()]);
        }
        Cache::flush();
    }

    /** @param array<string, mixed> $attributes */
    private function document(string $key, string $title, array $attributes = []): string
    {
        return (string) Document::factory()->create($attributes + [
            'tenant_id' => (string) $this->projects[$key]->tenant_id, 'project_id' => (string) $this->projects[$key]->id,
            'uploaded_by' => (string) $this->owner->id, 'approver_id' => null, 'name' => $title, 'title' => $title,
        ])->id;
    }

    /**
     * A deleted document opens for nobody (404), so it is shown to nobody.
     *
     * @param array<string, mixed> $attributes
     */
    private function deletedDocument(string $key, array $attributes = []): string
    {
        $id = $this->document($key, 'Ze đã xóa', $attributes);
        Document::query()->withoutGlobalScopes()->findOrFail($id)->delete();
        $this->assertSoftDeleted('documents', ['id' => $id]);

        return $id;
    }

    private function changeRequest(string $key): string
    {
        return (string) ChangeRequest::factory()->create([
            'tenant_id' => (string) $this->projects[$key]->tenant_id, 'project_id' => (string) $this->projects[$key]->id,
            'requested_by' => (string) $this->owner->id,
        ])->id;
    }

    private function submittal(string $key): string
    {
        return (string) Submittal::factory()->create([
            'tenant_id' => (string) $this->projects[$key]->tenant_id, 'project_id' => (string) $this->projects[$key]->id,
            'submitted_by' => (string) $this->owner->id,
        ])->id;
    }

    /**
     * The sorted document ids at $path in the answer to $url, which must be 200 and never contain $never.
     *
     * @return list<string>
     */
    private function shown(User $user, string $url, string $path, ?string $never = null): array
    {
        $res = $this->callAs($user, 'GET', $url);
        $this->assertSame(200, $res->getStatusCode(), "$url: " . substr((string) $res->getContent(), 0, 300));
        if ($never !== null) {
            $this->assertStringNotContainsString($never, (string) json_encode($res->json(), JSON_UNESCAPED_UNICODE), "$url: no hidden document");
        }
        $documents = $res->json($path);
        $this->assertIsArray($documents, "$url: $path is still a list");
        $ids = array_map('strval', array_column($documents, 'id'));
        sort($ids);

        return $ids;
    }

    /**
     * @param list<string> $ids
     * @return list<string>
     */
    private static function sorted(array $ids): array
    {
        sort($ids);

        return $ids;
    }

    public function test_a_project_shows_only_documents_the_user_may_open(): void
    {
        $visible = $this->document('Chung', 'Ze bản vẽ Chung');
        $hidden = $this->document('Riêng', 'Ze bản vẽ kín');
        $own = $this->document('Riêng', 'Ze tự tải lên', ['uploaded_by' => (string) $this->member->id]);
        $approves = $this->document('Riêng', 'Ze chờ duyệt', ['approver_id' => (string) $this->member->id]);
        // Only recorded by the member: not a reason to open it (S0.17).
        $recorded = $this->document('Riêng', 'Ze bản vẽ kín hai', ['created_by' => (string) $this->member->id]);
        $this->deletedDocument('Chung');
        $this->deletedDocument('Riêng', ['uploaded_by' => (string) $this->member->id]);
        foreach (self::PROJECT_PAGES as $page) {
            [$chung, $rieng] = [$page . $this->projects['Chung']->id, $page . $this->projects['Riêng']->id];
            $path = 'data.project.documents';
            $this->assertSame([$visible], $this->shown($this->pm, $chung, $path), "$page PM");
            $this->assertSame([$visible], $this->shown($this->member, $chung, $path), "$page member");
            $this->assertSame([], $this->shown($this->noDocuments, $chung, $path, 'Ze bản vẽ Chung'), "$page without document.view");
            // S0.29 (Owner "Chọn Giới hạn"): who was removed no longer opens the project at all, so no document shows there.
            foreach ([$this->pm, $this->member, $this->noDocuments] as $removed) {
                $res = $this->callAs($removed, 'GET', $rieng)->assertNotFound();
                $this->assertStringNotContainsString('Ze ', (string) json_encode($res->json(), JSON_UNESCAPED_UNICODE), "$page removed from the project");
            }
            $this->assertSame([$visible], $this->shown($this->owner, $chung, $path), "$page the Owner");
            $this->assertSame(self::sorted([$hidden, $own, $approves, $recorded]), $this->shown($this->owner, $rieng, $path, 'Ze đã xóa'), "$page the Owner");
        }
    }

    public function test_the_project_list_shows_documents_only_with_document_view(): void
    {
        $visible = $this->document('Chung', 'Ze bản vẽ Chung');
        $hidden = $this->document('Riêng', 'Ze bản vẽ kín');
        $this->deletedDocument('Chung');
        foreach (self::PROJECT_LISTS as $list) {
            $path = 'data.0.documents';
            $this->assertSame([$visible], $this->shown($this->pm, $list, $path, 'Ze bản vẽ kín'), "$list PM");
            $this->assertSame([$visible], $this->shown($this->member, $list, $path, 'Ze bản vẽ kín'), "$list member");
            $this->assertSame([], $this->shown($this->noDocuments, $list, $path, 'Ze bản vẽ'), "$list without document.view");
            $projects = (array) $this->callAs($this->owner, 'GET', $list)->json('data');
            $ids = array_map('strval', array_column(array_merge(...array_column($projects, 'documents')), 'id'));
            $this->assertSame(self::sorted([$visible, $hidden]), self::sorted($ids), "$list the Owner sees its whole company");
        }
    }

    public function test_a_change_request_shows_only_linked_documents_the_user_may_open(): void
    {
        $this->assertLinkedDocuments(Document::ENTITY_TYPE_CR, $this->changeRequest(...), '/api/zena/change-requests/', 'data.affected_scope_summary.documents');
    }

    public function test_a_submittal_shows_only_linked_documents_the_user_may_open(): void
    {
        $this->assertLinkedDocuments(Document::ENTITY_TYPE_SUBMITTAL, $this->submittal(...), '/api/zena/submittals/', 'data.documents');
    }

    /** @param callable(string): string $create */
    private function assertLinkedDocuments(string $type, callable $create, string $page, string $path): void
    {
        [$chung, $rieng] = [$create('Chung'), $create('Riêng')];
        $link = static fn (string $id): array => ['linked_entity_type' => $type, 'linked_entity_id' => $id];
        $visible = $this->document('Chung', 'Ze bản vẽ Chung', $link($chung));
        $hidden = $this->document('Riêng', 'Ze bản vẽ kín', $link($rieng));
        $own = $this->document('Riêng', 'Ze tự tải lên', $link($rieng) + ['uploaded_by' => (string) $this->member->id]);
        $this->deletedDocument('Chung', $link($chung));
        $this->assertSame([$visible], $this->shown($this->pm, $page . $chung, $path), 'PM');
        $this->assertSame([$visible], $this->shown($this->member, $page . $chung, $path), 'member');
        $this->assertSame([], $this->shown($this->noDocuments, $page . $chung, $path, 'Ze bản vẽ Chung'), 'without document.view');
        if ($type === Document::ENTITY_TYPE_CR) {
            // S0.30 (Owner "Giới hạn"): who takes no part in the project no longer opens its change request, so no document shows.
            foreach ([$this->pm, $this->member, $this->noDocuments] as $removed) {
                $res = $this->callAs($removed, 'GET', $page . $rieng)->assertNotFound();
                $this->assertStringNotContainsString('Ze ', (string) json_encode($res->json(), JSON_UNESCAPED_UNICODE), 'takes no part in the project');
            }
        } else {
            $this->assertSame([], $this->shown($this->pm, $page . $rieng, $path, 'Ze bản vẽ kín'), 'takes no part in the project');
            $this->assertSame([$own], $this->shown($this->member, $page . $rieng, $path, 'Ze bản vẽ kín'), 'takes no part: its own upload');
            $this->assertSame([], $this->shown($this->noDocuments, $page . $rieng, $path, 'Ze bản vẽ kín'), 'neither');
        }
        $this->assertSame(self::sorted([$hidden, $own]), $this->shown($this->owner, $page . $rieng, $path), 'the Owner');
    }

    public function test_the_rule_gives_what_opening_a_document_gives(): void
    {
        $ids = [$this->document('Chung', 'Ze một'), $this->document('Riêng', 'Ze hai'), $this->document('Riêng', 'Ze ba', ['uploaded_by' => (string) $this->member->id])];
        $ids[] = $this->document('Riêng', 'Ze bốn', ['created_by' => (string) $this->member->id]);
        $ids[] = $this->deletedDocument('Chung', ['uploaded_by' => (string) $this->member->id]);
        $foreign = $this->document('Công ty B', 'Ze công ty B', ['uploaded_by' => (string) $this->member->id]);
        foreach (['Owner' => $this->owner, 'PM' => $this->pm, 'member' => $this->member, 'without document.view' => $this->noDocuments] as $who => $user) {
            $query = Document::query()->withoutGlobalScopes();
            VisibleRecordScope::listLinkedDocuments($query, $user);
            $opened = array_filter([...$ids, $foreign], fn (string $id): bool => $this->callAs($user, 'GET', "/api/zena/documents/$id")->getStatusCode() === 200);
            $this->assertSame(self::sorted(array_values($opened)), self::sorted(array_map('strval', $query->pluck('id')->all())), $who);
        }
        $query = Document::query()->withoutGlobalScopes();
        VisibleRecordScope::listLinkedDocuments($query, null);
        $this->assertSame(0, $query->count(), 'no user: nothing');
    }
}
