<?php

declare(strict_types=1);

namespace App\Support;

use Closure;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;

/**
 * OWN-2026-024 S0.57: who changed or deleted a task, with the old and new values, in audit_logs. Creation has its own row
 * (TaskCreationAuthority), and so has giving a task to one person on the task page (TaskAssigneeController).
 *
 * The task is read from the database before and after the change, with the people it is given to, the tasks it waits for, the
 * tasks that wait for it and its subtasks, so the row says what was really stored however many saves the change took. The change
 * and its row are stored together or not at all.
 */
final class TaskAudit
{
    public const UPDATED = 'task.updated';

    public const DELETED = 'task.deleted';

    private const NOT_A_CHANGE = ['created_at', 'updated_at', 'updated_by', 'last_activity_at'];

    /**
     * @template T
     *
     * @param Closure(): T $change
     * @param 'tasks'|'project_tasks' $table
     * @return T
     */
    public static function change(string $actorId, string $taskId, string $source, Closure $change, string $table = 'tasks'): mixed
    {
        return DB::transaction(static function () use ($actorId, $taskId, $source, $change, $table): mixed {
            // Task row first, then its assignments: the lock order of TaskAssignmentShares::withTaskLock().
            $before = self::read($table, $taskId);
            $result = $change();
            $after = self::read($table, $taskId);
            if ($before !== null) {
                self::record($actorId, $taskId, $source, $table, $before, $after);
            }

            return $result;
        });
    }

    /** @return array<string, mixed>|null null when there is no such task */
    private static function read(string $table, string $taskId): ?array
    {
        $row = DB::table($table)->where('id', $taskId)->lockForUpdate()->first();
        if ($row === null || ($row->deleted_at ?? null) !== null) {
            return null;
        }
        $task = Arr::except((array) $row, self::NOT_A_CHANGE);
        if ($table !== 'tasks') {
            return $task;
        }

        $task['assignments'] = DB::table('task_assignments')->where('task_id', $taskId)->orderBy('user_id')->orderBy('role')->get()
            ->map(static fn (object $assignment): array => Arr::only((array) $assignment, ['user_id', 'role', 'split_percent', 'status', 'notes']))->all();
        $task['waits_for'] = DB::table('task_dependencies')->where('task_id', $taskId)->orderBy('dependency_id')->pluck('dependency_id')->all();
        // Deleting this task also ends their waiting (the database removes the link), so its row names them.
        $task['needed_by'] = DB::table('task_dependencies')->where('dependency_id', $taskId)->orderBy('task_id')->pluck('task_id')->all();

        // S0.61: deleting this task also takes these out of it (KeepsSubtasks).
        $task['subtasks'] = DB::table('tasks')->where('parent_id', $taskId)->orderBy('id')->pluck('id')->all();

        return $task;
    }

    /**
     * @param array<string, mixed> $before
     * @param array<string, mixed>|null $after
     */
    private static function record(string $actorId, string $taskId, string $source, string $table, array $before, ?array $after): void
    {
        $old = $after === null
            ? array_filter($before, static fn (mixed $value): bool => $value !== null && $value !== [])
            : array_filter($before, static fn (mixed $value, string $key): bool => $value !== $after[$key], ARRAY_FILTER_USE_BOTH);
        if ($old === []) {
            return;
        }

        $projectId = $before['project_id'] ?? null;
        DB::table('audit_logs')->insert([
            'user_id' => $actorId,
            'action' => $after === null ? self::DELETED : self::UPDATED,
            'entity_type' => $table === 'tasks' ? 'task' : 'project_task',
            'entity_id' => $taskId,
            'project_id' => $projectId,
            'tenant_id' => $before['tenant_id'] ?? DB::table('projects')->where('id', $projectId)->value('tenant_id'),
            'old_data' => json_encode($old, JSON_THROW_ON_ERROR),
            'new_data' => $after === null ? null : json_encode(Arr::only($after, array_keys($old)), JSON_THROW_ON_ERROR),
            'ip_address' => request()->ip(),
            'user_agent' => request()->userAgent(),
            'route' => request()->path(),
            'method' => request()->method(),
            'meta' => json_encode(['source' => $source], JSON_THROW_ON_ERROR),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }
}
