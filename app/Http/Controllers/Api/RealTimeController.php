<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Models\EventRecord;
use App\Models\Notification;
use App\Models\Task;
use App\Models\User;
use App\Support\DashboardProjectScope;
use App\Support\SiteTime;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request as HttpRequest;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/**
 * Real-time Controller.
 *
 * Handles real-time features including activity feeds, notifications, and WebSocket authentication
 *
 * OWN-2026-024 S0.39/S0.41: only the activity feed and its statistics work and have an address. The other methods never worked
 * (they name a class `Request` that does not exist) and their addresses were removed. Do not bring them back by importing it:
 * `sendCustomNotification` checks neither a permission nor the recipient, and the user activities are invented.
 */
class RealTimeController extends BaseApiController
{
    /** As many events as the overview page shows to somebody without the permission of the full activity log. */
    private const LATEST_EVENTS = 8;

    private const FULL_LOG_PERMISSION = 'event-record.view';

    /**
     * Get project activity feed.
     */
    public function getProjectActivityFeed(HttpRequest $request, string $projectId): JsonResponse
    {
        try {
            $user = Auth::user();

            if (!$user instanceof User) {
                return $this->errorResponse('Unauthorized', 401);
            }

            // OWN-2026-024 S0.39: only a project the user may see; a hidden one answers like a missing one.
            if (!DashboardProjectScope::allowsFor($user, $projectId)) {
                return $this->errorResponse('Project not found', 404);
            }

            $limit = min(max($request->integer('limit', 50), 1), 100);
            $offset = max($request->integer('offset'), 0);

            // One more than asked for tells whether there are more.
            $activities = $user->hasPermission(self::FULL_LOG_PERMISSION)
                ? $this->getProjectActivities((string) $user->tenant_id, $projectId, $limit + 1, $offset)
                : array_slice($this->getProjectActivities((string) $user->tenant_id, $projectId, self::LATEST_EVENTS, 0), $offset, $limit + 1);

            return $this->successResponse([
                'project_id' => $projectId,
                'activities' => array_slice($activities, 0, $limit),
                'has_more' => count($activities) > $limit,
            ]);
        } catch (\Exception $e) {
            Log::error('Error getting project activity feed', [
                'project_id' => $projectId,
                'error' => $e->getMessage(),
            ]);

            return $this->errorResponse('Failed to get activity feed', 500);
        }
    }

    /**
     * Get notification history.
     */
    public function getNotificationHistory(Request $request, string $projectId): JsonResponse
    {
        try {
            $user = Auth::user();

            if (!$user) {
                return $this->errorResponse('Unauthorized', 401);
            }

            $limit = $request->input('limit', 50);
            $offset = $request->input('offset', 0);

            $notifications = Notification::where('user_id', $user->id)
                ->where('project_id', $projectId)
                ->orderBy('created_at', 'desc')
                ->limit($limit)
                ->offset($offset)
                ->get();

            return $this->successResponse([
                'project_id' => $projectId,
                'notifications' => $notifications,
                'has_more' => $notifications->count() === $limit,
            ]);
        } catch (\Exception $e) {
            Log::error('Error getting notification history', [
                'project_id' => $projectId,
                'error' => $e->getMessage(),
            ]);

            return $this->errorResponse('Failed to get notification history', 500);
        }
    }

    /**
     * Get activity statistics.
     */
    public function getActivityStatistics(HttpRequest $request, string $projectId): JsonResponse
    {
        try {
            $user = Auth::user();

            if (!$user instanceof User) {
                return $this->errorResponse('Unauthorized', 401);
            }

            // OWN-2026-024 S0.39: only a project the user may see; a hidden one answers like a missing one.
            if (!DashboardProjectScope::allowsFor($user, $projectId)) {
                return $this->errorResponse('Project not found', 404);
            }

            $stats = [
                'total_tasks' => Task::where('project_id', $projectId)->count(),
                'completed_tasks' => Task::where('project_id', $projectId)
                    ->where('status', 'completed')->count(),
                'active_tasks' => Task::where('project_id', $projectId)
                    ->where('status', 'in_progress')->count(),
                'overdue_tasks' => Task::where('project_id', $projectId)
                    ->where('end_date', '<', SiteTime::today()->toDateString())
                    ->whereNotIn('status', [Task::STATUS_COMPLETED, Task::STATUS_CANCELLED])->count(),
                // Last 24 hours; without the permission of the full log, only as far as the feed shows.
                'recent_activities' => min(
                    $this->getRecentActivityCount((string) $user->tenant_id, $projectId, 24),
                    $user->hasPermission(self::FULL_LOG_PERMISSION) ? PHP_INT_MAX : self::LATEST_EVENTS
                ),
                // The user's own.
                'notifications_sent' => Notification::where('project_id', $projectId)->where('user_id', $user->id)
                    ->where('created_at', '>=', now()->subDay())->count(),
            ];

            return $this->successResponse($stats);
        } catch (\Exception $e) {
            Log::error('Error getting activity statistics', [
                'project_id' => $projectId,
                'error' => $e->getMessage(),
            ]);

            return $this->errorResponse('Failed to get activity statistics', 500);
        }
    }

    /**
     * Get user recent activities.
     */
    public function getUserRecentActivities(Request $request): JsonResponse
    {
        try {
            $user = Auth::user();

            if (!$user) {
                return $this->errorResponse('Unauthorized', 401);
            }

            $limit = $request->input('limit', 20);
            $hours = $request->input('hours', 24);

            $activities = $this->getUserActivities($user->id, $limit, $hours);

            return $this->successResponse([
                'user_id' => $user->id,
                'activities' => $activities,
                'period_hours' => $hours,
            ]);
        } catch (\Exception $e) {
            Log::error('Error getting user recent activities', [
                'user_id' => $user->id ?? 'unknown',
                'error' => $e->getMessage(),
            ]);

            return $this->errorResponse('Failed to get recent activities', 500);
        }
    }

    /**
     * Get user notification preferences.
     */
    public function getNotificationPreferences(Request $request): JsonResponse
    {
        try {
            $user = Auth::user();

            if (!$user) {
                return $this->errorResponse('Unauthorized', 401);
            }

            $preferences = Cache::get("notification_preferences_{$user->id}", [
                'email' => true,
                'push' => true,
                'sms' => false,
                'project_updates' => true,
                'task_assignments' => true,
                'deadline_reminders' => true,
                'system_alerts' => true,
                'frequency' => 'immediate', // immediate, daily, weekly
            ]);

            return $this->successResponse([
                'user_id' => $user->id,
                'preferences' => $preferences,
            ]);
        } catch (\Exception $e) {
            Log::error('Error getting notification preferences', [
                'user_id' => $user->id ?? 'unknown',
                'error' => $e->getMessage(),
            ]);

            return $this->errorResponse('Failed to get notification preferences', 500);
        }
    }

    /**
     * Update user notification preferences.
     */
    public function updateNotificationPreferences(Request $request): JsonResponse
    {
        try {
            $user = Auth::user();

            if (!$user) {
                return $this->errorResponse('Unauthorized', 401);
            }

            $request->validate([
                'email' => 'boolean',
                'push' => 'boolean',
                'sms' => 'boolean',
                'project_updates' => 'boolean',
                'task_assignments' => 'boolean',
                'deadline_reminders' => 'boolean',
                'system_alerts' => 'boolean',
                'frequency' => 'in:immediate,daily,weekly',
            ]);

            $preferences = $request->only([
                'email', 'push', 'sms', 'project_updates',
                'task_assignments', 'deadline_reminders', 'system_alerts', 'frequency',
            ]);

            Cache::put("notification_preferences_{$user->id}", $preferences, 86400); // 24 hours

            return $this->successResponse([
                'user_id' => $user->id,
                'preferences' => $preferences,
            ], 'Notification preferences updated successfully');
        } catch (\Exception $e) {
            Log::error('Error updating notification preferences', [
                'user_id' => $user->id ?? 'unknown',
                'error' => $e->getMessage(),
            ]);

            return $this->errorResponse('Failed to update notification preferences', 500);
        }
    }

    /**
     * Send custom notification.
     */
    public function sendCustomNotification(Request $request): JsonResponse
    {
        try {
            $user = Auth::user();

            if (!$user) {
                return $this->errorResponse('Unauthorized', 401);
            }

            $request->validate([
                'recipient_id' => 'required|string',
                'title' => 'required|string|max:255',
                'message' => 'required|string|max:1000',
                'type' => 'required|in:info,warning,error,success',
                'priority' => 'in:low,medium,high,urgent',
                'project_id' => 'nullable|string',
            ]);

            $notification = Notification::create([
                'user_id' => $request->input('recipient_id'),
                'project_id' => $request->input('project_id'),
                'type' => $request->input('type'),
                'title' => $request->input('title'),
                'message' => $request->input('message'),
                'priority' => $request->input('priority', 'medium'),
                'created_by' => $user->id,
            ]);

            // Broadcast the notification
            $this->broadcastNotification($notification);

            return $this->successResponse([
                'notification_id' => $notification->id,
                'recipient_id' => $notification->user_id,
                'title' => $notification->title,
            ], 'Custom notification sent successfully');
        } catch (\Exception $e) {
            Log::error('Error sending custom notification', [
                'error' => $e->getMessage(),
            ]);

            return $this->errorResponse('Failed to send notification', 500);
        }
    }

    /**
     * Get WebSocket authentication token.
     */
    public function getWebSocketAuth(Request $request): JsonResponse
    {
        try {
            $user = Auth::user();

            if (!$user) {
                return $this->errorResponse('Unauthorized', 401);
            }

            // Generate a temporary token for WebSocket authentication
            $token = base64_encode(json_encode([
                'user_id' => $user->id,
                'tenant_id' => $user->tenant_id,
                'expires_at' => now()->addMinutes(30)->timestamp,
                'nonce' => uniqid(),
            ]));

            Cache::put("websocket_auth_{$token}", $user->id, 1800); // 30 minutes

            return $this->successResponse([
                'token' => $token,
                'expires_in' => 1800, // 30 minutes
                'websocket_url' => config('websocket.url', 'ws://localhost:6001'),
            ]);
        } catch (\Exception $e) {
            Log::error('Error generating WebSocket auth token', [
                'user_id' => $user->id ?? 'unknown',
                'error' => $e->getMessage(),
            ]);

            return $this->errorResponse('Failed to generate WebSocket token', 500);
        }
    }

    /**
     * Get connection status.
     */
    public function getConnectionStatus(Request $request): JsonResponse
    {
        try {
            $user = Auth::user();

            if (!$user) {
                return $this->errorResponse('Unauthorized', 401);
            }

            $status = [
                'websocket' => $this->checkWebSocketStatus($user->id),
                'sse' => $this->checkSSEStatus($user->id),
                'redis' => $this->checkRedisStatus(),
                'last_seen' => Cache::get("user_last_seen_{$user->id}", null),
            ];

            return $this->successResponse($status);
        } catch (\Exception $e) {
            Log::error('Error getting connection status', [
                'user_id' => $user->id ?? 'unknown',
                'error' => $e->getMessage(),
            ]);

            return $this->errorResponse('Failed to get connection status', 500);
        }
    }

    /**
     * What was recorded in the project, newest first: the same events, with the same details, as on the overview page.
     *
     * @return list<array<string, mixed>>
     */
    private function getProjectActivities(string $tenantId, string $projectId, int $limit, int $offset): array
    {
        $events = EventRecord::query()
            ->where('tenant_id', $tenantId)
            ->where('project_id', $projectId)
            ->with('actor:id,name');
        $events->orderByDesc('occurred_at')->orderByDesc('id')->offset($offset)->limit($limit);

        $activities = [];
        foreach ($events->get() as $event) {
            $actor = $event->getRelation('actor');
            $occurredAt = $event->getAttribute('occurred_at');
            $activities[] = [
                'id' => (string) $event->getKey(),
                'type' => $event->getAttribute('event_key'),
                'description' => $event->getAttribute('event_key'),
                'user' => $actor instanceof User ? $actor->name : null,
                'timestamp' => $occurredAt instanceof \DateTimeInterface ? Carbon::instance($occurredAt)->toISOString() : null,
            ];
        }

        return $activities;
    }

    /**
     * Number of events recorded in the project in the last $hours hours.
     */
    private function getRecentActivityCount(string $tenantId, string $projectId, int $hours): int
    {
        return EventRecord::query()
            ->where('tenant_id', $tenantId)
            ->where('project_id', $projectId)
            ->where('occurred_at', '>=', now()->subHours($hours))
            ->count();
    }

    /**
     * Get user activities (mock implementation).
     */
    private function getUserActivities(string $userId, int $limit, int $hours): array
    {
        // Mock implementation
        return [
            [
                'id' => '1',
                'type' => 'login',
                'description' => 'Logged into system',
                'timestamp' => now()->subMinutes(10)->toISOString(),
            ],
            [
                'id' => '2',
                'type' => 'task_viewed',
                'description' => 'Viewed task: "Design Review"',
                'timestamp' => now()->subMinutes(20)->toISOString(),
            ],
        ];
    }

    /**
     * Broadcast notification.
     */
    private function broadcastNotification(Notification $notification): void
    {
        try {
            // Use Redis pub/sub to communicate with WebSocket server
            Cache::store('redis')->publish('websocket_broadcast', json_encode([
                'user_id' => $notification->user_id,
                'message' => [
                    'type' => 'notification',
                    'data' => [
                        'id' => $notification->id,
                        'type' => $notification->type,
                        'title' => $notification->title,
                        'message' => $notification->message,
                        'priority' => $notification->priority,
                        'created_at' => $notification->created_at->toISOString(),
                    ],
                ],
            ]));
        } catch (\Exception $e) {
            Log::error('Error broadcasting notification', [
                'notification_id' => $notification->id,
                'error' => $e->getMessage(),
            ]);
        }
    }

    /**
     * Check WebSocket status.
     */
    private function checkWebSocketStatus(string $userId): bool
    {
        // Check if user has active WebSocket connection
        return Cache::has("websocket_connection_{$userId}");
    }

    /**
     * Check SSE status.
     */
    private function checkSSEStatus(string $userId): bool
    {
        // Check if user has active SSE connection
        return Cache::has("sse_connection_{$userId}");
    }

    /**
     * Check Redis status.
     */
    private function checkRedisStatus(): bool
    {
        try {
            Cache::store('redis')->get('test');

            return true;
        } catch (\Exception $e) {
            return false;
        }
    }
}
