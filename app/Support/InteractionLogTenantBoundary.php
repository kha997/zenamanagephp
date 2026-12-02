<?php

declare(strict_types=1);

namespace App\Support;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use Src\InteractionLogs\Models\InteractionLog;

/**
 * OWN-2026-024 ILOG-1 — the tenant boundary and write authority for interaction logs.
 *
 * A log belongs to a tenant THROUGH ITS LIVE PROJECT. A row stamped with a different tenant than the caller's is unreachable
 * (fail closed). Anything outside the boundary behaves exactly like a missing row (ModelNotFoundException, a 404).
 *
 * Inside one company: the creator may change or delete their log; anybody else needs the canonical, revocable
 * `interaction_log.approve`, which is also the only authority to approve a log for the client. Role names prove nothing.
 * Who may read and create is still decided by the route gate (O-8, open).
 */
final class InteractionLogTenantBoundary
{
    public const APPROVE_PERMISSION = 'interaction_log.approve';

    /** The actor's tenant. 403 for no actor or an actor without a company. */
    public static function tenant(?object $actor): string
    {
        $tenantId = (string) ($actor->tenant_id ?? '');
        abort_unless($actor !== null && $tenantId !== '', 403);

        return $tenantId;
    }

    /** @throws ModelNotFoundException when the project is not a live project of the tenant */
    public static function assertProject(string $projectId, string $tenantId): void
    {
        ComponentTenantBoundary::assertProject($projectId, $tenantId);
    }

    /**
     * Restrict an interaction-log query to rows inside the tenant's boundary.
     *
     * @template TBuilder of Builder
     * @param TBuilder $query
     * @return TBuilder
     */
    public static function scope(Builder $query, string $tenantId): Builder
    {
        $query->whereIn('interaction_logs.project_id', DB::table('projects')->select('id')->where('tenant_id', $tenantId)->whereNull('deleted_at'))
            ->where(static function ($q) use ($tenantId): void {
                $q->whereNull('interaction_logs.tenant_id')->orWhere('interaction_logs.tenant_id', $tenantId);
            });
        if ($tenantId === '') {
            $query->whereRaw('1 = 0');
        }

        return $query;
    }

    /** @throws ModelNotFoundException when the log is missing or outside the tenant's boundary */
    public static function find(string $logId, string $tenantId): InteractionLog
    {
        /** @var InteractionLog $log */
        $log = self::scope(InteractionLog::query(), $tenantId)->whereKey($logId)->firstOrFail();

        return $log;
    }

    public static function mayApprove(?object $actor): bool
    {
        return $actor !== null && method_exists($actor, 'hasPermission') && $actor->hasPermission(self::APPROVE_PERMISSION);
    }

    /** Update or delete: the creator, or a holder of the approve permission. */
    public static function mayChange(?object $actor, InteractionLog $log): bool
    {
        if ($actor === null) {
            return false;
        }

        return (string) $log->created_by === (string) ($actor->id ?? '') || self::mayApprove($actor);
    }
}
