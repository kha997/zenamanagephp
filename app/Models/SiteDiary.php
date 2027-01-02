<?php

declare(strict_types=1);

namespace App\Models;

use App\Traits\TenantScope;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class SiteDiary extends Model
{
    use HasUlids;
    use TenantScope;

    public const STATUS_DRAFT = 'draft';
    public const STATUS_SUBMITTED = 'submitted';
    public const STATUS_APPROVED = 'approved';

    /** The site's day decides a diary's date; the application itself runs in UTC. */
    public const SITE_TIMEZONE = \App\Support\SiteTime::ZONE;

    protected $table = 'site_diaries';

    protected $fillable = [
        'tenant_id',
        'project_id',
        'diary_number',
        'diary_date',
        'weather',
        'temperature',
        'manpower_count',
        'work_performed',
        'equipment_used',
        'materials_delivered',
        'safety_notes',
        'visitors',
        'delays_issues',
        'status',
        'created_by',
        'approved_by',
        'approved_at',
        'return_reason',
        'returned_by',
        'returned_at',
        'edited_by',
    ];

    protected $casts = [
        'diary_date' => 'date',
        'manpower_count' => 'integer',
        'approved_at' => 'datetime',
        'returned_at' => 'datetime',
        'edited_by' => 'array',
    ];

    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class, 'project_id');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function approver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approved_by');
    }

    /** Did this user write any of the content: as the author, or by changing it later? Ids are compared whatever their letter case. */
    public function wasWrittenBy(string $userId): bool
    {
        $writers = [(string) $this->getAttribute('created_by'), ...(array) $this->getAttribute('edited_by')];

        return in_array(strtolower($userId), array_map(static fn (mixed $id): string => strtolower((string) $id), $writers), true);
    }

    /** @return BelongsTo<User, $this> */
    public function returner(): BelongsTo
    {
        return $this->belongsTo(User::class, 'returned_by');
    }

    public function scopeForTenant($query, string $tenantId)
    {
        return $query->where('tenant_id', $tenantId);
    }

    public function scopeByStatus($query, string $status)
    {
        return $query->where('status', $status);
    }
}
