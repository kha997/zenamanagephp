<?php

declare(strict_types=1);

namespace App\Support;

use App\Models\DesignItem;
use App\Models\Document;
use App\Models\SiteDiary;
use App\Models\User;
use App\Support\Rbac\RbacProtection;

/**
 * OWN-2026-024 S0.13 — whether a user may open one record by its address. The same rule as the record's list page (S0.9):
 * - a site diary: its project is one the user leads or takes part in (DashboardProjectScope);
 * - a design item: as a site diary, or it is assigned to the user;
 * - a document: as a site diary, or the user uploaded it or is its designated approver.
 * The company Owner (canonical Owner authority) opens any record of its own company. Anything that is not a User opens none.
 * The caller answers a record that fails this exactly like a missing one.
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
