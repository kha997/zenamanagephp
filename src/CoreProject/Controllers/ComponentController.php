<?php declare(strict_types=1);

namespace Src\CoreProject\Controllers;

use App\Support\ComponentTenantBoundary;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Src\CoreProject\Models\Component;
use Src\CoreProject\Resources\ComponentResource;
use Src\CoreProject\Requests\StoreComponentRequest;
use Src\CoreProject\Requests\UpdateComponentRequest;
use Src\CoreProject\Services\ComponentService;
use Src\RBAC\Middleware\RBACMiddleware;
use Src\Foundation\Utils\JSendResponse;

/**
 * Controller xử lý các hoạt động CRUD cho Component
 *
 * OWN-2026-024 CMP-1: every action requires the canonical component.* permission AND stays inside the actor's tenant through
 * the component's project. The boundary is checked BEFORE any try/catch so a foreign id is a plain 404 (like a missing one)
 * and a missing permission a 403.
 * 
 * @package Src\CoreProject\Controllers
 */
class ComponentController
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
     * Lấy danh sách components của một project
     *
     * @param Request $request
     * @param string $projectId
     * @return JsonResponse
     */
    public function index(Request $request, string $projectId): JsonResponse
    {
        $tenantId = ComponentTenantBoundary::authorize($request->user(), 'component.read');
        ComponentTenantBoundary::assertProject($projectId, $tenantId);

        try {
            $components = ComponentTenantBoundary::scope(Component::query(), $tenantId)->where('project_id', $projectId)->get();
            return JSendResponse::success(ComponentResource::collection($components));
        } catch (\Throwable $e) {
            return JSendResponse::error('Không thể lấy danh sách components: ' . $e->getMessage());
        }
    }
    
    /**
     * Tạo component mới
     *
     * @param StoreComponentRequest $request
     * @param string $projectId
     * @return JsonResponse
     */
    public function store(StoreComponentRequest $request, string $projectId): JsonResponse
    {
        $tenantId = ComponentTenantBoundary::authorize($request->user(), 'component.create');
        ComponentTenantBoundary::assertProject($projectId, $tenantId);

        try {
            $data = $request->validated();
            
            $componentService = new ComponentService();
            $component = $componentService->createComponent($projectId, $data, $tenantId);
            return JSendResponse::success(new ComponentResource($component), 201);
        } catch (\Throwable $e) {
            return JSendResponse::error('Không thể tạo component: ' . $e->getMessage());
        }
    }
    
    /**
     * Hiển thị chi tiết component
     *
     * @param string $id
     * @return JsonResponse
     */
    public function show(string $id): JsonResponse
    {
        $tenantId = ComponentTenantBoundary::authorize(request()->user(), 'component.read');
        $component = ComponentTenantBoundary::find(Component::class, $id, $tenantId);

        try {
            return JSendResponse::success(new ComponentResource($component));
        } catch (\Throwable $e) {
            return JSendResponse::error('Không tìm thấy component: ' . $e->getMessage());
        }
    }
    
    /**
     * Cập nhật component
     *
     * @param UpdateComponentRequest $request
     * @param string $id
     * @return JsonResponse
     */
    public function update(UpdateComponentRequest $request, string $id): JsonResponse
    {
        $tenantId = ComponentTenantBoundary::authorize($request->user(), 'component.update');
        ComponentTenantBoundary::find(Component::class, $id, $tenantId);

        try {
            $componentService = new ComponentService();
            $component = $componentService->updateComponent($id, $request->validated(), $tenantId);
            return JSendResponse::success(new ComponentResource($component));
        } catch (\Throwable $e) {
            return JSendResponse::error('Không thể cập nhật component: ' . $e->getMessage());
        }
    }
    
    /**
     * Xóa component
     *
     * @param string $id
     * @return JsonResponse
     */
    public function destroy(string $id): JsonResponse
    {
        $tenantId = ComponentTenantBoundary::authorize(request()->user(), 'component.delete');
        ComponentTenantBoundary::findVisible(request()->user(), Component::class, $id, $tenantId);

        try {
            $componentService = new ComponentService();
            $componentService->deleteComponent($id, $tenantId);
            return JSendResponse::success();
        } catch (\Throwable $e) {
            return JSendResponse::error('Không thể xóa component: ' . $e->getMessage());
        }
    }
    
    /**
     * Lấy cây phân cấp components
     *
     * @param string $projectId
     * @return JsonResponse
     */
    public function tree(string $projectId): JsonResponse
    {
        $tenantId = ComponentTenantBoundary::authorize(request()->user(), 'component.read');
        ComponentTenantBoundary::assertProject($projectId, $tenantId);

        try {
            $components = (new ComponentService())->getComponentTree($projectId, $tenantId);
            return JSendResponse::success(ComponentResource::collection($components));
        } catch (\Throwable $e) {
            return JSendResponse::error('Không thể lấy cây components: ' . $e->getMessage());
        }
    }
}
