<?php

declare(strict_types=1);

namespace App\Support;

use App\Models\Ncr;
use App\Models\Project;
use App\Models\QcInspection;
use App\Models\User;
use App\Support\Rbac\RbacProtection;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Facades\DB;

/**
 * OWN-2026-024 S0.19 (Owner, 2026-12-19, "Đồng ý bảng quyền trên", table lines 3 to 6). Inspections and defects (NCRs),
 * only inside a project the person takes part in. The permission codes say what a role may do at all; this says on which
 * record. One rule for the API, the web pages and the buttons.
 *
 * - See an inspection: its project is one the user may see (DashboardProjectScope), or the user is its inspector, or the
 *   assignee of one of its defects. The company Owner sees the whole company. Anything else is answered like a missing one.
 * - See a defect: its inspection is seen through the project or as its inspector, or the user is its assignee.
 * - Manage (plan, create, reschedule, edit, delete, close a defect, name its assignee, corrective task): the project's
 *   manager (projects.pm_id) or the Owner.
 * - Carry out (conduct, complete, record a defect): the assigned inspector or the project's manager.
 * - Update a defect (open, in progress, resolved): its assignee.
 * - An inspector or a defect assignee must be the project's manager or an active participant.
 */
final class InspectionAuthority
{
    public static function isOwner(mixed $user, string $tenantId): bool
    {
        return $user instanceof User && (string) $user->tenant_id === $tenantId && RbacProtection::hasOwnerAuthority($user);
    }

    /** @param Builder<QcInspection> $query */
    public static function listInspections(Builder $query, mixed $user): void
    {
        if (!$user instanceof User) {
            $query->whereRaw('1 = 0');

            return;
        }
        if (RbacProtection::hasOwnerAuthority($user)) {
            return;
        }
        $userId = (string) $user->id;
        $query->where(static function (Builder $seen) use ($user, $userId): void {
            $seen->whereIn('qc_inspections.qc_plan_id', static function (QueryBuilder $plans) use ($user): void {
                $plans->select('qc_plans.id')->from('qc_plans')->whereIn('qc_plans.project_id', DashboardProjectScope::ids($user));
            })
                // Its inspector, or the assignee of one of its defects, while still taking part in its project (review F1).
                ->orWhere(static function (Builder $own) use ($userId): void {
                    $own->whereIn('qc_inspections.qc_plan_id', self::plansTakenPartIn($userId))
                        ->where(static function (Builder $role) use ($userId): void {
                            $role->where('qc_inspections.inspector_id', $userId)
                                ->orWhereIn('qc_inspections.id', static function (QueryBuilder $ncrs) use ($userId): void {
                                    $ncrs->select('ncrs.inspection_id')->from('ncrs')->where('ncrs.assigned_to', $userId)->whereNull('ncrs.deleted_at');
                                });
                        });
                });
        });
    }

    /** Sub-query: the QC plans of the live projects $userId manages or actively takes part in. */
    private static function plansTakenPartIn(string $userId): \Closure
    {
        return static function (QueryBuilder $plans) use ($userId): void {
            $plans->select('qc_plans.id')->from('qc_plans')->whereIn('qc_plans.project_id', static function (QueryBuilder $projects) use ($userId): void {
                $projects->select('projects.id')->from('projects')->whereNull('projects.deleted_at')
                    ->where(static function (QueryBuilder $part) use ($userId): void {
                        $part->where('projects.pm_id', $userId)->orWhereExists(static function (QueryBuilder $row) use ($userId): void {
                            $row->select(DB::raw('1'))->from('project_user_roles')->whereColumn('project_user_roles.project_id', 'projects.id')
                                ->where('project_user_roles.user_id', $userId)->whereNull('project_user_roles.deleted_at');
                        });
                    });
            });
        };
    }

    /** The manager of the inspection's project or an active participant of it (review F1: a person removed keeps nothing). */
    public static function takesPart(mixed $user, QcInspection $inspection): bool
    {
        return $user instanceof User && self::eligible(self::project($inspection), (string) $user->id);
    }

    /** Whether the user sees every defect of the inspection, not only the ones assigned to it. */
    public static function seesAllDefects(mixed $user, QcInspection $inspection): bool
    {
        if (!$user instanceof User) {
            return false;
        }
        $project = self::project($inspection);

        return self::isOwner($user, (string) $inspection->getAttribute('tenant_id'))
            || (self::is($user, $inspection->getAttribute('inspector_id')) && self::takesPart($user, $inspection))
            || ($project instanceof Project && DashboardProjectScope::allows($user, (string) $project->getKey()));
    }

    /** @param Builder<Ncr> $query */
    public static function listDefects(Builder $query, mixed $user, QcInspection $inspection): void
    {
        if (!self::seesAllDefects($user, $inspection)) {
            $query->where('assigned_to', $user instanceof User && self::takesPart($user, $inspection) ? (string) $user->id : '');
        }
    }

    public static function managesProject(mixed $user, ?Project $project): bool
    {
        return $user instanceof User && $project instanceof Project
            && (string) $user->tenant_id === (string) $project->getAttribute('tenant_id')
            && (RbacProtection::hasOwnerAuthority($user) || TaskCreationAuthority::isProjectPm((string) $user->id, $project));
    }

    public static function manages(mixed $user, QcInspection $inspection): bool
    {
        return self::managesProject($user, self::project($inspection));
    }

    public static function carriesOut(mixed $user, QcInspection $inspection): bool
    {
        $project = self::project($inspection);

        return $user instanceof User && $project instanceof Project
            && (string) $user->tenant_id === (string) $inspection->getAttribute('tenant_id')
            && ((self::is($user, $inspection->getAttribute('inspector_id')) && self::takesPart($user, $inspection))
                || TaskCreationAuthority::isProjectPm((string) $user->id, $project));
    }

    public static function updatesDefect(mixed $user, Ncr $ncr, QcInspection $inspection): bool
    {
        return self::is($user, $ncr->getAttribute('assigned_to')) && self::takesPart($user, $inspection);
    }

    public static function eligible(?Project $project, mixed $userId): bool
    {
        return $project instanceof Project && TaskCreationAuthority::eligibleAssignee($project, $userId);
    }

    public static function project(QcInspection $inspection): ?Project
    {
        $plan = $inspection->getRelationValue('qcPlan');
        $project = $plan instanceof \App\Models\QcPlan ? $plan->getRelationValue('project') : null;

        return $project instanceof Project ? $project : null;
    }

    private static function is(mixed $user, mixed $id): bool
    {
        return $user instanceof User && $id !== null && $id !== '' && strtolower((string) $id) === strtolower((string) $user->id);
    }
}
