<?php

declare(strict_types=1);

namespace Tests\Feature\Recovery;

use App\Http\Controllers\Api\SimpleDocumentController;
use App\Http\Controllers\Web\DocumentController;
use App\Http\Middleware\VerifyCsrfToken;
use App\Models\DesignItem;
use App\Models\Permission;
use App\Models\Project;
use App\Models\Rfi;
use App\Models\Role;
use App\Models\Task;
use App\Models\Tenant;
use App\Models\User;
use App\Models\WorkInstance;
use App\Models\WorkInstanceStep;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use Tests\TestCase;
use Tests\Traits\RecoveryTenantFixtures;

/**
 * UAT RECOVERY 18zh — OWN-2026-024 S0.55: documents, notifications and work steps take only ids of the user's own company.
 *
 * Contract: a project of another company or a hidden one, and a person of another company, are refused exactly like a missing one.
 */
#[Group('uat-recovery-18')]
class UatRecovery18zhS55OtherCompanyIdsTest extends TestCase
{
    use RefreshDatabase;
    use RecoveryTenantFixtures;

    private Tenant $a;

    private User $owner;

    private User $colleague;

    /** @var array<string, string> */
    private array $projects;

    /** @var array<string, string> */
    private array $people;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware(VerifyCsrfToken::class);
        $this->useTheRealAddresses();
        Storage::fake('local');
        Artisan::call('production:rbac');
        $this->a = Tenant::factory()->create();
        $b = Tenant::factory()->create();
        $this->owner = $this->persona($this->a, ['super_admin']);
        $this->colleague = $this->persona($this->a, ['Project Member']);
        $hidden = $this->makeProject($this->a, 'A-HIDDEN');
        $this->projects = [
            'own' => (string) $this->makeProject($this->a, 'A-OWN')->id,
            'foreign' => (string) $this->makeProject($b, 'B-SECRET')->id,
            'hidden' => (string) $hidden->id,
            'missing' => (string) Str::ulid(),
        ];
        $hidden->delete();
        $this->people = ['own' => (string) $this->colleague->id, 'foreign' => (string) $this->persona($b, ['super_admin'])->id, 'missing' => (string) Str::ulid()];
    }

    /**
     * With app.debug on at boot (CI), routes/debug_api.php replaces POST api/documents with a stub that stores nothing; production
     * never loads it. Registering the real file again puts the production routes back (as in UatRecovery17rS17ApiListsTest).
     */
    private function useTheRealAddresses(): void
    {
        Route::middleware('api')->prefix('api')->group(base_path('routes/api.php'));
        foreach (self::documentAddresses() as [$address]) {
            $controller = $address === '/app/documents' ? DocumentController::class : SimpleDocumentController::class;
            $this->assertSame($controller . '@store', Route::getRoutes()->match(Request::create($address, 'POST'))->getActionName(), "$address is the real address");
        }
    }

    /** @return array<string, array{0: string}> */
    public static function documentAddresses(): array
    {
        return [
            'page' => ['/app/documents'],
            'zena' => ['/api/zena/documents'],
            'v1' => ['/api/v1/documents'], // ssot-allow-hardcode (unnamed v1 compatibility route)
            'api' => ['/api/documents'], // ssot-allow-hardcode (unnamed compatibility route)
            'simple' => ['/api/documents-simple'], // ssot-allow-hardcode (unnamed compatibility route)
        ];
    }

    #[DataProvider('documentAddresses')]
    public function test_a_document_goes_only_into_a_project_of_the_company(string $address): void
    {
        $answers = [];
        foreach (['foreign', 'hidden', 'missing'] as $which) {
            $answers[$which] = $this->answer($this->upload($address, $this->projects[$which]));
        }
        $this->assertSame([$answers['missing'], $answers['missing']], [$answers['foreign'], $answers['hidden']]);
        $this->assertSame(0, DB::table('documents')->count());
        $this->assertSame([], Storage::disk('local')->allFiles());

        $this->upload($address, $this->projects['own']);
        $this->assertSame([$this->projects['own']], DB::table('documents')->pluck('project_id')->all());
    }

    public function test_a_notification_goes_only_to_a_person_of_the_company(): void
    {
        $send = fn (string $which): TestResponse => $this->callAs($this->owner, 'POST', route('api.zena.notifications.store', [], false), [
            'user_id' => $this->people[$which], 'type' => 'task_assigned', 'title' => 'Việc mới', 'message' => 'Nội dung', 'priority' => 'normal',
        ]);

        $foreign = $send('foreign');
        $this->assertSame(422, $foreign->getStatusCode(), (string) $foreign->getContent());
        $this->assertSame($this->responseShape($send('missing')), $this->responseShape($foreign));
        $this->assertSame(0, DB::table('notifications')->count());

        $send('own')->assertCreated();
        $this->assertSame([$this->people['own']], DB::table('notifications')->pluck('user_id')->all());
    }

    public function test_a_work_step_is_given_only_to_a_person_of_the_company(): void
    {
        $step = $this->step();
        $give = fn (string $which): TestResponse => $this->callAs($this->owner, 'PATCH', "/api/zena/work-instances/{$step->work_instance_id}/steps/{$step->id}", ['assignee_id' => $this->people[$which]]);

        $foreign = $give('foreign');
        $this->assertSame(422, $foreign->getStatusCode(), (string) $foreign->getContent());
        $this->assertSame($this->responseShape($give('missing')), $this->responseShape($foreign));
        $this->assertNull($step->refresh()->assignee_id);

        $give('own')->assertOk();
        $this->assertSame($this->people['own'], (string) $step->refresh()->assignee_id);
    }

    public function test_the_approval_of_a_step_names_only_a_person_of_the_company(): void
    {
        $step = $this->step();
        $approve = fn (string $which): TestResponse => $this->callAs($this->owner, 'POST', "/api/zena/work-instances/{$step->work_instance_id}/steps/{$step->id}/approve", ['decision' => 'approved', 'requested_by' => $this->people[$which]]);

        $foreign = $approve('foreign');
        $this->assertSame(422, $foreign->getStatusCode(), (string) $foreign->getContent());
        $this->assertSame($this->responseShape($approve('missing')), $this->responseShape($foreign));
        $this->assertSame([0, 'pending'], [DB::table('approvals')->count(), $step->refresh()->status]);

        $approve('own')->assertCreated();
        $this->assertSame([$this->people['own']], DB::table('approvals')->pluck('requested_by')->all());
    }

    public function test_naming_a_person_of_another_company_is_answered_like_naming_a_missing_one(): void
    {
        $tenant = ['tenant_id' => (string) $this->a->id, 'project_id' => $this->projects['own']];
        $this->addParticipant(Project::query()->findOrFail($this->projects['own']), $this->colleague);
        DB::table('projects')->where('id', $this->projects['own'])->update(['pm_id' => (string) $this->owner->id]);
        $task = (string) Task::factory()->create($tenant)->id;
        // No role holds task.assign by default; it is given here so that the request reaches the check of the person.
        $permission = Permission::query()->firstOrCreate(['code' => 'task.assign'], ['name' => 'task.assign', 'module' => 'task', 'action' => 'assign']);
        Role::query()->where('name', 'super_admin')->firstOrFail()->permissions()->syncWithoutDetaching([$permission->id]);
        $rfi = (string) Rfi::factory()->create($tenant + ['status' => 'open'])->id;
        $before = $this->snapshotTables('task_assignments', 'rfis', 'rfi_escalations');

        $requests = [
            ["/api/dashboard/tasks/$task/assignments", 'user_id', ['role' => 'assignee', 'split_percent' => 10]],
            ['/api/v1/task-assignments', 'user_id', ['task_id' => $task, 'role' => 'assignee', 'split_percent' => 10]],
            ["/api/zena/rfis/$rfi/escalate", 'escalated_to', ['escalation_reason' => 'Cần trả lời']],
        ];
        foreach ($requests as [$uri, $field, $body]) {
            $foreign = $this->callAs($this->owner, 'POST', $uri, $body + [$field => $this->people['foreign']]);
            $missing = $this->callAs($this->owner, 'POST', $uri, $body + [$field => $this->people['missing']]);
            $this->assertSame(422, $foreign->getStatusCode(), $uri . $foreign->getContent());
            $this->assertSame($this->responseShape($missing), $this->responseShape($foreign), $uri);
        }
        $this->assertSame($before, $this->snapshotTables('task_assignments', 'rfis', 'rfi_escalations'));
    }

    /** The user leads the hidden project, so nothing but its being hidden refuses it. */
    public function test_a_template_or_a_suggestion_is_not_used_on_a_hidden_project(): void
    {
        DB::table('projects')->where('id', $this->projects['hidden'])->update(['pm_id' => (string) $this->owner->id]);
        $id = (string) Str::ulid();
        foreach (["/api/work-templates/$id/apply" => [], "/api/templates/$id/apply" => ['mode' => 'full'], '/operator/design-items/suggest-description' => ['item_type' => DesignItem::VALID_TYPES[0]]] as $uri => $body) {
            $answers = [];
            foreach (['missing', 'foreign', 'hidden', 'own'] as $which) {
                $this->actingAs($this->owner, 'web');
                $answers[$which] = $this->responseShape($this->callAs($this->owner, 'POST', $uri, $body + ['project_id' => $this->projects[$which]]));
            }
            $this->assertStringStartsWith('422 ', $answers['missing'], $uri);
            $this->assertSame([$answers['missing'], $answers['missing']], [$answers['foreign'], $answers['hidden']], $uri);
            $this->assertNotSame($answers['missing'], $answers['own'], $uri);
        }
    }

    public function test_a_list_in_place_of_a_person_is_refused_without_a_server_error(): void
    {
        $step = $this->step();
        $list = [$this->people['own']];
        $uri = "/api/zena/work-instances/{$step->work_instance_id}/steps/{$step->id}";
        $this->callAs($this->owner, 'POST', route('api.zena.notifications.store', [], false), ['user_id' => $list, 'type' => 'task_assigned', 'title' => 'Việc', 'message' => 'x', 'priority' => 'normal'])->assertUnprocessable();
        $this->callAs($this->owner, 'PATCH', $uri, ['assignee_id' => $list])->assertUnprocessable();
        $this->callAs($this->owner, 'POST', "$uri/approve", ['decision' => 'approved', 'requested_by' => $list])->assertUnprocessable();
    }

    /** The dashboard answers by its own project scope; the answer no longer tells whether a project of another company exists. */
    public function test_the_dashboard_answers_a_project_out_of_reach_like_a_missing_one(): void
    {
        $base = '/api/v1/dashboard/role-based';
        $owner = $this->persona($this->a, ['super_admin'], 'system_admin'); // the dashboard still needs a known legacy role
        $requests = [['POST', '/switch-project', 404], ['GET', '', 403], ['GET', '/widgets', 403], ['GET', '/metrics', 200], ['GET', '/alerts', 200], ['GET', '/summary', 200], ['GET', '/project-context', 200]];
        foreach ($requests as [$method, $path, $status]) {
            $ask = function (string $id) use ($method, $base, $path, $owner): TestResponse {
                $this->travelTo('2026-12-31 08:00:00');

                return $method === 'POST' ? $this->callAs($owner, 'POST', $base . $path, ['project_id' => $id]) : $this->callAs($owner, 'GET', $base . $path . '?project_id=' . $id);
            };
            $missing = $ask($this->projects['missing']);
            $this->assertSame($status, $missing->getStatusCode(), $path . $missing->getContent());
            foreach (['foreign', 'hidden'] as $which) {
                $this->assertSame($this->responseShape($missing), $this->responseShape($ask($this->projects[$which])), "$path $which");
            }
            $this->assertSame(422, $ask('khong-phai-ma')->getStatusCode(), $path);
            $this->assertSame(200, $ask($this->projects['own'])->getStatusCode(), $path);
        }
    }

    private function upload(string $address, string $projectId): TestResponse
    {
        $this->app['auth']->forgetGuards();
        \Laravel\Sanctum\Sanctum::actingAs($this->owner);
        $this->actingAs($this->owner, 'api')->actingAs($this->owner, 'web');
        $this->app['session']->forget('errors');

        return $this->withHeaders(['X-Tenant-ID' => (string) $this->a->id, 'Accept' => 'application/json'])->post($address, [
            'title' => 'Bản vẽ', 'project_id' => $projectId, 'document_type' => 'drawing',
            'file' => UploadedFile::fake()->createWithContent('ban-ve.pdf', "%PDF-1.4\n1 0 obj<<>>endobj\ntrailer<<>>\n%%EOF\n"),
        ]);
    }

    private function answer(TestResponse $response): string
    {
        return $this->responseShape($response) . json_encode(session('errors')?->getBag('default')->toArray());
    }

    private function step(): WorkInstanceStep
    {
        $tenant = ['tenant_id' => (string) $this->a->id];
        $instance = WorkInstance::factory()->create($tenant + ['project_id' => $this->projects['own'], 'created_by' => (string) $this->owner->id]);

        return WorkInstanceStep::factory()->create($tenant + ['work_instance_id' => (string) $instance->id]);
    }
}
