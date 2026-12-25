<?php

declare(strict_types=1);

namespace App\Support;

use Illuminate\Support\Facades\DB;

/**
 * OWN-2026-024 S0.31 — the number of a new change request: the project's own code and a running number, "PRJ-662-20261225-077E-CR-0004".
 *
 * `change_number` is unique across all companies, and so is a project's code; the project's name is neither unique nor safe to
 * cut. The running number follows the highest one the project already has, in this form or an older one ("DUA-CR-0003",
 * "CR-003"). Numbers given before are never changed.
 */
final class ChangeRequestNumber
{
    /** Leaves room for the ending in a column of 255 characters. */
    private const CODE_LENGTH = 200;

    /**
     * Stores a change request with the next number of its project. The project row stays locked until it is stored, so two
     * people creating one at the same moment get different numbers.
     *
     * @template T
     *
     * @param callable(string): T $store
     *
     * @return T
     */
    public static function assign(string $projectId, callable $store): mixed
    {
        return DB::transaction(static function () use ($projectId, $store): mixed {
            $code = DB::table('projects')->where('id', $projectId)->lockForUpdate()->value('code');

            return $store(self::next($projectId, mb_substr((string) $code, 0, self::CODE_LENGTH)));
        });
    }

    private static function next(string $projectId, string $code): string
    {
        $highest = 0;
        // Deleting a change request removes its row, so its number can be given again. A row only marked as deleted would count.
        foreach (DB::table('change_requests')->where('project_id', $projectId)->pluck('change_number') as $number) {
            if (preg_match('/(?:^|-)CR-(\d{1,9})$/', (string) $number, $match) === 1) {
                $highest = max($highest, (int) $match[1]);
            }
        }

        do {
            $number = sprintf('%s-CR-%04d', $code, ++$highest);
        } while (DB::table('change_requests')->where('change_number', $number)->orWhere('code', $number)->exists());

        return $number;
    }
}
