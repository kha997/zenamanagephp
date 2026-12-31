<?php declare(strict_types=1);

namespace Src\CoreProject\Controllers;

use App\Support\ComponentTenantBoundary;
use App\Support\TaskCreationAuthority;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Src\CoreProject\Models\WorkTemplate;
use Src\CoreProject\Resources\WorkTemplateResource;
use Src\CoreProject\Requests\StoreWorkTemplateRequest;
use Src\CoreProject\Requests\UpdateWorkTemplateRequest;
use Src\RBAC\Middleware\RBACMiddleware;
use Src\Foundation\Utils\JSendResponse;

/**
 * Controller xử lý các hoạt động CRUD cho WorkTemplate
 * 
 * @package Src\CoreProject\Controllers
 */
class WorkTemplateController
{
    /**
     * Constructor - áp dụng RBAC middleware
     */
    public function __construct()
    {
        // Xóa middleware khỏi constructor - sẽ áp dụng trong routes
        // $this->middleware(RBACMiddleware::class);
    }

    /**
     * Lấy danh sách work templates
     *
     * @param Request $request
     * @return JsonResponse
     */
    public function index(Request $request): JsonResponse
    {
        $tenantId = $this->authorizedTenant('template.view');

        try {
            $query = $this->templatesOf($tenantId);

            // Filter theo category
            if ($request->has('category')) {
                $query->where('category', $request->get('category'));
            }

            // Search theo tên
            if ($request->has('search')) {
                $query->where('name', 'LIKE', '%' . $request->get('search') . '%');
            }

            // Sorting
            $sortBy = $request->get('sort_by', 'name');
            $sortDirection = $request->get('sort_direction', 'asc');
            $query->orderBy($sortBy, $sortDirection);

            $templates = $query->paginate(
                $request->get('per_page', 15)
            );

            return JSendResponse::success([
                'templates' => WorkTemplateResource::collection($templates->items()),
                'pagination' => [
                    'current_page' => $templates->currentPage(),
                    'last_page' => $templates->lastPage(),
                    'per_page' => $templates->perPage(),
                    'total' => $templates->total()
                ]
            ]);
        } catch (\Exception $e) {
            return JSendResponse::error('Không thể lấy danh sách templates: ' . $e->getMessage(), 500);
        }
    }

    /**
     * Tạo work template mới
     *
     * @param StoreWorkTemplateRequest $request
     * @return JsonResponse
     */
    public function store(StoreWorkTemplateRequest $request): JsonResponse
    {
        $this->authorizedTenant('template.create');

        try {
            $templateData = $request->validated();
            
            // Convert template_data array to JSON
            if (isset($templateData['template_data'])) {
                $templateData['template_data'] = json_encode($templateData['template_data']);
            }

            $template = WorkTemplate::create($templateData);

            // Dispatch event
            event(new \Src\CoreProject\Events\WorkTemplateCreated($template));

            return JSendResponse::success([
                'template' => new WorkTemplateResource($template),
                'message' => 'Work template đã được tạo thành công.'
            ], 201);
        } catch (\Exception $e) {
            return JSendResponse::error('Không thể tạo work template: ' . $e->getMessage(), 500);
        }
    }

    /**
     * Lấy thông tin chi tiết một work template
     *
     * @param string $templateId
     * @return JsonResponse
     */
    public function show(string $templateId): JsonResponse
    {
        $tenantId = $this->authorizedTenant('template.view');

        try {
            $template = $this->templatesOf($tenantId)->findOrFail($templateId);

            return JSendResponse::success([
                'template' => new WorkTemplateResource($template)
            ]);
        } catch (\Illuminate\Database\Eloquent\ModelNotFoundException $e) {
            return JSendResponse::error('Work template không tồn tại.', 404);
        } catch (\Exception $e) {
            return JSendResponse::error('Không thể lấy thông tin work template: ' . $e->getMessage(), 500);
        }
    }

    /**
     * Cập nhật thông tin work template
     *
     * @param UpdateWorkTemplateRequest $request
     * @param string $templateId
     * @return JsonResponse
     */
    public function update(UpdateWorkTemplateRequest $request, string $templateId): JsonResponse
    {
        $tenantId = $this->authorizedTenant('template.edit');

        try {
            $template = $this->templatesOf($tenantId)->findOrFail($templateId);

            $templateData = $request->validated();
            
            // Convert template_data array to JSON
            if (isset($templateData['template_data'])) {
                $templateData['template_data'] = json_encode($templateData['template_data']);
            }

            $template->update($templateData);

            // Dispatch event
            event(new \Src\CoreProject\Events\WorkTemplateUpdated($template));

            return JSendResponse::success([
                'template' => new WorkTemplateResource($template),
                'message' => 'Work template đã được cập nhật thành công.'
            ]);
        } catch (\Illuminate\Database\Eloquent\ModelNotFoundException $e) {
            return JSendResponse::error('Work template không tồn tại.', 404);
        } catch (\Exception $e) {
            return JSendResponse::error('Không thể cập nhật work template: ' . $e->getMessage(), 500);
        }
    }

    /**
     * Xóa work template
     *
     * @param string $templateId
     * @return JsonResponse
     */
    public function destroy(string $templateId): JsonResponse
    {
        $tenantId = $this->authorizedTenant('template.delete');

        try {
            $template = $this->templatesOf($tenantId)->findOrFail($templateId);
            $template->delete();

            // Dispatch event
            event(new \Src\CoreProject\Events\WorkTemplateDeleted($template));

            return JSendResponse::success([
                'message' => 'Work template đã được xóa thành công.'
            ]);
        } catch (\Illuminate\Database\Eloquent\ModelNotFoundException $e) {
            return JSendResponse::error('Work template không tồn tại.', 404);
        } catch (\Exception $e) {
            return JSendResponse::error('Không thể xóa work template: ' . $e->getMessage(), 500);
        }
    }

    /**
     * Tạo bản sao của work template với version mới
     *
     * @param string $templateId
     * @return JsonResponse
     */
    public function duplicate(string $templateId): JsonResponse
    {
        $tenantId = $this->authorizedTenant('template.create');

        try {
            $originalTemplate = $this->templatesOf($tenantId)->findOrFail($templateId);
            
            $newTemplate = $originalTemplate->replicate();
            $newTemplate->name = $originalTemplate->name . ' (Copy)';
            $newTemplate->version = $originalTemplate->version + 1;
            $newTemplate->save();

            return JSendResponse::success([
                'template' => new WorkTemplateResource($newTemplate),
                'message' => 'Work template đã được sao chép thành công.'
            ], 201);
        } catch (\Illuminate\Database\Eloquent\ModelNotFoundException $e) {
            return JSendResponse::error('Work template không tồn tại.', 404);
        } catch (\Exception $e) {
            return JSendResponse::error('Không thể sao chép work template: ' . $e->getMessage(), 500);
        }
    }

    /**
     * Lấy danh sách categories có sẵn
     *
     * @return JsonResponse
     */
    public function categories(): JsonResponse
    {
        $this->authorizedTenant('template.view');

        try {
            $categories = [
                'design' => 'Thiết kế',
                'construction' => 'Thi công',
                'qc' => 'Kiểm soát chất lượng',
                'inspection' => 'Nghiệm thu'
            ];

            return JSendResponse::success([
                'categories' => $categories
            ]);
        } catch (\Exception $e) {
            return JSendResponse::error('Không thể lấy danh sách categories: ' . $e->getMessage(), 500);
        }
    }

    /**
     * Áp dụng work template vào project
     *
     * @param Request $request
     * @param string $templateId
     * @return JsonResponse
     */
    public function applyToProject(Request $request, string $templateId): JsonResponse
    {
        try {
            // O-17 / CB-3 (latent path, parameterless `rbac` gate only): the project is looked up ONLY in the caller's tenant and
            // the task-creation authority (task.create + template.apply + PM / active participant) is decided before any other
            // field is validated. References are project-scoped (were global `exists`).
            $actor = $request->user();
            $tenantId = (string) ($actor?->tenant_id ?? '');
            $request->validate([
                'project_id' => ['required', 'string', Rule::exists('projects', 'id')->where(fn ($q) => $q->where('tenant_id', $tenantId))->whereNull('deleted_at')], // S0.55: not a hidden project
            ]);
            $project = \Src\CoreProject\Models\Project::query()->where('tenant_id', $tenantId)->whereKey((string) $request->project_id)->firstOrFail();
            $denial = TaskCreationAuthority::denialReason($actor, $project, true)
                ?? ($request->boolean('preview_only') ? null : TaskCreationAuthority::assignmentDenialReason($actor, TaskCreationAuthority::namesAssignees($request->input('default_assignee_id'))));
            if ($denial !== null) {
                TaskCreationAuthority::logDenial($actor, $project, $denial, 'api.work-templates.apply');

                return JSendResponse::error('Bạn không có quyền thực hiện thao tác này.', 403);
            }

            $request->validate([
                'component_id' => ['nullable', 'string', Rule::exists('components', 'id')->where('project_id', (string) $project->id)],
                'default_assignee_id' => ['nullable', 'string', function (string $attribute, mixed $value, \Closure $fail) use ($project): void {
                    if (!TaskCreationAuthority::eligibleAssignee($project, $value)) {
                        $fail("The {$attribute} must be the project manager or an active participant of this project.");
                    }
                }],
                'base_start_date' => 'nullable|date',
                'preview_only' => 'nullable|boolean'
            ]);
            
            // OWN-2026-024 CWT-1: only the caller's own template can be previewed or applied.
            $template = $this->templatesOf($tenantId)->findOrFail($templateId);
            $component = $request->component_id ? 
                \Src\CoreProject\Models\Component::findOrFail($request->component_id) : null;
            
            $applicationService = app(\Src\CoreProject\Services\WorkTemplateApplicationService::class);
            
            // Nếu chỉ preview
            if ($request->boolean('preview_only')) {
                $preview = $applicationService->previewTemplateApplication(
                    $template,
                    $project,
                    $component
                );
                
                return JSendResponse::success([
                    'preview' => $preview,
                    'message' => 'Preview áp dụng template thành công.'
                ]);
            }
            
            // Áp dụng thực tế
            $options = [];
            if ($request->default_assignee_id) {
                $options['default_assignee_id'] = $request->default_assignee_id;
            }
            if ($request->base_start_date) {
                $options['base_start_date'] = $request->base_start_date;
            }
            
            $result = $applicationService->applyTemplateToProject(
                $template,
                $project,
                $component,
                $options
            );
            
            return JSendResponse::success([
                'result' => $result,
                'message' => 'Áp dụng work template thành công.'
            ]);
            
        } catch (\Illuminate\Validation\ValidationException $e) {
            return JSendResponse::error('Dữ liệu không hợp lệ: ' . implode(', ', $e->validator->errors()->all()), 422);
        } catch (\Illuminate\Database\Eloquent\ModelNotFoundException $e) {
            return JSendResponse::error('Không tìm thấy resource.', 404);
        } catch (\Exception $e) {
            return JSendResponse::error('Không thể áp dụng work template: ' . $e->getMessage(), 500);
        }
    }
    
    /**
     * Lấy danh sách conditional tags có sẵn
     *
     * @return JsonResponse
     */
    public function conditionalTags(): JsonResponse
    {
        $this->authorizedTenant('template.view');

        try {
            $conditionalTagService = app(\Src\CoreProject\Services\ConditionalTagService::class);
            $tags = $conditionalTagService->getPredefinedTags();
            
            return JSendResponse::success([
                'conditional_tags' => $tags
            ]);
        } catch (\Exception $e) {
            return JSendResponse::error('Không thể lấy danh sách conditional tags: ' . $e->getMessage(), 500);
        }
    }

    /**
     * OWN-2026-024 CWT-1: the caller's company, after proving the canonical code (403 otherwise). The legacy routes carry only
     * the parameterless gate, so the permission is decided here for every route.
     */
    private function authorizedTenant(string $permissionCode): string
    {
        return ComponentTenantBoundary::authorize(request()->user(), $permissionCode);
    }

    /**
     * The company's live templates. Another company's template behaves exactly like a missing one.
     *
     * @return \Illuminate\Database\Eloquent\Builder<WorkTemplate>
     */
    private function templatesOf(string $tenantId): \Illuminate\Database\Eloquent\Builder
    {
        $query = WorkTemplate::query();
        $query->where('work_templates.tenant_id', $tenantId)->whereNull('work_templates.deleted_at');

        return $query;
    }
}
