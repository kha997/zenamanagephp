<?php

namespace App\Http\Controllers\Web;

use App\Http\Controllers\Controller;
use App\Models\EventRecord;
use App\Models\Project;
use App\Models\Task;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

class AppController extends Controller
{
    public function dashboard()
    {
        $tenantId = (string) Auth::user()?->tenant_id;

        $totalTasks = Task::query()->where('tenant_id', $tenantId)->count();
        $doneTasks = Task::query()->where('tenant_id', $tenantId)->where('status', 'done')->count();

        $dashboardStats = [
            'activeTasks' => Task::query()
                ->where('tenant_id', $tenantId)
                ->whereIn('status', ['todo', 'pending', 'in_progress'])
                ->count(),
            'completedToday' => Task::query()
                ->where('tenant_id', $tenantId)
                ->where('status', 'done')
                ->whereDate('updated_at', now()->toDateString())
                ->count(),
            'teamMembers' => User::query()->where('tenant_id', $tenantId)->count(),
            'projects' => Project::query()->where('tenant_id', $tenantId)->count(),
            'completionRate' => $totalTasks > 0
                ? round($doneTasks / $totalTasks * 100) . '%'
                : '0%',
        ];

        return view('app.dashboard', [
            'dashboardStats' => $dashboardStats,
            'recentProjects' => Project::query()
                ->where('tenant_id', $tenantId)
                ->orderByDesc('updated_at')
                ->limit(5)
                ->get(['id', 'tenant_id', 'name', 'code', 'status', 'progress']),
            'recentEvents' => EventRecord::query()
                ->where('tenant_id', $tenantId)
                ->with('actor:id,name')
                ->orderByDesc('occurred_at')
                ->limit(8)
                ->get(),
        ]);
    }

    /** OWN-2026-024 S0.5: the signed-in user (the route requires auth); used for the project scope of the pages. */
    private function viewer(): User
    {
        $user = Auth::user();
        if (!$user instanceof User) {
            abort(401);
        }

        return $user;
    }

    public function projects()
    {
        $tenantId = (string) Auth::user()?->tenant_id;

        // OWN-2026-024 S0.5 (Owner "Chọn W1"): only the projects this user leads or takes part in; the Owner sees all.
        $projects = Project::query()
            ->where('tenant_id', $tenantId)
            ->with('latestBaseline')
            ->whereIn('id', \App\Support\DashboardProjectScope::ids($this->viewer()))
            ->orderByDesc('updated_at')
            ->get(['id', 'tenant_id', 'name', 'code', 'status', 'progress', 'start_date', 'end_date', 'budget_total']);

        $delays = $projects->mapWithKeys(fn (Project $p) => [
            (string) $p->id => \App\Services\ProjectDelayStatus::evaluate($p, $p->latestBaseline),
        ]);

        return view('app.projects', [
            'projects' => $projects,
            'delays' => $delays,
        ]);
    }

    public function tasks(Request $request)
    {
        $tenantId = (string) Auth::user()?->tenant_id;

        $assignedTo = (string) $request->query('assigned_to', '');
        if ($assignedTo !== '' && !User::query()->where('tenant_id', $tenantId)->whereKey($assignedTo)->exists()) {
            $assignedTo = '';
        }

        // OWN-2026-024 S0.5 (Owner "Chọn W1"): only tasks of the projects this user leads or takes part in; the Owner sees all.
        // Owner "Chọn T1": plus any task assigned to this user (assigned_to, assignee_id or a task_assignments assignee row), even in a
        // project the user no longer leads or takes part in.
        $viewer = $this->viewer();
        $viewerId = (string) $viewer->id;
        $tasksQuery = Task::query()
            ->where('tenant_id', $tenantId)
            ->with(['project:id,tenant_id,name,code', 'assignee:id,name'])
            ->where(static function (\Illuminate\Database\Eloquent\Builder $visible) use ($viewer, $viewerId): void {
                $visible->whereIn('project_id', \App\Support\DashboardProjectScope::ids($viewer))
                    ->orWhere('assigned_to', $viewerId)
                    ->orWhere('assignee_id', $viewerId)
                    ->orWhereExists(static function (\Illuminate\Database\Query\Builder $assignment) use ($viewerId): void {
                        $assignment->select(\Illuminate\Support\Facades\DB::raw('1'))
                            ->from('task_assignments')
                            ->whereColumn('task_assignments.task_id', 'tasks.id')
                            ->where('task_assignments.user_id', $viewerId)
                            ->where('task_assignments.role', 'assignee'); // "assigned": not reviewer / observer
                    });
            })
            ->orderByDesc('updated_at')
            ->limit(200);

        if ($assignedTo !== '') {
            $tasksQuery->where('assigned_to', $assignedTo);
        }

        return view('app.tasks', [
            'tasks' => $tasksQuery->get(['id', 'tenant_id', 'project_id', 'name', 'title', 'status', 'priority', 'progress_percent', 'start_date', 'end_date', 'blocked_at', 'assigned_to']),
            'tenantUsers' => User::query()->where('tenant_id', $tenantId)->orderBy('name')->get(['id', 'tenant_id', 'name']),
            'assignedTo' => $assignedTo,
        ]);
    }

    public function calendar()
    {
        $tenantId = (string) Auth::user()?->tenant_id;

        $tasks = Task::query()
            ->where('tenant_id', $tenantId)
            ->whereNotNull('end_date')
            ->whereDate('end_date', '>=', now()->toDateString())
            ->whereDate('end_date', '<=', now()->addDays(30)->toDateString())
            ->with('project:id,tenant_id,name,code')
            ->orderBy('end_date')
            ->get(['id', 'tenant_id', 'project_id', 'name', 'title', 'status', 'end_date']);

        return view('app.calendar', [
            'tasksByDate' => $tasks->groupBy(fn (Task $task) => substr((string) $task->end_date, 0, 10)),
        ]);
    }

    public function documents()
    {
        return view('layouts.app-layout');
    }

    public function team()
    {
        return view('layouts.app-layout');
    }

    public function teamUsers()
    {
        return view('layouts.app-layout');
    }

    public function templates()
    {
        return view('layouts.app-layout');
    }

    public function settings()
    {
        return view('layouts.app-layout');
    }

    public function profile()
    {
        return view('layouts.app-layout');
    }
}
