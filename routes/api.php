<?php

declare(strict_types=1);

use App\Http\Controllers\Api\AnalyticsController;
use App\Http\Controllers\Api\BulkOperationsController;
use App\Http\Controllers\Api\ComponentController;
use App\Http\Controllers\Api\ExportController;
use App\Http\Controllers\Api\ProductionReadinessController;
use App\Http\Controllers\Api\ProjectController;
use App\Http\Controllers\Api\Public\HealthController as PublicHealthController;
use App\Http\Controllers\Api\Public\SystemHealthController;
use App\Http\Controllers\Api\SecurityDashboardController;
use App\Http\Controllers\Api\SSOController;
use App\Http\Controllers\Api\SupportDocumentationController;
use App\Http\Controllers\Api\SupportTicketController;
use App\Http\Controllers\Api\TaskAssignmentController;
use App\Http\Controllers\Api\TaskController;
use App\Http\Controllers\Auth\PasswordResetController;
use App\Http\Controllers\HealthCheckController;
use App\Http\Controllers\UserController;
use App\Http\Controllers\UserControllerV2;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Src\CoreProject\Controllers\BaselineController;
use Src\CoreProject\Controllers\WorkTemplateController;
use Src\InteractionLogs\Controllers\InteractionLogController;
use Src\RBAC\Controllers\AuthController;
use Src\WorkTemplate\Controllers\TemplateController;

/*
|--------------------------------------------------------------------------
| API Routes
|--------------------------------------------------------------------------
|
| Here is where you can register API routes for your application. These
| routes are loaded by the RouteServiceProvider within a group which
| is assigned the "api" middleware group. Enjoy building your API!
|
*/

// Health check endpoints
Route::get('/health', function () {
    return response()->json([
        'status' => 'success',
        'data' => [
            'service' => 'Z.E.N.A Project Management API',
            'version' => '1.0.0',
            'timestamp' => now()->toISOString(),
            'environment' => app()->environment(),
            'laravel_version' => app()->version(),
            'database' => 'connected',
            'services' => [
                'database' => 'ok',
                'cache' => 'ok',
                'queue' => 'ok',
            ],
        ],
    ]);
});

Route::get('/health/detailed', [SystemHealthController::class, 'detailed']);
Route::get('/health/performance', [SystemHealthController::class, 'performance']);

Route::get('/v1/health', function () {
    return response()->json([
        'status' => 'success',
        'data' => [
            'service' => 'Z.E.N.A Project Management API',
            'version' => '1.0.0',
            'timestamp' => now()->toISOString(),
            'environment' => app()->environment(),
            'laravel_version' => app()->version(),
            'database' => 'connected',
            'services' => [
                'database' => 'ok',
                'cache' => 'ok',
                'queue' => 'ok',
            ],
        ],
    ]);
});

Route::get('/status', function () {
    return response()->json([
        'status' => 'running',
        'message' => 'ZENA Manage API is running',
        'timestamp' => now()->toISOString(),
    ]);
});

Route::prefix('v1/public')
    ->middleware([\App\Http\Middleware\ComprehensiveRateLimitMiddleware::class . ':public'])
    ->group(function () {
        Route::get('/health', [PublicHealthController::class, 'liveness']);
        Route::get('/health/liveness', [PublicHealthController::class, 'liveness']);
        Route::get('/health/readiness', [HealthCheckController::class, 'readiness']);
        Route::get('/production/ready', [ProductionReadinessController::class, 'check']);
    });

// API information endpoint
Route::get('/info', function () {
    $version = 'v1';
    $serviceName = 'Z.E.N.A Project Management API';

    return response()->json([
        'status' => [
            'version' => $version,
            'name' => $serviceName,
            'environment' => app()->environment(),
            'timestamp' => now()->toISOString(),
        ],
        'data' => [
            'name' => $serviceName,
            'version' => $version,
            'description' => $serviceName,
            'features' => [
                'authentication' => 'JWT',
                'response_format' => 'JSend',
                'pagination' => 'cursor_based',
                'localization' => 'vi',
            ],
        ],
    ]);
});

Route::middleware(['auth:sanctum', 'tenant.isolation'])->group(function () {
    Route::get('/user', [AuthController::class, 'me']);
    Route::get('/projects', [ProjectController::class, 'index']);
    Route::get('/tasks', [TaskController::class, 'index']);
});

/*
|--------------------------------------------------------------------------
| API v1 Routes
|--------------------------------------------------------------------------
*/

// API v1 Routes (prefix removed - already handled by RouteServiceProvider)
Route::group([], function () {
    // Simple test route
    Route::group([], function () {
        /*
        |--------------------------------------------------------------------------
        | Authentication Routes (Public)
        |--------------------------------------------------------------------------
        */
        Route::prefix('auth')->group(function () {
            Route::middleware(['rate.limit:auth'])->group(function () {
                Route::post('login', [\App\Http\Controllers\Api\AuthenticationController::class, 'login']);
                Route::post('register', [AuthController::class, 'register']);
                Route::get('validate', [\App\Http\Controllers\Api\AuthenticationController::class, 'validateToken']);
            });

            // SSO routes
            Route::prefix('oidc')->group(function () {
                Route::get('providers', [SSOController::class, 'getOIDCProviders']);
                Route::get('{provider}/initiate', [SSOController::class, 'initiateOIDC']);
                Route::post('{provider}/callback', [SSOController::class, 'handleOIDCCallback']);
            });

            Route::prefix('saml')->group(function () {
                Route::get('providers', [SSOController::class, 'getSAMLProviders']);
                Route::get('{provider}/initiate', [SSOController::class, 'initiateSAML']);
                Route::post('{provider}/callback', [SSOController::class, 'handleSAMLCallback']);
                Route::post('{provider}/logout', [SSOController::class, 'initiateSAMLLogout']);
            });

            // Generic SSO routes
            Route::get('sso/providers', [SSOController::class, 'getSSOProviders']);
            Route::get('sso/config', [SSOController::class, 'getSSOConfig']);
            Route::post('sso/test', [SSOController::class, 'testSSOConnection']);

            Route::middleware(['auth:sanctum', 'tenant.isolation', 'rbac'])->group(function () {
                // Protected auth routes
                Route::get('me', [\App\Http\Controllers\Api\AuthenticationController::class, 'me'])->middleware('rbac:auth.me');
                Route::post('logout', [\App\Http\Controllers\Api\AuthenticationController::class, 'logout'])->middleware('rbac:auth.logout');
                Route::post('refresh', [\App\Http\Controllers\Api\AuthenticationController::class, 'refresh'])->middleware('rbac:auth.refresh');
                Route::post('check-permission', [AuthController::class, 'checkPermission'])->middleware('rbac:auth.check-permission');
                Route::get('permissions', [\App\Http\Controllers\Api\AuthenticationController::class, 'permissions'])->middleware('rbac:auth.permissions');

                // Bulk operations routes
                Route::prefix('bulk')->middleware('rbac:auth.bulk.manage')->group(function () {
                    // User bulk operations
                    Route::post('users/create', [BulkOperationsController::class, 'bulkCreateUsers']);
                    Route::post('users/update', [BulkOperationsController::class, 'bulkUpdateUsers']);
                    Route::post('users/delete', [BulkOperationsController::class, 'bulkDeleteUsers']);

                    // Project bulk operations
                    Route::post('projects/create', [BulkOperationsController::class, 'bulkCreateProjects']);
                    Route::post('projects/update', [BulkOperationsController::class, 'bulkUpdateProjects']);

                    // Task bulk operations
                    Route::post('tasks/create', [BulkOperationsController::class, 'bulkCreateTasks']);
                    Route::post('tasks/update-status', [BulkOperationsController::class, 'bulkUpdateTaskStatus']);

                    // Generic bulk operations
                    Route::post('assign-users-to-projects', [BulkOperationsController::class, 'bulkAssignUsersToProjects']);

                    // Import/Export operations
                    Route::get('export/users', [BulkOperationsController::class, 'exportUsers']);
                    Route::get('export/projects', [BulkOperationsController::class, 'exportProjects']);
                    Route::get('export/tasks', [BulkOperationsController::class, 'exportTasks']);

                    Route::post('import/users', [BulkOperationsController::class, 'importUsers']);
                    Route::post('import/projects', [BulkOperationsController::class, 'importProjects']);
                    Route::post('import/tasks', [BulkOperationsController::class, 'importTasks']);

                    Route::get('template/{type}', [BulkOperationsController::class, 'getImportTemplate']);
                    Route::get('download/{filename}', [BulkOperationsController::class, 'downloadFile']);

                    // Queue operations
                    Route::post('queue', [BulkOperationsController::class, 'queueBulkOperation']);
                    Route::get('status/{operation_id}', [BulkOperationsController::class, 'getBulkOperationStatus']);
                });

                // Security dashboard routes
                Route::prefix('security')->middleware('rbac:auth.security.read')->group(function () {
                    Route::get('overview', [SecurityDashboardController::class, 'getSecurityOverview']);
                    Route::get('events/timeline', [SecurityDashboardController::class, 'getSecurityEventsTimeline']);
                    Route::get('failed-logins', [SecurityDashboardController::class, 'getFailedLoginAttempts']);
                    Route::get('suspicious-activities', [SecurityDashboardController::class, 'getSuspiciousActivities']);
                    Route::get('user-status', [SecurityDashboardController::class, 'getUserSecurityStatus']);
                    Route::get('recommendations', [SecurityDashboardController::class, 'getSecurityRecommendations']);
                    Route::get('alerts', [SecurityDashboardController::class, 'getSecurityAlerts']);
                    Route::get('metrics', [SecurityDashboardController::class, 'getSecurityMetrics']);
                    Route::get('export-report', [SecurityDashboardController::class, 'exportSecurityReport']);
                });
            });
        });

        /*
        |--------------------------------------------------------------------------
        | Protected API Routes
        |--------------------------------------------------------------------------
        */
        Route::group(['middleware' => ['auth:sanctum', 'tenant.isolation', 'rbac']], function () {
            // Canonical document routes use the hardened simple controller
            Route::apiResource('documents-simple', App\Http\Controllers\Api\SimpleDocumentController::class);

            // Support system helpers
            Route::prefix('support')->as('api.support.')->middleware(['input.sanitization', 'error.envelope'])->group(function () {
                Route::post('tickets', [SupportTicketController::class, 'store'])->name('tickets.store');
                Route::get('tickets/{ticket}', [SupportTicketController::class, 'show'])->name('tickets.show');
                Route::post('tickets/{ticket}/messages', [SupportTicketController::class, 'addMessage'])->name('tickets.messages.store');
                Route::put('tickets/{ticket}', [SupportTicketController::class, 'update'])->name('tickets.update');

                Route::post('documentation', [SupportDocumentationController::class, 'store'])->name('documentation.store');
                Route::get('documentation/search', [SupportDocumentationController::class, 'search'])->name('documentation.search');
                Route::get('documentation/{documentation}', [SupportDocumentationController::class, 'show'])->name('documentation.show');
            });

            /*
            |--------------------------------------------------------------------------
            | User Management Routes
            |--------------------------------------------------------------------------
            */
            Route::apiResource('users', UserController::class);
            Route::prefix('users')->group(function () {
                Route::get('profile', [UserController::class, 'profile']);
                Route::put('profile', [UserController::class, 'updateProfile']);
            });

            /*
            |--------------------------------------------------------------------------
            | Project Management Routes
            |--------------------------------------------------------------------------
            */
            // Unified Project Management Routes
            // OWN-2026-024 O-8, Owner decision QĐ-O8-1c "Chọn B1": the project list and one project need project.view (held by
            // every canonical role once Finance is granted it) instead of the parameterless role-name gate.
            Route::apiResource('projects', \App\Http\Controllers\Api\ProjectController::class)->only(['index', 'show'])
                ->withoutMiddleware(['rbac'])
                ->middleware('rbac:project.view');
            Route::prefix('projects')->group(function () {
                Route::get('statistics', [\App\Http\Controllers\Api\ProjectController::class, 'statistics']);
                Route::get('dropdown', [\App\Http\Controllers\Api\ProjectController::class, 'dropdown']);
            });

            // UAT-RECOVERY-03b (S3b): project WRITE routes. The controller already enforces exactly these permissions
            // (Api\ProjectController::store/update/destroy/updateStatus/recalculate*), so the parameterless `rbac` gate
            // is replaced by the same permission at route level. Authentication + tenant isolation stay in force.
            // Route names are preserved. Read routes above keep the parameterless gate (Owner decision O-8).
            Route::withoutMiddleware(['rbac'])->group(function () {
                $projects = \App\Http\Controllers\Api\ProjectController::class;
                Route::post('projects', [$projects, 'store'])->middleware('rbac:project.create')->name('projects.store');
                Route::match(['put', 'patch'], 'projects/{project}', [$projects, 'update'])->middleware('rbac:project.update')->name('projects.update');
                Route::delete('projects/{project}', [$projects, 'destroy'])->middleware('rbac:project.delete')->name('projects.destroy');
                Route::post('projects/{project}/status', [$projects, 'updateStatus'])->middleware('rbac:project.update');
                Route::post('projects/{projectId}/recalculate-progress', [$projects, 'recalculateProgress'])->middleware('rbac:project.update');
                Route::post('projects/{projectId}/recalculate-actual-cost', [$projects, 'recalculateActualCost'])->middleware('rbac:project.update');
            });

            // (Route milestones + project-templates đã gỡ 22/07: Api\ProjectMilestoneController
            // và Api\ProjectTemplateController đều chưa từng hoạt động đúng — xem
            // docs/superpowers/specs/2026-07-22-dead-milestone-template-api-removal-design.md)

            // (Project analytics routes removed by GAP-119: Api\ProjectAnalyticsController never had the routed methods and
            // ProjectAnalyticsService was never called — see docs/owner-decisions/GAP-119/02-design.md. Project health is
            // served by ProjectHealthReadService; api/analytics/dashboard belongs to Api\AnalyticsController.)

            // Real-time Collaboration Routes
            Route::prefix('realtime')->group(function () {
                Route::get('projects/{project}/activity-feed', [\App\Http\Controllers\Api\RealTimeController::class, 'getProjectActivityFeed']);
                Route::get('projects/{project}/notification-history', [\App\Http\Controllers\Api\RealTimeController::class, 'getNotificationHistory']);
                Route::get('projects/{project}/activity-statistics', [\App\Http\Controllers\Api\RealTimeController::class, 'getActivityStatistics']);
                Route::get('user/activities', [\App\Http\Controllers\Api\RealTimeController::class, 'getUserRecentActivities']);
                Route::get('user/notification-preferences', [\App\Http\Controllers\Api\RealTimeController::class, 'getNotificationPreferences']);
                Route::put('user/notification-preferences', [\App\Http\Controllers\Api\RealTimeController::class, 'updateNotificationPreferences']);
                Route::post('send-notification', [\App\Http\Controllers\Api\RealTimeController::class, 'sendCustomNotification']);
                Route::post('websocket-auth', [\App\Http\Controllers\Api\RealTimeController::class, 'getWebSocketAuth']);
                Route::get('connection-status', [\App\Http\Controllers\Api\RealTimeController::class, 'getConnectionStatus']);
            });

            // Advanced Integrations Routes
            Route::prefix('integrations')->group(function () {
                // Calendar Integration Routes
                Route::prefix('calendar')->group(function () {
                    Route::get('/', [\App\Http\Controllers\Api\CalendarIntegrationController::class, 'index']);
                    Route::post('google/connect', [\App\Http\Controllers\Api\CalendarIntegrationController::class, 'connectGoogle']);
                    Route::post('outlook/connect', [\App\Http\Controllers\Api\CalendarIntegrationController::class, 'connectOutlook']);
                    Route::post('{integration}/sync', [\App\Http\Controllers\Api\CalendarIntegrationController::class, 'syncCalendar']);
                    Route::delete('{integration}', [\App\Http\Controllers\Api\CalendarIntegrationController::class, 'disconnect']);
                    Route::get('overview', [\App\Http\Controllers\Api\CalendarIntegrationController::class, 'getOverview']);
                });

                // Cloud Storage Routes
                Route::prefix('storage')->group(function () {
                    Route::post('upload/s3', [\App\Http\Controllers\Api\CloudStorageController::class, 'uploadToS3']);
                    Route::post('upload/gcs', [\App\Http\Controllers\Api\CloudStorageController::class, 'uploadToGCS']);
                    Route::post('upload/multiple', [\App\Http\Controllers\Api\CloudStorageController::class, 'uploadToMultiple']);
                    Route::delete('s3/{path}', [\App\Http\Controllers\Api\CloudStorageController::class, 'deleteFromS3']);
                    Route::delete('gcs/{path}', [\App\Http\Controllers\Api\CloudStorageController::class, 'deleteFromGCS']);
                    Route::get('s3/url/{path}', [\App\Http\Controllers\Api\CloudStorageController::class, 'getS3Url']);
                    Route::get('gcs/url/{path}', [\App\Http\Controllers\Api\CloudStorageController::class, 'getGCSUrl']);
                    Route::get('stats/{provider}', [\App\Http\Controllers\Api\CloudStorageController::class, 'getStats']);
                });

                // Third-party API Routes
                Route::prefix('third-party')->group(function () {
                    Route::post('slack/notify', [\App\Http\Controllers\Api\ThirdPartyController::class, 'sendSlackNotification']);
                    Route::post('teams/notify', [\App\Http\Controllers\Api\ThirdPartyController::class, 'sendTeamsNotification']);
                    Route::post('discord/notify', [\App\Http\Controllers\Api\ThirdPartyController::class, 'sendDiscordNotification']);
                    Route::post('github/create-issue', [\App\Http\Controllers\Api\ThirdPartyController::class, 'createGitHubIssue']);
                    Route::post('jira/create-issue', [\App\Http\Controllers\Api\ThirdPartyController::class, 'createJiraIssue']);
                    Route::post('trello/create-card', [\App\Http\Controllers\Api\ThirdPartyController::class, 'createTrelloCard']);
                    Route::post('asana/create-task', [\App\Http\Controllers\Api\ThirdPartyController::class, 'createAsanaTask']);
                    Route::post('webhook/send', [\App\Http\Controllers\Api\ThirdPartyController::class, 'sendWebhook']);
                    Route::post('webhook/test', [\App\Http\Controllers\Api\ThirdPartyController::class, 'testWebhook']);
                    Route::get('weather/{city}', [\App\Http\Controllers\Api\ThirdPartyController::class, 'getWeather']);
                    Route::get('currency/rates', [\App\Http\Controllers\Api\ThirdPartyController::class, 'getCurrencyRates']);
                });
            });

            // Performance Optimization Routes
            Route::prefix('performance')->group(function () {
                // Cache Management Routes
                Route::prefix('cache')->group(function () {
                    Route::get('stats', [\App\Http\Controllers\Api\PerformanceController::class, 'getCacheStats']);
                    Route::post('flush', [\App\Http\Controllers\Api\PerformanceController::class, 'flushCache']);
                    Route::post('flush/{tag}', [\App\Http\Controllers\Api\PerformanceController::class, 'flushCacheByTag']);
                    Route::get('keys', [\App\Http\Controllers\Api\PerformanceController::class, 'getCacheKeys']);
                    Route::delete('key/{key}', [\App\Http\Controllers\Api\PerformanceController::class, 'deleteCacheKey']);
                });

                // Database Optimization Routes
                Route::prefix('database')->group(function () {
                    Route::post('optimize', [\App\Http\Controllers\Api\PerformanceController::class, 'optimizeDatabase']);
                    Route::post('optimize/{table}', [\App\Http\Controllers\Api\PerformanceController::class, 'optimizeTable']);
                    Route::get('stats', [\App\Http\Controllers\Api\PerformanceController::class, 'getDatabaseStats']);
                    Route::get('slow-queries', [\App\Http\Controllers\Api\PerformanceController::class, 'getSlowQueries']);
                    Route::post('create-indexes', [\App\Http\Controllers\Api\PerformanceController::class, 'createMissingIndexes']);
                    Route::get('fragmentation', [\App\Http\Controllers\Api\PerformanceController::class, 'getTableFragmentation']);
                });

                // Performance Monitoring Routes
                Route::prefix('monitoring')->group(function () {
                    Route::get('metrics', [\App\Http\Controllers\Api\PerformanceController::class, 'getSystemMetrics']);
                    Route::get('trends', [\App\Http\Controllers\Api\PerformanceController::class, 'getPerformanceTrends']);
                    Route::get('alerts', [\App\Http\Controllers\Api\PerformanceController::class, 'getPerformanceAlerts']);
                    Route::get('health', [\App\Http\Controllers\Api\PerformanceController::class, 'getHealthStatus']);
                });

                // Rate Limiting Routes
                Route::prefix('rate-limit')->group(function () {
                    Route::get('status', [\App\Http\Controllers\Api\PerformanceController::class, 'getRateLimitStatus']);
                    Route::post('reset', [\App\Http\Controllers\Api\PerformanceController::class, 'resetRateLimit']);
                    Route::get('stats', [\App\Http\Controllers\Api\PerformanceController::class, 'getRateLimitStats']);
                });

                // CDN Integration Routes
                Route::prefix('cdn')->group(function () {
                    Route::post('purge', [\App\Http\Controllers\Api\PerformanceController::class, 'purgeCDNCache']);
                    Route::post('purge/{provider}', [\App\Http\Controllers\Api\PerformanceController::class, 'purgeCDNCacheByProvider']);
                    Route::post('upload', [\App\Http\Controllers\Api\PerformanceController::class, 'uploadToCDN']);
                    Route::get('stats/{provider}', [\App\Http\Controllers\Api\PerformanceController::class, 'getCDNStats']);
                    Route::get('health/{provider}', [\App\Http\Controllers\Api\PerformanceController::class, 'checkCDNHealth']);
                    Route::get('config', [\App\Http\Controllers\Api\PerformanceController::class, 'getCDNConfig']);
                    Route::get('url/{path}', [\App\Http\Controllers\Api\PerformanceController::class, 'generateCDNUrl']);
                });
            });

            // Mobile & Reporting Routes
            // Mobile App Routes - TODO: Create MobileController
            /*
            Route::prefix('mobile')->group(function () {
                // Mobile API Routes
                Route::get('dashboard', [\App\Http\Controllers\Api\MobileController::class, 'getDashboard']);
                Route::get('offline-data', [\App\Http\Controllers\Api\MobileController::class, 'getOfflineData']);
                Route::post('push-notification', [\App\Http\Controllers\Api\MobileController::class, 'sendPushNotification']);
                Route::get('search', [\App\Http\Controllers\Api\MobileController::class, 'search']);
                Route::get('analytics', [\App\Http\Controllers\Api\MobileController::class, 'getAnalytics']);
                Route::get('optimized-data', [\App\Http\Controllers\Api\MobileController::class, 'getOptimizedData']);
            });
            */

            // Advanced Reporting Routes - TODO: Create ReportingController
            /*
            Route::prefix('reports')->group(function () {
                Route::post('project-summary', [\App\Http\Controllers\Api\ReportingController::class, 'generateProjectSummary']);
                Route::post('task-analysis', [\App\Http\Controllers\Api\ReportingController::class, 'generateTaskAnalysis']);
                Route::post('user-productivity', [\App\Http\Controllers\Api\ReportingController::class, 'generateUserProductivity']);
                Route::post('financial', [\App\Http\Controllers\Api\ReportingController::class, 'generateFinancial']);
                Route::post('custom', [\App\Http\Controllers\Api\ReportingController::class, 'generateCustom']);
                Route::post('export', [\App\Http\Controllers\Api\ReportingController::class, 'exportData']);
                Route::get('templates', [\App\Http\Controllers\Api\ReportingController::class, 'getTemplates']);
                Route::get('history', [\App\Http\Controllers\Api\ReportingController::class, 'getHistory']);
                Route::delete('cleanup', [\App\Http\Controllers\Api\ReportingController::class, 'cleanupExpired']);
                Route::get('download/{filename}', [\App\Http\Controllers\Api\ReportingController::class, 'downloadReport']);
            });
            */

            // Custom Integrations Routes - DISABLED (Controller not implemented)
            /*
            Route::prefix('integrations')->group(function () {
                Route::post('custom', [\App\Http\Controllers\Api\CustomIntegrationController::class, 'createIntegration']);
                Route::put('custom/{id}', [\App\Http\Controllers\Api\CustomIntegrationController::class, 'updateIntegration']);
                Route::delete('custom/{id}', [\App\Http\Controllers\Api\CustomIntegrationController::class, 'deleteIntegration']);
                Route::get('custom', [\App\Http\Controllers\Api\CustomIntegrationController::class, 'getAllIntegrations']);
                Route::get('custom/{id}', [\App\Http\Controllers\Api\CustomIntegrationController::class, 'getIntegration']);
                Route::post('custom/{id}/test', [\App\Http\Controllers\Api\CustomIntegrationController::class, 'testIntegration']);
                Route::post('custom/{id}/execute', [\App\Http\Controllers\Api\CustomIntegrationController::class, 'executeIntegration']);
                Route::post('custom/{id}/webhook', [\App\Http\Controllers\Api\CustomIntegrationController::class, 'handleWebhook']);
                Route::get('custom/{id}/logs', [\App\Http\Controllers\Api\CustomIntegrationController::class, 'getLogs']);
                Route::get('custom/{id}/statistics', [\App\Http\Controllers\Api\CustomIntegrationController::class, 'getStatistics']);
            });
            */

            // API Documentation Routes - DISABLED (Controller not implemented)
            /*
            Route::prefix('docs')->group(function () {
                Route::get('/', [\App\Http\Controllers\Api\DocumentationController::class, 'getDocumentation']);
                Route::get('openapi', [\App\Http\Controllers\Api\DocumentationController::class, 'getOpenAPISpec']);
                Route::get('postman', [\App\Http\Controllers\Api\DocumentationController::class, 'getPostmanCollection']);
                Route::get('endpoints', [\App\Http\Controllers\Api\DocumentationController::class, 'getEndpointsByCategory']);
                Route::get('endpoint/{method}/{path}', [\App\Http\Controllers\Api\DocumentationController::class, 'getEndpointDocumentation']);
                Route::get('statistics', [\App\Http\Controllers\Api\DocumentationController::class, 'getAPIStatistics']);
                Route::get('schema', [\App\Http\Controllers\Api\DocumentationController::class, 'getSchemas']);
            });
            */

            Route::prefix('projects/{projectId}')->group(function () {
                Route::get('tasks', [TaskController::class, 'index'])
                    ->withoutMiddleware(['rbac'])->middleware('rbac:task.view'); // O-8 phase 1b

                // Project-specific baselines
                Route::apiResource('baselines', BaselineController::class)
                    ->except(['index'])
                    ->names([
                        'show' => 'project.baselines.show',
                        'store' => 'project.baselines.store',
                        'update' => 'project.baselines.update',
                        'destroy' => 'project.baselines.destroy',
                    ]);
                Route::get('baselines', [BaselineController::class, 'index'])->name('project.baselines.index');
                Route::post('baselines/from-current', [BaselineController::class, 'createFromCurrent'])->name('project.baselines.from-current');
                Route::get('baselines/report', [BaselineController::class, 'report'])->name('project.baselines.report');

                // Project-specific interaction logs — OWN-2026-024 O-8 phase 1 (Owner "Chọn A"): canonical code, not role names.
                Route::get('interaction-logs', [InteractionLogController::class, 'indexByProject'])
                    ->withoutMiddleware(['rbac'])->middleware('rbac:interaction_log.read');
                Route::get('interaction-logs/client-visible', [InteractionLogController::class, 'clientVisible'])
                    ->withoutMiddleware(['rbac'])->middleware('rbac:interaction_log.read');
            });

            /*
            |--------------------------------------------------------------------------
            | Component Management Routes
            |--------------------------------------------------------------------------
            */
            Route::apiResource('components', ComponentController::class);

            /*
            |--------------------------------------------------------------------------
            | Document Management Routes
            |--------------------------------------------------------------------------
            */
            Route::prefix('documents')->group(function () {
                Route::get('/', [\App\Http\Controllers\Api\SimpleDocumentController::class, 'index'])->middleware('rbac:document.view');
                Route::post('/', [\App\Http\Controllers\Api\SimpleDocumentController::class, 'store'])->middleware('rbac:document.create');
                Route::get('{document}', [\App\Http\Controllers\Api\SimpleDocumentController::class, 'show'])->middleware('rbac:document.view');
                Route::put('{document}', [\App\Http\Controllers\Api\SimpleDocumentController::class, 'update'])->middleware('rbac:document.update');
                Route::patch('{document}', [\App\Http\Controllers\Api\SimpleDocumentController::class, 'update'])->middleware('rbac:document.update');
                Route::delete('{document}', [\App\Http\Controllers\Api\SimpleDocumentController::class, 'destroy'])->middleware('rbac:document.delete');
                Route::get('{document}/download', [\App\Http\Controllers\Api\SimpleDocumentController::class, 'download'])->middleware('rbac:document.view');
                Route::post('{document}/versions', [\App\Http\Controllers\Api\SimpleDocumentController::class, 'createVersion'])->middleware('rbac:document.update');
                Route::get('{document}/versions', [\App\Http\Controllers\Api\SimpleDocumentController::class, 'getVersions'])->middleware('rbac:document.view');
                Route::post('{document}/publish', [\App\Http\Controllers\Api\SimpleDocumentController::class, 'publish'])->middleware('rbac:document.update');
                Route::post('{document}/archive', [\App\Http\Controllers\Api\SimpleDocumentController::class, 'archive'])->middleware('rbac:document.update');
                Route::post('{document}/reopen', [\App\Http\Controllers\Api\SimpleDocumentController::class, 'reopen'])->middleware('rbac:document.update');
                Route::post('{document}/reactivate', [\App\Http\Controllers\Api\SimpleDocumentController::class, 'reactivate'])->middleware('rbac:document.update');
            });

            /*
            |--------------------------------------------------------------------------
            | Drawing Management Routes
            |--------------------------------------------------------------------------
            */
            Route::apiResource('drawings', \App\Http\Controllers\Api\DrawingController::class);
            Route::prefix('drawings')->group(function () {
                Route::get('{drawing}/download', [\App\Http\Controllers\Api\DrawingController::class, 'download']);
                Route::post('{drawing}/approve', [\App\Http\Controllers\Api\DrawingController::class, 'approve']);
                Route::post('{drawing}/reject', [\App\Http\Controllers\Api\DrawingController::class, 'reject']);
                Route::get('statistics', [\App\Http\Controllers\Api\DrawingController::class, 'statistics']);
            });

            /*
            |--------------------------------------------------------------------------
            | Super Admin Dashboard Routes
            |--------------------------------------------------------------------------
            */
            // Admin Dashboard Routes - DISABLED (Controller not implemented)
            /*
            Route::prefix('admin')->group(function () {
                Route::get('dashboard/stats', [\App\Http\Controllers\Api\Admin\DashboardController::class, 'getStats']);
                Route::get('dashboard/activities', [\App\Http\Controllers\Api\Admin\DashboardController::class, 'getActivities']);
                Route::get('dashboard/alerts', [\App\Http\Controllers\Api\Admin\DashboardController::class, 'getAlerts']);
                Route::get('dashboard/performance', [\App\Http\Controllers\Api\Admin\DashboardController::class, 'getPerformanceMetrics']);
            });
            */

            // Tenant Admin Dashboard - DISABLED (Controller has duplicate class issue)
            /*
            Route::prefix('tenant-admin')->group(function () {
                Route::get('dashboard/stats', [\App\Http\Controllers\Api\Admin\DashboardController::class, 'getStats']);
                Route::get('dashboard/user-activity', [\App\Http\Controllers\Api\Admin\DashboardController::class, 'getUserActivitySummary']);
            });
            */

            /*
            |--------------------------------------------------------------------------
            | Team Management Routes
            |--------------------------------------------------------------------------
            */
            Route::get('teams', [\App\Http\Controllers\Api\TeamController::class, 'index'])->name('teams.index')->middleware('rbac:team.view');
            Route::post('teams', [\App\Http\Controllers\Api\TeamController::class, 'store'])->name('teams.store')->middleware('rbac:team.create');
            Route::get('teams/{team}', [\App\Http\Controllers\Api\TeamController::class, 'show'])->name('teams.show')->middleware('rbac:team.view');
            Route::put('teams/{team}', [\App\Http\Controllers\Api\TeamController::class, 'update'])->name('teams.update')->middleware('rbac:team.update');
            Route::patch('teams/{team}', [\App\Http\Controllers\Api\TeamController::class, 'update'])->middleware('rbac:team.update');
            Route::delete('teams/{team}', [\App\Http\Controllers\Api\TeamController::class, 'destroy'])->name('teams.destroy')->middleware('rbac:team.delete');
            Route::prefix('teams')->group(function () {
                Route::post('{team}/members', [\App\Http\Controllers\Api\TeamController::class, 'addMember'])->middleware('rbac:team.member.add');
                Route::delete('{team}/members', [\App\Http\Controllers\Api\TeamController::class, 'removeMember'])->middleware('rbac:team.member.remove');
                Route::patch('{team}/members/role', [\App\Http\Controllers\Api\TeamController::class, 'updateMemberRole'])->middleware('rbac:team.member.update-role');
                Route::get('{team}/members', [\App\Http\Controllers\Api\TeamController::class, 'getMembers'])->middleware('rbac:team.member.view');
                Route::get('{team}/statistics', [\App\Http\Controllers\Api\TeamController::class, 'getStatistics'])->middleware('rbac:team.view');
                Route::post('{team}/archive', [\App\Http\Controllers\Api\TeamController::class, 'archive'])->middleware('rbac:team.archive');
                Route::post('{team}/restore', [\App\Http\Controllers\Api\TeamController::class, 'restore'])->middleware('rbac:team.restore');

                Route::get('{team}/invitations', [\App\Http\Controllers\Api\InvitationController::class, 'index'])->middleware('rbac:invitation.view');
                Route::post('{team}/invitations', [\App\Http\Controllers\Api\InvitationController::class, 'store'])->middleware('rbac:invitation.create');
                Route::delete('{team}/invitations/{invitation}', [\App\Http\Controllers\Api\InvitationController::class, 'revoke'])->middleware('rbac:invitation.revoke');
                Route::post('{team}/invitations/{token}/accept', [\App\Http\Controllers\Api\InvitationController::class, 'accept'])
                    ->middleware(['throttle:invitation-accept', 'rbac:invitation.accept']);
            });

            /*
            |--------------------------------------------------------------------------
            | Project Manager Dashboard Routes
            |--------------------------------------------------------------------------
            */
            Route::prefix('project-manager')->group(function () {
                Route::get('dashboard/stats', [\App\Http\Controllers\Api\ProjectManagerController::class, 'getStats']);
                Route::get('dashboard/timeline', [\App\Http\Controllers\Api\ProjectManagerController::class, 'getProjectTimeline']);
            });
            Route::prefix('v1/project-manager')->as('api.v1.project_manager.')->middleware(['input.sanitization', 'error.envelope'])->group(function () {
                Route::get('dashboard/stats', [\App\Http\Controllers\Api\ProjectManagerController::class, 'getStats'])->name('dashboard.stats');
                Route::get('dashboard/timeline', [\App\Http\Controllers\Api\ProjectManagerController::class, 'getProjectTimeline'])->name('dashboard.timeline');
            });

            /*
            |--------------------------------------------------------------------------
            | Task Management Routes
            |--------------------------------------------------------------------------
            */
            // OWN-2026-024 O-8 phase 1b: canonical, revocable codes instead of the parameterless role-name gate. Edit/delete of a
            // task stay on task.view at the gate because TaskPolicy lets any assignee edit its own task (no code needed there) and
            // decides delete itself; assignment writes need task.assign, which TaskPolicy::assign already requires.
            Route::apiResource('tasks', TaskController::class)
                ->withoutMiddleware(['rbac'])
                ->middlewareFor(['index', 'show', 'update', 'destroy'], 'rbac:task.view')
                ->middlewareFor('store', 'rbac:task.create');
            Route::apiResource('task-assignments', TaskAssignmentController::class)
                ->withoutMiddleware(['rbac'])
                ->middlewareFor(['index', 'show'], 'rbac:task.view')
                ->middlewareFor(['store', 'update', 'destroy'], 'rbac:task.assign');

            // Task-specific routes
            Route::prefix('tasks')->group(function () {
            });

            Route::prefix('tasks/{taskId}')->group(function () {
                Route::get('interaction-logs', [InteractionLogController::class, 'indexByTask'])
                    ->withoutMiddleware(['rbac'])->middleware('rbac:interaction_log.read'); // O-8 phase 1 (Owner "Chọn A")
            });

            /*
            |--------------------------------------------------------------------------
            | Work Template Routes
            |--------------------------------------------------------------------------
            */
            Route::apiResource('work-templates', WorkTemplateController::class);
            Route::prefix('work-templates')->group(function () {
                Route::post('{templateId}/apply', [WorkTemplateController::class, 'applyToProject']);
                Route::get('meta/categories', [WorkTemplateController::class, 'categories']);
                Route::get('meta/conditional-tags', [WorkTemplateController::class, 'conditionalTags']);
                Route::post('{templateId}/duplicate', [WorkTemplateController::class, 'duplicate']);
            });

            /*
            |--------------------------------------------------------------------------
            | Baseline Management Routes
            |--------------------------------------------------------------------------
            */
            Route::apiResource('baselines', BaselineController::class)->only(['show', 'update', 'destroy']);
            Route::get('baselines/{id1}/compare/{id2}', [BaselineController::class, 'compare'])->name('baselines.compare');

            /*
            |--------------------------------------------------------------------------
            | Template Routes
            |--------------------------------------------------------------------------
            */
            Route::apiResource('templates', TemplateController::class)
                ->parameters(['templates' => 'id']);
            Route::prefix('templates')->group(function () {
                Route::post('{id}/apply', [TemplateController::class, 'apply']);
                Route::get('{id}/versions', [TemplateController::class, 'versions']);
            });

            /*
            |--------------------------------------------------------------------------
            | Interaction Log + Change Request APIs (v1)
            |--------------------------------------------------------------------------
            */
            Route::prefix('v1')->middleware(['auth:sanctum', 'tenant.isolation', 'rbac'])->group(function () {
                // OWN-2026-024 O-8 phase 1 (Owner decision 2026-12-10 "Chọn A"): canonical, revocable codes instead of the
                // parameterless role-name gate. Read = interaction_log.read; create = interaction_log.create; approve =
                // interaction_log.approve. Update/delete need read at the gate; the controller still allows only the creator or an
                // interaction_log.approve holder (InteractionLogTenantBoundary::mayChange).
                Route::withoutMiddleware(['rbac'])->group(function () {
                    Route::get('interaction-logs', [InteractionLogController::class, 'index'])
                        ->name('interaction-logs.index')->middleware('rbac:interaction_log.read');
                    Route::post('interaction-logs', [InteractionLogController::class, 'store'])
                        ->name('interaction-logs.store')->middleware('rbac:interaction_log.create');
                    Route::get('interaction-logs/{interaction_log}', [InteractionLogController::class, 'show'])
                        ->name('interaction-logs.show')->middleware('rbac:interaction_log.read');
                    Route::match(['put', 'patch'], 'interaction-logs/{interaction_log}', [InteractionLogController::class, 'update'])
                        ->name('interaction-logs.update')->middleware('rbac:interaction_log.read');
                    Route::delete('interaction-logs/{interaction_log}', [InteractionLogController::class, 'destroy'])
                        ->name('interaction-logs.destroy')->middleware('rbac:interaction_log.read');
                    // Registered after the resource routes, as before (GET export still resolves to show first).
                    Route::prefix('interaction-logs')->group(function () {
                        Route::patch('{id}/approve', [InteractionLogController::class, 'approve'])->middleware('rbac:interaction_log.approve');
                        Route::get('export', [InteractionLogController::class, 'export'])->middleware('rbac:interaction_log.read');
                    });
                });

                require base_path('src/ChangeRequest/routes/api.php');
            });

            /*
            |--------------------------------------------------------------------------
            | Dashboard Routes
            |--------------------------------------------------------------------------
            */
            // Project Template Routes
            Route::prefix('templates')->group(function () {
                Route::get('/', [App\Http\Controllers\ProjectTemplateController::class, 'index']);
                Route::get('/category/{category}', [App\Http\Controllers\ProjectTemplateController::class, 'getByCategory']);
                Route::get('/{template}', [App\Http\Controllers\ProjectTemplateController::class, 'show']);
                Route::post('/apply', [App\Http\Controllers\ProjectTemplateController::class, 'apply']);
                Route::post('/', [App\Http\Controllers\ProjectTemplateController::class, 'store']);
                Route::put('/{template}', [App\Http\Controllers\ProjectTemplateController::class, 'update']);
                Route::delete('/{template}', [App\Http\Controllers\ProjectTemplateController::class, 'destroy']);
            });

            Route::prefix('dashboard')->group(function () {
                Route::get('/', [App\Http\Controllers\Api\DashboardController::class, 'getUserDashboard']);
                Route::get('/template', [App\Http\Controllers\Api\DashboardController::class, 'getDashboardTemplate']);
                Route::post('/reset', [App\Http\Controllers\Api\DashboardController::class, 'resetDashboard']);

                // Widgets
                Route::get('/widgets', [App\Http\Controllers\Api\DashboardController::class, 'getAvailableWidgets']);
                Route::get('/widgets/{widgetId}/data', [App\Http\Controllers\Api\DashboardController::class, 'getWidgetData']);
                Route::post('/widgets', [App\Http\Controllers\Api\DashboardController::class, 'addWidget'])->middleware('input.sanitization');
                Route::delete('/widgets/{widgetId}', [App\Http\Controllers\Api\DashboardController::class, 'removeWidget']);
                Route::put('/widgets/{widgetId}/config', [App\Http\Controllers\Api\DashboardController::class, 'updateWidgetConfig']);

                // Layout
                Route::put('/layout', [App\Http\Controllers\Api\DashboardController::class, 'updateDashboardLayout']);

                // Alerts
                Route::get('/alerts', [App\Http\Controllers\Api\DashboardController::class, 'getUserAlerts']);
                Route::put('/alerts/{alertId}/read', [App\Http\Controllers\Api\DashboardController::class, 'markAlertAsRead']);
                Route::put('/alerts/read-all', [App\Http\Controllers\Api\DashboardController::class, 'markAllAlertsAsRead']);

                // Metrics
                Route::get('/metrics', [App\Http\Controllers\Api\DashboardController::class, 'getDashboardMetrics']);

                // Stats
                Route::get('/stats', [App\Http\Controllers\Api\DashboardController::class, 'getStats']);

                // Preferences
                Route::post('/preferences', [App\Http\Controllers\Api\DashboardController::class, 'saveUserPreferences']);

                // Real-time Updates
                Route::get('/sse', [App\Http\Controllers\Api\DashboardSSEController::class, 'stream']);
                Route::post('/broadcast', [App\Http\Controllers\Api\DashboardSSEController::class, 'broadcastToUser']);

                // Customization - DISABLED (Service not implemented)
                /*
                Route::prefix('customization')->group(function () {
                    Route::get('/', [App\Http\Controllers\Api\DashboardCustomizationController::class, 'getCustomizableDashboard']);
                    Route::get('/widgets', [App\Http\Controllers\Api\DashboardCustomizationController::class, 'getAvailableWidgets']);
                    Route::get('/templates', [App\Http\Controllers\Api\DashboardCustomizationController::class, 'getLayoutTemplates']);
                    Route::get('/options', [App\Http\Controllers\Api\DashboardCustomizationController::class, 'getCustomizationOptions']);

                    // Widget Management
                    Route::post('/widgets', [App\Http\Controllers\Api\DashboardCustomizationController::class, 'addWidget']);
                    Route::delete('/widgets/{widgetInstanceId}', [App\Http\Controllers\Api\DashboardCustomizationController::class, 'removeWidget']);
                    Route::put('/widgets/{widgetInstanceId}/config', [App\Http\Controllers\Api\DashboardCustomizationController::class, 'updateWidgetConfig']);
                    Route::post('/widgets/{widgetInstanceId}/duplicate', [App\Http\Controllers\Api\DashboardCustomizationController::class, 'duplicateWidget']);

                    // Layout Management
                    Route::put('/layout', [App\Http\Controllers\Api\DashboardCustomizationController::class, 'updateLayout']);
                    Route::post('/apply-template', [App\Http\Controllers\Api\DashboardCustomizationController::class, 'applyTemplate']);

                    // Preferences
                    Route::post('/preferences', [App\Http\Controllers\Api\DashboardCustomizationController::class, 'savePreferences']);

                    // Import/Export
                    Route::get('/export', [App\Http\Controllers\Api\DashboardCustomizationController::class, 'exportDashboard']);
                    Route::post('/import', [App\Http\Controllers\Api\DashboardCustomizationController::class, 'importDashboard']);

                    // Reset
                    Route::post('/reset', [App\Http\Controllers\Api\DashboardCustomizationController::class, 'resetDashboard']);
                });
                */

                // Role-based Logic - DISABLED (Service not implemented)
                /*
                Route::prefix('role-based')->group(function () {
                    Route::get('/', [App\Http\Controllers\Api\DashboardRoleBasedController::class, 'getRoleBasedDashboard']);
                    Route::get('/widgets', [App\Http\Controllers\Api\DashboardRoleBasedController::class, 'getRoleWidgets']);
                    Route::get('/metrics', [App\Http\Controllers\Api\DashboardRoleBasedController::class, 'getRoleMetrics']);
                    Route::get('/alerts', [App\Http\Controllers\Api\DashboardRoleBasedController::class, 'getRoleAlerts']);
                    Route::get('/permissions', [App\Http\Controllers\Api\DashboardRoleBasedController::class, 'getRolePermissions']);
                    Route::get('/role-config', [App\Http\Controllers\Api\DashboardRoleBasedController::class, 'getRoleConfiguration']);
                    Route::get('/projects', [App\Http\Controllers\Api\DashboardRoleBasedController::class, 'getAvailableProjects']);
                    Route::get('/summary', [App\Http\Controllers\Api\DashboardRoleBasedController::class, 'getDashboardSummary']);
                    Route::get('/project-context', [App\Http\Controllers\Api\DashboardRoleBasedController::class, 'getProjectContext']);
                    Route::post('/switch-project', [App\Http\Controllers\Api\DashboardRoleBasedController::class, 'switchProjectContext']);
                });
                */

                /*
                |--------------------------------------------------------------------------
                | Simple User Management Routes (With Authentication)
                |--------------------------------------------------------------------------
                */
                Route::prefix('simple')->middleware(['production.security'])->as('dashboard.simple.')->group(function () {
                    Route::apiResource('users', UserController::class);
                });

                /*
                |--------------------------------------------------------------------------
                | Simple User Management V2 Routes (With SimpleJwtAuth)
                |--------------------------------------------------------------------------
                */
                Route::prefix('users-v2')->middleware(['production.security'])->group(function () {
                    Route::get('/', [UserControllerV2::class, 'index']);
                    Route::post('/', [UserControllerV2::class, 'store']);
                    Route::get('/profile', [UserControllerV2::class, 'profile']);
                    Route::get('/{id}', [UserControllerV2::class, 'show']);
                    Route::put('/{id}', [UserControllerV2::class, 'update']);
                    Route::delete('/{id}', [UserControllerV2::class, 'destroy']);
                });

                /*
                |--------------------------------------------------------------------------
                | Task Assignment Routes
                |--------------------------------------------------------------------------
                */
                // OWN-2026-024 O-8 phase 1 (Owner direction B, 2026-12-04): canonical, revocable codes instead of the parameterless
                // role-name gate. Reads need task.view; writes need task.assign (the controller also requires the project PM).
                Route::withoutMiddleware(['rbac'])->group(function () {
                    Route::prefix('tasks')->group(function () {
                        Route::get('/{taskId}/assignments', [TaskAssignmentController::class, 'getTaskAssignments'])->middleware('rbac:task.view');
                        Route::post('/{taskId}/assignments', [TaskAssignmentController::class, 'store'])->middleware('rbac:task.assign');
                    });

                    Route::prefix('assignments')->group(function () {
                        Route::put('/{assignmentId}', [TaskAssignmentController::class, 'update'])->middleware('rbac:task.assign');
                        Route::delete('/{assignmentId}', [TaskAssignmentController::class, 'destroy'])->middleware('rbac:task.assign');
                    });

                    Route::prefix('users')->group(function () {
                        Route::get('/{userId}/assignments', [TaskAssignmentController::class, 'getUserAssignments'])->middleware('rbac:task.view');
                        Route::get('/{userId}/assignments/stats', [TaskAssignmentController::class, 'getUserStats'])->middleware('rbac:task.view');
                    });
                });
            });

            Route::prefix('v1')->as('api.v1.')->middleware(['auth:sanctum', 'tenant.isolation', 'rbac'])->group(function () {
                Route::prefix('settings')->as('settings.')->group(function () {
                    Route::get('/general', [App\Http\Controllers\Api\App\SettingsController::class, 'general'])
                        ->middleware('rbac:settings.general.read')
                        ->name('general');
                    Route::patch('/general', [App\Http\Controllers\Api\App\SettingsController::class, 'updateGeneral'])
                        ->middleware('rbac:settings.general.update')
                        ->name('general.update');
                    Route::get('/security', [App\Http\Controllers\Api\App\SettingsController::class, 'security'])
                        ->middleware('rbac:settings.security.read')
                        ->name('security');
                    Route::patch('/security', [App\Http\Controllers\Api\App\SettingsController::class, 'updateSecurity'])
                        ->middleware('rbac:settings.security.update')
                        ->name('security.update');
                    Route::get('/notifications', [App\Http\Controllers\Api\App\SettingsController::class, 'notifications'])
                        ->middleware('rbac:notification.read')
                        ->name('notifications');
                    Route::patch('/notifications', [App\Http\Controllers\Api\App\SettingsController::class, 'updateNotifications'])
                        ->middleware('rbac:notification.manage_rules')
                        ->name('notifications.update');
                });

                Route::prefix('projects/{project}/contracts')->as('projects.contracts.')->group(function () {
                    Route::get('/', [App\Http\Controllers\Api\ContractController::class, 'index'])
                        ->middleware('rbac:contract.view')
                        ->name('index');
                    Route::post('/', [App\Http\Controllers\Api\ContractController::class, 'store'])
                        ->middleware('rbac:contract.create')
                        ->name('store');
                    Route::get('/{contract}', [App\Http\Controllers\Api\ContractController::class, 'show'])
                        ->middleware('rbac:contract.view')
                        ->name('show');
                    Route::put('/{contract}', [App\Http\Controllers\Api\ContractController::class, 'update'])
                        ->middleware('rbac:contract.update')
                        ->name('update');
                    Route::delete('/{contract}', [App\Http\Controllers\Api\ContractController::class, 'destroy'])
                        ->middleware('rbac:contract.delete')
                        ->name('destroy');
                });

                Route::prefix('contracts/{contract}/payments')->as('contracts.payments.')->group(function () {
                    Route::get('/', [App\Http\Controllers\Api\ContractPaymentController::class, 'index'])
                        ->middleware('rbac:contract.payment.view')
                        ->name('index');
                    Route::post('/', [App\Http\Controllers\Api\ContractPaymentController::class, 'store'])
                        ->middleware('rbac:contract.payment.create')
                        ->name('store');
                    Route::put('/{payment}', [App\Http\Controllers\Api\ContractPaymentController::class, 'update'])
                        ->middleware('rbac:contract.payment.update')
                        ->name('update');
                    Route::delete('/{payment}', [App\Http\Controllers\Api\ContractPaymentController::class, 'destroy'])
                        ->middleware('rbac:contract.payment.delete')
                        ->name('destroy');
                });

                Route::prefix('dashboard')->as('dashboard.')->middleware(['input.sanitization', 'error.envelope'])->group(function () {
                    Route::get('/', [App\Http\Controllers\Api\DashboardController::class, 'getUserDashboard'])->name('index');
                    Route::get('/template', [App\Http\Controllers\Api\DashboardController::class, 'getDashboardTemplate'])->name('template');
                    Route::post('/reset', [App\Http\Controllers\Api\DashboardController::class, 'resetDashboard'])->name('reset');

                    // Widgets
                    Route::get('/widgets', [App\Http\Controllers\Api\DashboardController::class, 'getAvailableWidgets'])->name('widgets.index');
                    Route::get('/widgets/{widgetId}/data', [App\Http\Controllers\Api\DashboardController::class, 'getWidgetData'])->name('widgets.data');
                    Route::post('/widgets', [App\Http\Controllers\Api\DashboardController::class, 'addWidget'])->middleware('input.sanitization')->name('widgets.store');
                    Route::delete('/widgets/{widgetId}', [App\Http\Controllers\Api\DashboardController::class, 'removeWidget'])->name('widgets.destroy');
                    Route::put('/widgets/{widgetId}/config', [App\Http\Controllers\Api\DashboardController::class, 'updateWidgetConfig'])->name('widgets.config.update');

                    // Layout
                    Route::put('/layout', [App\Http\Controllers\Api\DashboardController::class, 'updateDashboardLayout'])->name('layout.update');

                    // Alerts
                    Route::get('/alerts', [App\Http\Controllers\Api\DashboardController::class, 'getUserAlerts'])->name('alerts.index');
                    Route::put('/alerts/{alertId}/read', [App\Http\Controllers\Api\DashboardController::class, 'markAlertAsRead'])->name('alerts.read');
                    Route::put('/alerts/read-all', [App\Http\Controllers\Api\DashboardController::class, 'markAllAlertsAsRead'])->name('alerts.read_all');

                    // Metrics
                    Route::get('/metrics', [App\Http\Controllers\Api\DashboardController::class, 'getDashboardMetrics'])->name('metrics');

                    // Stats
                    Route::get('/stats', [App\Http\Controllers\Api\DashboardController::class, 'getStats'])->name('stats');

                    // Preferences
                    Route::post('/preferences', [App\Http\Controllers\Api\DashboardController::class, 'saveUserPreferences'])->name('preferences.store');

                    // Real-time Updates
                    Route::get('/sse', [App\Http\Controllers\Api\DashboardSSEController::class, 'stream'])->name('sse');
                    Route::post('/broadcast', [App\Http\Controllers\Api\DashboardSSEController::class, 'broadcastToUser'])->name('broadcast');

                    Route::prefix('customization')->as('customization.')->group(function () {
                        Route::get('/', [App\Http\Controllers\Api\DashboardCustomizationController::class, 'getCustomizableDashboard'])->name('index');
                        Route::get('/widgets', [App\Http\Controllers\Api\DashboardCustomizationController::class, 'getAvailableWidgets'])->name('widgets.index');
                        Route::get('/templates', [App\Http\Controllers\Api\DashboardCustomizationController::class, 'getLayoutTemplates'])->name('templates.index');
                        Route::get('/options', [App\Http\Controllers\Api\DashboardCustomizationController::class, 'getCustomizationOptions'])->name('options.index');

                        // Widget Management
                        Route::post('/widgets', [App\Http\Controllers\Api\DashboardCustomizationController::class, 'addWidget'])->name('widgets.store');
                        Route::delete('/widgets/{widgetInstanceId}', [App\Http\Controllers\Api\DashboardCustomizationController::class, 'removeWidget'])->name('widgets.destroy');
                        Route::put('/widgets/{widgetInstanceId}/config', [App\Http\Controllers\Api\DashboardCustomizationController::class, 'updateWidgetConfig'])->name('widgets.config.update');
                        Route::post('/widgets/{widgetInstanceId}/duplicate', [App\Http\Controllers\Api\DashboardCustomizationController::class, 'duplicateWidget'])->name('widgets.duplicate');

                        // Layout Management
                        Route::put('/layout', [App\Http\Controllers\Api\DashboardCustomizationController::class, 'updateLayout'])->name('layout.update');
                        Route::post('/apply-template', [App\Http\Controllers\Api\DashboardCustomizationController::class, 'applyTemplate'])->name('templates.apply');

                        // Preferences
                        Route::post('/preferences', [App\Http\Controllers\Api\DashboardCustomizationController::class, 'savePreferences'])->name('preferences.store');

                        // Import/Export
                        Route::get('/export', [App\Http\Controllers\Api\DashboardCustomizationController::class, 'exportDashboard'])->name('export');
                        Route::post('/import', [App\Http\Controllers\Api\DashboardCustomizationController::class, 'importDashboard'])->name('import');

                        // Reset
                        Route::post('/reset', [App\Http\Controllers\Api\DashboardCustomizationController::class, 'resetDashboard'])->name('reset');
                    });

                    Route::prefix('role-based')->as('role_based.')->group(function () {
                        Route::get('/', [App\Http\Controllers\Api\DashboardRoleBasedController::class, 'getRoleBasedDashboard'])->name('index');
                        Route::get('/widgets', [App\Http\Controllers\Api\DashboardRoleBasedController::class, 'getRoleWidgets'])->name('widgets');
                        Route::get('/metrics', [App\Http\Controllers\Api\DashboardRoleBasedController::class, 'getRoleMetrics'])->name('metrics');
                        Route::get('/alerts', [App\Http\Controllers\Api\DashboardRoleBasedController::class, 'getRoleAlerts'])->name('alerts');
                        Route::get('/permissions', [App\Http\Controllers\Api\DashboardRoleBasedController::class, 'getRolePermissions'])->name('permissions');
                        Route::get('/role-config', [App\Http\Controllers\Api\DashboardRoleBasedController::class, 'getRoleConfiguration'])->name('config');
                        Route::get('/projects', [App\Http\Controllers\Api\DashboardRoleBasedController::class, 'getAvailableProjects'])->name('projects');
                        Route::get('/summary', [App\Http\Controllers\Api\DashboardRoleBasedController::class, 'getDashboardSummary'])->name('summary');
                        Route::get('/project-context', [App\Http\Controllers\Api\DashboardRoleBasedController::class, 'getProjectContext'])->name('project_context');
                        Route::post('/switch-project', [App\Http\Controllers\Api\DashboardRoleBasedController::class, 'switchProjectContext'])->name('switch_project');
                    });

                    /*
                    |--------------------------------------------------------------------------
                    | Simple User Management Routes (With Authentication)
                    |--------------------------------------------------------------------------
                    */
                    Route::prefix('simple')->middleware(['production.security'])->as('dashboard.simple.')->group(function () {
                        Route::apiResource('users', UserController::class);
                    });

                    /*
                    |--------------------------------------------------------------------------
                    | Simple User Management V2 Routes (With SimpleJwtAuth)
                    |--------------------------------------------------------------------------
                    */
                    Route::prefix('users-v2')->as('users-v2.')->middleware(['production.security'])->group(function () {
                        Route::get('/', [UserControllerV2::class, 'index'])->name('index');
                        Route::post('/', [UserControllerV2::class, 'store'])->name('store');
                        Route::get('/profile', [UserControllerV2::class, 'profile'])->name('profile');
                        Route::get('/{id}', [UserControllerV2::class, 'show'])->name('show');
                        Route::put('/{id}', [UserControllerV2::class, 'update'])->name('update');
                        Route::delete('/{id}', [UserControllerV2::class, 'destroy'])->name('destroy');
                    });

                    /*
                    |--------------------------------------------------------------------------
                    | Task Assignment Routes
                    |--------------------------------------------------------------------------
                    */
                    // OWN-2026-024 O-8 phase 1: same codes as the api/dashboard group above.
                    Route::withoutMiddleware(['rbac'])->group(function () {
                        Route::prefix('tasks')->as('tasks.assignments.')->group(function () {
                            Route::get('/{taskId}/assignments', [TaskAssignmentController::class, 'getTaskAssignments'])->middleware('rbac:task.view')->name('index');
                            Route::post('/{taskId}/assignments', [TaskAssignmentController::class, 'store'])->middleware('rbac:task.assign')->name('store');
                        });

                        Route::prefix('assignments')->as('assignments.')->group(function () {
                            Route::put('/{assignmentId}', [TaskAssignmentController::class, 'update'])->middleware('rbac:task.assign')->name('update');
                            Route::delete('/{assignmentId}', [TaskAssignmentController::class, 'destroy'])->middleware('rbac:task.assign')->name('destroy');
                        });

                        Route::prefix('users')->as('users.assignments.')->group(function () {
                            Route::get('/{userId}/assignments', [TaskAssignmentController::class, 'getUserAssignments'])->middleware('rbac:task.view')->name('index');
                            Route::get('/{userId}/assignments/stats', [TaskAssignmentController::class, 'getUserStats'])->middleware('rbac:task.view')->name('stats');
                        });
                    });
                });
            });

            // Sidebar Config Management Routes
            Route::prefix('admin')->middleware(['auth:sanctum'])->group(function () {
                Route::prefix('sidebar-configs')->group(function () {
                    Route::get('/', [App\Http\Controllers\Api\SidebarConfigController::class, 'index'])->name('api.sidebar-configs.index');
                    Route::post('/', [App\Http\Controllers\Api\SidebarConfigController::class, 'store'])->name('api.sidebar-configs.store');
                    Route::get('/{sidebarConfig}', [App\Http\Controllers\Api\SidebarConfigController::class, 'show'])->name('api.sidebar-configs.show');
                    Route::put('/{sidebarConfig}', [App\Http\Controllers\Api\SidebarConfigController::class, 'update'])->name('api.sidebar-configs.update');
                    Route::delete('/{sidebarConfig}', [App\Http\Controllers\Api\SidebarConfigController::class, 'destroy'])->name('api.sidebar-configs.destroy');

                    // Custom routes
                    Route::get('/role/{role}', [App\Http\Controllers\Api\SidebarConfigController::class, 'getForRole'])->name('api.sidebar-configs.get-for-role');
                    Route::post('/clone', [App\Http\Controllers\Api\SidebarConfigController::class, 'clone'])->name('api.sidebar-configs.clone');
                    Route::put('/role/{role}/reset', [App\Http\Controllers\Api\SidebarConfigController::class, 'reset'])->name('api.sidebar-configs.reset');
                    Route::get('/default/{role}', [App\Http\Controllers\Api\SidebarConfigController::class, 'getDefault'])->name('api.sidebar-configs.get-default');
                });
            });

            // User Preferences Routes
            Route::prefix('user-preferences')->middleware(['auth:sanctum'])->group(function () {
                Route::get('/', [App\Http\Controllers\Api\UserPreferenceController::class, 'getPreferences'])->middleware('rbac:user-preferences.read')->name('api.user-preferences.get');
                Route::put('/', [App\Http\Controllers\Api\UserPreferenceController::class, 'updatePreferences'])->middleware('rbac:user-preferences.update')->name('api.user-preferences.update');
                Route::post('/pin', [App\Http\Controllers\Api\UserPreferenceController::class, 'pinItem'])->middleware('rbac:user-preferences.update')->name('api.user-preferences.pin');
                Route::post('/unpin', [App\Http\Controllers\Api\UserPreferenceController::class, 'unpinItem'])->middleware('rbac:user-preferences.update')->name('api.user-preferences.unpin');
                Route::post('/hide', [App\Http\Controllers\Api\UserPreferenceController::class, 'hideItem'])->middleware('rbac:user-preferences.update')->name('api.user-preferences.hide');
                Route::post('/show', [App\Http\Controllers\Api\UserPreferenceController::class, 'showItem'])->middleware('rbac:user-preferences.update')->name('api.user-preferences.show');
                Route::post('/custom-order', [App\Http\Controllers\Api\UserPreferenceController::class, 'setCustomOrder'])->middleware('rbac:user-preferences.update')->name('api.user-preferences.custom-order');
                Route::post('/theme', [App\Http\Controllers\Api\UserPreferenceController::class, 'setTheme'])->middleware('rbac:user-preferences.update')->name('api.user-preferences.theme');
                Route::post('/toggle-compact', [App\Http\Controllers\Api\UserPreferenceController::class, 'toggleCompactMode'])->middleware('rbac:user-preferences.update')->name('api.user-preferences.toggle-compact');
                Route::post('/toggle-badges', [App\Http\Controllers\Api\UserPreferenceController::class, 'toggleBadges'])->middleware('rbac:user-preferences.update')->name('api.user-preferences.toggle-badges');
                Route::post('/toggle-auto-expand', [App\Http\Controllers\Api\UserPreferenceController::class, 'toggleAutoExpandGroups'])->middleware('rbac:user-preferences.update')->name('api.user-preferences.toggle-auto-expand');
                Route::post('/reset', [App\Http\Controllers\Api\UserPreferenceController::class, 'resetPreferences'])->middleware('rbac:user-preferences.update')->name('api.user-preferences.reset');
                Route::get('/stats', [App\Http\Controllers\Api\UserPreferenceController::class, 'getStats'])->middleware('rbac:user-preferences.read')->name('api.user-preferences.stats');
                Route::post('/bulk-update', [App\Http\Controllers\Api\UserPreferenceController::class, 'bulkUpdate'])->middleware('rbac:user-preferences.update')->name('api.user-preferences.bulk-update');
            });
        }); // Close v1 prefix group

        // Include Z.E.N.A API routes
        require __DIR__ . '/api_zena.php';

        // OWN-2026-024 O-8, Owner decision QĐ-O8-1c "Chọn B1": bulk export needs work.export (Owner and Project Manager).
        // Finance and site_engineer, who exported by role name before, lose it on purpose.
        Route::middleware(['auth:sanctum', 'tenant.isolation', 'rbac:work.export'])->withoutMiddleware(['rbac'])->group(function () {
            Route::post('/tasks/bulk/export', [ExportController::class, 'exportTasks']);
            Route::post('/projects/bulk/export', [ExportController::class, 'exportProjects']);
        });

        Route::middleware(['auth:sanctum', 'tenant.isolation', 'rbac:task.update'])->post('/tasks/bulk/status-change', function (Request $request) {
            return response()->json([
                'success' => true,
                'message' => 'Bulk status change processed',
            ]);
        });
    }); // Close the main Route::group() at line 303
}); // Close the Route::group() at line 151

// == Module routes mounted explicitly (providers disabled) ==
require base_path('src/RBAC/routes/api.php');
require base_path('src/DocumentManagement/routes/api.php');
require base_path('src/Compensation/routes/api.php');
require base_path('src/CoreProject/routes/api.php');
require base_path('src/Notification/routes/api.php');
require base_path('src/WorkTemplate/routes/api.php');

// Password reset routes
Route::prefix('auth')->middleware(['rate.limit:auth'])->group(function () {
    Route::post('/password/reset', [PasswordResetController::class, 'sendResetLink'])->name('password.email');
    Route::post('/password/reset/confirm', [PasswordResetController::class, 'reset'])->name('password.update');
    Route::post('/password/reset/check-token', [PasswordResetController::class, 'checkToken'])->name('password.check-token');
});

Route::middleware(['auth:sanctum', 'tenant.isolation', 'rbac'])->group(function () {
    // Analytics routes
    Route::get('/analytics/tasks', [AnalyticsController::class, 'getTasksAnalytics']);
    Route::get('/analytics/projects', [AnalyticsController::class, 'getProjectsAnalytics']);
    Route::get('/analytics/dashboard', [AnalyticsController::class, 'getDashboardAnalytics']);
});

// Admin Dashboard API Routes (protected)
// OWN-2026-024 H2a: host-level console = explicit platform permission (was the non-permission string `rbac:admin`, which only
// the legacy super_admin short-circuit could pass). /activities and /alerts (static mock data, zero references) were retired (D2).
Route::prefix('admin/dashboard')->middleware(['auth:sanctum', 'tenant.isolation', 'rbac:platform.ops.view'])->group(function () {
    Route::get('/stats', [App\Http\Controllers\Api\Admin\DashboardController::class, 'getStats'])->name('api.v1.admin.dashboard.stats');
    Route::get('/metrics', [App\Http\Controllers\Api\Admin\DashboardController::class, 'getMetrics'])->name('api.v1.admin.dashboard.metrics');
});

if (app()->environment(['local', 'testing'])) {
    Route::get('test', function () {
        return response()->json(['message' => 'Test route working']);
    });

    Route::get('test-controller', [\App\Http\Controllers\Api\DashboardController::class, 'getCsrfToken']);
}

// CSRF Token endpoint (public - no authentication required)
Route::get('csrf-token', [\App\Http\Controllers\Api\DashboardController::class, 'getCsrfToken']);

// Authenticated support routes
Route::middleware(['auth:sanctum', 'tenant.isolation', 'rate.limit:api'])->group(function () {
    Route::middleware(['rbac'])->group(function () {
        Route::get('dashboard/data', [\App\Http\Controllers\Api\DashboardController::class, 'getDashboardData']);
        Route::get('dashboard/analytics', [\App\Http\Controllers\Api\DashboardController::class, 'getAnalytics']);
        Route::get('dashboard/notifications', [\App\Http\Controllers\Api\DashboardController::class, 'getNotifications'])
            ->withoutMiddleware(['rbac'])->middleware('rbac:notification.read'); // O-8 phase 1 (Owner "Chọn A"): own inbox only
        Route::get('dashboard/preferences', [\App\Http\Controllers\Api\DashboardController::class, 'getPreferences']);
    });

    // Cache Management Routes — OWN-2026-024 H2a: read = platform.ops.view, shared-cache mutation = platform.cache.manage.
    Route::prefix('cache')->group(function () {
        Route::middleware(['rbac:platform.ops.view'])->group(function () {
            Route::get('stats', [\App\Http\Controllers\Api\CacheController::class, 'getStats']);
            Route::get('config', [\App\Http\Controllers\Api\CacheController::class, 'getConfig']);
        });
        Route::middleware(['rbac:platform.cache.manage'])->group(function () {
            Route::post('invalidate/key', [\App\Http\Controllers\Api\CacheController::class, 'invalidateKey']);
            Route::post('invalidate/tags', [\App\Http\Controllers\Api\CacheController::class, 'invalidateTags']);
            Route::post('invalidate/pattern', [\App\Http\Controllers\Api\CacheController::class, 'invalidatePattern']);
            Route::post('warmup', [\App\Http\Controllers\Api\CacheController::class, 'warmUp']);
            Route::post('clear', [\App\Http\Controllers\Api\CacheController::class, 'clearAll']);
        });
    });

    // WebSocket Management Routes
    Route::prefix('websocket')->group(function () {
        // OWN-2026-024 H2a: read = platform.ops.view; anything that publishes (incl. the GET /test probe) = platform.realtime.broadcast.
        Route::middleware(['rbac:platform.ops.view'])->group(function () {
            Route::get('info', [\App\Http\Controllers\Api\WebSocketController::class, 'getConnectionInfo']);
            Route::get('stats', [\App\Http\Controllers\Api\WebSocketController::class, 'getStats']);
            Route::get('channels', [\App\Http\Controllers\Api\WebSocketController::class, 'getChannels']);
        });
        Route::middleware(['rbac:platform.realtime.broadcast'])->group(function () {
            Route::get('test', [\App\Http\Controllers\Api\WebSocketController::class, 'testConnection']);
            Route::post('broadcast', [\App\Http\Controllers\Api\WebSocketController::class, 'broadcast']);
            Route::post('notification', [\App\Http\Controllers\Api\WebSocketController::class, 'sendNotification']);
        });

        Route::post('online', [\App\Http\Controllers\Api\WebSocketController::class, 'markOnline']);
        Route::post('offline', [\App\Http\Controllers\Api\WebSocketController::class, 'markOffline']);
        Route::post('activity', [\App\Http\Controllers\Api\WebSocketController::class, 'updateActivity']);
    });

    // Legacy Route Monitoring Routes (protected)
    // OWN-2026-024 H2a: reports = platform.ops.view; writing or clearing the shared telemetry = platform.maintenance.execute.
    Route::prefix('legacy-routes')->group(function () {
        Route::middleware(['rbac:platform.ops.view'])->group(function () {
            Route::get('/usage', [App\Http\Controllers\Api\LegacyRouteMonitoringController::class, 'getUsageStats']);
            Route::get('/migration-phase', [App\Http\Controllers\Api\LegacyRouteMonitoringController::class, 'getMigrationPhaseStats']);
            Route::get('/report', [App\Http\Controllers\Api\LegacyRouteMonitoringController::class, 'generateReport']);
        });
        Route::middleware(['rbac:platform.maintenance.execute'])->group(function () {
            Route::post('/record-usage', [App\Http\Controllers\Api\LegacyRouteMonitoringController::class, 'recordUsage']);
            Route::post('/cleanup', [App\Http\Controllers\Api\LegacyRouteMonitoringController::class, 'cleanup'])->middleware('platform.guarded:legacy-routes.cleanup');
        });
    });

    // Dashboard preferences update (no caching)
    Route::middleware(['rbac'])->group(function () {
        Route::put('dashboard/preferences', [\App\Http\Controllers\Api\DashboardController::class, 'updatePreferences']);
    });
});
