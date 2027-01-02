<?php

declare(strict_types=1);

namespace App\Http\Controllers\Web;

use App\Http\Controllers\Api\InspectionController as ApiInspectionController;
use App\Http\Controllers\Api\TaskController as ApiTaskController;
use App\Http\Controllers\Controller;
use App\Http\Controllers\Web\Concerns\AddsSitePhotos;
use App\Http\Controllers\Web\Concerns\DelegatesToApiControllers;
use App\Models\Ncr;
use App\Models\Project;
use App\Models\QcInspection;
use App\Models\QcPlan;
use App\Models\User;
use App\Services\SitePhotoService;
use App\Support\InspectionAuthority;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Throwable;

class InspectionPageController extends Controller
{
    use AddsSitePhotos;
    use DelegatesToApiControllers;

    public function index(Request $request): View
    {
        $tenantId = (string) Auth::user()?->tenant_id;

        $query = QcInspection::query()
            ->where('tenant_id', $tenantId)
            ->with(['qcPlan:id,title,project_id', 'inspector:id,name']);
        // OWN-2026-024 S0.19: only the inspections the user may see (InspectionAuthority).
        InspectionAuthority::listInspections($query, Auth::user());

        if ($status = $request->query('status')) {
            $query->where('status', $status);
        }

        if ($search = $request->query('search')) {
            $query->where('title', 'like', "%{$search}%");
        }

        return view('inspections.index', [
            'inspections' => $query->orderByDesc('inspection_date')->paginate(20)->withQueryString(),
            'currentStatus' => (string) $request->query('status', ''),
            'currentSearch' => (string) $request->query('search', ''),
            'mayCreate' => $this->managedProjects()->isNotEmpty(),
        ]);
    }

    public function create(): View
    {
        $projects = $this->managedProjects();

        return view('inspections.create', [
            'qcPlans' => QcPlan::query()
                ->whereIn('project_id', $projects->modelKeys())
                ->orderBy('title')
                ->get(['id', 'tenant_id', 'project_id', 'title']),
            'inspectors' => $this->peopleOf($projects),
        ]);
    }

    public function createPlan(): View
    {
        return view('inspections.plan-create', ['projects' => $this->managedProjects()]);
    }

    public function storePlan(Request $request, ApiInspectionController $apiController): RedirectResponse
    {
        $validated = $request->validate([
            'project_id' => ['required', 'string'],
            'title' => ['required', 'string', 'max:255'],
            'description' => ['nullable', 'string', 'max:2000'],
            'start_date' => ['nullable', 'date'],
            'end_date' => ['nullable', 'date', 'after_or_equal:start_date'],
        ], ApiInspectionController::MESSAGES, ApiInspectionController::ATTRIBUTES);

        $validated = array_filter($validated, static fn ($value) => $value !== null && $value !== '');

        try {
            $response = $apiController->storePlan($this->buildApiRequest($request, $validated));
        } catch (Throwable) {
            return back()->withInput()->with('error', 'Không thể tạo kế hoạch QC.');
        }

        return $this->stepResponse($response, route('operator.inspections.create'), 'Đã tạo kế hoạch QC');
    }

    /**
     * S0.19: the projects the user manages (the company Owner: every live project of its company; anyone else: the projects
     * it is the manager of).
     *
     * @return \Illuminate\Database\Eloquent\Collection<int, Project>
     */
    private function managedProjects(): \Illuminate\Database\Eloquent\Collection
    {
        $user = Auth::user();
        if (!$user instanceof User || !$user->hasPermission('inspection.create')) {
            return new \Illuminate\Database\Eloquent\Collection();
        }
        $query = Project::query()->where('tenant_id', (string) $user->tenant_id)->orderBy('name');
        if (!InspectionAuthority::isOwner($user, (string) $user->tenant_id)) {
            $query->where('pm_id', (string) $user->id);
        }

        return $query->get(['id', 'tenant_id', 'name', 'code', 'pm_id']);
    }

    /**
     * The people who may be named inspector or defect assignee in one of $projects: its manager or an active participant.
     *
     * @param iterable<Project> $projects
     * @return \Illuminate\Database\Eloquent\Collection<int, User>
     */
    private function peopleOf(iterable $projects): \Illuminate\Database\Eloquent\Collection
    {
        $ids = collect();
        foreach ($projects as $project) {
            $ids->push($project->getAttribute('pm_id'));
            $ids = $ids->merge(DB::table('project_user_roles')->where('project_id', (string) $project->getKey())->whereNull('deleted_at')->pluck('user_id'));
        }
        $tenantIds = collect($projects)->map(static fn (Project $project): string => (string) $project->getAttribute('tenant_id'))->unique()->all();

        return User::query()
            ->whereIn('id', $ids->filter()->map(static fn ($id): string => (string) $id)->unique()->values()->all())
            ->whereIn('tenant_id', $tenantIds)
            ->orderBy('name')
            ->get(['id', 'tenant_id', 'name']);
    }

    public function store(Request $request, ApiInspectionController $apiController): RedirectResponse
    {
        $validated = $request->validate([
            'qc_plan_id' => ['required', 'string'],
            'title' => ['required', 'string', 'max:255'],
            'description' => ['nullable', 'string'],
            'inspection_date' => ['required', 'date'],
            'inspector_id' => ['required', 'string'],
        ]);

        $validated = array_filter($validated, static fn ($value) => $value !== null && $value !== '');

        try {
            $response = $apiController->store($this->buildApiRequest($request, $validated));
        } catch (AuthorizationException) {
            return back()->withInput()->with('error', 'Bạn không có quyền thực hiện thao tác này.');
        } catch (Throwable) {
            return back()->withInput()->with('error', 'Không thể xử lý yêu cầu.');
        }

        $payload = $response->getData(true);

        if ($response->getStatusCode() >= 200 && $response->getStatusCode() < 300) {
            $inspectionId = (string) data_get($payload, 'data.id');

            return redirect()
                ->route('operator.inspections.show', $inspectionId)
                ->with('success', 'Tạo phiên kiểm định thành công');
        }

        return $this->handleErrorResponse($response);
    }

    public function show(string $id): View
    {
        $tenantId = (string) Auth::user()?->tenant_id;

        $inspection = $this->visibleInspection($id);
        $user = Auth::user();

        $ncrs = Ncr::query()
            ->where('tenant_id', $tenantId)
            ->where('inspection_id', (string) $inspection->id)
            ->tap(static fn ($query) => InspectionAuthority::listDefects($query, $user, $inspection))
            ->with('assignee:id,name')
            ->orderByDesc('created_at')
            ->get();
        $project = InspectionAuthority::project($inspection);
        $mayCarryOut = $user instanceof User && $user->hasPermission('inspection.conduct') && InspectionAuthority::carriesOut($user, $inspection);

        return view('inspections.show', [
            'inspection' => $inspection,
            'ncrs' => $ncrs,
            'mayCarryOut' => $mayCarryOut,
            'photoCard' => $user instanceof User ? app(SitePhotoService::class)->card($user, $inspection) : null,
            'assignees' => $mayCarryOut && $project instanceof Project ? $this->peopleOf([$project]) : collect(),
        ]);
    }

    public function storeNcr(Request $request, string $inspection, ApiInspectionController $apiController, SitePhotoService $photos): RedirectResponse
    {
        $validated = $request->validate([
            'title' => ['required', 'string', 'max:255'],
            'description' => ['required', 'string'],
            'severity' => ['nullable', 'in:low,medium,high,critical'],
            'assigned_to' => ['nullable', 'string'],
        ]);
        $request->validate(...SitePhotoService::rules(false)); // before anything is stored

        $validated = array_filter($validated, static fn ($value) => $value !== null && $value !== '');

        try {
            $response = $apiController->storeNcr($this->buildApiRequest($request, $validated), $inspection);
        } catch (AuthorizationException) {
            return back()->withInput()->with('error', 'Bạn không có quyền thực hiện thao tác này.');
        } catch (Throwable) {
            return back()->withInput()->with('error', 'Không thể tạo NCR.');
        }

        return $this->withPhotos(
            $request,
            $response,
            fn (User $user, string $id): Ncr => $photos->defect($user, $inspection, $id),
            static fn (string $id): string => route('operator.inspections.ncrs.show', ['inspection' => $inspection, 'ncr' => $id]),
        ) ?? $this->stepResponse($response, route('operator.inspections.show', $inspection), 'Đã tạo NCR');
    }

    public function showNcr(string $inspection, string $ncr): View
    {
        $tenantId = (string) Auth::user()?->tenant_id;

        $inspectionModel = $this->visibleInspection($inspection);
        $user = Auth::user();

        $ncrModel = Ncr::query()
            ->where('tenant_id', $tenantId)
            ->where('inspection_id', (string) $inspectionModel->getKey())
            ->tap(static fn ($query) => InspectionAuthority::listDefects($query, $user, $inspectionModel))
            ->with(['creator:id,name', 'assignee:id,name', 'inspection:id,title', 'capaTasks:id,ncr_id,name,title,status,end_date'])
            ->findOrFail($ncr);
        $manages = $user instanceof User && InspectionAuthority::manages($user, $inspectionModel);
        $project = InspectionAuthority::project($inspectionModel);

        return view('inspections.ncr-show', [
            'ncr' => $ncrModel,
            'inspectionId' => $inspection,
            // The visible inspection, with its project: the photo rule reads both.
            'photoCard' => $user instanceof User ? app(SitePhotoService::class)->card($user, (clone $ncrModel)->setRelation('inspection', $inspectionModel)) : null,
            'mayUpdate' => $user instanceof User && $user->hasPermission('inspection.conduct') && InspectionAuthority::updatesDefect($user, $ncrModel, $inspectionModel),
            'mayClose' => $manages && $user->hasPermission('inspection.conduct'),
            'mayAssign' => $manages && $user->hasPermission('inspection.edit'),
            'mayOpenTask' => $manages && $user->hasPermission('inspection.edit') && $user->hasPermission('task.create'),
            'assignees' => $manages && $project instanceof Project ? $this->peopleOf([$project]) : collect(),
        ]);
    }

    public function storeNcrCapaTask(Request $request, string $inspection, string $ncr, ApiInspectionController $apiController, ApiTaskController $taskController): RedirectResponse
    {
        try {
            $response = $apiController->storeNcrCapaTask($this->buildApiRequest($request), $inspection, $ncr, $taskController);
        } catch (AuthorizationException) {
            return back()->with('error', 'Bạn không có quyền thực hiện thao tác này.');
        } catch (Throwable) {
            return back()->with('error', 'Không thể tạo task CAPA.');
        }

        return $this->stepResponse(
            $response,
            route('operator.inspections.ncrs.show', ['inspection' => $inspection, 'ncr' => $ncr]),
            'Đã tạo task CAPA'
        );
    }

    public function updateNcrStatus(Request $request, string $inspection, string $ncr, ApiInspectionController $apiController): RedirectResponse
    {
        $validated = $request->validate([
            'status' => ['required', 'in:open,in_progress,resolved,closed'],
            'root_cause' => ['nullable', 'string'],
            'corrective_action' => ['nullable', 'string'],
            'preventive_action' => ['nullable', 'string'],
            'resolution' => ['nullable', 'string'],
        ]);

        $validated = array_filter($validated, static fn ($value) => $value !== null && $value !== '');

        try {
            $response = $apiController->updateNcrStatus($this->buildApiRequest($request, $validated), $inspection, $ncr);
        } catch (AuthorizationException) {
            return back()->withInput()->with('error', 'Bạn không có quyền thực hiện thao tác này.');
        } catch (Throwable) {
            return back()->withInput()->with('error', 'Không thể cập nhật NCR.');
        }

        return $this->stepResponse(
            $response,
            route('operator.inspections.ncrs.show', ['inspection' => $inspection, 'ncr' => $ncr]),
            'Đã cập nhật trạng thái NCR'
        );
    }

    public function updateNcrAssignee(Request $request, string $inspection, string $ncr, ApiInspectionController $apiController): RedirectResponse
    {
        $validated = $request->validate(['assigned_to' => ['required', 'string']], ApiInspectionController::MESSAGES, ApiInspectionController::ATTRIBUTES);

        try {
            $response = $apiController->updateNcrAssignee($this->buildApiRequest($request, $validated), $inspection, $ncr);
        } catch (Throwable) {
            return back()->withInput()->with('error', 'Không thể đổi người xử lý.');
        }

        return $this->stepResponse(
            $response,
            route('operator.inspections.ncrs.show', ['inspection' => $inspection, 'ncr' => $ncr]),
            'Đã đổi người xử lý NCR'
        );
    }

    /**
     * As handleMutationResponse, except that a refusal because of the record's current status (review F4) shows the API's
     * Vietnamese message instead of turning the status into a form field error.
     */
    private function stepResponse(\Illuminate\Http\JsonResponse $response, string $successUrl, string $successMessage): RedirectResponse
    {
        $payload = $response->getData(true);
        if ($response->getStatusCode() === 422 && is_array($payload['data'] ?? null) && array_key_exists('current_status', $payload['data'])) {
            return back()->withInput()->with('error', (string) ($payload['message'] ?? 'Không thể xử lý yêu cầu.'));
        }

        return $this->handleMutationResponse($response, $successUrl, $successMessage);
    }

    /** S0.19: an inspection the user may not see is answered like a missing one. */
    private function visibleInspection(string $id): QcInspection
    {
        $query = QcInspection::query()
            ->where('tenant_id', (string) Auth::user()?->tenant_id)
            ->with(['qcPlan:id,title,project_id', 'qcPlan.project:id,tenant_id,name,pm_id', 'inspector:id,name']);
        InspectionAuthority::listInspections($query, Auth::user());

        return $query->findOrFail($id);
    }

    public function conduct(Request $request, string $id, ApiInspectionController $apiController): RedirectResponse
    {
        $validated = $request->validate([
            'findings' => ['nullable', 'string'],
            'recommendations' => ['nullable', 'string'],
        ]);

        $validated = array_filter($validated, static fn ($value) => $value !== null && $value !== '');

        try {
            $response = $apiController->conduct($this->buildApiRequest($request, $validated), $id);
        } catch (AuthorizationException) {
            return back()->withInput()->with('error', 'Bạn không có quyền thực hiện thao tác này.');
        } catch (Throwable) {
            return back()->withInput()->with('error', 'Không thể xử lý yêu cầu.');
        }

        return $this->stepResponse($response, route('operator.inspections.show', $id), 'Đã ghi nhận kiểm định');
    }

    public function complete(Request $request, string $id, ApiInspectionController $apiController): RedirectResponse
    {
        $validated = $request->validate([
            'findings' => ['nullable', 'string'],
            'recommendations' => ['nullable', 'string'],
        ]);

        $validated = array_filter($validated, static fn ($value) => $value !== null && $value !== '');

        try {
            $response = $apiController->complete($this->buildApiRequest($request, $validated), $id);
        } catch (AuthorizationException) {
            return back()->withInput()->with('error', 'Bạn không có quyền thực hiện thao tác này.');
        } catch (Throwable) {
            return back()->withInput()->with('error', 'Không thể xử lý yêu cầu.');
        }

        return $this->stepResponse($response, route('operator.inspections.show', $id), 'Đã hoàn tất kiểm định');
    }
}
