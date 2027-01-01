<?php

declare(strict_types=1);

namespace App\Models\Concerns;

use App\Support\TaskDependencyList;
use Illuminate\Support\Facades\Auth;

/**
 * OWN-2026-024 S0.59: a task is returned by many addresses, alone or inside a project or an assignment. Whatever returns it, its
 * array and JSON form gives the signed-in user only the dependencies the user may see. The attribute itself stays whole, so rules,
 * saves and TaskAudit (which reads the stored row) are not affected; work without a signed-in user (commands, queued jobs) gets
 * the whole list.
 */
trait NamesOnlySeenDependencies
{
    /** @return array<string, mixed> */
    public function attributesToArray()
    {
        $attributes = parent::attributesToArray();
        $user = Auth::user() ?? Auth::guard('api')->user();
        if ($user !== null && is_array($attributes['dependencies_json'] ?? null)) {
            $attributes['dependencies_json'] = TaskDependencyList::seenBy($user, $attributes['dependencies_json']);
        }

        return $attributes;
    }
}
