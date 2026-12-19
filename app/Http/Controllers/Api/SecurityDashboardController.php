<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\SecurityMonitoringService;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Security Dashboard Controller.
 *
 * Provides security monitoring and analytics
 */
class SecurityDashboardController extends Controller
{
    private SecurityMonitoringService $securityMonitoringService;

    public function __construct(SecurityMonitoringService $securityMonitoringService)
    {
        $this->securityMonitoringService = $securityMonitoringService;
    }

    /**
     * Get security overview.
     */
    public function getSecurityOverview(Request $request): JsonResponse
    {
        if (($company = $this->readerCompany($request)) === null) {
            return $this->notACompanyReader();
        }

        try {
            $overview = [
                'total_users' => $this->getTotalUsers($company),
                'active_users' => $this->getActiveUsers($company),
                'failed_logins_24h' => $this->getFailedLogins24h($company),
                'suspicious_activities_24h' => $this->getSuspiciousActivities24h($company),
                'security_events_24h' => $this->getSecurityEvents24h($company),
                'mfa_enabled_users' => $this->getMFAEnabledUsers($company),
                'unverified_users' => $this->getUnverifiedUsers($company),
                'last_security_scan' => $this->getLastSecurityScan(),
            ];

            return response()->json([
                'status' => 'success',
                'data' => $overview,
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'status' => 'error',
                'message' => 'Failed to get security overview: ' . $e->getMessage(),
            ], 500);
        }
    }

    /**
     * Get security events timeline.
     */
    public function getSecurityEventsTimeline(Request $request): JsonResponse
    {
        // OWN-2026-024 SEC-Q1: refused before any service call unless the reader belongs to a company (the service methods
        // do not exist yet; any implementation must take this company).
        if ($this->readerCompany($request) === null) {
            return $this->notACompanyReader();
        }

        try {
            $request->validate([
                'days' => 'nullable|integer|min:1|max:30',
                'event_type' => 'nullable|string|in:login_failure,suspicious_request,file_upload,admin_action,unusual_login',
            ]);

            $days = $request->input('days', 7);
            $eventType = $request->input('event_type');

            $events = $this->securityMonitoringService->getSecurityEventsTimeline($days, $eventType);

            return response()->json([
                'status' => 'success',
                'data' => $events,
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'status' => 'error',
                'message' => 'Failed to get security events timeline: ' . $e->getMessage(),
            ], 500);
        }
    }

    /**
     * Get failed login attempts.
     */
    public function getFailedLoginAttempts(Request $request): JsonResponse
    {
        // OWN-2026-024 SEC-Q1: refused before any service call unless the reader belongs to a company (the service methods
        // do not exist yet; any implementation must take this company).
        if ($this->readerCompany($request) === null) {
            return $this->notACompanyReader();
        }

        try {
            $request->validate([
                'days' => 'nullable|integer|min:1|max:30',
                'limit' => 'nullable|integer|min:1|max:100',
            ]);

            $days = $request->input('days', 7);
            $limit = $request->input('limit', 50);

            $attempts = $this->securityMonitoringService->getFailedLoginAttempts($days, $limit);

            return response()->json([
                'status' => 'success',
                'data' => $attempts,
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'status' => 'error',
                'message' => 'Failed to get failed login attempts: ' . $e->getMessage(),
            ], 500);
        }
    }

    /**
     * Get suspicious activities.
     */
    public function getSuspiciousActivities(Request $request): JsonResponse
    {
        // OWN-2026-024 SEC-Q1: refused before any service call unless the reader belongs to a company (the service methods
        // do not exist yet; any implementation must take this company).
        if ($this->readerCompany($request) === null) {
            return $this->notACompanyReader();
        }

        try {
            $request->validate([
                'days' => 'nullable|integer|min:1|max:30',
                'limit' => 'nullable|integer|min:1|max:100',
            ]);

            $days = $request->input('days', 7);
            $limit = $request->input('limit', 50);

            $activities = $this->securityMonitoringService->getSuspiciousActivities($days, $limit);

            return response()->json([
                'status' => 'success',
                'data' => $activities,
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'status' => 'error',
                'message' => 'Failed to get suspicious activities: ' . $e->getMessage(),
            ], 500);
        }
    }

    /**
     * Get user security status.
     */
    public function getUserSecurityStatus(Request $request): JsonResponse
    {
        // OWN-2026-024 SEC-Q1: refused before any service call unless the reader belongs to a company (the service methods
        // do not exist yet; any implementation must take this company).
        if ($this->readerCompany($request) === null) {
            return $this->notACompanyReader();
        }

        try {
            $request->validate([
                'user_id' => 'nullable|string',
                'limit' => 'nullable|integer|min:1|max:100',
            ]);

            $userId = $request->input('user_id');
            $limit = $request->input('limit', 50);

            $status = $this->securityMonitoringService->getUserSecurityStatus($userId, $limit);

            return response()->json([
                'status' => 'success',
                'data' => $status,
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'status' => 'error',
                'message' => 'Failed to get user security status: ' . $e->getMessage(),
            ], 500);
        }
    }

    /**
     * Get security recommendations.
     */
    public function getSecurityRecommendations(Request $request): JsonResponse
    {
        // OWN-2026-024 SEC-Q1: see getSecurityEventsTimeline().
        if ($this->readerCompany($request) === null) {
            return $this->notACompanyReader();
        }

        try {
            $recommendations = $this->securityMonitoringService->getSecurityRecommendations();

            return response()->json([
                'status' => 'success',
                'data' => $recommendations,
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'status' => 'error',
                'message' => 'Failed to get security recommendations: ' . $e->getMessage(),
            ], 500);
        }
    }

    /**
     * Get security alerts.
     */
    public function getSecurityAlerts(Request $request): JsonResponse
    {
        // OWN-2026-024 SEC-Q1: refused before any service call unless the reader belongs to a company (the service methods
        // do not exist yet; any implementation must take this company).
        if ($this->readerCompany($request) === null) {
            return $this->notACompanyReader();
        }

        try {
            $request->validate([
                'severity' => 'nullable|string|in:low,medium,high,critical',
                'limit' => 'nullable|integer|min:1|max:100',
            ]);

            $severity = $request->input('severity');
            $limit = $request->input('limit', 50);

            $alerts = $this->securityMonitoringService->getSecurityAlerts($severity, $limit);

            return response()->json([
                'status' => 'success',
                'data' => $alerts,
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'status' => 'error',
                'message' => 'Failed to get security alerts: ' . $e->getMessage(),
            ], 500);
        }
    }

    /**
     * Get security metrics.
     */
    public function getSecurityMetrics(Request $request): JsonResponse
    {
        try {
            $request->validate([
                'period' => 'nullable|string|in:1h,24h,7d,30d',
            ]);

            $period = $request->input('period', '24h');
            if (($company = $this->readerCompany($request)) === null) {
                return $this->notACompanyReader();
            }

            $metrics = [
                'login_success_rate' => $this->getLoginSuccessRate($period, $company),
                'mfa_adoption_rate' => $this->getMFAAdoptionRate($company),
                'password_strength_score' => $this->getPasswordStrengthScore(),
                'security_events_trend' => $this->getSecurityEventsTrend($period, $company),
                'user_activity_score' => $this->getUserActivityScore($period, $company),
                'threat_level' => $this->getThreatLevel($period, $company),
            ];

            return response()->json([
                'status' => 'success',
                'data' => $metrics,
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'status' => 'error',
                'message' => 'Failed to get security metrics: ' . $e->getMessage(),
            ], 500);
        }
    }

    /**
     * Export security report.
     */
    public function exportSecurityReport(Request $request): JsonResponse
    {
        try {
            $request->validate([
                'format' => 'nullable|string|in:json,csv,pdf',
                'period' => 'nullable|string|in:1h,24h,7d,30d',
                'include_details' => 'nullable|boolean',
            ]);

            $format = $request->input('format', 'json');
            $period = $request->input('period', '7d');
            $includeDetails = $request->input('include_details', false);
            $days = match ($period) {
                '1h' => 1,
                '24h' => 1,
                '7d' => 7,
                '30d' => 30,
                default => 7,
            };

            if (($company = $this->readerCompany($request)) === null) {
                return $this->notACompanyReader();
            }
            $report = $this->securityMonitoringService->generateSecurityReport($days, $company);

            return response()->json([
                'status' => 'success',
                'data' => [
                    'report' => $report,
                    'format' => $format,
                    'period' => $period,
                    'generated_at' => now()->toISOString(),
                ],
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'status' => 'error',
                'message' => 'Failed to export security report: ' . $e->getMessage(),
            ], 500);
        }
    }

    /*
    |--------------------------------------------------------------------------
    | Helper Methods
    |--------------------------------------------------------------------------
    */

    /**
     * OWN-2026-024 SEC-Q1: the company whose figures the current request may see — the authenticated reader's own company,
     * never a request value. Every helper below counts only rows of this company (users.tenant_id / audit_logs.tenant_id),
     * and its cache keys carry the company, so one company's figures can never feed another's. A platform-wide report needs
     * its own Platform Operator route and grant; none is opened here.
     */
    private function readerCompany(Request $request): ?string
    {
        $company = trim((string) ($request->user()->tenant_id ?? ''));
        $context = trim((string) ($request->attributes->get('tenant_id') ?? ''));

        return $company === '' || ($context !== '' && $context !== $company) ? null : $company;
    }

    private function notACompanyReader(): JsonResponse
    {
        return response()->json([
            'status' => 'error',
            'message' => 'The security report is only available to a user of a company.',
        ], 403);
    }

    private function scopedCompany(string $company): string
    {
        if (trim($company) === '') {
            throw new \LogicException('OWN-2026-024 SEC-Q1: security figures need the reader\'s company.');
        }

        return $company;
    }

    private function users(string $company): \Illuminate\Database\Query\Builder
    {
        return DB::table('users')->where('tenant_id', $this->scopedCompany($company));
    }

    private function events(string $company): \Illuminate\Database\Query\Builder
    {
        return DB::table('audit_logs')->where('tenant_id', $this->scopedCompany($company));
    }

    private function cacheKey(string $name, string $company): string
    {
        return $name . ':' . $this->scopedCompany($company);
    }

    private function getTotalUsers(string $company): int
    {
        return Cache::remember($this->cacheKey('security_total_users', $company), 300, function () use ($company) {
            return $this->users($company)->count();
        });
    }

    private function getActiveUsers(string $company): int
    {
        return Cache::remember($this->cacheKey('security_active_users', $company), 300, function () use ($company) {
            return $this->users($company)
                ->where('is_active', true)
                ->where('last_login_at', '>=', Carbon::now()->subDays(30))
                ->count();
        });
    }

    private function getFailedLogins24h(string $company): int
    {
        return Cache::remember($this->cacheKey('security_failed_logins_24h', $company), 300, function () use ($company) {
            return $this->events($company)
                ->where('action', 'login_failure')
                ->where('created_at', '>=', Carbon::now()->subDay())
                ->count();
        });
    }

    private function getSuspiciousActivities24h(string $company): int
    {
        return Cache::remember($this->cacheKey('security_suspicious_activities_24h', $company), 300, function () use ($company) {
            return $this->events($company)
                ->where('action', 'suspicious_request')
                ->where('created_at', '>=', Carbon::now()->subDay())
                ->count();
        });
    }

    private function getSecurityEvents24h(string $company): int
    {
        return Cache::remember($this->cacheKey('security_events_24h', $company), 300, function () use ($company) {
            return $this->events($company)
                ->whereIn('action', ['login_failure', 'suspicious_request', 'file_upload', 'admin_action', 'unusual_login'])
                ->where('created_at', '>=', Carbon::now()->subDay())
                ->count();
        });
    }

    private function getMFAEnabledUsers(string $company): int
    {
        return Cache::remember($this->cacheKey('security_mfa_enabled_users', $company), 300, function () use ($company) {
            return $this->users($company)
                ->where('mfa_enabled', true)
                ->count();
        });
    }

    private function getUnverifiedUsers(string $company): int
    {
        return Cache::remember($this->cacheKey('security_unverified_users', $company), 300, function () use ($company) {
            return $this->users($company)
                ->where('email_verified', false)
                ->where('created_at', '<', Carbon::now()->subDays(1))
                ->count();
        });
    }

    private function getLastSecurityScan(): ?string
    {
        return Cache::get('last_security_scan');
    }

    private function getLoginSuccessRate(string $period, string $company): float
    {
        $startTime = match ($period) {
            '1h' => Carbon::now()->subHour(),
            '24h' => Carbon::now()->subDay(),
            '7d' => Carbon::now()->subWeek(),
            '30d' => Carbon::now()->subMonth(),
            default => Carbon::now()->subDay(),
        };

        $totalLogins = $this->events($company)
            ->whereIn('action', ['login_success', 'login_failure'])
            ->where('created_at', '>=', $startTime)
            ->count();

        $successfulLogins = $this->events($company)
            ->where('action', 'login_success')
            ->where('created_at', '>=', $startTime)
            ->count();

        return $totalLogins > 0 ? ($successfulLogins / $totalLogins) * 100 : 0;
    }

    private function getMFAAdoptionRate(string $company): float
    {
        $totalUsers = $this->getTotalUsers($company);
        $mfaUsers = $this->getMFAEnabledUsers($company);

        return $totalUsers > 0 ? ($mfaUsers / $totalUsers) * 100 : 0;
    }

    private function getPasswordStrengthScore(): float
    {
        // This would require analyzing password hashes
        // For now, return a placeholder value
        return 85.0;
    }

    private function getSecurityEventsTrend(string $period, string $company): array
    {
        $startTime = match ($period) {
            '1h' => Carbon::now()->subHour(),
            '24h' => Carbon::now()->subDay(),
            '7d' => Carbon::now()->subWeek(),
            '30d' => Carbon::now()->subMonth(),
            default => Carbon::now()->subDay(),
        };

        $events = $this->events($company)
            ->whereIn('action', ['login_failure', 'suspicious_request', 'file_upload', 'admin_action', 'unusual_login'])
            ->where('created_at', '>=', $startTime)
            ->selectRaw('DATE(created_at) as date, COUNT(*) as count')
            ->groupBy('date')
            ->orderBy('date')
            ->get();

        return $events->map(function ($event) {
            return [
                'date' => $event->date,
                'count' => $event->count,
            ];
        })->toArray();
    }

    private function getUserActivityScore(string $period, string $company): float
    {
        $startTime = match ($period) {
            '1h' => Carbon::now()->subHour(),
            '24h' => Carbon::now()->subDay(),
            '7d' => Carbon::now()->subWeek(),
            '30d' => Carbon::now()->subMonth(),
            default => Carbon::now()->subDay(),
        };

        $activeUsers = $this->users($company)
            ->where('last_login_at', '>=', $startTime)
            ->count();

        $totalUsers = $this->getTotalUsers($company);

        return $totalUsers > 0 ? ($activeUsers / $totalUsers) * 100 : 0;
    }

    private function getThreatLevel(string $period, string $company): string
    {
        $startTime = match ($period) {
            '1h' => Carbon::now()->subHour(),
            '24h' => Carbon::now()->subDay(),
            '7d' => Carbon::now()->subWeek(),
            '30d' => Carbon::now()->subMonth(),
            default => Carbon::now()->subDay(),
        };

        $threatCount = $this->events($company)
            ->whereIn('action', ['suspicious_request', 'unusual_login'])
            ->where('created_at', '>=', $startTime)
            ->count();

        return match (true) {
            $threatCount >= 100 => 'Critical',
            $threatCount >= 50 => 'High',
            $threatCount >= 20 => 'Medium',
            $threatCount >= 5 => 'Low',
            default => 'Minimal',
        };
    }
}
