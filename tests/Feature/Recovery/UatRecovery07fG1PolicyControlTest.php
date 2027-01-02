<?php

declare(strict_types=1);

namespace Tests\Feature\Recovery;

use PHPUnit\Framework\Attributes\Group;
use Tests\TestCase;

/**
 * UAT RECOVERY 07f — OWN-2026-024 Owner gate G1 (conditionally approved 2026-11-27): policy-control tripwires.
 *
 * Complements the 07e tripwire (the 10 role-name policies and TaskPolicy's legacy abilities have no caller). This file freezes
 * the two places 07e cannot see, so that any NEW instance needs a reviewed change of the frozen inventory
 * (docs/audits/UAT-RECOVERY-01/107-…, evidence/g1-*):
 *
 *  1. role-name / users.role decisions outside policies (hasRole, hasAnyRole, isSuperAdmin(), ->role comparisons): the
 *     per-file count may not grow and no new file may start deciding by role name. Existing sites are inventoried and ranked
 *     in report 107; they are NOT approved by being listed here.
 *  2. authorization calls whose ability is a variable (Gate cannot be grepped for them): the set is frozen and each was
 *     resolved to a canonical policy/Gate in report 107.
 *  Scope: app/ (all of it), src/, routes/ and resources/views/ (Blade), policies excluded. Known limits (107 §3): counts are
 *  per file (swapping one site for another in the same file passes), a multi-line call whose ability argument starts on the
 *  next line and a constant/self:: ability are not seen. The Owner gate stays the real control.
 *  3. no Gate::before / Gate::after hook exists, and the only `can:` route middleware is the reviewed canonical
 *     `can:viewAny,App\\Models\\Team` (a global hook or a new route-level ability could silently reach the role-name policies).
 */
#[Group('uat-recovery-07f')]
class UatRecovery07fG1PolicyControlTest extends TestCase
{
    private const ROLE_NAME_DECISIONS = [
        'app/Http/Controllers/Api/AuthenticationController.php' => 6,
        'app/Http/Controllers/Api/LegacyRouteMonitoringController.php' => 4,
        'app/Http/Controllers/Api/ProjectController.php' => 1,
        'app/Http/Controllers/Api/ProjectManagerController.php' => 2,
        'app/Http/Controllers/Api/SupportTicketController.php' => 1,
        'app/Http/Controllers/Api/V1/App/DashboardController.php' => 3,
        'app/Http/Controllers/AuthController.php' => 1,
        'app/Http/Controllers/LegacyRedirectController.php' => 5,
        'app/Http/Controllers/SupportTicketController.php' => 1,
        'app/Http/Middleware/AdminOnly.php' => 1,
        'app/Http/Middleware/AdminOnlyMiddleware.php' => 1,
        'app/Http/Middleware/RoleBasedAccessControlMiddleware.php' => 6,
        'app/Http/Middleware/RolePermission.php' => 1,
        'app/Http/Middleware/SessionAuthMiddleware.php' => 1,
        'app/Http/Middleware/TenantAbilityMiddleware.php' => 1,
        'app/Http/Middleware/TenantScopeMiddleware.php' => 1,
        'app/Models/User.php' => 5,
        'app/Repositories/UserRepository.php' => 1,
        'app/Services/ActivityService.php' => 1,
        'app/Services/AlertService.php' => 1,
        'app/Services/AnalysisService.php' => 1,
        'app/Services/DashboardCustomizationService.php' => 1,
        // OWN-2026-024 DASH-1 removed the users.role project grants here and in DashboardRoleBasedController (report 110).
        'app/Services/DashboardRoleBasedService.php' => 1,
        'app/Services/FilterService.php' => 1,
        'app/Services/NotificationService.php' => 1,
        'app/Services/RateLimitService.php' => 1,
        'app/Traits/HasRoles.php' => 8,
        'resources/views/documents/approvals.blade.php' => 1,
        'resources/views/test-permissions.blade.php' => 1,
    ];

    private const VARIABLE_ABILITY_CALLERS = [
        'app/Http/Controllers/Api/SubmittalController.php' => 1,
        'app/Http/Controllers/Api/Treasury/TreasuryAdvanceController.php' => 1,
        'app/Http/Controllers/Api/Treasury/TreasuryDocumentController.php' => 1,
        'app/Http/Controllers/Api/Treasury/TreasuryExpenseController.php' => 1,
        'app/Http/Controllers/Web/Treasury/TreasuryAdvancePageController.php' => 1,
        'app/Http/Controllers/Web/Treasury/TreasuryPageController.php' => 2,
        'app/Support/Navigation/OperatorNavigationComposer.php' => 1,
        'src/CoreProject/Controllers/TaskController.php' => 1,
    ];

    public function test_role_name_decisions_outside_policies_do_not_grow(): void
    {
        $found = $this->scan('/hasRole\\(|hasAnyRole\\(|isSuperAdmin\\(\\)|->role\\s*(===|==|!==|!=)|in_array\\(\\s*\\$\\w+->role\\b/');
        $this->assertSame(self::ROLE_NAME_DECISIONS, $found, 'a role-name / users.role authorization decision was added or removed outside the reviewed inventory (report 107)');
    }

    public function test_variable_ability_callers_are_the_reviewed_set(): void
    {
        $found = $this->scan('/(->authorize|->authorizeForUser|->can|->cannot|->allows|->denies|Gate::(allows|denies|check|authorize|inspect|any|none))\\(\\s*\\$/');
        $this->assertSame(self::VARIABLE_ABILITY_CALLERS, $found, 'a new authorization call with a variable ability needs review: it can reach a role-name policy');
    }

    public function test_no_global_gate_hook_and_no_route_level_ability(): void
    {
        $this->assertSame([], array_keys(array_filter(
            $this->scanFiles(['app', 'src'], '/Gate::(before|after)\\(|->before\\(\\s*(static\\s+)?(fn|function)/'),
        )), 'a global Gate hook would bypass or widen every policy');
        $abilities = [];
        foreach (app('router')->getRoutes() as $route) {
            foreach ($route->gatherMiddleware() as $middleware) {
                if (is_string($middleware) && str_starts_with($middleware, 'can:')) {
                    $abilities[$middleware] = true;
                }
            }
        }
        // The only route-level ability today; TeamPolicy::viewAny decides by canonical permission (report 107 §3).
        $this->assertSame(['can:viewAny,App\\Models\\Team'], array_keys($abilities), 'a new route-level ability needs review: it can reach a role-name policy');
    }

    /** @return array<string, int> */
    private function scan(string $pattern): array
    {
        return $this->scanFiles(['app', 'src', 'routes', 'resources/views'], $pattern);
    }

    /**
     * @param list<string> $roots
     * @return array<string, int> file => matching non-comment lines
     */
    private function scanFiles(array $roots, string $pattern): array
    {
        $out = [];
        foreach ($roots as $root) {
            $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(base_path($root), \FilesystemIterator::SKIP_DOTS));
            foreach ($it as $file) {
                $path = (string) $file;
                if (!str_ends_with($path, '.php') || str_contains($path, DIRECTORY_SEPARATOR . 'Policies' . DIRECTORY_SEPARATOR)) {
                    continue;
                }
                foreach (file($path) ?: [] as $line) {
                    $t = ltrim($line);
                    if (str_starts_with($t, '//') || str_starts_with($t, '*') || str_starts_with($t, '/*')) {
                        continue;
                    }
                    if (preg_match($pattern, $line) === 1) {
                        $rel = substr($path, strlen(base_path()) + 1);
                        $out[$rel] = ($out[$rel] ?? 0) + 1;
                    }
                }
            }
        }
        ksort($out);

        return $out;
    }
}
