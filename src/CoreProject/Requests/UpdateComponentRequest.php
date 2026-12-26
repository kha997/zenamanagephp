<?php declare(strict_types=1);

namespace Src\CoreProject\Requests;

use App\Http\Requests\BaseApiRequest;
use App\Support\ComponentTenantBoundary;
use Illuminate\Validation\Rule;
use Src\CoreProject\Models\Component;

/**
 * Form Request để xác thực dữ liệu khi cập nhật Component
 * 
 * @package zenamanage\CoreProject\Requests
 */
class UpdateComponentRequest extends BaseApiRequest
{
    private ?Component $component = null;

    /**
     * Xác định user có quyền thực hiện request này không
     */
    public function authorize(): bool
    {
        // OWN-2026-024 CMP-1: permission and tenant boundary first, so validation never speaks about a foreign component.
        $tenantId = ComponentTenantBoundary::authorize($this->user(), 'component.update');
        $this->component = ComponentTenantBoundary::findVisible($this->user(), Component::class, (string) $this->route('id'), $tenantId);

        return true;
    }

    /**
     * Các quy tắc validation cho request
     */
    public function rules(): array
    {
        // The route parameter is `id` (the former `component` lookup was always null: global name probe, no cycle check).
        $component = $this->component;
        $componentId = (string) $component?->id;
        $projectId = (string) $component?->project_id;
        $tenantId = (string) $this->user()?->tenant_id;

        return [
            'parent_component_id' => [
                'nullable',
                'string',
                ComponentTenantBoundary::existsRule($tenantId, $projectId),
                'not_in:' . $componentId, // Không thể set chính nó làm parent
                function ($attribute, $value, $fail) use ($component, $tenantId) {
                    // Kiểm tra không tạo vòng lặp trong hierarchy
                    if ($value && $component && $this->wouldCreateCycle($component, (string) $value, $tenantId)) {
                        $fail('Không thể tạo vòng lặp trong cấu trúc component.');
                    }
                }
            ],
            'name' => [
                'sometimes',
                'required',
                'string',
                'max:255',
                Rule::unique('components')
                    ->ignore($componentId)
                    ->where(function ($query) use ($component, $projectId) {
                        $query->where('project_id', $projectId)
                            ->where('parent_component_id', $this->input('parent_component_id', $component?->parent_component_id));
                    })
            ],
            'description' => [
                'nullable',
                'string',
                'max:1000'
            ],
            'progress_percent' => [
                'nullable',
                'numeric',
                'min:0',
                'max:100'
            ],
            'planned_cost' => [
                'nullable',
                'numeric',
                'min:0'
            ],
            'actual_cost' => [
                'nullable',
                'numeric',
                'min:0'
            ],
            'tags' => [
                'nullable',
                'array'
            ],
            'tags.*' => [
                'string',
                'max:50'
            ],
            'visibility' => [
                'nullable',
                'string',
                'in:internal,client'
            ],
            'client_approved' => [
                'nullable',
                'boolean'
            ]
        ];
    }

    /**
     * Kiểm tra xem việc thay đổi parent có tạo vòng lặp không
     */
    private function wouldCreateCycle(Component $component, string $newParentId, string $tenantId): bool
    {
        $currentId = $newParentId;
        $visited = [];
        while ($currentId && !in_array($currentId, $visited, true)) {
            if ($currentId === (string) $component->id) {
                return true; // Tìm thấy vòng lặp
            }
            $visited[] = $currentId;
            $parent = ComponentTenantBoundary::scope(Component::query(), $tenantId)
                ->where('project_id', $component->project_id)->whereKey($currentId)->first();
            $currentId = $parent ? (string) $parent->parent_component_id : null;
        }

        return false;
    }
}
