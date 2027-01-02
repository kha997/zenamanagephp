<?php

declare(strict_types=1);

namespace App\Models\Concerns;

use Illuminate\Support\Facades\DB;

/**
 * OWN-2026-024 S0.61: the database deletes every task below a deleted one (`tasks.parent_id` cascades). Nobody is told of that, and no
 * log names them, so before a task is deleted its subtasks are taken out of it: they stay, without a parent. TaskAudit names them in
 * the row of the deletion.
 */
trait KeepsSubtasks
{
    protected static function bootKeepsSubtasks(): void
    {
        static::deleting(static function (self $task): void {
            DB::table('tasks')->where('parent_id', (string) $task->getKey())->update(['parent_id' => null, 'updated_at' => now()]);
        });
    }
}
