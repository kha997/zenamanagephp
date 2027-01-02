<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Api\Concerns\ZenaContractResponseTrait;
use App\Models\EventRecord;
use App\Models\Ncr;
use App\Models\Notification;
use App\Models\Task;
use App\Models\TaskAssignment;
use App\Models\TaskWatcher;
use App\Services\ZenaAuditLogger;
use App\Support\SiteTime;
use App\Support\TaskCreationAuthority;
use App\Support\TaskDependencyList;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

class TaskController extends BaseApiController
{
    use ZenaContractResponseTrait;

    private const CAPA_CONTEXT_TAG = 'inspection-ncr-capa';
    private const ESCALATION_ACTION = 'zena.task.escalate_overdue';
    private const ESCALATION_EVENT_KEY = 'zena.task.overdue_escalated';
    private const ESCALATION_NOTIFICATION_TYPE = 'task_overdue_escalated';

    public function __construct(private ZenaAuditLogger $auditLogger)
    {
    }

    private function tenantId(Request $request): string
    {
        $authTenantId = data_get(Auth::user(), 'tenant_id');
        $tenantId = $request->attributes->get('tenant_id')
            ?? app('current_tenant_id')
            ?? $authTenantId;

        return $tenantId ? (string) $tenantId : '';
    }

    protected function error(string $message, int $statusCode = 400, $data = null): JsonResponse
    {
        return $this->errorResponse($message, $statusCode, $data);
    }

    private function taskForTenant(Request $request, string $id, array $relations = []): ?Task
    {
        $tenantId = $this->tenantId($request);
        if ($tenantId === '') {
            return null;
        }

        $query = Task::query()
            ->where('tenant_id', $tenantId)
            ->whereKey($id);

        if ($relations !== []) {
            $query->with($relations);
        }

        return $query->first();
    }

    /**
     * OWN-2026-024 S0.27: the dependencies of a task as an eager load, without the ones the user may not see.
     *
     * @return array<string, \Closure>
     */
    private function visibleDependencies(): array
    {
        return ['dependencies' => static function (\Illuminate\Database\Eloquent\Relations\Relation $dependencies): void {
            \App\Support\VisibleTaskScope::constrain($dependencies->getQuery(), 'tasks.id', Auth::user());
        }];
    }

    private function isInspectionNcrCapaTask(Task $task): bool
    {
        return in_array(self::CAPA_CONTEXT_TAG, (array) $task->tags, true);
    }

    private function hasTerminalStatus(Task $task): bool
    {
        return in_array((string) $task->status, [
            Task::STATUS_COMPLETED,
            Task::STATUS_CANCELLED,
            'done',
        ], true);
    }

    private function createOverdueEscalationNotification(Task $task, string $recipientUserId): Notification
    {
        $title = (string) ($task->title ?? $task->name ?? 'Overdue CAPA task');
        $dueDate = $task->end_date?->toDateString();
        $linkUrl = route('app.tasks.show', ['task' => (string) $task->id], false);

        return Notification::create([
            'tenant_id' => (string) $task->tenant_id,
            'user_id' => $recipientUserId,
            'type' => self::ESCALATION_NOTIFICATION_TYPE,
            'priority' => Notification::PRIORITY_NORMAL,
            'title' => 'Overdue CAPA escalation',
            'body' => trim(sprintf(
                'CAPA task "%s" is overdue%s.',
                $title,
                $dueDate ? ' since ' . $dueDate : ''
            )),
            'channel' => Notification::CHANNEL_INAPP,
            'event_key' => self::ESCALATION_EVENT_KEY,
            'project_id' => $task->project_id,
            'link_url' => $linkUrl,
            'data' => [
                'task_id' => (string) $task->id,
                'task_status' => (string) $task->status,
                'overdue_basis' => 'end_date',
                'context_tag' => self::CAPA_CONTEXT_TAG,
            ],
        ]);
    }

    private function createOverdueEscalationEventRecord(Task $task, Notification $notification, string $actorUserId): EventRecord
    {
        return EventRecord::create([
            'tenant_id' => (string) $task->tenant_id,
            'project_id' => $task->project_id ? (string) $task->project_id : null,
            'aggregate_type' => 'task',
            'aggregate_id' => (string) $task->id,
            'event_key' => self::ESCALATION_EVENT_KEY,
            'actor_user_id' => $actorUserId,
            'occurred_at' => now(),
            'payload' => [
                'notification' => [
                    'type' => self::ESCALATION_NOTIFICATION_TYPE,
                    'channel' => Notification::CHANNEL_INAPP,
                    'recipient_user_id' => (string) $notification->user_id,
                ],
                'task' => [
                    'id' => (string) $task->id,
                    'status' => (string) $task->status,
                ],
                'context' => [
                    'overdue_basis' => 'end_date',
                    'context_tag' => self::CAPA_CONTEXT_TAG,
                    'link_url' => (string) $notification->link_url,
                ],
                'actor' => [
                    'user_id' => $actorUserId,
                    'action' => self::ESCALATION_ACTION,
                ],
            ],
        ]);
    }

    private function emitTaskCreatedPipeline(Request $request, Task $task, string $actorUserId): void
    {
        try {
            // The `zena.task.created` audit row is written inside the creating transaction (TaskCreationAuthority::audit).
            $assigneeId = $task->assigned_to ? (string) $task->assigned_to : null;
            if ($assigneeId !== null) {
                Notification::create([
                    'tenant_id' => (string) $task->tenant_id,
                    'user_id' => $assigneeId,
                    'type' => 'task_assigned',
                    'priority' => Notification::PRIORITY_NORMAL,
                    'title' => mb_substr('Bạn được giao việc: ' . ($task->title ?? $task->name), 0, 255),
                    'channel' => Notification::CHANNEL_INAPP,
                    'event_key' => 'zena.task.created',
                    'project_id' => $task->project_id ? (string) $task->project_id : null,
                    'link_url' => route('app.tasks.show', ['task' => (string) $task->id], false),
                    'data' => [
                        'task_id' => (string) $task->id,
                        'assigned_by' => $actorUserId,
                    ],
                ]);
            }

            EventRecord::create([
                'tenant_id' => (string) $task->tenant_id,
                'project_id' => $task->project_id ? (string) $task->project_id : null,
                'aggregate_type' => 'task',
                'aggregate_id' => (string) $task->id,
                'event_key' => 'zena.task.created',
                'actor_user_id' => $actorUserId,
                'occurred_at' => now(),
                'payload' => [
                    'task' => [
                        'id' => (string) $task->id,
                        'name' => (string) $task->name,
                        'status' => (string) $task->status,
                        'priority' => (string) $task->priority,
                        'assigned_to' => $assigneeId,
                    ],
                    'actor' => ['user_id' => $actorUserId],
                ],
            ]);
        } catch (\Exception $e) {
            Log::error('Task created pipeline error: ' . $e->getMessage(), ['task_id' => (string) $task->id]);
        }
    }

    /**
     * Display a listing of the resource.
     */
    public function index(Request $request, ?string $projectId = null): JsonResponse
    {
        try {
            /** @var \App\Models\User|null $user */
            $user = Auth::user();

            if (!$user) {
                return $this->error('Unauthorized', 401);
            }

            $request->validate([
                'assignee_id' => ['nullable', 'string'],
                'watcher_id' => ['nullable', 'string'],
                'search' => ['nullable', 'string', 'max:255'],
                'overdue' => ['nullable', 'in:0,1,true,false'],
                'due_soon' => ['nullable', 'in:0,1,true,false'],
                'due_soon_days' => ['nullable', 'integer', 'min:0', 'max:365'],
            ]);

            $query = Task::with([
                'project:id,name,status',
                'assignee:id,name,email',
                'creator:id,name,email',
                'tenant:id,name',
            ]);

            // Apply tenant filter
            if ($user->tenant_id) {
                $query->forTenant($user->tenant_id);
            }

            // OWN-2026-024 S0.20: only the tasks the task page lists (VisibleTaskScope, S0.5 "Chọn W1"/"Chọn T1"); the Owner
            // its whole company. Filters below only narrow these.
            \App\Support\VisibleTaskScope::constrain($query, 'tasks.id', $user);

            // Apply filters
            $effectiveProjectId = $projectId ?: $request->input('project_id');
            if (!empty($effectiveProjectId)) {
                $query->where('project_id', $effectiveProjectId);
            }

            if ($request->filled('status')) {
                $query->byStatus($request->input('status'));
            }

            if ($request->filled('priority')) {
                $query->byPriority($request->input('priority'));
            }

            if ($request->filled('assignee_id')) {
                $query->byAssignee($request->input('assignee_id'));
            }

            if ($request->filled('watcher_id')) {
                $query->byWatcher($request->input('watcher_id'));
            }

            if ($request->boolean('overdue')) {
                $query->overdue();
            }

            if ($request->boolean('due_soon')) {
                $query->dueSoon((int) ($request->input('due_soon_days') ?? 3));
            }

            if ($request->filled('search')) {
                $query->search($request->input('search'));
            }

            // Pagination
            $perPage = min($request->input('per_page', 15), 100);
            $tasks = $query->orderBy('created_at', 'desc')
                ->paginate($perPage);

            return $this->zenaSuccessResponse($tasks, 'Tasks retrieved successfully');
        } catch (\Illuminate\Validation\ValidationException $e) {
            return $this->failResponse($e->errors(), 'Validation failed', 422);
        } catch (\Exception $e) {
            Log::error('Task index error: ' . $e->getMessage());

            return $this->error('Failed to retrieve tasks', 500);
        }
    }

    /**
     * Store a newly created resource in storage.
     */
    public function store(Request $request): JsonResponse
    {
        try {
            /** @var \App\Models\User|null $user */
            $user = Auth::user();

            if (!$user) {
                return $this->error('Unauthorized', 401);
            }

            // UAT-RECOVERY-04c: creation requires the canonical task.create permission on EVERY route that reaches this action
            // (api/zena, app, v1 already gate on it; the parameterless-gate route api/tasks did not).
            if (!$user->hasPermission('task.create')) {
                return $this->error('Forbidden', 403);
            }

            $request->validate([
                // UAT-RECOVERY-04c: the project must belong to the caller's own tenant (was a global `exists`, which let a task be
                // attached to — and revealed the existence of — another tenant's project).
                'project_id' => ['required', 'string', \Illuminate\Validation\Rule::exists('projects', 'id')->where(fn ($q) => $q->where('tenant_id', $user->tenant_id))],
            ]);

            // O-17 Option B: decided BEFORE any other field is validated, so an actor without authority over this project
            // learns nothing about the ids it references.
            $project = \App\Models\Project::query()
                ->where('tenant_id', (string) $user->tenant_id)
                ->whereKey((string) $request->input('project_id'))
                ->first();
            if ($project === null) { // e.g. soft-deleted between the exists rule and this lookup; no transaction is open yet
                return $this->failResponse(['project_id' => ['The selected project id is invalid.']], 'Validation failed', 422);
            }
            $denial = TaskCreationAuthority::denialReason($user, $project)
                ?? TaskCreationAuthority::assignmentDenialReason($user, TaskCreationAuthority::namesAssignees($request->input('assignee_id')));
            if ($denial !== null) {
                TaskCreationAuthority::logDenial($user, $project, $denial, 'api.tasks.store');

                return $this->error('Forbidden', 403);
            }

            $eligibleUser = function (string $attribute, mixed $value, \Closure $fail) use ($project): void {
                if (!TaskCreationAuthority::eligibleAssignee($project, $value)) {
                    $fail("The {$attribute} must be the project manager or an active participant of this project.");
                }
            };
            $taskOfProject = function (string $attribute, mixed $value, \Closure $fail) use ($project): void {
                if (!TaskCreationAuthority::taskOfProject($project, $value)) {
                    $fail("The {$attribute} must be a task of the same project.");
                }
            };

            $request->validate([
                'project_id' => ['required', 'string'],
                'name' => ['required', 'string', 'max:255'],
                'title' => ['nullable', 'string', 'max:255'],
                'description' => ['nullable', 'string', 'max:2000'],
                'status' => ['sometimes', Rule::in(Task::VALID_STATUSES)],
                'priority' => ['sometimes', Rule::in(Task::VALID_PRIORITIES)],
                // O-17d / Gate 5: references are tenant- AND project-checked (were global `exists`).
                'assignee_id' => ['nullable', 'string', $eligibleUser],
                'start_date' => ['nullable', 'date'],
                'end_date' => ['nullable', 'date', 'after_or_equal:start_date'],
                'estimated_hours' => ['nullable', 'numeric', 'min:0'],
                'actual_hours' => ['nullable', 'numeric', 'min:0'],
                'spent_hours' => ['nullable', 'numeric', 'min:0', 'max:999999.99'], // what the column holds
                'parent_id' => ['nullable', 'string', $taskOfProject],
                'order' => ['nullable', 'integer', 'min:0', 'max:2147483647'],
                'dependencies' => ['nullable', 'array'],
                'dependencies.*' => ['string', $taskOfProject],
                'watchers' => ['nullable', 'array'],
                'watchers.*' => ['string', $eligibleUser],
                'tags' => ['nullable', 'array'],
                'tags.*' => ['string', 'max:50'],
                'is_hidden' => ['nullable', 'boolean'],
                'visibility' => ['nullable', 'string', 'in:public,private,team'],
                'client_approved' => ['nullable', 'boolean'],
                'ncr_id' => ['nullable', 'string'],
            ]);

            // GAP-014c: a CAPA task may only link an NCR of the same tenant and project.
            if ($request->filled('ncr_id')) {
                $ncrMatches = Ncr::query()
                    ->where('tenant_id', (string) data_get($user, 'tenant_id'))
                    ->where('project_id', (string) $request->input('project_id'))
                    ->whereKey((string) $request->input('ncr_id'))
                    ->exists();

                if (!$ncrMatches) {
                    return $this->failResponse(
                        ['ncr_id' => ['The NCR must belong to the same tenant and project as the task.']],
                        'Validation failed',
                        422
                    );
                }
            }

            $parentId = TaskDependencyList::stored(array_filter([$request->input('parent_id')]))[0] ?? null;

            // Check for circular dependency
            $dependencies = $request->input('dependencies', []);
            if (!empty($dependencies)) {
                foreach ($dependencies as $depId) {
                    if ($parentId !== null && strcasecmp($depId, $parentId) === 0) {
                        return $this->error('Task cannot depend on its parent task', 400);
                    }
                }
            }

            DB::beginTransaction();

            // OWN-2026-024 S0.61: create() dropped the parent, the order, the spent hours and updated_by without a word. They are no
            // mass-assignable attributes, so that no edit can change a parent the user may not see; here each value is checked above.
            $task = (new Task())->forceFill([
                'tenant_id' => $user->tenant_id,
                'project_id' => $request->input('project_id'),
                'name' => $request->input('name'),
                'title' => $request->input('title'),
                'description' => $request->input('description'),
                'status' => $request->input('status', Task::STATUS_TODO),
                'priority' => $request->input('priority', Task::PRIORITY_MEDIUM),
                'assignee_id' => $request->input('assignee_id'),
                'start_date' => $request->input('start_date'),
                'end_date' => $request->input('end_date'),
                'estimated_hours' => $request->input('estimated_hours'),
                'actual_hours' => $request->input('actual_hours'),
                'spent_hours' => $request->input('spent_hours'),
                'parent_id' => $parentId,
                'order' => (int) $request->input('order', 0),
                'dependencies_json' => $dependencies,
                'watchers' => $request->input('watchers', []),
                'tags' => $request->input('tags', []),
                'is_hidden' => $request->input('is_hidden') ?? false, // S0.62: sent empty is as not sent
                'visibility' => $request->input('visibility') ?? 'team',
                'client_approved' => $request->input('client_approved') ?? false,
                'ncr_id' => $request->input('ncr_id'),
                'created_by' => $user->id,
                'updated_by' => $user->id,
            ]);
            $task->save();

            // Add watchers if provided
            if ($request->filled('watchers')) {
                // Rows are written through the model: the relation would leave out the id the table requires.
                foreach (array_unique($request->input('watchers')) as $watcherId) {
                    TaskWatcher::query()->create(['task_id' => (string) $task->id, 'user_id' => $watcherId]);
                }
            }

            // Add dependencies if provided
            if ($request->filled('dependencies')) {
                $task->dependencies()->syncWithPivotValues($request->input('dependencies'), ['tenant_id' => (string) $task->tenant_id]);
            }

            // O-17 Gate 6: the creation audit row is part of the same transaction (was best-effort after commit).
            TaskCreationAuthority::audit($user, $task, 'api.tasks.store');

            DB::commit();

            $this->emitTaskCreatedPipeline($request, $task, (string) $user->id);

            return $this->zenaSuccessResponse(
                $task->load(['project', 'assignee', 'creator', 'tenant']),
                'Task created successfully',
                201
            );
        } catch (\Illuminate\Validation\ValidationException $e) {
            return $this->failResponse($e->errors(), 'Validation failed', 422);
        } catch (\Exception $e) {
            DB::rollBack();
            Log::error('Task store error: ' . $e->getMessage());

            return $this->error('Failed to create task', 500);
        }
    }

    /**
     * Display the specified resource.
     */
    public function show(Request $request, string $id): JsonResponse
    {
        $user = Auth::user();

        if (!$user) {
            return $this->error('Unauthorized', 401);
        }

        $tenantId = $this->tenantId($request);
        if ($tenantId === '') {
            return $this->error('Tenant context missing', 400);
        }

        $task = Task::with(['project', 'component', 'assignments.user', ...$this->visibleDependencies()])
            ->where('tenant_id', $tenantId)
            ->whereKey($id)
            ->first();

        // OWN-2026-024 S0.20: a task the user may not see is answered exactly like a missing one (VisibleTaskScope).
        if (!$task || !\App\Support\VisibleTaskScope::allowsFor($user, (string) $task->id)) {
            return $this->error('Task not found', 404);
        }

        return $this->zenaSuccessResponse($task);
    }

    public function escalateOverdue(Request $request, string $id): JsonResponse
    {
        $user = Auth::user();

        if (!$user) {
            return $this->error('Unauthorized', 401);
        }

        $tenantId = $this->tenantId($request);
        if ($tenantId === '') {
            return $this->error('Tenant context missing', 400);
        }

        $task = $this->taskForTenant($request, $id, ['assignee:id,name,email']);

        // OWN-2026-024 S0.21: a task the user may not see is answered exactly like a missing one (VisibleTaskScope).
        if (!$task || !\App\Support\VisibleTaskScope::allowsFor($user, (string) $task->id)) {
            return $this->error('Task not found', 404);
        }

        if (!$this->isInspectionNcrCapaTask($task)) {
            return $this->error('Task is not eligible for overdue CAPA escalation', 422, [
                'task_id' => (string) $task->id,
                'required_context_tag' => self::CAPA_CONTEXT_TAG,
            ]);
        }

        if ($this->hasTerminalStatus($task)) {
            return $this->error('Completed CAPA task cannot be escalated', 422, [
                'task_id' => (string) $task->id,
                'status' => (string) $task->status,
            ]);
        }

        if (!SiteTime::isPastDue($task->end_date)) {
            return $this->error('Task is not overdue for escalation', 422, [
                'task_id' => (string) $task->id,
                'overdue_basis' => 'end_date',
                'end_date' => $task->end_date?->toISOString(),
            ]);
        }

        if (!$task->assigned_to) {
            return $this->error('Overdue CAPA task has no assignee for escalation', 422, [
                'task_id' => (string) $task->id,
                'recipient_basis' => 'assigned_to',
            ]);
        }

        try {
            $result = DB::transaction(function () use ($task, $user): array {
                $notification = $this->createOverdueEscalationNotification($task, (string) $task->assigned_to);
                $eventRecord = $this->createOverdueEscalationEventRecord($task, $notification, (string) $user->id);

                return [
                    'notification' => $notification,
                    'event_record' => $eventRecord,
                ];
            });

            /** @var Notification $notification */
            $notification = $result['notification'];

            $this->auditLogger->log(
                $request,
                self::ESCALATION_ACTION,
                'task',
                (string) $task->id,
                200,
                (string) $task->project_id,
                (string) $task->tenant_id,
                (string) $user->id
            );

            return $this->zenaSuccessResponse([
                'task_id' => (string) $task->id,
                'notification_id' => (string) $notification->id,
                'event_record_id' => (string) $result['event_record']->id,
                'recipient_user_id' => (string) $task->assigned_to,
                'overdue_basis' => 'end_date',
                'context_tag' => self::CAPA_CONTEXT_TAG,
            ], 'Overdue CAPA escalation notification sent successfully');
        } catch (\Exception $e) {
            Log::error('Task overdue escalation error: ' . $e->getMessage());

            return $this->error('Failed to escalate overdue CAPA task', 500);
        }
    }

    /**
     * Update the specified resource in storage.
     */
    public function update(Request $request, string $id): JsonResponse
    {
        /** @var \App\Models\User|null $user */
        $user = Auth::user();

        if (!$user) {
            return $this->error('Unauthorized', 401);
        }

        $tenantId = $this->tenantId($request);
        if ($tenantId === '') {
            return $this->error('Tenant context missing', 400);
        }

        $task = Task::query()
            ->where('tenant_id', $tenantId)
            ->whereKey($id)
            ->first();

        // OWN-2026-024 S0.21: a task the user may not see is answered exactly like a missing one (VisibleTaskScope).
        if (!$task || !\App\Support\VisibleTaskScope::allowsFor($user, (string) $task->id)) {
            return $this->error('Task not found', 404);
        }

        // UAT-RECOVERY-04 (S4): object-level authorization (assignee / project PM / full task authority).
        if (!$user->can('update', $task)) {
            return $this->error('Forbidden', 403);
        }

        $validator = Validator::make($request->all(), [
            'name' => 'sometimes|required|string|max:255',
            'description' => 'nullable|string',
            // Chấp nhận cả bộ canonical (VALID_STATUSES) lẫn alias cũ todo/done
            'status' => ['sometimes', 'required', Rule::in(array_unique(array_merge(Task::VALID_STATUSES, ['todo', 'done'])))],
            'priority' => 'sometimes|required|in:low,medium,high,urgent',
            'start_date' => 'nullable|date',
            'end_date' => 'nullable|date|after_or_equal:start_date',
            'progress_percent' => 'nullable|integer|min:0|max:100',
            'estimated_hours' => 'nullable|numeric|min:0',
            'actual_hours' => 'nullable|numeric|min:0',
            'dependencies' => 'nullable|array',
            // OWN-2026-024 S0.21: a dependency the user may not see fails this rule exactly like a missing one.
            'dependencies.*' => ['bail', 'string', \App\Support\VisibleTaskScope::existsRule($user)],
        ]);

        if ($validator->fails()) {
            return $this->error('Validation failed', 422, $validator->errors());
        }

        try {
            $updateData = $request->only([
                'name', 'description', 'status', 'priority', 'start_date', 'end_date',
                'progress_percent', 'estimated_hours', 'actual_hours', 'dependencies',
            ]);
            $waitsFor = null;
            if (array_key_exists('dependencies', $updateData)) {
                $waitsFor = TaskDependencyList::stored($updateData['dependencies'] ?? []);
                unset($updateData['dependencies']);
                if (in_array((string) $task->id, $waitsFor, true)) {
                    return $this->error('Task cannot depend on itself', 400);
                }
                // OWN-2026-024 S0.62: as at creation. A hidden parent is not told: its id already failed like a missing one.
                if (in_array((string) $task->getAttribute('parent_id'), $waitsFor, true)) {
                    return $this->error('Task cannot depend on its parent task', 400);
                }
                if (TaskDependencyList::closesLoop($user, (string) $task->id, $waitsFor)) {
                    return $this->error('Updating dependencies would create a circular dependency', 400);
                }
            }

            \App\Support\TaskAudit::change((string) $user->id, (string) $task->id, 'api.tasks.update', static function () use ($task, $updateData, $user, $waitsFor): void {
                if ($waitsFor !== null) {
                    $updateData['dependencies_json'] = TaskDependencyList::withUnseen($user, (string) $task->id, $waitsFor);
                    $task->dependencies()->syncWithPivotValues($updateData['dependencies_json'], ['tenant_id' => (string) $task->tenant_id]);
                }
                $task->update($updateData);
            });

            return $this->zenaSuccessResponse(
                $task->load(['project', 'component', 'assignments.user']),
                'Task updated successfully'
            );
        } catch (\Exception $e) {
            return $this->error('Failed to update task: ' . $e->getMessage(), 500);
        }
    }

    /**
     * Remove the specified resource from storage.
     */
    public function destroy(Request $request, string $id): JsonResponse
    {
        /** @var \App\Models\User|null $user */
        $user = Auth::user();

        if (!$user) {
            return $this->error('Unauthorized', 401);
        }

        $tenantId = $this->tenantId($request);
        if ($tenantId === '') {
            return $this->error('Tenant context missing', 400);
        }

        $task = Task::query()
            ->where('tenant_id', $tenantId)
            ->whereKey($id)
            ->first();

        // OWN-2026-024 S0.12: a task the user may not see is answered exactly like a missing one (VisibleTaskScope).
        if (!$task || !\App\Support\VisibleTaskScope::allowsFor($user, (string) $task->id)) {
            return $this->error('Task not found', 404);
        }

        if (!$user->can('delete', $task)) {
            return $this->error('Forbidden', 403);
        }

        try {
            \App\Support\TaskAudit::change((string) $user->id, (string) $task->id, 'api.tasks.destroy', static fn (): ?bool => $task->delete());

            return $this->zenaSuccessResponse(null, 'Task deleted successfully');
        } catch (\Exception $e) {
            return $this->error('Failed to delete task: ' . $e->getMessage(), 500);
        }
    }

    /**
     * Update task status.
     */
    public function updateStatus(Request $request, string $id): JsonResponse
    {
        /** @var \App\Models\User|null $user */
        $user = Auth::user();

        if (!$user) {
            return $this->error('Unauthorized', 401);
        }

        $tenantId = $this->tenantId($request);
        if ($tenantId === '') {
            return $this->error('Tenant context missing', 400);
        }

        $validator = Validator::make($request->all(), [
            'status' => 'required|in:todo,in_progress,done,pending',
        ]);

        if ($validator->fails()) {
            return $this->error('Validation failed', 422, $validator->errors());
        }

        $task = Task::query()
            ->where('tenant_id', $tenantId)
            ->whereKey($id)
            ->first();

        // OWN-2026-024 S0.21: a task the user may not see is answered exactly like a missing one (VisibleTaskScope).
        if (!$task || !\App\Support\VisibleTaskScope::allowsFor($user, (string) $task->id)) {
            return $this->error('Task not found', 404);
        }

        if (!$user->can('update', $task)) {
            return $this->error('Forbidden', 403);
        }

        try {
            \App\Support\TaskAudit::change((string) $user->id, (string) $task->id, 'api.tasks.status', static fn (): bool => $task->update(['status' => $request->input('status')]));

            return $this->zenaSuccessResponse(
                $task->load(['project', 'component', 'assignments.user']),
                'Task status updated successfully'
            );
        } catch (\Exception $e) {
            return $this->error('Failed to update task status: ' . $e->getMessage(), 500);
        }
    }

    /**
     * Get task dependencies.
     */
    public function getDependencies(Request $request, string $id): JsonResponse
    {
        $user = Auth::user();

        if (!$user) {
            return $this->error('Unauthorized', 401);
        }

        $tenantId = $this->tenantId($request);
        if ($tenantId === '') {
            return $this->error('Tenant context missing', 400);
        }

        $task = Task::with($this->visibleDependencies())
            ->where('tenant_id', $tenantId)
            ->whereKey($id)
            ->first();

        // OWN-2026-024 S0.16: a task the user may not see is answered exactly like a missing one (VisibleTaskScope).
        if (!$task || !\App\Support\VisibleTaskScope::allowsFor($user, (string) $task->id)) {
            return $this->error('Task not found', 404);
        }

        return $this->zenaSuccessResponse($task->dependencies);
    }

    /**
     * Assign user to task.
     */
    public function assignUser(Request $request, string $id): JsonResponse
    {
        try {
            /** @var \App\Models\User|null $user */
            $user = Auth::user();

            if (!$user) {
                return $this->error('Unauthorized', 401);
            }

            $tenantId = $this->tenantId($request);
            if ($tenantId === '') {
                return $this->error('Tenant context missing', 400);
            }

            $request->validate([
                'user_id' => ['required', 'string', 'exists:users,id'],
                'role' => ['nullable', 'string', 'in:assignee,reviewer,watcher'],
                'assigned_hours' => ['nullable', 'numeric', 'min:0'],
                'notes' => ['nullable', 'string', 'max:1000'],
            ]);

            $task = Task::query()
                ->where('tenant_id', $tenantId)
                ->whereKey($id)
                ->first();

            if (!$task) {
                return $this->error('Task not found', 404);
            }

            // UAT-RECOVERY-04b (O-13): same object-level boundary as every other task mutation.
            if (!$user->can('assign', $task)) {
                return $this->error('Forbidden', 403);
            }

            // Check if user is already assigned
            if ($task->assignee_id === $request->input('user_id')) {
                return $this->error('User is already assigned to this task', 400);
            }

            $task->update([
                'assignee_id' => $request->input('user_id'),
                'updated_by' => $user->id,
            ]);

            return $this->zenaSuccessResponse($task->load(['assignee', 'project']), 'User assigned to task successfully');
        } catch (\Illuminate\Validation\ValidationException $e) {
            return $this->failResponse($e->errors(), 'Validation failed', 422);
        } catch (\Exception $e) {
            Log::error('Task assign user error: ' . $e->getMessage());

            return $this->error('Failed to assign user to task', 500);
        }
    }

    /**
     * Assign task to team.
     */
    public function assignTeam(Request $request, string $id): JsonResponse
    {
        try {
            $user = Auth::user();

            if (!$user) {
                return $this->error('Unauthorized', 401);
            }

            $tenantId = $this->tenantId($request);
            if ($tenantId === '') {
                return $this->error('Tenant context missing', 400);
            }

            $request->validate([
                'team_id' => ['required', 'string', 'exists:teams,id'],
                'role' => ['nullable', 'string', 'in:assignee,reviewer,watcher'],
                'assigned_hours' => ['nullable', 'numeric', 'min:0'],
                'notes' => ['nullable', 'string', 'max:1000'],
            ]);

            $task = Task::query()
                ->where('tenant_id', $tenantId)
                ->whereKey($id)
                ->first();

            if (!$task) {
                return $this->error('Task not found', 404);
            }

            // Check if team is already assigned
            $existingAssignment = TaskAssignment::where('task_id', $id)
                ->where('team_id', $request->input('team_id'))
                ->where('assignment_type', TaskAssignment::TYPE_TEAM)
                ->first();

            if ($existingAssignment) {
                return $this->error('Team is already assigned to this task', 400);
            }

            $assignment = TaskAssignment::create([
                'task_id' => $id,
                'team_id' => $request->input('team_id'),
                'assignment_type' => TaskAssignment::TYPE_TEAM,
                'role' => $request->input('role', TaskAssignment::ROLE_ASSIGNEE),
                'assigned_hours' => $request->input('assigned_hours'),
                'status' => TaskAssignment::STATUS_ASSIGNED,
                'assigned_at' => now(),
                'notes' => $request->input('notes'),
                'created_by' => $user->id,
            ]);

            return $this->zenaSuccessResponse($assignment->load(['team', 'task']), 'Team assigned to task successfully');
        } catch (\Illuminate\Validation\ValidationException $e) {
            return $this->failResponse($e->errors(), 'Validation failed', 422);
        } catch (\Exception $e) {
            Log::error('Task assign team error: ' . $e->getMessage());

            return $this->error('Failed to assign team to task', 500);
        }
    }

    /**
     * Update task dependencies.
     */
    public function updateDependencies(Request $request, string $id): JsonResponse
    {
        try {
            $user = Auth::user();

            if (!$user) {
                return $this->error('Unauthorized', 401);
            }

            $tenantId = $this->tenantId($request);
            if ($tenantId === '') {
                return $this->error('Tenant context missing', 400);
            }

            $request->validate([
                'dependencies' => ['required', 'array'],
                'dependencies.*' => ['string', 'exists:tasks,id'],
            ]);

            $task = Task::query()
                ->where('tenant_id', $tenantId)
                ->whereKey($id)
                ->first();
            if (!$task) {
                return $this->error('Task not found', 404);
            }
            $dependencies = $request->input('dependencies', []);

            foreach ($dependencies as $depId) {
                $dependencyTask = Task::query()
                    ->where('tenant_id', $tenantId)
                    ->whereKey($depId)
                    ->first();
                if (!$dependencyTask) {
                    return $this->error('Task not found', 404);
                }
            }

            // Check for circular dependencies
            foreach ($dependencies as $depId) {
                if ($depId === $task->id) {
                    return $this->error('Task cannot depend on itself', 400);
                }

                if ($task->hasCircularDependency($depId)) {
                    return $this->error('Circular dependency detected', 400);
                }
            }

            $task->dependencies()->sync($dependencies);
            $task->update(['updated_by' => $user->id]);

            return $this->zenaSuccessResponse($task->load(['dependencies']), 'Task dependencies updated successfully');
        } catch (\Illuminate\Validation\ValidationException $e) {
            return $this->failResponse($e->errors(), 'Validation failed', 422);
        } catch (\Exception $e) {
            Log::error('Task update dependencies error: ' . $e->getMessage());

            return $this->error('Failed to update task dependencies', 500);
        }
    }

    /**
     * Get task watchers.
     */
    public function getWatchers(Request $request, string $id): JsonResponse
    {
        try {
            $user = Auth::user();

            if (!$user) {
                return $this->error('Unauthorized', 401);
            }

            $tenantId = $this->tenantId($request);
            if ($tenantId === '') {
                return $this->error('Tenant context missing', 400);
            }

            $task = Task::query()
                ->where('tenant_id', $tenantId)
                ->whereKey($id)
                ->first();
            if (!$task) {
                return $this->error('Task not found', 404);
            }
            $watchers = $task->watchers()->select('id', 'name', 'email')->get();

            return $this->zenaSuccessResponse($watchers, 'Task watchers retrieved successfully');
        } catch (\Exception $e) {
            Log::error('Task get watchers error: ' . $e->getMessage());

            return $this->error('Failed to retrieve task watchers', 500);
        }
    }

    /**
     * Add watcher to task.
     */
    public function addWatcher(Request $request, string $id): JsonResponse
    {
        try {
            $user = Auth::user();

            if (!$user) {
                return $this->error('Unauthorized', 401);
            }

            $tenantId = $this->tenantId($request);
            if ($tenantId === '') {
                return $this->error('Tenant context missing', 400);
            }

            $request->validate([
                'user_id' => ['required', 'string', 'exists:users,id'],
            ]);

            $task = Task::query()
                ->where('tenant_id', $tenantId)
                ->whereKey($id)
                ->first();
            if (!$task) {
                return $this->error('Task not found', 404);
            }
            $userId = $request->input('user_id');

            if ($task->addWatcher($userId)) {
                $task->update(['updated_by' => $user->id]);

                return $this->zenaSuccessResponse($task->load(['watchers']), 'Watcher added to task successfully');
            } else {
                return $this->error('User is already watching this task', 400);
            }
        } catch (\Illuminate\Validation\ValidationException $e) {
            return $this->failResponse($e->errors(), 'Validation failed', 422);
        } catch (\Exception $e) {
            Log::error('Task add watcher error: ' . $e->getMessage());

            return $this->error('Failed to add watcher to task', 500);
        }
    }

    /**
     * Remove watcher from task.
     */
    public function removeWatcher(Request $request, string $id): JsonResponse
    {
        try {
            $user = Auth::user();

            if (!$user) {
                return $this->error('Unauthorized', 401);
            }

            $tenantId = $this->tenantId($request);
            if ($tenantId === '') {
                return $this->error('Tenant context missing', 400);
            }

            $request->validate([
                'user_id' => ['required', 'string', 'exists:users,id'],
            ]);

            $task = Task::query()
                ->where('tenant_id', $tenantId)
                ->whereKey($id)
                ->first();
            if (!$task) {
                return $this->error('Task not found', 404);
            }
            $userId = $request->input('user_id');

            if ($task->removeWatcher($userId)) {
                $task->update(['updated_by' => $user->id]);

                return $this->zenaSuccessResponse($task->load(['watchers']), 'Watcher removed from task successfully');
            } else {
                return $this->error('User is not watching this task', 400);
            }
        } catch (\Illuminate\Validation\ValidationException $e) {
            return $this->failResponse($e->errors(), 'Validation failed', 422);
        } catch (\Exception $e) {
            Log::error('Task remove watcher error: ' . $e->getMessage());

            return $this->error('Failed to remove watcher from task', 500);
        }
    }

    /**
     * Get task statistics.
     */
    public function statistics(Request $request): JsonResponse
    {
        try {
            /** @var \App\Models\User|null $user */
            $user = Auth::user();

            if (!$user) {
                return $this->error('Unauthorized', 401);
            }

            $query = Task::query();

            // Apply tenant filter
            if ($user->tenant_id) {
                $query->forTenant($user->tenant_id);
            }

            // Apply project filter if provided
            if ($request->filled('project_id')) {
                $query->byProject($request->input('project_id'));
            }

            $stats = [
                'total' => $query->count(),
                'by_status' => $query->selectRaw('status, COUNT(*) as count')
                    ->groupBy('status')
                    ->pluck('count', 'status'),
                'by_priority' => $query->selectRaw('priority, COUNT(*) as count')
                    ->groupBy('priority')
                    ->pluck('count', 'priority'),
                'overdue' => $query->overdue()->count(),
                'due_soon' => $query->dueSoon()->count(),
                'completed_this_week' => $query->where('status', Task::STATUS_DONE)
                    ->where('updated_at', '>=', now()->subWeek())
                    ->count(),
                'avg_completion_time' => $query->where('status', Task::STATUS_DONE)
                    ->whereNotNull('start_date')
                    ->whereNotNull('end_date')
                    ->selectRaw('AVG(DATEDIFF(end_date, start_date)) as avg_days')
                    ->value('avg_days'),
            ];

            return $this->zenaSuccessResponse($stats, 'Task statistics retrieved successfully');
        } catch (\Exception $e) {
            Log::error('Task statistics error: ' . $e->getMessage());

            return $this->error('Failed to retrieve task statistics', 500);
        }
    }

    /**
     * Add task dependency.
     */
    public function addDependency(Request $request, string $id): JsonResponse
    {
        try {
            /** @var \App\Models\User|null $user */
            $user = Auth::user();

            if (!$user) {
                return $this->error('Unauthorized', 401);
            }

            $tenantId = $this->tenantId($request);
            if ($tenantId === '') {
                return $this->error('Tenant context missing', 400);
            }

            $task = Task::query()
                ->where('tenant_id', $tenantId)
                ->whereKey($id)
                ->first();
            // OWN-2026-024 S0.16: a task the user may not see is answered exactly like a missing one (VisibleTaskScope).
            // Checked before the body, so another company's task stays 404 whatever the body names.
            if (!$task || !\App\Support\VisibleTaskScope::allowsFor($user, (string) $task->id)) {
                return $this->error('Task not found', 404);
            }

            $request->validate([
                // OWN-2026-024 S0.16: a dependency the user may not see fails this rule exactly like a missing one.
                'dependency_id' => ['required', 'string', \App\Support\VisibleTaskScope::existsRule($user)],
            ]);

            // UAT-RECOVERY-04b (O-13): same object-level boundary as every other task mutation.
            if (!$user->can('update', $task)) {
                return $this->error('Forbidden', 403);
            }
            $dependencyId = $request->input('dependency_id');

            $dependencyTask = Task::query()
                ->where('tenant_id', $tenantId)
                ->whereKey((string) $dependencyId)
                ->first();
            if (!$dependencyTask) {
                return $this->error('Task not found', 404);
            }

            // Check for self-dependency
            if ($dependencyId === $id) {
                return $this->error('Task cannot depend on itself', 400);
            }
            // OWN-2026-024 S0.62: as at creation.
            if ((string) $dependencyTask->id === (string) $task->getAttribute('parent_id')) {
                return $this->error('Task cannot depend on its parent task', 400);
            }

            // Check for circular dependency
            if ($task->hasCircularDependency($dependencyId)) {
                return $this->error('Circular dependency detected', 400);
            }

            if (\App\Support\TaskAudit::change((string) $user->id, (string) $task->id, 'api.tasks.dependency.add', static fn (): bool => $task->addDependency($dependencyId) && $task->update(['updated_by' => $user->id]))) {
                return $this->zenaSuccessResponse(
                    $task->load($this->visibleDependencies()),
                    'Dependency added successfully'
                );
            } else {
                return $this->error('Dependency already exists', 400);
            }
        } catch (\Illuminate\Validation\ValidationException $e) {
            return $this->failResponse($e->errors(), 'Validation failed', 422);
        } catch (\Exception $e) {
            Log::error('Task add dependency error: ' . $e->getMessage());

            return $this->error('Failed to add dependency', 500);
        }
    }

    /**
     * Remove task dependency.
     */
    public function removeDependency(Request $request, string $id): JsonResponse
    {
        try {
            /** @var \App\Models\User|null $user */
            $user = Auth::user();

            if (!$user) {
                return $this->error('Unauthorized', 401);
            }

            $tenantId = $this->tenantId($request);
            if ($tenantId === '') {
                return $this->error('Tenant context missing', 400);
            }

            $task = Task::query()
                ->where('tenant_id', $tenantId)
                ->whereKey($id)
                ->first();
            // OWN-2026-024 S0.13: a task the user may not see is answered exactly like a missing one (VisibleTaskScope).
            // S0.27: checked before the body, as in addDependency.
            if (!$task || !\App\Support\VisibleTaskScope::allowsFor($user, (string) $task->id)) {
                return $this->error('Task not found', 404);
            }

            $request->validate([
                // OWN-2026-024 S0.27: a dependency the user may not see fails this rule exactly like a missing one.
                'dependency_id' => ['required', 'string', \App\Support\VisibleTaskScope::existsRule($user)],
            ]);

            // UAT-RECOVERY-04b (O-13): same object-level boundary as every other task mutation.
            if (!$user->can('update', $task)) {
                return $this->error('Forbidden', 403);
            }
            $dependencyId = $request->input('dependency_id') ?? $request->route('dependencyId');

            $dependencyTask = Task::query()
                ->where('tenant_id', $tenantId)
                ->whereKey((string) $dependencyId)
                ->first();
            if (!$dependencyTask) {
                return $this->error('Task not found', 404);
            }

            if (\App\Support\TaskAudit::change((string) $user->id, (string) $task->id, 'api.tasks.dependency.remove', static fn (): bool => $task->removeDependency($dependencyId) && $task->update(['updated_by' => $user->id]))) {
                return $this->zenaSuccessResponse(
                    $task->load($this->visibleDependencies()),
                    'Dependency removed successfully'
                );
            } else {
                return $this->error('Dependency not found', 400);
            }
        } catch (\Illuminate\Validation\ValidationException $e) {
            return $this->failResponse($e->errors(), 'Validation failed', 422);
        } catch (\Exception $e) {
            Log::error('Task remove dependency error: ' . $e->getMessage());

            return $this->error('Failed to remove dependency', 500);
        }
    }
}
