<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\User;
use App\Services\TaskAssignmentShareException;
use App\Services\TaskAssignmentShares;
use App\Support\Rbac\RbacProtection;
use App\Support\Rbac\SecurityAudit;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * OWN-2026-024 M4 — the only reconciliation path for assignment shares that were never recorded (`split_percent` NULL).
 *
 *  - `report` (read-only, aggregate counts only; `--task=` lists one task's assignment ids, roles and shares — no names or
 *    e-mails).
 *  - `set` records ONE unrecorded share. Never infers: the operator states the value. Dry run unless `--apply`.
 *    Requires `--reason` and an approving app user with canonical Owner authority in the task's company (`--approved-by`).
 *    Runs under the task-row lock: the row must still be NULL and the task's recorded total plus the new share must stay
 *    ≤ 100 %. The change and its strict audit row (`task_assignment.share_reconciled`) commit together or not at all.
 *
 * There is no bulk or automatic mode (M4: no automatic historical backfill). A recorded share is changed through the normal
 * authorised API, not here.
 */
class TaskAssignmentSharesCommand extends Command
{
    protected $signature = 'task-assignments:shares
        {action : report|set}
        {--task= : (report) list one task\'s assignments}
        {--assignment= : (set) id of the assignment whose share is unrecorded}
        {--percent= : (set) the share to record, 0–100}
        {--reason= : (set) why this value is correct (required)}
        {--approval= : (set) approval reference (ticket / Owner decision)}
        {--approved-by= : (set) e-mail of the approving Owner of the task\'s company}
        {--apply : (set) write the change; without it nothing is written}
        {--yes : do not ask for confirmation}';

    protected $description = 'OWN-2026-024 M4: report unrecorded task-assignment shares and reconcile one of them (audited).';

    public function handle(): int
    {
        return match ((string) $this->argument('action')) {
            'report' => $this->report(),
            'set' => $this->set(),
            default => $this->reject('Unknown action. Use report or set.'),
        };
    }

    private function report(): int
    {
        $task = trim((string) $this->option('task'));
        if ($task !== '') {
            $rows = DB::table('task_assignments')->where('task_id', $task)->orderBy('id')->get(['id', 'role', 'assignment_type', 'split_percent']);
            $this->table(['Assignment', 'Role', 'Type', 'Share'], $rows->map(fn ($r): array => [
                $r->id, $r->role, $r->assignment_type, $r->split_percent === null ? 'UNRECORDED' : $r->split_percent,
            ])->all());

            return self::SUCCESS;
        }

        $overAllocated = DB::table('task_assignments')->whereNotNull('split_percent')
            ->select('task_id')->groupBy('task_id')->havingRaw('SUM(split_percent) > ?', [TaskAssignmentShares::MAX_TOTAL])->get()->count();
        $duplicates = DB::table('task_assignments')->whereNotNull('user_id')
            ->select('task_id', 'user_id')->groupBy('task_id', 'user_id')->havingRaw('COUNT(*) > 1')->get()->count();

        $this->table(['Measure', 'Count'], [
            ['assignments', DB::table('task_assignments')->count()],
            ['assignments with an unrecorded share', DB::table('task_assignments')->whereNull('split_percent')->count()],
            ['tasks blocked by unrecorded shares', DB::table('task_assignments')->whereNull('split_percent')->distinct()->count('task_id')],
            ['tasks with recorded shares above 100 %', $overAllocated],
            ['(task, user) pairs assigned more than once', $duplicates],
        ]);

        return self::SUCCESS;
    }

    private function set(): int
    {
        $assignmentId = trim((string) $this->option('assignment'));
        $reason = trim((string) $this->option('reason'));
        $percentRaw = $this->option('percent');
        if ($assignmentId === '' || $reason === '' || !is_numeric($percentRaw)) {
            return $this->reject('--assignment, a numeric --percent and --reason are required.');
        }
        $percent = TaskAssignmentShares::normalise((float) $percentRaw);
        if ($percent < 0 || $percent > TaskAssignmentShares::MAX_TOTAL) {
            return $this->reject('--percent must be between 0 and 100.');
        }

        $row = DB::table('task_assignments')->where('id', $assignmentId)->first(['id', 'task_id', 'tenant_id', 'split_percent']);
        if ($row === null) {
            return $this->reject('Assignment not found.');
        }
        if ($row->split_percent !== null) {
            return $this->reject('This assignment already has a recorded share; change it through the authorised API instead.');
        }
        $taskTenant = (string) DB::table('tasks')->where('id', $row->task_id)->value('tenant_id');

        /** @var User|null $approver */
        $approver = User::query()->whereRaw('LOWER(email) = ?', [mb_strtolower(trim((string) $this->option('approved-by')))])->first();
        if (!RbacProtection::hasOwnerAuthority($approver)) {
            return $this->reject('--approved-by must name an active Owner holding the canonical owner authority.');
        }
        /** @var User $approver */
        if ($taskTenant === '' || (string) $approver->tenant_id !== $taskTenant) {
            return $this->reject('The approving Owner belongs to another company than this task.');
        }

        if (!$this->option('apply')) {
            $this->info("DRY RUN: would record {$percent}% on assignment {$assignmentId} (task {$row->task_id}). Nothing written; add --apply.");

            return self::SUCCESS;
        }
        if (!$this->option('yes') && !$this->confirm("Record {$percent}% on assignment {$assignmentId}?")) {
            return self::FAILURE;
        }

        $actor = SecurityAudit::serverActor() . ';approved-by:' . $approver->id;

        try {
            TaskAssignmentShares::withTaskLock((string) $row->task_id, function () use ($assignmentId, $percent, $row, $approver, $taskTenant, $actor, $reason): void {
                $current = DB::table('task_assignments')->where('id', $assignmentId)->lockForUpdate()->value('split_percent');
                if ($current !== null) {
                    throw new \RuntimeException('The share was recorded concurrently; nothing changed.');
                }
                $allocated = TaskAssignmentShares::allocated((string) $row->task_id);
                if (round($allocated + $percent, 2) > TaskAssignmentShares::MAX_TOTAL) {
                    throw TaskAssignmentShareException::exceedsTotal($allocated);
                }
                DB::table('task_assignments')->where('id', $assignmentId)->update(['split_percent' => $percent, 'updated_at' => now()]);
                SecurityAudit::record(
                    (string) $approver->id,
                    $taskTenant,
                    'task_assignment.share_reconciled',
                    'task_assignment',
                    $assignmentId,
                    $actor,
                    ['split_percent' => $percent, 'task_id' => (string) $row->task_id, 'reason' => $reason, 'approval' => $this->option('approval') ?: null],
                    ['split_percent' => null],
                );
            });
        } catch (TaskAssignmentShareException|\RuntimeException $e) {
            return $this->reject($e->getMessage());
        }

        $this->info("Recorded {$percent}% on assignment {$assignmentId}; audited as task_assignment.share_reconciled.");

        return self::SUCCESS;
    }

    private function reject(string $message): int
    {
        $this->error($message);

        return self::FAILURE;
    }
}
