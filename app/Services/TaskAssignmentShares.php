<?php

declare(strict_types=1);

namespace App\Services;

use Closure;
use Illuminate\Support\Facades\DB;

/**
 * OWN-2026-024 — SPLIT-PERCENT: the single rule for per-assignment workload shares (`task_assignments.split_percent`).
 *
 *  - A task's recorded shares may total at most 100 %.
 *  - NULL = "share not recorded" (rows written before the column existed). It is unknown, never zero (Owner decision M4):
 *    NULL rows are never counted, never rewritten and never backfilled automatically. Any allocation on a task that still has
 *    such a row fails closed ({@see assertFits()}) until the row is reconciled through the audited
 *    `task-assignments:shares` command.
 *  - No new row may be written without a recorded share ({@see assertRecorded()}; both TaskAssignment models enforce it on
 *    create). The approved single-assignee API default stays 100 %.
 *  - Check-then-write must run inside {@see withTaskLock()}: the task row is locked FOR UPDATE, so two concurrent assignment
 *    writes on the same task serialise and cannot both pass the 100 % check (or both pass a duplicate check).
 */
final class TaskAssignmentShares
{
    public const DEFAULT_PERCENT = 100.0;

    public const MAX_TOTAL = 100.0;

    /**
     * Run $callback in a transaction holding an exclusive lock on the task row.
     *
     * @template T
     *
     * @param Closure(): T $callback
     * @return T
     */
    public static function withTaskLock(string $taskId, Closure $callback): mixed
    {
        return DB::transaction(static function () use ($taskId, $callback) {
            $locked = DB::table('tasks')->where('id', $taskId)->lockForUpdate()->first(['id']);
            if ($locked === null) {
                throw TaskAssignmentShareException::taskNotFound();
            }

            return $callback();
        });
    }

    /**
     * Sum of the recorded shares of the task, optionally excluding one assignment (the one being updated). A LOCKING read, so
     * the result is current even if this ever runs inside an outer transaction that already took a consistent snapshot.
     */
    public static function allocated(string $taskId, ?string $excludeAssignmentId = null): float
    {
        $query = DB::table('task_assignments')->where('task_id', $taskId)->whereNotNull('split_percent')->lockForUpdate();
        if ($excludeAssignmentId !== null) {
            $query->where('id', '!=', $excludeAssignmentId);
        }

        return round((float) $query->sum('split_percent'), 2);
    }

    /** Normalise a requested share to the stored precision (DECIMAL(5,2)) before it is checked and written. */
    public static function normalise(float $percent): float
    {
        return round($percent, 2);
    }

    /** Is the user already assigned to the task (any role)? A locking read, for use inside {@see withTaskLock()}. */
    public static function isAssigned(string $taskId, string $userId): bool
    {
        return DB::table('task_assignments')->where('task_id', $taskId)->where('user_id', $userId)->lockForUpdate()->exists();
    }

    /** Number of the task's assignments whose share was never recorded (NULL). A locking read. */
    public static function unresolved(string $taskId): int
    {
        return DB::table('task_assignments')->where('task_id', $taskId)->whereNull('split_percent')->lockForUpdate()->count();
    }

    /** @throws TaskAssignmentShareException when the task still has assignments without a recorded share */
    public static function assertNoUnresolved(string $taskId): void
    {
        $unresolved = self::unresolved($taskId);
        if ($unresolved > 0) {
            throw TaskAssignmentShareException::unresolvedLegacyShares($unresolved);
        }
    }

    /**
     * @throws TaskAssignmentShareException when the task has unreconciled (NULL) shares, or when $percent would push the task's
     *                                      recorded total above 100 %
     */
    public static function assertFits(string $taskId, float $percent, ?string $excludeAssignmentId = null): void
    {
        self::assertNoUnresolved($taskId);
        $current = self::allocated($taskId, $excludeAssignmentId);
        if (round($current + self::normalise($percent), 2) > self::MAX_TOTAL) {
            throw TaskAssignmentShareException::exceedsTotal($current);
        }
    }

    /**
     * Shares for N primary assignees of a freshly created task: equal parts at the stored precision, the rounding remainder on
     * the first, so they total exactly 100 %. One assignee = the approved 100 % default.
     *
     * @return list<float>
     */
    public static function evenSplit(int $count): array
    {
        if ($count < 1) {
            return [];
        }
        $part = floor(self::MAX_TOTAL / $count * 100) / 100;
        $shares = array_fill(0, $count, $part);
        $shares[0] = round(self::MAX_TOTAL - $part * ($count - 1), 2);

        return $shares;
    }

    /**
     * OWN-2026-024 M4-a (Owner, 2026-12-04): the deterministic order of a task's primary assignees, the lowest user id first and
     * each user once. evenSplit() puts the rounding remainder on the first entry, so the division never depends on the order
     * the database returned the participants in.
     *
     * @param array<int, mixed> $userIds
     * @return list<string>
     */
    public static function orderedPrimaryAssignees(array $userIds): array
    {
        $ids = array_values(array_unique(array_map(static fn ($id): string => (string) $id, $userIds)));
        sort($ids, SORT_STRING);

        return $ids;
    }

    /** @throws \LogicException when a new assignment row would be written without a recorded share (M4) */
    public static function assertRecorded(mixed $percent): void
    {
        \App\Support\TaskAssignmentShareRule::assertRecorded($percent);
    }
}
