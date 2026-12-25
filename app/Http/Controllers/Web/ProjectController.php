<?php

declare(strict_types=1);

namespace App\Http\Controllers\Web;

use App\Http\Controllers\Controller;
use App\Models\DeliverableTemplate;
use App\Models\Project as AppProject;
use App\Models\User; // Thêm import này
use App\Services\DeliverablePdfExportService;
use App\Services\DeliverableTemplateVersionService;
use App\Services\DocumentChecklistService;
use App\Services\DocumentContext\DocumentContextRegistry;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\View\View;
use Src\CoreProject\Models\Project;
use Src\RBAC\Middleware\RBACMiddleware;
use Symfony\Component\HttpFoundation\Response as SymfonyResponse;

/**
 * Controller xử lý các hoạt động CRUD cho Project.
 *
 * OWN-2026-024 S0.29 (Owner "Chọn Giới hạn"): the page, its edit page and its documents open only for the Owner, the PM and
 * the participants (DashboardProjectScope); anyone else gets the same 404 as for a missing project.
 */
class ProjectController extends Controller // Thêm extends Controller
{
    use \App\Http\Controllers\Web\Concerns\DelegatesToApiControllers;

    // Xóa constructor middleware
    // public function __construct()
    // {
    //     $this->middleware(RBACMiddleware::class);
    // }

    // Thay vào đó, áp dụng middleware trong routes
    /**
     * Lấy danh sách projects.
     *
     * @param Request $request
     * @return JsonResponse
     */
    /**
     * Lấy danh sách projects với proper validation.
     *
     * @param Request $request
     * @return JsonResponse
     */
    public function index()
    {
        $projects = Project::with(['tenant', 'users', 'tasks.assignee'])
            ->whereTenantId(Auth::user()->tenant_id)
            ->paginate(15);

        return view('projects.index', compact('projects'));
    }

    public function create(): View
    {
        $user = Auth::user();

        return view('projects.create', [
            'currentRoute' => 'projects',
            'user' => $user,
            'tenant' => $user?->tenant,
            'users' => User::query()
                ->where('tenant_id', $user?->tenant_id)
                ->orderBy('name')
                ->get(['id', 'name']),
        ]);
    }

    public function edit(string $projectId): View
    {
        $user = Auth::user();

        $managerOnly = $this->managerOnlyProject($projectId);
        $projectData = $managerOnly ?? Project::query()
            ->whereTenantId($user?->tenant_id)
            ->where(static fn ($query) => $query->whereIn('id', \App\Support\DashboardProjectScope::idsFor($user)))
            ->findOrFail($projectId);

        $users = User::query()
            ->where('tenant_id', $user?->tenant_id)
            ->select(['id', 'name'])
            ->get();

        return view('projects.edit', [
            'currentRoute' => 'projects',
            'user' => $user,
            'tenant' => $user?->tenant,
            'projectData' => $projectData,
            'managerOnly' => $managerOnly !== null,
            'users' => $users,
            // UAT-RECOVERY-04d (O-15): only an actor who may change the PM sees the PM selector.
            'canAssignManager' => \App\Support\ProjectPmAssignment::canChange($user, $projectData),
        ]);
    }

    /** S0.29: the project, when the user is outside it and may change only its manager (O-16); otherwise null. */
    private function managerOnlyProject(string $projectId): ?Project
    {
        $user = Auth::user();
        $project = $user instanceof User ? Project::query()->where('tenant_id', (string) $user->tenant_id)->whereKey($projectId)->first() : null;

        return $project instanceof Project && \App\Support\ProjectPmAssignment::appointsFromOutside($user, $project) ? $project : null;
    }

    public function store(
        Request $request,
        \App\Http\Controllers\Api\ProjectController $apiController
    ): \Illuminate\Http\RedirectResponse {
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'description' => ['nullable', 'string', 'max:2000'],
            'start_date' => ['required', 'date'],
            'end_date' => ['required', 'date', 'after:start_date'],
            'status' => ['nullable', 'string'],
            'priority' => ['nullable', 'string'],
            'budget_planned' => ['nullable', 'numeric', 'min:0'],
            'pm_id' => ['nullable', 'string'],
            'client_id' => ['nullable', 'string'],
        ]);

        try {
            $apiRequest = \App\Http\Requests\ProjectFormRequest::createFrom(
                $this->buildApiRequest($request, array_filter($validated, fn ($value) => $value !== null))
            );
            $apiRequest->setContainer(app())->setRedirector(app('redirect'));
            $apiRequest->validateResolved();

            $response = $apiController->store($apiRequest);
        } catch (\Illuminate\Auth\Access\AuthorizationException) {
            return back()->withInput()->with('error', 'Bạn không có quyền thực hiện thao tác này.');
        } catch (\Illuminate\Validation\ValidationException $exception) {
            return back()->withErrors($exception->errors())->withInput();
        } catch (\Throwable) {
            return back()->withInput()->with('error', 'Không thể xử lý yêu cầu.');
        }

        return $this->handleMutationResponse($response, route('app.projects'), 'Đã tạo dự án');
    }

    /**
     * Lấy thông tin chi tiết một project.
     *
     * @param int $projectId
     * @return JsonResponse
     */
    public function show(string $projectId): View
    {
        try {
            $user = Auth::user();

            $project = AppProject::query()
                ->with([
                    'manager',
                    'client',
                    'tasks',
                ])
                ->where('tenant_id', $user?->tenant_id)
                ->where(static fn ($query) => $query->whereIn('id', \App\Support\DashboardProjectScope::idsFor($user)))
                ->findOrFail($projectId);

            $documentChecklist = $user?->hasPermission('work.view')
                ? (new DocumentChecklistService())->buildReport($project)
                : null;

            $designItems = \App\Models\DesignItem::query()
                ->where('project_id', (string) $project->id)
                ->with('assignee:id,name')
                ->orderBy('created_at')
                ->get();

            // Load tasks qua model canonical App\Models\Task — relation
            // $project->tasks() trỏ về Src\CoreProject\Models\Task (legacy,
            // không có relation assignee) nên không dùng cho khối này.
            $sectionTasks = \App\Models\Task::query()
                ->where('tenant_id', (string) $user?->tenant_id)
                ->where('project_id', (string) $project->id)
                ->with('assignee:id,name')
                ->orderBy('created_at')
                ->get();

            $blockedItems = collect()
                ->concat($designItems->whereNotNull('blocked_at')->map(fn ($i) => [
                    'type' => 'Hạng mục thiết kế',
                    'name' => $i->name,
                    'note' => $i->blocker_note,
                    'blocked_at' => $i->blocked_at,
                ]))
                ->concat($sectionTasks->whereNotNull('blocked_at')->map(fn ($t) => [
                    'type' => 'Công việc',
                    'name' => $t->title ?? $t->name,
                    'note' => $t->blocker_note,
                    'blocked_at' => $t->blocked_at,
                ]))
                ->sortByDesc('blocked_at')
                ->values();

            $contracts = \App\Models\Contract::query()
                ->where('project_id', (string) $project->id)
                ->withSum(['payments as paid_total' => fn ($q) => $q->where('status', \App\Models\ContractPayment::STATUS_PAID)], 'amount')
                ->withSum('expenses as expense_total', 'amount')
                ->orderBy('created_at')
                ->get();

            $projectTemplates = \App\Models\DeliverableTemplate::query()
                ->where('tenant_id', $user?->tenant_id)
                ->where('context', 'project')
                ->with('latestPublishedVersion')
                ->get()
                ->filter(fn ($t) => $t->latestPublishedVersion !== null)
                ->values();

            $latestBaseline = \App\Models\Baseline::query()
                ->where('project_id', (string) $project->id)
                ->orderByDesc('created_at')
                ->first();
            $delay = \App\Services\ProjectDelayStatus::evaluate($project, $latestBaseline);
            // GAP-103 (C-1): the "Tiến độ" field reads the shared project health model.
            $health = ['progress' => app(\App\Services\ProjectHealth\ProjectHealthReadService::class)->progress($project)];

            // OWN-2026-024 Design Pilot v0.1 (UAT step 3): active project members (O-17 participants), and — for holders of
            // the existing role.assign code — the same-tenant staff and the tenant's project roles to add them with.
            $members = \Illuminate\Support\Facades\DB::table('project_user_roles')
                ->join('users', 'users.id', '=', 'project_user_roles.user_id')
                ->join('roles', 'roles.id', '=', 'project_user_roles.role_id')
                ->where('project_user_roles.project_id', (string) $project->id)
                ->whereNull('project_user_roles.deleted_at')
                ->where('users.tenant_id', (string) $project->tenant_id)
                ->whereNull('users.deleted_at')
                ->orderBy('users.name')
                ->get(['users.id as user_id', 'users.name', 'users.email', 'roles.name as role_name', 'roles.description as role_description'])
                ->groupBy('user_id')
                ->map(fn ($rows) => (object) ['user_id' => $rows->first()->user_id, 'name' => $rows->first()->name, 'email' => $rows->first()->email, 'roles' => $rows->map(fn ($r) => $r->role_description === 'pilot-default-project-member' ? \App\Http\Controllers\Web\ProjectMemberController::DEFAULT_ROLE_LABEL : $r->role_name)->unique()->implode(', ')])
                ->values();
            $canManageMembers = $user instanceof \App\Models\User && $user->hasPermission('role.assign');
            $memberCandidates = $canManageMembers
                ? \App\Models\User::query()->where('tenant_id', (string) $project->tenant_id)->where('is_active', true)
                    ->whereNotIn('id', $members->pluck('user_id')->all())->orderBy('name')->get(['id', 'name', 'email'])
                : collect();
            $projectRoles = $canManageMembers
                ? \Src\RBAC\Models\Role::query()->where('tenant_id', (string) $project->tenant_id)->where('scope', \Src\RBAC\Models\Role::SCOPE_PROJECT)
                    ->where('is_active', true)->orderBy('name')->get(['id', 'name', 'description'])
                    ->map(function ($role) {
                        // The tenant's default project role is shown by its label, without the tenant suffix its unique name needs.
                        if ($role->description === 'pilot-default-project-member') {
                            $role->name = \App\Http\Controllers\Web\ProjectMemberController::DEFAULT_ROLE_LABEL;
                        }

                        return $role;
                    })
                : collect();

            return view('projects.show', [
                'members' => $members,
                'canManageMembers' => $canManageMembers,
                'canCreateDefaultRole' => $user instanceof \App\Models\User && $user->hasPermission('role.create'),
                'memberCandidates' => $memberCandidates,
                'projectRoles' => $projectRoles,
                'project' => $project,
                'documentChecklist' => $documentChecklist,
                'designItems' => $designItems,
                'blockedItems' => $blockedItems,
                'sectionTasks' => $sectionTasks,
                'contracts' => $contracts,
                'projectTemplates' => $projectTemplates,
                'delay' => $delay,
                'health' => $health,
            ]);
        } catch (\Throwable $e) {
            abort(404, 'Dự án không tồn tại.');
        }
    }

    public function storeBaseline(Request $request, string $projectId): \Illuminate\Http\RedirectResponse
    {
        $validated = $request->validate([
            'type' => ['required', 'in:contract,execution'],
            'note' => ['nullable', 'string', 'max:1000'],
        ]);

        // Tenant gate TRƯỚC khi gọi service (service cũng tự kiểm project thuộc tenant: bảng baselines không có tenant_id).
        $tenantId = (string) Auth::user()?->tenant_id;
        $project = AppProject::query()
            ->where('tenant_id', $tenantId)
            ->where(static fn ($query) => $query->whereIn('id', \App\Support\DashboardProjectScope::idsFor(Auth::user())))
            ->findOrFail($projectId);

        app(\Src\CoreProject\Services\BaselineService::class)->createBaselineFromProject(
            (string) $project->id,
            $tenantId,
            $validated['type'],
            (string) Auth::id(),
            $validated['note'] ?? null
        );

        return redirect()
            ->route('app.projects.show', $project->id)
            ->with('success', 'Đã chốt kế hoạch gốc (phiên bản mới).');
    }

    public function update(
        Request $request,
        string $projectId,
        \App\Http\Controllers\Api\ProjectController $apiController
    ): \Illuminate\Http\RedirectResponse {
        // S0.29: the manager-only form sends the manager alone. The rules also want a name and dates; for this user the project
        // endpoint keeps nothing but the manager (ProjectPmAssignment::editable), so these stand-ins are never stored.
        if (($managerOnly = $this->managerOnlyProject($projectId)) !== null) {
            $request->merge([
                'name' => (string) $managerOnly->getAttribute('name'),
                'start_date' => '2000-01-01',
                'end_date' => '2000-01-02',
            ]);
        }

        $validated = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'description' => ['nullable', 'string', 'max:2000'],
            'start_date' => ['required', 'date'],
            'end_date' => ['required', 'date', 'after:start_date'],
            'status' => ['nullable', 'string'],
            'priority' => ['nullable', 'string'],
            'budget_planned' => ['nullable', 'numeric', 'min:0'],
            'pm_id' => $managerOnly !== null ? ['required', 'string'] : ['nullable', 'string'],
            'client_id' => ['nullable', 'string'],
        ], ['pm_id.required' => 'Hãy chọn quản lý dự án.']);

        try {
            $apiRequest = \App\Http\Requests\ProjectFormRequest::createFrom(
                $this->buildApiRequest($request, array_filter($validated, fn ($value) => $value !== null))
            );
            $apiRequest->setContainer(app())->setRedirector(app('redirect'));
            $apiRequest->validateResolved();

            $response = $apiController->update($apiRequest, $projectId);
        } catch (\Illuminate\Auth\Access\AuthorizationException) {
            return back()->withInput()->with('error', 'Bạn không có quyền thực hiện thao tác này.');
        } catch (\Illuminate\Validation\ValidationException $exception) {
            return back()->withErrors($exception->errors())->withInput();
        } catch (\Throwable) {
            return back()->withInput()->with('error', 'Không thể xử lý yêu cầu.');
        }

        return $this->handleMutationResponse(
            $response,
            \App\Support\DashboardProjectScope::landingUrl(Auth::user(), $projectId),
            'Đã cập nhật dự án'
        );
    }

    /**
     * Xóa project.
     *
     * @param int $projectId
     * @return JsonResponse
     */
    public function destroy(string $projectId): JsonResponse // Đổi từ int thành string
    {
        try {
            $project = Project::findOrFail($projectId);

            // Kiểm tra xem project có components không
            if ($project->components()->exists()) {
                return JSendResponse::error(
                    'Không thể xóa dự án này vì nó có các component liên kết. Vui lòng xóa các component trước.',
                    400
                );
            }

            // Kiểm tra xem project có tasks không
            if ($project->tasks()->exists()) {
                return JSendResponse::error(
                    'Không thể xóa dự án này vì nó có các task liên kết. Vui lòng xóa các task trước.',
                    400
                );
            }

            $project->delete();

            // Dispatch event
            event(new \Src\CoreProject\Events\ProjectUpdated($project, $oldData, ['deleted']));

            return JSendResponse::success([
                'message' => 'Dự án đã được xóa thành công.',
            ]);
        } catch (\Illuminate\Database\Eloquent\ModelNotFoundException $e) {
            return JSendResponse::error('Dự án không tồn tại.', 404);
        } catch (\Exception $e) {
            return JSendResponse::error('Không thể xóa dự án: ' . $e->getMessage(), 500);
        }
    }

    /**
     * Tính toán lại progress của project.
     *
     * @param string $projectId
     * @return JsonResponse
     */
    public function recalculateProgress(string $projectId): JsonResponse // Đổi từ int thành string
    {
        try {
            $project = Project::findOrFail($projectId);
            $project->recalculateProgress();
            $project->load(['rootComponents', 'tasks']);

            return JSendResponse::success([
                'project' => new ProjectResource($project),
                'message' => 'Tiến độ dự án đã được tính toán lại.',
            ]);
        } catch (\Illuminate\Database\Eloquent\ModelNotFoundException $e) {
            return JSendResponse::error('Dự án không tồn tại.', 404);
        } catch (\Exception $e) {
            return JSendResponse::error('Không thể tính toán lại tiến độ: ' . $e->getMessage(), 500);
        }
    }

    /**
     * Tính toán lại chi phí thực tế của project.
     *
     * @param string $projectId
     * @return JsonResponse
     */
    public function recalculateActualCost(string $projectId): JsonResponse // Đổi từ int thành string
    {
        try {
            $project = Project::findOrFail($projectId);
            $project->recalculateActualCost();
            $project->load(['rootComponents', 'tasks']);

            return JSendResponse::success([
                'project' => new ProjectResource($project),
                'message' => 'Chi phí thực tế đã được tính toán lại.',
            ]);
        } catch (\Illuminate\Database\Eloquent\ModelNotFoundException $e) {
            return JSendResponse::error('Dự án không tồn tại.', 404);
        } catch (\Exception $e) {
            return JSendResponse::error('Không thể tính toán lại chi phí: ' . $e->getMessage(), 500);
        }
    }

    public function renderProjectDocument(string $projectId, string $template, DeliverableTemplateVersionService $versionService, DocumentContextRegistry $contextRegistry, DeliverablePdfExportService $pdfService): SymfonyResponse
    {
        $user = Auth::user();
        $project = AppProject::query()->where('tenant_id', $user?->tenant_id)->where(static fn ($query) => $query->whereIn('id', \App\Support\DashboardProjectScope::idsFor($user)))->findOrFail($projectId);

        $tpl = DeliverableTemplate::query()
            ->where('tenant_id', $user?->tenant_id)
            ->where('context', 'project')
            ->findOrFail($template);

        $version = $tpl->latestPublishedVersion()->first();
        if ($version === null) {
            abort(404);
        }

        $html = (string) Storage::disk('local')->get($version->storage_path);
        $context = $contextRegistry->get('project')->build($project);
        $rendered = $versionService->renderHtml($html, $context);

        try {
            $pdfBytes = $pdfService->render($rendered);
        } catch (\App\Exceptions\DeliverablePdfExportUnavailableException) {
            return back()->with('error', 'Không thể tạo PDF vào lúc này.');
        }

        return response($pdfBytes, 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'inline; filename="' . Str::slug($tpl->name) . '-' . ($project->code ?? 'du-an') . '.pdf"',
        ]);
    }
}
