<?php

declare(strict_types=1);

namespace App\Support;

use Illuminate\Support\Facades\DB;

/**
 * OWN-2026-024 S0.31, S0.32 — the number of a new change request, RFI or submittal: the project's own code, the kind and a
 * running number, "PRJ-662-20261225-077E-CR-0004".
 *
 * Change request and RFI numbers are unique across all companies, and so is a project's code; the project's name is neither
 * unique nor safe to cut. The running number follows the highest one of that kind the project already has, in this form or an
 * older one ("DUA-CR-0003", "CR-003"). Numbers given before are never changed.
 */
final class ProjectRecordNumber
{
    /** Leaves room for the ending in a column of 255 characters. */
    private const CODE_LENGTH = 200;

    /**
     * @template T
     *
     * @param callable(string): T $store
     *
     * @return T
     */
    public static function changeRequest(string $projectId, callable $store): mixed
    {
        return self::assign($projectId, 'CR', 'change_requests', ['change_number', 'code'], $store);
    }

    /**
     * @template T
     *
     * @param callable(string): T $store
     *
     * @return T
     */
    public static function rfi(string $projectId, callable $store): mixed
    {
        return self::assign($projectId, 'RFI', 'rfis', ['rfi_number'], $store);
    }

    /**
     * @template T
     *
     * @param callable(string): T $store
     *
     * @return T
     */
    public static function submittal(string $projectId, callable $store): mixed
    {
        return self::assign($projectId, 'SUB', 'submittals', ['submittal_number'], $store);
    }

    /**
     * Stores a record with the next number of its project. The project row stays locked until it is stored, so two people
     * creating one at the same moment get different numbers.
     *
     * @template T
     *
     * @param list<string>        $columns the number's column first, then any other that must not hold it already
     * @param callable(string): T $store
     *
     * @return T
     */
    private static function assign(string $projectId, string $mark, string $table, array $columns, callable $store): mixed
    {
        return DB::transaction(static function () use ($projectId, $mark, $table, $columns, $store): mixed {
            $code = DB::table('projects')->where('id', $projectId)->lockForUpdate()->value('code');

            return $store(self::next($projectId, mb_substr((string) $code, 0, self::CODE_LENGTH) . "-$mark-", $mark, $table, $columns));
        });
    }

    /** @param list<string> $columns */
    private static function next(string $projectId, string $prefix, string $mark, string $table, array $columns): string
    {
        $highest = 0;
        // Deleting a record removes its row, so its number can be given again. A row only marked as deleted would count.
        foreach (DB::table($table)->where('project_id', $projectId)->pluck($columns[0]) as $number) {
            if (preg_match("/(?:^|-)$mark-(\\d{1,9})$/", (string) $number, $match) === 1) {
                $highest = max($highest, (int) $match[1]);
            }
        }

        do {
            $number = $prefix . sprintf('%04d', ++$highest);
        } while (DB::table($table)->whereAny($columns, $number)->exists());

        return $number;
    }
}
