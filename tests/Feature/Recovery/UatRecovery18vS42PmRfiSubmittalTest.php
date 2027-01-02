<?php

declare(strict_types=1);

namespace Tests\Feature\Recovery;

use App\Models\Document;
use App\Models\Project;
use App\Models\Rfi;
use App\Models\Submittal;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use Tests\TestCase;
use Tests\Traits\RecoveryTenantFixtures;

/**
 * OWN-2026-024 S0.42 (Owner "Cho quản lý dự án tạo" and "Cho xem và gửi", 2026-12-27): the Project Manager reads and creates
 * RFIs and submittals of the projects it takes part in, and edits and sends the submittals it created. Nothing more, and
 * nobody else gains anything. Real roles with the grants of production:rbac.
 */
#[Group('uat-recovery-18')]
class UatRecovery18vS42PmRfiSubmittalTest extends TestCase
{
    use RefreshDatabase;
    use RecoveryTenantFixtures;

    private const GRANTED = ['rfi.create', 'rfi.view', 'submittal.create', 'submittal.edit', 'submittal.submit', 'submittal.view'];

    private const API = ['rfis' => '/api/zena/rfis', 'submittals' => '/api/zena/submittals'];

    private Tenant $company;

    private User $owner;

    private User $pm;

    private User $otherPm;

    /** @var array<string, Project> led: the PM leads it; joined: takes part; left: took part; other: never; foreign: another company */
    private array $projects;

    protected function setUp(): void
    {
        parent::setUp();
        Artisan::call('production:rbac');
        Cache::flush();
        $this->company = Tenant::factory()->create();
        $this->owner = $this->persona($this->company, ['super_admin']);
        $this->pm = $this->persona($this->company, ['Project Manager']);
        $this->otherPm = $this->persona($this->company, ['Project Manager']);
        $this->projects = [
            'led' => $this->makeProject($this->company, 'Zv led', ['pm_id' => (string) $this->pm->id, 'code' => 'ZVA']),
            'joined' => $this->makeProject($this->company, 'Zv joined', ['pm_id' => (string) $this->otherPm->id, 'code' => 'ZVB']),
            'left' => $this->makeProject($this->company, 'Zv left', ['pm_id' => (string) $this->otherPm->id, 'code' => 'ZVC']),
            'other' => $this->makeProject($this->company, 'Zv other', ['pm_id' => (string) $this->otherPm->id, 'code' => 'ZVD']),
            'foreign' => $this->makeProject(Tenant::factory()->create(), 'Zv foreign', ['code' => 'ZVE']),
        ];
        $this->addParticipant($this->projects['joined'], $this->pm);
        $this->addParticipant($this->projects['led'], $this->otherPm);
        $this->addParticipant($this->projects['left'], $this->pm, true);
    }

    /** @return array<string, array{string}> */
    public static function kinds(): array
    {
        return ['RFI' => ['rfis'], 'submittal' => ['submittals']];
    }

    /** @return array<string, string> */
    private function body(string $projectId): array
    {
        return ['project_id' => $projectId, 'title' => 'Zv mới', 'description' => 'd', 'priority' => 'low', 'submittal_type' => 'other'];
    }

    private function rfi(string $project): string
    {
        return (string) Rfi::factory()->create([
            'tenant_id' => (string) $this->projects[$project]->tenant_id, 'project_id' => (string) $this->projects[$project]->id,
            'title' => "Zv $project B-SECRET", 'subject' => "Zv $project B-SECRET", 'status' => 'open', 'response' => null,
            'rfi_number' => 'ZR-' . Str::random(12), 'created_by' => (string) $this->owner->id, 'assigned_to' => null,
        ])->id;
    }

    private function submittal(string $project, string $status, ?User $creator, ?User $sender = null): string
    {
        return (string) Submittal::factory()->create([
            'tenant_id' => (string) $this->projects[$project]->tenant_id, 'project_id' => (string) $this->projects[$project]->id,
            'title' => "Zv $project B-SECRET", 'status' => $status, 'submittal_type' => 'other', 'submittal_number' => 'ZS-' . Str::random(12),
            'created_by' => $creator === null ? null : (string) $creator->id,
            'submitted_by' => (string) ($sender ?? $creator ?? $this->owner)->id,
        ])->id;
    }

    private function record(string $kind, string $project): string
    {
        return $kind === 'rfis' ? $this->rfi($project) : $this->submittal($project, 'draft', $this->owner);
    }

    /**
     * The PM sends a form of a page, with a valid form token: a refusal is the rule's, never the token's.
     *
     * @param array<string, string> $body
     */
    private function submitForm(string $method, string $uri, array $body = []): TestResponse
    {
        $this->actingAs($this->pm)->withSession(['_token' => 'zv-token']);
        $this->app['session']->forget(['success', 'error']);
        $response = $this->call($method, $uri, $body + ['_token' => 'zv-token']);
        $this->assertNotSame(419, $response->getStatusCode(), "$method $uri: the form token");

        return $response;
    }

    private function statusOf(string $id): string
    {
        return (string) DB::table('submittals')->where('id', $id)->value('status');
    }

    public function test_only_the_project_manager_gains_exactly_the_six_permissions(): void
    {
        $held = [];
        foreach (['Project Manager', 'Project Member', 'Finance', 'site_engineer'] as $role) {
            $codes = DB::table('role_permissions')->join('roles', 'roles.id', '=', 'role_permissions.role_id')
                ->join('permissions', 'permissions.id', '=', 'role_permissions.permission_id')->where('roles.name', $role)
                ->where(static fn ($q) => $q->where('permissions.code', 'like', 'rfi.%')->orWhere('permissions.code', 'like', 'submittal.%'))
                ->pluck('permissions.code')->map(static fn ($code): string => (string) $code)->sort()->values()->all();
            $held[$role] = $codes;
        }
        $before = ['rfi.cancel', 'rfi.escalate', 'rfi.resolve-escalation'];
        $expected = array_merge($before, self::GRANTED);
        sort($expected);
        $this->assertSame(['Project Manager' => $expected, 'Project Member' => ['rfi.resolve-escalation'], 'Finance' => [], 'site_engineer' => []], $held);
    }

    #[DataProvider('kinds')]
    public function test_the_pm_creates_only_in_projects_it_takes_part_in(string $kind): void
    {
        foreach (['led', 'joined'] as $project) {
            $id = (string) $this->callAs($this->pm, 'POST', self::API[$kind], $this->body((string) $this->projects[$project]->id))->assertCreated()->json('data.id');
            $this->assertDatabaseHas($kind, ['id' => $id, 'created_by' => (string) $this->pm->id, 'project_id' => (string) $this->projects[$project]->id]);
            $this->submitForm('POST', "/operator/$kind", $this->body((string) $this->projects[$project]->id))->assertSessionHas('success');
        }
        $count = DB::table($kind)->count();
        $missing = $this->callAs($this->pm, 'POST', self::API[$kind], $this->body((string) Str::ulid()));
        foreach (['left', 'other', 'foreign'] as $project) {
            $res = $this->callAs($this->pm, 'POST', self::API[$kind], $this->body((string) $this->projects[$project]->id));
            $this->assertSame(404, $res->getStatusCode(), $project);
            $this->assertSame($this->responseShape($missing), $this->responseShape($res), "$project: as a missing project");
            $this->submitForm('POST', "/operator/$kind", $this->body((string) $this->projects[$project]->id))->assertSessionMissing('success');
        }
        $this->assertSame($count, DB::table($kind)->count());
        // The company Owner still creates in every project of the company.
        $this->callAs($this->owner, 'POST', self::API[$kind], $this->body((string) $this->projects['other']->id))->assertCreated();
    }

    #[DataProvider('kinds')]
    public function test_the_pm_reads_only_projects_it_takes_part_in(string $kind): void
    {
        $ids = [];
        foreach (array_keys($this->projects) as $project) {
            $ids[$project] = $this->record($kind, $project);
        }
        $listed = function (User $user) use ($kind): array {
            $found = array_map('strval', array_column((array) $this->callAs($user, 'GET', self::API[$kind])->assertOk()->json('data'), 'id'));
            sort($found);

            return $found;
        };
        $expect = static function (string ...$of) use ($ids): array {
            $wanted = array_values(array_intersect_key($ids, array_flip($of)));
            sort($wanted);

            return $wanted;
        };
        $this->assertSame($expect('led', 'joined'), $listed($this->pm));
        $this->assertSame($expect('led', 'joined', 'left', 'other'), $listed($this->owner));

        $page = $this->actingAs($this->pm)->get("/operator/$kind")->assertOk();
        foreach (['led' => true, 'joined' => true, 'left' => false, 'other' => false, 'foreign' => false] as $project => $visible) {
            $visible ? $page->assertSee("Zv $project B-SECRET") : $page->assertDontSee("Zv $project B-SECRET");
            $status = $visible ? 200 : 404;
            $this->actingAs($this->pm)->get("/operator/$kind/$ids[$project]")->assertStatus($status);
            if ($visible) {
                $this->callAs($this->pm, 'GET', self::API[$kind] . '/' . $ids[$project])->assertOk();
            } else {
                $this->assertForeignLooksMissing($this->pm, 'GET', self::API[$kind] . '/' . $ids[$project], self::API[$kind] . '/' . Str::ulid());
            }
        }
        $form = $this->actingAs($this->pm)->get("/operator/$kind/create")->assertOk();
        $form->assertSee('Zv led')->assertSee('Zv joined')->assertDontSee('Zv left')->assertDontSee('Zv other')->assertDontSee('Zv foreign');
    }

    #[DataProvider('kinds')]
    public function test_other_roles_still_reach_nothing(string $kind): void
    {
        $id = $this->record($kind, 'led');
        foreach (['Project Member', 'Finance', 'site_engineer'] as $role) {
            $user = $this->persona($this->company, [$role]);
            $this->addParticipant($this->projects['led'], $user);
            $this->callAs($user, 'GET', self::API[$kind])->assertForbidden();
            $this->callAs($user, 'GET', self::API[$kind] . '/' . $id)->assertForbidden();
            $this->callAs($user, 'POST', self::API[$kind], $this->body((string) $this->projects['led']->id))->assertForbidden();
        }
    }

    public function test_the_pm_edits_and_sends_its_own_submittal_and_sends_it_again_after_a_rejection(): void
    {
        $id = (string) $this->callAs($this->pm, 'POST', '/api/zena/submittals', $this->body((string) $this->projects['joined']->id))->assertCreated()->json('data.id');
        $this->callAs($this->pm, 'PUT', "/api/zena/submittals/{$id}", ['title' => 'Zv sửa'])->assertOk();
        // The Owner sends it, which rewrites submitted_by: it stays the PM's own.
        $this->callAs($this->owner, 'POST', "/api/zena/submittals/{$id}/submit")->assertOk();
        $this->assertSame((string) $this->owner->id, (string) DB::table('submittals')->where('id', $id)->value('submitted_by'));
        $this->callAs($this->owner, 'POST', "/api/zena/submittals/{$id}/reject", ['rejection_reason' => 'thiếu'])->assertOk();
        $this->actingAs($this->pm)->get("/operator/submittals/{$id}")->assertOk()->assertSee('Mở lại để sửa');
        $this->callAs($this->pm, 'POST', "/api/zena/submittals/{$id}/start-revision")->assertOk();
        $this->actingAs($this->pm)->get("/operator/submittals/{$id}")->assertOk()->assertSee('Lưu thay đổi')->assertSee('Gửi lại');
        $this->submitForm('PUT', "/operator/submittals/{$id}", ['title' => 'Zv sửa hai', 'description' => 'd'])->assertSessionHas('success');
        $this->submitForm('POST', "/operator/submittals/{$id}/submit", ['revision_summary' => 'bổ sung'])->assertSessionHas('success');
        $this->assertDatabaseHas('submittals', ['id' => $id, 'status' => 'submitted', 'title' => 'Zv sửa hai', 'submitted_by' => (string) $this->pm->id]);
    }

    public function test_the_pm_does_not_edit_or_send_what_somebody_else_created(): void
    {
        $cases = [
            'the Owner made it' => fn (string $status): string => $this->submittal('led', $status, $this->owner),
            'another PM made it' => fn (string $status): string => $this->submittal('led', $status, $this->otherPm),
            'only sent by the PM' => fn (string $status): string => $this->submittal('led', $status, $this->owner, $this->pm),
            'no creator recorded, sent by the Owner' => fn (string $status): string => $this->submittal('led', $status, null, $this->owner),
        ];
        foreach ($cases as $case => $make) {
            [$draft, $rejected] = [$make('draft'), $make('rejected')];
            $before = $this->snapshotTables('submittals', 'submittal_revisions');
            $this->assertSame(403, $this->callAs($this->pm, 'PUT', "/api/zena/submittals/{$draft}", ['title' => 'x'])->getStatusCode(), $case);
            $this->assertSame(403, $this->callAs($this->pm, 'POST', "/api/zena/submittals/{$draft}/submit")->getStatusCode(), $case);
            $this->assertSame(403, $this->callAs($this->pm, 'POST', "/api/zena/submittals/{$rejected}/start-revision")->getStatusCode(), $case);
            $this->submitForm('PUT', "/operator/submittals/{$draft}", ['title' => 'x', 'description' => 'd'])->assertSessionMissing('success');
            $this->submitForm('POST', "/operator/submittals/{$draft}/submit")->assertSessionMissing('success');
            $this->submitForm('POST', "/operator/submittals/{$rejected}/start-revision")->assertSessionMissing('success');
            $this->assertSame($before, $this->snapshotTables('submittals', 'submittal_revisions'), $case);
            $this->actingAs($this->pm)->get("/operator/submittals/{$draft}")->assertOk()->assertDontSee('Sửa nội dung')->assertDontSee('Gửi duyệt');
            $this->actingAs($this->pm)->get("/operator/submittals/{$rejected}")->assertOk()->assertDontSee('Mở lại để sửa');
        }
        // A submittal from before the creator was recorded belongs to who is named as its sender.
        $old = $this->submittal('led', 'draft', null, $this->pm);
        $this->callAs($this->pm, 'POST', "/api/zena/submittals/{$old}/submit")->assertOk();
        // The Owner edits and sends anybody's.
        $pms = $this->submittal('other', 'draft', $this->otherPm);
        $this->callAs($this->owner, 'PUT', "/api/zena/submittals/{$pms}", ['title' => 'x'])->assertOk();
        $this->callAs($this->owner, 'POST', "/api/zena/submittals/{$pms}/submit")->assertOk();
    }

    public function test_an_own_submittal_is_out_of_reach_after_leaving_the_project(): void
    {
        $draft = $this->submittal('left', 'draft', $this->pm);
        $rejected = $this->submittal('left', 'rejected', $this->pm);
        $missing = (string) Str::ulid();
        $this->assertForeignLooksMissing($this->pm, 'PUT', "/api/zena/submittals/{$draft}", "/api/zena/submittals/{$missing}", ['title' => 'x']);
        $this->assertForeignLooksMissing($this->pm, 'POST', "/api/zena/submittals/{$draft}/submit", "/api/zena/submittals/{$missing}/submit");
        $this->assertForeignLooksMissing($this->pm, 'POST', "/api/zena/submittals/{$rejected}/start-revision", "/api/zena/submittals/{$missing}/start-revision");
        $this->submitForm('PUT', "/operator/submittals/{$draft}", ['title' => 'x', 'description' => 'd'])->assertNotFound();
        $this->submitForm('POST', "/operator/submittals/{$rejected}/start-revision")->assertNotFound();
        $this->assertSame(['draft', 'rejected'], [$this->statusOf($draft), $this->statusOf($rejected)]);
    }

    public function test_the_pm_does_not_decide_answer_close_or_delete(): void
    {
        $submitted = $this->submittal('led', 'submitted', $this->pm);
        $rfi = $this->rfi('led');
        $before = $this->snapshotTables('submittals', 'rfis');
        $this->callAs($this->pm, 'POST', "/api/zena/submittals/{$submitted}/approve")->assertForbidden();
        $this->callAs($this->pm, 'POST', "/api/zena/submittals/{$submitted}/reject", ['rejection_reason' => 'x'])->assertForbidden();
        $this->callAs($this->pm, 'POST', "/api/zena/submittals/{$submitted}/review", ['status' => 'approved'])->assertForbidden();
        $this->callAs($this->pm, 'DELETE', "/api/zena/submittals/{$submitted}")->assertForbidden();
        $this->callAs($this->pm, 'PUT', "/api/zena/rfis/{$rfi}", ['title' => 'x'])->assertForbidden();
        $this->callAs($this->pm, 'POST', "/api/zena/rfis/{$rfi}/assign", ['assigned_to' => (string) $this->pm->id])->assertForbidden();
        $this->callAs($this->pm, 'POST', "/api/zena/rfis/{$rfi}/respond", ['response' => 'x'])->assertForbidden();
        $this->callAs($this->pm, 'POST', "/api/zena/rfis/{$rfi}/close")->assertForbidden();
        $this->callAs($this->pm, 'DELETE', "/api/zena/rfis/{$rfi}")->assertForbidden();
        $this->assertSame($before, $this->snapshotTables('submittals', 'rfis'));

        // The page offers none of it to the PM, and all of it to the Owner.
        $this->actingAs($this->pm)->get("/operator/rfis/{$rfi}")->assertOk()->assertDontSee('Gửi phản hồi');
        $this->actingAs($this->owner)->get("/operator/rfis/{$rfi}")->assertOk()->assertSee('Gửi phản hồi');
        $this->actingAs($this->pm)->get("/operator/submittals/{$submitted}")->assertOk()->assertDontSee('Xét duyệt')->assertDontSee('Từ chối');
        $this->actingAs($this->owner)->get("/operator/submittals/{$submitted}")->assertOk()->assertSee('Xét duyệt');
        DB::table('rfis')->where('id', $rfi)->update(['status' => 'answered', 'response' => 'r']);
        $this->actingAs($this->pm)->get("/operator/rfis/{$rfi}")->assertOk()->assertDontSee('Đóng RFI');
        $this->actingAs($this->owner)->get("/operator/rfis/{$rfi}")->assertOk()->assertSee('Đóng RFI');
        foreach (['/operator/rfis' => 'Tạo RFI', '/operator/submittals' => 'Tạo submittal'] as $list => $button) {
            $this->actingAs($this->pm)->get($list)->assertOk()->assertSee($button);
        }
    }

    public function test_an_rfi_names_only_people_of_the_company(): void
    {
        $colleague = $this->persona($this->company, ['Project Member']);
        $stranger = User::factory()->create(['tenant_id' => (string) $this->projects['foreign']->tenant_id]);
        $body = $this->body((string) $this->projects['led']->id);
        $ok = $this->callAs($this->pm, 'POST', '/api/zena/rfis', $body + ['assigned_to' => (string) $colleague->id])->assertCreated();
        $this->assertDatabaseHas('rfis', ['id' => (string) $ok->json('data.id'), 'assigned_to' => (string) $colleague->id, 'asked_by' => (string) $this->pm->id]);
        $count = DB::table('rfis')->count();
        $rfi = $this->rfi('led');
        foreach (['assigned_to', 'asked_by'] as $field) {
            $unknown = $this->callAs($this->pm, 'POST', '/api/zena/rfis', $body + [$field => (string) Str::ulid()]);
            $foreign = $this->callAs($this->pm, 'POST', '/api/zena/rfis', $body + [$field => (string) $stranger->id]);
            $this->assertSame(422, $foreign->getStatusCode(), $field);
            $this->assertSame($this->responseShape($unknown), $this->responseShape($foreign), "$field: as an unknown person");
        }
        $this->assertSame($count + 1, DB::table('rfis')->count());
        $this->callAs($this->owner, 'PUT', "/api/zena/rfis/{$rfi}", ['assigned_to' => (string) $stranger->id])->assertStatus(422);
        $this->callAs($this->owner, 'POST', "/api/zena/rfis/{$rfi}/assign", ['assigned_to' => (string) $stranger->id])->assertStatus(422);
    }

    public function test_escalation_and_cancelling_stay_in_the_pms_projects_and_a_target_outside_still_resolves(): void
    {
        $missing = (string) Str::ulid();
        $other = $this->rfi('other');
        $this->assertForeignLooksMissing($this->pm, 'POST', "/api/zena/rfis/{$other}/cancel", "/api/zena/rfis/{$missing}/cancel", ['reason' => 'x']);
        $this->assertForeignLooksMissing($this->pm, 'POST', "/api/zena/rfis/{$other}/escalate", "/api/zena/rfis/{$missing}/escalate", ['escalation_reason' => 'x', 'escalated_to' => (string) $this->owner->id]);
        $this->assertForeignLooksMissing($this->pm, 'POST', "/api/zena/rfis/{$other}/resolve-escalation", "/api/zena/rfis/{$missing}/resolve-escalation", ['resolution' => 'x']);
        $this->callAs($this->pm, 'POST', "/api/zena/rfis/{$this->rfi('led')}/cancel", ['reason' => 'x'])->assertOk();

        $member = $this->persona($this->company, ['Project Member']);
        $this->addParticipant($this->projects['led'], $member);
        $rfi = $this->rfi('led');
        $this->callAs($this->owner, 'POST', "/api/zena/rfis/{$rfi}/escalate", ['escalation_reason' => 'x', 'escalated_to' => (string) $member->id])->assertOk();
        DB::table('project_user_roles')->where('user_id', (string) $member->id)->update(['deleted_at' => now()]);
        $this->callAs($member, 'POST', "/api/zena/rfis/{$rfi}/resolve-escalation", ['resolution' => 'xong'])->assertOk();
    }

    public function test_the_overview_page_counts_and_names_only_what_the_lists_show(): void
    {
        foreach (['led', 'left', 'other'] as $project) {
            $rfi = $this->rfi($project);
            DB::table('rfis')->where('id', $rfi)->update(['due_date' => now()->subDays(5)]);
            $this->submittal($project, 'submitted', $this->owner);
        }
        foreach ([[$this->pm, 1], [$this->owner, 3]] as [$user, $count]) {
            $page = $this->actingAs($user)->get('/operator')->assertOk();
            foreach (['rfiOpenCount', 'rfiOverdueCount', 'submittalPendingCount'] as $number) {
                $this->assertSame($count, $page->viewData($number), $number);
            }
            $this->assertCount($count, $page->viewData('recentRfis'));
        }
        $this->actingAs($this->pm)->get('/operator')->assertSee('Zv led B-SECRET')->assertDontSee('Zv left')->assertDontSee('Zv other');
    }

    public function test_a_document_is_not_linked_to_a_submittal_the_pm_may_not_see(): void
    {
        $document = (string) Document::factory()->create([
            'tenant_id' => (string) $this->company->id, 'project_id' => null, 'uploaded_by' => (string) $this->pm->id,
            'linked_entity_type' => null, 'linked_entity_id' => null,
        ])->id;
        $link = fn (string $id): TestResponse => $this->callAs($this->pm, 'POST', "/api/zena/documents/{$document}/link", ['linked_entity_type' => Document::ENTITY_TYPE_SUBMITTAL, 'linked_entity_id' => $id]);
        $missing = $link((string) Str::ulid())->assertNotFound();
        $hidden = $link($this->submittal('other', 'draft', $this->owner));
        $this->assertSame($this->responseShape($missing), $this->responseShape($hidden));
        $this->assertDatabaseHas('documents', ['id' => $document, 'linked_entity_id' => null]);
        $own = $this->submittal('led', 'draft', $this->owner);
        $link($own)->assertOk();
        $this->assertDatabaseHas('documents', ['id' => $document, 'linked_entity_id' => $own]);
    }
}
