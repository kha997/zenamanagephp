<?php

declare(strict_types=1);

namespace App\Support;

use App\Models\Task;
use App\Models\User;
use App\Support\Rbac\RbacProtection;
use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Facades\DB;

/**
 * OWN-2026-024 S0.5/S0.6 — which tasks a page may list to a user (Owner decisions "Chọn W1", "Chọn T1", "Làm S0.6").
 *
 * A task of a project the user may see (`DashboardProjectScope`: its PM or an active participant, with project.view; the
 * company Owner sees every project of its company), PLUS any task really assigned to the user: `tasks.assigned_to`,
 * `tasks.assignee_id`, or a `task_assignments` row with role `assignee` (not reviewer / observer, as in TaskPolicy).
 * The caller keeps its own company (tenant) filter; this only narrows within it.
 */
final class VisibleTaskScope
{
    /**
     * @template TModel of \Illuminate\Database\Eloquent\Model
     *
     * @param EloquentBuilder<TModel> $tasks
     *
     * @return EloquentBuilder<TModel>
     */
    public static function apply(EloquentBuilder $tasks, User $user): EloquentBuilder
    {
        $userId = (string) $user->id;

        return $tasks->where(static function (EloquentBuilder $visible) use ($user, $userId): void {
            $visible->whereIn('tasks.project_id', DashboardProjectScope::ids($user))
                ->orWhere('tasks.assigned_to', $userId)
                ->orWhere('tasks.assignee_id', $userId)
                ->orWhereExists(static function (QueryBuilder $assignment) use ($userId): void {
                    $assignment->select(DB::raw('1'))
                        ->from('task_assignments')
                        ->whereColumn('task_assignments.task_id', 'tasks.id')
                        ->where('task_assignments.user_id', $userId)
                        ->where('task_assignments.role', 'assignee');
                });
        });
    }

    /**
     * OWN-2026-024 S0.12 — whether $user may act on task $taskId of its own company: the Owner (canonical Owner authority) on
     * any task of the company, everyone else only on a task apply() would list. Anything that is not a User may act on none.
     */
    public static function allowsFor(mixed $user, string $taskId): bool
    {
        if (!$user instanceof User || (string) $user->tenant_id === '') {
            return false;
        }
        $task = Task::query()->where('tasks.tenant_id', (string) $user->tenant_id)->whereKey($taskId);

        return RbacProtection::hasOwnerAuthority($user) ? $task->exists() : self::apply($task, $user)->exists();
    }
}
