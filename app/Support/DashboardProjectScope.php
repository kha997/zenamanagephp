<?php

declare(strict_types=1);

namespace App\Support;

use App\Models\User;
use App\Support\Rbac\RbacProtection;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * OWN-2026-024 DASH-1 — which projects a role dashboard may show, and since S0.29 (Owner "Chọn Giới hạn") which one opens.
 *
 * A live project of the user's company, only with the canonical `project.view`, and only when the user is its current PM or an
 * active participant. The company Owner (canonical Owner authority, never the role name alone) sees the whole company.
 *
 * The legacy `users.role` column grants nothing here; it only chooses which widgets are drawn.
 */
final class DashboardProjectScope
{
    public const PERMISSION = 'project.view';

    /** Sub-query selecting the ids of the projects $user may see. Matches nothing when the user may see none. */
    public static function ids(User $user): Builder
    {
        $tenantId = (string) $user->tenant_id;
        $userId = (string) $user->id;
        $query = DB::table('projects')->select('projects.id')->where('projects.tenant_id', $tenantId)->whereNull('projects.deleted_at');

        if ($tenantId === '' || !$user->hasPermission(self::PERMISSION)) {
            return $query->whereRaw('1 = 0');
        }
        if (RbacProtection::hasOwnerAuthority($user)) {
            return $query;
        }

        return $query->where(static function (Builder $related) use ($userId): void {
            $related->where('projects.pm_id', $userId)
                ->orWhereExists(static function (Builder $participation) use ($userId): void {
                    $participation->select(DB::raw('1'))
                        ->from('project_user_roles')
                        ->whereColumn('project_user_roles.project_id', 'projects.id')
                        ->where('project_user_roles.user_id', $userId)
                        ->whereNull('project_user_roles.deleted_at');
                });
        });
    }

    /** As ids(), for whatever Auth::user() returned: anything that is not a User sees no project (OWN-2026-024 S0.9). */
    public static function idsFor(mixed $user): Builder
    {
        return $user instanceof User
            ? self::ids($user)
            : DB::table('projects')->select('projects.id')->whereRaw('1 = 0');
    }

    /** As allows(), for whatever Auth::user() returned (OWN-2026-024 S0.10). */
    public static function allowsFor(mixed $user, string $projectId): bool
    {
        return $user instanceof User && self::allows($user, $projectId);
    }

    /** The project's page, or the project list for who may not open that page (OWN-2026-024 S0.29). */
    public static function landingUrl(mixed $user, string $projectId): string
    {
        return self::allowsFor($user, $projectId) ? '/app/projects/' . $projectId : route('app.projects');
    }

    public static function allows(User $user, string $projectId): bool
    {
        return self::ids($user)->where('projects.id', $projectId)->exists();
    }
}
