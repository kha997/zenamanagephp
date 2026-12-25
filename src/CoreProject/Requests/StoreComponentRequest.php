<?php declare(strict_types=1);

namespace Src\CoreProject\Requests;

use App\Http\Requests\BaseApiRequest;
use App\Support\ComponentTenantBoundary;
use Illuminate\Validation\Rule;

/**
 * Form Request để xác thực dữ liệu khi tạo Component mới
 * 
 * @package zenamanage\CoreProject\Requests
 */
class StoreComponentRequest extends BaseApiRequest
{
    /**
     * Xác định user có quyền thực hiện request này không
     */
    public function authorize(): bool
    {
        // OWN-2026-024 CMP-1: decided BEFORE validation, so no rule can reveal anything about another company's data.
        $tenantId = ComponentTenantBoundary::authorize($this->user(), 'component.create');
        ComponentTenantBoundary::assertProject($this->routeProjectId(), $tenantId);
        ComponentTenantBoundary::assertVisibleProject($this->user(), $this->routeProjectId()); // S0.29

        return true;
    }

    private function routeProjectId(): string
    {
        return (string) ($this->route('projectId') ?? $this->route('project_id'));
    }

    /**
     * Các quy tắc validation cho request
     */
    public function rules(): array
    {
        return [
            'project_id' => [
                'required',
                'string'
            ],
            'parent_component_id' => [
                'nullable',
                'string',
                // Same tenant and same project; a foreign id reads exactly like a missing one.
                ComponentTenantBoundary::existsRule((string) $this->user()?->tenant_id, $this->routeProjectId())
            ],
            'name' => [
                'required',
                'string',
                'max:255',
                Rule::unique('components')
                    ->where('project_id', $this->project_id)
                    ->where('parent_component_id', $this->parent_component_id)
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
     * Chuẩn bị dữ liệu trước khi validation
     */
    protected function prepareForValidation(): void
    {
        // Đặt giá trị mặc định
        $this->merge([
            'progress_percent' => $this->progress_percent ?? 0,
            'planned_cost' => $this->planned_cost ?? 0,
            'actual_cost' => $this->actual_cost ?? 0,
            'visibility' => $this->visibility ?? 'internal',
            'client_approved' => $this->client_approved ?? false,
            // The route is authoritative; a body value can never redirect the write to another project.
            'project_id' => $this->routeProjectId()
        ]);
    }
}
