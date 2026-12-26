<?php

declare(strict_types=1);

namespace App\Http\Controllers\Web;

use App\Http\Controllers\Controller;
use App\Models\EventRecord;
use App\Models\Project;
use App\Support\SiteTime;
use Illuminate\Contracts\View\View;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;

class ActivityFeedPageController extends Controller
{
    public function index(Request $request): View
    {
        $tenantId = (string) Auth::user()?->tenant_id;

        $query = EventRecord::query()
            ->where('tenant_id', $tenantId)
            ->with('project:id,tenant_id,name,code', 'actor:id,name');

        if ($request->filled('project_id')) {
            $query->where('project_id', (string) $request->query('project_id'));
        }

        if ($request->filled('event_key')) {
            $escaped = str_replace(['%', '_'], ['\%', '\_'], (string) $request->query('event_key'));
            $query->where('event_key', 'like', '%' . $escaped . '%');
        }

        // OWN-2026-024 S0.36: a day is the day at the site, as the page shows it. A value that is no date filters nothing.
        $day = static function (mixed $value): ?Carbon {
            return is_string($value) && Carbon::hasFormat($value, 'Y-m-d') ? Carbon::parse($value) : null;
        };
        if (($from = $day($request->query('date_from'))) !== null) {
            $query->where('occurred_at', '>=', SiteTime::dayBounds($from)[0]);
        }

        if (($to = $day($request->query('date_to'))) !== null) {
            $query->where('occurred_at', '<=', SiteTime::dayBounds($to)[1]);
        }

        $events = $query
            ->orderByDesc('occurred_at')
            ->paginate(50)
            ->withQueryString();

        return view('activity-feed.index', [
            'events' => $events,
            'projects' => Project::query()
                ->where('tenant_id', $tenantId)
                ->orderBy('name')
                ->get(['id', 'tenant_id', 'name', 'code']),
        ]);
    }
}
