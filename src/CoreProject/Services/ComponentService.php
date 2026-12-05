<?php declare(strict_types=1);

namespace Src\CoreProject\Services;

use App\Support\ComponentTenantBoundary;
use Src\Foundation\Helpers\AuthHelper;

use Src\CoreProject\Models\Component;
use Src\CoreProject\Events\ComponentProgressUpdated;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Auth; // Thêm import Auth facade
use Illuminate\Support\Facades\Log;
use Exception;

/**
 * Service xử lý business logic cho Components
 * Quản lý CRUD operations, progress calculation và roll-up logic
 *
 * OWN-2026-024 CMP-1: every method takes the caller's tenant id and stays inside it ({@see ComponentTenantBoundary}).
 * A project or component outside the tenant raises ModelNotFoundException, exactly like a missing one. Permission checks are
 * the caller's job (HTTP: controllers / FormRequests).
 */
class ComponentService
{
    /** Columns a caller may set; project_id and tenant_id are never taken from input. */
    private const WRITABLE = [
        'parent_component_id', 'name', 'description', 'progress_percent', 'planned_cost', 'actual_cost',
        'tags', 'visibility', 'client_approved',
    ];

    /**
     * Resolve actor ID từ auth helper với fallback an toàn
     * 
     * @return string|int
     */
    private function resolveActorId()
    {
        try {
            return AuthHelper::idOrSystem();
        } catch (\Throwable $e) {
            Log::warning('Failed to resolve actor ID from auth helper', [
                'error' => $e->getMessage(),
                'trace' => $e->getTraceAsString()
            ]);
            return 'system';
        }
    }
    
    /**
     * Tạo component mới cho project
     *
     * @param string $projectId
     * @param array $data
     * @return Component
     * @throws Exception
     */
    public function createComponent(string $projectId, array $data, string $tenantId): Component
    {
        return DB::transaction(function () use ($projectId, $data, $tenantId) {
            ComponentTenantBoundary::assertProject($projectId, $tenantId);

            // Validate parent component if provided: same tenant and same project
            if (!empty($data['parent_component_id'])) {
                $this->ownedQuery($tenantId)
                    ->where('project_id', $projectId)
                    ->whereKey($data['parent_component_id'])
                    ->firstOrFail();
            }
            
            // Create component
            $component = new Component([
                'project_id' => $projectId,
                'parent_component_id' => $data['parent_component_id'] ?? null,
                'name' => $data['name'],
                'description' => $data['description'] ?? null,
                'progress_percent' => $data['progress_percent'] ?? 0,
                'planned_cost' => $data['planned_cost'] ?? 0,
                'actual_cost' => $data['actual_cost'] ?? 0,
                'tags' => $data['tags'] ?? null,
                'visibility' => $data['visibility'] ?? 'internal',
                'client_approved' => $data['client_approved'] ?? false,
                'created_by' => $this->resolveActorId(),
                'updated_by' => $this->resolveActorId(),
            ]);
            // The tenant comes from the verified project, never from input (not mass assignable).
            $component->tenant_id = $tenantId;
            $component->save();

            // Dispatch event for component creation
            $creationEvent = new ComponentProgressUpdated(
                $component->id,
                $projectId,
                $this->resolveActorId(),
                $tenantId,
                0, // old progress
                $component->progress_percent, // new progress
                0, // old cost
                $component->actual_cost, // new cost
                ['progress_percent', 'actual_cost'], // changed fields
                now()
            );
            $creationEvent->component = $component;
            Event::dispatch($creationEvent);
            
            return $component;
        });
    }
    
    /**
     * Cập nhật component và trigger roll-up calculation
     *
     * @param string $componentId
     * @param array $data
     * @return Component
     * @throws Exception
     */
    public function updateComponent(string $componentId, array $data, string $tenantId): Component
    {
        return DB::transaction(function () use ($componentId, $data, $tenantId) {
            $component = ComponentTenantBoundary::find(Component::class, $componentId, $tenantId);
            $data = array_intersect_key($data, array_flip(self::WRITABLE));
            if (!empty($data['parent_component_id'])) {
                $this->assertValidParent($component, (string) $data['parent_component_id'], $tenantId);
            }
            
            // Store old values for event
            $oldProgress = $component->progress_percent;
            $oldCost = $component->actual_cost;
            
            // Update component
            $component->update(array_merge($data, [
                'updated_by' => $this->resolveActorId(),
            ]));
            
            // Check if progress or cost changed
            $changedFields = [];
            if ($oldProgress != $component->progress_percent) {
                $changedFields[] = 'progress_percent';
            }
            if ($oldCost != $component->actual_cost) {
                $changedFields[] = 'actual_cost';
            }
            
            // Dispatch event if progress or cost changed
            if (!empty($changedFields)) {
                $updateEvent = new ComponentProgressUpdated(
                    $component->id,
                    $component->project_id,
                    $this->resolveActorId(),
                    $tenantId,
                    $oldProgress,
                    $component->progress_percent,
                    $oldCost,
                    $component->actual_cost,
                    $changedFields,
                    now()
                );
                $updateEvent->component = $component;
                Event::dispatch($updateEvent);
            }
            
            return $component->fresh();
        });
    }
    
    /**
     * Xóa component và tất cả children
     *
     * @param string $componentId
     * @return bool
     * @throws Exception
     */
    public function deleteComponent(string $componentId, string $tenantId): bool
    {
        return DB::transaction(function () use ($componentId, $tenantId) {
            $component = ComponentTenantBoundary::find(Component::class, $componentId, $tenantId);
            
            // Check for child components
            $childCount = Component::where('parent_component_id', $componentId)->count();
            if ($childCount > 0) {
                throw new Exception('Cannot delete component with child components. Delete children first.');
            }
            
            // Check for linked tasks
            $taskCount = $component->tasks()->count();
            if ($taskCount > 0) {
                throw new Exception('Cannot delete component with linked tasks. Unlink tasks first.');
            }
            
            $projectId = $component->project_id;
            
            // Delete component
            $deleted = $component->delete();
            
            // Trigger roll-up calculation for project
            if ($deleted) {
                $deleteEvent = new ComponentProgressUpdated(
                    $componentId,
                    $projectId,
                    $this->resolveActorId(), // Thay đổi từ auth()->id()
                    $tenantId,
                    $component->progress_percent,
                    0, // component deleted
                    $component->actual_cost,
                    0, // cost removed
                    ['deleted'],
                    now()
                );
                $deleteEvent->component = $component;
                Event::dispatch($deleteEvent);
            }
            
            return $deleted;
        });
    }
    
    /**
     * Lấy cây phân cấp components của project
     *
     * @param string $projectId
     * @return Collection
     */
    public function getComponentTree(string $projectId, string $tenantId): Collection
    {
        ComponentTenantBoundary::assertProject($projectId, $tenantId);
        // Children are constrained at every level to the same project and tenant boundary.
        $own = static function ($query) use ($projectId, $tenantId): void {
            ComponentTenantBoundary::scope($query, $tenantId)->where('project_id', $projectId);
        };

        // Lấy tất cả root components và load nested children (up to 4 levels deep)
        return $this->ownedQuery($tenantId)
            ->where('project_id', $projectId)
            ->whereNull('parent_component_id')
            ->with([
                'children' => $own,
                'children.children' => $own,
                'children.children.children' => $own,
                'children.children.children.children' => $own,
            ])
            ->orderBy('name')
            ->get();
    }
    
    /**
     * Lấy danh sách components với filter và pagination
     *
     * @param string $projectId
     * @param array $filters
     * @return \Illuminate\Contracts\Pagination\LengthAwarePaginator
     */
    public function getComponentsList(string $projectId, array $filters, string $tenantId)
    {
        ComponentTenantBoundary::assertProject($projectId, $tenantId);
        $query = $this->ownedQuery($tenantId)->where('project_id', $projectId);
        
        // Filter by parent component
        if (isset($filters['parent_id'])) {
            $query->where('parent_component_id', $filters['parent_id']);
        }
        
        // Filter root components only
        if (isset($filters['root_only']) && $filters['root_only']) {
            $query->whereNull('parent_component_id');
        }
        
        // Search by name
        if (isset($filters['search'])) {
            $query->where('name', 'like', '%' . $filters['search'] . '%');
        }
        
        // Filter by visibility
        if (isset($filters['visibility'])) {
            $query->where('visibility', $filters['visibility']);
        }
        
        // Sorting
        $sortBy = $filters['sort_by'] ?? 'name';
        $sortDirection = $filters['sort_direction'] ?? 'asc';
        $query->orderBy($sortBy, $sortDirection);
        
        // Load relationships (related components stay inside the same project and boundary)
        $own = static function ($related) use ($projectId, $tenantId): void {
            ComponentTenantBoundary::scope($related, $tenantId)->where('project_id', $projectId);
        };
        $query->with(['parent' => $own, 'children' => $own, 'tasks' => static function ($tasks) use ($projectId): void {
            $tasks->where('project_id', $projectId);
        }]);
        
        return $query->paginate($filters['per_page'] ?? 15);
    }
    
    /**
     * Tính toán lại progress và cost cho component dựa trên children
     *
     * @param string $componentId
     * @return Component
     */
    public function recalculateFromChildren(string $componentId, string $tenantId): Component
    {
        return DB::transaction(function () use ($componentId, $tenantId) {
            $component = ComponentTenantBoundary::find(Component::class, $componentId, $tenantId);
            
            if (!$this->ownedQuery($tenantId)->where('project_id', $component->project_id)->where('parent_component_id', $componentId)->exists()) {
                return $component; // No children, nothing to recalculate
            }
            
            $oldProgress = $component->progress_percent;
            $oldCost = $component->actual_cost;
            
            // Recalculate using model method
            $component->recalculateFromChildren();
            
            // Check if values changed
            $changedFields = [];
            if ($oldProgress != $component->progress_percent) {
                $changedFields[] = 'progress_percent';
            }
            if ($oldCost != $component->actual_cost) {
                $changedFields[] = 'actual_cost';
            }
            
            // Dispatch event if values changed
            if (!empty($changedFields)) {
                $recalculateEvent = new ComponentProgressUpdated(
                    $component->id,
                    $component->project_id,
                    $this->resolveActorId(), // Thay đổi từ auth()->id()
                    $tenantId,
                    $oldProgress,
                    $component->progress_percent,
                    $oldCost,
                    $component->actual_cost,
                    $changedFields,
                    now()
                );
                $recalculateEvent->component = $component;
                Event::dispatch($recalculateEvent);
            }
            
            return $component->fresh();
        });
    }
    
    /**
     * Bulk update progress cho nhiều components
     *
     * @param array $updates Array of ['component_id' => progress_percent]
     * @return array Updated components
     */
    public function bulkUpdateProgress(array $updates, string $tenantId): array
    {
        return DB::transaction(function () use ($updates, $tenantId) {
            $updatedComponents = [];
            
            foreach ($updates as $componentId => $progressPercent) {
                // One foreign or missing id rolls the whole batch back.
                $component = ComponentTenantBoundary::find(Component::class, (string) $componentId, $tenantId);
                $oldProgress = $component->progress_percent;
                
                $component->update([
                    'progress_percent' => $progressPercent,
                    'updated_by' => $this->resolveActorId(),
                ]);
                
                // Dispatch event
                $bulkEvent = new ComponentProgressUpdated(
                    $component->id,
                    $component->project_id,
                    $this->resolveActorId(),
                    $tenantId,
                    $oldProgress,
                    $progressPercent,
                    $component->actual_cost,
                    $component->actual_cost,
                    ['progress_percent'],
                    now()
                );
                $bulkEvent->component = $component;
                Event::dispatch($bulkEvent);
                
                $updatedComponents[] = $component->fresh();
            }
            
            return $updatedComponents;
        });
    }
    
    /**
     * Lấy thống kê components của project
     *
     * @param string $projectId
     * @return array
     */
    public function getProjectComponentStats(string $projectId, string $tenantId): array
    {
        ComponentTenantBoundary::assertProject($projectId, $tenantId);
        $components = $this->ownedQuery($tenantId)->where('project_id', $projectId)->get();
        
        return [
            'total_components' => $components->count(),
            'root_components' => $components->whereNull('parent_component_id')->count(),
            'completed_components' => $components->where('progress_percent', 100)->count(),
            'in_progress_components' => $components->where('progress_percent', '>', 0)
                                                 ->where('progress_percent', '<', 100)->count(),
            'not_started_components' => $components->where('progress_percent', 0)->count(),
            'total_planned_cost' => $components->sum('planned_cost'),
            'total_actual_cost' => $components->sum('actual_cost'),
            'average_progress' => $components->avg('progress_percent'),
            'cost_variance' => $components->sum('actual_cost') - $components->sum('planned_cost'),
        ];
    }

    /** @return \Illuminate\Database\Eloquent\Builder<Component> components inside the tenant boundary */
    private function ownedQuery(string $tenantId)
    {
        return ComponentTenantBoundary::scope(Component::query(), $tenantId);
    }

    /**
     * The new parent must be a component of the same project and tenant, not the component itself and not one of its
     * descendants.
     *
     * @throws \Illuminate\Database\Eloquent\ModelNotFoundException|\InvalidArgumentException
     */
    private function assertValidParent(Component $component, string $parentId, string $tenantId): void
    {
        $current = $this->ownedQuery($tenantId)->where('project_id', $component->project_id)->whereKey($parentId)->firstOrFail();
        $visited = [];
        while ($current !== null && !isset($visited[(string) $current->id])) {
            if ((string) $current->id === (string) $component->id) {
                throw new \InvalidArgumentException('A component cannot be its own ancestor.');
            }
            $visited[(string) $current->id] = true;
            $next = $current->parent_component_id;
            $current = $next ? $this->ownedQuery($tenantId)->where('project_id', $component->project_id)->whereKey($next)->first() : null;
        }
    }
}
