<?php

declare(strict_types=1);

namespace App\Support;

use App\Models\ChangeRequest;
use App\Models\DesignItem;
use App\Models\Document;
use App\Models\Rfi;
use App\Models\SiteDiary;
use App\Models\Submittal;
use App\Models\User;
use App\Support\Rbac\RbacProtection;
use Illuminate\Database\Eloquent\Builder;

/**
 * OWN-2026-024 S0.13 — whether a user may open one record by its address. The same rule as the record's list page (S0.9):
 * - a site diary: its project is one the user leads or takes part in (DashboardProjectScope);
 * - a design item: as a site diary, or it is assigned to the user;
 * - a document: as a site diary, or the user uploaded it or is its designated approver.
 * - a change request (S0.30, Owner "Giới hạn"): as a site diary; who asked for it or decides it has no access of their own.
 * - an RFI or a submittal (S0.42): as a site diary; who created it or is named on it has no access of their own.
 * The company Owner (canonical Owner authority) opens any record of its own company. Anything that is not a User opens none.
 * The caller answers a record that fails this exactly like a missing one.
 *
 * S0.17 — the list*() methods narrow a list query to exactly the records the method of the same record would open.
 * S0.23 — listLinkedDocuments() is for documents shown inside another record (a project, change request or submittal).
 */
final class VisibleRecordScope
{
    public static function siteDiary(mixed $user, SiteDiary $diary): bool
    {
        return self::owner($user, (string) $diary->getAttribute('tenant_id')) || self::project($user, $diary->getAttribute('project_id'));
    }

    public static function designItem(mixed $user, DesignItem $item): bool
    {
        return self::owner($user, (string) $item->getAttribute('tenant_id'))
            || self::project($user, $item->getAttribute('project_id'))
            || self::is($user, $item->getAttribute('assigned_to'));
    }

    public static function document(mixed $user, Document $document): bool
    {
        return self::owner($user, (string) $document->getAttribute('tenant_id'))
            || self::project($user, $document->getAttribute('project_id'))
            || self::is($user, $document->getAttribute('uploaded_by'))
            || self::is($user, $document->getAttribute('approver_id'));
    }

    /** @param Builder<SiteDiary> $query */
    public static function listSiteDiaries(Builder $query, mixed $user): void
    {
        self::narrow($query, $user, []);
    }

    /**
     * S0.30: the one rule for reading, changing and deciding change requests; the permission of the action comes on top.
     *
     * @param Builder<ChangeRequest> $query
     */
    public static function listChangeRequests(Builder $query, mixed $user): void
    {
        self::narrow($query, $user, []);
    }

    /**
     * S0.42: the rule for reading and acting on RFIs; the permission of the action comes on top. One exception: whoever an RFI was
     * escalated to may resolve the escalation from outside the project (RfiController::resolveEscalation).
     *
     * @param Builder<Rfi> $query
     */
    public static function listRfis(Builder $query, mixed $user): void
    {
        self::narrow($query, $user, []);
    }

    /**
     * S0.42: as listRfis(), for submittals.
     *
     * @param Builder<Submittal> $query
     */
    public static function listSubmittals(Builder $query, mixed $user): void
    {
        self::narrow($query, $user, []);
    }

    /** @param Builder<DesignItem> $query */
    public static function listDesignItems(Builder $query, mixed $user): void
    {
        self::narrow($query, $user, ['assigned_to']);
    }

    /** @param Builder<Document> $query */
    public static function listDocuments(Builder $query, mixed $user): void
    {
        self::narrow($query, $user, ['uploaded_by', 'approver_id']);
    }

    /**
     * Documents shown inside another record: the ones the API would open for the user, that is `document.view` (the route and
     * policy code of GET api/zena/documents/{id}) and listDocuments().
     *
     * @template TDocument of \Illuminate\Database\Eloquent\Model
     *
     * @param Builder<TDocument> $query a query on the documents table
     */
    public static function listLinkedDocuments(Builder $query, mixed $user): void
    {
        if (!$user instanceof User || !$user->hasPermission('document.view')) {
            $query->whereRaw('1 = 0');

            return;
        }
        // A deleted document opens for nobody; Project::documents() uses a model without the soft-delete scope.
        $query->whereNull($query->qualifyColumn('deleted_at'));
        self::narrow($query, $user, ['uploaded_by', 'approver_id']);
    }

    /**
     * @template TModel of \Illuminate\Database\Eloquent\Model
     *
     * @param Builder<TModel> $query
     * @param list<string> $ownColumns columns that make the record the user's own, whatever its project
     */
    private static function narrow(Builder $query, mixed $user, array $ownColumns): void
    {
        if (!$user instanceof User || (string) $user->tenant_id === '') {
            $query->whereRaw('1 = 0');

            return;
        }
        $query->where($query->qualifyColumn('tenant_id'), (string) $user->tenant_id);
        if (RbacProtection::hasOwnerAuthority($user)) {
            return;
        }
        // One nested group, so the OR conditions cannot widen the caller's other filters.
        $query->where(static function (Builder $visible) use ($user, $ownColumns): void {
            $visible->whereIn($visible->qualifyColumn('project_id'), DashboardProjectScope::ids($user));
            foreach ($ownColumns as $column) {
                $visible->orWhere($visible->qualifyColumn($column), (string) $user->id);
            }
        });
    }

    private static function owner(mixed $user, string $tenantId): bool
    {
        return $user instanceof User
            && $tenantId !== ''
            && (string) $user->tenant_id === $tenantId
            && RbacProtection::hasOwnerAuthority($user);
    }

    private static function project(mixed $user, mixed $projectId): bool
    {
        return $user instanceof User && $projectId !== null && $projectId !== '' && DashboardProjectScope::allows($user, (string) $projectId);
    }

    private static function is(mixed $user, mixed $userId): bool
    {
        return $user instanceof User && $userId !== null && $userId !== '' && (string) $userId === (string) $user->id;
    }
}
