<?php

declare(strict_types=1);

namespace App\Policies;

use App\Models\Project;
use App\Models\SiteDiary;
use App\Models\User;
use App\Support\Rbac\RbacProtection;
use App\Support\TaskCreationAuthority;

class SiteDiaryPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->hasPermission('site_diary.view');
    }

    public function view(User $user, SiteDiary $siteDiary): bool
    {
        return $this->belongsToUserTenant($user, $siteDiary)
            && $user->hasPermission('site_diary.view');
    }

    public function create(User $user): bool
    {
        return $user->hasPermission('site_diary.create');
    }

    public function update(User $user, SiteDiary $siteDiary): bool
    {
        return $this->belongsToUserTenant($user, $siteDiary)
            && $user->hasPermission('site_diary.create');
    }

    public function submit(User $user, SiteDiary $siteDiary): bool
    {
        return $this->belongsToUserTenant($user, $siteDiary)
            && $user->hasPermission('site_diary.create');
    }

    /** OWN-2026-024 S0.18 (Owner, 2026-12-19): a reviewer of the project, never a person who wrote any of the diary. */
    public function approve(User $user, SiteDiary $siteDiary): bool
    {
        return self::approvable($user, [$siteDiary]) !== [];
    }

    /** Sending a submitted diary back for correction: the same reviewers. A reviewer may also take back a diary it wrote. */
    public function return(User $user, SiteDiary $siteDiary): bool
    {
        return $this->reviews($user, $siteDiary);
    }

    private function reviews(User $user, SiteDiary $siteDiary): bool
    {
        return self::reviewable($user, [$siteDiary]) !== [];
    }

    /**
     * The ids, among $siteDiaries, this user may approve. One rule for one diary and for a list, so a list page can ask once
     * instead of once per row.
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
    private static function reviewable(User $user, array $siteDiaries): array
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

    private function belongsToUserTenant(User $user, SiteDiary $siteDiary): bool
    {
        return (string) $user->tenant_id === (string) $siteDiary->tenant_id;
    }
}
