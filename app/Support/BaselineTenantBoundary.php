<?php

declare(strict_types=1);

namespace App\Support;

use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use Src\CoreProject\Models\Baseline;

/**
 * OWN-2026-024 BSL-1 — the tenant boundary for baselines.
 *
 * `baselines` has no tenant column: a baseline belongs to a tenant THROUGH ITS PROJECT, which must be live and owned by the
 * tenant. Anything outside the boundary behaves exactly like a missing row (ModelNotFoundException, a 404).
 *
 * Authority is a separate, real and revocable `baseline.*` permission; role names and client-supplied tenant ids are never
 * proof. The permission and project checks are the same ones components use ({@see ComponentTenantBoundary}).
 */
final class BaselineTenantBoundary
{
    /** The actor's tenant, after proving the actor holds the canonical code. 403 otherwise. */
    public static function authorize(?object $actor, string $permissionCode): string
    {
        return ComponentTenantBoundary::authorize($actor, $permissionCode);
    }

    /** @throws ModelNotFoundException when the project is not a live project of the tenant */
    public static function assertProject(string $projectId, string $tenantId): void
    {
        ComponentTenantBoundary::assertProject($projectId, $tenantId);
    }

    /** @throws ModelNotFoundException when the baseline is missing or outside the tenant's boundary */
    public static function find(string $baselineId, string $tenantId): Baseline
    {
        $query = Baseline::query();
        $query->whereIn('baselines.project_id', DB::table('projects')->select('id')->where('tenant_id', $tenantId)->whereNull('deleted_at'));

        /** @var Baseline $baseline */
        $baseline = $query->whereKey($baselineId)->firstOrFail();

        return $baseline;
    }

    /**
     * A project's baselines (plan dates and cost) belong to the project: only who may see it reads or changes them (OWN-2026-024 S0.29).
     *
     * @throws ModelNotFoundException as for a missing project
     */
    public static function assertVisibleProject(mixed $actor, string $projectId): void
    {
        ComponentTenantBoundary::assertVisibleProject($actor, $projectId);
    }

    /** @throws ModelNotFoundException as for a missing baseline, also when the actor may not see its project (S0.29) */
    public static function findVisible(mixed $actor, string $baselineId, string $tenantId): Baseline
    {
        $baseline = self::find($baselineId, $tenantId);
        if (!DashboardProjectScope::allowsFor($actor, (string) $baseline->project_id)) {
            throw (new ModelNotFoundException())->setModel(Baseline::class);
        }

        return $baseline;
    }
}
