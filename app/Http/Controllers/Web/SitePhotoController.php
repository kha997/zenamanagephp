<?php

declare(strict_types=1);

namespace App\Http\Controllers\Web;

use App\Http\Controllers\Controller;
use App\Models\Ncr;
use App\Models\QcInspection;
use App\Models\SiteDiary;
use App\Models\User;
use App\Services\SitePhotoService;
use App\Services\ZenaAuditLogger;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** OWN-2026-024 S0.33 — photos of a site diary, an inspection or a defect; the rules are in {@see SitePhotoService}. */
class SitePhotoController extends Controller
{
    public function __construct(private readonly SitePhotoService $photos, private readonly ZenaAuditLogger $auditLogger)
    {
    }

    public function storeForDiary(Request $request, string $id): RedirectResponse
    {
        return $this->store($request, $this->photos->diary($this->user(), $id));
    }

    public function showForDiary(string $id, string $photo): StreamedResponse
    {
        return $this->show($this->photos->diary($this->user(), $id), $photo);
    }

    public function destroyForDiary(Request $request, string $id, string $photo): RedirectResponse
    {
        return $this->destroy($request, $this->photos->diary($this->user(), $id), $photo);
    }

    public function storeForInspection(Request $request, string $inspection): RedirectResponse
    {
        return $this->store($request, $this->photos->inspection($this->user(), $inspection));
    }

    public function showForInspection(string $inspection, string $photo): StreamedResponse
    {
        return $this->show($this->photos->inspection($this->user(), $inspection), $photo);
    }

    public function destroyForInspection(Request $request, string $inspection, string $photo): RedirectResponse
    {
        return $this->destroy($request, $this->photos->inspection($this->user(), $inspection), $photo);
    }

    public function storeForNcr(Request $request, string $inspection, string $ncr): RedirectResponse
    {
        return $this->store($request, $this->photos->defect($this->user(), $inspection, $ncr));
    }

    public function showForNcr(string $inspection, string $ncr, string $photo): StreamedResponse
    {
        return $this->show($this->photos->defect($this->user(), $inspection, $ncr), $photo);
    }

    public function destroyForNcr(Request $request, string $inspection, string $ncr, string $photo): RedirectResponse
    {
        return $this->destroy($request, $this->photos->defect($this->user(), $inspection, $ncr), $photo);
    }

    private function store(Request $request, SiteDiary|QcInspection|Ncr $record): RedirectResponse
    {
        $request->validate(...SitePhotoService::rules(true));
        /** @var array<array-key, \Illuminate\Http\UploadedFile> $files */
        $files = (array) $request->file('photos');
        $added = $this->photos->add($this->user(), $record, $files, $request->input('photo_caption'));
        foreach ($added as $photo) {
            $this->audit($request, 'site_photo.add', $record, $photo->id);
        }
        $skipped = count($files) - count($added);
        $message = $added === [] ? 'Ảnh này đã có trong hồ sơ' : 'Đã thêm ' . count($added) . ' ảnh';

        return redirect($this->page($record))->with('success', $message . ($added !== [] && $skipped > 0 ? ", bỏ qua {$skipped} ảnh đã có" : ''));
    }

    private function show(SiteDiary|QcInspection|Ncr $record, string $id): StreamedResponse
    {
        $photo = $this->photos->find($record, $id);
        /** @var \Illuminate\Filesystem\FilesystemAdapter $disk */
        $disk = Storage::disk($this->photos->disk());
        abort_unless($disk->exists($photo->file_path), 404);

        return $disk->response($photo->file_path, 'anh-' . $photo->id . '.' . pathinfo($photo->file_path, PATHINFO_EXTENSION), [
            'Content-Type' => $photo->mime_type,
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'private, max-age=600',
        ]);
    }

    private function destroy(Request $request, SiteDiary|QcInspection|Ncr $record, string $id): RedirectResponse
    {
        $photo = $this->photos->find($record, $id);
        $this->photos->remove($this->user(), $record, $photo);
        $this->audit($request, 'site_photo.remove', $record, $photo->id);

        return redirect($this->page($record))->with('success', 'Đã xóa ảnh');
    }

    /** The request path in the audit row names the record. */
    private function audit(Request $request, string $action, SiteDiary|QcInspection|Ncr $record, string $photoId): void
    {
        $projectId = $record->getAttribute('project_id');
        $this->auditLogger->log($request, $action, 'site_photo', $photoId, 200, $projectId === null ? null : (string) $projectId, (string) $record->getAttribute('tenant_id'));
    }

    private function page(SiteDiary|QcInspection|Ncr $record): string
    {
        return match (true) {
            $record instanceof SiteDiary => route('operator.site-diaries.show', $record->getKey()),
            $record instanceof QcInspection => route('operator.inspections.show', $record->getKey()),
            default => route('operator.inspections.ncrs.show', ['inspection' => $record->getAttribute('inspection_id'), 'ncr' => $record->getKey()]),
        };
    }

    private function user(): User
    {
        /** @var User $user */
        $user = Auth::user();

        return $user;
    }
}
