<?php

declare(strict_types=1);

namespace App\Http\Requests;

use Illuminate\Contracts\Validation\Validator;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\Rule;

/**
 * Form Request cho Project validation.
 */
class ProjectFormRequest extends FormRequest
{
    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize(): bool
    {
        return true; // Authorization sẽ được handle bởi middleware
    }

    /**
     * Get the validation rules that apply to the request.
     */
    public function rules(): array
    {
        $projectId = $this->route('project');

        return [
            'name' => ['required', 'string', 'max:255'],
            'description' => ['nullable', 'string', 'max:2000'],
            'client_id' => ['nullable', 'string', 'exists:users,id'],
            // UAT-RECOVERY-04b (O-11): the project manager must be a user of the caller's own tenant.
            'pm_id' => [
                'nullable',
                'string',
                \Illuminate\Validation\Rule::exists('users', 'id')->where(fn ($q) => $q->where('tenant_id', $this->user()?->tenant_id)),
                // OWN-2026-024 F-3b (Owner decision): a new project may name its PM only by the exact stored id. On MySQL the
                // exists rule above is case-insensitive and accepts a case-changed copy, which strict id checks would not
                // recognise as that user. Creation only: edits are judged by ProjectPmAssignment::allows (F-3) alone, so an
                // edit that resubmits a stored pm_id unchanged is never blocked here.
                function (string $attribute, mixed $value, \Closure $fail): void {
                    if (!$this->isProjectCreation() || $value === null || $value === '') {
                        return;
                    }
                    $resolved = \App\Support\ProjectPmAssignment::tenantUserId($value, $this->user()?->tenant_id);
                    if ($resolved !== (string) $value) {
                        $fail('Project Manager không tồn tại.');

                        return;
                    }
                    // OWN-2026-024 F-A (Owner decision 2026-12-04): nobody appoints themself as PM through manual creation
                    // (O-16a, consistent with F-2 Option B). Judged on the resolved stored id, as in F-3/F-3b.
                    if ($resolved === (string) $this->user()?->getAuthIdentifier()) {
                        $fail('Không thể tự bổ nhiệm mình làm Project Manager.');
                    }
                },
            ],
            'start_date' => ['required', 'date'],
            'end_date' => ['required', 'date', 'after:start_date'],
            'status' => ['sometimes', Rule::in(\App\Models\Project::VALID_STATUSES)],
            'progress' => ['sometimes', 'numeric', 'min:0', 'max:100'],
            'budget_planned' => ['sometimes', 'numeric', 'min:0'],
            'budget_actual' => ['sometimes', 'numeric', 'min:0'],
            'priority' => ['sometimes', Rule::in(\App\Models\Project::VALID_PRIORITIES)],
            'tags' => ['sometimes', 'array'],
            'tags.*' => ['string', 'max:50'],
            'settings' => ['sometimes', 'array'],
        ];
    }

    /**
     * OWN-2026-024 F-3b review R-1: is this request creating a project? Every create path is a POST without a project id
     * (API `POST /api/zena/projects`, and the web create form, which re-validates a route-less copy of its POST). Every edit
     * path is a PUT (API `PUT /api/zena/projects/{id}`, the web edit form's copy of its PUT). The route parameter alone
     * cannot tell them apart: the API names it `id`, and the web copies have no route at all.
     */
    private function isProjectCreation(): bool
    {
        return $this->isMethod('POST') && $this->route('project') === null && $this->route('id') === null;
    }

    /**
     * Get custom messages for validator errors.
     */
    public function messages(): array
    {
        return [
            'name.required' => 'Tên dự án là bắt buộc.',
            'name.max' => 'Tên dự án không được vượt quá 255 ký tự.',
            'description.max' => 'Mô tả không được vượt quá 2000 ký tự.',
            'client_id.exists' => 'Khách hàng không tồn tại.',
            'pm_id.exists' => 'Project Manager không tồn tại.',
            'start_date.required' => 'Ngày bắt đầu là bắt buộc.',
            'start_date.date' => 'Ngày bắt đầu không hợp lệ.',
            'end_date.required' => 'Ngày kết thúc là bắt buộc.',
            'end_date.date' => 'Ngày kết thúc không hợp lệ.',
            'end_date.after' => 'Ngày kết thúc phải sau ngày bắt đầu.',
            'status.in' => 'Trạng thái không hợp lệ.',
            'progress.numeric' => 'Tiến độ phải là số.',
            'progress.min' => 'Tiến độ không được nhỏ hơn 0%.',
            'progress.max' => 'Tiến độ không được lớn hơn 100%.',
            'budget_planned.numeric' => 'Ngân sách dự kiến phải là số.',
            'budget_planned.min' => 'Ngân sách dự kiến không được âm.',
            'budget_actual.numeric' => 'Chi phí thực tế phải là số.',
            'budget_actual.min' => 'Chi phí thực tế không được âm.',
            'priority.in' => 'Mức độ ưu tiên không hợp lệ.',
            'tags.array' => 'Tags phải là một mảng.',
            'tags.*.string' => 'Mỗi tag phải là chuỗi.',
            'tags.*.max' => 'Mỗi tag không được vượt quá 50 ký tự.',
            'settings.array' => 'Settings phải là một mảng.',
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function () use ($validator) {
            if (
                $this->filled('start_date') &&
                $this->filled('end_date') &&
                !strtotime($this->input('start_date')) &&
                !$validator->errors()->has('end_date')
            ) {
                $validator->errors()->add('end_date', 'Ngày kết thúc phải sau ngày bắt đầu.');
            }
        });
    }

    /**
     * Prepare the data for validation.
     */
    protected function prepareForValidation(): void
    {
        // Thêm tenant_id từ authenticated user
        if (Auth::check()) {
            $this->merge([
                'tenant_id' => Auth::user()->tenant_id,
            ]);
        }
    }
}
