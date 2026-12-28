<?php

declare(strict_types=1);

namespace App\Http\Controllers\Web;

use App\Http\Controllers\Controller;
use App\Models\ChangeRequest;
use App\Models\Contract;
use App\Models\MaterialReceipt;
use App\Models\MaterialRequest;
use App\Models\Ncr;
use App\Models\QcInspection;
use App\Models\Rfi;
use App\Models\Submittal;
use App\Support\SiteTime;
use App\Support\VisibleRecordScope;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Auth;

class ProcurementDashboardController extends Controller
{
    public function __invoke(): View
    {
        $this->authorize('viewAny', MaterialRequest::class);

        $tenantId = (string) Auth::user()?->tenant_id;

        $requestCount = MaterialRequest::query()
            ->whereHas('project', function ($query) use ($tenantId): void {
                $query->where('tenant_id', $tenantId);
            })
            ->count();

        $receiptCount = MaterialReceipt::query()
            ->where('tenant_id', $tenantId)
            ->count();

        // OWN-2026-024 S0.42: RFIs and submittals of the projects the user may see, as in the linked lists.
        $rfiOpenCount = Rfi::query()
            ->where('tenant_id', $tenantId)
            ->tap(static fn (Builder $visible) => VisibleRecordScope::listRfis($visible, Auth::user()))
            ->whereIn('status', ['open', 'escalated'])
            ->count();

        $rfiOverdueCount = Rfi::query()
            ->where('tenant_id', $tenantId)
            ->tap(static fn (Builder $visible) => VisibleRecordScope::listRfis($visible, Auth::user()))
            ->whereIn('status', ['open', 'escalated'])
            ->whereNotNull('due_date')
            ->where('due_date', '<', SiteTime::today())
            ->count();

        $submittalPendingCount = Submittal::query()
            ->where('tenant_id', $tenantId)
            ->tap(static fn (Builder $visible) => VisibleRecordScope::listSubmittals($visible, Auth::user()))
            ->whereIn('status', ['submitted', 'pending_review'])
            ->count();

        $changeRequestPendingCount = ChangeRequest::query()
            ->where('tenant_id', $tenantId)
            // OWN-2026-024 S0.30: the number the linked list shows.
            ->tap(static fn (Builder $visible) => VisibleRecordScope::listChangeRequests($visible, Auth::user()))
            ->where('status', 'submitted')
            ->count();

        $inspectionScheduledCount = QcInspection::query()
            ->where('tenant_id', $tenantId)
            ->where('status', 'scheduled')
            ->count();

        $ncrOpenCount = Ncr::query()
            ->where('tenant_id', $tenantId)
            ->whereIn('status', ['open', 'in_progress'])
            ->count();

        $contractActiveCount = Contract::query()
            ->where('tenant_id', $tenantId)
            ->where('status', 'active')
            ->count();

        $recentRfis = Rfi::query()
            ->where('tenant_id', $tenantId)
            ->tap(static fn (Builder $visible) => VisibleRecordScope::listRfis($visible, Auth::user()))
            ->with('project:id,tenant_id,name')
            ->orderByDesc('created_at')
            ->limit(5)
            ->get();

        return view('dashboard', [
            'requestCount' => $requestCount,
            'receiptCount' => $receiptCount,
            'rfiOpenCount' => $rfiOpenCount,
            'rfiOverdueCount' => $rfiOverdueCount,
            'submittalPendingCount' => $submittalPendingCount,
            'changeRequestPendingCount' => $changeRequestPendingCount,
            'inspectionScheduledCount' => $inspectionScheduledCount,
            'ncrOpenCount' => $ncrOpenCount,
            'contractActiveCount' => $contractActiveCount,
            'recentRfis' => $recentRfis,
        ]);
    }
}
