<?php

declare(strict_types=1);

namespace Tests\Feature\Recovery;

use App\Http\Middleware\VerifyCsrfToken;
use App\Models\Project;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Group;
use Src\RBAC\Models\Role;
use Tests\TestCase;
use Tests\Traits\JoinsProjects;
use Tests\Traits\RecoveryTenantFixtures;

/**
 * OWN-2026-024 legacy-route sweep (owner 2026-12-09: "Kiểm tra ngay"; independent review F1).
 *
 * GET / PUT / DELETE /projects/{project} (legacy JSON closures) took the project through implicit route-model binding,
 * which runs before tenant.isolation sets the company, so a user of company B could read and rename a project of
 * company A. They now resolve the project in the signed-in user's company by its exact stored id; anything else is 404.
 */
#[Group('uat-recovery-16')]
class UatRecovery16bLegacyProjectRoutesTenantTest extends TestCase
{
    use JoinsProjects;
    use RefreshDatabase;
    use RecoveryTenantFixtures;

    private Tenant $a;

    private Tenant $b;

    private User $pmA;

    private User $pmB;

    private Project $projectA;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware(VerifyCsrfToken::class);
        Artisan::call('production:rbac');
        Cache::flush();
        $this->a = Tenant::factory()->create();
        $this->b = Tenant::factory()->create();
        $this->pmA = $this->persona($this->a, ['Project Manager']);
        $this->pmB = $this->persona($this->b, ['Project Manager']);
        $this->projectA = $this->makeProject($this->a, 'Dự án bí mật công ty A', ['pm_id' => (string) $this->pmA->id, 'description' => 'Mô tả nội bộ A']);
    }

    /** A test-only role that can delete projects (no production grant changes). */
    private function deleter(Tenant $tenant): User
    {
        $role = Role::query()->create(['name' => 'test-project-deleter', 'scope' => 'system', 'is_active' => true]);
        $ids = DB::table('permissions')->whereIn('name', ['project.view', 'project.delete'])->pluck('id')->map(fn ($id) => (string) $id)->all();
        $role->permissions()->syncWithoutDetaching($ids);
        Cache::flush();

        return $this->persona($tenant, ['test-project-deleter']);
    }

    private function storedName(): string
    {
        return (string) DB::table('projects')->where('id', $this->projectA->id)->value('name');
    }

    public function test_another_company_cannot_read_the_project(): void
    {
        $res = $this->actingAs($this->pmB)->getJson('/projects/' . $this->projectA->id);

        $this->assertSame(404, $res->getStatusCode(), (string) $res->getContent());
        $this->assertStringNotContainsString('Dự án bí mật công ty A', (string) $res->getContent());
        $this->assertStringNotContainsString('Mô tả nội bộ A', (string) $res->getContent());
    }

    public function test_another_company_cannot_update_the_project(): void
    {
        $res = $this->actingAs($this->pmB)->putJson('/projects/' . $this->projectA->id, ['name' => 'HACKED']);

        $this->assertSame(404, $res->getStatusCode(), (string) $res->getContent());
        $this->assertSame('Dự án bí mật công ty A', $this->storedName());
    }

    public function test_another_company_cannot_delete_the_project(): void
    {
        $res = $this->actingAs($this->deleter($this->b))->deleteJson('/projects/' . $this->projectA->id);

        $this->assertSame(404, $res->getStatusCode(), (string) $res->getContent());
        $this->assertNull(DB::table('projects')->where('id', $this->projectA->id)->value('deleted_at'));
    }

    public function test_a_case_changed_or_unknown_id_is_not_found(): void
    {
        $id = (string) $this->projectA->id;
        $variant = strtolower($id) !== $id ? strtolower($id) : strtoupper($id);
        foreach ([$variant, '01JZZZZZZZZZZZZZZZZZZZZZZZ'] as $probe) {
            $this->assertSame(404, $this->actingAs($this->pmA)->getJson('/projects/' . $probe)->getStatusCode(), $probe);
            $this->assertSame(404, $this->actingAs($this->pmA)->putJson('/projects/' . $probe, ['name' => 'X'])->getStatusCode(), $probe);
        }
        $this->assertSame('Dự án bí mật công ty A', $this->storedName());
    }

    public function test_the_same_company_still_reads_updates_and_deletes(): void
    {
        $this->actingAs($this->pmA)->getJson('/projects/' . $this->projectA->id)
            ->assertOk()->assertJsonPath('id', (string) $this->projectA->id);

        $this->actingAs($this->pmA)->putJson('/projects/' . $this->projectA->id, ['name' => 'Tên mới'])->assertOk();
        $this->assertSame('Tên mới', $this->storedName());

        $deleter = $this->deleter($this->a);
        $this->joinProject($this->projectA, $deleter); // OWN-2026-024 S0.29: a project is changed by who may see it
        $this->actingAs($deleter)->deleteJson('/projects/' . $this->projectA->id)->assertOk();
        $this->assertNotNull(DB::table('projects')->where('id', $this->projectA->id)->value('deleted_at'));
    }
}
