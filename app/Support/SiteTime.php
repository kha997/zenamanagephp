<?php

declare(strict_types=1);

namespace App\Support;

use Carbon\CarbonImmutable;
use DateTimeInterface;
use Illuminate\Support\Carbon;

/**
 * OWN-2026-024 S0.34 — how a page shows a moment the system recorded (created, approved, sent at): in the time of the
 * people and sites it is for. The database keeps UTC.
 *
 * Only for such moments. A date or time that somebody typed (an appointment, a deadline, a working time, a payment date) is
 * stored as typed and is shown as it is.
 */
final class SiteTime
{
    public const ZONE = 'Asia/Ho_Chi_Minh';

    /** Null for no moment, so that a page can write its own dash. */
    public static function format(DateTimeInterface|string|null $moment, string $format = 'd/m/Y H:i'): ?string
    {
        if ($moment === null || $moment === '') {
            return null;
        }

        // An immutable copy: the model keeps its own value. A string without a zone is UTC, as stored.
        return CarbonImmutable::parse($moment, 'UTC')->setTimezone(self::ZONE)->format($format);
    }

    /**
     * S0.35 — what the clock at the site shows at a moment (default: now), as a plain date and time to store beside, and
     * compare with, times that somebody typed. It is not a moment any more: never pass it to format().
     */
    public static function wallClock(?DateTimeInterface $moment = null): Carbon
    {
        return Carbon::parse((string) self::format($moment ?? Carbon::now(), 'Y-m-d H:i:s'));
    }

    /**
     * S0.36 — the day it is at the site, as a plain date (midnight) to compare with, and store beside, days that somebody
     * typed. Before 7 a.m. the UTC day is still the day before. Never pass it to format().
     */
    public static function today(): Carbon
    {
        return self::wallClock()->startOfDay();
    }

    /**
     * S0.38 — whether the day of a deadline is over at the site: overdue from the day after, also when an hour was typed.
     * No deadline is never overdue. In a query: where(<column>, '<', SiteTime::today()->toDateString()).
     */
    public static function isPastDue(DateTimeInterface|string|null $deadline): bool
    {
        if ($deadline === null || $deadline === '') {
            return false;
        }

        return CarbonImmutable::parse($deadline)->format('Y-m-d') < SiteTime::today()->toDateString();
    }

    /**
     * S0.36 — the first and last moment, in UTC as stored, of a day at the site: for "done today" on a recorded moment.
     *
     * @return array{Carbon, Carbon}
     */
    public static function dayBounds(DateTimeInterface $day): array
    {
        $start = Carbon::parse($day->format('Y-m-d'), self::ZONE);

        return [$start->copy()->utc(), $start->copy()->endOfDay()->utc()];
    }
}
