<?php

declare(strict_types=1);

namespace Tests\Feature\Recovery;

use App\Http\Controllers\Api\SimpleDocumentController;
use App\Models\DesignItem;
use App\Models\Document;
use App\Models\Project;
use App\Models\Tenant;
use App\Models\User;
use App\Support\VisibleRecordScope;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\Group;
use Tests\TestCase;
use Tests\Traits\RecoveryTenantFixtures;

/**
 * OWN-2026-024 S0.17 (Owner instruction 2026-12-19, relayed: "Làm tiếp việc còn mở").
 *
 * The API lists of documents, site diaries and design items list exactly the records the user may open by address
 * (VisibleRecordScope, S0.13), as their web pages do (S0.9): records of a project the user leads or takes part in, plus a
 * design item assigned to the user and a document the user uploaded or is the designated approver of. The Owner (canonical
 * Owner authority) lists every record of its company. Filters, totals and pages cannot bring a hidden record back. No grant.
 */
#[Group('uat-recovery-17')]
class UatRecovery17rS17ApiListsTest extends TestCase
{
    use RefreshDatabase;
    use RecoveryTenantFixtures;

    private const DOCUMENT_LISTS = ['/api/documents', '/api/v1/documents', '/api/zena/documents', '/api/documents-simple'];

    private User $owner;

    private User $pm;

    private User $member;

    private User $outsider;

    /** @var array<string, Project> */
    private array $projects = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->useTheRealDocumentLists();
        Artisan::call('production:rbac');
        Cache::flush();
        $a = Tenant::factory()->create();
        $b = Tenant::factory()->create();
        $this->owner = $this->persona($a, ['super_admin']);
        $this->pm = $this->persona($a, ['Project Manager']);
        $this->member = $this->persona($a, ['Project Member']);
        $this->outsider = $this->persona($a, ['Project Member']);
        $this->projects['Chung'] = $this->makeProject($a, 'Dự án Chung Zr', ['pm_id' => (string) $this->pm->id, 'code' => 'ZR-CHUNG']);
        $this->projects['Riêng'] = $this->makeProject($a, 'Dự án Riêng Zr', ['code' => 'ZR-RIENG']);
        $this->projects['Công ty B'] = $this->makeProject($b, 'Dự án Công ty B Zr', ['code' => 'ZR-B']);
        $this->addParticipant($this->projects['Chung'], $this->member);
        $this->grantViews([$this->pm, $this->member, $this->outsider]);
    }

    /**
     * With app.debug on at boot (CI), routes/debug_api.php replaces GET api/documents and api/documents-simple with stubs that
     * return an empty list (DBG-1, DebugRoutesDoNotShadowApiRoutesTest); production never loads them. Registering the real file
     * again puts the production routes back; without this the test would check the stubs.
     */
    private function useTheRealDocumentLists(): void
    {
        Route::middleware('api')->prefix('api')->group(base_path('routes/api.php'));
        foreach (self::DOCUMENT_LISTS as $url) {
            $action = Route::getRoutes()->match(Request::create($url))->getActionName();
            $this->assertSame(SimpleDocumentController::class . '@index', $action, "$url is the real list");
        }
    }

    /**
     * A test-owned role with the three view codes, so a short list shows the visibility rule and not a missing permission. It is
     * named 'viewer': the legacy parameterless gate on api/documents* admits only listed role names (register Part 11).
     *
     * @param list<User> $users
     */
    private function grantViews(array $users): void
    {
        $this->assertFalse(DB::table('roles')->where('name', 'viewer')->exists());
        $roleId = (string) Str::ulid();
        DB::table('roles')->insert(['id' => $roleId, 'name' => 'viewer', 'scope' => 'system', 'is_active' => true, 'created_at' => now(), 'updated_at' => now()]);
        foreach (['document.view', 'site_diary.view', 'design-item.view'] as $code) {
            $permissionId = (string) DB::table('permissions')->where('name', $code)->value('id');
            $this->assertNotSame('', $permissionId, "permission $code exists");
            DB::table('role_permissions')->insert(['role_id' => $roleId, 'permission_id' => $permissionId, 'created_at' => now(), 'updated_at' => now()]);
        }
        foreach ($users as $user) {
            DB::table('user_roles')->insert(['user_id' => (string) $user->id, 'role_id' => $roleId, 'created_at' => now(), 'updated_at' => now()]);
        }
        Cache::flush();
    }

    private function diary(string $key, ?User $author = null): string
    {
        $id = (string) Str::ulid();
        DB::table('site_diaries')->insert([
            'id' => $id, 'tenant_id' => (string) $this->projects[$key]->tenant_id, 'project_id' => (string) $this->projects[$key]->id,
            'diary_number' => 'ZRD-' . $id, 'diary_date' => '2026-03-10', 'work_performed' => "Zr nhật ký $key", 'status' => 'draft',
            'created_by' => (string) ($author ?? $this->owner)->id, 'created_at' => now(), 'updated_at' => now(),
        ]);

        return $id;
    }

    /** @param array<string, mixed> $attributes */
    private function designItem(string $key, array $attributes = []): string
    {
        return (string) DesignItem::factory()->create($attributes + [
            'tenant_id' => (string) $this->projects[$key]->tenant_id, 'project_id' => (string) $this->projects[$key]->id,
            'name' => "Zr hạng mục $key", 'review_status' => 'in_progress', 'created_by' => (string) $this->owner->id, 'assigned_to' => null,
        ])->id;
    }

    /** @param array<string, mixed> $attributes */
    private function document(string $key, array $attributes = []): string
    {
        return (string) Document::factory()->create($attributes + [
            'tenant_id' => (string) $this->projects[$key]->tenant_id, 'project_id' => (string) $this->projects[$key]->id,
            'uploaded_by' => (string) $this->owner->id, 'approver_id' => null, 'name' => "Zr tài liệu $key", 'title' => "Zr tài liệu $key",
        ])->id;
    }

    /**
     * The sorted ids $user is given by $url, with the whole answer checked for hidden content.
     *
     * @return list<string>
     */
    private function listed(User $user, string $url, ?string $never = null): array
    {
        Sanctum::actingAs($user);
        // api/v1 authenticates with the 'api' guard, the others with sanctum.
        $this->actingAs($user, 'api');
        $res = $this->withHeaders(['X-Tenant-ID' => (string) $user->tenant_id, 'Accept' => 'application/json'])->getJson($url);
        $this->assertSame(200, $res->getStatusCode(), "$url: " . substr((string) $res->getContent(), 0, 300));
        $ids = array_map('strval', array_column((array) $res->json('data'), 'id'));
        if ($never !== null) {
            $this->assertStringNotContainsString($never, (string) json_encode($res->json(), JSON_UNESCAPED_UNICODE), "$url: no hidden content");
        }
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

    /** Runs $check with APP_DEBUG off and on. */
    private function debugOffAndOn(callable $check): void
    {
        $debug = config('app.debug');
        foreach ([false, true] as $on) {
            config(['app.debug' => $on]);
            $check();
        }
        config(['app.debug' => $debug]);
    }

    public function test_site_diaries_list_only_visible_projects(): void
    {
        // Written by the outsider: as on the web page and when opening it, having written a diary does not show it.
        [$visible, $hidden] = [$this->diary('Chung'), $this->diary('Riêng', $this->outsider)];
        $this->diary('Công ty B');
        $url = '/api/zena/site-diaries';
        $hiddenProject = (string) $this->projects['Riêng']->id;
        $this->debugOffAndOn(function () use ($url, $visible, $hidden, $hiddenProject): void {
            foreach (['PM' => $this->pm, 'member' => $this->member] as $who => $user) {
                $this->assertSame([$visible], $this->listed($user, $url, 'Zr nhật ký Riêng'), "$who: own project only");
            }
            $this->assertSame([], $this->listed($this->outsider, $url), 'in no project: nothing');
            foreach (["project_id=$hiddenProject", "project_id=$hiddenProject&status=draft", "project_id=$hiddenProject&date_from=2026-03-01&date_to=2026-03-31"] as $filter) {
                $this->assertSame([], $this->listed($this->pm, "$url?$filter"), "$filter: hidden project lists nothing");
                $this->assertSame([$hidden], $this->listed($this->owner, "$url?$filter"), "$filter: the Owner");
            }
            $this->assertSame(self::sorted([$visible, $hidden]), $this->listed($this->owner, $url, 'Zr nhật ký Công ty B'), 'the Owner: its whole company, never another');
        });
    }

    public function test_design_items_list_visible_projects_and_items_assigned_to_the_user(): void
    {
        // Created by the outsider: only being assigned shows an item outside the user's projects, not having created it.
        [$visible, $hidden] = [$this->designItem('Chung'), $this->designItem('Riêng', ['created_by' => (string) $this->outsider->id])];
        $assigned = $this->designItem('Riêng', ['name' => 'Zr giao cho người ngoài', 'assigned_to' => (string) $this->outsider->id]);
        $this->designItem('Công ty B');
        $url = '/api/zena/design-items';
        $hiddenProject = (string) $this->projects['Riêng']->id;
        $this->debugOffAndOn(function () use ($url, $visible, $hidden, $assigned, $hiddenProject): void {
            foreach (['PM' => $this->pm, 'member' => $this->member] as $who => $user) {
                $this->assertSame([$visible], $this->listed($user, $url, 'Zr hạng mục Riêng'), "$who: own project only");
            }
            $this->assertSame([$assigned], $this->listed($this->outsider, $url, 'Zr hạng mục Riêng'), 'in no project: only its own item');
            foreach (["project_id=$hiddenProject", "project_id=$hiddenProject&review_status=in_progress"] as $filter) {
                $this->assertSame([], $this->listed($this->pm, "$url?$filter"), "$filter: hidden project lists nothing");
                $this->assertSame([$assigned], $this->listed($this->outsider, "$url?$filter"), "$filter: only its own item");
                $this->assertSame(self::sorted([$hidden, $assigned]), $this->listed($this->owner, "$url?$filter"), "$filter: the Owner");
            }
            $this->assertSame(self::sorted([$visible, $hidden, $assigned]), $this->listed($this->owner, $url, 'Zr hạng mục Công ty B'), 'the Owner: its whole company, never another');
        });
    }

    public function test_documents_list_visible_projects_and_own_uploads_and_approvals(): void
    {
        // Recorded by the outsider: uploading or approving shows a document outside the user's projects, created_by does not.
        [$visible, $hidden] = [$this->document('Chung'), $this->document('Riêng', ['created_by' => (string) $this->outsider->id])];
        $uploaded = $this->document('Riêng', ['name' => 'Zr tự tải lên', 'title' => 'Zr tự tải lên', 'uploaded_by' => (string) $this->outsider->id]);
        $approves = $this->document('Riêng', ['name' => 'Zr chờ duyệt', 'title' => 'Zr chờ duyệt', 'approver_id' => (string) $this->outsider->id]);
        $this->document('Công ty B');
        $hiddenProject = (string) $this->projects['Riêng']->id;
        $search = rawurlencode('Zr tài liệu');
        $this->debugOffAndOn(function () use ($visible, $hidden, $uploaded, $approves, $hiddenProject, $search): void {
            foreach (self::DOCUMENT_LISTS as $url) {
                foreach (['PM' => $this->pm, 'member' => $this->member] as $who => $user) {
                    $this->assertSame([$visible], $this->listed($user, $url, 'Zr tài liệu Riêng'), "$url $who: own project only");
                }
                $own = self::sorted([$uploaded, $approves]);
                $this->assertSame($own, $this->listed($this->outsider, $url, 'Zr tài liệu Riêng'), "$url in no project: its own documents");
                // The filters carry OR conditions (search, legacy status): they narrow the visible records, never add to them.
                $this->assertSame([], $this->listed($this->pm, "$url?project_id=$hiddenProject"), "$url: hidden project lists nothing");
                $this->assertSame($own, $this->listed($this->outsider, "$url?project_id=$hiddenProject"), "$url: hidden project, its own documents");
                $this->assertSame([$visible], $this->listed($this->pm, "$url?q=$search"), "$url: search finds no hidden document");
                $this->assertSame([], $this->listed($this->outsider, "$url?q=$search"), "$url: search finds no hidden document");
                $this->assertSame(self::sorted([$visible, $hidden, $uploaded, $approves]), $this->listed($this->owner, $url, 'Zr tài liệu Công ty B'), "$url the Owner: its whole company, never another");
                $this->assertSame(self::sorted([$visible, $hidden]), $this->listed($this->owner, "$url?q=$search"), "$url the Owner searches its whole company");
            }
        });
    }

    public function test_document_totals_and_pages_count_only_visible_documents(): void
    {
        foreach (range(1, 3) as $ignored) {
            $this->document('Riêng');
        }
        $visible = self::sorted([$this->document('Chung'), $this->document('Chung')]);
        foreach (self::DOCUMENT_LISTS as $url) {
            $seen = [];
            foreach ([1, 2] as $page) {
                $ids = $this->listed($this->pm, "$url?per_page=1&page=$page", 'Zr tài liệu Riêng');
                $this->assertCount(1, $ids, "$url page $page is full");
                $seen = [...$seen, ...$ids];
            }
            $this->assertSame($visible, self::sorted($seen), "$url: the pages hold exactly the visible documents");
            $this->assertSame([], $this->listed($this->pm, "$url?per_page=1&page=3"), "$url: there is no third page");
            $total = $this->withHeaders(['X-Tenant-ID' => (string) $this->pm->tenant_id])->getJson($url)->json('meta.pagination.total');
            $this->assertSame(2, $total, "$url: the total does not count hidden documents");
        }
    }

    public function test_records_of_a_soft_deleted_project_are_listed_to_the_owner_and_as_the_users_own_only(): void
    {
        $lists = [
            '/api/zena/site-diaries' => $this->diary('Chung'),
            '/api/zena/design-items' => $this->designItem('Chung', ['assigned_to' => (string) $this->outsider->id]),
        ];
        $document = $this->document('Chung', ['uploaded_by' => (string) $this->outsider->id]);
        foreach (self::DOCUMENT_LISTS as $url) {
            $lists[$url] = $document;
        }
        foreach ($lists as $url => $id) {
            $this->assertSame([$id], $this->listed($this->pm, $url), "$url: control, listed while the project is live");
        }
        $this->projects['Chung']->delete();
        $this->assertSoftDeleted('projects', ['id' => (string) $this->projects['Chung']->id]);
        foreach ($lists as $url => $id) {
            $this->assertSame([], $this->listed($this->pm, $url), "$url: no longer a project the PM leads, as when opening it");
            $this->assertSame([$id], $this->listed($this->owner, $url), "$url: the Owner still lists it, as when opening it");
            $own = $url === '/api/zena/site-diaries' ? [] : [$id];
            $this->assertSame($own, $this->listed($this->outsider, $url), "$url: the user's own item or upload stays, as when opening it");
        }
    }

    public function test_a_document_without_a_project_is_listed_to_its_uploader_and_the_owner_only(): void
    {
        $document = $this->document('Chung', ['project_id' => null, 'uploaded_by' => (string) $this->outsider->id]);
        $this->assertNull(DB::table('documents')->where('id', $document)->value('project_id'));
        foreach (self::DOCUMENT_LISTS as $url) {
            $this->assertSame([], $this->listed($this->pm, $url), "$url: no project makes it visible to the PM");
            $this->assertSame([$document], $this->listed($this->outsider, $url), "$url: its uploader");
            $this->assertSame([$document], $this->listed($this->owner, $url), "$url: the Owner");
        }
    }

    public function test_the_rule_itself_keeps_to_the_company_and_gives_nothing_without_a_user(): void
    {
        // Without the models' global company scope, so the rule's own company filter and no-user guard are what is checked.
        $own = $this->document('Chung');
        $foreign = $this->document('Công ty B', ['uploaded_by' => (string) $this->outsider->id]);
        $list = static function (?User $user): array {
            $query = Document::query()->withoutGlobalScopes();
            VisibleRecordScope::listDocuments($query, $user);

            return array_map('strval', $query->pluck('id')->all());
        };
        $this->assertSame([$own], $list($this->owner), 'the Owner: only its own company');
        $this->assertSame([], $list($this->outsider), 'an upload recorded in another company is not listed');
        $this->assertSame([], $list(null), 'no user: nothing');
        $this->assertTrue(Document::query()->withoutGlobalScopes()->whereKey($foreign)->exists(), 'control: the other company has a document');
    }
}
