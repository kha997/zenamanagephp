<?php

declare(strict_types=1);

namespace App\Models;

use App\Traits\TenantScope;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * OWN-2026-024 S0.33 — a photo of a site diary, an inspection or a defect (NCR). Read and changed only through
 * {@see \App\Services\SitePhotoService}, which applies the rule of the record it belongs to.
 *
 * @property string $id
 * @property string $tenant_id
 * @property string $subject_type
 * @property string $subject_id
 * @property string $original_name
 * @property string $file_path
 * @property string $mime_type
 * @property int $file_size
 * @property string $file_hash
 * @property string|null $caption
 * @property string $uploaded_by
 * @property \Illuminate\Support\Carbon $created_at
 */
class SitePhoto extends Model
{
    use HasUlids;
    use TenantScope;

    protected $table = 'site_photos';

    protected $fillable = [
        'tenant_id', 'subject_type', 'subject_id', 'original_name', 'file_path', 'mime_type', 'file_size', 'file_hash',
        'caption', 'uploaded_by',
    ];

    /** @var array<string, string> */
    protected $casts = ['file_size' => 'integer'];

    /** @return BelongsTo<User, $this> */
    public function uploader(): BelongsTo
    {
        return $this->belongsTo(User::class, 'uploaded_by');
    }
}
