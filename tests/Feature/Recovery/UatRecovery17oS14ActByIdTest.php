<?php

declare(strict_types=1);

namespace Tests\Feature\Recovery;

use App\Models\DesignItem;
use App\Models\Project;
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
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\Group;
use Tests\TestCase;
use Tests\Traits\RecoveryTenantFixtures;

/**
 * OWN-2026-024 S0.14 (Owner instruction 2026-12-17, relayed: "Làm tiếp việc còn mở").
 *
 * Acting on a site diary or a design item by its address (update, submit, approve, change status, upload a file, block,
 * unblock) follows the same rule as opening it (S0.13, VisibleRecordScope): a record the user may not see is answered exactly
 * like a missing one and is not changed. A design item cannot be moved into a project the user may not see. The Owner
 * (canonical Owner authority) still acts on any record of its company. No grant: the permission each route needs is unchanged.
 */
#[Group('uat-recovery-17')]
class UatRecovery17oS14ActByIdTest extends TestCase
{
    use RefreshDatabase;
    use RecoveryTenantFixtures;

    private Tenant $a;

    private User $owner;

    private User $pm;

    /** One more day back for each diary: a project has one diary per day, and random days collided now and then. */
    private int $diaryDay = 0;

    /** Writes the diaries: since S0.18 nobody approves a diary it wrote, and both the Owner and the PM approve here. */
    private User $author;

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
        $this->author = $this->persona($this->a, ['Project Member']);
        $this->projects['Chung'] = $this->makeProject($this->a, 'Dự án Chung Zo', ['pm_id' => (string) $this->pm->id, 'code' => 'ZO-CHUNG']);
        $this->projects['Riêng'] = $this->makeProject($this->a, 'Dự án Riêng Zo', ['code' => 'ZO-RIENG']);
        $this->projects['Công ty B'] = $this->makeProject($b, 'Dự án Công ty B Zo', ['code' => 'ZO-B']);
        // A test-owned role holding every code these routes need, so the test shows the visibility rule, not a missing permission.
        $this->grant($this->pm, ['site_diary.view', 'site_diary.create', 'site_diary.approve', 'design-item.view', 'design-item.manage']);
    }

    /** @param list<string> $codes */
    private function grant(User $u, array $codes): void
    {
        $roleId = (string) Str::ulid();
        DB::table('roles')->insert(['id' => $roleId, 'name' => 'S14 test actor', 'scope' => 'system', 'is_active' => true, 'created_at' => now(), 'updated_at' => now()]);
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
        Sanctum::actingAs($u);
        $this->actingAs($u, 'api');

        return $this->withHeaders(['X-Tenant-ID' => (string) $u->tenant_id, 'Accept' => 'application/json']);
    }

    /** A web form post with a valid session CSRF token (as UatRecovery01/04), without the API's JSON headers. */
    private function web(User $u, string $uri, array $data = []): TestResponse
    {
        $this->flushHeaders();

        return $this->actingAs($u)->withSession(['_token' => 'uat-s14'])->from('/operator')->post($uri, $data + ['_token' => 'uat-s14']);
    }

    private function diary(string $key, string $status = 'draft'): string
    {
        $id = (string) Str::ulid();
        DB::table('site_diaries')->insert([
            'id' => $id, 'tenant_id' => (string) $this->projects[$key]->tenant_id, 'project_id' => (string) $this->projects[$key]->id,
            'diary_number' => 'ZOD-' . strtoupper(Str::random(6)), 'diary_date' => now()->subDays(++$this->diaryDay)->toDateString(),
            'work_performed' => "Zo nhật ký $key", 'status' => $status, 'created_by' => (string) $this->author->id,
            'created_at' => now(), 'updated_at' => now(),
        ]);

        return $id;
    }

    private function designItem(string $key, array $attributes = []): string
    {
        return (string) DesignItem::factory()->create($attributes + [
            'tenant_id' => (string) $this->projects[$key]->tenant_id, 'project_id' => (string) $this->projects[$key]->id,
            'name' => "Zo hạng mục $key", 'created_by' => (string) $this->owner->id, 'assigned_to' => null,
            'review_status' => DesignItem::STATUS_DRAFT, 'blocked_at' => null,
        ])->id;
    }

    /** The parts of a row an action may change; compared before and after to show nothing changed. */
    private function row(string $table, string $id): array
    {
        $row = (array) DB::table($table)->where('id', $id)->first();
        unset($row['updated_at']);

        return $row;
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

    /** What a web form post leaves behind: where it goes and the flash / error messages it sets. */
    private function webShape(TestResponse $res): array
    {
        $session = $res->baseResponse instanceof \Illuminate\Http\RedirectResponse ? session()->all() : [];
        $errors = isset($session['errors']) ? $session['errors']->getBag('default')->toArray() : [];

        return [$res->getStatusCode(), $res->headers->get('Location'), $session['error'] ?? null, $session['success'] ?? null, $errors];
    }

    /**
     * $act(User, id) on a hidden record must answer exactly like a missing one and leave the record unchanged; the same action
     * on a visible record (and by the Owner on the hidden one) must succeed.
     *
     * @param callable(User, string): TestResponse $act
     * @param callable(): string $make a fresh record in the hidden project
     * @param callable(): string $makeVisible a fresh record the PM may see
     * @param callable(TestResponse): array $shapeOf
     */
    private function assertActs(string $label, string $table, callable $act, callable $make, callable $makeVisible, bool $web = false): void
    {
        $missing = (string) Str::ulid();
        $hidden = $make();
        $before = $this->row($table, $hidden);

        $missingShape = $web ? $this->webShape($act($this->pm, $missing)) : $this->shape($act($this->pm, $missing), $missing);
        $res = $act($this->pm, $hidden);
        $hiddenShape = $web ? $this->webShape($res) : $this->shape($res, $hidden);
        $this->assertSame($missingShape, $hiddenShape, "$label: hidden answered like missing");
        $this->assertSame($before, $this->row($table, $hidden), "$label: the hidden record is not changed");
        if (!$web) {
            $this->assertSame(404, $res->getStatusCode(), "$label: hidden is 404");
        }

        $visible = $makeVisible();
        $before = $this->row($table, $visible);
        $ok = $act($this->pm, $visible);
        $this->assertTrue($ok->isSuccessful() || $ok->isRedirection(), "$label: PM acts on a record it may see: " . $ok->getStatusCode() . ' ' . substr((string) $ok->getContent(), 0, 300));
        $this->assertNotSame($before, $this->row($table, $visible), "$label: control, the visible record changes");

        $ownerOn = $make();
        $before = $this->row($table, $ownerOn);
        $ok = $act($this->owner, $ownerOn);
        $this->assertTrue($ok->isSuccessful() || $ok->isRedirection(), "$label: the Owner acts on any record of its company: " . $ok->getStatusCode());
        $this->assertNotSame($before, $this->row($table, $ownerOn), "$label: the Owner's action changes it");
    }

    public function test_site_diary_actions_act_only_on_a_diary_the_user_may_see(): void
    {
        $actions = [
            'api update' => [fn (User $u, string $id) => $this->api($u)->putJson("/api/zena/site-diaries/$id", ['work_performed' => 'Zo sửa']), 'draft', false],
            'api submit' => [fn (User $u, string $id) => $this->api($u)->postJson("/api/zena/site-diaries/$id/submit"), 'draft', false],
            'api approve' => [fn (User $u, string $id) => $this->api($u)->postJson("/api/zena/site-diaries/$id/approve"), 'submitted', false],
            'web submit' => [fn (User $u, string $id) => $this->web($u, "/operator/site-diaries/$id/submit"), 'draft', true],
            'web approve' => [fn (User $u, string $id) => $this->web($u, "/operator/site-diaries/$id/approve"), 'submitted', true],
        ];
        foreach ($actions as $label => [$act, $status, $web]) {
            $this->assertActs($label, 'site_diaries', $act, fn () => $this->diary('Riêng', $status), fn () => $this->diary('Chung', $status), $web);
            $foreign = $this->diary('Công ty B', $status);
            $beforeForeign = $this->row('site_diaries', $foreign);
            $act($this->owner, $foreign);
            $this->assertSame($beforeForeign, $this->row('site_diaries', $foreign), "$label: never another company");
        }
    }

    public function test_design_item_actions_act_only_on_an_item_the_user_may_see(): void
    {
        // Distinct content per file: documents.file_hash is unique.
        $file = static fn () => UploadedFile::fake()->createWithContent('zo.pdf', '%PDF-1.4 zo ' . Str::random(32));
        $actions = [
            'api update' => [fn (User $u, string $id) => $this->api($u)->putJson("/api/zena/design-items/$id", ['name' => 'Zo sửa']), false],
            'api status' => [fn (User $u, string $id) => $this->api($u)->postJson("/api/zena/design-items/$id/status", ['review_status' => 'internal_review']), false],
            'api documents' => [fn (User $u, string $id) => $this->api($u)->post("/api/zena/design-items/$id/documents", ['file' => $file()]), false],
            'web status' => [fn (User $u, string $id) => $this->web($u, "/operator/design-items/$id/status", ['review_status' => 'internal_review']), true],
            'web documents' => [fn (User $u, string $id) => $this->web($u, "/operator/design-items/$id/documents", ['file' => $file()]), true],
            'web block' => [fn (User $u, string $id) => $this->web($u, "/operator/design-items/$id/block", ['blocker_note' => 'Zo vướng']), false],
            'web unblock' => [fn (User $u, string $id) => $this->web($u, "/operator/design-items/$id/unblock"), false],
        ];
        foreach ($actions as $label => [$act, $web]) {
            $blocked = $label === 'web unblock' ? ['blocked_at' => now(), 'blocker_note' => 'Zo', 'blocked_by' => (string) $this->owner->id] : [];
            $make = fn () => $this->designItem('Riêng', $blocked);
            // An upload changes the documents table, not the item row; the item's own row is compared through its document count.
            $table = str_contains($label, 'documents') ? 'documents' : 'design_items';
            if ($table === 'documents') {
                $this->assertUploads($label, $act, $make, fn () => $this->designItem('Chung', $blocked), $web);
            } else {
                $this->assertActs($label, $table, $act, $make, fn () => $this->designItem('Chung', $blocked), $web);
            }
            // An item assigned to the PM in a hidden project is one it may see (as on the list page), so it may act on it.
            $assigned = $this->designItem('Riêng', $blocked + ['assigned_to' => (string) $this->pm->id]);
            $res = $act($this->pm, $assigned);
            $this->assertTrue($res->isSuccessful() || $res->isRedirection(), "$label: assigned to the PM: " . $res->getStatusCode());
            $foreign = $this->designItem('Công ty B', $blocked);
            $beforeForeign = $this->row('design_items', $foreign);
            $act($this->owner, $foreign);
            $this->assertSame($beforeForeign, $this->row('design_items', $foreign), "$label: never another company");
        }
    }

    /** As assertActs, but an upload is seen as a new document linked to the item. */
    private function assertUploads(string $label, callable $act, callable $make, callable $makeVisible, bool $web): void
    {
        $count = static fn (string $id): int => DB::table('documents')->where('linked_entity_type', 'design_item')->where('linked_entity_id', $id)->count();
        $missing = (string) Str::ulid();
        $hidden = $make();
        $missingRes = $act($this->pm, $missing);
        $hiddenRes = $act($this->pm, $hidden);
        $this->assertSame(
            $web ? $this->webShape($missingRes) : $this->shape($missingRes, $missing),
            $web ? $this->webShape($hiddenRes) : $this->shape($hiddenRes, $hidden),
            "$label: hidden answered like missing"
        );
        $this->assertSame(0, $count($hidden), "$label: nothing uploaded to the hidden item");
        $visible = $makeVisible();
        $act($this->pm, $visible);
        $this->assertSame(1, $count($visible), "$label: control, upload to a visible item");
        $ownerOn = $make();
        $res = $act($this->owner, $ownerOn);
        $this->assertSame(1, $count($ownerOn), "$label: the Owner uploads to any item of its company: " . $res->getStatusCode() . ' ' . substr((string) $res->getContent(), 0, 300));
    }

    public function test_a_design_item_cannot_be_moved_into_a_project_the_user_may_not_see(): void
    {
        $item = $this->designItem('Chung');
        $move = fn (User $u, string $projectId) => $this->api($u)->putJson("/api/zena/design-items/$item", ['project_id' => $projectId]);
        $missing = (string) Str::ulid();
        $this->assertSame(
            $this->shape($move($this->pm, $missing), $missing),
            $this->shape($move($this->pm, (string) $this->projects['Riêng']->id), (string) $this->projects['Riêng']->id),
            'a hidden target project is refused exactly like a missing one'
        );
        $this->assertSame((string) $this->projects['Chung']->id, (string) DB::table('design_items')->where('id', $item)->value('project_id'), 'it stays');
        $this->assertSame(422, $move($this->pm, (string) $this->projects['Riêng']->id)->getStatusCode());
        $move($this->owner, (string) $this->projects['Riêng']->id)->assertSuccessful();
        $this->assertSame((string) $this->projects['Riêng']->id, (string) DB::table('design_items')->where('id', $item)->value('project_id'), 'the Owner may move it');
    }
}
