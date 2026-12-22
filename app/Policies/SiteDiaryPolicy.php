<?php

declare(strict_types=1);

namespace App\Policies;

use App\Models\SiteDiary;
use App\Models\User;
use App\Support\SiteDiaryReviewers;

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
        return SiteDiaryReviewers::approvable($user, [$siteDiary]) !== [];
    }

    /** Sending a submitted diary back for correction: the same reviewers. A reviewer may also take back a diary it wrote. */
    public function return(User $user, SiteDiary $siteDiary): bool
    {
        return $this->reviews($user, $siteDiary);
    }

    private function reviews(User $user, SiteDiary $siteDiary): bool
    {
        return SiteDiaryReviewers::reviewable($user, [$siteDiary]) !== [];
    }

    private function belongsToUserTenant(User $user, SiteDiary $siteDiary): bool
    {
        return (string) $user->tenant_id === (string) $siteDiary->tenant_id;
    }
}
