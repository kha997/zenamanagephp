<?php declare(strict_types=1);

namespace Src\CoreProject\Requests;

use Illuminate\Validation\Rule;
use Src\CoreProject\Models\Task;
use Src\Shared\Requests\BaseApiRequest;

class UpdateTaskRequest extends BaseApiRequest
{
    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize(): bool
    {
        return true;
    }

    /**
     * OWN-2026-024 S0.21: the task named by the route, or null when it is missing, of another company or one the user may not
     * see (VisibleTaskScope). Every rule and check below reads the task through this, so none of them (a name taken in its
     * project, its project's components, dates or dependencies, its current status or progress) can reveal a hidden task: it is
     * validated exactly like a missing one.
     */
    private function routeTask(): ?Task
    {
        $task = Task::find($this->route('task'));
        $actor = $this->user('api') ?? $this->user();
        // allowsFor() only allows a task of the actor's own company.
        if ($task === null || !\App\Support\VisibleTaskScope::allowsFor($actor, (string) $task->id)) {
            return null;
        }

        return $task;
    }

    /**
     * Get the validation rules that apply to the request.
     */
    public function rules(): array
    {
        $taskId = $this->route('task');
        $task = $this->routeTask();
        
        return [
            'component_id' => [
                'nullable',
                'integer',
                // OWN-2026-024 CMP-1: only components of the task's own project inside the actor's tenant; a foreign id reads
                // exactly like a missing one (the former global exists + closure revealed that it existed).
                \App\Support\ComponentTenantBoundary::existsRule((string) $this->user()?->tenant_id, (string) ($task?->project_id ?? ''))
            ],
            'phase_id' => [
                'nullable',
                'integer'
            ],
            'name' => [
                'sometimes',
                'required',
                'string',
                'max:255',
                Rule::unique('tasks')
                    ->ignore($taskId)
                    ->where('project_id', $task ? $task->project_id : null)
            ],
            'description' => [
                'nullable',
                'string',
                'max:2000'
            ],
            'start_date' => [
                'nullable',
                'date'
            ],
            'end_date' => [
                'nullable',
                'date',
                'after_or_equal:start_date'
            ],
            'status' => [
                'nullable',
                'string',
                Rule::in($this->validStatuses())
            ],
            'priority' => [
                'nullable',
                'string',
                Rule::in($this->validPriorities())
            ],
            'dependencies' => [
                'nullable',
                'list',
                'max:200'
            ],
            'dependencies.*' => [
                // OWN-2026-024 S0.21: stop at the first failure, and a dependency the user may not see fails exactly like a missing
                // one (the closure below must not tell a hidden task's project apart).
                'bail',
                'string',
                'max:36',
                'distinct:ignore_case',
                \App\Support\VisibleTaskScope::existsRule($this->user('api') ?? $this->user()),
                'not_in:' . $taskId, // Không thể phụ thuộc vào chính nó
                function ($attribute, $value, $fail) use ($task) {
                    // Kiểm tra task dependency phải thuộc cùng project
                    if ($value && $task) {
                        $dependentTask = Task::find($value);
                        if ($dependentTask && $dependentTask->project_id !== $task->project_id) {
                            $fail('Task phụ thuộc phải thuộc cùng dự án.');
                        }
                        // OWN-2026-024 S0.62: as at creation.
                        if ($dependentTask && (string) $dependentTask->id === (string) $task->parent_id) {
                            $fail('Task không thể phụ thuộc vào task cha của nó.');
                        }
                    }
                }
            ],
            'conditional_tag' => [
                'nullable',
                'string',
                'max:100'
            ],
            'is_hidden' => [
                'nullable',
                'boolean'
            ],
            'estimated_hours' => [
                'nullable',
                'numeric',
                'min:0',
                'max:9999.99'
            ],
            'actual_hours' => [
                'nullable',
                'numeric',
                'min:0',
                'max:9999.99',
                function ($attribute, $value, $fail) {
                    // Actual hours không được vượt quá estimated hours quá nhiều (cảnh báo)
                    $estimatedHours = $this->input('estimated_hours') ?? $this->routeTask()?->estimated_hours;
                    if (is_numeric($value) && is_numeric($estimatedHours) && $estimatedHours > 0 && $value > ($estimatedHours * 1.5)) {
                        // Chỉ warning, không fail validation
                        session()->flash('warning', 'Số giờ thực tế vượt quá 50% so với ước tính.');
                    }
                }
            ],
            'progress_percent' => [
                'nullable',
                'numeric',
                'min:0',
                'max:100'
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

    private function validStatuses(): array
    {
        if (defined(Task::class . '::VALID_STATUSES')) {
            /** @var array<int, string> $statuses */
            $statuses = Task::VALID_STATUSES;

            return $statuses;
        }

        return [
            Task::STATUS_PENDING,
            Task::STATUS_IN_PROGRESS,
            Task::STATUS_COMPLETED,
            Task::STATUS_ON_HOLD,
            Task::STATUS_CANCELLED,
        ];
    }

    private function validPriorities(): array
    {
        if (defined(Task::class . '::VALID_PRIORITIES')) {
            /** @var array<int, string> $priorities */
            $priorities = Task::VALID_PRIORITIES;

            return $priorities;
        }

        return [
            Task::PRIORITY_LOW,
            Task::PRIORITY_MEDIUM,
            Task::PRIORITY_HIGH,
            Task::PRIORITY_CRITICAL,
        ];
    }

    /**
     * Validation sau khi rules cơ bản đã pass
     */
    public function withValidator($validator)
    {
        $validator->after(function ($validator) {
            // Kiểm tra logic nghiệp vụ phức tạp
            $this->validateDependencyCycle($validator);
            $this->validateDateLogic($validator);
            $this->validateStatusTransition($validator);
            $this->validateProgressConsistency($validator);
        });
    }

    /**
     * Kiểm tra vòng lặp trong dependencies
     */
    private function validateDependencyCycle($validator): void
    {
        $dependencies = $this->input('dependencies');
        $taskId = $this->route('task');
        
        // OWN-2026-024 S0.39: only for a task the user may see and a list whose every id already passed the rules; otherwise a loop
        // would tell a hidden task from a missing one.
        if (!is_array($dependencies) || $dependencies === [] || !is_string($taskId) || $this->routeTask() === null || $validator->errors()->hasAny(['dependencies', 'dependencies.*'])) {
            return;
        }

        if ($this->wouldCreateCycle($taskId, $dependencies)) {
            $validator->errors()->add('dependencies', 'Không thể tạo vòng lặp trong dependencies.');
        }
    }

    /**
     * Kiểm tra logic ngày tháng
     */
    private function validateDateLogic($validator): void
    {
        $startDate = $this->input('start_date');
        $endDate = $this->input('end_date');
        $taskId = $this->route('task');
        $task = $this->routeTask();

        if ($task && ($startDate || $endDate)) {
            $project = $task->project;
            
            if ($project) {
                $finalStartDate = $startDate ?? $task->start_date;
                $finalEndDate = $endDate ?? $task->end_date;
                
                if ($project->start_date && $finalStartDate && $finalStartDate < $project->start_date) {
                    $validator->errors()->add('start_date', 'Ngày bắt đầu task không được trước ngày bắt đầu dự án.');
                }
                if ($project->end_date && $finalEndDate && $finalEndDate > $project->end_date) {
                    $validator->errors()->add('end_date', 'Ngày kết thúc task không được sau ngày kết thúc dự án.');
                }
            }
        }
    }

    /**
     * Kiểm tra chuyển đổi trạng thái hợp lệ
     */
    private function validateStatusTransition($validator): void
    {
        $newStatus = $this->input('status');
        $taskId = $this->route('task');
        $task = $this->routeTask();
        
        if (!$newStatus || !$task) {
            return;
        }

        $currentStatus = $task->status;
        
        // Định nghĩa các chuyển đổi trạng thái hợp lệ
        $validTransitions = [
            'pending' => ['in_progress', 'cancelled'],
            'in_progress' => ['completed', 'on_hold', 'cancelled'],
            'on_hold' => ['in_progress', 'cancelled'],
            'completed' => ['in_progress'], // Có thể reopen
            'cancelled' => ['pending'] // Có thể reactive
        ];

        if ($currentStatus !== $newStatus && 
            (!isset($validTransitions[$currentStatus]) || 
             !in_array($newStatus, $validTransitions[$currentStatus]))) {
            $validator->errors()->add('status', "Không thể chuyển từ trạng thái '{$currentStatus}' sang '{$newStatus}'.");
        }
    }

    /**
     * Kiểm tra tính nhất quán của progress
     */
    private function validateProgressConsistency($validator): void
    {
        $progress = $this->input('progress_percent');
        $status = $this->input('status');
        $taskId = $this->route('task');
        $task = $this->routeTask();
        
        if (!$task) {
            return;
        }

        $finalProgress = $progress ?? $task->progress_percent;
        $finalStatus = $status ?? $task->status;

        // Kiểm tra logic nghiệp vụ
        if ($finalStatus === 'completed' && $finalProgress < 100) {
            $validator->errors()->add('progress_percent', 'Task hoàn thành phải có tiến độ 100%.');
        }
        
        if ($finalStatus === 'pending' && $finalProgress > 0) {
            $validator->errors()->add('progress_percent', 'Task chờ thực hiện không thể có tiến độ > 0%.');
        }
        
        if ($finalProgress == 100 && !in_array($finalStatus, ['completed', 'cancelled'])) {
            $validator->errors()->add('status', 'Task có tiến độ 100% phải ở trạng thái hoàn thành.');
        }
    }

    /**
     * Whether one of $dependencies is, or depends directly or through other tasks on, $taskId. Only tasks the user may see are
     * followed: a loop that passes through a hidden task is not reported, because the answer would show that the task exists.
     *
     * @param array<array-key, mixed> $dependencies
     */
    private function wouldCreateCycle(string $taskId, array $dependencies): bool
    {
        $actor = $this->user('api') ?? $this->user();
        $visited = [];
        $toVisit = $dependencies;
        while ($toVisit !== []) {
            $current = array_pop($toVisit);
            // Ids are compared without case: MySQL finds a task by its id in either.
            if (!is_string($current) || isset($visited[strtoupper($current)])) {
                continue;
            }
            if (strcasecmp($current, $taskId) === 0) {
                return true;
            }
            $visited[strtoupper($current)] = true;
            if (\App\Support\VisibleTaskScope::allowsFor($actor, $current)) {
                $next = Task::find($current)?->dependencies_json;
                array_push($toVisit, ...(is_array($next) ? array_values($next) : []));
            }
        }

        return false;
    }
}
