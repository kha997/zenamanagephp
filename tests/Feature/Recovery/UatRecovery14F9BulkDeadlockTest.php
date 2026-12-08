<?php

declare(strict_types=1);

namespace Tests\Feature\Recovery;

use App\Models\Project;
use App\Models\Task;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Database\DeadlockException;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use Tests\TestCase;
use Tests\Traits\RecoveryTenantFixtures;

/**
 * OWN-2026-024 F-9 (OBS-1/L-1 review, owner: "làm tiếp các việc còn mở").
 *
 * When MySQL aborts a transaction (deadlock 1213 / serialization failure 40001, or the connection is lost), the server has
 * already rolled back every row the bulk request wrote so far. The per-row catch used to count only that row as failed and carry
 * on: rows already counted as successes were silently lost and later rows ran outside the transaction. Contract now, for every
 * bulk method of BulkOperationsService: such an error fails the whole request — HTTP 400, status error, a message saying nothing
 * was saved — and nothing the request wrote remains (no row, no audit).
 *
 * The abort is simulated: a query listener throws the exception Laravel raises for it (DeadlockException inside a nested
 * transaction, QueryException SQLSTATE 40001 / 1213 at the top level, or a lost connection) on the second row's write.
 */
#[Group('uat-recovery-14')]
class UatRecovery14F9BulkDeadlockTest extends TestCase
{
    use RefreshDatabase;
    use RecoveryTenantFixtures;

    private Tenant $a;

    private User $owner;

    private User $pm;

    private Project $project;

    protected function setUp(): void
    {
        parent::setUp();
        Artisan::call('production:rbac');
        Cache::flush();
        $this->a = Tenant::factory()->create();
        $this->owner = $this->persona($this->a, ['super_admin']);
        $this->pm = $this->persona($this->a, ['Project Manager']);
        $this->project = $this->makeProject($this->a, 'Kho Long An', ['pm_id' => (string) $this->pm->id]);
    }

    /** @return array<string, array{string}> */
    public static function aborts(): array
    {
        return ['DeadlockException' => ['deadlock'], 'serialization failure 40001' => ['40001'], 'lost connection' => ['lost']];
    }

    private static function abortException(string $kind, string $sql): \Throwable
    {
        return match ($kind) {
            'deadlock' => new DeadlockException('SQLSTATE[40001]: Serialization failure: 1213 Deadlock found when trying to get lock; try restarting transaction', 40001),
            '40001' => new QueryException('mysql', $sql, [], new \PDOException('SQLSTATE[40001]: Serialization failure: 1213 Deadlock found when trying to get lock; try restarting transaction', 40001)),
            'lost' => new QueryException('mysql', $sql, [], new \PDOException('SQLSTATE[HY000]: General error: 2006 MySQL server has gone away')),
        };
    }

    /** Throw $kind right after the $hit-th write matching $pattern (the write already ran, so a rollback must undo it). */
    private function armAbort(string $pattern, int $hit, string $kind): void
    {
        $count = 0;
        DB::listen(function (QueryExecuted $q) use ($pattern, $hit, $kind, &$count): void {
            if (preg_match($pattern, $q->sql) === 1 && ++$count === $hit) {
                throw self::abortException($kind, $q->sql);
            }
        });
    }

    private static function table(string $verb, string $table): string
    {
        return '/^\s*' . $verb . '\s+(into\s+)?[`"]?' . $table . '[`"]?\s/i';
    }

    private function assertWholeRequestFailed(TestResponse $res, string $label): void
    {
        $this->assertSame(400, $res->getStatusCode(), $res->getContent());
        $this->assertSame('error', $res->json('status'));
        $message = (string) ($res->json('message') ?? $res->json('error.message'));
        $this->assertStringContainsString($label . ' failed', $message, $res->getContent());
        $this->assertStringContainsString('nothing was saved', $message, $res->getContent());
        $this->assertNull($res->json('data.success'), 'no per-row success is reported');
    }

    private function bulkAudits(string $action): int
    {
        return DB::table('audit_logs')->where('action', $action)->count();
    }

    #[DataProvider('aborts')]
    public function test_F9_bulk_user_create_fails_whole_and_keeps_nothing(string $kind): void
    {
        $before = User::query()->count();
        $this->armAbort(self::table('insert', 'users'), 2, $kind);

        $res = $this->callAs($this->owner, 'POST', '/api/auth/bulk/users/create', ['users' => [
            ['name' => 'F9 một', 'email' => 'f9-1@example.test', 'password' => 'password-1'],
            ['name' => 'F9 hai', 'email' => 'f9-2@example.test', 'password' => 'password-2'],
            ['name' => 'F9 ba', 'email' => 'f9-3@example.test', 'password' => 'password-3'],
        ]]);

        $this->assertWholeRequestFailed($res, 'Bulk user creation');
        $this->assertSame($before, User::query()->count(), 'no user is kept');
        $this->assertSame(0, $this->bulkAudits('bulk_user_create'));
    }

    #[DataProvider('aborts')]
    public function test_F9_bulk_user_update_fails_whole_and_keeps_nothing(string $kind): void
    {
        $u1 = $this->persona($this->a, ['Project Member'], null, ['name' => 'Cũ một']);
        $u2 = $this->persona($this->a, ['Project Member'], null, ['name' => 'Cũ hai']);
        $this->armAbort(self::table('update', 'users'), 2, $kind);

        $res = $this->callAs($this->owner, 'POST', '/api/auth/bulk/users/update', ['updates' => [
            ['id' => (string) $u1->id, 'data' => ['name' => 'Mới một']],
            ['id' => (string) $u2->id, 'data' => ['name' => 'Mới hai']],
        ]]);

        $this->assertWholeRequestFailed($res, 'Bulk user update');
        $this->assertSame('Cũ một', User::query()->whereKey($u1->id)->value('name'), 'the first row is rolled back');
        $this->assertSame('Cũ hai', User::query()->whereKey($u2->id)->value('name'));
        $this->assertSame(0, $this->bulkAudits('bulk_user_update'));
    }

    #[DataProvider('aborts')]
    public function test_F9_bulk_user_delete_fails_whole_and_keeps_nothing(string $kind): void
    {
        $u1 = $this->persona($this->a, ['Project Member']);
        $u2 = $this->persona($this->a, ['Project Member']);
        $this->armAbort('/^\s*(delete\s+from|update)\s+[`"]?users[`"]?\s/i', 2, $kind);

        $res = $this->callAs($this->owner, 'POST', '/api/auth/bulk/users/delete', ['user_ids' => [(string) $u1->id, (string) $u2->id]]);

        $this->assertWholeRequestFailed($res, 'Bulk user deletion');
        $this->assertSame(2, User::query()->whereKey([$u1->id, $u2->id])->count(), 'both users are kept');
        $this->assertSame(0, $this->bulkAudits('bulk_user_delete'));
    }

    #[DataProvider('aborts')]
    public function test_F9_bulk_project_create_fails_whole_and_keeps_nothing(string $kind): void
    {
        $this->armAbort(self::table('insert', 'projects'), 2, $kind);

        $res = $this->callAs($this->owner, 'POST', '/api/auth/bulk/projects/create', ['projects' => [
            ['name' => 'F9 dự án một', 'description' => 'x'],
            ['name' => 'F9 dự án hai', 'description' => 'x'],
        ]]);

        $this->assertWholeRequestFailed($res, 'Bulk project creation');
        $this->assertSame(0, Project::query()->where('name', 'like', 'F9 dự án%')->count(), 'no project is kept');
        $this->assertSame(0, $this->bulkAudits('bulk_project_create'));
    }

    #[DataProvider('aborts')]
    public function test_F9_bulk_project_update_fails_whole_and_keeps_nothing(string $kind): void
    {
        $p2 = $this->makeProject($this->a, 'Kho Đồng Nai', ['pm_id' => (string) $this->pm->id]);
        $this->armAbort(self::table('update', 'projects'), 2, $kind);

        $res = $this->callAs($this->owner, 'POST', '/api/auth/bulk/projects/update', ['updates' => [
            ['id' => (string) $this->project->id, 'data' => ['name' => 'Đổi một']],
            ['id' => (string) $p2->id, 'data' => ['name' => 'Đổi hai']],
        ]]);

        $this->assertWholeRequestFailed($res, 'Bulk project update');
        $this->assertSame('Kho Long An', Project::query()->whereKey($this->project->id)->value('name'), 'the first row is rolled back');
        $this->assertSame('Kho Đồng Nai', Project::query()->whereKey($p2->id)->value('name'));
        $this->assertSame(0, $this->bulkAudits('bulk_project_update'));
    }

    #[DataProvider('aborts')]
    public function test_F9_bulk_task_create_fails_whole_and_keeps_nothing(string $kind): void
    {
        // O-17: only the project's PM or a participant creates tasks in it.
        $this->project->forceFill(['pm_id' => (string) $this->owner->id])->save();
        $this->armAbort(self::table('insert', 'tasks'), 2, $kind);

        $res = $this->callAs($this->owner, 'POST', '/api/auth/bulk/tasks/create', ['project_id' => (string) $this->project->id, 'tasks' => [
            ['title' => 'F9 việc một', 'description' => 'x'],
            ['title' => 'F9 việc hai', 'description' => 'x'],
        ]]);

        $this->assertWholeRequestFailed($res, 'Bulk task creation');
        $this->assertSame(0, Task::query()->where('project_id', $this->project->id)->count(), 'no task is kept');
    }

    #[DataProvider('aborts')]
    public function test_F9_bulk_task_status_update_fails_whole_and_keeps_nothing(string $kind): void
    {
        $this->project->forceFill(['pm_id' => (string) $this->owner->id])->save(); // the task policy lets the project's PM update its tasks
        $t1 = Task::factory()->create(['tenant_id' => $this->a->id, 'project_id' => $this->project->id, 'status' => 'pending', 'created_by' => $this->pm->id]);
        $t2 = Task::factory()->create(['tenant_id' => $this->a->id, 'project_id' => $this->project->id, 'status' => 'pending', 'created_by' => $this->pm->id]);
        $this->armAbort(self::table('update', 'tasks'), 2, $kind);

        $res = $this->callAs($this->owner, 'POST', '/api/auth/bulk/tasks/update-status', ['task_ids' => [(string) $t1->id, (string) $t2->id], 'status' => 'completed']);

        $this->assertWholeRequestFailed($res, 'Bulk task status update');
        $this->assertSame(0, Task::query()->whereKey([$t1->id, $t2->id])->where('status', 'completed')->count(), 'the first row is rolled back');
        $this->assertSame(0, $this->bulkAudits('bulk_task_status_update'));
    }

    #[DataProvider('aborts')]
    public function test_F9_bulk_assign_users_to_projects_fails_whole_and_keeps_nothing(string $kind): void
    {
        $s1 = $this->persona($this->a, ['Project Member']);
        $s2 = $this->persona($this->a, ['Project Member']);
        $this->armAbort(self::table('insert', 'project_user_roles'), 2, $kind);

        $res = $this->callAs($this->owner, 'POST', '/api/auth/bulk/assign-users-to-projects', ['assignments' => [
            ['user_id' => (string) $s1->id, 'project_id' => (string) $this->project->id],
            ['user_id' => (string) $s2->id, 'project_id' => (string) $this->project->id],
        ]]);

        $this->assertWholeRequestFailed($res, 'Bulk user-project assignment');
        $this->assertSame(0, DB::table('project_user_roles')->whereIn('user_id', [(string) $s1->id, (string) $s2->id])->count(), 'no membership is kept');
        $this->assertSame(0, $this->bulkAudits(\App\Support\ProjectMembership::AUDIT_ADDED));
    }

    /** @return array<string, array{string, string}> */
    public static function auditedMethodsAndAborts(): array
    {
        $out = [];
        foreach (['user_create', 'user_update', 'user_delete', 'project_create', 'project_update', 'task_status'] as $method) {
            foreach (array_keys(self::aborts()) as $label) {
                $out[$method . ' / ' . $label] = [$method, self::aborts()[$label][0]];
            }
        }

        return $out;
    }

    /**
     * Review F-1: these six methods write their audit row through SecureAuditService::logAction, which swallowed every
     * exception. A deadlock on that audit insert must fail the whole request too, and keep nothing.
     */
    #[DataProvider('auditedMethodsAndAborts')]
    public function test_F9_an_abort_on_the_bulk_audit_write_fails_the_whole_request(string $method, string $kind): void
    {
        $u1 = $this->persona($this->a, ['Project Member'], null, ['name' => 'Cũ một']);
        $u2 = $this->persona($this->a, ['Project Member'], null, ['name' => 'Cũ hai']);
        $p2 = $this->makeProject($this->a, 'Kho Đồng Nai', ['pm_id' => (string) $this->owner->id]);
        $this->project->forceFill(['pm_id' => (string) $this->owner->id])->save();
        $t1 = Task::factory()->create(['tenant_id' => $this->a->id, 'project_id' => $this->project->id, 'status' => 'pending', 'created_by' => $this->pm->id]);
        $t2 = Task::factory()->create(['tenant_id' => $this->a->id, 'project_id' => $this->project->id, 'status' => 'pending', 'created_by' => $this->pm->id]);
        $users = User::query()->count();
        $projects = Project::query()->count();

        [$url, $body, $label] = match ($method) {
            'user_create' => ['/api/auth/bulk/users/create', ['users' => [
                ['name' => 'F9 một', 'email' => 'f9-1@example.test', 'password' => 'password-1'],
                ['name' => 'F9 hai', 'email' => 'f9-2@example.test', 'password' => 'password-2'],
            ]], 'Bulk user creation'],
            'user_update' => ['/api/auth/bulk/users/update', ['updates' => [
                ['id' => (string) $u1->id, 'data' => ['name' => 'Mới một']],
                ['id' => (string) $u2->id, 'data' => ['name' => 'Mới hai']],
            ]], 'Bulk user update'],
            'user_delete' => ['/api/auth/bulk/users/delete', ['user_ids' => [(string) $u1->id, (string) $u2->id]], 'Bulk user deletion'],
            'project_create' => ['/api/auth/bulk/projects/create', ['projects' => [
                ['name' => 'F9 dự án một', 'description' => 'x'],
                ['name' => 'F9 dự án hai', 'description' => 'x'],
            ]], 'Bulk project creation'],
            'project_update' => ['/api/auth/bulk/projects/update', ['updates' => [
                ['id' => (string) $this->project->id, 'data' => ['name' => 'Đổi một']],
                ['id' => (string) $p2->id, 'data' => ['name' => 'Đổi hai']],
            ]], 'Bulk project update'],
            'task_status' => ['/api/auth/bulk/tasks/update-status', ['task_ids' => [(string) $t1->id, (string) $t2->id], 'status' => 'completed'], 'Bulk task status update'],
        };
        $audits = DB::table('audit_logs')->count();
        $this->armAbort(self::table('insert', 'audit_logs'), 2, $kind);

        $res = $this->callAs($this->owner, 'POST', $url, $body);

        $this->assertWholeRequestFailed($res, $label);
        $this->assertSame($audits, DB::table('audit_logs')->count(), 'no audit row is kept');
        $this->assertSame($users, User::query()->count(), 'no user is created or deleted');
        $this->assertSame(['Cũ một', 'Cũ hai'], [User::query()->whereKey($u1->id)->value('name'), User::query()->whereKey($u2->id)->value('name')]);
        $this->assertSame($projects, Project::query()->count(), 'no project is created');
        $this->assertSame(['Kho Long An', 'Kho Đồng Nai'], [Project::query()->whereKey($this->project->id)->value('name'), Project::query()->whereKey($p2->id)->value('name')]);
        $this->assertSame(0, Task::query()->whereKey([$t1->id, $t2->id])->where('status', 'completed')->count());
    }

    /** Review F-2: only a database error is a database abort — text the client sent (here a field name) never is. */
    public function test_F9_a_row_error_echoing_client_text_about_lost_connections_stays_per_row(): void
    {
        $u1 = $this->persona($this->a, ['Project Member'], null, ['name' => 'Cũ một']);

        $res = $this->callAs($this->owner, 'POST', '/api/auth/bulk/users/update', ['updates' => [
            ['id' => (string) $u1->id, 'data' => ['name' => 'Mới một']],
            ['id' => (string) $u1->id, 'data' => ['Lost connection' => 'x', 'Deadlock found when trying to get lock' => 'y', 'server has gone away' => 'z']],
        ]]);

        $this->assertSame(200, $res->getStatusCode(), $res->getContent());
        $this->assertSame(1, $res->json('data.success'));
        $this->assertSame(1, $res->json('data.failed'));
        $this->assertSame('Mới một', User::query()->whereKey($u1->id)->value('name'));
    }

    /** Review F-3: a rollback on a dead connection is not an error (the server discarded the transaction); any other is. */
    public function test_F9_the_final_rollback_tolerates_only_a_lost_connection(): void
    {
        $service = app(\App\Services\BulkOperationsService::class);
        $rollBack = new \ReflectionMethod($service, 'rollBackQuietlyIfConnectionLost');

        DB::shouldReceive('rollBack')->once()->andThrow(new QueryException('mysql', 'ROLLBACK', [], new \PDOException('SQLSTATE[HY000]: General error: 2006 MySQL server has gone away')));
        $rollBack->invoke($service); // no exception

        DB::shouldReceive('rollBack')->once()->andThrow(new QueryException('mysql', 'ROLLBACK', [], new \PDOException('SQLSTATE[HY000]: General error: 1105 something else')));

        try {
            $rollBack->invoke($service);
            $this->fail('a rollback error other than a lost connection must propagate');
        } catch (QueryException $e) {
            $this->assertStringContainsString('1105', $e->getMessage());
        }
    }

    /** Review F-1, outside the bulk service: an audit write that fails for an ordinary reason is still only logged. */
    public function test_F9_an_ordinary_audit_write_failure_is_still_swallowed(): void
    {
        DB::listen(function (QueryExecuted $q): void {
            if (preg_match(self::table('insert', 'audit_logs'), $q->sql) === 1) {
                throw new QueryException('mysql', $q->sql, [], new \PDOException('SQLSTATE[22001]: String data, right truncated'));
            }
        });

        $this->assertFalse(app(\App\Services\SecureAuditService::class)->logAction('system', 'f9.probe', 'Probe'));
    }

    /** An ordinary per-row refusal is still per-row: the abort rule must not turn every error into a whole-request failure. */
    public function test_F9_an_ordinary_row_error_still_fails_only_that_row(): void
    {
        $u1 = $this->persona($this->a, ['Project Member'], null, ['name' => 'Cũ một']);

        $res = $this->callAs($this->owner, 'POST', '/api/auth/bulk/users/update', ['updates' => [
            ['id' => (string) $u1->id, 'data' => ['name' => 'Mới một']],
            ['id' => (string) $u1->id, 'data' => ['email' => 'not-allowed@example.test']],
        ]]);

        $this->assertSame(200, $res->getStatusCode(), $res->getContent());
        $this->assertSame(1, $res->json('data.success'));
        $this->assertSame(1, $res->json('data.failed'));
        $this->assertSame('Mới một', User::query()->whereKey($u1->id)->value('name'));
    }
}
