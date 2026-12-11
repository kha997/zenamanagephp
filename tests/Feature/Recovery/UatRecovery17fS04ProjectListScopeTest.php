<?php

declare(strict_types=1);

namespace Tests\Feature\Recovery;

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
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\Group;
use Src\RBAC\Models\Role;
use Tests\TestCase;
use Tests\Traits\RecoveryTenantFixtures;

/**
 * OWN-2026-024 backlog S0.4, Owner decision 2026-12-12 "Chọn S0.4-A": `GET api/projects` lists only the projects a user belongs
 * to (its PM, or an active participant). The company Owner (canonical Owner authority) still sees every project of its company.
 * Applies to every role, Finance and site_engineer included. No grant. The rule is the existing `DashboardProjectScope`.
 */
#[Group('uat-recovery-17')]
class UatRecovery17fS04ProjectListScopeTest extends TestCase
{
    use RefreshDatabase;
    use RecoveryTenantFixtures;

    private const ROLES = ['super_admin', 'Project Manager', 'Project Member', 'Finance', 'site_engineer'];

    private Tenant $a;

    private Tenant $b;

    /** @var array<string, User> */
    private array $people = [];

    /** @var array<string, Project> */
    private array $projects = [];

    protected function setUp(): void
    {
        parent::setUp();
        Artisan::call('production:rbac');
        Cache::flush();
        $this->a = Tenant::factory()->create();
        $this->b = Tenant::factory()->create();
        foreach (self::ROLES as $role) {
            $this->people[$role] = $this->persona($this->a, [$role]);
        }
        $pm = $this->people['Project Manager'];
        // "Chung": the PM leads it; Member, Finance and site_engineer take part.
        $this->projects['Chung'] = $this->makeProject($this->a, 'Dự án Chung', ['pm_id' => (string) $pm->id]);
        foreach (['Project Member', 'Finance', 'site_engineer'] as $role) {
            $this->addParticipant($this->projects['Chung'], $this->people[$role]);
        }
        // "Riêng": nobody above belongs to it.
        $this->projects['Riêng'] = $this->makeProject($this->a, 'Dự án Riêng');
        // "Đã rời": Finance's participation was removed.
        $this->projects['Đã rời'] = $this->makeProject($this->a, 'Dự án Đã rời');
        $this->addParticipant($this->projects['Đã rời'], $this->people['Finance'], true);
        // "Kế toán": only Finance takes part (the PM does not lead it).
        $this->projects['Kế toán'] = $this->makeProject($this->a, 'Dự án Kế toán');
        $this->addParticipant($this->projects['Kế toán'], $this->people['Finance']);
        // Another company.
        $this->projects['B'] = $this->makeProject($this->b, 'Dự án Công ty B');
        foreach ($this->projects as $key => $project) {
            Task::factory()->create([
                'tenant_id' => $project->tenant_id, 'project_id' => $project->id,
                'name' => "Việc của $key", 'title' => "Việc của $key",
            ]);
        }
    }

    private function hit(User $u, string $uri): TestResponse
    {
        $this->app['auth']->forgetGuards();
        Sanctum::actingAs($u);
        $this->actingAs($u, 'api');

        return $this->withHeaders(['X-Tenant-ID' => (string) $u->tenant_id, 'Accept' => 'application/json'])->json('GET', $uri);
    }

    /** @return list<string> project names in the list, sorted */
    private function listed(User $u): array
    {
        $res = $this->hit($u, '/api/projects?per_page=100');
        $this->assertSame(200, $res->getStatusCode(), (string) $res->getContent());
        $rows = $res->json('data.data') ?? $res->json('data') ?? [];
        $names = array_map(fn ($r) => (string) ($r['name'] ?? ''), $rows);
        sort($names);

        return $names;
    }

    public function test_the_owner_still_sees_every_project_of_its_company_and_nothing_of_another(): void
    {
        $this->assertSame(['Dự án Chung', 'Dự án Kế toán', 'Dự án Riêng', 'Dự án Đã rời'], $this->listed($this->people['super_admin']));
    }

    public function test_every_other_role_sees_only_the_projects_it_belongs_to(): void
    {
        $this->assertSame(['Dự án Chung'], $this->listed($this->people['Project Manager']), 'PM: the project it leads');
        $this->assertSame(['Dự án Chung'], $this->listed($this->people['Project Member']));
        $this->assertSame(['Dự án Chung'], $this->listed($this->people['site_engineer']));
        $this->assertSame(['Dự án Chung', 'Dự án Kế toán'], $this->listed($this->people['Finance']), 'Finance: only its own; a removed participation does not count');
    }

    public function test_a_user_in_no_project_sees_an_empty_list(): void
    {
        $loner = $this->persona($this->a, ['Project Member']);
        $this->assertSame([], $this->listed($loner));
    }

    public function test_the_list_carries_no_name_from_a_project_the_user_does_not_belong_to(): void
    {
        foreach (['Project Member', 'Finance', 'site_engineer', 'Project Manager'] as $role) {
            // Decoded, so Vietnamese names are compared as text and not as \u escapes.
            $body = (string) json_encode($this->hit($this->people[$role], '/api/projects?per_page=100')->json(), JSON_UNESCAPED_UNICODE);
            $this->assertStringContainsString('Dự án Chung', $body, "$role sees its own project (control)");
            foreach (['Riêng', 'Đã rời', 'Công ty B'] as $hidden) {
                $this->assertStringNotContainsString("Dự án $hidden", $body, "$role sees project $hidden");
                $task = $hidden === 'Công ty B' ? 'B' : $hidden;
                $this->assertStringNotContainsString("Việc của $task", $body, "$role sees a task of project $hidden");
            }
        }
    }

    public function test_the_role_name_alone_without_owner_authority_does_not_open_the_whole_company(): void
    {
        DB::table('role_permission_revocations')->insert([
            'id' => (string) Str::ulid(),
            'role_id' => (string) Role::query()->where('name', 'super_admin')->value('id'),
            'permission_id' => (string) DB::table('permissions')->where('name', 'admin.company.manage')->value('id'),
            'permission_code' => 'admin.company.manage', 'tenant_id' => null, 'revoked_by_actor' => 'test',
            'reason' => 'UAT 17f owner authority case', 'revoked_at' => now()->subDay(),
        ]);
        Cache::flush();
        $this->assertSame([], $this->listed($this->people['super_admin']), 'super_admin without admin.company.manage is not the Owner');
    }
}
