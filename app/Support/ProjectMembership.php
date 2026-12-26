<?php

declare(strict_types=1);

namespace App\Support;

use App\Models\Project;
use App\Models\User;
use App\Support\Rbac\RbacProtection;
use Illuminate\Support\Facades\DB;
use Src\RBAC\Models\Role;
use Src\RBAC\Services\RBACManager;

/**
 * OWN-2026-024 — the ONE rule for adding a user to a project (an active `project_user_roles` row, the O-17 participation
 * predicate). Used by the project members page (Design Pilot v0.1) and by bulk assign-users-to-projects (OBS-1), so both
 * apply exactly the same checks:
 *  - the actor holds the existing, revocable `role.assign` (the members page route gate and the API role-assignment gate);
 *  - the project and the user belong to the actor's tenant; the user is active and named by its exact stored id (F-3/F-3b);
 *  - the role is a project-scope role of the tenant, never privileged or platform (RBACManager::assignProjectRole);
 *  - with no role named, a `role.create` holder gets the tenant's permission-less default "Thành viên dự án" role;
 *  - every new (user, role, project) row is audited (`project.member.added`, or `project.member.role_added` for a further
 *    role); a refusal writes nothing and is reported, never counted as done.
 * No permission is added or granted.
 */
final class ProjectMembership
{
    public const AUDIT_ADDED = 'project.member.added';
    public const AUDIT_REMOVED = 'project.member.removed';
    public const AUDIT_ROLE_ADDED = 'project.member.role_added';
    public const DEFAULT_ROLE_LABEL = 'Thành viên dự án';
    public const DEFAULT_ROLE_MARKER = 'pilot-default-project-member';

    /**
     * Adds $userId to $project with a project role.
     *
     * Returns ['outcome' => 'added'|'role_added'|'already', 'role_id' => string] on success, or
     * ['outcome' => 'refused', 'field' => string, 'message' => string] — a refusal writes nothing (review F-5: the user is
     * validated before the tenant's default role is created).
     *
     * @return array{outcome: string, role_id?: string, field?: string, message?: string}
     */
    public static function add(User $actor, Project $project, string $userId, ?string $roleId, string $source): array
    {
        $refuse = static fn (string $field, string $message): array => ['outcome' => 'refused', 'field' => $field, 'message' => $message];
        $tenantId = (string) $actor->tenant_id;
        if (!$actor->hasPermission('role.assign')) {
            return $refuse('user_id', 'Bạn không có quyền thêm thành viên dự án.');
        }
        if ((string) $project->tenant_id !== $tenantId) {
            return $refuse('project_id', 'Không tìm thấy dự án.');
        }

        // The member must be an active user of the actor's own tenant, named by its exact stored id: another tenant's id or a
        // case-changed copy (MySQL collation) is "not found".
        $member = User::query()->whereKey($userId)->where('tenant_id', $tenantId)->first();
        if ($member === null || !$member->is_active || (string) $member->getKey() !== $userId) {
            return $refuse('user_id', 'Không tìm thấy nhân viên trong công ty.');
        }

        $roleId = (string) ($roleId ?? '');
        if ($roleId !== '') {
            // Review F-6: the role too is named by its exact stored id, a project-scope role of the actor's tenant.
            $stored = Role::query()->whereKey($roleId)->where('tenant_id', $tenantId)->where('scope', Role::SCOPE_PROJECT)->value('id');
            if ($stored === null || (string) $stored !== $roleId) {
                return $refuse('role_id', 'Không tìm thấy vai trò dự án.');
            }
        } else {
            if (!$actor->hasPermission('role.create')) {
                return $refuse('role_id', 'Hãy chọn vai trò dự án.');
            }
            $roleId = self::defaultProjectRoleId($tenantId);
            if ($roleId === null) {
                return $refuse('role_id', 'Không tạo được vai trò dự án mặc định; hãy chọn một vai trò có sẵn.');
            }
        }

        $outcome = DB::transaction(static function () use ($member, $roleId, $project, $tenantId, $actor, $source): string {
            $memberId = (string) $member->getKey();
            $wasMember = self::isMember($memberId, $project);
            $hadRole = self::hasProjectRoleRow($memberId, $roleId, $project);
            if (!app(RBACManager::class)->assignProjectRole($memberId, $roleId, (string) $project->getKey(), $tenantId)) {
                return 'refused';
            }
            if (!self::hasProjectRoleRow($memberId, $roleId, $project)) {
                return 'refused'; // never report success without a stored membership (OBS-1)
            }
            if ($hadRole) {
                return 'already';
            }
            // Review F-4: every new (user, role, project) row is audited — the first one as a new member, later ones as a role.
            self::audit($actor, $project, $wasMember ? self::AUDIT_ROLE_ADDED : self::AUDIT_ADDED, null, ['user_id' => $memberId, 'role_id' => $roleId], $source);

            return $wasMember ? 'role_added' : 'added';
        });

        return $outcome === 'refused'
            ? $refuse('user_id', 'Không thể thêm nhân viên này vào dự án.')
            : ['outcome' => $outcome, 'role_id' => $roleId];
    }

    private static function hasProjectRoleRow(string $userId, string $roleId, Project $project): bool
    {
        return DB::table('project_user_roles')
            ->where('project_id', (string) $project->getKey())
            ->where('user_id', $userId)
            ->where('role_id', $roleId)
            ->whereNull('deleted_at')
            ->exists();
    }

    public static function isMember(string $userId, Project $project): bool
    {
        return DB::table('project_user_roles')
            ->where('project_id', (string) $project->getKey())
            ->where('user_id', $userId)
            ->whereNull('deleted_at')
            ->exists();
    }

    /**
     * The tenant's permission-less default project role; created once, on first use. roles.name is unique across tenants, so
     * the name carries the tenant id; if another tenant already took a candidate name (review M-1), the next, longer one is
     * used. Returns null when no free name exists — never a 500, and never another tenant's role.
     */
    public static function defaultProjectRoleId(string $tenantId): ?string
    {
        $existing = Role::query()
            ->where('tenant_id', $tenantId)
            ->where('scope', Role::SCOPE_PROJECT)
            ->where('description', self::DEFAULT_ROLE_MARKER)
            ->value('id');
        if ($existing !== null) {
            return (string) $existing;
        }

        $name = null;
        foreach ([self::DEFAULT_ROLE_LABEL . ' · ' . substr($tenantId, -6), self::DEFAULT_ROLE_LABEL . ' · ' . $tenantId] as $candidate) {
            if (!RbacProtection::isReservedRoleName($candidate) && !Role::query()->where('name', $candidate)->exists()) {
                $name = $candidate;
                break;
            }
        }
        if ($name === null) {
            return null;
        }

        return (string) Role::query()->create([
            'name' => $name,
            'scope' => Role::SCOPE_PROJECT,
            'allow_override' => false,
            'description' => self::DEFAULT_ROLE_MARKER,
            'tenant_id' => $tenantId,
            'is_active' => true,
        ])->getKey();
    }

    /**
     * @param array<string, mixed>|null $old
     * @param array<string, mixed>|null $new
     */
    public static function audit(User $actor, Project $project, string $action, ?array $old, ?array $new, string $source): void
    {
        DB::table('audit_logs')->insert([
            'user_id' => (string) $actor->getKey(),
            'action' => $action,
            'entity_type' => 'project',
            'entity_id' => (string) $project->getKey(),
            'project_id' => (string) $project->getKey(),
            'tenant_id' => (string) $project->tenant_id,
            'old_data' => $old === null ? null : json_encode($old),
            'new_data' => $new === null ? null : json_encode($new),
            'ip_address' => request()->ip(),
            'user_agent' => request()->userAgent(),
            'route' => request()->path(),
            'method' => request()->method(),
            'meta' => json_encode(['source' => $source, 'actor_id' => (string) $actor->getKey()]),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }
}
