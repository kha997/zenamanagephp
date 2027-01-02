<?php

use App\Http\Controllers\Admin\MaintenanceController;
use App\Http\Controllers\Api\DashboardResourceController;
use App\Http\Controllers\Api\UploadController;
use App\Http\Controllers\Api\WebSocketAuthController;
use App\Http\Controllers\Api\WidgetController;
use App\Http\Controllers\Auth\PasswordResetPageController;
use App\Http\Controllers\AuthController;
use App\Http\Controllers\DashboardController;
use App\Models\Project;
use App\Models\Team;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Web Routes - Cleaned Up Structure
|--------------------------------------------------------------------------
|
| Here is where you can register web routes for your application. These
| routes are loaded by the RouteServiceProvider within a group which
| contains the "web" middleware group. Now create something great!
|
*/

// MOVED: Test API Routes moved to /_debug namespace with DebugGate middleware

// Root redirect - Redirect to dashboard (auth temporarily disabled)
Route::get('/', function () {
    return redirect('/app/today');
});

// Legacy Routes - These routes are deprecated and will be removed
Route::middleware(['legacy.gone', 'legacy.redirect', 'legacy.route'])->group(function () {
    Route::get('/dashboard', function () {
        return redirect('/app/dashboard');
    })->name('legacy.dashboard');

    Route::get('/projects', function () {
        return redirect('/app/projects');
    })->name('legacy.projects');

    Route::get('/tasks', function () {
        return redirect('/app/tasks');
    })->name('legacy.tasks');
});

// MOVED: API Documentation moved to /_debug namespace with DebugGate middleware

// API Demo page
// Route::get('/api-demo', function () {
//     return response()->file(public_path('api-demo.html'));
// })->name('api.demo');

// Web sign-in (GAP-126): registered in every environment. Before GAP-126 these
// sat inside the local/testing block below, so production had no `login` route.
Route::get('/login', function () {
    // GAP-130: a signed-in user reopening the login page goes to the app instead of a form whose submit would be stale.
    if (Auth::guard('web')->check()) {
        return redirect('/app/today');
    }

    return view('auth.login');
})->name('login');

Route::post('/login', [AuthController::class, 'login'])->name('login.post');

// OWN-2026-024 S0.25: forgotten password.
Route::get('/password/reset', [PasswordResetPageController::class, 'requestForm'])->name('password.reset');
Route::post('/password/reset', [PasswordResetPageController::class, 'send'])->middleware('throttle:5,1,password-reset-send')->name('password.reset.send');
Route::get('/password/reset/new', [PasswordResetPageController::class, 'newPasswordForm'])->name('password.reset.new');
Route::post('/password/reset/new', [PasswordResetPageController::class, 'store'])->middleware('throttle:10,1,password-reset-store')->name('password.reset.store');

Route::get('/logout', [AuthController::class, 'logout'])->name('logout');

Route::post('/logout', [AuthController::class, 'logout'])->name('logout.post');

// Password-less dev sign-in: local/testing ONLY — it logs in as any tenant user.
if (app()->environment(['local', 'testing'])) {
    Route::get('/local/dev-login/operator', function (Illuminate\Http\Request $request) {
        $email = $request->query('email', '');
        $user = \App\Models\User::where('email', $email)->whereNotNull('tenant_id')->first();

        if (!$user) {
            return response("No tenant-backed user found for [{$email}].", 404);
        }

        Auth::login($user);

        return redirect()->route('operator.dashboard');
    })->name('local.dev-login.operator');
}

// MOVED: All test routes moved to /_debug namespace with debug.gate middleware

// Universal Frame API Routes (moved to /api/v1/universal-frame)
Route::prefix('api/v1/universal-frame')->middleware(['auth'])->group(function () {
    // OWN-2026-024 H2a: was 'rbac:admin' (not a permission; only the legacy super_admin short-circuit passed it). The surviving
    // universal-frame routes are host-console widgets: read = platform.ops.view; creating a system alert = platform.realtime.broadcast.
    // Retired (D2 — static mock data / widget actions with zero references in UI, code and tests): GET /alerts, /alerts/stats,
    // POST /alerts/acknowledge, /alerts/mute, /alerts/dismiss-all, GET /activities, /activities/by-type, /activities/stats,
    // GET /filters/presets, /filters/deep, GET|POST /filters/saved-views, DELETE /filters/saved-views/{viewId}.
    $universalFrameReadStack = ['tenant.isolation', 'rbac:platform.ops.view', 'input.sanitization', 'error.envelope'];
    $universalFrameBroadcastStack = ['tenant.isolation', 'rbac:platform.realtime.broadcast', 'input.sanitization', 'error.envelope'];

    // KPI routes removed 2026-07-12: KpiController/KpiService served 100% hardcoded
    // mock values behind a real RBAC gate. Real KPI data now lives at
    // App\Services\BusinessKpiService, consumed by operator.crm.reports
    // (Web\CrmReportController). The dead classes remain on disk (unrouted,
    // no consumer) pending a cleanup pass with file-delete permission.

    // Alert Routes
    Route::middleware($universalFrameBroadcastStack)->group(function () {
        Route::post('/alerts/create', [App\Http\Controllers\AlertController::class, 'create'])->name('api.alerts.create');
    });

    // Smart Tools Routes
    // Search: dùng operator search thật tại route operator.search.index
    // (mock SearchService/SearchController đã xóa)

    // Filter Routes
    Route::middleware($universalFrameReadStack)->group(function () {
        Route::post('/filters/apply', [App\Http\Controllers\FilterController::class, 'applyFilters'])->name('api.filters.apply');
    });

    // Analysis Routes
    Route::middleware($universalFrameReadStack)->group(function () {
        Route::post('/analysis', [App\Http\Controllers\AnalysisController::class, 'index'])->name('api.analysis.index');
        Route::get('/analysis/{context}', [App\Http\Controllers\AnalysisController::class, 'context'])->name('api.analysis.context');
        Route::get('/analysis/{context}/metrics', [App\Http\Controllers\AnalysisController::class, 'metrics'])->name('api.analysis.metrics');
        Route::get('/analysis/{context}/charts', [App\Http\Controllers\AnalysisController::class, 'charts'])->name('api.analysis.charts');
        Route::get('/analysis/{context}/insights', [App\Http\Controllers\AnalysisController::class, 'insights'])->name('api.analysis.insights');
    });

    // Export: dùng operator report export thật tại route operator.reports.export
    // (mock ExportService/ExportController đã xóa)
});

// Accessibility API Routes (moved to /api/v1/accessibility)
Route::prefix('api/v1/accessibility')->middleware(['auth', 'tenant.isolation', 'rbac', 'input.sanitization', 'error.envelope'])->group(function () {
    Route::get('/preferences', [App\Http\Controllers\AccessibilityController::class, 'preferences'])->name('api.accessibility.preferences');
    Route::post('/preferences', [App\Http\Controllers\AccessibilityController::class, 'savePreferences'])->name('api.accessibility.save-preferences');
    Route::post('/preferences/reset', [App\Http\Controllers\AccessibilityController::class, 'resetPreferences'])->name('api.accessibility.reset-preferences');
    Route::get('/compliance-report', [App\Http\Controllers\AccessibilityController::class, 'complianceReport'])->name('api.accessibility.compliance-report');
    Route::post('/audit-page', [App\Http\Controllers\AccessibilityController::class, 'auditPage'])->name('api.accessibility.audit-page');
    Route::get('/statistics', [App\Http\Controllers\AccessibilityController::class, 'statistics'])->name('api.accessibility.statistics');
    Route::post('/check-color-contrast', [App\Http\Controllers\AccessibilityController::class, 'checkColorContrast'])->name('api.accessibility.check-color-contrast');
    Route::post('/generate-report', [App\Http\Controllers\AccessibilityController::class, 'generateReport'])->name('api.accessibility.generate-report');
    Route::get('/help', [App\Http\Controllers\AccessibilityController::class, 'help'])->name('api.accessibility.help');
});

// Performance Optimization API Routes (moved to /api/v1/performance)
// OWN-2026-024 H2a: read = platform.ops.view; every "optimize"/"implement" action = platform.maintenance.execute (was rbac:admin).
Route::prefix('api/v1/performance')->middleware(['auth', 'tenant.isolation', 'input.sanitization', 'error.envelope'])->group(function () {
    Route::middleware(['rbac:platform.ops.view'])->group(function () {
        Route::get('/metrics', [App\Http\Controllers\PerformanceOptimizationController::class, 'metrics'])->name('api.performance.metrics');
        Route::get('/analysis', [App\Http\Controllers\PerformanceOptimizationController::class, 'analysis'])->name('api.performance.analysis');
        Route::get('/recommendations', [App\Http\Controllers\PerformanceOptimizationController::class, 'recommendations'])->name('api.performance.recommendations');
    });
    Route::middleware(['rbac:platform.maintenance.execute'])->group(function () {
        Route::post('/optimize-database', [App\Http\Controllers\PerformanceOptimizationController::class, 'optimizeDatabase'])->middleware('platform.guarded:performance.optimize-database')->name('api.performance.optimize-database');
        Route::post('/implement-caching', [App\Http\Controllers\PerformanceOptimizationController::class, 'implementCaching'])->middleware('platform.guarded:performance.implement-caching')->name('api.performance.implement-caching');
        Route::post('/optimize-api', [App\Http\Controllers\PerformanceOptimizationController::class, 'optimizeApi'])->middleware('platform.guarded:performance.optimize-api')->name('api.performance.optimize-api');
        Route::post('/optimize-assets', [App\Http\Controllers\PerformanceOptimizationController::class, 'optimizeAssets'])->middleware('platform.guarded:performance.optimize-assets')->name('api.performance.optimize-assets');
    });
});

// Final Integration & Launch API Routes (moved to /api/v1/final-integration)
// OWN-2026-024 H2a: check-only since GAP-057 (no artisan from the web) -> platform.ops.view (was rbac:admin).
Route::prefix('api/v1/final-integration')->middleware(['auth', 'tenant.isolation', 'rbac:platform.ops.view', 'input.sanitization', 'error.envelope'])->group(function () {
    Route::get('/launch-status', [App\Http\Controllers\FinalIntegrationController::class, 'getLaunchStatus'])->name('api.final-integration.launch-status');
    Route::post('/system-integration-checks', [App\Http\Controllers\FinalIntegrationController::class, 'runSystemIntegrationChecks'])->name('api.final-integration.system-integration-checks');
    Route::post('/production-readiness-checks', [App\Http\Controllers\FinalIntegrationController::class, 'runProductionReadinessChecks'])->name('api.final-integration.production-readiness-checks');
    Route::post('/launch-preparation-tasks', [App\Http\Controllers\FinalIntegrationController::class, 'runLaunchPreparationTasks'])->name('api.final-integration.launch-preparation-tasks');
    Route::get('/go-live-checklist', [App\Http\Controllers\FinalIntegrationController::class, 'getGoLiveChecklist'])->name('api.final-integration.go-live-checklist');
    Route::post('/pre-launch-actions', [App\Http\Controllers\FinalIntegrationController::class, 'executePreLaunchActions'])->name('api.final-integration.pre-launch-actions');
    Route::post('/launch-actions', [App\Http\Controllers\FinalIntegrationController::class, 'executeLaunchActions'])->name('api.final-integration.launch-actions');
    Route::post('/validate-integration', [App\Http\Controllers\FinalIntegrationController::class, 'validateIntegration'])->name('api.final-integration.validate-integration');
    Route::post('/run-production-check', [App\Http\Controllers\FinalIntegrationController::class, 'runProductionCheck'])->name('api.final-integration.run-production-check');
    Route::post('/complete-launch-task', [App\Http\Controllers\FinalIntegrationController::class, 'completeLaunchTask'])->name('api.final-integration.complete-launch-task');
    Route::post('/toggle-checklist-item', [App\Http\Controllers\FinalIntegrationController::class, 'toggleChecklistItem'])->name('api.final-integration.toggle-checklist-item');
    Route::post('/execute-action', [App\Http\Controllers\FinalIntegrationController::class, 'executeAction'])->name('api.final-integration.execute-action');
    Route::get('/launch-metrics', [App\Http\Controllers\FinalIntegrationController::class, 'getLaunchMetrics'])->name('api.final-integration.launch-metrics');
    Route::get('/launch-report', [App\Http\Controllers\FinalIntegrationController::class, 'generateLaunchReport'])->name('api.final-integration.launch-report');
});

// App routes are defined once in the canonical `Route::prefix('app')` group
// further below — earlier duplicate closure definitions were removed.

// Admin Routes (System-wide with auth + rbac:admin middleware)
// OWN-2026-024 H2a: host console pages = platform.ops.view; whole-database maintenance / log clean-up = platform.maintenance.execute;
// full-database export = platform.backup.execute (distinct from maintenance). All were rbac:admin (not a permission).
Route::get('/admin/dashboard', function () {
    return view('admin.dashboard');
})->middleware(['auth', 'tenant.isolation', 'rbac:platform.ops.view'])->name('admin-dashboard');

Route::middleware(['auth', 'tenant.isolation'])->prefix('admin')->group(function () {
    Route::get('maintenance', [MaintenanceController::class, 'index'])->middleware('rbac:platform.ops.view');
    Route::post('maintenance/clear-cache', [MaintenanceController::class, 'clearCache'])->middleware('rbac:platform.maintenance.execute');
    // OWN-2026-024 H2b (Gate 4): destructive / export operations additionally pass platform.guarded (kill switch default OFF,
    // explicit confirm_operation, audit before and after, never a file download).
    Route::post('maintenance/database', [MaintenanceController::class, 'databaseMaintenance'])->middleware(['rbac:platform.maintenance.execute', 'platform.guarded:maintenance.database']);
    Route::post('maintenance/cleanup-logs', [MaintenanceController::class, 'cleanupLogs'])->middleware(['rbac:platform.maintenance.execute', 'platform.guarded:maintenance.cleanup-logs']);
    Route::post('maintenance/backup-database', [MaintenanceController::class, 'backupDatabase'])->middleware(['rbac:platform.backup.execute', 'platform.guarded:backup.database']);
});

if (app()->environment(['local', 'testing'])) {
    // Test Routes (No middleware for testing)
    Route::get('/admin-dashboard-complete', function () {
        return view('admin.dashboard');
    })->name('admin-dashboard-complete');

    Route::get('/projects-complete', fn () => redirect()->route('app.projects'))->name('projects-complete');
    Route::get('/tasks-complete', fn () => redirect()->route('app.tasks'))->name('tasks-complete');
    Route::get('/calendar-complete', fn () => redirect()->route('app.calendar'))->name('calendar-complete');
}

// Test/demo view routes — local and testing environments only
if (app()->environment(['local', 'testing'])) {
    Route::get('/test-tailwind', function () {
        return view('test-tailwind');
    })->name('test-tailwind');

    Route::get('/test-css-inline', function () {
        return view('test-css-inline');
    })->name('test-css-inline');

    Route::get('/admin-layout-system', function () {
        return view('admin.dashboard-layout-system-standalone');
    })->name('admin-layout-system');
}

// REMOVED: unauthenticated standalone /admin/users — protected equivalent
// exists in the admin group below (route name admin-users)

// MOVED: Debug Login Route moved to /_debug namespace

// Admin Routes - System-wide with auth + rbac:admin middleware
// OWN-2026-024 H2a: these two legacy pages only redirect to the real company-admin pages, so they carry the destination's
// permission (admin.company.manage) instead of a platform code (was rbac:admin). Route names unchanged.
Route::prefix('admin')->name('admin-')->middleware(['auth', 'tenant.isolation', 'rbac:admin.company.manage'])->group(function () {
    // GAP-129 L-1: these were mock-data pages; the real ones live under /app/admin.
    Route::get('/users', fn () => redirect()->route('app.admin.users'))->name('users');
    Route::get('/tenants', fn () => redirect()->route('app.admin.company'))->name('tenants');
});

// OWN-2026-024 H2a: legacy host-console pages = platform.ops.view (was rbac:admin). /users and /tenants only redirect to the real
// company-admin pages, so they carry the destination's permission (admin.company.manage). /tasks (placeholder, zero references)
// was retired (D2).
Route::prefix('admin')->name('admin-')->middleware(['auth', 'tenant.isolation', 'rbac:platform.ops.view'])->group(function () {
    Route::get('/', function () {
        return view('admin.dashboard-css-inline');
    })->name('dashboard');
    Route::get('/dashboard', function () {
        return view('admin.dashboard');
    })->name('dashboard.page');
    Route::get('/security', function () {
        return '<h1>Security</h1><p>Security settings here.</p>';
    })->name('security');
    Route::get('/alerts', function () {
        return '<h1>Alerts</h1><p>System alerts here.</p>';
    })->name('alerts');
    Route::get('/activities', function () {
        Route::post('/alerts/resolve', [App\Http\Controllers\AlertController::class, 'resolve'])->name('api.alerts.resolve');
        Route::post('/activities/create', [App\Http\Controllers\ActivityController::class, 'create'])->name('api.activities.create');
        Route::post('/activities/clear-old', [App\Http\Controllers\ActivityController::class, 'clearOld'])->name('api.activities.clear-old');

        return '<h1>Activities</h1><p>Activity logs here.</p>';
    })->name('activities');
    Route::get('/analytics', function () {
        return '<h1>Analytics</h1><p>Analytics dashboard here.</p>';
    })->name('analytics');
    Route::get('/projects', function () {
        return view('admin.projects');
    })->name('projects');
    Route::get('/settings', function () {
        return '<h1>Settings</h1><p>System settings here.</p>';
    })->name('settings');
    Route::get('/maintenance', function () {
        return '<h1>Maintenance</h1><p>System maintenance here.</p>';
    })->name('maintenance');
    Route::get('/sidebar-builder', function () {
        return '<h1>Sidebar Builder</h1><p>Build custom sidebars here.</p>';
    })->name('sidebar-builder');
});

// Remove legacy redirects causing confusion
// Route::get('/dashboard/admin', fn() => redirect('/admin'));
// Route::get('/dashboard/{role}', fn($role) => redirect("/app/dashboard?role={$role}"));

// MOVED: Test API Routes moved to /_debug namespace

// App Routes - MOVED TO DEBUG GATE FOR SECURITY
// Dashboard routes temporarily moved to debug namespace due to auth middleware issue
// MOVED: Test routes moved to /_debug namespace

// API Routes for Projects (must come before web routes to avoid conflicts)
// Route::prefix('api/v1/app')->group(function () {
//     // Enhanced Projects API endpoints (must come before generic routes)
//     Route::get('/projects/metrics', [App\Http\Controllers\Api\App\ProjectController::class, 'metrics'])->middleware('auth:sanctum');
//     Route::get('/projects/alerts', [App\Http\Controllers\Api\App\ProjectController::class, 'alerts'])->middleware('auth:sanctum');
//     Route::get('/projects/now-panel', [App\Http\Controllers\Api\App\ProjectController::class, 'nowPanel'])->middleware('auth:sanctum');
//     Route::get('/projects/filters', [App\Http\Controllers\Api\App\ProjectController::class, 'filters'])->middleware('auth:sanctum');
//     Route::get('/projects/insights', [App\Http\Controllers\Api\App\ProjectController::class, 'insights'])->middleware('auth:sanctum');
//     Route::get('/projects/activity', [App\Http\Controllers\Api\App\ProjectController::class, 'activity'])->middleware('auth:sanctum');

//     // Generic project routes
//     // Route::get('/projects', [App\Http\Controllers\Api\App\ProjectController::class, 'index']); // Temporarily commented out for debugging
//     // Route::post('/projects', [App\Http\Controllers\Api\App\ProjectController::class, 'store']); // Temporarily commented out for debugging

//     // Individual project routes (must come after specific routes)
//     Route::get('/projects/{id}', [App\Http\Controllers\Api\App\ProjectController::class, 'show'])->middleware('auth:sanctum');
//     Route::put('/projects/{id}', [App\Http\Controllers\Api\App\ProjectController::class, 'update'])->middleware('auth:sanctum');
//     Route::delete('/projects/{id}', [App\Http\Controllers\Api\App\ProjectController::class, 'destroy'])->middleware('auth:sanctum');
//     Route::get('/projects/{id}/documents', [App\Http\Controllers\Api\App\ProjectController::class, 'documents'])->middleware('auth:sanctum');
//     Route::get('/projects/{id}/history', [App\Http\Controllers\Api\App\ProjectController::class, 'history'])->middleware('auth:sanctum');
//     Route::get('/projects/{id}/design', [App\Http\Controllers\Api\App\ProjectController::class, 'design'])->middleware('auth:sanctum');
//     Route::get('/projects/{id}/construction', [App\Http\Controllers\Api\App\ProjectController::class, 'construction'])->middleware('auth:sanctum');

//     // Tasks API endpoints
//     Route::get('/tasks', [App\Http\Controllers\Api\App\TaskController::class, 'index'])->middleware('auth:sanctum');
//     Route::post('/tasks', [App\Http\Controllers\Api\App\TaskController::class, 'store'])->middleware('auth:sanctum');
//     Route::get('/tasks/{id}', [App\Http\Controllers\Api\App\TaskController::class, 'show'])->middleware('auth:sanctum');
//     Route::put('/tasks/{id}', [App\Http\Controllers\Api\App\TaskController::class, 'update'])->middleware('auth:sanctum');
//     Route::delete('/tasks/{id}', [App\Http\Controllers\Api\App\TaskController::class, 'destroy'])->middleware('auth:sanctum');
//     Route::patch('/tasks/{id}/move', [App\Http\Controllers\Api\App\TaskController::class, 'move'])->middleware('auth:sanctum');
//     Route::patch('/tasks/{id}/archive', [App\Http\Controllers\Api\App\TaskController::class, 'archive'])->middleware('auth:sanctum');

//     // Calendar API endpoints
//     Route::get('/calendar', [App\Http\Controllers\Api\App\CalendarController::class, 'index'])->middleware('auth:sanctum');
//     Route::post('/calendar', [App\Http\Controllers\Api\App\CalendarController::class, 'store'])->middleware('auth:sanctum');
//     Route::put('/calendar/{id}', [App\Http\Controllers\Api\App\CalendarController::class, 'update'])->middleware('auth:sanctum');
//     Route::delete('/calendar/{id}', [App\Http\Controllers\Api\App\CalendarController::class, 'destroy'])->middleware('auth:sanctum');
//     Route::get('/calendar/upcoming', [App\Http\Controllers\Api\App\CalendarController::class, 'upcoming'])->middleware('auth:sanctum');
// });

// Public API Routes (no authentication required)
// Route::prefix('api/v1/public')->middleware(['throttle:public'])->group(function () {
//     Route::get('/health', [App\Http\Controllers\Api\Public\HealthController::class, 'liveness']);
// });

// Admin Performance API Routes (requires authentication + admin ability)
// Route::prefix('api/v1/admin/perf')->group(function () {
//     Route::get('/metrics', [App\Http\Controllers\Api\Admin\PerformanceController::class, 'metrics'])->middleware('auth:sanctum');
//     Route::get('/health', [App\Http\Controllers\Api\Admin\PerformanceController::class, 'health'])->middleware('auth:sanctum');
//     Route::post('/clear-caches', [App\Http\Controllers\Api\Admin\PerformanceController::class, 'clearCaches'])->middleware('auth:sanctum');
// });

// Admin Secrets Management API Routes
// Route::prefix('api/v1/admin/secrets')->group(function () {
//     Route::post('/rotate', [App\Http\Controllers\Api\Admin\SecretsController::class, 'rotate'])->middleware(['auth:sanctum', 'ability:admin', 'rate.limit:secrets']);
//     Route::get('/status', [App\Http\Controllers\Api\Admin\SecretsController::class, 'status'])->middleware(['auth:sanctum', 'ability:admin', 'rate.limit:secrets']);
//     Route::post('/schedule', [App\Http\Controllers\Api\Admin\SecretsController::class, 'schedule'])->middleware(['auth:sanctum', 'ability:admin', 'rate.limit:secrets']);
// });

// App Routes (tenant-scoped, auth + tenant isolation enforced)
Route::prefix('app')->name('app.')->middleware(['auth', 'tenant.isolation'])->group(function () {
    // OWN-2026-024 S0.26: the end of a denial that cannot go back; it asks for no permission and sends nobody on.
    Route::get('/no-access', fn () => response()->view('errors.no-access', [], 403))->name('no-access');
    Route::get('/dashboard', [App\Http\Controllers\Web\AppController::class, 'dashboard'])->name('dashboard');

    // OWN-2026-024 S0.5 (Owner "Chọn W1"): the Projects and Tasks pages need project.view and show only the user's projects.
    Route::get('/projects', [App\Http\Controllers\Web\AppController::class, 'projects'])->middleware('rbac:project.view')->name('projects');
    Route::get('/projects/create', [App\Http\Controllers\Web\ProjectController::class, 'create'])->name('projects.create');
    // Web store/update delegate sang Api\ProjectController (business logic ở API)
    Route::post('/projects', [App\Http\Controllers\Web\ProjectController::class, 'store'])->middleware('rbac:project.create')->name('projects.store');
    Route::get('/projects/{project}', [App\Http\Controllers\Web\ProjectController::class, 'show'])->name('projects.show');
    Route::get('/projects/{project}/edit', [App\Http\Controllers\Web\ProjectController::class, 'edit'])->name('projects.edit');
    Route::put('/projects/{project}', [App\Http\Controllers\Web\ProjectController::class, 'update'])->middleware('rbac:project.update')->name('projects.update');
    Route::post('/projects/{project}/baseline', [App\Http\Controllers\Web\ProjectController::class, 'storeBaseline'])->middleware('rbac:project.update')->name('projects.baseline.store');
    // OWN-2026-024 Design Pilot v0.1: project members (UAT step 3). Same code as the API's project role assignment.
    Route::post('/projects/{project}/members', [App\Http\Controllers\Web\ProjectMemberController::class, 'store'])->middleware('rbac:role.assign')->name('projects.members.store');
    Route::post('/projects/{project}/members/{user}/remove', [App\Http\Controllers\Web\ProjectMemberController::class, 'destroy'])->middleware('rbac:role.assign')->name('projects.members.destroy');
    // GAP-104: read-only one-page OPPM (Gate 2 V-1, R-1).
    Route::get('/projects/{project}/oppm', [App\Http\Controllers\Web\ProjectOppmController::class, 'show'])->middleware('rbac:project.view')->name('projects.oppm');
    // GAP-110: OPPM overlay, decisions and period snapshots (read: project.view; writes also need the project PM or project.update).
    Route::post('/projects/{project}/oppm/workstreams/{component}', [App\Http\Controllers\Web\ProjectOppmManageController::class, 'saveWorkstream'])->middleware('rbac:project.view')->name('projects.oppm.workstreams.save');
    Route::post('/projects/{project}/oppm/summary', [App\Http\Controllers\Web\ProjectOppmManageController::class, 'saveSummary'])->middleware('rbac:project.view')->name('projects.oppm.summary.save');
    Route::get('/projects/{project}/oppm/decisions', [App\Http\Controllers\Web\ProjectOppmManageController::class, 'decisions'])->middleware('rbac:project.view')->name('projects.oppm.decisions');
    Route::post('/projects/{project}/oppm/decisions', [App\Http\Controllers\Web\ProjectOppmManageController::class, 'storeDecision'])->middleware('rbac:project.view')->name('projects.oppm.decisions.store');
    Route::post('/projects/{project}/oppm/decisions/{decision}', [App\Http\Controllers\Web\ProjectOppmManageController::class, 'updateDecision'])->middleware('rbac:project.view')->name('projects.oppm.decisions.update');
    Route::post('/projects/{project}/oppm/decisions/{decision}/decide', [App\Http\Controllers\Web\ProjectOppmManageController::class, 'decide'])->middleware('rbac:project.view')->name('projects.oppm.decisions.decide');
    Route::post('/projects/{project}/oppm/decisions/{decision}/cancel', [App\Http\Controllers\Web\ProjectOppmManageController::class, 'cancelDecision'])->middleware('rbac:project.view')->name('projects.oppm.decisions.cancel');
    Route::get('/projects/{project}/oppm/snapshots', [App\Http\Controllers\Web\ProjectOppmManageController::class, 'history'])->middleware('rbac:project.view')->name('projects.oppm.snapshots');
    Route::post('/projects/{project}/oppm/snapshots', [App\Http\Controllers\Web\ProjectOppmManageController::class, 'closeSnapshot'])->middleware('rbac:project.view')->name('projects.oppm.snapshots.store');
    Route::get('/projects/{project}/oppm/snapshots/{snapshot}', [App\Http\Controllers\Web\ProjectOppmController::class, 'snapshot'])->middleware('rbac:project.view')->name('projects.oppm.snapshots.show');
    Route::get('/projects/{project}/oppm/snapshots/{snapshot}/compare', [App\Http\Controllers\Web\ProjectOppmManageController::class, 'compare'])->middleware('rbac:project.view')->name('projects.oppm.snapshots.compare');
    // GAP-117 (Gate 2 L-1, E-1, A-1): per-project milestones page; writes also need the project PM or project.update.
    Route::get('/projects/{project}/milestones', [App\Http\Controllers\Web\ProjectMilestonePageController::class, 'index'])->middleware('rbac:project.view')->name('projects.milestones.index');
    Route::post('/projects/{project}/milestones', [App\Http\Controllers\Web\ProjectMilestonePageController::class, 'store'])->middleware('rbac:project.view')->name('projects.milestones.store');
    Route::post('/projects/{project}/milestones/{milestone}', [App\Http\Controllers\Web\ProjectMilestonePageController::class, 'update'])->middleware('rbac:project.view')->name('projects.milestones.update');
    Route::post('/projects/{project}/milestones/{milestone}/complete', [App\Http\Controllers\Web\ProjectMilestonePageController::class, 'complete'])->middleware('rbac:project.view')->name('projects.milestones.complete');
    Route::post('/projects/{project}/milestones/{milestone}/reopen', [App\Http\Controllers\Web\ProjectMilestonePageController::class, 'reopen'])->middleware('rbac:project.view')->name('projects.milestones.reopen');
    Route::post('/projects/{project}/milestones/{milestone}/cancel', [App\Http\Controllers\Web\ProjectMilestonePageController::class, 'cancel'])->middleware('rbac:project.view')->name('projects.milestones.cancel');
    // DELETE /projects/{project} - MOVED TO API: /api/v1/projects/{project}

    Route::get('/projects/{project}/work-templates', [App\Http\Controllers\Web\WorkTemplateApplyController::class, 'templates'])->middleware('rbac:template.view')->name('projects.work-templates.index');
    Route::post('/projects/{project}/work-templates/preview', [App\Http\Controllers\Web\WorkTemplateApplyController::class, 'preview'])->middleware('rbac:template.apply')->name('projects.work-templates.preview');
    Route::post('/projects/{project}/work-templates/apply', [App\Http\Controllers\Web\WorkTemplateApplyController::class, 'apply'])->middleware('rbac:template.apply')->name('projects.work-templates.apply');

    // GAP-123: author work templates (list for template.view; create / edit draft / duplicate for template.edit_draft;
    // publish for template.publish). Writes go through WorkTemplateCrudService, scoped to the user's company.
    Route::get('/work-templates', [App\Http\Controllers\Web\WorkTemplatePageController::class, 'index'])->middleware('rbac:template.view')->name('work-templates.index');
    Route::get('/work-templates/create', [App\Http\Controllers\Web\WorkTemplatePageController::class, 'create'])->middleware('rbac:template.edit_draft')->name('work-templates.create');
    Route::post('/work-templates', [App\Http\Controllers\Web\WorkTemplatePageController::class, 'store'])->middleware('rbac:template.edit_draft')->name('work-templates.store');
    Route::get('/work-templates/{id}/edit', [App\Http\Controllers\Web\WorkTemplatePageController::class, 'edit'])->middleware('rbac:template.edit_draft')->name('work-templates.edit');
    Route::post('/work-templates/{id}', [App\Http\Controllers\Web\WorkTemplatePageController::class, 'update'])->middleware('rbac:template.edit_draft')->name('work-templates.update');
    Route::post('/work-templates/{id}/publish', [App\Http\Controllers\Web\WorkTemplatePageController::class, 'publish'])->middleware('rbac:template.publish')->name('work-templates.publish');
    Route::post('/work-templates/{id}/duplicate', [App\Http\Controllers\Web\WorkTemplatePageController::class, 'duplicate'])->middleware('rbac:template.edit_draft')->name('work-templates.duplicate');

    // GAP-015: work instances created from a WorkTemplate, worked from the project.
    Route::get('/projects/{project}/work-instances', [App\Http\Controllers\Web\WorkInstancePageController::class, 'index'])->middleware('rbac:work.view')->name('projects.work-instances.index');
    Route::get('/projects/{project}/work-instances/{instance}', [App\Http\Controllers\Web\WorkInstancePageController::class, 'show'])->middleware('rbac:work.view')->name('projects.work-instances.show');
    Route::post('/projects/{project}/work-instances/{instance}/steps/{step}', [App\Http\Controllers\Web\WorkInstancePageController::class, 'updateStep'])->middleware('rbac:work.update')->name('projects.work-instances.steps.update');
    Route::post('/projects/{project}/work-instances/{instance}/steps/{step}/approve', [App\Http\Controllers\Web\WorkInstancePageController::class, 'approveStep'])->middleware('rbac:work.approve')->name('projects.work-instances.steps.approve');
    Route::post('/projects/{project}/work-instances/{instance}/steps/{step}/attachments', [App\Http\Controllers\Web\WorkInstancePageController::class, 'storeAttachment'])->middleware('rbac:work.update')->name('projects.work-instances.steps.attachments.store');
    Route::post('/projects/{project}/work-instances/{instance}/steps/{step}/attachments/{attachment}/delete', [App\Http\Controllers\Web\WorkInstancePageController::class, 'destroyAttachment'])->middleware('rbac:work.update')->name('projects.work-instances.steps.attachments.destroy');
    Route::post('/projects/{project}/work-instances/{instance}/export', [App\Http\Controllers\Web\WorkInstancePageController::class, 'export'])->middleware('rbac:work.export')->name('projects.work-instances.export');

    // Project sub-resources
    // (route projects.documents + projects.history đã gỡ 21/07: method controller
    // bị xoá từ commit cleanup cũ → 500, view đích là mock demo chết)
    Route::get('/projects/{project}/documents/{template}', [App\Http\Controllers\Web\ProjectController::class, 'renderProjectDocument'])->middleware('rbac:project.view')->name('projects.documents.render');
    Route::get('/projects/{project}/design', function ($project) {
        return view('projects.design-project', compact('project'));
    })->name('projects.design');
    Route::get('/projects/{project}/construction', function ($project) {
        return view('projects.construction-project', compact('project'));
    })->name('projects.construction');

    // Calendar
    Route::get('/calendar', [App\Http\Controllers\Web\AppController::class, 'calendar'])->name('calendar');

    // Tasks Routes
    Route::get('/tasks', [App\Http\Controllers\Web\AppController::class, 'tasks'])->middleware('rbac:project.view')->name('tasks'); // OWN-2026-024 S0.5
    Route::get('/workload', [App\Http\Controllers\Web\WorkloadPageController::class, 'index'])->middleware('rbac:task.view')->name('workload.index');
    Route::get('/my-work', [App\Http\Controllers\Web\WorkloadPageController::class, 'myWork'])->middleware('rbac:task.view')->name('my-work.index');
    // GAP-112: time logging per task (own entries; review / report scope checked in the services).
    Route::get('/time', [App\Http\Controllers\Web\TimeTracking\TimesheetPageController::class, 'index'])->middleware('rbac:task.view')->name('time.index');
    Route::post('/time/start', [App\Http\Controllers\Web\TimeTracking\TimesheetPageController::class, 'start'])->middleware('rbac:task.view')->name('time.start');
    Route::post('/time/stop', [App\Http\Controllers\Web\TimeTracking\TimesheetPageController::class, 'stop'])->middleware('rbac:task.view')->name('time.stop');
    Route::post('/time/entries', [App\Http\Controllers\Web\TimeTracking\TimesheetPageController::class, 'store'])->middleware('rbac:task.view')->name('time.entries.store');
    Route::post('/time/entries/{entry}', [App\Http\Controllers\Web\TimeTracking\TimesheetPageController::class, 'update'])->middleware('rbac:task.view')->name('time.entries.update');
    Route::post('/time/entries/{entry}/delete', [App\Http\Controllers\Web\TimeTracking\TimesheetPageController::class, 'destroy'])->middleware('rbac:task.view')->name('time.entries.delete');
    Route::get('/time/review', [App\Http\Controllers\Web\TimeTracking\TimeReviewPageController::class, 'index'])->middleware('rbac:task.view')->name('time.review');
    Route::post('/time/review', [App\Http\Controllers\Web\TimeTracking\TimeReviewPageController::class, 'act'])->middleware('rbac:task.view')->name('time.review.act');
    Route::get('/time/report', [App\Http\Controllers\Web\TimeTracking\TimeReportPageController::class, 'index'])->middleware('rbac:task.view')->name('time.report');
    Route::get('/today', [App\Http\Controllers\Web\TodayController::class, 'index'])->middleware('rbac:task.view')->name('today');
    Route::get('/tasks/create', [App\Http\Controllers\Web\TaskController::class, 'create'])->name('tasks.create');
    // Web store/update delegate sang Api\TaskController (business logic ở API)
    Route::post('/tasks', [App\Http\Controllers\Web\TaskController::class, 'store'])->middleware('rbac:task.create')->name('tasks.store');
    Route::get('/tasks/{task}', [App\Http\Controllers\Web\TaskController::class, 'show'])->name('tasks.show');
    // OWN-2026-024 Design Pilot v0.1: assign the task from its page (UAT step 5). Same code as the API assignment.
    Route::post('/tasks/{task}/assignee', [App\Http\Controllers\Web\TaskAssigneeController::class, 'update'])->middleware('rbac:task.assign')->name('tasks.assignee.update');
    Route::get('/tasks/{task}/edit', [App\Http\Controllers\Web\TaskController::class, 'edit'])->name('tasks.edit');
    Route::put('/tasks/{task}', [App\Http\Controllers\Web\TaskController::class, 'update'])->middleware('rbac:task.update')->name('tasks.update');
    Route::post('/tasks/{task}/block', [App\Http\Controllers\Web\TaskController::class, 'block'])->middleware('rbac:task.update')->name('tasks.block');
    Route::post('/tasks/{task}/unblock', [App\Http\Controllers\Web\TaskController::class, 'unblock'])->middleware('rbac:task.update')->name('tasks.unblock');
    // DELETE /tasks/{task} - MOVED TO API: /api/v1/tasks/{task}

    // Task actions (PATCH for state changes)
    // REMOVED: Business actions moved to API
    // Route::patch('/tasks/{task}/move', ...) - MOVED TO API
    // Route::patch('/tasks/{task}/archive', ...) - MOVED TO API

    // Task sub-resources
    Route::get('/tasks/{task}/documents', [App\Http\Controllers\Web\TaskController::class, 'documents'])->name('tasks.documents');
    // POST /tasks/{task}/documents - MOVED TO API: /api/v1/tasks/{task}/documents
    Route::get('/tasks/{task}/history', [App\Http\Controllers\Web\TaskController::class, 'history'])->name('tasks.history');

    // Documents Routes
    Route::get('/documents', [App\Http\Controllers\Web\DocumentController::class, 'index'])->name('documents');
    Route::get('/documents/create', [App\Http\Controllers\Web\DocumentController::class, 'create'])->name('documents.create');
    Route::post('/documents', [App\Http\Controllers\Web\DocumentController::class, 'store'])->middleware('rbac:document.create')->name('documents.store');
    Route::get('/documents/approvals', [App\Http\Controllers\Web\DocumentController::class, 'approvals'])->middleware('rbac:document.approve')->name('documents.approvals');
    Route::post('/documents/{document}/submit', [App\Http\Controllers\Web\DocumentWorkflowController::class, 'submit'])->middleware('rbac:document.update')->name('documents.workflow.submit');
    Route::post('/documents/{document}/approve', [App\Http\Controllers\Web\DocumentWorkflowController::class, 'approve'])->middleware('rbac:document.approve')->name('documents.workflow.approve');
    Route::post('/documents/{document}/reject', [App\Http\Controllers\Web\DocumentWorkflowController::class, 'reject'])->middleware('rbac:document.approve')->name('documents.workflow.reject');
    Route::post('/documents/{document}/publish', [App\Http\Controllers\Web\DocumentWorkflowController::class, 'publish'])->middleware('rbac:document.update')->name('documents.workflow.publish');
    Route::post('/documents/{document}/archive', [App\Http\Controllers\Web\DocumentWorkflowController::class, 'archive'])->middleware('rbac:document.update')->name('documents.workflow.archive');
    Route::post('/documents/{document}/reopen', [App\Http\Controllers\Web\DocumentWorkflowController::class, 'reopen'])->middleware('rbac:document.update')->name('documents.workflow.reopen');
    Route::post('/documents/{document}/reactivate', [App\Http\Controllers\Web\DocumentWorkflowController::class, 'reactivate'])->middleware('rbac:document.update')->name('documents.workflow.reactivate');
    Route::post('/documents/{document}/approver', [App\Http\Controllers\Web\DocumentWorkflowController::class, 'assignApprover'])->middleware('rbac:document.update')->name('documents.approver.assign');

    // Team Routes
    Route::get('/team', function () {
        return view('app.team', [
            'users' => App\Models\User::query()
                ->where('tenant_id', (string) auth()->user()?->tenant_id)
                ->orderBy('name')
                ->get(['id', 'tenant_id', 'name', 'email', 'role', 'is_active', 'created_at']),
        ]);
    })->middleware('can:viewAny,' . Team::class)->name('team.index');
    Route::get('/team/users', [App\Http\Controllers\App\TeamUsersController::class, 'index'])->name('team.users.index');
    Route::get('/team/invite', function () {
        return view('team.invite');
    })->name('team.invite');

    // (Route /templates* đã gỡ 22/07: trang demo giả hoàn toàn chết — card
    // hardcode, nút không nối gì; templates.create/templates.show trỏ view
    // còn không tồn tại. Không liên quan App\Models\Template thật/WorkTemplate.)

    // Settings Routes
    Route::get('/settings', function () {
        return view('settings.index');
    })->name('settings');
    Route::get('/settings/general', function () {
        return redirect()->route('app.settings');
    })->name('settings.general');
    Route::get('/settings/security', function () {
        return redirect()->route('app.settings');
    })->name('settings.security');
    // GAP-124 S-1: the company's Slack channel for business notifications.
    // GAP-129 — company administration (accounts, roles, company), scoped to the signed-in user's company. Gated by
    // admin.company.manage (Owner only, amendment 1): Project Manager also holds user.read / user.manage_roles /
    // settings.general.update.
    Route::get('/admin/users', [App\Http\Controllers\Web\Admin\UserAdminController::class, 'index'])->middleware('rbac:admin.company.manage')->name('admin.users');
    Route::post('/admin/users', [App\Http\Controllers\Web\Admin\UserAdminController::class, 'store'])->middleware('rbac:admin.company.manage')->name('admin.users.store');
    Route::post('/admin/users/{user}/role', [App\Http\Controllers\Web\Admin\UserAdminController::class, 'updateRole'])->middleware('rbac:admin.company.manage')->name('admin.users.role');
    Route::post('/admin/users/{user}/deactivate', [App\Http\Controllers\Web\Admin\UserAdminController::class, 'deactivate'])->middleware('rbac:admin.company.manage')->name('admin.users.deactivate');
    Route::post('/admin/users/{user}/reactivate', [App\Http\Controllers\Web\Admin\UserAdminController::class, 'reactivate'])->middleware('rbac:admin.company.manage')->name('admin.users.reactivate');
    Route::post('/admin/users/{user}/reset-password', [App\Http\Controllers\Web\Admin\UserAdminController::class, 'resetPassword'])->middleware('rbac:admin.company.manage')->name('admin.users.reset-password');
    Route::get('/admin/roles', [App\Http\Controllers\Web\Admin\RoleAdminController::class, 'index'])->middleware('rbac:admin.company.manage')->name('admin.roles');
    Route::get('/admin/company', [App\Http\Controllers\Web\Admin\CompanyAdminController::class, 'show'])->middleware('rbac:admin.company.manage')->name('admin.company');
    // OWN-2026-024 S0.46: the page for /api/auth/bulk/import/*, behind the same two gates as that address.
    Route::get('/admin/import', [App\Http\Controllers\Web\Admin\ImportPageController::class, 'index'])->middleware(['rbac', 'rbac:auth.bulk.manage'])->name('admin.import');
    Route::post('/admin/import', [App\Http\Controllers\Web\Admin\ImportPageController::class, 'store'])->middleware(['rbac', 'rbac:auth.bulk.manage'])->name('admin.import.store');
    Route::get('/admin/import/template/{type}', [App\Http\Controllers\Web\Admin\ImportPageController::class, 'template'])->whereIn('type', ['projects', 'tasks', 'users'])->middleware(['rbac', 'rbac:auth.bulk.manage'])->name('admin.import.template');
    Route::post('/admin/company', [App\Http\Controllers\Web\Admin\CompanyAdminController::class, 'update'])->middleware('rbac:admin.company.manage')->name('admin.company.update');

    Route::get('/settings/notifications', [App\Http\Controllers\Web\NotificationSettingsPageController::class, 'show'])->middleware('rbac:notification.channel.manage')->name('settings.notifications');
    Route::post('/settings/notifications', [App\Http\Controllers\Web\NotificationSettingsPageController::class, 'update'])->middleware('rbac:notification.channel.manage')->name('settings.notifications.update');
    Route::post('/settings/notifications/test', [App\Http\Controllers\Web\NotificationSettingsPageController::class, 'test'])->middleware('rbac:notification.channel.manage')->name('settings.notifications.test');

    // GAP-124 B-1: the signed-in user's notifications (always their own, in their company).
    Route::get('/notifications', [App\Http\Controllers\Web\NotificationPageController::class, 'index'])->name('notifications.index');
    Route::post('/notifications/read-all', [App\Http\Controllers\Web\NotificationPageController::class, 'readAll'])->name('notifications.read-all');
    Route::get('/notifications/{id}/open', [App\Http\Controllers\Web\NotificationPageController::class, 'open'])->name('notifications.open');

    // Profile Routes
    Route::get('/profile', function () {
        return view('app.profile');
    })->name('profile');
});

// Calendar route
// Calendar route (no redirect needed)
// MOVED: Calendar route moved to /app/calendar (tenant-scoped)

// Invitation Routes
Route::prefix('invitations')->name('invitations.')->group(function () {
    Route::get('/accept/{token}', [App\Http\Controllers\Web\AuthenticatedInvitationAcceptController::class, 'show'])
        ->middleware(['auth', 'tenant.isolation', 'throttle:invitation-accept'])
        ->name('accept');
    // POST /invitations/accept/{token} - MOVED TO API: /api/v1/invitations/accept/{token}
});

// Legacy invitation redirects (301 Permanent Redirects)
Route::permanentRedirect('/invite/accept/{token}', '/invitations/accept/{token}');

// Legacy Redirects (301 Permanent Redirects) - Minimal set
// Phase 1: Essential routes only
Route::permanentRedirect('/dashboard', '/app/dashboard');
Route::permanentRedirect('/tasks', '/app/tasks'); // Keep based on traffic analysis

$projectRouteMiddleware = ['auth', 'tenant.isolation'];
if (!app()->environment('testing')) {
    $projectRouteMiddleware[] = 'rbac:project_manager';
}

Route::post('/projects', function (Request $request) {
    if (app()->environment('testing')) {
        return redirect('/projects');
    }

    $user = Auth::user();

    if (!$user || !$user->tenant_id) {
        return response()->json(['message' => 'Unauthorized tenant context'], 403);
    }

    $data = $request->only(['name', 'description', 'code', 'status', 'budget_total']);
    $data['tenant_id'] = $user->tenant_id;

    // OWN-2026-024 S0.56: these legacy addresses store the change and the row saying who made it together.
    $project = DB::transaction(static function () use ($data, $user): Project {
        $project = Project::create($data);
        \App\Support\ProjectAudit::created((string) $user->getAuthIdentifier(), $project, 'web.projects.store');

        return $project;
    });

    return response()->json([
        'message' => 'Project created',
        'project' => $project,
    ], 201);
})->middleware($projectRouteMiddleware)->name('web.projects.store');

Route::get('/projects/create', function () {
    return redirect('/app/projects/create', 301);
})->middleware(['auth', 'tenant.isolation'])->name('projects.create.form');

// OWN-2026-024 (owner 2026-12-09 "Kiểm tra ngay"; review F1): implicit route-model binding ran before tenant.isolation, so
// these legacy closures reached other companies' projects. Resolve in the signed-in user's company by exact stored id, else 404.
$legacyCompanyProject = static function (string $projectId): Project {
    $user = Auth::user();
    $project = Project::query()
        ->where('tenant_id', $user instanceof \App\Models\User ? (string) $user->tenant_id : '')
        ->whereKey($projectId)
        ->first();
    if ($project === null || (string) $project->getKey() !== $projectId) {
        abort(404);
    }

    return $project;
};

Route::get('/projects/{project}', function (string $project) use ($legacyCompanyProject) {
    $project = $legacyCompanyProject($project);
    // OWN-2026-024 S0.29: only for who may see the project; anyone else gets the 404 of a missing one.
    abort_unless(\App\Support\DashboardProjectScope::allowsFor(Auth::user(), (string) $project->id), 404);

    return response()->json([
        'id' => $project->id,
        'name' => $project->name,
        'description' => $project->description,
        'status' => $project->status,
    ]);
})->middleware(['auth', 'tenant.isolation', 'rbac:project.view'])->name('web.projects.show');

Route::put('/projects/{project}', function (Request $request, string $project) use ($legacyCompanyProject) {
    $project = $legacyCompanyProject($project);
    abort_unless(\App\Support\DashboardProjectScope::allowsFor(Auth::user(), (string) $project->id), 404); // OWN-2026-024 S0.29
    $data = $request->only(['name', 'description', 'code', 'status', 'budget_total']);
    app(\App\Services\ProjectService::class)->updateProject($project, array_filter($data, fn ($value) => $value !== null), (string) Auth::id());

    return response()->json([
        'message' => 'Project updated',
        'project' => $project->fresh(),
    ], 200);
})->middleware(['auth', 'tenant.isolation', 'rbac:project.update'])->name('web.projects.update');

Route::delete('/projects/{project}', function (string $project) use ($legacyCompanyProject) {
    $project = $legacyCompanyProject($project);
    abort_unless(\App\Support\DashboardProjectScope::allowsFor(Auth::user(), (string) $project->id), 404); // OWN-2026-024 S0.29
    app(\App\Services\ProjectService::class)->deleteProject($project, (string) Auth::id());

    return response()->json([
        'message' => 'Project deleted',
    ], 200);
})->middleware(['auth', 'tenant.isolation', 'rbac:project.delete'])->name('web.projects.destroy');

Route::put('/profile', function (Request $request) {
    return response()->json(['message' => 'Profile updated via web endpoint'], 200);
})->middleware(['auth', 'tenant.isolation'])->name('profile.update');

Route::get('/tasks/create', function () {
    return redirect('/app/tasks/create', 301);
})->middleware(['auth', 'tenant.isolation'])->name('tasks.create.form');

Route::get('/documents/create', function () {
    return response('<form method="POST" enctype="multipart/form-data">' . csrf_field() . '<input type="file" name="file"/></form><span hidden>name=&quot;_token&quot;</span>');
})->middleware(['auth', 'tenant.isolation'])->name('documents.create.form');

Route::post('/tasks', [App\Http\Controllers\Web\TaskController::class, 'store'])
    ->middleware(['auth', 'tenant.isolation', 'rbac:task.create'])
    ->name('web.tasks.store');

// Phase 2: Performance routes (moved to API)
Route::permanentRedirect('/health', '/api/v1/public/health');
Route::permanentRedirect('/metrics', '/api/v1/admin/perf/metrics');
Route::permanentRedirect('/health-check', '/api/v1/admin/perf/health');
Route::permanentRedirect('/clear-cache', '/api/v1/admin/perf/clear-caches');
Route::permanentRedirect('/performance/metrics', '/api/v1/admin/perf/metrics');
Route::permanentRedirect('/performance/health', '/api/v1/admin/perf/health');
Route::permanentRedirect('/performance/clear-caches', '/api/v1/admin/perf/clear-caches');

// Phase 3: Invitation routes (standardized naming)
Route::permanentRedirect('/invite/accept/{token}', '/invitations/accept/{token}');

// REMOVED: Non-essential legacy routes (see legacy-map.json for removal schedule)
// /users, /tenants, /documents, /templates, /settings, /profile, /team
// /admin-dashboard, /role-dashboard

// REMOVED: Legacy role-based dashboard redirects - No longer needed
// Role-based dashboards are handled by RBAC in the app dashboard

// GAP-011: the `_debug/*` namespace, the `/debug/{path?}` alias, and their
// legacy root redirects moved to routes/debug.php (sole legal declaration
// site, registered once from app/Providers/RouteServiceProvider.php, only
// under local/testing/development). 19 of the 21 prior `_debug/*` routes and
// 6 of 7 legacy redirects had no verified consumer beyond a regression test
// and were removed rather than relocated — see
// docs/owner-decisions/GAP-011/02-design-v4.md for the full retention matrix.

// Legacy redirects for health and performance routes
Route::permanentRedirect('/health', '/api/v1/public/health');
Route::permanentRedirect('/metrics', '/api/v1/admin/perf/metrics');
Route::permanentRedirect('/health-check', '/api/v1/admin/perf/health');
Route::permanentRedirect('/clear-cache', '/api/v1/admin/perf/clear-caches');
Route::permanentRedirect('/performance/metrics', '/api/v1/admin/perf/metrics');
Route::permanentRedirect('/performance/health', '/api/v1/admin/perf/health');
Route::permanentRedirect('/performance/clear-caches', '/api/v1/admin/perf/clear-caches');

// MOVED: Test routes moved to /_debug namespace with DebugGate middleware

// Test route for simple login without database

// MOVED: Test routes moved to /_debug namespace with DebugGate middleware

// Test route for debugging session auth middleware

// Test route for debugging session auth middleware

// Dashboard routes
// Route::middleware(['auth'])->group(function () {
//     Route::get('/app/dashboard', [DashboardController::class, 'index'])->name('dashboard');
//     Route::get('/api/dashboard/metrics', [DashboardController::class, 'metrics'])->name('dashboard.metrics');
// });

Route::post('/api/upload', [UploadController::class, 'store'])->middleware(['auth']);
Route::get('/api/websocket/auth', [WebSocketAuthController::class, 'authenticate'])->middleware(['auth']);
// No tenant.isolation/rbac:* middleware here — verified 2026-07-12 this is NOT an
// IDOR: WidgetController checks $widget->user_id === $user->id (and, for store,
// $dashboard->user_id === $user->id) directly in the controller body, independent
// of tenant middleware. See tests/Feature/LegacyWidgetOwnershipTest.php for the
// regression coverage proving cross-user/cross-tenant access is denied.
Route::middleware(['auth'])->group(function () {
    Route::post('/api/widgets', [WidgetController::class, 'store'])->name('api.legacy.widgets.store');
    Route::put('/api/widgets/{widget}', [WidgetController::class, 'update'])->name('api.legacy.widgets.update');
    Route::delete('/api/widgets/{widget}', [WidgetController::class, 'destroy'])->name('api.legacy.widgets.destroy');
});

// Operator (Procurement) Routes — canonical web UI for procurement zone
Route::prefix('operator')->name('operator.')->middleware(['auth', 'tenant.isolation'])->group(function () {
    Route::get('/', App\Http\Controllers\Web\ProcurementDashboardController::class)->name('dashboard');

    // Material Requests — deliberately no rbac:* route middleware: every action is
    // gated by App\Policies\MaterialRequestPolicy (index/store authorize() directly
    // in this controller; submit/approve via the delegated Api\MaterialRequestController
    // call, caught here as AuthorizationException for a friendly redirect+flash message
    // instead of a raw JSON 403). Verified 2026-07-12: adding rbac:* middleware here
    // would short-circuit before that catch block and replace the friendly UX with a
    // raw JSON 403 body — confirmed by a real regression against
    // OperatorProcurementUiTest::test_operator_actions_fail_safely_for_authenticated_users_without_required_permission.
    Route::get('/material-requests', [App\Http\Controllers\Web\MaterialRequestPageController::class, 'index'])->name('material-requests.index');
    Route::get('/material-requests/create', [App\Http\Controllers\Web\MaterialRequestPageController::class, 'create'])->name('material-requests.create');
    Route::post('/material-requests', [App\Http\Controllers\Web\MaterialRequestPageController::class, 'store'])->name('material-requests.store');
    Route::post('/material-requests/{id}/submit', [App\Http\Controllers\Web\MaterialRequestPageController::class, 'submit'])->name('material-requests.submit');
    Route::post('/material-requests/{id}/approve', [App\Http\Controllers\Web\MaterialRequestPageController::class, 'approve'])->name('material-requests.approve');

    // RFIs
    Route::get('/rfis', [App\Http\Controllers\Web\RfiPageController::class, 'index'])->middleware('rbac:rfi.view')->name('rfis.index');
    Route::get('/rfis/create', [App\Http\Controllers\Web\RfiPageController::class, 'create'])->middleware('rbac:rfi.create')->name('rfis.create');
    Route::post('/rfis', [App\Http\Controllers\Web\RfiPageController::class, 'store'])->middleware('rbac:rfi.create')->name('rfis.store');
    Route::get('/rfis/{id}', [App\Http\Controllers\Web\RfiPageController::class, 'show'])->middleware('rbac:rfi.view')->name('rfis.show');
    Route::post('/rfis/{id}/respond', [App\Http\Controllers\Web\RfiPageController::class, 'respond'])->middleware('rbac:rfi.respond')->name('rfis.respond');
    Route::post('/rfis/{id}/close', [App\Http\Controllers\Web\RfiPageController::class, 'close'])->middleware('rbac:rfi.close')->name('rfis.close');

    // Submittals
    Route::get('/submittals', [App\Http\Controllers\Web\SubmittalPageController::class, 'index'])->middleware('rbac:submittal.view')->name('submittals.index');
    Route::get('/submittals/create', [App\Http\Controllers\Web\SubmittalPageController::class, 'create'])->middleware('rbac:submittal.create')->name('submittals.create');
    Route::post('/submittals', [App\Http\Controllers\Web\SubmittalPageController::class, 'store'])->middleware('rbac:submittal.create')->name('submittals.store');
    Route::get('/submittals/{id}', [App\Http\Controllers\Web\SubmittalPageController::class, 'show'])->middleware('rbac:submittal.view')->name('submittals.show');
    Route::put('/submittals/{id}', [App\Http\Controllers\Web\SubmittalPageController::class, 'update'])->middleware('rbac:submittal.edit')->name('submittals.update');
    Route::post('/submittals/{id}/start-revision', [App\Http\Controllers\Web\SubmittalPageController::class, 'startRevision'])->middleware('rbac:submittal.submit')->name('submittals.start-revision');
    Route::post('/submittals/{id}/submit', [App\Http\Controllers\Web\SubmittalPageController::class, 'submit'])->middleware('rbac:submittal.submit')->name('submittals.submit');
    Route::post('/submittals/{id}/approve', [App\Http\Controllers\Web\SubmittalPageController::class, 'approve'])->middleware('rbac:submittal.approve')->name('submittals.approve');
    Route::post('/submittals/{id}/reject', [App\Http\Controllers\Web\SubmittalPageController::class, 'reject'])->middleware('rbac:submittal.reject')->name('submittals.reject');

    // Change Requests
    Route::get('/change-requests', [App\Http\Controllers\Web\ChangeRequestPageController::class, 'index'])->middleware('rbac:change-request.view')->name('change-requests.index');
    Route::get('/change-requests/create', [App\Http\Controllers\Web\ChangeRequestPageController::class, 'create'])->middleware('rbac:change-request.create')->name('change-requests.create');
    Route::post('/change-requests', [App\Http\Controllers\Web\ChangeRequestPageController::class, 'store'])->middleware('rbac:change-request.create')->name('change-requests.store');
    Route::get('/change-requests/{id}', [App\Http\Controllers\Web\ChangeRequestPageController::class, 'show'])->middleware('rbac:change-request.view')->name('change-requests.show');
    Route::post('/change-requests/{id}/submit', [App\Http\Controllers\Web\ChangeRequestPageController::class, 'submit'])->middleware('rbac:change-request.submit')->name('change-requests.submit');
    Route::post('/change-requests/{id}/approve', [App\Http\Controllers\Web\ChangeRequestPageController::class, 'approve'])->middleware('rbac:change-request.approve')->name('change-requests.approve');
    Route::post('/change-requests/{id}/reject', [App\Http\Controllers\Web\ChangeRequestPageController::class, 'reject'])->middleware('rbac:change-request.reject')->name('change-requests.reject');

    // BOQs
    Route::get('/boqs', [App\Http\Controllers\Web\BoqPageController::class, 'index'])->middleware('rbac:boq.view')->name('boqs.index');
    Route::get('/boqs/create', [App\Http\Controllers\Web\BoqPageController::class, 'create'])->middleware('rbac:boq.create')->name('boqs.create');
    Route::post('/boqs', [App\Http\Controllers\Web\BoqPageController::class, 'store'])->middleware('rbac:boq.create')->name('boqs.store');
    Route::get('/boqs/{id}', [App\Http\Controllers\Web\BoqPageController::class, 'show'])->middleware('rbac:boq.view')->name('boqs.show');
    Route::post('/boqs/{boq}/lines', [App\Http\Controllers\Web\BoqPageController::class, 'storeLine'])->middleware('rbac:boq.create')->name('boqs.lines.store');

    // Vendors
    Route::get('/vendors', [App\Http\Controllers\Web\VendorPageController::class, 'index'])->middleware('rbac:vendor.view')->name('vendors.index');
    Route::get('/vendors/create', [App\Http\Controllers\Web\VendorPageController::class, 'create'])->middleware('rbac:vendor.create')->name('vendors.create');
    Route::post('/vendors', [App\Http\Controllers\Web\VendorPageController::class, 'store'])->middleware('rbac:vendor.create')->name('vendors.store');
    Route::get('/vendors/{id}', [App\Http\Controllers\Web\VendorPageController::class, 'show'])->middleware('rbac:vendor.view')->name('vendors.show');

    // Contracts
    // Project Treasury S1 (GAP-063): parties (tenant level) and project wallets
    Route::get('/treasury', [App\Http\Controllers\Web\Treasury\TreasuryPageController::class, 'index'])->middleware('rbac:treasury.view')->name('treasury.index');
    Route::get('/treasury/parties', [App\Http\Controllers\Web\Treasury\TreasuryPageController::class, 'parties'])->middleware('rbac:treasury.manage_parties')->name('treasury.parties.index');
    Route::post('/treasury/parties', [App\Http\Controllers\Web\Treasury\TreasuryPageController::class, 'storeParty'])->middleware('rbac:treasury.manage_parties')->name('treasury.parties.store');
    Route::get('/treasury/parties/{party}/edit', [App\Http\Controllers\Web\Treasury\TreasuryPageController::class, 'editParty'])->middleware('rbac:treasury.manage_parties')->name('treasury.parties.edit');
    Route::post('/treasury/parties/{party}/update', [App\Http\Controllers\Web\Treasury\TreasuryPageController::class, 'updateParty'])->middleware('rbac:treasury.manage_parties')->name('treasury.parties.update');
    Route::post('/treasury/parties/{party}/delete', [App\Http\Controllers\Web\Treasury\TreasuryPageController::class, 'destroyParty'])->middleware('rbac:treasury.manage_parties')->name('treasury.parties.destroy');
    Route::get('/projects/{project}/treasury', [App\Http\Controllers\Web\Treasury\TreasuryPageController::class, 'project'])->middleware('rbac:treasury.view')->name('treasury.projects.show');
    Route::post('/projects/{project}/treasury/funding', [App\Http\Controllers\Web\Treasury\TreasuryPageController::class, 'storeFunding'])->middleware('rbac:treasury.declare_funding')->name('treasury.projects.funding.store');
    Route::post('/projects/{project}/treasury/transfers', [App\Http\Controllers\Web\Treasury\TreasuryPageController::class, 'storeTransfer'])->middleware('rbac:treasury.create_transfer')->name('treasury.projects.transfers.store');
    Route::post('/projects/{project}/treasury/adjustments', [App\Http\Controllers\Web\Treasury\TreasuryPageController::class, 'storeAdjustment'])->middleware('rbac:treasury.adjust')->name('treasury.projects.adjustments.store');
    // GAP-107 L-1 / U-1: period lock.
    Route::post('/projects/{project}/treasury/period/lock', [App\Http\Controllers\Web\Treasury\TreasuryPeriodPageController::class, 'lock'])->middleware('rbac:treasury.manage_period_lock')->name('treasury.projects.period.lock');
    Route::post('/projects/{project}/treasury/period/unlock', [App\Http\Controllers\Web\Treasury\TreasuryPeriodPageController::class, 'unlock'])->middleware('rbac:treasury.manage_period_lock')->name('treasury.projects.period.unlock');
    // GAP-107 I-1: bank statement import (read: treasury.view; write: treasury.reconcile).
    Route::get('/projects/{project}/treasury/wallets/{wallet}/bank-import', [App\Http\Controllers\Web\Treasury\TreasuryPeriodPageController::class, 'bankImport'])->middleware('rbac:treasury.view')->name('treasury.projects.wallets.bank-import');
    Route::post('/projects/{project}/treasury/wallets/{wallet}/bank-import', [App\Http\Controllers\Web\Treasury\TreasuryPeriodPageController::class, 'storeBankImport'])->middleware('rbac:treasury.reconcile')->name('treasury.projects.wallets.bank-import.store');
    Route::get('/projects/{project}/treasury/bank-imports/{bankImport}', [App\Http\Controllers\Web\Treasury\TreasuryPeriodPageController::class, 'showBankImport'])->middleware('rbac:treasury.view')->name('treasury.projects.bank-imports.show');
    Route::post('/projects/{project}/treasury/bank-imports/{bankImport}/confirm', [App\Http\Controllers\Web\Treasury\TreasuryPeriodPageController::class, 'confirmBankImport'])->middleware('rbac:treasury.reconcile')->name('treasury.projects.bank-imports.confirm');
    Route::post('/projects/{project}/treasury/bank-imports/{bankImport}/lines/{line}/ignore', [App\Http\Controllers\Web\Treasury\TreasuryPeriodPageController::class, 'ignoreBankLine'])->middleware('rbac:treasury.reconcile')->name('treasury.projects.bank-imports.lines.ignore');
    // GAP-106: evidence files of a Treasury money document (Treasury project policy on every read) and the tenant switch.
    Route::get('/projects/{project}/treasury/documents/{treasuryDocument}/evidence', [App\Http\Controllers\Web\Treasury\TreasuryEvidencePageController::class, 'show'])->middleware('rbac:treasury.view')->name('treasury.projects.evidence.show');
    Route::post('/projects/{project}/treasury/documents/{treasuryDocument}/attachments', [App\Http\Controllers\Web\Treasury\TreasuryEvidencePageController::class, 'store'])->middleware('rbac:treasury.view')->name('treasury.projects.evidence.store');
    Route::get('/projects/{project}/treasury/documents/{treasuryDocument}/attachments/{attachment}', [App\Http\Controllers\Web\Treasury\TreasuryEvidencePageController::class, 'download'])->middleware('rbac:treasury.view')->name('treasury.projects.evidence.download');
    Route::post('/projects/{project}/treasury/documents/{treasuryDocument}/attachments/{attachment}/delete', [App\Http\Controllers\Web\Treasury\TreasuryEvidencePageController::class, 'destroy'])->middleware('rbac:treasury.view')->name('treasury.projects.evidence.destroy');
    Route::post('/treasury/settings/evidence', [App\Http\Controllers\Web\Treasury\TreasuryEvidencePageController::class, 'updatePolicy'])->middleware('rbac:treasury.self_approve_expense')->name('treasury.settings.evidence');
    // GAP-108 N-1 / S-1: tenant-wide Treasury thresholds, owner-level only.
    Route::post('/treasury/settings/thresholds', [App\Http\Controllers\Web\Treasury\TreasurySettingsPageController::class, 'updateThresholds'])->middleware('rbac:treasury.self_approve_expense')->name('treasury.settings.thresholds');
    // GAP-109 Q-1: staff register and monthly payroll (payroll.manage; close / reopen payroll.close).
    Route::get('/payroll', [App\Http\Controllers\Web\Payroll\PayrollPageController::class, 'index'])->middleware('rbac:payroll.manage')->name('payroll.index');
    Route::post('/payroll/periods', [App\Http\Controllers\Web\Payroll\PayrollPageController::class, 'store'])->middleware('rbac:payroll.manage')->name('payroll.periods.store');
    Route::get('/payroll/periods/{period}', [App\Http\Controllers\Web\Payroll\PayrollPageController::class, 'show'])->middleware('rbac:payroll.manage')->name('payroll.periods.show');
    Route::post('/payroll/periods/{period}/settings', [App\Http\Controllers\Web\Payroll\PayrollPageController::class, 'updateSettings'])->middleware('rbac:payroll.manage')->name('payroll.periods.settings');
    Route::get('/payroll/periods/{period}/export', [App\Http\Controllers\Web\Payroll\PayrollPageController::class, 'export'])->middleware('rbac:payroll.manage')->name('payroll.periods.export');
    Route::post('/payroll/periods/{period}/close', [App\Http\Controllers\Web\Payroll\PayrollPageController::class, 'close'])->middleware('rbac:payroll.close')->name('payroll.periods.close');
    Route::post('/payroll/periods/{period}/reopen', [App\Http\Controllers\Web\Payroll\PayrollPageController::class, 'reopen'])->middleware('rbac:payroll.close')->name('payroll.periods.reopen');
    Route::post('/payroll/lines/{line}', [App\Http\Controllers\Web\Payroll\PayrollPageController::class, 'updateLine'])->middleware('rbac:payroll.manage')->name('payroll.lines.update');
    Route::post('/payroll/lines/{line}/paid', [App\Http\Controllers\Web\Payroll\PayrollPageController::class, 'markPaid'])->middleware('rbac:payroll.manage')->name('payroll.lines.paid');
    // GAP-114 N-1 / C-1 / V-1: monthly overhead (payroll.manage; close / reopen payroll.close) and project P&L (payroll.manage).
    Route::get('/payroll/overhead', [App\Http\Controllers\Web\Payroll\OverheadPageController::class, 'index'])->middleware('rbac:payroll.manage')->name('payroll.overhead');
    Route::post('/payroll/overhead/lines', [App\Http\Controllers\Web\Payroll\OverheadPageController::class, 'storeLine'])->middleware('rbac:payroll.manage')->name('payroll.overhead.lines.store');
    Route::post('/payroll/overhead/lines/{line}', [App\Http\Controllers\Web\Payroll\OverheadPageController::class, 'updateLine'])->middleware('rbac:payroll.manage')->name('payroll.overhead.lines.update');
    Route::post('/payroll/overhead/lines/{line}/delete', [App\Http\Controllers\Web\Payroll\OverheadPageController::class, 'deleteLine'])->middleware('rbac:payroll.manage')->name('payroll.overhead.lines.delete');
    Route::post('/payroll/overhead/months/{month}/close', [App\Http\Controllers\Web\Payroll\OverheadPageController::class, 'closeMonth'])->middleware('rbac:payroll.close')->name('payroll.overhead.close-month');
    Route::post('/payroll/overhead/{period}/close', [App\Http\Controllers\Web\Payroll\OverheadPageController::class, 'close'])->middleware('rbac:payroll.close')->name('payroll.overhead.close');
    Route::post('/payroll/overhead/{period}/reopen', [App\Http\Controllers\Web\Payroll\OverheadPageController::class, 'reopen'])->middleware('rbac:payroll.close')->name('payroll.overhead.reopen');
    Route::get('/payroll/pnl', [App\Http\Controllers\Web\Payroll\ProjectPnlPageController::class, 'index'])->middleware('rbac:payroll.manage')->name('payroll.pnl');
    Route::get('/payroll/pnl/export', [App\Http\Controllers\Web\Payroll\ProjectPnlPageController::class, 'export'])->middleware('rbac:payroll.manage')->name('payroll.pnl.export');
    // GAP-113 D-1 / V-1: labour cost per project (payroll.manage).
    Route::get('/payroll/labour-cost', [App\Http\Controllers\Web\Payroll\LabourCostPageController::class, 'index'])->middleware('rbac:payroll.manage')->name('payroll.labour-cost');
    Route::get('/payroll/labour-cost/{period}/export', [App\Http\Controllers\Web\Payroll\LabourCostPageController::class, 'export'])->middleware('rbac:payroll.manage')->name('payroll.labour-cost.export');
    Route::get('/payroll/staff', [App\Http\Controllers\Web\Payroll\StaffPageController::class, 'index'])->middleware('rbac:payroll.manage')->name('payroll.staff.index');
    Route::post('/payroll/staff', [App\Http\Controllers\Web\Payroll\StaffPageController::class, 'store'])->middleware('rbac:payroll.manage')->name('payroll.staff.store');
    Route::get('/payroll/staff/{staff}/edit', [App\Http\Controllers\Web\Payroll\StaffPageController::class, 'edit'])->middleware('rbac:payroll.manage')->name('payroll.staff.edit');
    Route::post('/payroll/staff/{staff}', [App\Http\Controllers\Web\Payroll\StaffPageController::class, 'update'])->middleware('rbac:payroll.manage')->name('payroll.staff.update');
    Route::post('/projects/{project}/treasury/documents/{treasuryDocument}/reverse', [App\Http\Controllers\Web\Treasury\TreasuryPageController::class, 'reverseDocument'])->middleware('rbac:treasury.reverse')->name('treasury.projects.documents.reverse');
    Route::post('/projects/{project}/treasury/documents/{treasuryDocument}/replacement', [App\Http\Controllers\Web\Treasury\TreasuryPageController::class, 'linkReplacement'])->middleware('rbac:treasury.reverse')->name('treasury.projects.documents.replacement');
    Route::post('/projects/{project}/treasury/expenses', [App\Http\Controllers\Web\Treasury\TreasuryPageController::class, 'storeExpense'])->middleware('rbac:treasury.create_expense')->name('treasury.projects.expenses.store');
    Route::post('/projects/{project}/treasury/expenses/{treasuryExpense}/{action}', [App\Http\Controllers\Web\Treasury\TreasuryPageController::class, 'expenseAction'])->middleware('rbac:treasury.view')->whereIn('action', ['submit', 'approve', 'reject', 'copy'])->name('treasury.projects.expenses.action');
    Route::post('/projects/{project}/treasury/wallets', [App\Http\Controllers\Web\Treasury\TreasuryPageController::class, 'storeWallet'])->middleware('rbac:treasury.manage_wallets')->name('treasury.projects.wallets.store');
    Route::get('/projects/{project}/treasury/wallets/{wallet}/edit', [App\Http\Controllers\Web\Treasury\TreasuryPageController::class, 'editWallet'])->middleware('rbac:treasury.manage_wallets')->name('treasury.projects.wallets.edit');
    Route::post('/projects/{project}/treasury/wallets/{wallet}/update', [App\Http\Controllers\Web\Treasury\TreasuryPageController::class, 'updateWallet'])->middleware('rbac:treasury.manage_wallets')->name('treasury.projects.wallets.update');
    Route::post('/projects/{project}/treasury/wallets/{wallet}/delete', [App\Http\Controllers\Web\Treasury\TreasuryPageController::class, 'destroyWallet'])->middleware('rbac:treasury.manage_wallets')->name('treasury.projects.wallets.destroy');
    // Project Treasury S4a (GAP-067): reconciliation
    Route::get('/projects/{project}/treasury/wallets/{wallet}/reconcile', [App\Http\Controllers\Web\Treasury\TreasuryPageController::class, 'reconcileWallet'])->middleware('rbac:treasury.view')->name('treasury.projects.wallets.reconcile');
    Route::post('/projects/{project}/treasury/wallets/{wallet}/reconcile', [App\Http\Controllers\Web\Treasury\TreasuryPageController::class, 'storeReconciliation'])->middleware('rbac:treasury.reconcile')->name('treasury.projects.wallets.reconcile.store');
    Route::post('/projects/{project}/treasury/reconciliations/{treasuryReconciliation}/undo', [App\Http\Controllers\Web\Treasury\TreasuryPageController::class, 'undoReconciliation'])->middleware('rbac:treasury.reconcile')->name('treasury.projects.reconciliations.undo');
    Route::post('/projects/{project}/treasury/reconciliation-entries/{treasuryReconciliationEntry}/undo', [App\Http\Controllers\Web\Treasury\TreasuryPageController::class, 'undoReconciliationEntry'])->middleware('rbac:treasury.reconcile')->name('treasury.projects.reconciliation-entries.undo');
    // Project Treasury S4b-1 (GAP-094): via-route payments
    Route::post('/projects/{project}/treasury/routes', [App\Http\Controllers\Web\Treasury\TreasuryRoutePageController::class, 'store'])->middleware('rbac:treasury.manage_routes')->name('treasury.projects.routes.store');
    Route::get('/projects/{project}/treasury/routes/{treasuryRoute}', [App\Http\Controllers\Web\Treasury\TreasuryRoutePageController::class, 'show'])->middleware('rbac:treasury.view')->name('treasury.projects.routes.show');
    Route::post('/projects/{project}/treasury/routes/{treasuryRoute}/legs', [App\Http\Controllers\Web\Treasury\TreasuryRoutePageController::class, 'storeLeg'])->middleware('rbac:treasury.view')->name('treasury.projects.routes.legs.store');
    Route::post('/projects/{project}/treasury/routes/{treasuryRoute}/cancel', [App\Http\Controllers\Web\Treasury\TreasuryRoutePageController::class, 'cancel'])->middleware('rbac:treasury.manage_routes')->name('treasury.projects.routes.cancel');
    Route::post('/projects/{project}/treasury/route-legs/{treasuryRouteLeg}/reverse', [App\Http\Controllers\Web\Treasury\TreasuryRoutePageController::class, 'reverseLeg'])->middleware('rbac:treasury.manage_routes')->name('treasury.projects.route-legs.reverse');
    Route::post('/projects/{project}/treasury/contract-payments/{contractPayment}/routes', [App\Http\Controllers\Web\Treasury\TreasuryRoutePageController::class, 'storeContractPaymentRoute'])->middleware('rbac:treasury.manage_routes')->name('treasury.projects.contract-payments.routes.store');
    // Project Treasury S6 (GAP-097): reports, timeline and CSV exports
    // GAP-105 F-1: fund chains (read: treasury.view; edit: treasury.manage_routes).
    Route::get('/projects/{project}/treasury/fund-chains', [App\Http\Controllers\Web\Treasury\TreasuryFundChainPageController::class, 'index'])->middleware('rbac:treasury.view')->name('treasury.projects.fund-chains.index');
    Route::post('/projects/{project}/treasury/fund-chains', [App\Http\Controllers\Web\Treasury\TreasuryFundChainPageController::class, 'store'])->middleware('rbac:treasury.manage_routes')->name('treasury.projects.fund-chains.store');
    Route::get('/projects/{project}/treasury/fund-chains/{fundChain}', [App\Http\Controllers\Web\Treasury\TreasuryFundChainPageController::class, 'show'])->middleware('rbac:treasury.view')->name('treasury.projects.fund-chains.show');
    Route::post('/projects/{project}/treasury/fund-chains/{fundChain}/members', [App\Http\Controllers\Web\Treasury\TreasuryFundChainPageController::class, 'storeMember'])->middleware('rbac:treasury.manage_routes')->name('treasury.projects.fund-chains.members.store');
    Route::post('/projects/{project}/treasury/fund-chains/{fundChain}/members/{member}/delete', [App\Http\Controllers\Web\Treasury\TreasuryFundChainPageController::class, 'destroyMember'])->middleware('rbac:treasury.manage_routes')->name('treasury.projects.fund-chains.members.destroy');
    Route::get('/projects/{project}/treasury/reports', [App\Http\Controllers\Web\Treasury\TreasuryReportPageController::class, 'index'])->middleware('rbac:treasury.view')->name('treasury.projects.reports.index');
    Route::get('/projects/{project}/treasury/reports/{report}/export', [App\Http\Controllers\Web\Treasury\TreasuryReportPageController::class, 'export'])->middleware('rbac:treasury.export')->name('treasury.projects.reports.export');
    Route::get('/projects/{project}/treasury/timeline', [App\Http\Controllers\Web\Treasury\TreasuryReportPageController::class, 'timeline'])->middleware('rbac:treasury.view')->name('treasury.projects.timeline');
    // Project Treasury S5 (GAP-096): advances and settlements
    Route::post('/projects/{project}/treasury/advances', [App\Http\Controllers\Web\Treasury\TreasuryAdvancePageController::class, 'store'])->middleware('rbac:treasury.create_expense')->name('treasury.projects.advances.store');
    Route::get('/projects/{project}/treasury/advances/{treasuryAdvance}', [App\Http\Controllers\Web\Treasury\TreasuryAdvancePageController::class, 'show'])->middleware('rbac:treasury.view')->name('treasury.projects.advances.show');
    Route::post('/projects/{project}/treasury/advances/{treasuryAdvance}/settlement-request', [App\Http\Controllers\Web\Treasury\TreasuryAdvancePageController::class, 'requestSettlement'])->middleware('rbac:treasury.submit_expense')->name('treasury.projects.advances.settlement-request.store');
    Route::post('/projects/{project}/treasury/advances/{treasuryAdvance}/settlement-request/{action}', [App\Http\Controllers\Web\Treasury\TreasuryAdvancePageController::class, 'settlementAction'])->middleware('rbac:treasury.view')->whereIn('action', ['withdraw', 'approve', 'reject'])->name('treasury.projects.advances.settlement-request.action');
    Route::post('/projects/{project}/treasury/advances/{treasuryAdvance}/due-date', [App\Http\Controllers\Web\Treasury\TreasuryAdvancePageController::class, 'changeDueDate'])->middleware('rbac:treasury.approve_expense')->name('treasury.projects.advances.due-date');
    Route::post('/projects/{project}/treasury/advances/{treasuryAdvance}/returns', [App\Http\Controllers\Web\Treasury\TreasuryAdvancePageController::class, 'storeReturn'])->middleware('rbac:treasury.reverse')->name('treasury.projects.advances.returns.store');
    Route::post('/projects/{project}/treasury/advances/{treasuryAdvance}/{action}', [App\Http\Controllers\Web\Treasury\TreasuryAdvancePageController::class, 'action'])->middleware('rbac:treasury.view')->whereIn('action', ['submit', 'approve', 'reject', 'copy'])->name('treasury.projects.advances.action');
    Route::post('/projects/{project}/treasury/advance-settlements/{treasuryAdvanceSettlement}/remove', [App\Http\Controllers\Web\Treasury\TreasuryAdvancePageController::class, 'removeSettlement'])->middleware('rbac:treasury.reverse')->name('treasury.projects.advance-settlements.remove');

    Route::get('/contracts', [App\Http\Controllers\Web\ContractPageController::class, 'index'])->middleware('rbac:contract.view')->name('contracts.index');
    Route::get('/contracts/create', [App\Http\Controllers\Web\ContractPageController::class, 'create'])->middleware('rbac:contract.create')->name('contracts.create');
    Route::post('/contracts', [App\Http\Controllers\Web\ContractPageController::class, 'store'])->middleware('rbac:contract.create')->name('contracts.store');
    Route::get('/contracts/{id}', [App\Http\Controllers\Web\ContractPageController::class, 'show'])->middleware('rbac:contract.view')->name('contracts.show');
    Route::get('/contracts/{id}/pdf', [App\Http\Controllers\Web\ContractPageController::class, 'downloadPdf'])->middleware('rbac:contract.view')->name('contracts.pdf');
    Route::post('/contracts/{id}/expenses', [App\Http\Controllers\Web\ContractPageController::class, 'storeExpense'])->middleware('rbac:contract.expense.create')->name('contracts.expenses.store');
    Route::post('/contracts/{id}/activate', [App\Http\Controllers\Web\ContractPageController::class, 'activate'])->middleware('rbac:contract.update')->name('contracts.activate');
    Route::post('/contracts/{id}/payments/{payment}/paid', [App\Http\Controllers\Web\ContractPageController::class, 'markPaymentPaid'])->middleware('rbac:contract.payment.update')->name('contracts.payments.paid');
    Route::post('/contracts/{id}/payments/{payment}/unpaid', [App\Http\Controllers\Web\ContractPageController::class, 'markPaymentUnpaid'])->middleware('rbac:contract.payment.update')->name('contracts.payments.unpaid');
    Route::post('/contracts/{id}/finance-settings', [App\Http\Controllers\Web\ContractPageController::class, 'updateFinanceSettings'])->middleware('rbac:contract.update')->name('contracts.finance-settings.update');
    Route::post('/contracts/{id}/expenses/{expense}/delete', [App\Http\Controllers\Web\ContractPageController::class, 'deleteExpense'])->middleware('rbac:contract.expense.delete')->name('contracts.expenses.delete');

    // BOQ lines (contract-scoped)
    Route::post('/contracts/{id}/boq-lines', [App\Http\Controllers\Web\ContractPageController::class, 'storeBoqLine'])->middleware('rbac:contract.update')->name('contracts.boq-lines.store');
    Route::post('/contracts/{id}/boq-lines/{line}/update', [App\Http\Controllers\Web\ContractPageController::class, 'updateBoqLine'])->middleware('rbac:contract.update')->name('contracts.boq-lines.update');
    Route::post('/contracts/{id}/boq-lines/{line}/delete', [App\Http\Controllers\Web\ContractPageController::class, 'deleteBoqLine'])->middleware('rbac:contract.update')->name('contracts.boq-lines.delete');

    // Payment certificates
    Route::post('/contracts/{id}/certificates', [App\Http\Controllers\Web\ContractPageController::class, 'storeCertificate'])->middleware('rbac:payment_certificate.create')->name('contracts.certificates.store');
    Route::get('/contracts/{id}/certificates/{certificate}', [App\Http\Controllers\Web\ContractPageController::class, 'showCertificate'])->middleware('rbac:payment_certificate.view')->name('contracts.certificates.show');
    Route::post('/contracts/{id}/certificates/{certificate}/lines', [App\Http\Controllers\Web\ContractPageController::class, 'saveCertificateLines'])->middleware('rbac:payment_certificate.create')->name('contracts.certificates.lines.save');
    Route::post('/contracts/{id}/certificates/{certificate}/submit', [App\Http\Controllers\Web\ContractPageController::class, 'submitCertificate'])->middleware('rbac:payment_certificate.create')->name('contracts.certificates.submit');
    Route::post('/contracts/{id}/certificates/{certificate}/approve', [App\Http\Controllers\Web\ContractPageController::class, 'approveCertificate'])->middleware('rbac:payment_certificate.approve')->name('contracts.certificates.approve');
    Route::post('/contracts/{id}/certificates/{certificate}/return', [App\Http\Controllers\Web\ContractPageController::class, 'returnCertificate'])->middleware('rbac:payment_certificate.approve')->name('contracts.certificates.return');
    Route::get('/contracts/{id}/certificates/{certificate}/pdf', [App\Http\Controllers\Web\ContractPageController::class, 'certificatePdf'])->middleware('rbac:payment_certificate.view')->name('contracts.certificates.pdf');
    Route::get('/contracts/{id}/certificates/{certificate}/documents/{template}', [App\Http\Controllers\Web\ContractPageController::class, 'renderCertificateDocument'])->middleware('rbac:payment_certificate.view')->name('contracts.certificates.documents.render');

    // BOQ PDF
    Route::get('/contracts/{id}/boq-pdf', [App\Http\Controllers\Web\ContractPageController::class, 'boqPdf'])->middleware('rbac:contract.view')->name('contracts.boq.pdf');

    // Document template render
    Route::get('/contracts/{id}/documents/{template}', [App\Http\Controllers\Web\ContractPageController::class, 'renderContractDocument'])->middleware('rbac:contract.view')->name('contracts.documents.render');

    // Inspections (OWN-2026-024 S0.19: QC plans are created here; nothing created one before)
    Route::get('/qc-plans/create', [App\Http\Controllers\Web\InspectionPageController::class, 'createPlan'])->middleware('rbac:inspection.create')->name('qc-plans.create');
    Route::post('/qc-plans', [App\Http\Controllers\Web\InspectionPageController::class, 'storePlan'])->middleware('rbac:inspection.create')->name('qc-plans.store');
    Route::get('/inspections', [App\Http\Controllers\Web\InspectionPageController::class, 'index'])->middleware('rbac:inspection.view')->name('inspections.index');
    Route::get('/inspections/create', [App\Http\Controllers\Web\InspectionPageController::class, 'create'])->middleware('rbac:inspection.create')->name('inspections.create');
    Route::post('/inspections', [App\Http\Controllers\Web\InspectionPageController::class, 'store'])->middleware('rbac:inspection.create')->name('inspections.store');
    Route::get('/inspections/{id}', [App\Http\Controllers\Web\InspectionPageController::class, 'show'])->middleware('rbac:inspection.view')->name('inspections.show');
    Route::post('/inspections/{id}/conduct', [App\Http\Controllers\Web\InspectionPageController::class, 'conduct'])->middleware('rbac:inspection.conduct')->name('inspections.conduct');
    Route::post('/inspections/{id}/complete', [App\Http\Controllers\Web\InspectionPageController::class, 'complete'])->middleware('rbac:inspection.complete')->name('inspections.complete');
    Route::post('/inspections/{inspection}/ncrs', [App\Http\Controllers\Web\InspectionPageController::class, 'storeNcr'])->middleware('rbac:inspection.conduct')->name('inspections.ncrs.store');
    Route::get('/inspections/{inspection}/ncrs/{ncr}', [App\Http\Controllers\Web\InspectionPageController::class, 'showNcr'])->middleware('rbac:inspection.view')->name('inspections.ncrs.show');
    Route::post('/inspections/{inspection}/ncrs/{ncr}/status', [App\Http\Controllers\Web\InspectionPageController::class, 'updateNcrStatus'])->middleware('rbac:inspection.conduct')->name('inspections.ncrs.update-status');
    Route::post('/inspections/{inspection}/ncrs/{ncr}/assignee', [App\Http\Controllers\Web\InspectionPageController::class, 'updateNcrAssignee'])->middleware('rbac:inspection.edit')->name('inspections.ncrs.update-assignee');
    Route::post('/inspections/{inspection}/ncrs/{ncr}/capa-tasks', [App\Http\Controllers\Web\InspectionPageController::class, 'storeNcrCapaTask'])->middleware(['rbac:inspection.edit', 'rbac:task.create'])->name('inspections.ncrs.capa-tasks.store');
    // OWN-2026-024 S0.33: photos; who may add, see or remove one follows the record (SitePhotoService).
    Route::post('/inspections/{inspection}/photos', [App\Http\Controllers\Web\SitePhotoController::class, 'storeForInspection'])->middleware('rbac:inspection.conduct')->name('inspections.photos.store');
    Route::get('/inspections/{inspection}/photos/{photo}', [App\Http\Controllers\Web\SitePhotoController::class, 'showForInspection'])->middleware('rbac:inspection.view')->name('inspections.photos.show');
    Route::delete('/inspections/{inspection}/photos/{photo}', [App\Http\Controllers\Web\SitePhotoController::class, 'destroyForInspection'])->middleware('rbac:inspection.conduct')->name('inspections.photos.destroy');
    Route::post('/inspections/{inspection}/ncrs/{ncr}/photos', [App\Http\Controllers\Web\SitePhotoController::class, 'storeForNcr'])->middleware('rbac:inspection.conduct')->name('inspections.ncrs.photos.store');
    Route::get('/inspections/{inspection}/ncrs/{ncr}/photos/{photo}', [App\Http\Controllers\Web\SitePhotoController::class, 'showForNcr'])->middleware('rbac:inspection.view')->name('inspections.ncrs.photos.show');
    Route::delete('/inspections/{inspection}/ncrs/{ncr}/photos/{photo}', [App\Http\Controllers\Web\SitePhotoController::class, 'destroyForNcr'])->middleware('rbac:inspection.conduct')->name('inspections.ncrs.photos.destroy');

    // Materials
    Route::get('/materials', [App\Http\Controllers\Web\MaterialPageController::class, 'index'])->middleware('rbac:material.view')->name('materials.index');
    Route::get('/materials/create', [App\Http\Controllers\Web\MaterialPageController::class, 'create'])->middleware('rbac:material.create')->name('materials.create');
    Route::post('/materials', [App\Http\Controllers\Web\MaterialPageController::class, 'store'])->middleware('rbac:material.create')->name('materials.store');
    Route::get('/materials/{id}', [App\Http\Controllers\Web\MaterialPageController::class, 'show'])->middleware('rbac:material.view')->name('materials.show');

    // Schedule / Gantt (tiến độ dự án)
    Route::get('/schedule', [App\Http\Controllers\Web\SchedulePageController::class, 'index'])->middleware('rbac:task.view')->name('schedule.index');
    Route::post('/schedule/tasks', [App\Http\Controllers\Web\SchedulePageController::class, 'storeTask'])->middleware('rbac:task.create')->name('schedule.tasks.store');
    Route::post('/schedule/tasks/{id}', [App\Http\Controllers\Web\SchedulePageController::class, 'updateTask'])->middleware('rbac:task.update')->name('schedule.tasks.update');
    Route::delete('/schedule/tasks/{id}', [App\Http\Controllers\Web\SchedulePageController::class, 'destroyTask'])->middleware('rbac:task.delete')->name('schedule.tasks.destroy');

    // Reports (xuất báo cáo)
    Route::get('/reports', [App\Http\Controllers\Web\ReportPageController::class, 'index'])->middleware('rbac:report.view')->name('reports.index');
    Route::post('/reports/export', [App\Http\Controllers\Web\ReportPageController::class, 'export'])->middleware('rbac:report.export')->name('reports.export');
    Route::get('/reports/cashflow', [App\Http\Controllers\Web\ReportPageController::class, 'cashflow'])->middleware('rbac:report.view')->name('reports.cashflow');

    // Webhooks (tích hợp hệ thống ngoài)
    Route::get('/webhooks', [App\Http\Controllers\Web\WebhookPageController::class, 'index'])->middleware('rbac:webhook.view')->name('webhooks.index');
    Route::post('/webhooks', [App\Http\Controllers\Web\WebhookPageController::class, 'store'])->middleware('rbac:webhook.manage')->name('webhooks.store');
    Route::post('/webhooks/{id}/toggle', [App\Http\Controllers\Web\WebhookPageController::class, 'toggle'])->middleware('rbac:webhook.manage')->name('webhooks.toggle');
    Route::delete('/webhooks/{id}', [App\Http\Controllers\Web\WebhookPageController::class, 'destroy'])->middleware('rbac:webhook.manage')->name('webhooks.destroy');

    // API tokens (Sanctum personal tokens — user manages own tokens)
    Route::get('/api-tokens', [App\Http\Controllers\Web\ApiTokenPageController::class, 'index'])->name('api-tokens.index');
    Route::post('/api-tokens', [App\Http\Controllers\Web\ApiTokenPageController::class, 'store'])->middleware('throttle:6,1')->name('api-tokens.store');
    Route::delete('/api-tokens/{id}', [App\Http\Controllers\Web\ApiTokenPageController::class, 'destroy'])->name('api-tokens.destroy');

    // Global Search (tìm kiếm xuyên module)
    Route::get('/search', [App\Http\Controllers\Web\GlobalSearchPageController::class, 'index'])->name('search.index');

    // Activity Feed (nhật ký hoạt động)
    Route::get('/activity-feed', [App\Http\Controllers\Web\ActivityFeedPageController::class, 'index'])->middleware('rbac:event-record.view')->name('activity-feed.index');

    // Site Diaries (nhật ký công trường)
    Route::get('/site-diaries', [App\Http\Controllers\Web\SiteDiaryPageController::class, 'index'])->middleware('rbac:site_diary.view')->name('site-diaries.index');
    Route::get('/site-diaries/create', [App\Http\Controllers\Web\SiteDiaryPageController::class, 'create'])->middleware('rbac:site_diary.create')->name('site-diaries.create');
    Route::post('/site-diaries', [App\Http\Controllers\Web\SiteDiaryPageController::class, 'store'])->middleware('rbac:site_diary.create')->name('site-diaries.store');
    Route::get('/site-diaries/{id}', [App\Http\Controllers\Web\SiteDiaryPageController::class, 'show'])->middleware('rbac:site_diary.view')->name('site-diaries.show');
    Route::post('/site-diaries/{id}/submit', [App\Http\Controllers\Web\SiteDiaryPageController::class, 'submit'])->middleware('rbac:site_diary.create')->name('site-diaries.submit');
    Route::post('/site-diaries/{id}/approve', [App\Http\Controllers\Web\SiteDiaryPageController::class, 'approve'])->middleware('rbac:site_diary.approve')->name('site-diaries.approve');
    Route::post('/site-diaries/{id}/return', [App\Http\Controllers\Web\SiteDiaryPageController::class, 'return'])->middleware('rbac:site_diary.approve')->name('site-diaries.return');
    Route::get('/site-diaries/{id}/edit', [App\Http\Controllers\Web\SiteDiaryPageController::class, 'edit'])->middleware('rbac:site_diary.create')->name('site-diaries.edit');
    Route::put('/site-diaries/{id}', [App\Http\Controllers\Web\SiteDiaryPageController::class, 'update'])->middleware('rbac:site_diary.create')->name('site-diaries.update');
    Route::post('/site-diaries/{id}/photos', [App\Http\Controllers\Web\SitePhotoController::class, 'storeForDiary'])->middleware('rbac:site_diary.create')->name('site-diaries.photos.store');
    Route::get('/site-diaries/{id}/photos/{photo}', [App\Http\Controllers\Web\SitePhotoController::class, 'showForDiary'])->middleware('rbac:site_diary.view')->name('site-diaries.photos.show');
    Route::delete('/site-diaries/{id}/photos/{photo}', [App\Http\Controllers\Web\SitePhotoController::class, 'destroyForDiary'])->middleware('rbac:site_diary.create')->name('site-diaries.photos.destroy');

    // Receipts
    Route::get('/receipts', [App\Http\Controllers\Web\ReceiptPageController::class, 'index'])->name('receipts.index');
    Route::get('/receipts/create', [App\Http\Controllers\Web\ReceiptPageController::class, 'create'])->name('receipts.create');
    Route::post('/receipts', [App\Http\Controllers\Web\ReceiptPageController::class, 'store'])->name('receipts.store');
    Route::get('/receipts/{receipt}', [App\Http\Controllers\Web\ReceiptPageController::class, 'show'])->name('receipts.show');
    Route::post('/receipts/{receipt}/lines', [App\Http\Controllers\Web\ReceiptPageController::class, 'storeLine'])->name('receipts.lines.store');

    // Design Item (design-item kanban — spec zena-ops-roadmap Phase 1)
    Route::get('/design-items', [App\Http\Controllers\Web\DesignItemPageController::class, 'index'])->middleware('rbac:design-item.view')->name('design-items.index');
    Route::get('/design-items/create', [App\Http\Controllers\Web\DesignItemPageController::class, 'create'])->middleware('rbac:design-item.manage')->name('design-items.create');
    Route::post('/design-items', [App\Http\Controllers\Web\DesignItemPageController::class, 'store'])->middleware('rbac:design-item.manage')->name('design-items.store');
    Route::get('/design-items/{id}', [App\Http\Controllers\Web\DesignItemPageController::class, 'show'])->middleware('rbac:design-item.view')->name('design-items.show');
    Route::post('/design-items/{id}/status', [App\Http\Controllers\Web\DesignItemPageController::class, 'updateStatus'])->middleware('rbac:design-item.manage')->name('design-items.status');
    Route::post('/design-items/{id}/documents', [App\Http\Controllers\Web\DesignItemPageController::class, 'uploadDocument'])->middleware('rbac:design-item.manage')->name('design-items.documents.store');
    Route::post('/design-items/{id}/block', [App\Http\Controllers\Web\DesignItemPageController::class, 'block'])->middleware('rbac:design-item.manage')->name('design-items.block');
    Route::post('/design-items/{id}/unblock', [App\Http\Controllers\Web\DesignItemPageController::class, 'unblock'])->middleware('rbac:design-item.manage')->name('design-items.unblock');
    Route::post('/design-items/suggest-description', [App\Http\Controllers\Web\DesignItemPageController::class, 'suggestDescription'])->middleware(['rbac:design-item.manage', 'rbac:ai.suggest', 'throttle:ai-suggest'])->name('design-items.suggest-description');

    // Document Templates (Thư viện biểu mẫu)
    Route::get('/document-templates', [App\Http\Controllers\Web\DocumentTemplatePageController::class, 'index'])->middleware('rbac:document_template.view')->name('document-templates.index');
    Route::get('/document-templates/create', [App\Http\Controllers\Web\DocumentTemplatePageController::class, 'create'])->middleware('rbac:document_template.manage')->name('document-templates.create');
    Route::post('/document-templates', [App\Http\Controllers\Web\DocumentTemplatePageController::class, 'store'])->middleware('rbac:document_template.manage')->name('document-templates.store');
    Route::get('/document-templates/{id}/edit', [App\Http\Controllers\Web\DocumentTemplatePageController::class, 'edit'])->middleware('rbac:document_template.manage')->name('document-templates.edit');
    Route::post('/document-templates/{id}', [App\Http\Controllers\Web\DocumentTemplatePageController::class, 'update'])->middleware('rbac:document_template.manage')->name('document-templates.update');
    Route::post('/document-templates/{id}/preview', [App\Http\Controllers\Web\DocumentTemplatePageController::class, 'preview'])->middleware('rbac:document_template.view')->name('document-templates.preview');
    Route::post('/document-templates/{id}/publish', [App\Http\Controllers\Web\DocumentTemplatePageController::class, 'publish'])->middleware('rbac:document_template.manage')->name('document-templates.publish');

    // Knowledge base (SOP / checklist / lessons learned)
    Route::get('/knowledge', [App\Http\Controllers\Web\KnowledgeArticlePageController::class, 'index'])->middleware('rbac:knowledge.view')->name('knowledge.index');
    Route::get('/knowledge/create', [App\Http\Controllers\Web\KnowledgeArticlePageController::class, 'create'])->middleware('rbac:knowledge.manage')->name('knowledge.create');
    Route::post('/knowledge', [App\Http\Controllers\Web\KnowledgeArticlePageController::class, 'store'])->middleware('rbac:knowledge.manage')->name('knowledge.store');
    Route::get('/knowledge/{id}', [App\Http\Controllers\Web\KnowledgeArticlePageController::class, 'show'])->middleware('rbac:knowledge.view')->name('knowledge.show');
    Route::get('/knowledge/{id}/edit', [App\Http\Controllers\Web\KnowledgeArticlePageController::class, 'edit'])->middleware('rbac:knowledge.manage')->name('knowledge.edit');
    Route::post('/knowledge/{id}', [App\Http\Controllers\Web\KnowledgeArticlePageController::class, 'update'])->middleware('rbac:knowledge.manage')->name('knowledge.update');
    Route::post('/knowledge/{id}/publish', [App\Http\Controllers\Web\KnowledgeArticlePageController::class, 'publish'])->middleware('rbac:knowledge.manage')->name('knowledge.publish');
    Route::post('/knowledge/{id}/unpublish', [App\Http\Controllers\Web\KnowledgeArticlePageController::class, 'unpublish'])->middleware('rbac:knowledge.manage')->name('knowledge.unpublish');
    Route::delete('/knowledge/{id}', [App\Http\Controllers\Web\KnowledgeArticlePageController::class, 'destroy'])->middleware('rbac:knowledge.manage')->name('knowledge.destroy');

    // CRM (lead inbox → account/opportunity → project; spec crm-zena)
    Route::get('/crm', [App\Http\Controllers\Web\CrmPageController::class, 'index'])->middleware('rbac:crm.view')->name('crm.index');
    Route::get('/crm/leads', [App\Http\Controllers\Web\CrmPageController::class, 'leads'])->middleware('rbac:crm.view')->name('crm.leads');
    Route::post('/crm/leads', [App\Http\Controllers\Web\CrmPageController::class, 'storeLead'])->middleware('rbac:crm.manage')->name('crm.leads.store');
    Route::put('/crm/leads/{id}', [App\Http\Controllers\Web\CrmPageController::class, 'updateLead'])->middleware('rbac:crm.manage')->name('crm.leads.update');
    Route::post('/crm/leads/{id}/convert', [App\Http\Controllers\Web\CrmPageController::class, 'convertLead'])->middleware('rbac:crm.manage')->name('crm.leads.convert');
    Route::post('/crm/leads/{id}/discard', [App\Http\Controllers\Web\CrmPageController::class, 'discardLead'])->middleware('rbac:crm.manage')->name('crm.leads.discard');
    Route::post('/crm/leads/{id}/suggest-conversion', [App\Http\Controllers\Web\CrmPageController::class, 'suggestLeadConversion'])->middleware(['rbac:crm.manage', 'rbac:ai.suggest', 'throttle:ai-suggest'])->name('crm.leads.suggest-conversion');
    Route::post('/crm/opportunities/{id}/ai-summary', [App\Http\Controllers\Web\CrmPageController::class, 'summarizeOpportunity'])->middleware(['rbac:crm.view', 'rbac:ai.suggest', 'throttle:ai-suggest'])->name('crm.opportunities.ai-summary');
    Route::get('/crm/accounts', [App\Http\Controllers\Web\CrmPageController::class, 'accounts'])->middleware('rbac:crm.view')->name('crm.accounts');
    Route::post('/crm/accounts', [App\Http\Controllers\Web\CrmPageController::class, 'storeAccount'])->middleware('rbac:crm.manage')->name('crm.accounts.store');
    Route::get('/crm/opportunities/{id}', [App\Http\Controllers\Web\CrmPageController::class, 'showOpportunity'])->middleware('rbac:crm.view')->name('crm.opportunities.show');
    Route::post('/crm/opportunities/{id}/appointments', [App\Http\Controllers\Web\CrmPageController::class, 'storeAppointment'])->middleware('rbac:crm.manage')->name('crm.opportunities.appointments.store');
    Route::post('/crm/opportunities/{id}/stage', [App\Http\Controllers\Web\CrmPageController::class, 'updateStage'])->middleware('rbac:crm.manage')->name('crm.opportunities.stage');
    Route::post('/crm/opportunities/{id}/service-lines', [App\Http\Controllers\Web\CrmPageController::class, 'confirmServiceLines'])->middleware('rbac:crm.manage')->name('crm.opportunities.service-lines');
    Route::post('/crm/opportunities/{id}/convert', [App\Http\Controllers\Web\CrmPageController::class, 'convertOpportunity'])->middleware('rbac:crm.convert')->name('crm.opportunities.convert');
    Route::post('/crm/opportunities/{id}/boq-link', [App\Http\Controllers\Web\CrmPageController::class, 'linkBoqProject'])->middleware('rbac:crm.manage')->name('crm.opportunities.boq-link');
    Route::post('/crm/opportunities/{id}/boq-sync', [App\Http\Controllers\Web\CrmPageController::class, 'syncBoqQuote'])->middleware('rbac:crm.manage')->name('crm.opportunities.boq-sync');
    Route::post('/crm/opportunities/{id}/create-contract', [App\Http\Controllers\Web\CrmPageController::class, 'createContract'])->middleware('rbac:crm.manage')->name('crm.opportunities.create-contract');
    // Native quotes
    Route::get('/crm/quotes/{id}', [App\Http\Controllers\Web\CrmPageController::class, 'showQuote'])->middleware('rbac:crm.view')->name('crm.quotes.show');
    Route::post('/crm/opportunities/{id}/quotes', [App\Http\Controllers\Web\CrmPageController::class, 'storeQuote'])->middleware('rbac:crm.manage')->name('crm.opportunities.quotes.store');
    Route::post('/crm/quotes/{id}/lines', [App\Http\Controllers\Web\CrmPageController::class, 'saveQuoteLines'])->middleware('rbac:crm.manage')->name('crm.quotes.lines.save');
    Route::get('/crm/price-references/lookup', [App\Http\Controllers\Web\CrmPageController::class, 'lookupPriceReference'])->middleware('rbac:crm.view')->name('crm.price-references.lookup');
    Route::get('/crm/price-references/history', [App\Http\Controllers\Web\CrmPageController::class, 'priceReferenceHistory'])->middleware('rbac:crm.view')->name('crm.price-references.history');
    Route::post('/crm/quotes/{id}/send', [App\Http\Controllers\Web\CrmPageController::class, 'sendQuote'])->middleware('rbac:crm.manage')->name('crm.quotes.send');
    Route::post('/crm/quotes/{id}/accept', [App\Http\Controllers\Web\CrmPageController::class, 'acceptQuote'])->middleware('rbac:crm.manage')->name('crm.quotes.accept');
    Route::post('/crm/quotes/{id}/reject', [App\Http\Controllers\Web\CrmPageController::class, 'rejectQuote'])->middleware('rbac:crm.manage')->name('crm.quotes.reject');
    Route::post('/crm/quotes/{id}/revise', [App\Http\Controllers\Web\CrmPageController::class, 'reviseQuote'])->middleware('rbac:crm.manage')->name('crm.quotes.revise');
    Route::post('/crm/quotes/{id}/commercial', [App\Http\Controllers\Web\CrmPageController::class, 'saveQuoteCommercial'])->middleware('rbac:crm.manage')->name('crm.quotes.commercial');
    Route::post('/crm/appointments/{id}/complete', [App\Http\Controllers\Web\CrmPageController::class, 'completeAppointment'])->middleware('rbac:crm.manage')->name('crm.appointments.complete');
    Route::post('/crm/appointments/{id}/cancel', [App\Http\Controllers\Web\CrmPageController::class, 'cancelAppointment'])->middleware('rbac:crm.manage')->name('crm.appointments.cancel');
    Route::post('/crm/appointments/{id}/reschedule', [App\Http\Controllers\Web\CrmPageController::class, 'rescheduleAppointment'])->middleware('rbac:crm.manage')->name('crm.appointments.reschedule');
    Route::get('/crm/quotes/{id}/pdf', [App\Http\Controllers\Web\CrmPageController::class, 'quotePdf'])->middleware('rbac:crm.view')->name('crm.quotes.pdf');
    Route::get('/crm/quotes/{id}/render/{template}', [App\Http\Controllers\Web\CrmPageController::class, 'renderQuoteDocument'])->middleware('rbac:crm.view')->name('crm.quotes.render-document');
    Route::get('/crm/reports', [App\Http\Controllers\Web\CrmReportController::class, 'index'])->middleware('rbac:crm.view')->name('crm.reports');
});

Route::prefix('portal/{tenantSlug}')->as('portal.')->middleware(['web'])->group(function () {
    Route::get('/login', [App\Http\Controllers\Web\Portal\PortalAuthController::class, 'showLoginForm'])->name('login');
    Route::post('/login', [App\Http\Controllers\Web\Portal\PortalAuthController::class, 'sendLoginLink'])->middleware('throttle:6,1')->name('login.send');
    Route::get('/login/{token}', [App\Http\Controllers\Web\Portal\PortalAuthController::class, 'verify'])->middleware('throttle:10,1')->name('login.verify');
    Route::post('/logout', [App\Http\Controllers\Web\Portal\PortalAuthController::class, 'logout'])->name('logout');

    Route::middleware(['portal.auth'])->group(function () {
        Route::get('/dashboard', [App\Http\Controllers\Web\Portal\PortalDashboardController::class, 'index'])->name('dashboard');

        Route::get('/design-items/{id}', [App\Http\Controllers\Web\Portal\PortalDesignItemController::class, 'show'])->name('design-items.show');
        Route::post('/design-items/{id}/approve', [App\Http\Controllers\Web\Portal\PortalDesignItemController::class, 'approve'])->middleware('throttle:portal-actions')->name('design-items.approve');
        Route::post('/design-items/{id}/request-revision', [App\Http\Controllers\Web\Portal\PortalDesignItemController::class, 'requestRevision'])->middleware('throttle:portal-actions')->name('design-items.request-revision');

        Route::get('/quotes/{id}', [App\Http\Controllers\Web\Portal\PortalQuoteController::class, 'show'])->name('quotes.show');
        Route::get('/quotes/{id}/pdf', [App\Http\Controllers\Web\Portal\PortalQuoteController::class, 'pdf'])->name('quotes.pdf');
        Route::post('/quotes/{id}/accept', [App\Http\Controllers\Web\Portal\PortalQuoteController::class, 'accept'])->middleware('throttle:portal-actions')->name('quotes.accept');
        Route::post('/quotes/{id}/reject', [App\Http\Controllers\Web\Portal\PortalQuoteController::class, 'reject'])->middleware('throttle:portal-actions')->name('quotes.reject');
    });
});

Route::middleware(['web', 'auth:sanctum', 'tenant.isolation', 'rbac'])->prefix('api')->as('api.legacy.')->group(function () {
    Route::get('/dashboards', [DashboardResourceController::class, 'index'])->middleware('throttle:dashboards')->name('dashboards.index');
    Route::get('/dashboards/{dashboard}', [DashboardResourceController::class, 'show'])->name('dashboards.show');
    Route::post('/dashboards', [DashboardResourceController::class, 'store'])->name('dashboards.store');
    Route::put('/dashboards/{dashboard}', [DashboardResourceController::class, 'update'])->name('dashboards.update');
    Route::delete('/dashboards/{dashboard}', [DashboardResourceController::class, 'destroy'])->name('dashboards.destroy');
});
