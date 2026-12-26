<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Component;
use App\Support\ComponentTenantBoundary;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

/**
 * `api/components` (legacy surface).
 *
 * OWN-2026-024 CMP-1: every action requires the canonical component.* permission and the actor's tenant boundary through the
 * component's project ({@see ComponentTenantBoundary}); the parameterless `rbac` route gate alone grants nothing here.
 *
 * Before the repair no request on this surface could succeed (missing imports, a missing relation and missing response
 * helpers made each one crash), yet `destroy` deleted the row — of ANY company — before crashing. `destroy` now completes
 * correctly inside the boundary. Listing, reading and writing were never available and are deliberately NOT enabled by this
 * security repair: after the same checks they answer 501 and point to `api/v1`. Making them available (or retiring the routes)
 * is a separate Owner decision.
 */
class ComponentController extends Controller
{
    public function index(): JsonResponse
    {
        ComponentTenantBoundary::authorize(Auth::user(), 'component.read');

        return $this->unavailable();
    }

    public function store(Request $request): JsonResponse
    {
        ComponentTenantBoundary::authorize(Auth::user(), 'component.create');

        return $this->unavailable();
    }

    public function show(string $id): JsonResponse
    {
        $tenantId = ComponentTenantBoundary::authorize(Auth::user(), 'component.read');
        ComponentTenantBoundary::find(Component::class, $id, $tenantId);

        return $this->unavailable();
    }

    public function update(Request $request, string $id): JsonResponse
    {
        $tenantId = ComponentTenantBoundary::authorize(Auth::user(), 'component.update');
        ComponentTenantBoundary::findVisible(Auth::user(), Component::class, $id, $tenantId);

        return $this->unavailable();
    }

    public function destroy(string $id): JsonResponse
    {
        $tenantId = ComponentTenantBoundary::authorize(Auth::user(), 'component.delete');
        /** @var Component $component */
        $component = ComponentTenantBoundary::findVisible(Auth::user(), Component::class, $id, $tenantId);

        if ($component->children()->exists()) {
            return $this->failure('Cannot delete component with child components', 400);
        }
        if ($component->tasks()->exists()) {
            return $this->failure('Cannot delete component with tasks', 400);
        }

        $component->delete();

        return response()->json(['success' => true, 'message' => 'Component deleted successfully']);
    }

    private function unavailable(): JsonResponse
    {
        return $this->failure('This endpoint is not available. Use /api/v1 component endpoints.', 501);
    }

    private function failure(string $message, int $status): JsonResponse
    {
        return response()->json(['success' => false, 'message' => $message], $status);
    }
}
