<?php

declare(strict_types=1);

namespace Tests\Traits;

use App\Models\Project;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * OWN-2026-024 S0.29 (Owner "Chọn Giới hạn"): a project opens only for the Owner, its PM and who takes part in it, with
 * project.view. Fixtures that read a project as someone else make that person take part first.
 */
trait JoinsProjects
{
    /** Makes each user an active participant, through a role that carries no permission. */
    protected function joinProject(Project $project, User ...$users): void
    {
        $roleId = DB::table('roles')->where('name', 'test-project-participant')->value('id');
        if ($roleId === null) {
            $roleId = (string) Str::ulid();
            DB::table('roles')->insert(['id' => $roleId, 'name' => 'test-project-participant', 'scope' => 'project', 'is_active' => true, 'created_at' => now(), 'updated_at' => now()]);
        }
        foreach ($users as $user) {
            DB::table('project_user_roles')->insert([
                'id' => (string) Str::ulid(), 'project_id' => (string) $project->id, 'user_id' => (string) $user->id,
                'role_id' => $roleId, 'created_at' => now(), 'updated_at' => now(),
            ]);
        }
    }

    /** Gives each user project.view, which the development seed's roles lack and the production role set (production:rbac) holds. */
    protected function letViewProjects(User ...$users): void
    {
        $roleId = DB::table('roles')->where('name', 'test-project-view')->value('id');
        if ($roleId === null) {
            $roleId = (string) Str::ulid();
            DB::table('roles')->insert(['id' => $roleId, 'name' => 'test-project-view', 'scope' => 'system', 'is_active' => true, 'created_at' => now(), 'updated_at' => now()]);
            DB::table('role_permissions')->insert([
                'role_id' => $roleId, 'permission_id' => (string) DB::table('permissions')->where('name', 'project.view')->value('id'),
                'created_at' => now(), 'updated_at' => now(),
            ]);
        }
        foreach ($users as $user) {
            DB::table('user_roles')->insert(['user_id' => (string) $user->id, 'role_id' => $roleId, 'created_at' => now(), 'updated_at' => now()]);
        }
    }
}
