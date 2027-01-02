<?php

declare(strict_types=1);

namespace App\Support;

use App\Models\User;
use App\Support\Rbac\RbacProtection;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

/**
 * UAT-RECOVERY-04d (O-15, Owner-approved "A-minimal"): who may change a project's pm_id.
 *
 * projects.pm_id is PM authority (TaskPolicy derives project-PM rights from it), so appointing a PM is an independent decision,
 * NOT a side effect of editing project metadata:
 *   - unchanged value: always allowed;
 *   - otherwise: same tenant AND the actor holds project.update (the endpoint gate) AND (the actor IS the project's current PM
 *     — hand-over — OR the actor holds the independent permission project.assign_manager);
 *   - the new PM (if any) must belong to the project's tenant;
 *   - a project WITHOUT a PM can only be given one by a project.assign_manager holder (no self-claim, no System Admin bypass).
 *
 * OWN-2026-024 O16-1 (Owner design approval, 2026-12-04): the tenant Owner may also appoint or replace the PM of a project of
 * their OWN tenant. "Owner" is the canonical, revocable Owner authority of RbacProtection::hasOwnerAuthority (an active user
 * holding the Owner role AND the real grant `admin.company.manage`, checked through User::hasPermission), never a role name or
 * `users.role` alone. It still needs `project.update` and the same tenant, and the self-appointment denial (O-16a) applies to
 * the Owner as to everyone. O-16 is unchanged: `project.assign_manager` is still granted to System Admin only; this adds NO grant.
 * Revoking `admin.company.manage` or `project.update` from the Owner role, or deactivating the user, withdraws the authority.
 * Project CREATION lets the creator (project.create) name the first PM, but never themself (OWN-2026-024 F-A, Owner decision
 * 2026-12-04) — see ProjectFormRequest and ProjectService::resolvePmId.
 * Every change is recorded in audit_logs as `project.manager.changed` with before/after values.
 */
final class ProjectPmAssignment
{
    public const PERMISSION = 'project.assign_manager';
    public const AUDIT_ACTION = 'project.manager.changed';

    /** May this actor change (appoint/replace/clear) the PM of this project at all? */
    public static function canChange(?Authenticatable $actor, Model $project): bool
    {
        if (!$actor instanceof User || (string) $actor->tenant_id !== (string) $project->getAttribute('tenant_id')) {
            return false;
        }

        if (!$actor->hasPermission('project.update')) {
            return false;
        }

        $current = $project->getAttribute('pm_id') === null ? null : (string) $project->getAttribute('pm_id');

        return ($current !== null && $current === (string) $actor->id)
            || $actor->hasPermission(self::PERMISSION)
            || RbacProtection::hasOwnerAuthority($actor); // O16-1: canonical tenant Owner authority, same tenant (checked above)
    }

    /**
     * OWN-2026-024 S0.29 (Owner decision 2026-12-25, "Giới hạn sửa"): what of $data this actor may change in this project.
     *
     * Who may see the project (DashboardProjectScope): all of it, under the checks of the endpoint. A holder of
     * project.assign_manager outside the project (O-16: System Admin): the PM only. Anyone else: null, and the endpoint answers
     * as for a project that does not exist.
     *
     * @param array<string, mixed> $data
     * @return array<string, mixed>|null
     */
    public static function editable(mixed $actor, Model $project, array $data): ?array
    {
        if (DashboardProjectScope::allowsFor($actor, (string) $project->getKey())) {
            return $data;
        }

        return array_key_exists('pm_id', $data) && self::appointsFromOutside($actor, $project) ? ['pm_id' => $data['pm_id']] : null;
    }

    /** S0.29: may this actor change the PM of a project it may not see (O-16)? Then the PM is all it may change there. */
    public static function appointsFromOutside(mixed $actor, Model $project): bool
    {
        return $actor instanceof User
            && !DashboardProjectScope::allows($actor, (string) $project->getKey())
            && $actor->hasPermission(self::PERMISSION)
            && self::canChange($actor, $project);
    }

    public static function allows(?Authenticatable $actor, Model $project, mixed $newPmId): bool
    {
        if (!$actor instanceof User || (string) $actor->tenant_id !== (string) $project->getAttribute('tenant_id')) {
            return false;
        }

        $new = $newPmId === null || $newPmId === '' ? null : (string) $newPmId;
        $current = $project->getAttribute('pm_id') === null ? null : (string) $project->getAttribute('pm_id');

        if ($current === $new) {
            return true;
        }

        if (!self::canChange($actor, $project)) {
            return false;
        }

        // O-15 "no self-claim" is preserved for project.assign_manager holders (O-16): an actor may not appoint THEMSELVES as the
        // PM of a project they do not already manage — another holder (or the current PM's hand-over) must do it. Prevents a
        // System Admin from regaining task authority by self-appointment.
        if ($new === null) {
            return true;
        }

        // OWN-2026-024 F-3: the lookup runs in SQL, where MySQL's case-insensitive collation also matches a case-changed copy of
        // an id. Compare the id of the user actually found, not the raw input, and accept only that exact stored id, so a
        // variant can neither slip past the self-appointment check nor be stored as pm_id (strict id checks would not see it).
        $pm = User::query()->whereKey($new)->where('tenant_id', $project->getAttribute('tenant_id'))->first(['id']);
        $pmId = $pm === null ? null : (string) $pm->getKey();

        return $pmId === $new && $pmId !== (string) $actor->id;
    }

    /**
     * OWN-2026-024 F-3b: the exact stored id of the same-tenant user that $id names, or null when it names none.
     *
     * The lookup runs in SQL, where MySQL's case-insensitive collation also matches a case-changed copy of an id. Project
     * creation compares the input with what this returns and refuses any difference (Owner decision), so pm_id only ever
     * holds an id the strict PHP comparisons elsewhere recognise.
     */
    public static function tenantUserId(mixed $id, mixed $tenantId): ?string
    {
        if ($id === null || $id === '' || !is_scalar($id) || $tenantId === null || $tenantId === '') {
            return null;
        }

        $user = User::query()->whereKey((string) $id)->where('tenant_id', (string) $tenantId)->first(['id']);

        return $user === null ? null : (string) $user->getKey();
    }

    /**
     * Writes the before/after audit record. Call INSIDE the same DB transaction as the change so a failed audit aborts it.
     */
    public static function audit(?Authenticatable $actor, Model $project, ?string $oldPm, ?string $newPm, string $source): void
    {
        if ($oldPm === $newPm) {
            return;
        }

        $actorId = $actor instanceof User ? $actor->id : null;

        DB::table('audit_logs')->insert([
            'user_id' => (string) ($actorId ?? $project->getAttribute('created_by') ?? $newPm ?? $oldPm),
            'action' => self::AUDIT_ACTION,
            'entity_type' => 'project',
            'entity_id' => (string) $project->getAttribute('id'),
            'project_id' => (string) $project->getAttribute('id'),
            'tenant_id' => (string) $project->getAttribute('tenant_id'),
            'old_data' => json_encode(['pm_id' => $oldPm]),
            'new_data' => json_encode(['pm_id' => $newPm]),
            'ip_address' => request()->ip(),
            'user_agent' => request()->userAgent(),
            'route' => request()->path(),
            'method' => request()->method(),
            'meta' => json_encode(['source' => $source, 'actor_id' => $actorId]),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }
}
