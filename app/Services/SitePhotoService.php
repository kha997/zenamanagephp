<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Ncr;
use App\Models\QcInspection;
use App\Models\SiteDiary;
use App\Models\SitePhoto;
use App\Models\User;
use App\Support\InspectionAuthority;
use App\Support\VisibleRecordScope;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * OWN-2026-024 S0.33 — photos of site diaries, inspections and defects. No permission of their own: they follow the table
 * the Owner approved on 2026-12-19 ("Đồng ý bảng quyền trên").
 *
 * - See: whoever may open the record. Anything else is answered like a missing one.
 * - A diary: whoever may write it, while it is a draft. A photo is content: who adds or removes one is remembered as one of
 *   the diary's writers and so may not approve it (S0.18).
 * - An inspection: its inspector or the project's manager, until it is completed.
 * - A defect: who may record it (inspector, manager) while it is open, its assignee until it is resolved.
 * - On an inspection or defect only the person who added a photo removes it.
 */
final class SitePhotoService
{
    public const MAX_PER_UPLOAD = 10;

    public const MAX_PER_RECORD = 30;

    /** One form carries at most 10 MB (post_max_size), so one photo must stay below that. */
    public const MAX_KILOBYTES = 9216;

    /** Checked on the file's content, not on its name. */
    private const EXTENSIONS = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp'];

    private const TYPES = [SiteDiary::class => 'site_diary', QcInspection::class => 'inspection', Ncr::class => 'ncr'];

    private const REFUSED = 'Không thêm hoặc xóa được ảnh: hồ sơ đã khóa hoặc bạn không phụ trách hồ sơ này.';

    /** @return array{0: array<string, mixed>, 1: array<string, string>} validation rules and messages of the photo fields */
    public static function rules(bool $required): array
    {
        return [
            [
                'photos' => [$required ? 'required' : 'nullable', 'array', 'max:' . self::MAX_PER_UPLOAD],
                'photos.*' => [
                    'bail', 'file', 'max:' . self::MAX_KILOBYTES, 'mimetypes:' . implode(',', array_keys(self::EXTENSIONS)),
                    static function (string $attribute, mixed $value, \Closure $fail): void {
                        if (!$value instanceof UploadedFile || @getimagesize((string) $value->getRealPath()) === false) {
                            $fail('Ảnh bị hỏng hoặc không đọc được.');
                        }
                    },
                ],
                'photo_caption' => ['nullable', 'string', 'max:200'],
            ],
            [
                'photos.required' => 'Hãy chọn ít nhất một ảnh.',
                'photos.array' => 'Hãy chọn ít nhất một ảnh.',
                'photos.max' => 'Mỗi lần thêm tối đa ' . self::MAX_PER_UPLOAD . ' ảnh.',
                'photos.*.uploaded' => 'Không tải được ảnh lên. Mỗi ảnh tối đa 9 MB.',
                'photos.*.file' => 'Không tải được ảnh lên. Mỗi ảnh tối đa 9 MB.',
                'photos.*.max' => 'Mỗi ảnh tối đa 9 MB.',
                'photos.*.mimetypes' => 'Chỉ nhận ảnh JPG, PNG hoặc WEBP.',
                'photo_caption.string' => 'Ghi chú ảnh không hợp lệ.',
                'photo_caption.max' => 'Ghi chú ảnh tối đa 200 ký tự.',
            ],
        ];
    }

    public function diary(User $user, string $id): SiteDiary
    {
        $diary = SiteDiary::query()->where('tenant_id', (string) $user->tenant_id)->with('project')->findOrFail($id);
        if (!$user->hasPermission('site_diary.view') || !VisibleRecordScope::siteDiary($user, $diary)) {
            throw (new ModelNotFoundException())->setModel(SiteDiary::class, [$id]);
        }

        return $diary;
    }

    public function inspection(User $user, string $id): QcInspection
    {
        $query = QcInspection::query()->where('tenant_id', (string) $user->tenant_id)->with('qcPlan.project');
        InspectionAuthority::listInspections($query, $user);

        return $query->findOrFail($id);
    }

    public function defect(User $user, string $inspectionId, string $id): Ncr
    {
        $inspection = $this->inspection($user, $inspectionId);
        $query = Ncr::query()->where('tenant_id', (string) $user->tenant_id)->where('inspection_id', (string) $inspection->getKey());
        InspectionAuthority::listDefects($query, $user, $inspection);

        return $query->findOrFail($id)->setRelation('inspection', $inspection);
    }

    /** May the user add a photo to this record now? */
    public function mayAdd(User $user, SiteDiary|QcInspection|Ncr $record): bool
    {
        $status = (string) $record->getAttribute('status');
        if ($record instanceof SiteDiary) {
            return $status === SiteDiary::STATUS_DRAFT && $user->can('update', $record);
        }
        if (!$user->hasPermission('inspection.conduct')) {
            return false;
        }
        if ($record instanceof QcInspection) {
            return in_array($status, ['scheduled', 'in_progress'], true) && InspectionAuthority::carriesOut($user, $record);
        }
        $inspection = $record->getRelationValue('inspection');
        if (!$inspection instanceof QcInspection) {
            return false;
        }

        return ($status === 'open' && InspectionAuthority::carriesOut($user, $inspection))
            || (in_array($status, ['open', 'in_progress'], true) && InspectionAuthority::updatesDefect($user, $record, $inspection));
    }

    public function mayRemove(User $user, SiteDiary|QcInspection|Ncr $record, SitePhoto $photo): bool
    {
        return $this->mayAdd($user, $record) && $this->removable($user, $record, $photo);
    }

    /**
     * Adds the photos the record does not have yet.
     *
     * @param array<array-key, UploadedFile> $files checked with rules()
     * @return list<SitePhoto>
     */
    public function add(User $user, SiteDiary|QcInspection|Ncr $record, array $files, ?string $caption): array
    {
        $disk = Storage::disk($this->disk());
        $stored = [];

        try {
            return DB::transaction(function () use ($user, $record, $files, $caption, $disk, &$stored): array {
                $locked = $this->lock($record);
                if (!$this->mayAdd($user, $locked)) {
                    throw ValidationException::withMessages(['photos' => self::REFUSED]);
                }
                $known = $this->of($record)->pluck('file_hash')->all();
                $added = [];
                foreach ($files as $file) {
                    $hash = (string) hash_file('sha256', (string) $file->getRealPath());
                    if (in_array($hash, $known, true)) {
                        continue;
                    }
                    if (count($known) >= self::MAX_PER_RECORD) {
                        throw ValidationException::withMessages(['photos' => 'Mỗi hồ sơ có tối đa ' . self::MAX_PER_RECORD . ' ảnh.']);
                    }
                    $mime = (string) $file->getMimeType();
                    $directory = sprintf('site-photos/%s/%s/%s', $record->getAttribute('tenant_id'), $this->type($record), $record->getKey());
                    $path = $disk->putFileAs($directory, $file, Str::ulid() . '.' . (self::EXTENSIONS[$mime] ?? 'jpg'));
                    if (!is_string($path)) {
                        throw ValidationException::withMessages(['photos' => 'Không lưu được ảnh, vui lòng thử lại.']);
                    }
                    $stored[] = $path;
                    $known[] = $hash;
                    $added[] = SitePhoto::query()->create([
                        'tenant_id' => (string) $record->getAttribute('tenant_id'),
                        'subject_type' => $this->type($record),
                        'subject_id' => (string) $record->getKey(),
                        'original_name' => mb_substr($file->getClientOriginalName(), 0, 255),
                        'file_path' => $path,
                        'mime_type' => $mime,
                        'file_size' => (int) $file->getSize(),
                        'file_hash' => $hash,
                        'caption' => trim((string) $caption) === '' ? null : trim((string) $caption),
                        'uploaded_by' => (string) $user->id,
                    ]);
                }
                if ($added !== []) {
                    $this->rememberWriter($user, $locked);
                }

                return $added;
            });
        } catch (\Throwable $e) {
            $disk->delete($stored); // nothing points at them: the rows were rolled back

            throw $e;
        }
    }

    public function remove(User $user, SiteDiary|QcInspection|Ncr $record, SitePhoto $photo): void
    {
        DB::transaction(function () use ($user, $record, $photo): void {
            $locked = $this->lock($record);
            if (!$this->mayRemove($user, $locked, $photo)) {
                throw ValidationException::withMessages(['photos' => self::REFUSED]);
            }
            // Read again under the lock: who removes a photo that is already gone has changed nothing.
            $this->find($locked, $photo->id)->delete();
            $this->rememberWriter($user, $locked);
        });
        Storage::disk($this->disk())->delete($photo->file_path);
    }

    /** @return Collection<int, SitePhoto> */
    public function of(SiteDiary|QcInspection|Ncr $record): Collection
    {
        return $this->query($record)->with('uploader:id,name')->orderBy('created_at')->orderBy('id')->get();
    }

    public function find(SiteDiary|QcInspection|Ncr $record, string $id): SitePhoto
    {
        return $this->query($record)->findOrFail($id);
    }

    public function disk(): string
    {
        return (string) config('filesystems.default', 'local');
    }

    /**
     * What the photo card of a page shows.
     *
     * @return array{items: list<array{photo: SitePhoto, url: string, remove: string|null}>, add: string|null, diary: bool}
     */
    public function card(User $user, SiteDiary|QcInspection|Ncr $record): array
    {
        [$name, $parameters] = match (true) {
            $record instanceof SiteDiary => ['operator.site-diaries.photos', ['id' => $record->getKey()]],
            $record instanceof QcInspection => ['operator.inspections.photos', ['inspection' => $record->getKey()]],
            default => ['operator.inspections.ncrs.photos', ['inspection' => $record->getAttribute('inspection_id'), 'ncr' => $record->getKey()]],
        };
        $mayAdd = $this->mayAdd($user, $record); // once, not once per photo
        $items = [];
        foreach ($this->of($record) as $photo) {
            $one = $parameters + ['photo' => $photo->id];
            $items[] = [
                'photo' => $photo,
                'url' => route($name . '.show', $one),
                'remove' => $mayAdd && $this->removable($user, $record, $photo) ? route($name . '.destroy', $one) : null,
            ];
        }

        return [
            'items' => $items,
            'add' => $mayAdd ? route($name . '.store', $parameters) : null,
            'diary' => $record instanceof SiteDiary,
        ];
    }

    private function removable(User $user, SiteDiary|QcInspection|Ncr $record, SitePhoto $photo): bool
    {
        return $record instanceof SiteDiary || strtolower($photo->uploaded_by) === strtolower((string) $user->id);
    }

    /** @return \Illuminate\Database\Eloquent\Builder<SitePhoto> */
    private function query(SiteDiary|QcInspection|Ncr $record): \Illuminate\Database\Eloquent\Builder
    {
        return SitePhoto::query()
            ->where('tenant_id', (string) $record->getAttribute('tenant_id'))
            ->where('subject_type', $this->type($record))
            ->where('subject_id', (string) $record->getKey());
    }

    private function type(SiteDiary|QcInspection|Ncr $record): string
    {
        return self::TYPES[$record::class];
    }

    /** The record as it is now, locked: a photo cannot land on a diary approved, or a defect resolved, a moment earlier. */
    private function lock(SiteDiary|QcInspection|Ncr $record): SiteDiary|QcInspection|Ncr
    {
        $query = $record->newQuery()->whereKey($record->getKey());
        $query->lockForUpdate();
        /** @var SiteDiary|QcInspection|Ncr $locked */
        $locked = $query->firstOrFail();

        return $locked;
    }

    private function rememberWriter(User $user, SiteDiary|QcInspection|Ncr $locked): void
    {
        if ($locked instanceof SiteDiary && !$locked->wasWrittenBy((string) $user->id)) {
            $locked->setAttribute('edited_by', [...(array) $locked->getAttribute('edited_by'), (string) $user->id]);
            $locked->save();
        }
    }
}
