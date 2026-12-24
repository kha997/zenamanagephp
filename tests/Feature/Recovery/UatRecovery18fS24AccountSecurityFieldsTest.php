<?php

declare(strict_types=1);

namespace Tests\Feature\Recovery;

use App\Models\ChangeRequest;
use App\Models\Document;
use App\Models\Submittal;
use App\Models\Task;
use App\Models\TaskAssignment;
use App\Models\Team;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Route;
use PHPUnit\Framework\Attributes\Group;
use Tests\TestCase;
use Tests\Traits\RecoveryTenantFixtures;

/**
 * OWN-2026-024 S0.24 (Owner, 2026-12-23, relayed: "Làm tiếp luôn").
 *
 * No answer carries a user's sign-in secrets: the two-factor secret, recovery codes, password history, e-mail tokens and the
 * single sign-on identity. The code that signs people in still reads them. Every value below is a made-up marker.
 */
#[Group('uat-recovery-18')]
class UatRecovery18fS24AccountSecurityFieldsTest extends TestCase
{
    use RefreshDatabase;
    use RecoveryTenantFixtures;

    private const MARK = 'ZESECRETMARK';

    private const SECRET_COLUMNS = [
        'mfa_secret', 'mfa_recovery_codes', 'password_history', 'email_verification_token', 'email_change_token',
        'oidc_subject_id', 'oidc_data', 'saml_name_id', 'saml_data',
    ];

    private const JSON_COLUMNS = ['mfa_recovery_codes', 'password_history', 'oidc_data', 'saml_data'];

    /** Answers that carried the columns before (measured). */
    private const ANSWERS = [
        '/api/users', '/api/users/{user}', '/api/projects', '/api/projects/{project}', '/api/zena/projects', '/api/zena/projects/{project}', '/api/zena/auth-test',
        '/api/teams/{team}/members',
    ];

    /** Matched by its name only: a CRM account is a customer company, not a user. */
    private const PEOPLE_ADDRESSES_NOT_REACHED = ['/api/zena/crm/accounts/{id}'];

    private User $owner;

    private User $member;

    /** @var array<string, string> resource segment => id */
    private array $records = [];

    protected function setUp(): void
    {
        parent::setUp();
        Artisan::call('production:rbac');
        Cache::flush();
        $tenant = Tenant::factory()->create();
        $this->owner = $this->persona($tenant, ['super_admin']);
        $this->member = $this->persona($tenant, ['Project Member']);
        $project = $this->makeProject($tenant, 'Dự án Ze', ['pm_id' => (string) $this->member->id]);
        $this->addParticipant($project, $this->owner);
        $this->addParticipant($project, $this->member);
        $in = ['tenant_id' => (string) $tenant->id, 'project_id' => (string) $project->id];
        $this->records = [
            'users' => (string) $this->member->id,
            'users-v2' => (string) $this->member->id,
            'projects' => (string) $project->id,
            'tasks' => (string) Task::factory()->create($in + ['assigned_to' => (string) $this->member->id, 'created_by' => (string) $this->owner->id])->id,
            'change-requests' => (string) ChangeRequest::factory()->create($in + ['requested_by' => (string) $this->member->id])->id,
            'documents' => (string) Document::factory()->create($in + ['uploaded_by' => (string) $this->member->id])->id,
            'submittals' => (string) Submittal::factory()->create($in + ['submitted_by' => (string) $this->member->id, 'created_by' => (string) $this->member->id])->id,
        ];
        $team = Team::factory()->create(['tenant_id' => (string) $tenant->id, 'team_lead_id' => (string) $this->owner->id, 'created_by' => (string) $this->owner->id, 'updated_by' => (string) $this->owner->id]);
        DB::table('team_members')->insert(['team_id' => (string) $team->id, 'user_id' => (string) $this->member->id, 'role' => Team::ROLE_LEAD, 'joined_at' => now(), 'created_at' => now(), 'updated_at' => now()]);
        $this->records['teams'] = (string) $team->id;
        $this->records['task-assignments'] = (string) TaskAssignment::factory()->create(['tenant_id' => (string) $tenant->id, 'task_id' => $this->records['tasks'], 'user_id' => (string) $this->member->id])->id;
        $row = ['remember_token' => self::MARK . '-remember_token'];
        foreach (self::SECRET_COLUMNS as $column) {
            $mark = self::MARK . '-' . $column;
            $row[$column] = in_array($column, self::JSON_COLUMNS, true) ? json_encode([$mark]) : $mark;
        }
        DB::table('users')->update($row);
    }

    /** @return list<string> the secret field names (as JSON keys) or markers found in $text */
    private function secretsIn(string $text): array
    {
        return array_values(array_filter(
            [self::MARK, ...array_map(static fn (string $column): string => '"' . $column . '"', [...self::SECRET_COLUMNS, 'password', 'remember_token'])],
            static fn (string $needle): bool => str_contains($text, $needle),
        ));
    }

    /** The address with the ids of real records in place; a `{` left over means no such record was made. */
    private function fill(string $uri): string
    {
        foreach ($this->records as $resource => $id) {
            $uri = (string) preg_replace('#/' . $resource . '/\{[a-zA-Z_]+\??\}#', '/' . $resource . '/' . $id, $uri);
        }

        return $uri;
    }

    public function test_answers_with_a_user_leave_out_its_sign_in_secrets(): void
    {
        $leaks = [];
        foreach (self::ANSWERS as $uri) {
            $response = $this->callAs($this->owner, 'GET', $this->fill($uri));
            $body = (string) $response->getContent();
            $this->assertSame(200, $response->getStatusCode(), $uri . ' ' . substr($body, 0, 300));
            $this->assertStringContainsString((string) ($uri === '/api/zena/auth-test' ? $this->owner : $this->member)->email, $body, $uri . ' still shows the member');
            if (($found = $this->secretsIn($body)) !== []) {
                $leaks[$uri] = $found;
            }
        }
        $this->assertSame([], $leaks);
    }

    /** Every GET address of the API that needs nothing but the records made above; the addresses about people it cannot fill are named. */
    public function test_no_readable_api_address_carries_a_sign_in_secret(): void
    {
        $leaks = [];
        $answered = 0;
        $peopleNotReached = [];
        foreach (Route::getRoutes() as $route) {
            $uri = '/' . $route->uri();
            if (!in_array('GET', $route->methods(), true) || !str_starts_with($uri, '/api')) {
                continue;
            }
            $address = $this->fill($uri);
            if (str_contains($address, '{')) {
                if (preg_match('/user|member|team|profile|assign|people|staff|account/i', $uri) === 1) {
                    $peopleNotReached[] = $uri;
                }
                continue;
            }
            $response = $this->callAs($this->owner, 'GET', $address);
            $answered += $response->getStatusCode() === 200 ? 1 : 0;
            if ($this->secretsIn((string) $response->getContent()) !== []) {
                $leaks[] = $uri;
            }
        }
        $this->assertGreaterThan(50, $answered, 'the sweep reached real answers');
        $this->assertSame([], $leaks);
        $this->assertSame(self::PEOPLE_ADDRESSES_NOT_REACHED, $peopleNotReached, 'a new address about people must be reached or judged by hand');
    }

    /** The members of a team: who they are and their place in the team, no other column of the users table. */
    public function test_team_members_show_named_fields_only(): void
    {
        $response = $this->callAs($this->owner, 'GET', $this->fill('/api/teams/{team}/members'));
        $this->assertSame(200, $response->getStatusCode(), (string) $response->getContent());
        $this->assertCount(1, $response->json('data'));
        $shown = $response->json('data.0');
        $this->assertSame((string) $this->member->id, $shown['id']);
        $this->assertSame((string) $this->member->email, $shown['email']);
        $this->assertSame(Team::ROLE_LEAD, $shown['role'], 'the role in the team');
        $this->assertEqualsCanonicalizing(['id', 'name', 'email', 'avatar', 'team_id', 'user_id', 'role', 'joined_at'], array_keys($shown));
    }

    public function test_a_changed_or_deleted_user_leaves_no_secret_in_the_answer_or_the_audit_log(): void
    {
        $id = (string) $this->member->id;
        $calls = [
            '/api/auth/bulk/users/update' => ['updates' => [['id' => $id, 'data' => ['name' => 'Tên mới Ze']]]],
            '/api/auth/bulk/users/delete' => ['user_ids' => [$id]],
        ];
        foreach ($calls as $uri => $body) {
            $response = $this->callAs($this->owner, 'POST', $uri, $body);
            $this->assertSame(1, (int) $response->json('data.success'), (string) $response->getContent());
            $this->assertSame([], $this->secretsIn((string) $response->getContent()), $uri);
        }
        $logged = DB::table('audit_logs')->where('entity_id', $id)->whereIn('action', ['bulk_user_update', 'bulk_user_delete'])->pluck('old_data');
        $this->assertCount(2, $logged);
        $this->assertStringContainsString($id, (string) $logged[0], 'the log still says which user it was');
        $this->assertSame([], $this->secretsIn($logged->implode(' ')));
    }

    public function test_sign_in_still_works_and_its_answer_carries_no_secret(): void
    {
        $this->member->forceFill(['password' => Hash::make('Mat-Khau-Ze-2026!')])->save();
        foreach (['/api/auth/login', '/api/zena/auth/login'] as $uri) {
            $response = $this->postJson($uri, ['email' => $this->member->email, 'password' => 'Mat-Khau-Ze-2026!'], ['X-Tenant-ID' => (string) $this->member->tenant_id]);
            $this->assertSame(200, $response->getStatusCode(), $uri . ' ' . $response->getContent());
            $this->assertSame([], $this->secretsIn((string) $response->getContent()), $uri);
            $wrong = $this->postJson($uri, ['email' => $this->member->email, 'password' => 'sai'], ['X-Tenant-ID' => (string) $this->member->tenant_id]);
            $this->assertNotSame(200, $wrong->getStatusCode(), $uri);
        }
    }

    /** Hidden from answers only: the code that checks two-factor codes, old passwords and e-mail links still finds what is stored. */
    public function test_the_application_still_reads_what_is_stored(): void
    {
        $user = User::query()->where('email_verification_token', self::MARK . '-email_verification_token')->whereKey($this->member->id)->firstOrFail();
        foreach (self::SECRET_COLUMNS as $column) {
            $this->assertStringContainsString(self::MARK . '-' . $column, (string) json_encode($user->getAttribute($column)), $column);
        }
        $user->forceFill(['mfa_recovery_codes' => json_encode([hash('sha256', 'MA-MOT')]), 'password_history' => json_encode([Hash::make('Cu-Ze-2025!x')])])->save();
        $user = $this->member->fresh();
        $this->assertContains(hash('sha256', 'MA-MOT'), json_decode((string) $user->mfa_recovery_codes, true));
        $this->assertTrue(Hash::check('Cu-Ze-2025!x', json_decode((string) $user->password_history, true)[0]));
    }
}
