<?php

declare(strict_types=1);

namespace Tests\Feature\Recovery;

use App\Http\Middleware\RoleBasedAccessControlMiddleware;
use App\Models\Project;
use App\Models\Tenant;
use App\Models\User;
use App\Support\ImportFileReader;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use Tests\TestCase;
use Tests\Traits\RecoveryTenantFixtures;
use Tests\Traits\TenantUserFactoryTrait;

/**
 * UAT RECOVERY 18z — OWN-2026-024 S0.46: the page to import users, projects and tasks from a file.
 *
 * Contract: the page needs the same permission as /api/auth/bulk/import/*, tasks go only into a project the person may create
 * tasks in, a refused file stores nothing and names its rows, and the sample files carry the columns the import reads.
 */
#[Group('uat-recovery-18')]
class UatRecovery18zS46ImportPageTest extends TestCase
{
    use RefreshDatabase;
    use RecoveryTenantFixtures;
    use TenantUserFactoryTrait;

    private Tenant $a;

    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();
        Artisan::call('production:rbac');
        $this->a = Tenant::factory()->create();
        $this->owner = $this->persona($this->a, ['super_admin']);
    }

    /** @param array<string, mixed> $body */
    private function form(string $uri, array $body): TestResponse
    {
        return $this->withSession(['_token' => 'zi'])->post($uri, $body + ['_token' => 'zi']);
    }

    /** @param array<string, mixed> $body */
    private function send(User $as, string $type, string $csv, array $body = [], string $name = 'rows.csv'): TestResponse
    {
        return $this->actingAs($as)->form('/app/admin/import', $body + ['type' => $type, 'file' => UploadedFile::fake()->createWithContent($name, $csv)]);
    }

    private function revoke(string $code): void
    {
        DB::table('role_permissions')->where('role_id', DB::table('roles')->where('name', 'super_admin')->value('id'))
            ->where('permission_id', DB::table('permissions')->where('code', $code)->value('id'))->delete();
    }

    public function test_the_owner_sees_the_page_in_the_menu_and_imports_projects(): void
    {
        $this->actingAs($this->owner)->get('/app/admin/import')->assertOk()->assertSee('data-testid="import-form"', false)->assertSee('Nhập từ tệp');
        $this->get('/app/admin/users')->assertOk()->assertSee(route('app.admin.import'), false);

        $this->send($this->owner, 'projects', "name,description,Extra\nNhà A,x,1\nNhà B,y,\n")->assertRedirect(route('app.admin.import'));
        $this->assertSame(2, Project::query()->withoutGlobalScopes()->where('tenant_id', $this->a->id)->whereIn('name', ['Nhà A', 'Nhà B'])->count());
        $this->get('/app/admin/import')->assertSee('Đã nhập 2 dòng (Dự án).')->assertSee('Các cột không dùng đến: Extra.');
        $this->get('/app/admin/import')->assertDontSee('Đã nhập 2 dòng');
    }

    public function test_a_wrong_row_stores_nothing_and_is_shown_escaped(): void
    {
        $before = DB::table('projects')->count();
        $this->send($this->owner, 'projects', "name,description,status\nGood,x,\nBad,x,<b>open</b>\n")->assertRedirect(route('app.admin.import'));
        $this->assertSame($before, DB::table('projects')->count());
        $page = $this->get('/app/admin/import')->assertSee('data-testid="import-refused"', false)->assertSee('status không hợp lệ')->assertDontSee('<b>open</b>', false);
        $this->assertMatchesRegularExpression('~<td>3</td>\s*<td>~', (string) $page->getContent());
        $this->assertMatchesRegularExpression('~<option value="projects"\s+selected~', (string) $page->getContent(), 'the kind stays chosen');
    }

    public function test_many_wrong_rows_are_cut_and_counted(): void
    {
        $this->send($this->owner, 'projects', "name,description\n" . str_repeat("Only a name,\n", 60));
        $this->get('/app/admin/import')->assertSee('Còn 10 lỗi khác.');
    }

    public function test_users_arrive_without_a_role_and_can_be_given_one(): void
    {
        $this->send($this->owner, 'users', "name,email\nAn,an@example.test\n")->assertRedirect();
        $an = User::query()->where('email', 'an@example.test')->firstOrFail();
        $this->assertSame([(string) $this->a->id, 0], [(string) $an->tenant_id, $an->roles()->count()]);
        $this->get('/app/admin/import')->assertSee('Người mới chưa có vai trò');
        $this->form("/app/admin/users/{$an->id}/role", ['role' => 'Project Member'])->assertSessionHasNoErrors();
        $this->assertSame(['Project Member'], $an->roles()->pluck('name')->all());
    }

    public function test_tasks_go_only_into_a_project_the_person_may_create_tasks_in(): void
    {
        $mine = Project::factory()->create(['tenant_id' => $this->a->id, 'name' => 'Dự án của tôi', 'pm_id' => $this->owner->id]);
        $joined = Project::factory()->create(['tenant_id' => $this->a->id, 'name' => 'Dự án tham gia', 'pm_id' => null]);
        $this->addParticipant($joined, $this->owner);
        $other = Project::factory()->create(['tenant_id' => $this->a->id, 'name' => 'Dự án người khác', 'pm_id' => null]);
        $foreign = Project::factory()->create(['tenant_id' => Tenant::factory()->create()->id, 'name' => 'Công ty khác', 'pm_id' => $this->owner->id]);

        $this->actingAs($this->owner)->get('/app/admin/import')->assertSee('Dự án của tôi')->assertSee('Dự án tham gia')->assertDontSee('Dự án người khác')->assertDontSee('Công ty khác');
        $left = Project::factory()->create(['tenant_id' => $this->a->id, 'name' => 'Dự án đã rời', 'pm_id' => null]);
        $this->addParticipant($left, $this->owner);
        DB::table('project_user_roles')->where('project_id', $left->id)->update(['deleted_at' => now()]);
        $this->get('/app/admin/import')->assertDontSee('Dự án đã rời');
        foreach ([$other->id, $foreign->id, $left->id, 'nothing'] as $id) {
            $this->send($this->owner, 'tasks', "title,description\nT,x\n", ['project_id' => (string) $id])->assertSessionHas('import_refused', fn (array $r): bool => $r['message'] === 'Chọn một dự án mà bạn được tạo công việc.');
        }
        $this->send($this->owner, 'tasks', "title,description\nT,x\n")->assertSessionHasErrors('project_id');
        $this->assertSame(0, DB::table('tasks')->where('name', 'T')->count());

        foreach ([$mine, $joined] as $project) {
            $this->send($this->owner, 'tasks', "title,description\nT,x\n", ['project_id' => (string) $project->id])->assertSessionHas('import_done');
            $this->assertSame(1, DB::table('tasks')->where('name', 'T')->where('project_id', $project->id)->count());
        }
    }

    public function test_others_and_a_withdrawn_permission_are_refused(): void
    {
        foreach (['Finance', 'Project Manager', 'site_engineer', 'Project Member'] as $role) {
            $user = $this->persona($this->a, [$role]);
            $this->assertNotSame(200, $this->actingAs($user)->get('/app/admin/import')->getStatusCode(), $role);
            $this->assertNotSame(419, $this->send($user, 'projects', "name,description\nX,x\n")->getStatusCode());
            $this->get('/app/projects')->assertDontSee(route('app.admin.import'), false);
        }
        $this->revoke('auth.bulk.manage');
        $this->app['auth']->forgetGuards();
        $owner = $this->owner->fresh();
        $this->assertNotSame(200, $this->actingAs($owner)->get('/app/admin/import')->getStatusCode());
        $this->send($owner, 'projects', "name,description\nX,x\n");
        $this->assertSame(0, DB::table('projects')->where('name', 'X')->count());
    }

    public function test_the_page_has_the_gates_of_the_address_and_its_own_check(): void
    {
        // The address also asks for a role of its general gate: the permission alone does not open the page either.
        $pm = $this->persona($this->a, ['Project Manager']);
        DB::table('role_permissions')->insert(['role_id' => DB::table('roles')->where('name', 'Project Manager')->value('id'), 'permission_id' => DB::table('permissions')->where('code', 'auth.bulk.manage')->value('id')]);
        $this->assertTrue($pm->fresh()->hasPermission('auth.bulk.manage'));
        $this->send($pm->fresh(), 'users', "name,email\nX,x@example.test\n");
        $this->assertSame(0, User::query()->where('email', 'x@example.test')->count());
        $this->assertNotSame(200, $this->get('/app/admin/import')->getStatusCode());

        $this->withoutMiddleware(RoleBasedAccessControlMiddleware::class);
        $member = $this->persona($this->a, ['Project Member']);
        $this->actingAs($member)->get('/app/admin/import')->assertForbidden();
        $this->get('/app/admin/import/template/users')->assertForbidden();
        $this->send($member, 'users', "name,email\nX,x@example.test\n")->assertForbidden();
    }

    public function test_a_refused_person_ends_on_a_page_and_not_in_a_circle(): void
    {
        $permission = DB::table('permissions')->where('code', 'auth.bulk.manage')->value('id');
        $pm = $this->persona($this->a, ['Project Manager']);
        DB::table('role_permissions')->insert(['role_id' => DB::table('roles')->where('name', 'Project Manager')->value('id'), 'permission_id' => $permission]);
        $engineer = $this->persona($this->a, ['site_engineer']);
        $this->revoke('auth.bulk.manage');
        // Refused by the second gate, by the second gate, and by the first; sent from the page itself, as the form is.
        foreach ([$this->owner->fresh(), $engineer, $pm->fresh()] as $i => $user) {
            foreach (['get', 'post'] as $method) {
                $this->flushSession();
                $this->actingAs($user)->withHeaders(['Referer' => url('/app/admin/import')]);
                $response = $method === 'get' ? $this->get('/app/admin/import') : $this->send($user, 'users', "name,email\nX,x@example.test\n");
                for ($step = 0; $step < 6 && $response->isRedirect(); $step++) {
                    $response = $this->get((string) $response->headers->get('Location'));
                }
                $this->assertSame(403, $response->getStatusCode(), "person {$i}, {$method}");
                $response->assertSee('Chưa có quyền truy cập');
            }
        }
    }

    public function test_a_post_without_the_form_token_is_refused_and_long_values_are_cut_or_refused(): void
    {
        $this->autoAppendCsrfToken = false; // the test base would add it
        $this->actingAs($this->owner)->withSession(['_token' => 'zi'])->post('/app/admin/import', ['type' => 'users'])->assertStatus(419);
        $this->autoAppendCsrfToken = true;
        $this->send($this->owner, 'tasks', "title,description\nT,x\n", ['project_id' => str_repeat('x', 65)])->assertSessionHasErrors('project_id');
        $this->send($this->owner, 'projects', 'name,description,' . str_repeat('ế', 5000) . "\nA,x,\n")
            ->assertSessionHas('import_done', fn (array $d): bool => mb_strlen($d['ignored'][0]) <= 63);
    }

    public function test_a_kind_without_its_own_permission_is_not_offered(): void
    {
        $this->revoke('project.create');
        $this->revoke('task.create');
        $owner = $this->owner->fresh();
        $this->actingAs($owner)->get('/app/admin/import')->assertOk()->assertDontSee('<option value="projects"', false)->assertDontSee('import_project', false)->assertSee('<option value="users"', false);
        $this->send($owner, 'projects', "name,description\nX,x\n")->assertSessionHasErrors('type');
        $this->assertSame(0, DB::table('projects')->where('name', 'X')->count());
        $this->get('/app/admin/import/template/projects')->assertNotFound();
    }

    public function test_a_missing_or_wrong_file_is_explained(): void
    {
        $this->actingAs($this->owner)->form('/app/admin/import', ['type' => 'projects'])->assertSessionHasErrors(['file' => 'Chọn một tệp.']);
        $this->send($this->owner, 'projects', 'x', [], 'rows.pdf')->assertSessionHasErrors(['file' => 'Tệp phải là .xlsx hoặc .csv.']);
        $this->form('/app/admin/import', ['type' => 'projects', 'file' => UploadedFile::fake()->create('big.csv', 9217)])->assertSessionHasErrors('file');
        $this->send($this->owner, 'projects', 'not a zip', [], 'rows.xlsx')->assertSessionHas('import_refused');
        $this->form('/app/admin/import', ['type' => ['x'], 'project_id' => ['x'], 'file' => 'x'])->assertSessionHasErrors(['type', 'project_id', 'file']);
    }

    /** @return array<string, array{0: string, 1: array<string, string>}> */
    public static function templates(): array
    {
        return [
            'projects' => ['projects', ['Project Name' => 'Mẫu', 'Code' => 'M-1', 'Description' => 'x', 'Status' => 'planning', 'Priority' => 'high', 'Start Date' => '11/01/2027', 'End Date' => '30/06/2027', 'Budget' => '5']],
            'tasks' => ['tasks', ['Task Title' => 'Mẫu', 'Description' => 'x', 'Status' => 'pending', 'Priority' => 'critical', 'Start Date' => '11/01/2027', 'Due Date' => '15/01/2027', 'Estimated_Hours' => '16']],
            'users' => ['users', ['Name' => 'Mẫu', 'Email' => 'mau@example.test', 'Phone' => '0900000001', 'Department' => 'x', 'Job_Title' => 'x']],
        ];
    }

    /** @param array<string, string> $row */
    #[DataProvider('templates')]
    public function test_the_sample_file_has_exactly_columns_the_import_reads(string $type, array $row): void
    {
        $project = Project::factory()->create(['tenant_id' => $this->a->id, 'pm_id' => $this->owner->id]);
        $this->actingAs($this->owner)->get("/app/admin/import/template/{$type}")->assertOk()->assertDownload();
        $path = resource_path("import-templates/{$type}.xlsx");
        $sheet = ImportFileReader::rows($path, 'xlsx', 10);
        $this->assertSame([1], array_keys($sheet), 'only the heading: an untouched sample imports nothing');
        $this->assertSame(array_keys($row), array_values($sheet[1]));

        $this->send($this->owner, $type, (string) file_get_contents($path), ['project_id' => (string) $project->id], 'mau.xlsx')
            ->assertSessionHas('import_refused', fn (array $r): bool => str_contains($r['message'], 'ít nhất một dòng dữ liệu'));
        $this->send($this->owner, $type, implode(',', array_keys($row)) . "\n" . implode(',', $row) . "\n", ['project_id' => (string) $project->id])
            ->assertSessionHas('import_done', fn (array $d): bool => $d['count'] === 1 && $d['ignored'] === []);
    }
}
