<?php

declare(strict_types=1);

namespace App\Http\Controllers\Web\Concerns;

use App\Models\Ncr;
use App\Models\SiteDiary;
use App\Models\User;
use App\Services\SitePhotoService;
use App\Services\ZenaAuditLogger;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;

/** OWN-2026-024 S0.33 — adds the photos chosen in a form that has just created a record. */
trait AddsSitePhotos
{
    /**
     * Null when there is nothing to add or nothing was created: the caller then answers as without photos. Otherwise the new
     * record's page, which shows the photos, or says that the record exists but the photos are missing.
     *
     * @param \Closure(User, string): (SiteDiary|Ncr) $find
     * @param \Closure(string): string $page
     */
    private function withPhotos(Request $request, JsonResponse $response, \Closure $find, \Closure $page): ?RedirectResponse
    {
        /** @var array<array-key, \Illuminate\Http\UploadedFile> $files */
        $files = (array) $request->file('photos');
        $user = Auth::user();
        $id = (string) data_get($response->getData(true), 'data.id');
        if ($files === [] || !$response->isSuccessful() || $id === '' || !$user instanceof User) {
            return null;
        }

        try {
            $record = $find($user, $id);
            foreach (app(SitePhotoService::class)->add($user, $record, $files, $request->input('photo_caption')) as $photo) {
                app(ZenaAuditLogger::class)->log($request, 'site_photo.add', 'site_photo', $photo->id, 200, (string) $record->getAttribute('project_id'), (string) $record->getAttribute('tenant_id'));
            }
        } catch (\Throwable $e) {
            if (!$e instanceof ValidationException) {
                report($e);
            }

            return redirect($page($id))->with('error', 'Đã lưu hồ sơ nhưng chưa lưu được ảnh. Vui lòng thêm ảnh lại ở đây.');
        }

        return redirect($page($id))->with('success', 'Đã lưu hồ sơ và ảnh');
    }
}
