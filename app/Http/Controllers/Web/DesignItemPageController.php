<?php

declare(strict_types=1);

namespace App\Http\Controllers\Web;

use App\Http\Controllers\Api\DesignItemController as ApiDesignItemController;
use App\Http\Controllers\Controller;
use App\Http\Controllers\Web\Concerns\DelegatesToApiControllers;
use App\Models\DesignItem;
use App\Models\Document;
use App\Models\EventRecord;
use App\Models\Opportunity;
use App\Models\Project;
use App\Models\User;
use App\Services\AiAssistService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\View\View;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Throwable;

class DesignItemPageController extends Controller
{
    use DelegatesToApiControllers;

    /** Nhóm review_status thành cột kanban. */
    private const BOARD_GROUPS = [
        'Nháp' => [DesignItem::STATUS_DRAFT],
        'Đang duyệt nội bộ' => [DesignItem::STATUS_INTERNAL_REVIEW],
        'Đã gửi khách' => [DesignItem::STATUS_SENT_TO_CLIENT],
        'Khách yêu cầu sửa' => [DesignItem::STATUS_REVISION_REQUESTED],
        'Đã duyệt' => [DesignItem::STATUS_APPROVED],
        'Hoàn tất' => [DesignItem::STATUS_FINAL],
    ];

    public function index(Request $request): View
    {
        $this->authorize('viewAny', DesignItem::class);

        $tenantId = (string) Auth::user()?->tenant_id;

        // OWN-2026-024 S0.9: as the Workload rule for design items (S0.6): items of projects the user leads or takes part in,
        // or assigned to the user; the Owner sees all.
        $userId = (string) Auth::id();
        $items = DesignItem::query()
            ->forTenant($tenantId)
            ->where(static fn ($q) => $q->whereIn('project_id', \App\Support\DashboardProjectScope::idsFor(Auth::user()))->orWhere('assigned_to', $userId))
            ->with('project:id,tenant_id,name', 'assignee:id,name')
            ->orderByDesc('updated_at')
            ->get();

        $board = [];
        foreach (self::BOARD_GROUPS as $label => $statuses) {
            $filtered = $items->whereIn('review_status', $statuses)->values();
            $board[$label] = [
                'items' => $filtered,
                'count' => $filtered->count(),
            ];
        }

        return view('design-items.index', ['board' => $board]);
    }

    public function create(): View
    {
        $this->authorize('create', DesignItem::class);

        $tenantId = (string) Auth::user()?->tenant_id;

        // OWN-2026-024 S0.10: only projects the user leads or takes part in; the Owner sees all.
        return view('design-items.create', [
            'projects' => Project::query()->where('tenant_id', $tenantId)->whereIn('id', \App\Support\DashboardProjectScope::idsFor(Auth::user()))->orderBy('name')->get(['id', 'name']),
        ]);
    }

    public function suggestDescription(Request $request, AiAssistService $aiAssistService): JsonResponse
    {
        $tenantId = (string) Auth::user()?->tenant_id;

        $validator = Validator::make($request->all(), [
            'project_id' => [
                'required',
                'string',
                Rule::exists('projects', 'id')->where('tenant_id', $tenantId)->whereNull('deleted_at'), // OWN-2026-024 S0.55
            ],
            'item_type' => ['required', Rule::in(DesignItem::VALID_TYPES)],
        ]);

        if ($validator->fails()) {
            return response()->json(['success' => false, 'message' => 'Dữ liệu không hợp lệ.'], 422);
        }

        $projectId = (string) $request->input('project_id');
        $itemType = (string) $request->input('item_type');

        $opportunity = Opportunity::query()
            ->where('tenant_id', $tenantId)
            ->where('converted_project_id', $projectId)
            ->first();

        // GAP-048 §14 — read ALL CONFIRMED canonical Service Lines, in the
        // stable canonical order (DESIGN, CONSTRUCTION, INSPECTION). If
        // >=1 CONFIRMED line exists, the complete set wins over the legacy
        // scalar (never collapsed to one arbitrary line). Zero CONFIRMED
        // lines (including INFERRED-only) falls back to the nullable
        // legacy scalar exactly as before.
        $confirmedLines = $opportunity
            ? $opportunity->serviceLines()
                ->where('provenance', \App\Support\ServiceLineProvenance::CONFIRMED)
                ->pluck('service_line')
                ->all()
            : [];
        $orderedConfirmed = array_values(array_intersect(\App\Support\ServiceLine::VALUES, $confirmedLines));

        $serviceCategory = count($orderedConfirmed) > 0
            ? implode(', ', $orderedConfirmed)
            : $opportunity?->service_category;

        $suggestion = $aiAssistService->suggestDesignItemDescription($itemType, $serviceCategory);

        if ($suggestion === null) {
            return response()->json([
                'success' => false,
                'message' => 'Không thể tạo gợi ý lúc này.',
            ], 503);
        }

        return response()->json(['success' => true, 'data' => $suggestion]);
    }

    public function store(Request $request, ApiDesignItemController $apiController): RedirectResponse
    {
        $validated = $request->validate([
            'project_id' => ['required', 'string'],
            'work_instance_step_id' => ['nullable', 'string'],
            'name' => ['required', 'string', 'max:255'],
            'item_type' => ['nullable', 'string'],
            'description' => ['nullable', 'string', 'max:2000'],
            'assigned_to' => ['nullable', 'string'],
            'due_to_client_at' => ['nullable', 'date'],
        ]);

        // OWN-2026-024 S0.10: only into a project the user may see.
        if (!\App\Support\DashboardProjectScope::allowsFor(Auth::user(), (string) $validated['project_id'])) {
            return back()->withInput()->with('error', 'Không tìm thấy dự án.');
        }

        try {
            $response = $apiController->store($this->buildApiRequest(
                $request,
                array_filter($validated, fn ($value) => $value !== null && $value !== '')
            ));
        } catch (AuthorizationException) {
            return back()->withInput()->with('error', 'Bạn không có quyền thực hiện thao tác này.');
        } catch (Throwable) {
            return back()->withInput()->with('error', 'Không thể xử lý yêu cầu.');
        }

        if ($response->getStatusCode() >= 200 && $response->getStatusCode() < 300) {
            $itemId = $response->getData(true)['data']['id'] ?? null;

            return redirect()->route('operator.design-items.show', $itemId)->with('success', 'Đã tạo công việc thiết kế');
        }

        return $this->handleErrorResponse($response);
    }

    public function show(string $id): View
    {
        $tenantId = (string) Auth::user()?->tenant_id;

        $item = DesignItem::query()
            ->forTenant($tenantId)
            ->with('project:id,tenant_id,name', 'assignee:id,name', 'revisions.requester:id,name')
            ->findOrFail($id);

        // OWN-2026-024 S0.13: a record the user may not open is answered exactly like a missing one, in HTML and JSON alike
        // (the same ModelNotFoundException findOrFail throws; VisibleRecordScope).
        if (!\App\Support\VisibleRecordScope::designItem(Auth::user(), $item)) {
            throw (new \Illuminate\Database\Eloquent\ModelNotFoundException())->setModel(DesignItem::class, [$id]);
        }

        $this->authorize('view', $item);

        $document = Document::query()
            ->forEntity(Document::ENTITY_TYPE_DESIGN_ITEM, (string) $item->id)
            ->first();

        return view('design-items.show', [
            'item' => $item,
            'versions' => $document ? $document->versions()->with('creator:id,name')->get() : collect(),
            'users' => User::query()->where('tenant_id', $tenantId)->orderBy('name')->get(['id', 'name']),
            'events' => EventRecord::query()
                ->where('tenant_id', $tenantId)
                ->where('aggregate_type', 'design_item')
                ->where('aggregate_id', $id)
                ->with('actor:id,name')
                ->orderByDesc('occurred_at')
                ->limit(20)
                ->get(),
        ]);
    }

    public function block(Request $request, string $id): RedirectResponse
    {
        $request->validate(['blocker_note' => ['required', 'string', 'max:1000']]);

        $tenantId = (string) Auth::user()?->tenant_id;
        $item = DesignItem::query()->forTenant($tenantId)->findOrFail($id);
        // OWN-2026-024 S0.14: an item the user may not see is answered like a missing one and is not changed (VisibleRecordScope).
        if (!\App\Support\VisibleRecordScope::designItem(Auth::user(), $item)) {
            throw (new \Illuminate\Database\Eloquent\ModelNotFoundException())->setModel(DesignItem::class, [$id]);
        }

        $item->forceFill([
            'blocked_at' => now(),
            'blocker_note' => (string) $request->string('blocker_note'),
            'blocked_by' => (string) Auth::id(),
        ])->save();

        return back()->with('success', 'Đã đánh dấu hạng mục thiết kế đang vướng.');
    }

    public function unblock(string $id): RedirectResponse
    {
        $tenantId = (string) Auth::user()?->tenant_id;
        $item = DesignItem::query()->forTenant($tenantId)->findOrFail($id);
        // OWN-2026-024 S0.14: an item the user may not see is answered like a missing one and is not changed (VisibleRecordScope).
        if (!\App\Support\VisibleRecordScope::designItem(Auth::user(), $item)) {
            throw (new \Illuminate\Database\Eloquent\ModelNotFoundException())->setModel(DesignItem::class, [$id]);
        }

        $item->forceFill(['blocked_at' => null, 'blocker_note' => null, 'blocked_by' => null])->save();

        return back()->with('success', 'Đã gỡ trạng thái vướng.');
    }

    public function updateStatus(Request $request, string $id, ApiDesignItemController $apiController): RedirectResponse
    {
        $validated = $request->validate([
            'review_status' => ['required', 'string'],
            'client_feedback_notes' => ['nullable', 'string', 'max:2000'],
            'approval_evidence' => ['nullable', 'string'],
        ]);

        try {
            $response = $apiController->updateStatus(
                $this->buildApiRequest($request, array_filter($validated, fn ($value) => $value !== null && $value !== '')),
                $id
            );
        } catch (AuthorizationException) {
            return back()->with('error', 'Bạn không có quyền thực hiện thao tác này.');
        } catch (Throwable) {
            return back()->with('error', 'Không thể xử lý yêu cầu.');
        }

        return $this->handleMutationResponse($response, url()->previous(), 'Đã cập nhật trạng thái');
    }

    public function uploadDocument(Request $request, string $id, ApiDesignItemController $apiController): RedirectResponse
    {
        $request->validate(['file' => ['required', 'file', 'max:10240']]);

        try {
            $response = $apiController->uploadDocument(
                $this->buildApiRequest($request, ['comment' => $request->input('comment')], ['file' => $request->file('file')]),
                $id
            );
        } catch (AuthorizationException) {
            return back()->with('error', 'Bạn không có quyền thực hiện thao tác này.');
        } catch (Throwable) {
            return back()->with('error', 'Không thể xử lý yêu cầu.');
        }

        return $this->handleMutationResponse($response, url()->previous(), 'Đã tải file lên');
    }
}
