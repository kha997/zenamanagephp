<?php

declare(strict_types=1);

namespace Tests\Feature\Recovery;

use App\Models\Notification;
use App\Models\Project;
use App\Models\Role;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Group;
use Tests\TestCase;
use Tests\Traits\RecoveryTenantFixtures;

/**
 * OWN-2026-024 S0.43: whoever can approve a submittal is told when one is sent. Before, only the project's PM was, who may
 * not approve and is often the sender.
 */
#[Group('uat-recovery-18')]
class UatRecovery18wS43SubmittalApproverNoticeTest extends TestCase
{
    use RefreshDatabase;
    use RecoveryTenantFixtures;

    private Tenant $company;

    private User $owner;

    private User $pm;

    private User $otherPm;

    private Project $project;

    protected function setUp(): void
    {
        parent::setUp();
        Artisan::call('production:rbac');
        Cache::flush();
        $this->company = Tenant::factory()->create();
        $this->owner = $this->persona($this->company, ['super_admin']);
        $this->pm = $this->persona($this->company, ['Project Manager']);
        $this->otherPm = $this->persona($this->company, ['Project Manager']);
        $this->project = $this->makeProject($this->company, 'Zw', ['pm_id' => (string) $this->pm->id, 'code' => 'ZWA']);
        $this->addParticipant($this->project, $this->otherPm);
        // Nobody below may be told: no right to approve, no longer active, or another company.
        $this->addParticipant($this->project, $this->persona($this->company, ['Project Member']));
        $this->persona($this->company, ['super_admin'], null, ['is_active' => false]);
        $this->persona(Tenant::factory()->create(), ['super_admin']);
    }

    private function createBy(User $user): string
    {
        return (string) $this->callAs($user, 'POST', '/api/zena/submittals', [
            'project_id' => (string) $this->project->id, 'title' => 'Zw mẫu gạch', 'description' => 'd', 'submittal_type' => 'other',
        ])->assertCreated()->json('data.id');
    }

    /** @return list<string> who was told, one entry a notice */
    private function told(string $type): array
    {
        return DB::table('notifications')->where('type', $type)->orderBy('user_id')->pluck('user_id')->map(static fn ($id): string => (string) $id)->all();
    }

    /** @return list<string> */
    private static function ids(User ...$users): array
    {
        $ids = array_map(static fn (User $user): string => (string) $user->id, array_values($users));
        sort($ids);

        return $ids;
    }

    /**
     * Somebody with a test role holding $codes; it sees the project only by taking part in it.
     *
     * @param list<string> $codes
     */
    private function approver(bool $participates, string $name = 'zw-approver', array $codes = ['submittal.approve', 'submittal.reject']): User
    {
        $role = Role::query()->firstOrCreate(['name' => $name], ['scope' => 'system', 'is_active' => true]);
        $role->permissions()->syncWithoutDetaching(DB::table('permissions')->whereIn('name', [...$codes, 'project.view'])->pluck('id')->all());
        $user = $this->persona($this->company, [$name]);
        if ($participates) {
            $this->addParticipant($this->project, $user);
        }

        return $user;
    }

    public function test_the_owner_is_told_when_the_projects_own_pm_sends(): void
    {
        $id = $this->createBy($this->pm);
        $this->assertSame([], $this->told('submittal_submitted'), 'a draft tells nobody');
        $this->callAs($this->pm, 'POST', "/api/zena/submittals/{$id}/submit")->assertOk();
        $this->assertSame(self::ids($this->owner), $this->told('submittal_submitted'));
        $this->assertDatabaseHas('notifications', [
            'user_id' => (string) $this->owner->id, 'tenant_id' => (string) $this->company->id, 'project_id' => (string) $this->project->id, 'body' => 'Zw mẫu gạch',
        ]);
    }

    public function test_the_pm_and_the_owner_are_told_when_somebody_else_sends(): void
    {
        $this->callAs($this->otherPm, 'POST', "/api/zena/submittals/{$this->createBy($this->otherPm)}/submit")->assertOk();
        $this->assertSame(self::ids($this->owner, $this->pm), $this->told('submittal_submitted'));
    }

    public function test_an_owner_who_leads_the_project_is_told_once_and_a_sender_never(): void
    {
        $this->project->forceFill(['pm_id' => (string) $this->owner->id])->save();
        $this->callAs($this->otherPm, 'POST', "/api/zena/submittals/{$this->createBy($this->otherPm)}/submit")->assertOk();
        $this->assertSame(self::ids($this->owner), $this->told('submittal_submitted'));
        DB::table('notifications')->delete();
        $this->callAs($this->owner, 'POST', "/api/zena/submittals/{$this->createBy($this->owner)}/submit")->assertOk();
        $this->assertSame([], $this->told('submittal_submitted'));
    }

    public function test_an_approver_is_told_only_about_projects_it_may_see_and_while_the_right_is_not_withdrawn(): void
    {
        $inside = $this->approver(true);
        $this->approver(false);
        $this->callAs($this->pm, 'POST', "/api/zena/submittals/{$this->createBy($this->pm)}/submit")->assertOk();
        $this->assertSame(self::ids($this->owner, $inside), $this->told('submittal_submitted'));

        DB::table('notifications')->delete();
        DB::table('role_permission_revocations')->insert([
            'id' => (string) \Illuminate\Support\Str::ulid(), 'role_id' => (string) Role::query()->where('name', 'zw-approver')->value('id'),
            'permission_id' => (string) DB::table('permissions')->where('name', 'submittal.approve')->value('id'),
            'permission_code' => 'submittal.approve', 'tenant_id' => null, 'revoked_by_actor' => 'test', 'reason' => 'S0.43', 'revoked_at' => now()->subDay(),
        ]);
        Cache::flush();
        $this->callAs($this->pm, 'POST', "/api/zena/submittals/{$this->createBy($this->pm)}/submit")->assertOk();
        $this->assertSame(self::ids($this->owner), $this->told('submittal_submitted'));
    }

    public function test_sending_again_tells_who_rejected_or_everybody_who_can_decide_once_that_person_cannot(): void
    {
        $second = $this->approver(true);
        foreach ([false, true] as $rejectorLeft) {
            DB::table('notifications')->delete();
            $id = $this->createBy($this->pm);
            $this->callAs($this->pm, 'POST', "/api/zena/submittals/{$id}/submit")->assertOk();
            $this->callAs($second, 'POST', "/api/zena/submittals/{$id}/reject", ['rejection_reason' => 'thiếu'])->assertOk();
            $this->assertSame(self::ids($this->pm), $this->told('submittal_rejected'));
            $this->callAs($this->pm, 'POST', "/api/zena/submittals/{$id}/start-revision")->assertOk();
            if ($rejectorLeft) {
                DB::table('users')->where('id', (string) $second->id)->update(['is_active' => false]);
            }
            $this->callAs($this->pm, 'POST', "/api/zena/submittals/{$id}/submit", ['revision_summary' => 'bổ sung'])->assertOk();
            $this->assertSame($rejectorLeft ? self::ids($this->owner) : self::ids($second), $this->told('submittal_resubmitted'));
        }
    }

    /** The PM's submittal, sent, rejected by $rejector and opened again. */
    private function reopened(User $rejector): string
    {
        $id = $this->createBy($this->pm);
        $this->callAs($this->pm, 'POST', "/api/zena/submittals/{$id}/submit")->assertOk();
        $this->callAs($rejector, 'POST', "/api/zena/submittals/{$id}/reject", ['rejection_reason' => 'thiếu'])->assertOk();
        $this->callAs($this->pm, 'POST', "/api/zena/submittals/{$id}/start-revision")->assertOk();

        return $id;
    }

    public function test_an_owner_who_sends_it_again_is_not_told_in_place_of_a_rejector_who_left(): void
    {
        $rejector = $this->approver(true);
        $second = $this->approver(true);
        $id = $this->reopened($rejector);
        DB::table('users')->where('id', (string) $rejector->id)->update(['is_active' => false]);
        $this->callAs($this->owner, 'POST', "/api/zena/submittals/{$id}/submit", ['revision_summary' => 'x'])->assertOk();
        $this->assertSame(self::ids($second), $this->told('submittal_resubmitted'));
    }

    public function test_a_rejector_who_may_reject_but_not_approve_is_still_told(): void
    {
        $rejector = $this->approver(true, 'zw-rejector', ['submittal.reject']);
        $id = $this->reopened($rejector);
        $this->callAs($this->pm, 'POST', "/api/zena/submittals/{$id}/submit", ['revision_summary' => 'x'])->assertOk();
        $this->assertSame(self::ids($rejector), $this->told('submittal_resubmitted'));
    }

    public function test_one_failing_notice_does_not_keep_the_others_from_being_told(): void
    {
        $id = $this->createBy($this->otherPm);
        $pm = (string) $this->pm->id;
        Notification::creating(static function (Notification $notice) use ($pm): void {
            if ((string) $notice->getAttribute('user_id') === $pm) {
                throw new \RuntimeException('simulated');
            }
        });

        try {
            $this->callAs($this->otherPm, 'POST', "/api/zena/submittals/{$id}/submit")->assertOk();
        } finally {
            Notification::flushEventListeners();
        }
        $this->assertSame(self::ids($this->owner), $this->told('submittal_submitted'));
    }
}
