<?php

declare(strict_types=1);

namespace App\Http\Controllers\Web;

use App\Http\Controllers\Controller;
use App\Models\Task;
use App\Models\User;
use App\Services\OpenWorkReadQuery;
use App\Support\DashboardProjectScope;
use App\Support\Rbac\RbacProtection;
use App\Support\VisibleTaskScope;
use App\Support\Work\OpenWorkItem;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\View\View;

/**
 * Trang "Khối lượng công việc" — việc đang mở (Task + Hạng mục thiết kế)
 * nhóm theo người, sắp theo tải giảm dần.
 * Spec: docs/superpowers/specs/2026-07-19-workload-view-design.md.
 *
 * myWork() là góc nhìn cá nhân của cùng dữ liệu — chỉ việc của
 * người đang đăng nhập, không có khối "Chưa phân công".
 * Spec: docs/superpowers/specs/2026-07-20-my-work-page-design.md
 */
class WorkloadPageController extends Controller
{
    public function __construct(private readonly OpenWorkReadQuery $openWorkReadQuery)
    {
    }

    public function index(): View
    {
        $tenantId = (string) Auth::user()?->tenant_id;

        $users = User::query()
            ->where('tenant_id', $tenantId)
            ->orderBy('name')
            ->get(['id', 'tenant_id', 'name']);

        $items = $this->limitToVisibleWork($this->openWorkReadQuery->collect($tenantId), $tenantId);

        $grouped = $items->groupBy(fn (OpenWorkItem $i) => $i->assignedTo ?? '__unassigned');

        $blocks = $users
            ->map(function (User $user) use ($grouped): array {
                /** @var Collection<int, OpenWorkItem> $list */
                $list = $grouped->get((string) $user->id, collect())->values();

                return [
                    'user' => $user,
                    'items' => $list,
                    'open_count' => $list->count(),
                    'overdue_count' => $list->where('isOverdue', true)->count(),
                    'blocked_count' => $list->where('isBlocked', true)->count(),
                ];
            })
            ->sortByDesc('open_count')
            ->values();

        $unassigned = $grouped->get('__unassigned', collect())->values();

        return view('app.workload', [
            'blocks' => $blocks,
            'unassigned' => $unassigned,
        ]);
    }

    /**
     * OWN-2026-024 S0.6, Owner decision "Chọn WL-1": the company Owner and holders of task.assign (Project Managers, who
     * allocate work) keep the whole-company view, so they can see who is overloaded across projects (accepted residual: they
     * see task names of projects they are not on). Everyone else sees only work of the projects it leads or takes part in,
     * plus work really assigned to it (T1). Another company never appears (the query is already tenant-scoped). No grant.
     *
     * @param Collection<int, OpenWorkItem> $items
     *
     * @return Collection<int, OpenWorkItem>
     */
    private function limitToVisibleWork(Collection $items, string $tenantId): Collection
    {
        $user = Auth::user();
        if (!$user instanceof User) {
            return collect();
        }
        if (RbacProtection::hasOwnerAuthority($user) || $user->hasPermission('task.assign')) {
            return $items;
        }

        $visibleProjectIds = DashboardProjectScope::ids($user)->pluck('projects.id')->map(fn ($id) => (string) $id)->flip();
        $visibleTaskIds = VisibleTaskScope::apply(Task::query()->where('tenant_id', $tenantId), $user)
            ->pluck('tasks.id')->map(fn ($id) => (string) $id)->flip();
        $userId = (string) $user->id;

        return $items->filter(function (OpenWorkItem $item) use ($visibleProjectIds, $visibleTaskIds, $userId): bool {
            if ($item->sourceType === 'task') {
                return $visibleTaskIds->has($item->sourceId);
            }

            return $item->assignedTo === $userId
                || ($item->projectId !== null && $visibleProjectIds->has($item->projectId));
        })->values();
    }

    public function myWork(): View
    {
        $tenantId = (string) Auth::user()?->tenant_id;
        $userId = (string) Auth::id();

        $items = $this->openWorkReadQuery->collect($tenantId)
            ->where('assignedTo', $userId)
            ->values();

        return view('app.my-work', [
            'items' => $items,
            'open_count' => $items->count(),
            'overdue_count' => $items->where('isOverdue', true)->count(),
            'blocked_count' => $items->where('isBlocked', true)->count(),
            // GAP-112 T-1: start / stop a timer from "my work".
            'running' => ($me = Auth::user()) instanceof User ? app(\App\Services\TimeTracking\TimeEntryService::class)->running($me) : null,
        ]);
    }
}
