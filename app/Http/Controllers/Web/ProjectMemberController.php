<?php

declare(strict_types=1);

namespace App\Http\Controllers\Web;

use App\Http\Controllers\Controller;
use App\Models\Project;
use App\Models\User;
use App\Support\Rbac\RbacProtection;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Src\RBAC\Models\Role;
use Src\RBAC\Services\RBACManager;

/**
 * OWN-2026-024 Design Pilot v0.1 — add staff to a project from the project page (UAT step 3).
 *
 * A project member is an active `project_user_roles` row (the O-17 participation predicate used by
 * TaskCreationAuthority::isActiveParticipant). This controller is a web front end for the existing, already-authorised
 * RBACManager::assignProjectRole / revokeRole: same tenant, project-scope role of the tenant, no privileged or platform role.
 * Route gate: the existing `role.assign` code (as for the API); no permission is added or granted. Every change is audited.
 *
 * When the tenant has no project-scope role yet, a holder of `role.create` may let the form create the tenant's default
 * "Thành viên dự án" role. It carries NO permission: it only marks participation.
 */
class ProjectMemberController extends Controller
{
    public const AUDIT_ADDED = 'project.member.added';
    public const AUDIT_REMOVED = 'project.member.removed';
    public const DEFAULT_ROLE_LABEL = 'Thành viên dự án';

    public function __construct(private readonly RBACManager $rbacManager)
    {
    }

    public function store(Request $request, string $project): RedirectResponse
    {
        $validated = $request->validate([
            'user_id' => ['required', 'string'],
            'role_id' => ['nullable', 'string'],
        ]);

        /** @var User $actor */
        $actor = Auth::user();
        $tenantId = (string) $actor->tenant_id;
        $model = Project::query()->where('tenant_id', $tenantId)->whereKey($project)->firstOrFail();

        $roleId = (string) ($validated['role_id'] ?? '');
        if ($roleId === '') {
            if (!$actor->hasPermission('role.create')) {
                return back()->withErrors(['role_id' => 'Hãy chọn vai trò dự án.']);
            }
            $roleId = $this->defaultProjectRoleId($tenantId);
            if ($roleId === null) {
                return back()->withErrors(['role_id' => 'Không tạo được vai trò dự án mặc định; hãy chọn một vai trò có sẵn.']);
            }
        }

        // The member must be an active user of the project's own tenant: an id from another tenant is "not found".
        $member = User::query()->whereKey($validated['user_id'])->where('tenant_id', $tenantId)->first();
        if ($member === null || !$member->is_active || (string) $member->getKey() !== (string) $validated['user_id']) {
            return back()->withErrors(['user_id' => 'Không tìm thấy nhân viên trong công ty.']);
        }

        $added = DB::transaction(function () use ($member, $roleId, $model, $tenantId, $actor): bool {
            $wasMember = $this->isMember((string) $member->getKey(), $model);
            if (!$this->rbacManager->assignProjectRole((string) $member->getKey(), $roleId, (string) $model->getKey(), $tenantId)) {
                return false;
            }
            if (!$wasMember) {
                $this->audit($actor, $model, self::AUDIT_ADDED, null, ['user_id' => (string) $member->getKey(), 'role_id' => $roleId]);
            }

            return true;
        });

        if (!$added) {
            return back()->withErrors(['user_id' => 'Không thể thêm nhân viên này vào dự án.']);
        }

        return back()->with('status', 'Đã thêm ' . $member->name . ' vào dự án.');
    }

    public function destroy(string $project, string $user): RedirectResponse
    {
        /** @var User $actor */
        $actor = Auth::user();
        $tenantId = (string) $actor->tenant_id;
        $model = Project::query()->where('tenant_id', $tenantId)->whereKey($project)->firstOrFail();

        $roleIds = DB::table('project_user_roles')
            ->where('project_id', (string) $model->getKey())
            ->where('user_id', $user)
            ->whereNull('deleted_at')
            ->pluck('role_id');
        if ($roleIds->isEmpty()) {
            return back()->withErrors(['user_id' => 'Nhân viên này không phải thành viên dự án.']);
        }

        $removed = DB::transaction(function () use ($roleIds, $user, $model, $tenantId, $actor): bool {
            foreach ($roleIds as $roleId) {
                $this->rbacManager->revokeRole($user, (string) $roleId, 'project', (string) $model->getKey(), $tenantId);
            }
            if ($this->isMember($user, $model)) {
                return false; // a revoke was refused: report it, never claim success (review L-3)
            }
            $this->audit($actor, $model, self::AUDIT_REMOVED, ['user_id' => $user, 'role_ids' => $roleIds->values()->all()], null);

            return true;
        });

        return $removed
            ? back()->with('status', 'Đã gỡ nhân viên khỏi dự án.')
            : back()->withErrors(['user_id' => 'Không gỡ được nhân viên này khỏi dự án.']);
    }

    private function isMember(string $userId, Project $project): bool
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
    private function defaultProjectRoleId(string $tenantId): ?string
    {
        $existing = Role::query()
            ->where('tenant_id', $tenantId)
            ->where('scope', Role::SCOPE_PROJECT)
            ->where('description', 'pilot-default-project-member')
            ->value('id');
        if ($existing !== null) {
            return (string) $existing;
        }

        $candidates = [
            self::DEFAULT_ROLE_LABEL . ' · ' . substr($tenantId, -6),
            self::DEFAULT_ROLE_LABEL . ' · ' . $tenantId,
        ];
        $name = null;
        foreach ($candidates as $candidate) {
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
            'description' => 'pilot-default-project-member',
            'tenant_id' => $tenantId,
            'is_active' => true,
        ])->getKey();
    }

    /**
     * @param array<string, mixed>|null $old
     * @param array<string, mixed>|null $new
     */
    private function audit(User $actor, Project $project, string $action, ?array $old, ?array $new): void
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
            'meta' => json_encode(['source' => 'web.project.members', 'actor_id' => (string) $actor->getKey()]),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }
}
