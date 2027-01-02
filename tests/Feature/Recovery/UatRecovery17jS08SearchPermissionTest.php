<?php

declare(strict_types=1);

namespace Tests\Feature\Recovery;

use App\Models\ChangeRequest;
use App\Models\Contract;
use App\Models\Ncr;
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
use PHPUnit\Framework\Attributes\Group;
use Tests\TestCase;
use Tests\Traits\RecoveryTenantFixtures;

/**
 * OWN-2026-024 backlog S0.8 (Owner instruction 2026-12-15, relayed: "làm luôn cả 3 việc bạn vừa đề cập").
 *
 * /operator/search shows a result type only to holders of the permission that type's own page requires:
 * project.view, rfi.view, submittal.view, change-request.view, contract.view, material.view, vendor.view,
 * inspection.view (NCR results link to the inspection NCR page) and site_diary.view. Before, anyone signed in could read
 * titles of every type in its visible projects (and the whole company's materials and vendors) without the type's permission.
 * The S0.6 project scope is unchanged. Grants are the canonical production:rbac ones; nothing is granted.
 */
#[Group('uat-recovery-17')]
class UatRecovery17jS08SearchPermissionTest extends TestCase
{
    use RefreshDatabase;
    use RecoveryTenantFixtures;

    private const ROLES = ['super_admin', 'Project Manager', 'Project Member', 'Finance', 'site_engineer'];

    /** Result title per type, all in the one project every persona takes part in. */
    private const TITLES = [
        'project' => 'Dự án Chung Zx',
        'rfi' => 'Zx RFI',
        'submittal' => 'Zx Submittal',
        'change_request' => 'Zx CR',
        'contract' => 'Zx HĐ',
        'ncr' => 'Zx NCR',
        'material' => 'Zx Vật tư',
        'vendor' => 'Zx Nhà cung cấp',
        'site_diary' => 'ZXD-0001',
    ];

    private Tenant $a;

    /** @var array<string, User> */
    private array $people = [];

    private Project $project;

    protected function setUp(): void
    {
        parent::setUp();
        Artisan::call('production:rbac');
        Cache::flush();
        $this->a = Tenant::factory()->create();
        foreach (self::ROLES as $role) {
            $this->people[$role] = $this->persona($this->a, [$role]);
        }
        $this->project = $this->makeProject($this->a, self::TITLES['project'], ['pm_id' => (string) $this->people['Project Manager']->id, 'code' => 'ZX-1']);
        foreach (['Project Member', 'Finance', 'site_engineer'] as $role) {
            $this->addParticipant($this->project, $this->people[$role]);
        }
        $attrs = ['tenant_id' => $this->a->id, 'project_id' => $this->project->id];
        Rfi::factory()->create($attrs + ['title' => self::TITLES['rfi'], 'subject' => self::TITLES['rfi']]);
        Submittal::factory()->create($attrs + ['title' => self::TITLES['submittal']]);
        ChangeRequest::factory()->create($attrs + ['title' => self::TITLES['change_request']]);
        Contract::factory()->create($attrs + ['title' => self::TITLES['contract']]);
        Ncr::factory()->create($attrs + ['title' => self::TITLES['ncr']]);
        foreach (['materials' => self::TITLES['material'], 'vendors' => self::TITLES['vendor']] as $table => $name) {
            DB::table($table)->insert([
                'id' => (string) Str::ulid(), 'tenant_id' => (string) $this->a->id, 'code' => strtoupper(substr($table, 0, 3)) . '-ZX',
                'name' => $name, 'is_active' => true, 'created_at' => now(), 'updated_at' => now(),
            ]);
        }
        DB::table('site_diaries')->insert([
            'id' => (string) Str::ulid(), 'tenant_id' => (string) $this->a->id, 'project_id' => (string) $this->project->id,
            'diary_number' => self::TITLES['site_diary'], 'diary_date' => now()->toDateString(), 'work_performed' => 'Zx nhật ký',
            'created_by' => (string) $this->people['super_admin']->id, 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    /** @return list<string> types whose result title appears on the search page */
    private function typesShown(User $u): array
    {
        $res = $this->actingAs($u)->get('/operator/search?q=Zx');
        $this->assertSame(200, $res->getStatusCode(), substr((string) $res->getContent(), 0, 200));
        $html = (string) $res->getContent();
        $shown = array_keys(array_filter(self::TITLES, static fn (string $title) => str_contains($html, $title)));
        sort($shown);

        return $shown;
    }

    /** @param list<string> $types */
    private function sorted(array $types): array
    {
        sort($types);

        return $types;
    }

    public function test_each_role_sees_only_the_result_types_it_may_open(): void
    {
        $expected = [
            // The Owner holds every view code.
            'super_admin' => array_keys(self::TITLES),
            // Canonical grants: PM holds project, change-request, material and site_diary views; no contract/vendor.
            // Owner decision 2026-12-27 ("Cho xem và gửi", S0.42): PM also holds rfi.view and submittal.view.
            // Owner decision 2026-12-19 ("Đồng ý bảng quyền trên", S0.19): PM, Project Member and site engineer hold inspection.view,
            // so the NCRs of their projects are shown.
            'Project Manager' => ['project', 'change_request', 'material', 'site_diary', 'ncr', 'rfi', 'submittal'],
            'Project Member' => ['project', 'material', 'site_diary', 'ncr'],
            'Finance' => ['project'],
            // Owner decision 2026-12-19 ("Đồng ý bảng quyền trên", S0.18): the site engineer holds site_diary.view.
            'site_engineer' => ['project', 'site_diary', 'ncr'],
        ];
        foreach ($expected as $role => $types) {
            $this->assertSame($this->sorted($types), $this->typesShown($this->people[$role]), $role);
        }
    }

    public function test_every_shown_type_is_one_whose_page_the_user_can_open(): void
    {
        $pages = [
            'rfi' => '/operator/rfis', 'submittal' => '/operator/submittals', 'change_request' => '/operator/change-requests',
            'contract' => '/operator/contracts', 'material' => '/operator/materials', 'vendor' => '/operator/vendors',
            'site_diary' => '/operator/site-diaries', 'ncr' => '/operator/inspections',
        ];
        foreach (self::ROLES as $role) {
            $user = $this->people[$role];
            $shown = $this->typesShown($user);
            foreach ($pages as $type => $uri) {
                $opens = $this->actingAs($user)->get($uri)->getStatusCode() === 200;
                $this->assertSame($opens, in_array($type, $shown, true), "$role / $type: shown in search exactly when its page opens");
            }
        }
    }

    public function test_a_revoked_view_code_hides_its_result_type(): void
    {
        $this->assertContains('change_request', $this->typesShown($this->people['Project Manager']));
        DB::table('role_permission_revocations')->insert([
            'id' => (string) Str::ulid(),
            'role_id' => (string) \Src\RBAC\Models\Role::query()->where('name', 'Project Manager')->value('id'),
            'permission_id' => (string) DB::table('permissions')->where('name', 'change-request.view')->value('id'),
            'permission_code' => 'change-request.view', 'tenant_id' => null, 'revoked_by_actor' => 'test',
            'reason' => 'UAT 17j revocation case', 'revoked_at' => now()->subDay(),
        ]);
        Cache::flush();

        $this->assertSame($this->sorted(['project', 'material', 'site_diary', 'ncr', 'rfi', 'submittal']), $this->typesShown($this->people['Project Manager']));
    }

    public function test_a_test_owned_role_holding_a_code_sees_that_type(): void
    {
        // Positive control that the rule follows the code, not the role name: a Finance user given contract.view through
        // a test-owned role now finds the contract (it already takes part in the project).
        $roleId = (string) Str::ulid();
        DB::table('roles')->insert(['id' => $roleId, 'name' => 'S08 test contract viewer', 'scope' => 'system', 'is_active' => true, 'created_at' => now(), 'updated_at' => now()]);
        DB::table('role_permissions')->insert([
            'role_id' => $roleId, 'permission_id' => (string) DB::table('permissions')->where('name', 'contract.view')->value('id'),
            'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('user_roles')->insert(['user_id' => (string) $this->people['Finance']->id, 'role_id' => $roleId, 'created_at' => now(), 'updated_at' => now()]);
        Cache::flush();

        $this->assertSame($this->sorted(['project', 'contract']), $this->typesShown($this->people['Finance']));
    }
}
