<?php

declare(strict_types=1);

namespace App\Http\Controllers\Web;

use App\Http\Controllers\Controller;
use App\Models\Project;
use App\Models\User;
use App\Support\DashboardProjectScope;
use App\Support\ProjectMembership;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Src\RBAC\Services\RBACManager;

/**
 * OWN-2026-024 Design Pilot v0.1 — add staff to a project from the project page (UAT step 3).
 *
 * A project member is an active `project_user_roles` row (the O-17 participation predicate used by
 * TaskCreationAuthority::isActiveParticipant). Adding goes through ProjectMembership::add — the same rule as bulk
 * assign-users-to-projects (OBS-1): existing `role.assign` code, same tenant, project-scope role of the tenant, no privileged or
 * platform role, audited. Removing uses RBACManager::revokeRole. No permission is added or granted.
 */
class ProjectMemberController extends Controller
{
    public const AUDIT_ADDED = ProjectMembership::AUDIT_ADDED;
    public const AUDIT_REMOVED = ProjectMembership::AUDIT_REMOVED;
    public const DEFAULT_ROLE_LABEL = ProjectMembership::DEFAULT_ROLE_LABEL;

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
        $model = Project::query()->where('tenant_id', (string) $actor->tenant_id)->whereKey($project)->firstOrFail();

        $result = ProjectMembership::add($actor, $model, (string) $validated['user_id'], $validated['role_id'] ?? null, 'web.project.members');
        if ($result['outcome'] === 'refused') {
            return back()->withErrors([(string) $result['field'] => (string) $result['message']]);
        }

        $name = (string) User::query()->whereKey((string) $validated['user_id'])->value('name');

        return back()->with('status', 'Đã thêm ' . $name . ' vào dự án.');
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
            if (ProjectMembership::isMember($user, $model)) {
                return false; // a revoke was refused: report it, never claim success (review L-3)
            }
            ProjectMembership::audit($actor, $model, self::AUDIT_REMOVED, ['user_id' => $user, 'role_ids' => $roleIds->values()->all()], null, 'web.project.members');

            return true;
        });

        // OWN-2026-024 S0.29: who removed himself can no longer open the project page he came from.
        $next = DashboardProjectScope::allows($actor, (string) $model->getKey()) ? back() : redirect()->route('app.projects');

        return $removed
            ? $next->with('status', 'Đã gỡ nhân viên khỏi dự án.')
            : back()->withErrors(['user_id' => 'Không gỡ được nhân viên này khỏi dự án.']);
    }
}
