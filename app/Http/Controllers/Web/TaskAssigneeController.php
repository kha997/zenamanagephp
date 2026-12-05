<?php

declare(strict_types=1);

namespace App\Http\Controllers\Web;

use App\Http\Controllers\Controller;
use App\Models\Project;
use App\Models\TaskAssignment;
use App\Models\User;
use App\Services\TaskAssignmentShares;
use App\Support\TaskCreationAuthority;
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
 * eligibility rule, TaskCreationAuthority::eligibleAssignee); other tenants are "not found". The task gets one primary
 * assignee at 100 % (M4); assigning again replaces the previous primary assignee. tasks.assigned_to follows the assignee.
 * Every change is audited as `task.assignee.changed` with before/after. No permission is added or granted.
 */
class TaskAssigneeController extends Controller
{
    public const AUDIT_ACTION = 'task.assignee.changed';

    public function update(Request $request, string $task): RedirectResponse
    {
        $validated = $request->validate(['assignee_id' => ['required', 'string']]);

        /** @var User $actor */
        $actor = Auth::user();
        $row = DB::table('tasks')->where('id', $task)->where('tenant_id', (string) $actor->tenant_id)->whereNull('deleted_at')->first();
        abort_if($row === null, 404);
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

        $before = TaskAssignmentShares::withTaskLock((string) $row->id, function () use ($row, $assigneeId, $actor): ?string {
            $previous = DB::table('tasks')->where('id', $row->id)->value('assigned_to');
            $previous = $previous === null ? null : (string) $previous;
            if ($previous === $assigneeId && TaskAssignmentShares::isAssigned((string) $row->id, $assigneeId)) {
                return $previous; // unchanged
            }

            DB::table('task_assignments')->where('task_id', $row->id)->where('role', TaskAssignment::ROLE_ASSIGNEE)->delete();
            TaskAssignment::query()->create([
                'task_id' => (string) $row->id,
                'tenant_id' => (string) $row->tenant_id,
                'user_id' => $assigneeId,
                'role' => TaskAssignment::ROLE_ASSIGNEE,
                'split_percent' => TaskAssignmentShares::DEFAULT_PERCENT,
                'assigned_by' => (string) $actor->getKey(),
                'assigned_at' => now(),
            ]);
            DB::table('tasks')->where('id', $row->id)->update(['assigned_to' => $assigneeId, 'updated_at' => now()]);

            DB::table('audit_logs')->insert([
                'user_id' => (string) $actor->getKey(),
                'action' => self::AUDIT_ACTION,
                'entity_type' => 'task',
                'entity_id' => (string) $row->id,
                'project_id' => (string) $row->project_id,
                'tenant_id' => (string) $row->tenant_id,
                'old_data' => json_encode(['assigned_to' => $previous]),
                'new_data' => json_encode(['assigned_to' => $assigneeId, 'split_percent' => TaskAssignmentShares::DEFAULT_PERCENT]),
                'ip_address' => request()->ip(),
                'user_agent' => request()->userAgent(),
                'route' => request()->path(),
                'method' => request()->method(),
                'meta' => json_encode(['source' => 'web.task.assignee', 'actor_id' => (string) $actor->getKey()]),
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            return $previous;
        });

        $name = (string) User::query()->whereKey($assigneeId)->value('name');

        return back()->with('status', $before === $assigneeId ? "{$name} đã là người phụ trách." : "Đã giao việc cho {$name}.");
    }
}
