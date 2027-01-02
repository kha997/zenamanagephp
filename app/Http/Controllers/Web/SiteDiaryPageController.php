<?php

declare(strict_types=1);

namespace App\Http\Controllers\Web;

use App\Http\Controllers\Api\SiteDiaryController as ApiSiteDiaryController;
use App\Http\Controllers\Controller;
use App\Http\Controllers\Web\Concerns\AddsSitePhotos;
use App\Http\Controllers\Web\Concerns\DelegatesToApiControllers;
use App\Models\Project;
use App\Models\SiteDiary;
use App\Models\User;
use App\Services\SitePhotoService;
use App\Support\SiteDiaryReviewers;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Throwable;

class SiteDiaryPageController extends Controller
{
    use AddsSitePhotos;
    use DelegatesToApiControllers;

    public function index(Request $request): View
    {
        $this->authorize('viewAny', SiteDiary::class);

        $tenantId = (string) Auth::user()?->tenant_id;

        // OWN-2026-024 S0.9: only diaries of projects the user leads or takes part in; the Owner sees all (DashboardProjectScope).
        $query = SiteDiary::query()
            ->forTenant($tenantId)
            ->whereIn('project_id', \App\Support\DashboardProjectScope::idsFor(Auth::user()))
            ->with('project:id,tenant_id,name,code,pm_id', 'creator:id,name');

        if ($request->filled('project_id')) {
            $query->where('project_id', (string) $request->query('project_id'));
        }

        if ($request->filled('status')) {
            $query->where('status', (string) $request->query('status'));
        }

        $siteDiaries = $query
            ->orderByDesc('diary_date')
            ->orderByDesc('created_at')
            ->get();

        $user = Auth::user();

        return view('site-diaries.index', [
            'siteDiaries' => $siteDiaries,
            // Asked once for the page, not once per diary. Every diary listed is in a project the user may see.
            'mayWrite' => $user instanceof User && $user->can('create', SiteDiary::class),
            'approvable' => $user instanceof User ? SiteDiaryReviewers::approvable($user, $siteDiaries) : [],
            'projects' => Project::query()
                ->where('tenant_id', $tenantId)
                ->whereIn('id', \App\Support\DashboardProjectScope::idsFor(Auth::user()))
                ->orderBy('name')
                ->get(['id', 'tenant_id', 'name', 'code']),
        ]);
    }

    public function create(): View
    {
        $this->authorize('create', SiteDiary::class);

        $tenantId = (string) Auth::user()?->tenant_id;

        // OWN-2026-024 S0.10: projects (and the autofill drawn from their last diary) only of projects the user leads or
        // takes part in; the Owner sees all.
        $autofillByProject = SiteDiary::query()
            ->forTenant($tenantId)
            ->whereIn('project_id', \App\Support\DashboardProjectScope::idsFor(Auth::user()))
            ->orderByDesc('diary_date')
            ->orderByDesc('created_at')
            ->get(['project_id', 'weather', 'temperature', 'manpower_count', 'equipment_used'])
            ->groupBy('project_id')
            ->map(fn ($diaries) => $diaries->first())
            ->mapWithKeys(fn (SiteDiary $diary, string $projectId) => [
                $projectId => [
                    'weather' => $diary->weather,
                    'temperature' => $diary->temperature,
                    'manpower_count' => $diary->manpower_count,
                    'equipment_used' => $diary->equipment_used,
                ],
            ])
            ->all();

        return view('site-diaries.create', [
            'projects' => Project::query()
                ->where('tenant_id', $tenantId)
                ->whereIn('id', \App\Support\DashboardProjectScope::idsFor(Auth::user()))
                ->orderBy('name')
                ->get(['id', 'tenant_id', 'name', 'code']),
            'autofillByProject' => $autofillByProject,
        ]);
    }

    public function show(string $id): View
    {
        $tenantId = (string) Auth::user()?->tenant_id;

        $siteDiary = SiteDiary::query()
            ->forTenant($tenantId)
            ->with('project:id,tenant_id,name,code,pm_id', 'creator:id,name', 'approver:id,name', 'returner:id,name')
            ->findOrFail($id);

        // OWN-2026-024 S0.13: a record the user may not open is answered exactly like a missing one, in HTML and JSON alike
        // (the same ModelNotFoundException findOrFail throws; VisibleRecordScope).
        if (!\App\Support\VisibleRecordScope::siteDiary(Auth::user(), $siteDiary)) {
            throw (new \Illuminate\Database\Eloquent\ModelNotFoundException())->setModel(SiteDiary::class, [$id]);
        }

        $this->authorize('view', $siteDiary);
        /** @var User $user */
        $user = Auth::user();

        return view('site-diaries.show', [
            'siteDiary' => $siteDiary,
            'photoCard' => app(SitePhotoService::class)->card($user, $siteDiary),
        ]);
    }

    public function store(Request $request, ApiSiteDiaryController $apiController, SitePhotoService $photos): RedirectResponse
    {
        $this->authorize('create', SiteDiary::class);

        $validated = $request->validate([
            'project_id' => ['required', 'string'],
            'diary_date' => ['required', 'date'],
            'weather' => ['nullable', 'string', 'max:100'],
            'temperature' => ['nullable', 'string', 'max:50'],
            'manpower_count' => ['nullable', 'integer', 'min:0'],
            'work_performed' => ['required', 'string'],
            'equipment_used' => ['nullable', 'string'],
            'materials_delivered' => ['nullable', 'string'],
            'safety_notes' => ['nullable', 'string'],
            'visitors' => ['nullable', 'string'],
            'delays_issues' => ['nullable', 'string'],
        ], ApiSiteDiaryController::MESSAGES, ApiSiteDiaryController::ATTRIBUTES);
        $request->validate(...SitePhotoService::rules(false)); // before anything is stored

        // OWN-2026-024 S0.10: only into a project the user may see.
        if (!\App\Support\DashboardProjectScope::allowsFor(Auth::user(), (string) $validated['project_id'])) {
            return back()->withInput()->with('error', 'Không tìm thấy dự án.');
        }

        try {
            $response = $apiController->store($this->buildApiRequest($request, $validated));
        } catch (AuthorizationException) {
            return back()->withInput()->with('error', 'Bạn không có quyền thực hiện thao tác này.');
        } catch (Throwable) {
            return back()->withInput()->with('error', 'Không thể xử lý yêu cầu.');
        }

        return $this->withPhotos(
            $request,
            $response,
            fn (User $user, string $id): SiteDiary => $photos->diary($user, $id),
            static fn (string $id): string => route('operator.site-diaries.show', $id),
        ) ?? $this->handleMutationResponse(
            $response,
            route('operator.site-diaries.index'),
            'Tạo nhật ký công trường thành công'
        );
    }

    /** OWN-2026-024 S0.18: correct a draft, also after it was returned. */
    public function edit(string $id): View|RedirectResponse
    {
        $user = Auth::user();
        $siteDiary = SiteDiary::query()
            ->where('tenant_id', $user instanceof User ? (string) $user->tenant_id : '')
            ->with('project:id,tenant_id,name,code')
            ->findOrFail($id);

        if (!\App\Support\VisibleRecordScope::siteDiary(Auth::user(), $siteDiary)) {
            throw (new \Illuminate\Database\Eloquent\ModelNotFoundException())->setModel(SiteDiary::class, [$id]);
        }

        $this->authorize('update', $siteDiary);

        if ((string) $siteDiary->getAttribute('status') !== SiteDiary::STATUS_DRAFT) {
            return redirect()->route('operator.site-diaries.show', $id)->with('error', 'Chỉ sửa được nhật ký đang là bản nháp.');
        }

        return view('site-diaries.edit', ['siteDiary' => $siteDiary]);
    }

    public function update(Request $request, string $id, ApiSiteDiaryController $apiController): RedirectResponse
    {
        $changes = $request->only([
            'weather', 'temperature', 'manpower_count', 'work_performed', 'equipment_used',
            'materials_delivered', 'safety_notes', 'visitors', 'delays_issues',
        ]);

        try {
            $response = $apiController->update($this->buildApiRequest($request, $changes), $id);
        } catch (AuthorizationException) {
            return back()->withInput()->with('error', 'Bạn không có quyền thực hiện thao tác này.');
        } catch (Throwable) {
            return back()->withInput()->with('error', 'Không thể xử lý yêu cầu.');
        }

        return $this->handleMutationResponse($response, route('operator.site-diaries.show', $id), 'Đã lưu nhật ký');
    }

    public function return(Request $request, string $id, ApiSiteDiaryController $apiController): RedirectResponse
    {
        try {
            $response = $apiController->return($this->buildApiRequest($request, ['reason' => $request->input('reason')]), $id);
        } catch (AuthorizationException) {
            return back()->with('error', 'Bạn không có quyền thực hiện thao tác này.');
        } catch (Throwable) {
            return back()->with('error', 'Không thể xử lý yêu cầu.');
        }

        return $this->handleMutationResponse($response, route('operator.site-diaries.index'), 'Đã trả lại nhật ký để sửa');
    }

    public function submit(Request $request, string $id, ApiSiteDiaryController $apiController): RedirectResponse
    {
        try {
            $response = $apiController->submit($this->buildApiRequest($request), $id);
        } catch (AuthorizationException) {
            return back()->with('error', 'Bạn không có quyền thực hiện thao tác này.');
        } catch (Throwable) {
            return back()->with('error', 'Không thể xử lý yêu cầu.');
        }

        return $this->handleMutationResponse($response, route('operator.site-diaries.index'), 'Đã gửi duyệt nhật ký');
    }

    public function approve(Request $request, string $id, ApiSiteDiaryController $apiController): RedirectResponse
    {
        try {
            $response = $apiController->approve($this->buildApiRequest($request), $id);
        } catch (AuthorizationException) {
            return back()->with('error', 'Bạn không có quyền thực hiện thao tác này.');
        } catch (Throwable) {
            return back()->with('error', 'Không thể xử lý yêu cầu.');
        }

        return $this->handleMutationResponse($response, route('operator.site-diaries.index'), 'Đã phê duyệt nhật ký');
    }
}
