<?php declare(strict_types=1);

namespace Src\InteractionLogs\Requests;

use App\Support\InteractionLogTenantBoundary;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Src\InteractionLogs\Models\InteractionLog;

/**
 * Form Request cho việc tạo Interaction Log mới
 */
class StoreInteractionLogRequest extends FormRequest
{
    /**
     * Xác định user có quyền thực hiện request này không
     */
    public function authorize(): bool
    {
        // OWN-2026-024 ILOG-1: a foreign project is a 404 before any other field is validated. The route gate decides who may
        // create inside the company.
        $tenantId = InteractionLogTenantBoundary::tenant($this->user());
        $projectId = $this->input('project_id');
        if (is_string($projectId) && $projectId !== '') {
            InteractionLogTenantBoundary::assertProject($projectId, $tenantId);
        }

        return true;
    }

    /**
     * Các rules validation
     */
    public function rules(): array
    {
        return [
            'project_id' => 'required|string|size:26',
            'linked_task_id' => [
                'nullable', 'string', 'size:26',
                // A task of another project (or company) reads like a missing one.
                Rule::exists('tasks', 'id')->where('project_id', is_string($this->input('project_id')) ? $this->input('project_id') : ''),
            ],
            'type' => 'required|string|in:' . implode(',', InteractionLog::VALID_TYPES),
            'description' => 'required|string|max:65535',
            'tag_path' => 'nullable|string|max:255',
            'visibility' => 'required|string|in:' . implode(',', InteractionLog::VALID_VISIBILITIES),
            'client_approved' => 'boolean'
        ];
    }

    /**
     * Custom error messages
     */
    public function messages(): array
    {
        return [
            'project_id.required' => 'Project ID là bắt buộc',
            'project_id.exists' => 'Project không tồn tại',
            'linked_task_id.exists' => 'Task không tồn tại',
            'type.required' => 'Loại tương tác là bắt buộc',
            'type.in' => 'Loại tương tác không hợp lệ',
            'description.required' => 'Mô tả là bắt buộc',
            'description.max' => 'Mô tả không được vượt quá 65535 ký tự',
            'tag_path.max' => 'Tag path không được vượt quá 255 ký tự',
            'visibility.required' => 'Mức độ hiển thị là bắt buộc',
            'visibility.in' => 'Mức độ hiển thị không hợp lệ'
        ];
    }

    /**
     * Prepare data for validation
     */
    protected function prepareForValidation(): void
    {
        // Nếu visibility là client thì mặc định client_approved = false
        if ($this->visibility === 'client' && !$this->has('client_approved')) {
            $this->merge(['client_approved' => false]);
        }
    }
}
