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
 *  - a new membership is audited (`project.member.added`); a refusal writes nothing and is reported, never counted as done.
 * No permission is added or granted.
 */
final class ProjectMembership
{
    public const AUDIT_ADDED = 'project.member.added';
    public const AUDIT_REMOVED = 'project.member.removed';
    public const DEFAULT_ROLE_LABEL = 'Thành viên dự án';
    public const DEFAULT_ROLE_MARKER = 'pilot-default-project-member';

    /**
     * Adds $userId to $project. Returns null on success (added or already a member), otherwise a refusal [field, message].
     *
     * @return array{0: string, 1: string}|null
     */
    public static function add(User $actor, Project $project, string $userId, ?string $roleId, string $source): ?array
    {
        $tenantId = (string) $actor->tenant_id;
        if (!$actor->hasPermission('role.assign')) {
            return ['user_id', 'Bạn không có quyền thêm thành viên dự án.'];
        }
        if ((string) $project->tenant_id !== $tenantId) {
            return ['project_id', 'Không tìm thấy dự án.'];
        }

        $roleId = (string) ($roleId ?? '');
        if ($roleId === '') {
            if (!$actor->hasPermission('role.create')) {
                return ['role_id', 'Hãy chọn vai trò dự án.'];
            }
            $roleId = self::defaultProjectRoleId($tenantId);
            if ($roleId === null) {
                return ['role_id', 'Không tạo được vai trò dự án mặc định; hãy chọn một vai trò có sẵn.'];
            }
        }

        // The member must be an active user of the actor's own tenant, named by its exact stored id: another tenant's id or a
        // case-changed copy (MySQL collation) is "not found".
        $member = User::query()->whereKey($userId)->where('tenant_id', $tenantId)->first();
        if ($member === null || !$member->is_active || (string) $member->getKey() !== $userId) {
            return ['user_id', 'Không tìm thấy nhân viên trong công ty.'];
        }

        $added = DB::transaction(static function () use ($member, $roleId, $project, $tenantId, $actor, $source): bool {
            $wasMember = self::isMember((string) $member->getKey(), $project);
            if (!app(RBACManager::class)->assignProjectRole((string) $member->getKey(), $roleId, (string) $project->getKey(), $tenantId)) {
                return false;
            }
            if (!self::isMember((string) $member->getKey(), $project)) {
                return false; // never report success without a stored membership (OBS-1)
            }
            if (!$wasMember) {
                self::audit($actor, $project, self::AUDIT_ADDED, null, ['user_id' => (string) $member->getKey(), 'role_id' => $roleId], $source);
            }

            return true;
        });

        return $added ? null : ['user_id', 'Không thể thêm nhân viên này vào dự án.'];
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
