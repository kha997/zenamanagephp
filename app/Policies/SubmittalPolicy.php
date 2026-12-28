<?php

declare(strict_types=1);

namespace App\Policies;

use App\Models\Submittal;
use App\Models\User;
use App\Support\Rbac\RbacProtection;

class SubmittalPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->hasPermission('submittal.view');
    }

    public function view(User $user, Submittal $submittal): bool
    {
        return $this->sameTenant($user, $submittal) && $user->hasPermission('submittal.view');
    }

    public function create(User $user): bool
    {
        return $user->hasPermission('submittal.create');
    }

    public function update(User $user, Submittal $submittal): bool
    {
        return $this->sameTenant($user, $submittal) && $user->hasPermission('submittal.edit') && $this->isOwn($user, $submittal);
    }

    public function submit(User $user, Submittal $submittal): bool
    {
        return $this->sameTenant($user, $submittal) && $user->hasPermission('submittal.submit') && $this->isOwn($user, $submittal);
    }

    public function startRevision(User $user, Submittal $submittal): bool
    {
        return $this->sameTenant($user, $submittal) && $user->hasPermission('submittal.submit') && $this->isOwn($user, $submittal);
    }

    public function approve(User $user, Submittal $submittal): bool
    {
        return $this->sameTenant($user, $submittal) && $user->hasPermission('submittal.approve');
    }

    public function reject(User $user, Submittal $submittal): bool
    {
        return $this->sameTenant($user, $submittal) && $user->hasPermission('submittal.reject');
    }

    public function delete(User $user, Submittal $submittal): bool
    {
        return $this->sameTenant($user, $submittal) && $user->hasPermission('submittal.delete');
    }

    /**
     * OWN-2026-024 S0.42 (Owner, "Cho xem và gửi"): editing and sending is for who created the submittal, or the company Owner.
     * Sending rewrites `submitted_by`; it only names the creator of a submittal made before `created_by` was filled in.
     */
    private function isOwn(User $user, Submittal $submittal): bool
    {
        $creator = (string) ($submittal->created_by ?? $submittal->submitted_by);

        return ($creator !== '' && strtolower($creator) === strtolower((string) $user->id)) || RbacProtection::hasOwnerAuthority($user);
    }

    private function sameTenant(User $user, Submittal $submittal): bool
    {
        return (string) $user->tenant_id === (string) $submittal->tenant_id;
    }
}
