<?php

declare(strict_types=1);

namespace App\Support;

/**
 * OWN-2026-024 BLK-2 — where the bulk exporter's files live and which of them a caller may download.
 *
 * A file belongs to the company whose folder holds it: `storage/app/exports/bulk/{company}/`. The shared `exports/` folder
 * (other writers name files by timestamp) is never served, a file name is a plain name and never a path, and a symlink that
 * leaves the company folder is refused. New names carry a random part, so a name is not guessable either.
 */
final class BulkExportFiles
{
    public static function directory(string $tenantId): string
    {
        if (preg_match('/^[0-9A-Za-z]{1,64}$/', $tenantId) !== 1) {
            throw new \InvalidArgumentException('A company id is required for bulk export files.');
        }

        return storage_path('app/exports/bulk/' . $tenantId);
    }

    public static function newFilename(string $type, string $format): string
    {
        return $type . '_export_' . now()->format('Y-m-d_H-i-s') . '_' . bin2hex(random_bytes(8)) . '.' . $format;
    }

    /** The authenticated route that serves a file written by the bulk exporter (`api/auth/bulk/download/{filename}`). */
    public static function downloadUrl(string $filepath): string
    {
        return url('api/auth/bulk/download/' . rawurlencode(basename($filepath)));
    }

    /** Absolute path of the caller's own file, or null (missing, not theirs, or not a plain name). */
    public static function resolve(string $tenantId, string $filename): ?string
    {
        if (preg_match('/^[0-9A-Za-z]{1,64}$/', $tenantId) !== 1 || preg_match('/^[A-Za-z0-9][A-Za-z0-9_.-]{0,150}$/', $filename) !== 1 || str_contains($filename, '..')) {
            return null;
        }
        // The company folder must itself be the real folder of that company, not a link to another company's folder.
        $base = realpath(storage_path('app/exports/bulk'));
        $root = realpath(self::directory($tenantId));
        if ($base === false || $root !== $base . DIRECTORY_SEPARATOR . $tenantId) {
            return null;
        }
        $file = realpath($root . DIRECTORY_SEPARATOR . $filename);
        if ($file === false || !is_file($file) || !str_starts_with($file, $root . DIRECTORY_SEPARATOR)) {
            return null;
        }

        return $file;
    }
}
