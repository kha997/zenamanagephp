<?php

declare(strict_types=1);

namespace App\Support;

use App\Models\Task;
use Illuminate\Support\Facades\DB;

/**
 * OWN-2026-024 S0.58: the list of tasks a task waits for, as the general edit of a task sends it.
 *
 * The application reads the list from two places: the links (`task_dependencies`) and `tasks.dependencies_json`. Both are written.
 */
final class TaskDependencyList
{
    /**
     * The ids as they are stored, in the order given, each once. MySQL finds a task by its id in either case.
     *
     * @param array<array-key, string> $ids ids that passed VisibleTaskScope::existsRule()
     * @return list<string>
     */
    public static function stored(array $ids): array
    {
        $stored = [];
        foreach (DB::table('tasks')->whereIn('id', array_values($ids))->pluck('id') as $id) {
            $stored[strtoupper((string) $id)] = (string) $id;
        }

        return array_values(array_unique(array_filter(array_map(static fn (string $id): ?string => $stored[strtoupper($id)] ?? null, array_values($ids)))));
    }

    /**
     * Whether one of $waitsFor waits, directly or through other tasks, for $taskId. Only tasks the user may see are followed, as in
     * the v1 edit (S0.39): the answer would otherwise tell that a hidden task exists.
     *
     * @param list<string> $waitsFor
     */
    public static function closesLoop(mixed $user, string $taskId, array $waitsFor): bool
    {
        $visited = [];
        $toVisit = $waitsFor;
        while ($toVisit !== []) {
            $current = array_pop($toVisit);
            if (!is_string($current) || isset($visited[strtoupper($current)])) {
                continue;
            }
            if (strcasecmp($current, $taskId) === 0) {
                return true;
            }
            $visited[strtoupper($current)] = true;
            if (VisibleTaskScope::allowsFor($user, $current)) {
                array_push($toVisit, ...DB::table('task_dependencies')->where('task_id', $current)->pluck('dependency_id')->all());
                array_push($toVisit, ...array_values(Task::query()->find($current)->dependencies_json ?? []));
            }
        }

        return false;
    }

    /**
     * Makes the links of $task exactly $waitsFor. A link to a task the user may not see stays: the user was never shown it. It stays
     * only here, not in dependencies_json, because the answer of the edit shows that column.
     *
     * @param list<string> $waitsFor
     */
    public static function replaceLinks(mixed $user, Task $task, array $waitsFor): void
    {
        $visible = DB::table('task_dependencies')->where('task_id', (string) $task->id);
        VisibleTaskScope::constrain($visible, 'dependency_id', $user);
        $hidden = DB::table('task_dependencies')->where('task_id', (string) $task->id)->pluck('dependency_id')->diff($visible->pluck('dependency_id'))->all();

        $task->dependencies()->syncWithPivotValues([...$hidden, ...$waitsFor], ['tenant_id' => (string) $task->tenant_id]);
    }
}
