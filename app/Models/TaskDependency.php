<?php

namespace App\Models;

use App\Traits\TenantScope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class TaskDependency extends Model
{
    use TenantScope;

    protected $table = 'task_dependencies';

    protected $fillable = [
        'tenant_id',
        'task_id',
        'dependency_id',
    ];

    protected $casts = [
        'created_at' => 'datetime',
        'updated_at' => 'datetime',
    ];

    /**
     * OWN-2026-024 S0.59: the links of a company, with those stored without one (made together with their task before S0.59). Such a
     * link belongs to the company of its task, so a caller must name a task of $tenantId.
     *
     * @return Builder<static>
     */
    public static function ofCompany(string $tenantId): Builder
    {
        return static::query()->withoutGlobalScope('tenant')->where(static function (Builder $links) use ($tenantId): void {
            $links->where('tenant_id', $tenantId)->orWhereNull('tenant_id');
        });
    }

    /**
     * Relationship: Dependency belongs to a task.
     */
    public function task(): BelongsTo
    {
        return $this->belongsTo(Task::class, 'task_id');
    }

    /**
     * Relationship: Dependency depends on another task.
     */
    public function dependsOnTask(): BelongsTo
    {
        return $this->belongsTo(Task::class, 'dependency_id');
    }

    /**
     * Relationship: Dependency belongs to a tenant.
     */
    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    /**
     * Scope: Filter by tenant.
     */
    public function scopeForTenant($query, string $tenantId)
    {
        return $query->where('tenant_id', $tenantId);
    }

    /**
     * Scope: Filter by task.
     */
    public function scopeForTask($query, string $taskId)
    {
        return $query->where('task_id', $taskId);
    }

    /**
     * Scope: Filter by depends on task.
     */
    public function scopeDependsOnTask($query, string $taskId)
    {
        return $query->where('dependency_id', $taskId);
    }
}
