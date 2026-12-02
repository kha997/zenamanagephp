<?php declare(strict_types=1);

namespace Src\CoreProject\Requests;

use App\Support\ComponentTenantBoundary;
use Illuminate\Validation\Rule;
use Src\CoreProject\Models\WorkTemplate;
use Src\Shared\Requests\BaseApiRequest;

class UpdateWorkTemplateRequest extends BaseApiRequest
{
    /**
     * Xác định user có quyền thực hiện request này không
     */
    public function authorize(): bool
    {
        // OWN-2026-024 CWT-1: the canonical code, before validation (the legacy routes have no permission middleware).
        ComponentTenantBoundary::authorize($this->user(), 'template.edit');

        return true;
    }

    /**
     * Các quy tắc validation
     */
    public function rules(): array
    {
        $templateId = $this->route('workTemplate') ?? $this->route('work_template');
        
        return [
            'name' => [
                'sometimes',
                'required',
                'string',
                'max:255',
                Rule::unique('work_templates', 'name')
                    ->where('tenant_id', (string) ($this->user()?->tenant_id ?? ''))
                    ->whereNull('deleted_at')
                    ->ignore($templateId)
            ],
            'description' => [
                'nullable',
                'string',
                'max:1000'
            ],
            'category' => [
                'sometimes',
                'required',
                'string',
                'in:' . implode(',', array_keys(WorkTemplate::CATEGORIES))
            ],
            'template_data' => [
                'sometimes',
                'required',
                'array'
            ],
            'template_data.tasks' => [
                'nullable',
                'array'
            ],
            'template_data.tasks.*.name' => [
                'required_with:template_data.tasks',
                'string',
                'max:255'
            ],
            'template_data.tasks.*.description' => [
                'nullable',
                'string'
            ],
            'template_data.tasks.*.estimated_hours' => [
                'nullable',
                'numeric',
                'min:0'
            ],
            'template_data.tasks.*.dependencies' => [
                'nullable',
                'array'
            ],
            'template_data.metadata' => [
                'nullable',
                'array'
            ],
            'is_active' => [
                'nullable',
                'boolean'
            ],
            'tags' => [
                'nullable',
                'array'
            ],
            'tags.*' => [
                'string',
                'max:50'
            ]
        ];
    }

    /**
     * Validation bổ sung sau khi validation cơ bản
     */
    public function withValidator($validator)
    {
        $validator->after(function ($validator) {
            // Kiểm tra cấu trúc template_data nếu có
            if ($this->has('template_data')) {
                $templateData = $this->input('template_data', []);
                
                if (isset($templateData['tasks']) && is_array($templateData['tasks'])) {
                    $taskNames = [];
                    foreach ($templateData['tasks'] as $index => $task) {
                        // Kiểm tra tên task trùng lặp
                        if (isset($task['name'])) {
                            if (in_array($task['name'], $taskNames)) {
                                $validator->errors()->add(
                                    "template_data.tasks.{$index}.name",
                                    'Tên task bị trùng lặp trong template.'
                                );
                            }
                            $taskNames[] = $task['name'];
                        }
                        
                        // Kiểm tra dependencies hợp lệ
                        if (isset($task['dependencies']) && is_array($task['dependencies'])) {
                            foreach ($task['dependencies'] as $depIndex => $dependency) {
                                if (!is_string($dependency)) {
                                    $validator->errors()->add(
                                        "template_data.tasks.{$index}.dependencies.{$depIndex}",
                                        'Dependency phải là chuỗi tên task.'
                                    );
                                }
                            }
                        }
                    }
                }
            }
        });
    }
}