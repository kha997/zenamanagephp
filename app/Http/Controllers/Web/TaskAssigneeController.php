<?php

declare(strict_types=1);

namespace App\Http\Controllers\Web;

use App\Http\Controllers\Controller;
use App\Models\Project;
use App\Models\TaskAssignment;
use App\Models\User;
use App\Services\SiteWorkNotices;
use App\Services\TaskAssignmentShareException;
use App\Services\TaskAssignmentShares;
use App\Support\TaskCreationAuthority;
use App\Support\VisibleTaskScope;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

/**
 * OWN-2026-024 Design Pilot v0.1 — assign a task to one person from the task page (UAT step 5), so it shows in their
 * "Việc của tôi" (which reads tasks.assigned_to).
 *
 * Same authority as the API assignment (api/v1/task-assignments, O-13): the existing `task.assign` code (route gate) AND
 * being the PM of the task's project. The assignee must be the project's PM or an active project member (the O-17
 * eligibility rule, TaskCreationAuthority::eligibleAssignee); other tenants are "not found". The task has one assignee
 * through this form: the share still free on the task, or the replaced assignee's share handed over unchanged; shares are
 * never pushed above 100 % and co-assignees are never removed (see assignLocked). tasks.assigned_to follows the assignee.
 * Every change is audited as `task.assignee.changed` with before/after. No permission is added or granted.
 */
class TaskAssigneeController extends Controller
{
    public const AUDIT_ACTION = 'task.assignee.changed';

    public function update(Request $request, string $task, SiteWorkNotices $notices): RedirectResponse
    {
        $validated = $request->validate(['assignee_id' => ['required', 'string']]);

        /** @var User $actor */
        $actor = Auth::user();
        $row = DB::table('tasks')->where('id', $task)->where('tenant_id', (string) $actor->tenant_id)->whereNull('deleted_at')->first();
        // OWN-2026-024 S0.27: a task the user may not see is answered exactly like a missing one.
        abort_if($row === null || !VisibleTaskScope::allowsFor($actor, (string) $row->id), 404);
        $project = Project::query()->where('tenant_id', (string) $actor->tenant_id)->whereKey((string) $row->project_id)->first();
        abort_if($project === null, 404);

        if (!TaskCreationAuthority::isProjectPm((string) $actor->getKey(), $project)) {
            return back()->withErrors(['assignee_id' => 'Chỉ PM của dự án mới được giao việc.']);
        }

        $assigneeId = (string) $validated['assignee_id'];
        // Exact stored id only (as F-3/F-3b): on MySQL a case-changed copy would match the row but never equal it in PHP.
        $stored = DB::table('users')->where('id', $assigneeId)->where('tenant_id', (string) $project->tenant_id)->value('id');
        if ($stored === null || (string) $stored !== $assigneeId || !TaskCreationAuthority::eligibleAssignee($project, $assigneeId)) {
            return back()->withErrors(['assignee_id' => 'Chỉ giao được cho PM hoặc thành viên của dự án.']);
        }

        try {
            $outcome = TaskAssignmentShares::withTaskLock((string) $row->id, fn (): array => $this->assignLocked($row, $assigneeId, $actor));
        } catch (TaskAssignmentShareException $e) {
            return back()->withErrors(['assignee_id' => match ($e->reason) {
                TaskAssignmentShareException::REASON_UNRESOLVED_LEGACY_SHARES => 'Công việc còn phân công cũ chưa ghi tỷ lệ; cần đối chiếu trước khi giao lại.',
                TaskAssignmentShareException::REASON_EXCEEDS_TOTAL => 'Tỷ lệ phân công của công việc đã đủ 100%; không còn phần để giao thêm.',
                default => 'Không thể giao việc này.',
            }]);
        }
        if ($outcome['refused'] !== null) {
            return back()->withErrors(['assignee_id' => $outcome['refused']]);
        }

        if (!$outcome['unchanged']) {
            $notices->taskAssigned((string) $row->id, $assigneeId, (string) $actor->getKey());
        }

        $name = (string) User::query()->whereKey($assigneeId)->value('name');

        return back()->with('status', $outcome['unchanged'] ? "{$name} đã là người phụ trách." : "Đã giao việc cho {$name} ({$outcome['share']}%).");
    }

    /**
     * Runs under the task-row lock and keeps every SPLIT-PERCENT / M4 invariant (review H-1):
     *  - a task with assignments whose share was never recorded is refused until reconciled (assertNoUnresolved);
     *  - with NO assignee row, the new assignee gets the share still free on the task (100 % minus reviewer/watcher/other
     *    shares), checked by assertFits; nothing free → refused;
     *  - with exactly ONE assignee row, that row's share is handed over to the new assignee unchanged (total unchanged);
     *    reviewer and watcher rows are never touched;
     *  - with SEVERAL assignee rows (co-assignees, e.g. from a template), the simple form refuses: nobody is removed.
     * The audit records the replaced row in full, so no co-assignee or recorded hours disappear without a trace.
     *
     * @return array{refused: ?string, unchanged: bool, share: float}
     */
    private function assignLocked(object $row, string $assigneeId, User $actor): array
    {
        $taskId = (string) $row->id;
        TaskAssignmentShares::assertNoUnresolved($taskId);

        $assignees = DB::table('task_assignments')->where('task_id', $taskId)->where('role', TaskAssignment::ROLE_ASSIGNEE)
            ->lockForUpdate()->get(['id', 'user_id', 'split_percent', 'status', 'actual_hours', 'assigned_at']);
        if ($assignees->count() > 1) {
            return ['refused' => 'Công việc đang có nhiều người cùng phụ trách; màn hình này chỉ giao cho một người.', 'unchanged' => false, 'share' => 0.0];
        }
        $current = $assignees->first();
        $previous = DB::table('tasks')->where('id', $taskId)->value('assigned_to');
        $previous = $previous === null ? null : (string) $previous;
        if ($current !== null && (string) $current->user_id === $assigneeId) {
            if ($previous !== $assigneeId) {
                // Review R-L1: assigned_to was out of step with the assignment row; re-aligning it is a change and is audited.
                DB::table('tasks')->where('id', $taskId)->update(['assigned_to' => $assigneeId, 'updated_at' => now()]);
                $this->writeAudit($row, $actor, ['assigned_to' => $previous, 'replaced_assignment' => null], ['assigned_to' => $assigneeId, 'split_percent' => (float) $current->split_percent], 'web.task.assignee.resync');
            }

            return ['refused' => null, 'unchanged' => true, 'share' => (float) $current->split_percent];
        }
        if (TaskAssignmentShares::isAssigned($taskId, $assigneeId)) {
            return ['refused' => 'Người này đang là người duyệt hoặc theo dõi công việc; hãy chọn người khác.', 'unchanged' => false, 'share' => 0.0];
        }

        if ($current !== null) {
            $share = (float) $current->split_percent;            // hand the existing share over: the total does not change
            DB::table('task_assignments')->where('id', $current->id)->delete();
        } else {
            // Exactly the free share (shares are all recorded: assertNoUnresolved ran above), so it fits by construction; a task
            // with no free share is refused. (Review R-L2: the former extra assertFits call could never fail here.)
            $share = round(TaskAssignmentShares::MAX_TOTAL - TaskAssignmentShares::allocated($taskId), 2);
            if ($share <= 0.0) {
                throw TaskAssignmentShareException::exceedsTotal(TaskAssignmentShares::allocated($taskId));
            }
        }

        TaskAssignment::query()->create([
            'task_id' => $taskId,
            'tenant_id' => (string) $row->tenant_id,
            'user_id' => $assigneeId,
            'role' => TaskAssignment::ROLE_ASSIGNEE,
            'split_percent' => $share,
            'assigned_by' => (string) $actor->getKey(),
            'assigned_at' => now(),
        ]);
        DB::table('tasks')->where('id', $taskId)->update(['assigned_to' => $assigneeId, 'updated_at' => now()]);

        DB::table('audit_logs')->insert([
                'user_id' => (string) $actor->getKey(),
                'action' => self::AUDIT_ACTION,
                'entity_type' => 'task',
                'entity_id' => $taskId,
                'project_id' => (string) $row->project_id,
                'tenant_id' => (string) $row->tenant_id,
                'old_data' => json_encode(['assigned_to' => $previous, 'replaced_assignment' => $current === null ? null : [
                    'user_id' => (string) $current->user_id, 'split_percent' => $current->split_percent === null ? null : (float) $current->split_percent,
                    'status' => $current->status, 'actual_hours' => $current->actual_hours, 'assigned_at' => $current->assigned_at,
                ]]),
                'new_data' => json_encode(['assigned_to' => $assigneeId, 'split_percent' => $share]),
                'ip_address' => request()->ip(),
                'user_agent' => request()->userAgent(),
                'route' => request()->path(),
                'method' => request()->method(),
                'meta' => json_encode(['source' => 'web.task.assignee', 'actor_id' => (string) $actor->getKey()]),
                'created_at' => now(),
                'updated_at' => now(),
            ]);

        return ['refused' => null, 'unchanged' => false, 'share' => $share];
    }

    /**
     * @param array<string, mixed> $old
     * @param array<string, mixed> $new
     */
    private function writeAudit(object $row, User $actor, array $old, array $new, string $source): void
    {
        DB::table('audit_logs')->insert([
            'user_id' => (string) $actor->getKey(),
            'action' => self::AUDIT_ACTION,
            'entity_type' => 'task',
            'entity_id' => (string) $row->id,
            'project_id' => (string) $row->project_id,
            'tenant_id' => (string) $row->tenant_id,
            'old_data' => json_encode($old),
            'new_data' => json_encode($new),
            'ip_address' => request()->ip(),
            'user_agent' => request()->userAgent(),
            'route' => request()->path(),
            'method' => request()->method(),
            'meta' => json_encode(['source' => $source, 'actor_id' => (string) $actor->getKey()]),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }
}
