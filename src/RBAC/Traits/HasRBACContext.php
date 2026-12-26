<?php declare(strict_types=1);

namespace Src\RBAC\Traits;

use Illuminate\Http\Request;

/**
 * Trait cung cấp helper methods để truy cập RBAC context trong controllers
 */
trait HasRBACContext
{
    /**
     * Get authenticated user from request
     * 
     * @param Request $request
     * @return \App\Models\User|null
     */
    protected function getAuthUser(Request $request): ?\App\Models\User
    {
        // Bypass Laravel's auth system và sử dụng AuthService trực tiếp
        try {
            $token = $request->bearerToken();
            if (!$token) {
                return null;
            }

            $authService = app(\Src\RBAC\Services\AuthService::class);
            $payload = $authService->validateToken($token);
            
            if (!$payload) {
                return null;
            }

            return \App\Models\User::with('tenant')->find($payload['user_id']);
        } catch (\Exception $e) {
            return null;
        }
    }
    
    /**
     * Get current user ID
     * 
     * @param Request $request
     * @return string|null
     */
    protected function getCurrentUserId(Request $request): ?string
    {
        $user = $this->getAuthUser($request);
        return $user ? $user->id : null;
    }
    
    /**
     * Get current tenant ID
     * 
     * @param Request $request
     * @return string|null
     */
    protected function getCurrentTenantId(Request $request): ?string
    {
        return $request->get('tenant_context');
    }
    
    /**
     * Get current project ID
     * 
     * @param Request $request
     * @return string|null
     */
    protected function getCurrentProjectId(Request $request): ?string
    {
        return $request->get('project_context');
    }
    
    /**
     * Get required permission for current request
     * 
     * @param Request $request
     * @return string|null
     */
    protected function getRequiredPermission(Request $request): ?string
    {
        return $request->get('required_permission');
    }
}
