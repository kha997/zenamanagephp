<?php

namespace App\Services;

use App\Models\Project;
use App\Repositories\ProjectRepository;
use App\Support\SiteTime;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;

class ProjectService
{
    protected $projectRepository;

    protected $auditService;

    protected $metricsService;

    public function __construct(ProjectRepository $projectRepository, AuditService $auditService, MetricsService $metricsService)
    {
        $this->projectRepository = $projectRepository;
        $this->auditService = $auditService;
        $this->metricsService = $metricsService;
    }

    /**
     * Create a new project with business logic.
     */
    public function createProject(array $data, string|int $userId, string|int $tenantId): Project
    {
        // Business logic validation
        $this->validateProjectCreation($data, $userId, $tenantId);

        // Generate project code
        $data['code'] = $this->generateProjectCode($tenantId);

        // Create project
        $project = $this->projectRepository->create([
            'name' => $data['name'],
            'description' => $data['description'] ?? null,
            'code' => $data['code'],
            'status' => $data['status'] ?? 'planning',
            'budget_total' => $data['budget_total'] ?? ($data['budget_planned'] ?? 0),
            'start_date' => $data['start_date'] ?? null,
            'end_date' => $data['end_date'] ?? null,
            // UAT-RECOVERY-04b (O-11): persist the project manager chosen at creation (same-tenant user only).
            // client_id / priority intentionally remain unmapped (separate gap).
            'pm_id' => $this->resolvePmId($data['pm_id'] ?? null, $tenantId, $userId),
            'user_id' => $userId,
            'tenant_id' => $tenantId,
        ]);

        // UAT-RECOVERY-04d: naming the first PM at creation is an auditable appointment.
        if ($project->pm_id !== null) {
            \App\Support\ProjectPmAssignment::audit(\Illuminate\Support\Facades\Auth::user(), $project, null, (string) $project->pm_id, 'project.create');
        }

        // Fire events for side effects
        Event::dispatch('project.created', $project);

        // Audit logging
        try {
            $this->auditService->logCrudOperation('create', 'project', $project->id, [
                'tenant_id' => $tenantId,
                'user_id' => $userId,
                'project_id' => $project->id,
                'project_name' => $project->name,
                'project_code' => $project->code,
            ]);
        } catch (\Throwable $exception) {
            Log::warning('Failed to log project creation', [
                'project_id' => $project->id,
                'error' => $exception->getMessage(),
            ]);
        }

        return $project;
    }

    public function updateProject(Project $project, array $data, string|int $userId): Project
    {
        $project->update($data);

        Event::dispatch('project.updated', $project);

        try {
            $this->auditService->logCrudOperation('update', 'project', $project->id, [
                'tenant_id' => $project->tenant_id,
                'user_id' => $userId,
                'project_id' => $project->id,
                'project_name' => $project->name,
                'project_code' => $project->code,
            ]);
        } catch (\Throwable $exception) {
            Log::warning('Failed to log project update', [
                'project_id' => $project->id,
                'error' => $exception->getMessage(),
            ]);
        }

        return $project->refresh();
    }

    public function updateProjectStatus(Project $project, string $status, string|int $userId, ?string $reason = null): Project
    {
        $previousStatus = $project->status;

        $project->update([
            'status' => $status,
        ]);

        Event::dispatch('project.updated', $project);

        try {
            $this->auditService->logCrudOperation('update', 'project', $project->id, [
                'tenant_id' => $project->tenant_id,
                'user_id' => $userId,
                'project_id' => $project->id,
                'project_name' => $project->name,
                'project_code' => $project->code,
                'previous_status' => $previousStatus,
                'status' => $status,
                'reason' => $reason,
            ]);
        } catch (\Throwable $exception) {
            Log::warning('Failed to log project status update', [
                'project_id' => $project->id,
                'error' => $exception->getMessage(),
            ]);
        }

        return $project->refresh();
    }

    public function deleteProject(Project $project, string|int $userId): bool
    {
        $deleted = $project->delete();

        Event::dispatch('project.deleted', $project);

        try {
            $this->auditService->logCrudOperation('delete', 'project', $project->id, [
                'tenant_id' => $project->tenant_id,
                'user_id' => $userId,
                'project_id' => $project->id,
                'project_name' => $project->name,
                'project_code' => $project->code,
            ]);
        } catch (\Throwable $exception) {
            Log::warning('Failed to log project deletion', [
                'project_id' => $project->id,
                'error' => $exception->getMessage(),
            ]);
        }

        return $deleted;
    }

    public function getProjectsList(array $filters = [], int $perPage = 15): LengthAwarePaginator
    {
        return $this->projectRepository->getAll($filters, $perPage);
    }

    /**
     * Get project metrics.
     */
    public function getProjectMetrics(string $projectId, string $userId, string $tenantId): array
    {
        $project = $this->projectRepository->getById($projectId);

        // Validate access
        $this->validateProjectAccess($project, $userId, $tenantId);

        // Get metrics from metrics service
        return $this->metricsService->getProjectMetrics($projectId);
    }

    /**
     * Generate project code.
     */
    private function generateProjectCode(string|int $tenantId): string
    {
        $prefix = 'PRJ';
        $tenantCode = strtoupper(substr(md5($tenantId), 0, 3));
        $timestamp = SiteTime::today()->format('Ymd');
        $random = strtoupper(substr(uniqid(), -4));

        return "{$prefix}-{$tenantCode}-{$timestamp}-{$random}";
    }

    /**
     * Validate project creation.
     */
    private function resolvePmId(mixed $pmId, string|int $tenantId, string|int $creatorId): ?string
    {
        if ($pmId === null || $pmId === '') {
            return null;
        }

        // OWN-2026-024 F-3b (Owner decision): only the exact stored id of a same-tenant user may name the first PM. On MySQL
        // the lookup is case-insensitive, so a case-changed copy would be found; refuse it rather than store it.
        $resolved = \App\Support\ProjectPmAssignment::tenantUserId($pmId, $tenantId);
        if ($resolved === null || $resolved !== (string) $pmId) {
            throw new \InvalidArgumentException('Project manager must belong to the same tenant');
        }

        // OWN-2026-024 F-A (Owner decision 2026-12-04): the creator never appoints themself as the first PM (O-16a), for any
        // caller, including those that bypass the form request. Both sides are compared as resolved stored ids (F-3/F-3b), so
        // a caller passing a case-changed copy of the creator's id cannot slip past this check on MySQL (review F-A L-2).
        $creator = \App\Support\ProjectPmAssignment::tenantUserId($creatorId, $tenantId) ?? (string) $creatorId;
        if ($resolved === $creator) {
            throw new \InvalidArgumentException('The creator cannot appoint themself as project manager');
        }

        return $resolved;
    }

    private function validateProjectCreation(array $data, string|int $userId, string|int $tenantId): void
    {
        if (empty($data['name'])) {
            throw new \InvalidArgumentException('Project name is required');
        }

        if (!$this->canUserCreateProjects($userId, $tenantId)) {
            throw new \UnauthorizedException('User cannot create projects in this tenant');
        }
    }

    /**
     * Validate project access.
     */
    private function validateProjectAccess(Project $project, string|int $userId, string|int $tenantId): void
    {
        if ($project->tenant_id !== $tenantId) {
            throw new \UnauthorizedException('Project not found in tenant');
        }

        if (!$this->canUserAccessProject($project, $userId)) {
            throw new \UnauthorizedException('User cannot access this project');
        }
    }

    /**
     * Check if user can create projects.
     */
    private function canUserCreateProjects(string|int $userId, string|int $tenantId): bool
    {
        return true; // Simplified for demo
    }

    /**
     * Check if user can access project.
     */
    private function canUserAccessProject(Project $project, string|int $userId): bool
    {
        return true; // Simplified for demo
    }
}
