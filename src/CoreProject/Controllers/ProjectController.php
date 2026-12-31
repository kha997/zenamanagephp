<?php declare(strict_types=1);

namespace Src\CoreProject\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use App\Http\Controllers\Controller; // Thêm import này
use App\Services\ProjectService;
use App\Support\ComponentTenantBoundary;
use App\Support\DashboardProjectScope;
use App\Support\VisibleTaskScope;
use Src\CoreProject\Models\Project;
use Src\CoreProject\Resources\ProjectResource;
use Src\CoreProject\Requests\StoreProjectRequest;
use Src\CoreProject\Requests\UpdateProjectRequest;
use Src\CoreProject\Requests\IndexProjectRequest;
use Src\RBAC\Middleware\RBACMiddleware;
use Src\Foundation\Utils\JSendResponse;

/**
 * Controller xử lý các hoạt động CRUD cho Project
 *
 * OWN-2026-024 PRJ-1: list, read, update and delete are bounded by the authenticated actor's own tenant (never a header or
 * another client-supplied value); a foreign id is a 404 like a missing one. Components are embedded only for component.read
 * holders and only inside the component tenant boundary.
 * OWN-2026-024 S0.27/S0.29: the list, one project and its changes hold only projects the actor may see (DashboardProjectScope); answers embed only
 * the tasks the actor may see (VisibleTaskScope).
 * 
 * @package Src\CoreProject\Controllers
 */
class ProjectController extends Controller // Thêm extends Controller
{
    // Xóa constructor middleware
    // public function __construct()
    // {
    //     $this->middleware(RBACMiddleware::class);
    // }

    // Thay vào đó, áp dụng middleware trong routes
    /**
     * Lấy danh sách projects
     *
     * @param Request $request
     * @return JsonResponse
     */
    /**
     * Lấy danh sách projects với proper validation
     *
     * @param IndexProjectRequest $request
     * @return JsonResponse
     */
    public function index(IndexProjectRequest $request): JsonResponse
    {
        try {
            // Sử dụng validated data thay vì raw request
            $validated = $request->validated();
            
            $tenantId = $this->actorTenantId($request->user());
            $query = Project::query()
                ->where('tenant_id', $tenantId)
                ->whereIn('id', DashboardProjectScope::idsFor($request->user()))
                ->with($this->componentLoads($request->user(), $tenantId) + $this->visibleTasks($request->user()));
    
            // Filter theo status với validated data
            if (!empty($validated['status'])) {
                $query->where('status', $validated['status']);
            }
    
            // Filter theo visibility với validated data
            if (!empty($validated['visibility'])) {
                $query->where('visibility', $validated['visibility']);
            }
    
            // Filter theo date range với validated data
            if (!empty($validated['start_date_from'])) {
                $query->where('start_date', '>=', $validated['start_date_from']);
            }
            if (!empty($validated['start_date_to'])) {
                $query->where('start_date', '<=', $validated['start_date_to']);
            }
    
            // Filter theo progress range với validated data
            if (isset($validated['progress_min'])) {
                $query->where('progress', '>=', $validated['progress_min']);
            }
            if (isset($validated['progress_max'])) {
                $query->where('progress', '<=', $validated['progress_max']);
            }
    
            // Search với validated và sanitized data
            if (!empty($validated['search'])) {
                $search = $validated['search'];
                $query->where(function ($q) use ($search) {
                    $q->where('name', 'LIKE', "%{$search}%")
                      ->orWhere('description', 'LIKE', "%{$search}%");
                });
            }
    
            // Sorting với validated data
            $sortBy = $validated['sort_by'] ?? 'created_at';
            $sortDirection = $validated['sort_direction'] ?? 'desc';
            $query->orderBy($sortBy, $sortDirection);
    
            $projects = $query->paginate(
                $validated['per_page'] ?? 15
            );
    
            return JSendResponse::success([
                'projects' => ProjectResource::collection($projects->items()),
                'pagination' => [
                    'current_page' => $projects->currentPage(),
                    'last_page' => $projects->lastPage(),
                    'per_page' => $projects->perPage(),
                    'total' => $projects->total()
                ]
            ]);
        } catch (\Exception $e) {
            return JSendResponse::error('Không thể lấy danh sách dự án: ' . $e->getMessage(), 500);
        }
    }

    /**
     * Tạo project mới
     *
     * @param StoreProjectRequest $request
     * @return JsonResponse
     */
    public function store(StoreProjectRequest $request): JsonResponse
    {
        try {
            $projectData = $request->validated();
            $projectData['tenant_id'] = $request->user('api')->tenant_id ?? 1; // Thêm 'api' guard
            
            // OWN-2026-024 S0.56: the project and the row saying who created it are stored together.
            $project = \Illuminate\Support\Facades\DB::transaction(static function () use ($request, $projectData): Project {
                // Tạo project từ template nếu có
                if (isset($projectData['work_template_id'])) {
                    $templateId = $projectData['work_template_id'];
                    unset($projectData['work_template_id']);

                    $project = Project::createFromTemplate($templateId, $projectData);
                } else {
                    $project = Project::create($projectData);
                }
                \App\Support\ProjectAudit::created((string) $request->user()?->getAuthIdentifier(), $project, 'v1.project.create');

                return $project;
            });
            
            $project->load(['rootComponents', 'tasks']);

            // Dispatch event
            event(new \Src\CoreProject\Events\ProjectCreated($project));

            return JSendResponse::success([
                'project' => new ProjectResource($project),
                'message' => 'Dự án đã được tạo thành công.'
            ], 201);
        } catch (\Exception $e) {
            return JSendResponse::error('Không thể tạo dự án: ' . $e->getMessage(), 500);
        }
    }

    /**
     * Lấy thông tin chi tiết một project
     *
     * @param int $projectId
     * @return JsonResponse
     */
    public function show(Request $request, string $projectId): JsonResponse // Đổi từ int thành string
    {
        try {
            $tenantId = (string) ($request->user()?->tenant_id ?? '');

            if ($tenantId === '') {
                return JSendResponse::error('Dự án không tồn tại.', 404);
            }

            $relations = $this->visibleTasks($request->user()) + ['tasks.assignments.user'] + $this->componentLoads($request->user(), $tenantId, true);
            if ($request->user()?->hasPermission('component.read')) {
                $relations['tasks.component'] = static function ($query) use ($tenantId, $projectId): void {
                    ComponentTenantBoundary::scope($query, $tenantId)->where('components.project_id', $projectId);
                };
            }

            $project = Project::with($relations)
                ->where('id', $projectId)
                ->where('tenant_id', $tenantId)
                ->whereIn('id', DashboardProjectScope::idsFor($request->user()))
                ->first();

            if ($project === null) {
                return JSendResponse::error('Dự án không tồn tại.', 404);
            }

            return JSendResponse::success([
                'project' => new ProjectResource($project)
            ]);
        } catch (\Exception $e) {
            return JSendResponse::error('Không thể lấy thông tin dự án: ' . $e->getMessage(), 500);
        }
    }

    /**
     * Cập nhật thông tin project
     *
     * @param UpdateProjectRequest $request
     * @param int $projectId
     * @return JsonResponse
     */
    public function update(UpdateProjectRequest $request, string $projectId): JsonResponse // Đổi từ int thành string
    {
        $tenantId = $this->actorTenantId($request->user());

        try {
            $project = Project::query()->where('tenant_id', $tenantId)->where(static fn ($query) => $query->whereIn('id', DashboardProjectScope::idsFor($request->user())))->findOrFail($projectId);
            $oldData = $project->toArray();
            
            // OWN-2026-024 S0.56: the change and the row saying who made it are stored together.
            \Illuminate\Support\Facades\DB::transaction(function () use ($project, $request): void {
                $before = $project->getAttributes();
                $project->update($request->validated());
                \App\Support\ProjectAudit::updated((string) $request->user()?->getAuthIdentifier(), $project, $before, 'v1.project.update');
            });
            $project->load($this->componentLoads($request->user(), $tenantId) + $this->visibleTasks($request->user()));

            // Dispatch event nếu có thay đổi về progress hoặc cost
            $changedFields = array_keys($request->validated());
            if (array_intersect($changedFields, ['progress', 'actual_cost', 'status'])) {
                // GAP-099: the event takes the App model; build it from the same row.
                event(new \Src\CoreProject\Events\ProjectUpdated(
                    (new \App\Models\Project())->newFromBuilder($project->getAttributes()),
                    $oldData
                ));
            }

            return JSendResponse::success([
                'project' => new ProjectResource($project),
                'message' => 'Dự án đã được cập nhật thành công.'
            ]);
        } catch (\Illuminate\Database\Eloquent\ModelNotFoundException $e) {
            return JSendResponse::error('Dự án không tồn tại.', 404);
        } catch (\Exception $e) {
            return JSendResponse::error('Không thể cập nhật dự án: ' . $e->getMessage(), 500);
        }
    }

    /**
     * Xóa project
     *
     * @param int $projectId
     * @return JsonResponse
     */
    public function destroy(string $projectId): JsonResponse // Đổi từ int thành string
    {
        $tenantId = $this->actorTenantId(request()->user());

        try {
            $project = Project::query()->where('tenant_id', $tenantId)->where(static fn ($query) => $query->whereIn('id', DashboardProjectScope::idsFor(request()->user())))->findOrFail($projectId);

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

            $oldData = $project->toArray();
            // OWN-2026-024 S0.52 (Owner decision): the project is only hidden, as at /api/zena. This model has no soft deletes: its
            // delete() removes the row, and with it the bills of quantities and the lines of approved certificates.
            $hidden = \App\Models\Project::query()->findOrFail($project->getKey());
            app(ProjectService::class)->deleteProject($hidden, (string) request()->user()?->getAuthIdentifier());

            // Dispatch event (GAP-099: App model built from the same row)
            event(new \Src\CoreProject\Events\ProjectUpdated(
                (new \App\Models\Project())->newFromBuilder($project->getAttributes()),
                $oldData
            ));

            return JSendResponse::success([
                'message' => 'Dự án đã được xóa thành công.'
            ]);
        } catch (\Illuminate\Database\Eloquent\ModelNotFoundException $e) {
            return JSendResponse::error('Dự án không tồn tại.', 404);
        } catch (\Exception $e) {
            return JSendResponse::error('Không thể xóa dự án: ' . $e->getMessage(), 500);
        }
    }

    /**
     * Tính toán lại progress của project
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
                'message' => 'Tiến độ dự án đã được tính toán lại.'
            ]);
        } catch (\Illuminate\Database\Eloquent\ModelNotFoundException $e) {
            return JSendResponse::error('Dự án không tồn tại.', 404);
        } catch (\Exception $e) {
            return JSendResponse::error('Không thể tính toán lại tiến độ: ' . $e->getMessage(), 500);
        }
    }

    /**
     * Tính toán lại chi phí thực tế của project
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
                'message' => 'Chi phí thực tế đã được tính toán lại.'
            ]);
        } catch (\Illuminate\Database\Eloquent\ModelNotFoundException $e) {
            return JSendResponse::error('Dự án không tồn tại.', 404);
        } catch (\Exception $e) {
            return JSendResponse::error('Không thể tính toán lại chi phí: ' . $e->getMessage(), 500);
        }
    }

    /** The authenticated actor's own tenant; never taken from a header, session or request input. */
    private function actorTenantId(?object $actor): string
    {
        $tenantId = (string) ($actor->tenant_id ?? '');
        abort_if($tenantId === '', 403);

        return $tenantId;
    }

    /** @return array<string, \Closure> the project's tasks, only those $actor may see */
    private function visibleTasks(?object $actor): array
    {
        return ['tasks' => static function ($tasks) use ($actor): void {
            VisibleTaskScope::constrain($tasks->getQuery(), 'tasks.id', $actor);
        }];
    }

    /**
     * Component relations to embed: none without component.read; otherwise only rows inside the component tenant boundary,
     * and children only when they belong to their parent's project.
     *
     * @return array<string, \Closure>
     */
    private function componentLoads(?object $actor, string $tenantId, bool $withChildren = false): array
    {
        if ($actor === null || !$actor->hasPermission('component.read')) {
            return [];
        }

        $loads = ['rootComponents' => static function ($query) use ($tenantId): void {
            ComponentTenantBoundary::scope($query, $tenantId);
        }];
        if ($withChildren) {
            $loads['rootComponents.childComponents'] = static function ($query) use ($tenantId): void {
                ComponentTenantBoundary::scope($query, $tenantId)->whereExists(static function ($parent): void {
                    $parent->selectRaw('1')->from('components as parent_component')
                        ->whereColumn('parent_component.id', 'components.parent_component_id')
                        ->whereColumn('parent_component.project_id', 'components.project_id');
                });
            };
        }

        return $loads;
    }
}
