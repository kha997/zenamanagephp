<?php declare(strict_types=1);

namespace Src\WorkTemplate\Requests;

use App\Support\ComponentTenantBoundary;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Src\WorkTemplate\Models\ProjectTask;

final class UpdateTaskRequest extends FormRequest
{
    public function authorize(): bool
    {
        // OWN-2026-024 WTPT-1: a foreign project is a 404 before any field is validated.
        ComponentTenantBoundary::assertProject((string) $this->route('projectId'), (string) ($this->user()?->tenant_id ?? ''));

        return true;
    }

    public function rules(): array
    {
        return [
            // A phase of another project (or company) reads like a missing one.
            'phase_id' => [
                'sometimes', 'nullable', 'string',
                Rule::exists('project_phases', 'id')->where('project_id', (string) $this->route('projectId'))->whereNull('deleted_at'),
            ],
            'name' => ['sometimes', 'string', 'max:255'],
            'description' => ['sometimes', 'nullable', 'string'],
            'duration_days' => ['sometimes', 'integer', 'min:0'],
            'progress_percent' => ['sometimes', 'numeric', 'min:0', 'max:100'],
            'status' => ['sometimes', 'string', Rule::in(ProjectTask::getAvailableStatuses())],
            'conditional_tag' => ['sometimes', 'nullable', 'string', 'max:255'],
            'is_hidden' => ['sometimes', 'boolean'],
        ];
    }
}
