<?php

namespace App\Services;

use App\Models\Project;
use App\Models\Task;
use App\Models\User;
use App\Support\Rbac\RbacProtection;
use App\Support\TaskCreationAuthority;
use Carbon\Carbon;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\DeadlockException;
use Illuminate\Database\DetectsConcurrencyErrors;
use Illuminate\Database\DetectsLostConnections;
use Illuminate\Database\QueryException;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;

/**
 * Bulk Operations Service.
 *
 * Handles bulk operations for users, projects, tasks, and documents
 */
class BulkOperationsService
{
    use DetectsConcurrencyErrors;
    use DetectsLostConnections;

    private SecureAuditService $auditService;

    private int $batchSize;

    private int $maxOperations;

    /**
     * OWN-2026-024 BLK-1: what a bulk row may write. Identity, authority and ownership columns (id, tenant_id, role, status on
     * create, email_verified_at, oidc_*, saml_*, ...) are never taken from input.
     */
    private const USER_CREATE_FIELDS = ['name', 'email', 'password', 'phone', 'first_name', 'last_name', 'department', 'job_title'];

    /** No email, password, tenant, role or SSO binding: those have their own audited paths. */
    private const USER_UPDATE_FIELDS = ['name', 'first_name', 'last_name', 'phone', 'department', 'job_title', 'status', 'is_active'];

    private const PROJECT_CREATE_FIELDS = ['name', 'code', 'description', 'start_date', 'end_date', 'status', 'priority', 'budget_total', 'budget'];

    private const PROJECT_UPDATE_FORBIDDEN_FIELDS = ['id', 'tenant_id', 'created_by'];

    public function __construct(SecureAuditService $auditService)
    {
        $this->auditService = $auditService;
        $this->batchSize = config('bulk.batch_size', 100);
        $this->maxOperations = config('bulk.max_operations', 1000);
    }

    /*
    |--------------------------------------------------------------------------
    | User Bulk Operations
    |--------------------------------------------------------------------------
    */

    /**
     * Bulk create users.
     */
    public function bulkCreateUsers(array $userData, string $tenantId = null): array
    {
        $totalOperations = count($userData);
        $this->validateBulkOperation($totalOperations, 'create_users');
        [, $tenantId] = $this->actingCompany($tenantId);

        $results = [
            'success' => 0,
            'failed' => 0,
            'created' => 0,
            'errors' => [],
            'created_users' => [],
            'results' => [],
        ];

        $fatalError = false;
        $fatalException = null;

        try {
            DB::beginTransaction();

            foreach (array_chunk($userData, $this->batchSize, true) as $batch) {
                foreach ($batch as $index => $data) {
                    try {
                        $rules = [
                            'name' => ['required', 'string'],
                            'email' => ['required', 'email'],
                            'password' => ['required', 'string', 'min:6'],
                        ];

                        $this->assertRowTenant($data, $tenantId);

                        $validation = Validator::make($data, $rules);

                        if ($validation->fails()) {
                            throw new \Exception('Validation failed: ' . $validation->errors()->first());
                        }

                        $user = $this->createUser($data, $tenantId);
                        $results['created_users'][] = $user->id;
                        $results['success']++;

                        // Log creation
                        $this->auditService->logAction(
                            userId: Auth::guard('api')->id() ?? 'system',
                            action: 'bulk_user_create',
                            entityType: 'User',
                            entityId: $user->id,
                            newData: Arr::except(Arr::only($data, self::USER_CREATE_FIELDS), ['password'])
                        );
                    } catch (\Exception $e) {
                        $this->failWholeRequestIfTransactionLost($e);
                        $results['failed']++;
                        $results['errors'][] = [
                            'index' => $index,
                            'data' => $data,
                            'error' => $e->getMessage(),
                        ];

                        if ($e instanceof QueryException) {
                            $fatalError = true;
                            $fatalException = $e;
                            break 2;
                        }
                    }
                }
            }

            if ($fatalError) {
                DB::rollBack();
                $results['created_users'] = [];
                $results['created'] = 0;
                $results['failed'] = $totalOperations;
                $results['success'] = 0;
                $results['results'] = [];

                return $results;
            }

            DB::commit();

            Log::info('Bulk user creation completed', [
                'total' => $totalOperations,
                'success' => $results['success'],
                'failed' => $results['failed'],
            ]);

            $results['created'] = count($results['created_users']);
            $results['failed'] = max($results['failed'], count($results['errors']));
            $results['results'] = $results['created_users'];
        } catch (\Exception $e) {
            $this->rollBackQuietlyIfConnectionLost();

            throw new \Exception('Bulk user creation failed: ' . $e->getMessage());
        }

        return $results;
    }

    /**
     * Bulk update users.
     */
    public function bulkUpdateUsers(array $updates): array
    {
        $this->validateBulkOperation(count($updates), 'update_users');
        [$actor, $tenantId] = $this->actingCompany();

        $results = [
            'success' => 0,
            'failed' => 0,
            'errors' => [],
            'updated_users' => [],
        ];

        try {
            DB::beginTransaction();

            foreach (array_chunk($updates, $this->batchSize) as $batch) {
                foreach ($batch as $index => $update) {
                    try {
                        // A foreign user is a missing user.
                        $user = User::query()->where('tenant_id', $tenantId)->whereKey((string) $update['id'])->firstOrFail();
                        $oldData = $user->toArray();

                        $data = $update['data'];
                        $refused = array_diff(array_keys($data), self::USER_UPDATE_FIELDS);
                        if ($refused !== []) {
                            throw new \InvalidArgumentException('Fields not allowed in a bulk update: ' . implode(', ', $refused));
                        }
                        $locks = (array_key_exists('is_active', $data) && !filter_var($data['is_active'], FILTER_VALIDATE_BOOLEAN))
                            || (array_key_exists('status', $data) && $data['status'] !== 'active');
                        $this->assertMayChangeAccount($actor, $user, $locks);

                        $user->forceFill($data);
                        $user->save();
                        $results['updated_users'][] = $user;
                        $results['success']++;

                        // Log update
                        $this->auditService->logAction(
                            userId: Auth::guard('api')->id() ?? 'system',
                            action: 'bulk_user_update',
                            entityType: 'User',
                            entityId: $user->id,
                            oldData: $oldData,
                            newData: $update['data']
                        );
                    } catch (\Exception $e) {
                        $this->failWholeRequestIfTransactionLost($e);
                        $results['failed']++;
                        $results['errors'][] = [
                            'index' => $index,
                            'update' => $update,
                            'error' => $e->getMessage(),
                        ];
                    }
                }
            }

            DB::commit();

            Log::info('Bulk user update completed', [
                'total' => count($updates),
                'success' => $results['success'],
                'failed' => $results['failed'],
            ]);
        } catch (\Exception $e) {
            $this->rollBackQuietlyIfConnectionLost();

            throw new \Exception('Bulk user update failed: ' . $e->getMessage());
        }

        return $results;
    }

    /**
     * Bulk delete users.
     */
    public function bulkDeleteUsers(array $userIds): array
    {
        $this->validateBulkOperation(count($userIds), 'delete_users');
        [$actor, $tenantId] = $this->actingCompany();

        $results = [
            'success' => 0,
            'failed' => 0,
            'errors' => [],
            'deleted_users' => [],
        ];

        try {
            DB::beginTransaction();

            foreach (array_chunk($userIds, $this->batchSize) as $batch) {
                // Read fresh and inside the company (a cache keyed by ids alone could hand over another company's rows).
                $query = User::query()->where('tenant_id', $tenantId);
                $query->whereIn('id', $batch);
                /** @var \Illuminate\Database\Eloquent\Collection<int, User> $users */
                $users = $query->get();

                foreach ($users as $user) {
                    try {
                        $this->assertMayChangeAccount($actor, $user, true);
                        $oldData = $user->toArray();
                        $user->delete();

                        $results['deleted_users'][] = $user->id;
                        $results['success']++;

                        // Log deletion
                        $this->auditService->logAction(
                            userId: Auth::guard('api')->id() ?? 'system',
                            action: 'bulk_user_delete',
                            entityType: 'User',
                            entityId: $user->id,
                            oldData: $oldData
                        );
                    } catch (\Exception $e) {
                        $this->failWholeRequestIfTransactionLost($e);
                        $results['failed']++;
                        $results['errors'][] = [
                            'user_id' => $user->id,
                            'error' => $e->getMessage(),
                        ];
                    }
                }
            }

            DB::commit();

            Log::info('Bulk user deletion completed', [
                'total' => count($userIds),
                'success' => $results['success'],
                'failed' => $results['failed'],
            ]);
        } catch (\Exception $e) {
            $this->rollBackQuietlyIfConnectionLost();

            throw new \Exception('Bulk user deletion failed: ' . $e->getMessage());
        }

        return $results;
    }

    /*
    |--------------------------------------------------------------------------
    | Project Bulk Operations
    |--------------------------------------------------------------------------
    */

    /**
     * Bulk create projects.
     */
    public function bulkCreateProjects(array $projectData, string $tenantId = null): array
    {
        $this->validateBulkOperation(count($projectData), 'create_projects');
        [$actor, $tenantId] = $this->actingCompany($tenantId);

        $results = [
            'success' => 0,
            'failed' => 0,
            'created' => 0,
            'errors' => [],
            'created_projects' => [],
        ];

        try {
            DB::beginTransaction();

            foreach (array_chunk($projectData, $this->batchSize, true) as $batch) {
                foreach ($batch as $index => $data) {
                    try {
                        // OWN-2026-024 L-1 (mirrors F-4): a bulk create is a project creation, so it needs the same canonical,
                        // revocable project.create as the single create endpoint; auth.bulk.manage alone only opens the route.
                        if (!$actor->hasPermission('project.create')) {
                            throw new \RuntimeException('Forbidden: project.create required');
                        }
                        $this->assertRowTenant($data, $tenantId);
                        $project = $this->createProject($data, $tenantId, $actor);
                        $results['created_projects'][] = $project->id;
                        $results['success']++;

                        // Log creation
                        $this->auditService->logAction(
                            userId: Auth::guard('api')->id() ?? 'system',
                            action: 'bulk_project_create',
                            entityType: 'Project',
                            entityId: $project->id,
                            newData: $data
                        );
                    } catch (\Exception $e) {
                        $this->failWholeRequestIfTransactionLost($e);
                        $results['failed']++;
                        $results['errors'][] = [
                            'index' => $index,
                            'data' => $data,
                            'error' => $e->getMessage(),
                        ];
                    }
                }
            }

            DB::commit();

            $results['created'] = count($results['created_projects']);
            $results['failed'] = max($results['failed'], count($results['errors']));
        } catch (\Exception $e) {
            $this->rollBackQuietlyIfConnectionLost();

            throw new \Exception('Bulk project creation failed: ' . $e->getMessage());
        }

        return $results;
    }

    /**
     * Bulk update projects.
     */
    public function bulkUpdateProjects(array $updates): array
    {
        $this->validateBulkOperation(count($updates), 'update_projects');
        [, $tenantId] = $this->actingCompany();

        $results = [
            'success' => 0,
            'failed' => 0,
            'errors' => [],
            'updated_projects' => [],
        ];

        try {
            DB::beginTransaction();

            foreach (array_chunk($updates, $this->batchSize) as $batch) {
                foreach ($batch as $index => $update) {
                    try {
                        $project = Project::query()->where('tenant_id', $tenantId)->whereKey((string) $update['id'])->firstOrFail();
                        $oldData = $project->toArray();

                        // UAT-RECOVERY-04b (O-11): pm_id is PM authority; bulk edits obey the same rule as the project update endpoint.
                        // OWN-2026-024 B-1: `manager_id` is a model alias that writes pm_id (Project::setManagerIdAttribute), so it is
                        // the same PM change and goes through the same rule; it is normalised to pm_id before the write.
                        $actor = Auth::user() ?? Auth::guard('api')->user();
                        // OWN-2026-024 F-4: a bulk edit is a project edit, so it needs the same canonical, revocable project.update
                        // as the single project update endpoint (auth.bulk.manage alone only opens the bulk route).
                        if (!$actor instanceof \App\Models\User || !$actor->hasPermission('project.update')) {
                            throw new \RuntimeException('Forbidden: project.update required');
                        }
                        // OWN-2026-024 S0.29 ("Giới hạn sửa"): as the single update; a project the actor may not see is missing.
                        $data = \App\Support\ProjectPmAssignment::editable($actor, $project, $this->normalisedProjectPm($update['data'] ?? []));
                        if ($data === null) {
                            throw (new \Illuminate\Database\Eloquent\ModelNotFoundException())->setModel(Project::class);
                        }

                        // OWN-2026-024 BLK-1: a project never changes company or creator through a bulk edit.
                        $refused = array_intersect(array_keys($update['data'] ?? []), self::PROJECT_UPDATE_FORBIDDEN_FIELDS);
                        if ($refused !== []) {
                            throw new \InvalidArgumentException('Fields not allowed in a bulk update: ' . implode(', ', $refused));
                        }

                        if (array_key_exists('pm_id', $data) && !\App\Support\ProjectPmAssignment::allows($actor, $project, $data['pm_id'])) {
                            throw new \RuntimeException('Forbidden: pm_id change not permitted');
                        }

                        $oldPm = $project->getAttribute('pm_id') === null ? null : (string) $project->getAttribute('pm_id');
                        // One savepoint per row: if the PM audit cannot be written, the row's change is undone with it.
                        DB::transaction(function () use ($project, $data, $actor, $oldPm): void {
                            $before = $project->getAttributes();
                            $project->update($data);
                            \App\Support\ProjectAudit::updated((string) $actor->id, $project, $before, 'bulk.project.update');
                            \App\Support\ProjectPmAssignment::audit($actor, $project, $oldPm, $project->getAttribute('pm_id') === null ? null : (string) $project->getAttribute('pm_id'), 'bulk.project.update');
                        });
                        $results['updated_projects'][] = \App\Support\DashboardProjectScope::allowsFor($actor, (string) $project->id)
                            ? $project
                            : ['id' => (string) $project->id, 'pm_id' => $project->getAttribute('pm_id')];
                        $results['success']++;

                        // Log update
                        $this->auditService->logAction(
                            userId: Auth::guard('api')->id() ?? 'system',
                            action: 'bulk_project_update',
                            entityType: 'Project',
                            entityId: $project->id,
                            oldData: $oldData,
                            newData: $update['data']
                        );
                    } catch (\Exception $e) {
                        $this->failWholeRequestIfTransactionLost($e);
                        $results['failed']++;
                        $results['errors'][] = [
                            'index' => $index,
                            'update' => $update,
                            'error' => $e->getMessage(),
                        ];
                    }
                }
            }

            DB::commit();
        } catch (\Exception $e) {
            $this->rollBackQuietlyIfConnectionLost();

            throw new \Exception('Bulk project update failed: ' . $e->getMessage());
        }

        return $results;
    }

    /*
    |--------------------------------------------------------------------------
    | Task Bulk Operations
    |--------------------------------------------------------------------------
    */

    /**
     * Bulk create tasks.
     */
    public function bulkCreateTasks(array $taskData, string $projectId = null, string $tenantId = null): array
    {
        $this->validateBulkOperation(count($taskData), 'create_tasks');

        // CB-3: the tenant is the authenticated actor's, never a caller-supplied value. A conflicting tenant id is refused.
        $actor = Auth::user();
        if (!$actor instanceof User) {
            throw new AuthorizationException('Authentication required for bulk task creation.');
        }
        $actorTenantId = (string) $actor->tenant_id;
        if ($tenantId !== null && $tenantId !== '' && $tenantId !== $actorTenantId) {
            throw new \InvalidArgumentException('tenant_id does not match the authenticated tenant.');
        }

        $results = [
            'success' => 0,
            'failed' => 0,
            'created' => 0,
            'errors' => [],
            'created_tasks' => [],
        ];

        /** @var array<string, Project|null> $projects */
        $projects = [];

        try {
            DB::beginTransaction();

            foreach (array_chunk($taskData, $this->batchSize, true) as $batch) {
                foreach ($batch as $index => $data) {
                    try {
                        $rowProjectId = (string) ($projectId ?? ($data['project_id'] ?? ''));
                        if (!array_key_exists($rowProjectId, $projects)) {
                            $projects[$rowProjectId] = $rowProjectId === '' ? null : Project::query()
                                ->where('tenant_id', $actorTenantId)
                                ->whereKey($rowProjectId)
                                ->first();
                        }
                        $project = $projects[$rowProjectId];
                        if ($project === null) {
                            throw new \InvalidArgumentException('Project not found in the authenticated tenant.');
                        }

                        // O-17 Option B, decided per row inside the service (defence in depth for every caller).
                        $row = $this->taskRow($data);
                        $denial = TaskCreationAuthority::denialReason($actor, $project)
                            ?? TaskCreationAuthority::assignmentDenialReason($actor, TaskCreationAuthority::namesAssignees($row['assignee_id'] ?? null));
                        if ($denial !== null) {
                            TaskCreationAuthority::logDenial($actor, $project, $denial, 'bulk.tasks.create');

                            throw new AuthorizationException('Not authorised to create tasks in this project.');
                        }

                        if (isset($row['assignee_id']) && !TaskCreationAuthority::eligibleAssignee($project, $row['assignee_id'])) {
                            throw new \InvalidArgumentException('assignee_id must be the project manager or an active participant of this project.');
                        }

                        // Savepoint per row: the task and its audit record commit or roll back together.
                        $task = DB::transaction(function () use ($row, $project, $actor): Task {
                            $task = $this->createTask($row, $project, $actor);
                            TaskCreationAuthority::audit($actor, $task, 'bulk.tasks.create');

                            return $task;
                        });

                        $results['created_tasks'][] = $task->id;
                        $results['success']++;
                    } catch (\Exception $e) {
                        $this->failWholeRequestIfTransactionLost($e);
                        $results['failed']++;
                        $results['errors'][] = [
                            'index' => $index,
                            'error' => $e->getMessage(),
                        ];
                    }
                }
            }

            DB::commit();

            $results['created'] = count($results['created_tasks']);
            $results['failed'] = max($results['failed'], count($results['errors']));
        } catch (\Exception $e) {
            $this->rollBackQuietlyIfConnectionLost();

            throw new \Exception('Bulk task creation failed: ' . $e->getMessage());
        }

        return $results;
    }

    /**
     * Bulk update task status.
     */
    public function bulkUpdateTaskStatus(array $taskIds, string $status): array
    {
        $this->validateBulkOperation(count($taskIds), 'update_task_status');

        $results = [
            'success' => 0,
            'failed' => 0,
            'errors' => [],
            'updated_tasks' => [],
        ];

        try {
            DB::beginTransaction();

            foreach (array_chunk($taskIds, $this->batchSize) as $batch) {
                $cacheKey = 'bulk:tasks:' . md5(implode(',', $batch));
                $tasks = Cache::remember($cacheKey, 300, function () use ($batch) {
                    return Task::whereIn('id', $batch)->get();
                });

                foreach ($tasks as $task) {
                    try {
                        // UAT-RECOVERY-04b (O-13): per-task object authorization, tenant-bound; denied tasks are reported, not changed.
                        /** @var \App\Models\User|null $actor */
                        $actor = Auth::user() ?? Auth::guard('api')->user();
                        if (!$actor || !$actor->can('update', $task)) {
                            $results['failed']++;
                            $results['errors'][] = ['task_id' => $task->id, 'error' => 'Forbidden'];
                            continue;
                        }

                        $oldData = $task->toArray();
                        \App\Support\TaskAudit::change((string) $actor->id, (string) $task->id, 'bulk.tasks.status', static fn (): bool => $task->update(['status' => $status]));

                        $results['updated_tasks'][] = $task->id;
                        $results['success']++;

                        // Log update
                        $this->auditService->logAction(
                            userId: Auth::guard('api')->id() ?? 'system',
                            action: 'bulk_task_status_update',
                            entityType: 'Task',
                            entityId: $task->id,
                            projectId: $task->project_id,
                            oldData: $oldData,
                            newData: ['status' => $status]
                        );
                    } catch (\Exception $e) {
                        $this->failWholeRequestIfTransactionLost($e);
                        $results['failed']++;
                        $results['errors'][] = [
                            'task_id' => $task->id,
                            'error' => $e->getMessage(),
                        ];
                    }
                }
            }

            DB::commit();
        } catch (\Exception $e) {
            $this->rollBackQuietlyIfConnectionLost();

            throw new \Exception('Bulk task status update failed: ' . $e->getMessage());
        }

        return $results;
    }

    /*
    |--------------------------------------------------------------------------
    | Generic Bulk Operations
    |--------------------------------------------------------------------------
    */

    /**
     * Bulk assign users to projects.
     */
    public function bulkAssignUsersToProjects(array $assignments): array
    {
        $this->validateBulkOperation(count($assignments), 'assign_users_to_projects');
        // OWN-2026-024 OBS-1: this used to store nothing while reporting success and writing an audit row. Each row now really
        // adds the user to the project through ProjectMembership::add — the exact rule of the project members page (role.assign,
        // same tenant, exact stored ids, project-scope role of the tenant, audited). A row counts as a success only when the
        // membership is stored; every refusal is reported per row and writes nothing.
        [$actor, $tenantId] = $this->actingCompany();

        $results = [
            'success' => 0,
            'already_member' => 0,
            'failed' => 0,
            'errors' => [],
            'assignments' => [],
        ];

        try {
            DB::beginTransaction();

            foreach ($assignments as $index => $assignment) {
                try {
                    $project = Project::query()->where('tenant_id', $tenantId)->whereKey((string) ($assignment['project_id'] ?? ''))->first();
                    if ($project === null || (string) $project->getKey() !== (string) ($assignment['project_id'] ?? '')) {
                        throw new \InvalidArgumentException('Project not found.');
                    }
                    $userId = (string) ($assignment['user_id'] ?? '');
                    // Review F-3: the old free-text `role` is not a role; a row naming one without a role_id is refused rather
                    // than silently given another role.
                    if (($assignment['role'] ?? null) !== null && ($assignment['role_id'] ?? null) === null) {
                        throw new \InvalidArgumentException('Use role_id (a project role of the company); the free-text role field is not supported.');
                    }
                    $result = \App\Support\ProjectMembership::add($actor, $project, $userId, $assignment['role_id'] ?? null, 'bulk.project.members');
                    if ($result['outcome'] === 'refused') {
                        throw new \InvalidArgumentException((string) $result['message']);
                    }

                    $results['assignments'][] = ['user_id' => $userId, 'project_id' => (string) $project->getKey(), 'role_id' => (string) $result['role_id'], 'outcome' => $result['outcome']];
                    if ($result['outcome'] === 'already') {
                        $results['already_member']++; // review F-7: nothing written, so not counted as added
                    } else {
                        $results['success']++;
                    }
                } catch (\Exception $e) {
                    $this->failWholeRequestIfTransactionLost($e);
                    $results['failed']++;
                    $results['errors'][] = [
                        'index' => $index,
                        'assignment' => $assignment,
                        'error' => $e->getMessage(),
                    ];
                }
            }

            DB::commit();
        } catch (\Exception $e) {
            $this->rollBackQuietlyIfConnectionLost();

            throw new \Exception('Bulk user-project assignment failed: ' . $e->getMessage());
        }

        return $results;
    }

    /*
    |--------------------------------------------------------------------------
    | Helper Methods
    |--------------------------------------------------------------------------
    */

    /**
     * OWN-2026-024 F-9. A deadlock (1213), a serialization failure (40001) or a lost connection means the database has already
     * discarded the whole transaction: every row written so far is gone, and later rows would run outside any transaction.
     * (Laravel's detector also counts a lock-wait timeout, 1205, as a concurrency error; failing the whole request for it is safe.)
     * The bulk audit write (SecureAuditService::logAction) rethrows these errors inside a transaction, so they reach this check.
     * Such an error is therefore never a per-row failure — it fails the whole request, which the caller's outer catch rolls
     * back and reports. Ordinary row errors (validation, refusal, not found) stay per-row.
     */
    private function failWholeRequestIfTransactionLost(\Throwable $e): void
    {
        // Only a database error is classified: the detectors match message text, and a row error may echo client input (F-2).
        if (!$e instanceof \PDOException) { // QueryException and DeadlockException are PDOExceptions
            return;
        }
        if ($e instanceof DeadlockException || $this->causedByConcurrencyError($e) || $this->causedByLostConnection($e)) {
            throw new \RuntimeException('the database aborted the request (deadlock or lost connection); nothing was saved, please retry', 0, $e);
        }
    }

    /** Roll back the request's transaction; when the connection is already gone the server discarded it, so that is not an error. */
    private function rollBackQuietlyIfConnectionLost(): void
    {
        try {
            DB::rollBack();
        } catch (\Throwable $rollBack) {
            if (!$this->causedByLostConnection($rollBack)) {
                throw $rollBack;
            }
        }
    }

    /**
     * Validate bulk operation limits.
     */
    private function validateBulkOperation(int $count, string $operation): void
    {
        if ($count > $this->maxOperations) {
            throw new \Exception("Too many operations. Maximum allowed: {$this->maxOperations}");
        }

        if ($count === 0) {
            throw new \Exception('No operations to perform');
        }
    }

    /**
     * OWN-2026-024 BLK-1: the company is the authenticated user's, never a value supplied by the caller.
     *
     * @return array{0: User, 1: string}
     */
    private function actingCompany(?string $requestedTenantId = null): array
    {
        $actor = Auth::user();
        if (!$actor instanceof User || (string) $actor->tenant_id === '') {
            throw new AuthorizationException('Authentication required for bulk operations.');
        }
        $tenantId = (string) $actor->tenant_id;
        if ($requestedTenantId !== null && $requestedTenantId !== '' && $requestedTenantId !== $tenantId) {
            throw new \InvalidArgumentException('tenant_id does not match the authenticated tenant.');
        }

        return [$actor, $tenantId];
    }

    /** @param array<string, mixed> $data */
    private function assertRowTenant(array $data, string $tenantId): void
    {
        if (!in_array($data['tenant_id'] ?? null, [null, '', $tenantId], true)) {
            throw new \InvalidArgumentException('tenant_id does not match the authenticated tenant.');
        }
    }

    /**
     * OWN-2026-024 BLK-1: nobody deletes or locks their own account, and an account holding a privileged role (the Owner role or
     * any role with a protected code) is changed only with canonical Owner authority — which only an active Owner has, so the
     * company can never lose its last active Owner here. Platform Operator accounts are server-managed.
     */
    private function assertMayChangeAccount(User $actor, User $target, bool $removesAccess): void
    {
        if ($removesAccess && (string) $actor->id === (string) $target->id) {
            throw new AuthorizationException('You cannot delete or deactivate your own account.');
        }
        foreach ($target->roles()->pluck('roles.id') as $roleId) {
            if (RbacProtection::roleName((string) $roleId) === RbacProtection::PLATFORM_OPERATOR_ROLE) {
                throw new AuthorizationException('Platform Operator accounts are managed on the server only.');
            }
            if (RbacProtection::isPrivilegedRole((string) $roleId) && !RbacProtection::hasOwnerAuthority($actor)) {
                throw new AuthorizationException('Owner authority is required to change this account.');
            }
        }
    }

    /**
     * Create user with validation.
     *
     * @param array<string, mixed> $data
     */
    private function createUser(array $data, string $tenantId): User
    {
        $row = Arr::only($data, self::USER_CREATE_FIELDS);
        $row['password'] = bcrypt($row['password'] ?? 'defaultpassword123');
        $row['tenant_id'] = $tenantId;

        return User::create($row);
    }

    /**
     * Create project with validation.
     *
     * @param array<string, mixed> $data
     */
    private function createProject(array $data, string $tenantId, User $actor): Project
    {
        $row = Arr::only($data, self::PROJECT_CREATE_FIELDS);
        $row['tenant_id'] = $tenantId;
        $row['created_by'] = (string) $actor->id;

        // OWN-2026-024 S0.56: one savepoint per row, so a project without its log row is not kept.
        return DB::transaction(static function () use ($row, $actor): Project {
            $project = Project::create($row);
            \App\Support\ProjectAudit::created((string) $actor->id, $project, 'bulk.project.create');

            return $project;
        });
    }

    /**
     * OWN-2026-024 B-1: a bulk project row may name the PM as `pm_id` or through the model alias `manager_id`. Both are folded
     * into one `pm_id` so ProjectPmAssignment judges the value that is actually written; two keys naming different PMs are
     * refused (otherwise an "unchanged" pm_id could pass the rule while manager_id overwrites it).
     *
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    private function normalisedProjectPm(array $data): array
    {
        if (!array_key_exists('manager_id', $data)) {
            return $data;
        }

        $normalise = static function (mixed $v): ?string {
            if ($v !== null && !is_scalar($v)) {
                throw new \InvalidArgumentException('A project manager id must be a single value');
            }

            return $v === null || $v === '' ? null : (string) $v;
        };
        $alias = $normalise($data['manager_id']);
        if (array_key_exists('pm_id', $data) && $normalise($data['pm_id']) !== $alias) {
            throw new \InvalidArgumentException('pm_id and manager_id name different project managers');
        }

        unset($data['manager_id']);
        $data['pm_id'] = $alias;

        return $data;
    }

    /**
     * Create task with validation.
     */
    /**
     * Only plain task fields are taken from a bulk row. Identity and ownership columns (tenant_id, project_id, created_by, ids,
     * parent/dependency links, ...) are never mass-assigned from input.
     *
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    private function taskRow(array $data): array
    {
        $row = array_intersect_key($data, array_flip([
            'name', 'title', 'description', 'status', 'priority', 'start_date', 'end_date', 'estimated_hours', 'assignee_id',
        ]));
        if (!isset($row['name']) && isset($row['title'])) {
            $row['name'] = $row['title'];
        }

        return $row;
    }

    /** @param array<string, mixed> $row */
    private function createTask(array $row, Project $project, User $actor): Task
    {
        return Task::create(array_merge($row, [
            'tenant_id' => (string) $project->tenant_id,
            'project_id' => (string) $project->id,
            'created_by' => (string) $actor->id,
        ]));
    }

    /**
     * Get bulk operation status.
     */
    public function getBulkOperationStatus(string $operationId): ?array
    {
        return Cache::get("bulk_operation:{$operationId}");
    }

    /**
     * Queue bulk operation for background processing.
     */
    public function queueBulkOperation(string $operation, array $data): string
    {
        $operationId = uniqid('bulk_', true);

        Cache::put("bulk_operation:{$operationId}", [
            'operation' => $operation,
            'data' => $data,
            'status' => 'queued',
            'created_at' => Carbon::now(),
            'progress' => 0,
        ], 3600); // 1 hour

        // Queue the job (implement with your queue system)
        // dispatch(new ProcessBulkOperationJob($operationId, $operation, $data));

        return $operationId;
    }
}
