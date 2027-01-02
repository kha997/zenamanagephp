<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Models\Permission as AppPermission;
use App\Services\ErrorEnvelopeService;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;

/**
 * Role-Based Access Control Middleware.
 *
 * Ensures users have the required roles/permissions to access specific endpoints.
 * Supports both role-based and permission-based access control.
 */
class RoleBasedAccessControlMiddleware
{
    /** Session key: the paths denied since the user was last let through to a page. */
    private const DENIED_PATHS = 'rbac.denied_paths';

    /** Request attribute: a gate denied this request. */
    private const DENIED = 'rbac_denied';

    /**
     * Handle an incoming request.
     *
     * @param  \Closure(\Illuminate\Http\Request): (\Symfony\Component\HttpFoundation\Response)  $next
     * @param  string|null  $roleOrPermission
     * @param  string|null  $projectParam
     */
    public function handle(Request $request, Closure $next, ?string $roleOrPermission = null, ?string $projectParam = null): Response
    {
        $user = Auth::user();

        if (!$user) {
            if ($request->expectsJson()) {
                return ErrorEnvelopeService::authenticationError(
                    'User not authenticated',
                    ErrorEnvelopeService::getCurrentRequestId()
                );
            }

            return redirect()->guest(route('login'))->with('error', 'Vui lòng đăng nhập để tiếp tục.');
        }

        $headerTenantId = trim((string) $request->header('X-Tenant-ID'));
        $tenantId = $request->attributes->get('tenant_id');
        if (!$tenantId && app()->bound('current_tenant_id')) {
            $tenantId = app('current_tenant_id');
        }

        if (!$tenantId) {
            if ($headerTenantId === '') {
                return $this->deny(
                    $request,
                    'TENANT_REQUIRED',
                    'X-Tenant-ID header is required',
                    400,
                    'Yêu cầu không hợp lệ, vui lòng thử lại.',
                    ErrorEnvelopeService::getCurrentRequestId()
                );
            }

            $tenantId = $headerTenantId;
        }

        $normalizedPath = $this->normalizeApiPath($request->path());
        $request->attributes->set('rbac_normalized_path', $normalizedPath);

        if ($this->isProjectManagerDashboardRoute($normalizedPath) && $user->hasRole('project_manager')) {
            return $next($request);
        }
        if ($roleOrPermission === null) {
            return $this->handleGeneralAccess($user, $request, $next);
        }

        // Check if user has required role or permission
        $hasAccess = $this->checkAccess($user, $roleOrPermission, $request, $projectParam);

        if (!$hasAccess) {
            Log::warning('Access denied', [
                'user_id' => $user->id,
                'email' => $user->email,
                'tenant_id' => $user->tenant_id,
                'required_role_permission' => $roleOrPermission,
                'route' => $request->route()?->getName(),
                'method' => $request->method(),
                'ip' => $request->ip(),
            ]);

            return $this->deny(
                $request,
                'E403.AUTHORIZATION',
                'You do not have permission to access this resource',
                403,
                'Bạn không có quyền thực hiện thao tác này.',
                ErrorEnvelopeService::getCurrentRequestId()
            );
        }

        // Add access context to request
        $request->attributes->set('required_role_permission', $roleOrPermission);
        $request->attributes->set('access_granted', true);

        return $this->letThrough($request, $next);
    }

    /**
     * Check if user has required access.
     */
    private function checkAccess($user, string $roleOrPermission, Request $request, ?string $projectParam = null): bool
    {
        // OWN-2026-024 (O-17h) H3, Owner Gate 2 Option B: no role-name short-circuit. The role named `super_admin` (the company
        // Owner) is authorized exactly like every other role: by its canonical, revocable grants (User::hasPermission, which
        // also applies durable revocations and, for platform.* codes, the active Platform Operator ledger).

        // Check for specific roles
        if ($this->isRole($roleOrPermission)) {
            return $this->checkRole($user, $roleOrPermission);
        }

        // Check for specific permissions
        if ($this->isPermission($roleOrPermission)) {
            return $this->checkPermission($user, $roleOrPermission, $request, $projectParam);
        }

        // Default: deny access
        return false;
    }

    /**
     * Check if the string is a role.
     */
    private function isRole(string $roleOrPermission): bool
    {
        $roles = ['project_manager', 'team_member', 'client', 'viewer'];

        return in_array($roleOrPermission, $roles);
    }

    /**
     * Check if the string is a permission.
     */
    private function isPermission(string $roleOrPermission): bool
    {
        $exists = AppPermission::where('code', $roleOrPermission)
            ->orWhere('name', $roleOrPermission)
            ->exists();

        Log::info('rbac.permission_check', [
            'permission' => $roleOrPermission,
            'found' => $exists,
        ]);

        return $exists;
    }

    /**
     * Check if user has required role.
     */
    private function checkRole($user, string $role): bool
    {
        // Get user's roles (you might need to implement this based on your role system)
        $userRoles = $this->getUserRoles($user);

        return in_array($role, $userRoles);
    }

    /**
     * Check if user has required permission.
     */
    private function checkPermission($user, string $permission, Request $request, ?string $projectParam = null): bool
    {
        if (!$user->hasPermission($permission)) {
            return false;
        }

        if ($projectParam && $this->isProjectSpecificPermission($permission)) {
            return $this->checkProjectAccess($user, $request, $projectParam);
        }

        return true;
    }

    /**
     * Get user's roles.
     */
    private function getUserRoles($user): array
    {
        // This is a simplified implementation
        // You might want to implement a proper role system
        $roles = [];

        if ($user->isSuperAdmin() || $user->hasRole('admin') || $user->role === 'admin') {
            $roles[] = 'admin';
        }

        // Add more role logic based on your system
        if ($user->hasRole('project_manager')) {
            $roles[] = 'project_manager';
        }

        if ($user->role === 'pm') {
            $roles[] = 'project_manager';
        }

        if ($user->hasRole('team_member')) {
            $roles[] = 'team_member';
        }

        return $roles;
    }

    /**
     * Check if permission is project-specific.
     */
    private function isProjectSpecificPermission(string $permission): bool
    {
        $projectSpecificPermissions = [
            'edit_project', 'delete_project', 'view_project',
            'create_task', 'edit_task', 'delete_task', 'view_task',
            'manage_documents', 'view_documents',
        ];

        return in_array($permission, $projectSpecificPermissions);
    }

    /**
     * Check project access.
     */
    private function checkProjectAccess($user, Request $request, string $projectParam): bool
    {
        $projectId = $request->route($projectParam) ?? $request->input($projectParam);

        if (!$projectId) {
            return false;
        }

        // Check if user has access to this project
        $project = \App\Models\Project::where('id', $projectId)
            ->where('tenant_id', $user->tenant_id)
            ->first();

        if (!$project) {
            return false;
        }

        // Add project context to request
        $request->attributes->set('project', $project);

        return true;
    }

    /**
     * Handle general RBAC guard when no specific permission is requested.
     */
    private function handleGeneralAccess($user, Request $request, Closure $next): Response
    {
        $allowedRoles = [
            'super_admin',
            'admin',
            'project_manager',
            'team_member',
            'client',
            'viewer',
            'designer',
            'site_engineer',
            'qc_engineer',
            'qc_inspector',
            'procurement',
            'finance',
        ];

        if (!$user->hasAnyRole($allowedRoles)) {
            Log::warning('Access denied: missing RBAC assignment', [
                'user_id' => $user->id ?? null,
                'email' => $user->email ?? null,
                'tenant_id' => $user->tenant_id ?? null,
                'roles' => method_exists($user, 'getRoleNames') ? $user->getRoleNames() : [],
            ]);

            return $this->deny(
                $request,
                'RBAC_ACCESS_DENIED',
                'You do not have sufficient RBAC assignments to access this resource',
                403,
                'Bạn không có quyền thực hiện thao tác này.',
                ErrorEnvelopeService::getCurrentRequestId()
            );
        }

        $request->attributes->set('required_role_permission', 'rbac:authenticated');
        $request->attributes->set('access_granted', true);

        return $this->letThrough($request, $next);
    }

    /**
     * Content-negotiated denial response: JSON envelope for API/AJAX callers
     * (unchanged), friendly redirect + flash for plain browser navigation.
     *
     * OWN-2026-024 S0.26: going back only works when the user may open the page it goes back to. The start page has nothing
     * behind it (/login sends a signed-in user there again), and a page denied a second time, with no page opened in between
     * that asks for a permission, may be part of a circle. Both go to a page that sends nobody on (app.no-access).
     *
     * @param array<string, mixed> $details
     */
    private function deny(Request $request, string $code, string $jsonMessage, int $statusCode, string $webMessage, ?string $requestId = null, array $details = []): Response
    {
        if ($request->expectsJson()) {
            return ErrorEnvelopeService::error($code, $jsonMessage, $details, $statusCode, $requestId);
        }

        $request->attributes->set(self::DENIED, true);
        if ($request->isMethodSafe() && $request->hasSession()) {
            $denied = (array) $request->session()->get(self::DENIED_PATHS, []);
            if ($request->routeIs('app.today') || in_array($request->path(), $denied, true)) {
                $request->session()->forget(self::DENIED_PATHS);

                return redirect()->route('app.no-access')->with('error', $webMessage);
            }
            $request->session()->put(self::DENIED_PATHS, array_slice([...$denied, $request->path()], -20));
        }

        return redirect()->back()->with('error', $webMessage);
    }

    /**
     * The user was let through to a page, so what was denied before is no circle. S0.46: known only once the whole request is
     * through, since a page may have a second gate after this one that denies it.
     */
    private function letThrough(Request $request, Closure $next): Response
    {
        $response = $next($request);
        if (!$request->attributes->get(self::DENIED) && $request->isMethodSafe() && !$request->expectsJson() && $request->hasSession()) {
            $request->session()->forget(self::DENIED_PATHS);
        }

        return $response;
    }

    /**
     * Normalize API paths so /api/v1/... and /api/... map to the same permission key.
     */
    private function normalizeApiPath(string $path): string
    {
        $segments = array_values(
            array_filter(explode('/', trim($path, '/')), fn ($segment) => $segment !== '')
        );

        if (count($segments) >= 2 && $segments[0] === 'api' && preg_match('/^v\\d+$/', $segments[1])) {
            array_splice($segments, 1, 1);
        }

        return implode('/', $segments);
    }

    /**
     * Detect project manager dashboard routes after normalization.
     */
    private function isProjectManagerDashboardRoute(string $normalizedPath): bool
    {
        return str_starts_with($normalizedPath, 'api/project-manager/dashboard')
            || str_starts_with($normalizedPath, 'api/v1/project-manager/dashboard');
    }
}
