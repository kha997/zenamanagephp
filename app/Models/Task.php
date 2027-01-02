<?php

declare(strict_types=1);

namespace App\Models;

use App\Models\Concerns\KeepsSubtasks;
use App\Models\Concerns\NamesOnlySeenTasks;
use App\Services\TaskDependencyService;
use App\Support\SiteTime;
use App\Traits\TenantScope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\Log;
use Src\Compensation\Models\TaskCompensation;
use Src\Foundation\EventBus;
use Src\Foundation\Helpers\AuthHelper;

/**
 * Model Task - Quản lý công việc.
 *
 * @property string $id ULID của task (primary key)
 * @property string $tenant_id ID công ty (ULID)
 * @property string|null $assignee_id ID người được giao chính (ULID)
 * @property string|null $visibility Mức hiển thị (internal/client)
 * @property-read mixed $project Quan hệ dự án (dynamic relation; policy reads it)
 * @property-read mixed $watchers Quan hệ người theo dõi (dynamic relation)
 * @property string $project_id ID dự án (ULID)
 * @property string|null $component_id ID component (ULID)
 * @property string|null $phase_id ID phase (ULID)
 * @property string $name Tên task
 * @property string|null $description Mô tả
 * @property \Carbon\Carbon|null $start_date Ngày bắt đầu
 * @property \Carbon\Carbon|null $end_date Ngày kết thúc
 * @property string $status Trạng thái
 * @property string $priority Độ ưu tiên
 * @property array|null $dependencies_json Mảng task_ids phụ thuộc
 * @property string|null $conditional_tag Tag điều kiện
 * @property bool $is_hidden Ẩn task
 * @property float $estimated_hours Số giờ ước tính
 * @property float $actual_hours Số giờ thực tế
 * @property float $progress_percent Tiến độ %
 */
class Task extends Model
{
    use HasUlids;
    use HasFactory;
    use TenantScope;
    use NamesOnlySeenTasks;
    use KeepsSubtasks;

    protected $table = 'tasks';

    // Cấu hình ULID primary key
    protected $keyType = 'string';

    public $incrementing = false;

    protected $fillable = [
        'tenant_id',
        'project_id',
        'component_id',
        'work_instance_id',
        'work_instance_step_id',
        'phase_id',
        'ncr_id',
        'name',
        'title',
        'description',
        'start_date',
        'end_date',
        'status',
        'priority',
        'dependencies_json',
        'conditional_tag',
        'is_hidden',
        'estimated_hours',
        'actual_hours',
        'estimated_cost',
        'actual_cost',
        'progress_percent',
        'tags',
        'visibility',
        'client_approved',
        'assignee_id',
        'assigned_to',
        'watchers',
        'created_by',
        'blocked_at',
        'blocker_note',
        'blocked_by',
    ];

    protected $casts = [
        'blocked_at' => 'datetime',
        'start_date' => 'datetime',
        'end_date' => 'datetime',
        'completed_at' => 'datetime',
        'dependencies_json' => 'array',
        'watchers' => 'array',
        'is_hidden' => 'boolean',
        'estimated_hours' => 'float',
        'actual_hours' => 'float',
        'estimated_cost' => 'float',
        'actual_cost' => 'float',
        'progress_percent' => 'integer',
        'tags' => 'array',
        'client_approved' => 'boolean',
    ];

    public function setTitleAttribute(?string $value): void
    {
        $this->attributes['title'] = $value;

        if ($value !== null) {
            $this->attributes['name'] = $value;
        }
    }

    public function getTitleAttribute(): ?string
    {
        return $this->attributes['title'] ?? $this->attributes['name'] ?? null;
    }

    protected $attributes = [
        'status' => 'pending',
        'priority' => 'medium',
        'is_hidden' => false,
        'estimated_hours' => 0.0,
        'actual_hours' => 0.0,
        'estimated_cost' => 0.0,
        'actual_cost' => 0.0,
        'progress_percent' => 0.0,
        'visibility' => 'internal',
        'client_approved' => false,
    ];

    /**
     * Các trạng thái hợp lệ.
     */
    public const STATUS_PENDING = 'pending';
    public const STATUS_IN_PROGRESS = 'in_progress';
    public const STATUS_COMPLETED = 'completed';
    public const STATUS_ON_HOLD = 'on_hold';
    public const STATUS_CANCELLED = 'cancelled';
    public const STATUS_TODO = self::STATUS_PENDING;

    /** Work still to be done, as on the page "Hôm nay" (OpenWorkReadQuery): not completed, not cancelled. */
    public const OPEN_STATUSES = [
        self::STATUS_PENDING,
        self::STATUS_IN_PROGRESS,
        self::STATUS_ON_HOLD,
    ];

    public const VALID_STATUSES = [
        self::STATUS_PENDING,
        self::STATUS_IN_PROGRESS,
        self::STATUS_COMPLETED,
        self::STATUS_ON_HOLD,
        self::STATUS_CANCELLED,
    ];

    /**
     * Các mức độ ưu tiên.
     */
    public const PRIORITY_LOW = 'low';
    public const PRIORITY_MEDIUM = 'medium';
    public const PRIORITY_HIGH = 'high';
    public const PRIORITY_CRITICAL = 'critical';

    public const VALID_PRIORITIES = [
        self::PRIORITY_LOW,
        self::PRIORITY_MEDIUM,
        self::PRIORITY_HIGH,
        self::PRIORITY_CRITICAL,
    ];

    protected static function booted(): void
    {
        static::saving(function (self $task): void {
            if (
                $task->status === self::STATUS_COMPLETED &&
                $task->getOriginal('status') !== self::STATUS_COMPLETED &&
                $task->completed_at === null
            ) {
                $task->completed_at = now();
            }
        });
    }

    /**
     * Relationship: Task thuộc về tenant.
     */
    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    /**
     * Relationship: Task thuộc về project.
     */
    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class);
    }

    /**
     * GAP-014c: the NCR this CAPA task corrects.
     *
     * @return BelongsTo<Ncr, $this>
     */
    public function ncr(): BelongsTo
    {
        return $this->belongsTo(Ncr::class);
    }

    public function workInstance(): BelongsTo
    {
        return $this->belongsTo(WorkInstance::class, 'work_instance_id');
    }

    public function workInstanceStep(): BelongsTo
    {
        return $this->belongsTo(WorkInstanceStep::class, 'work_instance_step_id');
    }

    /**
     * Relationship: Task được assign cho user.
     */
    public function assignee(): BelongsTo
    {
        return $this->belongsTo(User::class, 'assigned_to');
    }

    public function getAssigneeIdAttribute(): ?string
    {
        return $this->attributes['assigned_to'] ?? null;
    }

    public function setAssigneeIdAttribute(?string $value): void
    {
        $this->attributes['assigned_to'] = $value;
    }

    /**
     * Relationship: Task được tạo bởi user.
     */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /**
     * Relationship: Task có thể thuộc về component.
     */
    public function component(): BelongsTo
    {
        return $this->belongsTo(Component::class);
    }

    /**
     * Relationship: Task có nhiều assignments.
     */
    public function assignments(): HasMany
    {
        return $this->hasMany(TaskAssignment::class);
    }

    /**
     * Relationship: Task được assign cho nhiều users.
     */
    public function assignedUsers(): BelongsToMany
    {
        return $this->belongsToMany(
            \App\Models\User::class,
            'task_assignments',
            'task_id',
            'user_id'
        )->withPivot(['split_percent', 'role'])
          ->withTimestamps();
    }

    /**
     * Relationship: Task có nhiều watchers.
     */
    public function watchers(): BelongsToMany
    {
        return $this->belongsToMany(
            \App\Models\User::class,
            'task_watchers',
            'task_id',
            'user_id'
        )->withTimestamps();
    }

    /**
     * Relationship: Task depends on other tasks.
     */
    public function dependencies(): BelongsToMany
    {
        return $this->belongsToMany(
            self::class,
            'task_dependencies',
            'task_id',
            'dependency_id'
        )->withTimestamps();
    }

    /**
     * Relationship: Tasks that depend on this task.
     */
    public function dependents(): BelongsToMany
    {
        return $this->belongsToMany(
            self::class,
            'task_dependencies',
            'dependency_id',
            'task_id'
        )->withTimestamps();
    }

    public function addDependency(string $dependencyId): bool
    {
        $added = app(TaskDependencyService::class)->addDependency($this->id, $dependencyId, $this->tenant_id)['success'];

        return $added && $this->refresh()->exists; // the service changed the stored list
    }

    public function removeDependency(string $dependencyId): bool
    {
        $removed = app(TaskDependencyService::class)->removeDependency($this->id, $dependencyId, $this->tenant_id)['success'];

        return $removed && $this->refresh()->exists; // the service changed the stored list
    }

    /**
     * Detect if adding dependency would create a circular reference.
     */
    public function hasCircularDependency(string $dependencyId): bool
    {
        if ($this->id === $dependencyId) {
            return true;
        }

        return $this->hasPath($dependencyId, $this->id) || $this->hasPath($this->id, $dependencyId);
    }

    /**
     * Depth-first search to check if there is a path between two tasks.
     */
    protected function hasPath(string $sourceTaskId, string $targetTaskId): bool
    {
        if ($sourceTaskId === $targetTaskId) {
            return true;
        }

        $visited = [];
        $stack = [$sourceTaskId];

        while (!empty($stack)) {
            $currentTaskId = array_pop($stack);

            if ($currentTaskId === $targetTaskId) {
                return true;
            }

            if (isset($visited[$currentTaskId])) {
                continue;
            }

            $visited[$currentTaskId] = true;

            $dependents = TaskDependency::ofCompany((string) $this->tenant_id)->where('dependency_id', $currentTaskId)
                ->pluck('task_id')
                ->toArray();

            foreach ($dependents as $dependentId) {
                if (!isset($visited[$dependentId])) {
                    $stack[] = $dependentId;
                }
            }
        }

        return false;
    }

    /**
     * Relationship: Task có nhiều interaction logs.
     */
    public function interactionLogs(): HasMany
    {
        return $this->hasMany(\Src\InteractionLogs\Models\InteractionLog::class, 'linked_task_id');
    }

    /**
     * Relationship: Task có thể có compensation.
     */
    public function compensation(): HasOne
    {
        return $this->hasOne(TaskCompensation::class);
    }

    /**
     * Cập nhật tiến độ task.
     */
    public function updateProgress(float $newProgress): void
    {
        $oldProgress = $this->progress_percent;
        $this->update(['progress_percent' => $newProgress]);

        // Auto update status based on progress
        if ($newProgress >= 100 && $this->status !== self::STATUS_COMPLETED) {
            $this->update(['status' => self::STATUS_COMPLETED]);
        } elseif ($newProgress > 0 && $this->status === self::STATUS_PENDING) {
            $this->update(['status' => self::STATUS_IN_PROGRESS]);
        }

        // Dispatch event
        EventBus::dispatch('Task.Progress.Updated', [
            'task_id' => $this->ulid,
            'project_id' => $this->project->ulid,
            'component_id' => $this->component?->ulid,
            'old_progress' => $oldProgress,
            'new_progress' => $newProgress,
            'actor_id' => $this->resolveActorId() ?? 'system',
        ]);
    }

    /**
     * Kiểm tra task có thể bắt đầu không (dependencies đã hoàn thành).
     */
    public function canStart(): bool
    {
        if (empty($this->dependencies_json)) {
            return true;
        }

        $dependentTasks = Task::whereIn('ulid', $this->dependencies_json)->get();

        return $dependentTasks->every(function ($task) {
            return $task->status === self::STATUS_COMPLETED;
        });
    }

    /**
     * Lấy các tasks phụ thuộc vào task này.
     */
    public function getDependentTasks()
    {
        return Task::where('project_id', $this->project_id)
                   ->whereJsonContains('dependencies_json', $this->ulid)
                   ->get();
    }

    /**
     * Scope: Lọc theo project.
     */
    public function scopeForProject($query, int $projectId)
    {
        return $query->where('project_id', $projectId);
    }

    /**
     * Scope: Lọc theo component.
     */
    public function scopeForComponent($query, int $componentId)
    {
        return $query->where('component_id', $componentId);
    }

    /**
     * Scope: Chỉ lấy tasks không ẩn.
     */
    public function scopeVisible($query)
    {
        return $query->where('is_hidden', false);
    }

    /**
     * Scope: Lọc theo status.
     */
    public function scopeByStatus($query, string $status)
    {
        return $query->where('status', $status);
    }

    /**
     * Scope: Lọc theo priority.
     */
    public function scopeByPriority($query, string $priority)
    {
        return $query->where('priority', $priority);
    }

    /**
     * Scope: tasks assigned to a user, as VisibleTaskScope counts it: assigned_to, assignee_id or an assignment row with
     * role assignee (not reviewer or observer).
     *
     * @param Builder<self> $query
     *
     * @return Builder<self>
     */
    public function scopeByAssignee(Builder $query, string $userId): Builder
    {
        return $query->where(function ($q) use ($userId) {
            $q->where('tasks.assigned_to', $userId)
              ->orWhere('tasks.assignee_id', $userId)
              ->orWhereExists(function ($assignment) use ($userId) {
                  $assignment->selectRaw('1')
                      ->from('task_assignments')
                      ->whereColumn('task_assignments.task_id', 'tasks.id')
                      ->where('task_assignments.user_id', $userId)
                      ->where('task_assignments.role', 'assignee');
              });
        });
    }

    /**
     * Scope: tasks a user watches.
     *
     * @param Builder<self> $query
     *
     * @return Builder<self>
     */
    public function scopeByWatcher(Builder $query, string $userId): Builder
    {
        $query->whereExists(function ($watcher) use ($userId) {
            $watcher->selectRaw('1')
                ->from('task_watchers')
                ->whereColumn('task_watchers.task_id', 'tasks.id')
                ->where('task_watchers.user_id', $userId);
        });

        return $query;
    }

    /**
     * Scope: open tasks whose end date has passed; a task ending today is not overdue.
     *
     * @param Builder<self> $query
     *
     * @return Builder<self>
     */
    public function scopeOverdue(Builder $query): Builder
    {
        $query->whereIn('tasks.status', self::OPEN_STATUSES)
            ->whereDate('tasks.end_date', '<', SiteTime::today()->toDateString());

        return $query;
    }

    /**
     * Scope: open tasks ending today or within the given number of days.
     *
     * @param Builder<self> $query
     *
     * @return Builder<self>
     */
    public function scopeDueSoon(Builder $query, int $days = 3): Builder
    {
        $query->whereIn('tasks.status', self::OPEN_STATUSES)
            ->whereDate('tasks.end_date', '>=', SiteTime::today()->toDateString())
            ->whereDate('tasks.end_date', '<=', SiteTime::today()->addDays($days)->toDateString());

        return $query;
    }

    /**
     * Scope: the text is in the name or the description; % and _ are ordinary characters.
     *
     * @param Builder<self> $query
     *
     * @return Builder<self>
     */
    public function scopeSearch(Builder $query, string $search): Builder
    {
        $like = '%' . str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $search) . '%';

        return $query->where(function ($q) use ($like) {
            $q->whereRaw("tasks.name LIKE ? ESCAPE '!'", [$like])
              ->orWhereRaw("tasks.description LIKE ? ESCAPE '!'", [$like]);
        });
    }

    /**
     * Scope: Tasks có thể bắt đầu.
     */
    public function scopeCanStart($query)
    {
        return $query->where('status', self::STATUS_PENDING)
                    ->where(function ($q) {
                        $q->whereNull('dependencies_json')
                          ->orWhereJsonLength('dependencies_json', 0);
                    });
    }

    /**
     * Resolve actor ID safely.
     */
    protected function resolveActorId(): ?int
    {
        try {
            return AuthHelper::id();
        } catch (\Throwable $e) {
            Log::warning('Could not resolve actor ID: ' . $e->getMessage());

            return null;
        }
    }

    /**
     * Tạo factory instance mới cho model.
     */
    protected static function newFactory()
    {
        return \Database\Factories\TaskFactory::new();
    }
}
