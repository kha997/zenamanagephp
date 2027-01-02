<?php

declare(strict_types=1);

namespace App\Models\Concerns;

use App\Support\TaskDependencyList;
use Illuminate\Support\Facades\Auth;

/**
 * OWN-2026-024 S0.59: a task is returned by many addresses, alone or inside a project or an assignment. Whatever returns it, its
 * array and JSON form names to the signed-in user only tasks the user may see: among those it waits for and, since S0.60, as its
 * parent (a hidden parent reads as none). The attributes themselves stay whole, so rules, saves and TaskAudit (which reads the
 * stored row) are not affected; work without a signed-in user (commands, queued jobs) gets everything.
 */
trait NamesOnlySeenTasks
{
    /** @return array<string, mixed> */
    public function attributesToArray()
    {
        $attributes = parent::attributesToArray();
        $user = Auth::user() ?? Auth::guard('api')->user();
        if ($user === null) {
            return $attributes;
        }
        if (is_array($attributes['dependencies_json'] ?? null)) {
            $attributes['dependencies_json'] = TaskDependencyList::seenBy($user, $attributes['dependencies_json']);
        }
        if (isset($attributes['parent_id'])) {
            $attributes['parent_id'] = TaskDependencyList::seenBy($user, [$attributes['parent_id']])[0] ?? null;
        }

        return $attributes;
    }
}
