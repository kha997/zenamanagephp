<?php

declare(strict_types=1);

namespace App\Support;

use App\Models\Project;
use App\Models\SiteDiary;
use App\Models\User;
use App\Support\Rbac\RbacProtection;

/**
 * OWN-2026-024 S0.18 (Owner, 2026-12-19): who reviews a site diary. One rule for one diary (SiteDiaryPolicy) and for a
 * list page, so a list can ask once instead of once per row. Kept outside the policy so a web controller may use it
 * (deptrac: web controllers must not depend on policies).
 */
final class SiteDiaryReviewers
{
    /**
     * The ids, among $siteDiaries, this user may approve: a reviewer who wrote none of the diary.
     *
     * @param iterable<SiteDiary> $siteDiaries
     * @return list<string>
     */
    public static function approvable(User $user, iterable $siteDiaries): array
    {
        $unwritten = [];
        foreach ($siteDiaries as $siteDiary) {
            if (!$siteDiary->wasWrittenBy((string) $user->id)) {
                $unwritten[] = $siteDiary;
            }
        }

        return self::reviewable($user, $unwritten);
    }

    /**
     * Reviewers: the manager of the diary's own project, or the company Owner (canonical Owner authority). Both need
     * site_diary.approve.
     *
     * @param array<SiteDiary> $siteDiaries
     * @return list<string>
     */
    public static function reviewable(User $user, array $siteDiaries): array
    {
        if ($siteDiaries === [] || !$user->hasPermission('site_diary.approve')) {
            return [];
        }
        $owner = RbacProtection::hasOwnerAuthority($user);
        $ids = [];
        foreach ($siteDiaries as $siteDiary) {
            $project = $siteDiary->getRelationValue('project');
            if ((string) $user->tenant_id === (string) $siteDiary->getAttribute('tenant_id')
                && ($owner || ($project instanceof Project && TaskCreationAuthority::isProjectPm((string) $user->id, $project)))) {
                $ids[] = (string) $siteDiary->getKey();
            }
        }

        return $ids;
    }
}
