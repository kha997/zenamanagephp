<?php

declare(strict_types=1);

namespace App\Support;

use App\Models\Task;
use App\Models\User;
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
     * For an answer: the ids of $ids that name a task the user may see (VisibleTaskScope), in the same order. A list of projects can
     * hold many tasks, so the ids the user may see are read once per request.
     *
     * @param array<array-key, mixed> $ids
     * @return list<string>
     */
    public static function seenBy(mixed $user, array $ids): array
    {
        $ids = array_values(array_filter($ids, 'is_string'));
        if ($ids === [] || !$user instanceof User) {
            return [];
        }
        $key = 'visible_task_ids:' . $user->id;
        $seen = request()->attributes->get($key);
        if (!is_array($seen)) {
            $tasks = DB::table('tasks');
            VisibleTaskScope::constrain($tasks, 'id', $user);
            $seen = $tasks->pluck('id')->mapWithKeys(static fn (mixed $id): array => [strtoupper((string) $id) => true])->all();
            request()->attributes->set($key, $seen);
        }

        return array_values(array_filter($ids, static fn (string $id): bool => isset($seen[strtoupper($id)])));
    }

    /**
     * For an edit: $waitsFor with the tasks $taskId waits for now that the user may not see. The user was never shown them, so a list
     * sent back must not end that waiting. Call it inside TaskAudit::change(), which holds the lock on the task.
     *
     * @param array<array-key, string> $waitsFor
     * @return list<string>
     */
    public static function withUnseen(mixed $user, string $taskId, array $waitsFor): array
    {
        $listed = json_decode((string) DB::table('tasks')->where('id', $taskId)->value('dependencies_json'), true);
        $now = self::stored(array_filter([...(is_array($listed) ? $listed : []), ...DB::table('task_dependencies')->where('task_id', $taskId)->pluck('dependency_id')->all()], 'is_string'));
        $seen = DB::table('tasks')->whereIn('id', $now);
        VisibleTaskScope::constrain($seen, 'id', $user);

        return [...array_values($waitsFor), ...array_values(array_diff($now, $seen->pluck('id')->all()))];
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
}
