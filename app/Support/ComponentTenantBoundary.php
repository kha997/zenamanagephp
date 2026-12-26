<?php

declare(strict_types=1);

namespace App\Support;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Exists;

/**
 * OWN-2026-024 CMP-1 — the one tenant boundary for components.
 *
 * A component belongs to a tenant THROUGH ITS PROJECT: the project must be live and owned by the tenant. The component's own
 * `tenant_id` is not authoritative (older writers left it NULL), but a row stamped with a DIFFERENT tenant than its project is
 * treated as unreachable (fail closed). Anything outside the boundary behaves exactly like a missing row: the same
 * ModelNotFoundException, the same "selected ... is invalid" validation message, no row in a list.
 *
 * Authority is a separate, real and revocable permission ({@see authorize()}); role names, users.role, client-supplied
 * tenant/project ids and platform-operator status are never proof.
 */
final class ComponentTenantBoundary
{
    /**
     * The actor's tenant, after proving the actor holds the canonical code. 403 otherwise.
     */
    public static function authorize(?object $actor, string $permissionCode): string
    {
        $tenantId = (string) ($actor->tenant_id ?? '');
        abort_unless($actor !== null && $tenantId !== '' && method_exists($actor, 'hasPermission') && $actor->hasPermission($permissionCode), 403);

        return $tenantId;
    }

    /**
     * Restrict a component query to rows inside the tenant's boundary.
     *
     * @template TBuilder of Builder|\Illuminate\Database\Eloquent\Relations\Relation
     * @param TBuilder $query
     * @return TBuilder
     */
    public static function scope($query, string $tenantId)
    {
        $table = $query->getModel()->getTable();
        $query->whereIn("{$table}.project_id", self::projectIds($tenantId))
            ->where(static function ($q) use ($table, $tenantId): void {
                $q->whereNull("{$table}.tenant_id")->orWhere("{$table}.tenant_id", $tenantId);
            });

        return $query;
    }

    /** @throws ModelNotFoundException when the project is not a live project of the tenant */
    public static function assertProject(string $projectId, string $tenantId): void
    {
        if (!self::projectIds($tenantId)->where('id', $projectId)->exists()) {
            throw (new ModelNotFoundException())->setModel(\App\Models\Project::class, [$projectId]);
        }
    }

    /**
     * @template TModel of Model
     * @param class-string<TModel> $modelClass
     * @return TModel
     * @throws ModelNotFoundException when the component is missing or outside the tenant's boundary
     */
    public static function find(string $modelClass, string $componentId, string $tenantId): Model
    {
        return self::scope($modelClass::query(), $tenantId)->whereKey($componentId)->firstOrFail();
    }

    /**
     * OWN-2026-024 S0.29 ("Giới hạn sửa"): a change to a component also changes its project (progress, cost), so it needs a project
     * the actor may see.
     *
     * @throws ModelNotFoundException as for a missing project
     */
    public static function assertVisibleProject(mixed $actor, string $projectId): void
    {
        if (!DashboardProjectScope::allowsFor($actor, $projectId)) {
            throw (new ModelNotFoundException())->setModel(\App\Models\Project::class, [$projectId]);
        }
    }

    /**
     * @template TModel of Model
     * @param class-string<TModel> $modelClass
     * @return TModel
     * @throws ModelNotFoundException as for a missing component, also when the actor may not see its project (S0.29)
     */
    public static function findVisible(mixed $actor, string $modelClass, string $componentId, string $tenantId): Model
    {
        $component = self::find($modelClass, $componentId, $tenantId);
        if (!DashboardProjectScope::allowsFor($actor, (string) $component->getAttribute('project_id'))) {
            throw (new ModelNotFoundException())->setModel($modelClass);
        }

        return $component;
    }

    /**
     * Validation rule for a referenced component id: foreign and missing ids give the same message.
     * With $projectId the component must also belong to that project.
     */
    public static function existsRule(string $tenantId, ?string $projectId = null): Exists
    {
        return Rule::exists('components', 'id')->where(static function ($q) use ($tenantId, $projectId): void {
            $q->whereIn('project_id', self::projectIds($tenantId))
                ->where(static function ($inner) use ($tenantId): void {
                    $inner->whereNull('tenant_id')->orWhere('tenant_id', $tenantId);
                });
            if ($projectId !== null) {
                $q->where('project_id', $projectId);
            }
        });
    }

    /** Ids of the tenant's live projects. An empty tenant id matches nothing. */
    private static function projectIds(string $tenantId): \Illuminate\Database\Query\Builder
    {
        $query = DB::table('projects')->select('id')->where('tenant_id', $tenantId)->whereNull('deleted_at');

        return $tenantId === '' ? $query->whereRaw('1 = 0') : $query;
    }
}
