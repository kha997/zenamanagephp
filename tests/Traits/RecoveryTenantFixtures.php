<?php

declare(strict_types=1);

namespace Tests\Traits;

use App\Models\Project;
use App\Models\Tenant;
use App\Models\User;
use App\Models\UserRole;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use Src\RBAC\Models\Role;

/**
 * OWN-2026-024 UAT Recovery 09d–09h — shared fixtures for the two-company isolation tests.
 */
trait RecoveryTenantFixtures
{
    /** A user of $tenant holding the given seeded roles (canonical grants) and, optionally, a legacy `users.role` value. */
    protected function persona(Tenant $tenant, array $roles = [], ?string $legacyRole = null, array $attributes = []): User
    {
        $attributes += ['tenant_id' => $tenant->id, 'is_active' => true];
        if ($legacyRole !== null) {
            $attributes['role'] = $legacyRole;
        }
        $user = User::factory()->create($attributes);
        foreach ($roles as $name) {
            UserRole::query()->create(['user_id' => (string) $user->id, 'role_id' => (string) Role::query()->where('name', $name)->firstOrFail()->id]);
        }

        return $user->fresh();
    }

    protected function makeProject(Tenant $tenant, string $name, array $attributes = []): Project
    {
        return Project::factory()->create($attributes + ['tenant_id' => $tenant->id, 'name' => $name, 'status' => 'active', 'progress' => 0, 'start_date' => '2026-01-01', 'end_date' => '2026-12-31']);
    }

    protected function addParticipant(Project $project, User $user, bool $removed = false): void
    {
        DB::table('project_user_roles')->insert([
            'id' => (string) \Illuminate\Support\Str::ulid(),
            'project_id' => (string) $project->id,
            'user_id' => (string) $user->id,
            'role_id' => (string) Role::query()->where('name', 'Project Member')->firstOrFail()->id,
            'created_at' => now(),
            'updated_at' => now(),
            'deleted_at' => $removed ? now() : null,
        ]);
    }

    /** @param array<string, mixed> $body */
    protected function callAs(User $user, string $method, string $uri, array $body = []): TestResponse
    {
        $this->app['auth']->forgetGuards();
        Sanctum::actingAs($user);
        $this->actingAs($user, 'api');

        return $this->withHeaders(['X-Tenant-ID' => (string) $user->tenant_id, 'Accept' => 'application/json'])
            ->json($method, $uri, in_array($method, ['GET', 'DELETE'], true) ? [] : $body);
    }

    protected function snapshotTables(string ...$tables): string
    {
        // Sorted in PHP: not every table has an `id` (the role pivot has none), and MySQL rejects ordering by a missing column.
        return (string) json_encode(array_map(
            static fn (string $table) => DB::table($table)->get()->map(static fn (object $row): string => (string) json_encode($row))->sort()->values(),
            $tables
        ));
    }

    /** A response body with per-request noise and ULIDs removed, so two ids can be compared. */
    protected function responseShape(TestResponse $response): string
    {
        $body = (string) $response->baseResponse->getContent();
        $body = (string) preg_replace(['/req_[A-Za-z0-9]+/', '/"(timestamp|request_id)":"[^"]*"/'], ['req', '"$1":""'], $body);

        return $response->getStatusCode() . ' ' . preg_replace('/[0-9A-HJKMNP-TV-Z]{26}/i', '{id}', $body);
    }

    /** @param array<string, mixed> $body */
    protected function assertForeignLooksMissing(User $actor, string $method, string $foreignUri, string $missingUri, array $body = [], int $status = 404): void
    {
        $foreign = $this->callAs($actor, $method, $foreignUri, $body);
        $absent = $this->callAs($actor, $method, $missingUri, $body);
        $this->assertSame($status, $foreign->getStatusCode(), "{$method} {$foreignUri}: " . $foreign->getContent());
        $this->assertSame($this->responseShape($absent), $this->responseShape($foreign), "{$method} {$foreignUri}: a foreign id must look exactly like a missing one");
        $this->assertStringNotContainsString('B-SECRET', (string) $foreign->getContent());
    }

    /** @return list<string> "METHOD uri" (parameters normalised to {}) of every route served by the controller class */
    protected function routedActions(string $controller): array
    {
        $routed = [];
        foreach (app('router')->getRoutes() as $route) {
            if (str_starts_with((string) $route->getActionName(), $controller . '@')) {
                foreach (array_diff($route->methods(), ['HEAD']) as $method) {
                    $routed[] = $method . ' ' . preg_replace('/\{[^}]+\}/', '{}', $route->uri());
                }
            }
        }
        sort($routed);

        return $routed;
    }

    /**
     * @param list<array{0: string, 1: string}> $table
     * @return list<string>
     */
    protected function coveredActions(array $table): array
    {
        $covered = array_map(static fn (array $row): string => $row[0] . ' ' . preg_replace('/\{[^}]+\}/', '{}', $row[1]), $table);
        sort($covered);

        return $covered;
    }
}
