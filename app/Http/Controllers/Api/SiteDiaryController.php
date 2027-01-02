<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Api\Concerns\ZenaContractResponseTrait;
use App\Models\SiteDiary;
use App\Services\ZenaAuditLogger;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

class SiteDiaryController extends BaseApiController
{
    use ZenaContractResponseTrait;

    /** @var list<string> */
    private const RESPONSE_FIELDS = [
        'id',
        'tenant_id',
        'project_id',
        'diary_number',
        'diary_date',
        'weather',
        'temperature',
        'manpower_count',
        'work_performed',
        'equipment_used',
        'materials_delivered',
        'safety_notes',
        'visitors',
        'delays_issues',
        'status',
        'created_by',
        'approved_by',
        'approved_at',
        'return_reason',
        'returned_by',
        'returned_at',
        'created_at',
        'updated_at',
    ];

    /** What the user reads when a field is refused; the web forms use the same texts. */
    public const MESSAGES = [
        'required' => 'Cần nhập :attribute.',
        'string' => ':Attribute phải là chữ.',
        'integer' => ':Attribute phải là số nguyên.',
        'min' => ':Attribute không được nhỏ hơn :min.',
        'max' => ':Attribute dài tối đa :max ký tự.',
        'date' => ':Attribute không đúng định dạng ngày.',
        'project_id.exists' => 'Không tìm thấy dự án.',
        'diary_date.before_or_equal' => 'Ngày nhật ký không được sau hôm nay.',
    ];

    public const ATTRIBUTES = [
        'project_id' => 'dự án',
        'diary_date' => 'ngày nhật ký',
        'weather' => 'thời tiết',
        'temperature' => 'nhiệt độ',
        'manpower_count' => 'số nhân lực',
        'work_performed' => 'công việc thực hiện',
        'equipment_used' => 'thiết bị sử dụng',
        'materials_delivered' => 'vật tư nhập về',
        'safety_notes' => 'ghi chú an toàn',
        'visitors' => 'khách, đoàn kiểm tra',
        'delays_issues' => 'chậm trễ, sự cố',
    ];

    public function __construct(private ZenaAuditLogger $auditLogger)
    {
    }

    private function tenantId(Request $request): string
    {
        $tenantId = $request->attributes->get('tenant_id')
            ?? app('current_tenant_id')
            ?? Auth::user()?->tenant_id;

        return $tenantId ? (string) $tenantId : '';
    }

    private function scopedQuery(string $tenantId): Builder
    {
        return SiteDiary::query()->forTenant($tenantId);
    }

    /**
     * @return array<string, mixed>
     */
    private function serialize(SiteDiary $siteDiary): array
    {
        return Arr::only($siteDiary->attributesToArray(), self::RESPONSE_FIELDS);
    }

    public function index(Request $request): JsonResponse
    {
        if (!Auth::check()) {
            return $this->unauthorized('Authentication required');
        }

        $tenantId = $this->tenantId($request);
        if ($tenantId === '') {
            return $this->errorResponse('Tenant context missing', 400);
        }

        $this->authorize('viewAny', SiteDiary::class);

        $query = $this->scopedQuery($tenantId);
        // OWN-2026-024 S0.17: the list holds only the records the user may open (VisibleRecordScope, as the web page).
        \App\Support\VisibleRecordScope::listSiteDiaries($query, Auth::user());

        if ($request->filled('project_id')) {
            $query->where('project_id', (string) $request->input('project_id'));
        }

        if ($request->filled('status')) {
            $query->where('status', (string) $request->input('status'));
        }

        if ($request->filled('date_from')) {
            $query->whereDate('diary_date', '>=', (string) $request->input('date_from'));
        }

        if ($request->filled('date_to')) {
            $query->whereDate('diary_date', '<=', (string) $request->input('date_to'));
        }

        $diaries = $query
            ->orderByDesc('diary_date')
            ->orderByDesc('created_at')
            ->get()
            ->map(fn (SiteDiary $siteDiary): array => $this->serialize($siteDiary))
            ->values();

        return $this->zenaSuccessResponse($diaries, 'Site diaries retrieved successfully');
    }

    public function show(Request $request, string $id): JsonResponse
    {
        if (!Auth::check()) {
            return $this->unauthorized('Authentication required');
        }

        $tenantId = $this->tenantId($request);
        if ($tenantId === '') {
            return $this->errorResponse('Tenant context missing', 400);
        }

        $siteDiary = $this->scopedQuery($tenantId)->whereKey($id)->first();

        // OWN-2026-024 S0.13: a record the user may not open is answered exactly like a missing one (VisibleRecordScope).
        if (!$siteDiary instanceof SiteDiary || !\App\Support\VisibleRecordScope::siteDiary(Auth::user(), $siteDiary)) {
            return $this->notFound('Không tìm thấy nhật ký.');
        }

        $this->authorize('view', $siteDiary);

        return $this->zenaSuccessResponse(
            $this->serialize($siteDiary),
            'Site diary retrieved successfully'
        );
    }

    public function store(Request $request): JsonResponse
    {
        $user = Auth::user();

        if (!$user) {
            return $this->unauthorized('Authentication required');
        }

        $tenantId = $this->tenantId($request);
        if ($tenantId === '') {
            return $this->errorResponse('Tenant context missing', 400);
        }

        $this->authorize('create', SiteDiary::class);

        $validator = Validator::make($request->all(), [
            'project_id' => [
                'required',
                'string',
                // OWN-2026-024 S0.12: inside the one exists rule, so a project the user may not see fails exactly like a
                // missing one, alongside any other field's error.
                Rule::exists('projects', 'id')->where('tenant_id', $tenantId)
                    ->where(static fn ($q) => $q->whereIn('id', \App\Support\DashboardProjectScope::idsFor($user))),
            ],
            'diary_date' => ['required', 'date', 'before_or_equal:' . now(SiteDiary::SITE_TIMEZONE)->toDateString()],
            'weather' => ['nullable', 'string', 'max:100'],
            'temperature' => ['nullable', 'string', 'max:50'],
            'manpower_count' => ['nullable', 'integer', 'min:0'],
            'work_performed' => ['required', 'string'],
            'equipment_used' => ['nullable', 'string'],
            'materials_delivered' => ['nullable', 'string'],
            'safety_notes' => ['nullable', 'string'],
            'visitors' => ['nullable', 'string'],
            'delays_issues' => ['nullable', 'string'],
        ], self::MESSAGES, self::ATTRIBUTES);

        if ($validator->fails()) {
            return $this->validationError($validator->errors());
        }

        $duplicateExists = SiteDiary::query()
            ->where('project_id', (string) $request->input('project_id'))
            ->whereDate('diary_date', (string) $request->input('diary_date'))
            ->exists();

        if ($duplicateExists) {
            return $this->validationError([
                'diary_date' => ['Dự án này đã có nhật ký cho ngày đã chọn.'],
            ]);
        }

        try {
            $siteDiary = SiteDiary::query()->create([
                'tenant_id' => $tenantId,
                'project_id' => (string) $request->input('project_id'),
                'diary_number' => 'SD-' . Str::upper((string) Str::ulid()),
                'diary_date' => (string) $request->input('diary_date'),
                'weather' => $request->input('weather'),
                'temperature' => $request->input('temperature'),
                'manpower_count' => (int) $request->input('manpower_count', 0),
                'work_performed' => (string) $request->input('work_performed'),
                'equipment_used' => $request->input('equipment_used'),
                'materials_delivered' => $request->input('materials_delivered'),
                'safety_notes' => $request->input('safety_notes'),
                'visitors' => $request->input('visitors'),
                'delays_issues' => $request->input('delays_issues'),
                'status' => SiteDiary::STATUS_DRAFT,
                'created_by' => (string) $user->id,
            ]);
        } catch (\Illuminate\Database\QueryException $exception) {
            // Concurrent create raced past the pre-check; the DB unique
            // constraint (project_id, diary_date) is the source of truth.
            if ((string) $exception->getCode() === '23000') {
                return $this->validationError([
                    'diary_date' => ['Dự án này đã có nhật ký cho ngày đã chọn.'],
                ]);
            }

            throw $exception;
        }

        $this->audit($request, 'site_diary.create', $siteDiary, 201);

        return $this->zenaSuccessResponse(
            $this->serialize($siteDiary->fresh() ?? $siteDiary),
            'Site diary created successfully',
            201
        );
    }

    public function update(Request $request, string $id): JsonResponse
    {
        if (!Auth::check()) {
            return $this->unauthorized('Authentication required');
        }

        $tenantId = $this->tenantId($request);
        if ($tenantId === '') {
            return $this->errorResponse('Tenant context missing', 400);
        }

        $siteDiary = $this->scopedQuery($tenantId)->whereKey($id)->first();

        // OWN-2026-024 S0.14: acting on a record follows the rule for opening it (S0.13); a record the user may not see is
        // answered exactly like a missing one and is not changed (VisibleRecordScope).
        if (!$siteDiary instanceof SiteDiary || !\App\Support\VisibleRecordScope::siteDiary(Auth::user(), $siteDiary)) {
            return $this->notFound('Không tìm thấy nhật ký.');
        }

        $this->authorize('update', $siteDiary);

        if ((string) $siteDiary->status !== SiteDiary::STATUS_DRAFT) {
            return $this->validationError([
                'status' => ['Chỉ sửa được nhật ký đang là bản nháp.'],
            ]);
        }

        $validator = Validator::make($request->all(), [
            'weather' => ['nullable', 'string', 'max:100'],
            'temperature' => ['nullable', 'string', 'max:50'],
            'manpower_count' => ['nullable', 'integer', 'min:0'],
            'work_performed' => ['sometimes', 'required', 'string'],
            'equipment_used' => ['nullable', 'string'],
            'materials_delivered' => ['nullable', 'string'],
            'safety_notes' => ['nullable', 'string'],
            'visitors' => ['nullable', 'string'],
            'delays_issues' => ['nullable', 'string'],
        ], self::MESSAGES, self::ATTRIBUTES);

        if ($validator->fails()) {
            return $this->validationError($validator->errors());
        }

        $changes = $request->only([
            'weather',
            'temperature',
            'manpower_count',
            'work_performed',
            'equipment_used',
            'materials_delivered',
            'safety_notes',
            'visitors',
            'delays_issues',
        ]);
        if (array_key_exists('manpower_count', $changes)) {
            $changes['manpower_count'] = (int) $changes['manpower_count']; // the column is not nullable; an empty field means 0
        }
        if (!$this->changeWhile($siteDiary, SiteDiary::STATUS_DRAFT, $changes, (string) Auth::id())) {
            return $this->validationError(['status' => ['Chỉ sửa được nhật ký đang là bản nháp.']]);
        }
        $this->audit($request, 'site_diary.update', $siteDiary, 200);

        return $this->zenaSuccessResponse(
            $this->serialize($siteDiary->fresh() ?? $siteDiary),
            'Site diary updated successfully'
        );
    }

    public function submit(Request $request, string $id): JsonResponse
    {
        if (!Auth::check()) {
            return $this->unauthorized('Authentication required');
        }

        $tenantId = $this->tenantId($request);
        if ($tenantId === '') {
            return $this->errorResponse('Tenant context missing', 400);
        }

        $siteDiary = $this->scopedQuery($tenantId)->whereKey($id)->first();

        // OWN-2026-024 S0.14: acting on a record follows the rule for opening it (S0.13); a record the user may not see is
        // answered exactly like a missing one and is not changed (VisibleRecordScope).
        if (!$siteDiary instanceof SiteDiary || !\App\Support\VisibleRecordScope::siteDiary(Auth::user(), $siteDiary)) {
            return $this->notFound('Không tìm thấy nhật ký.');
        }

        $this->authorize('submit', $siteDiary);

        if ((string) $siteDiary->status !== SiteDiary::STATUS_DRAFT) {
            return $this->validationError([
                'status' => ['Chỉ gửi duyệt được nhật ký đang là bản nháp.'],
            ]);
        }

        $submitted = ['status' => SiteDiary::STATUS_SUBMITTED, 'return_reason' => null, 'returned_by' => null, 'returned_at' => null];
        if (!$this->changeWhile($siteDiary, SiteDiary::STATUS_DRAFT, $submitted)) {
            return $this->validationError(['status' => ['Chỉ gửi duyệt được nhật ký đang là bản nháp.']]);
        }
        $this->audit($request, 'site_diary.submit', $siteDiary, 200);
        app(\App\Services\SiteWorkNotices::class)->diarySubmitted((string) $siteDiary->getKey(), (string) Auth::id());

        return $this->zenaSuccessResponse(
            $this->serialize($siteDiary->fresh() ?? $siteDiary),
            'Site diary submitted successfully'
        );
    }

    public function approve(Request $request, string $id): JsonResponse
    {
        $user = Auth::user();

        if (!$user) {
            return $this->unauthorized('Authentication required');
        }

        $tenantId = $this->tenantId($request);
        if ($tenantId === '') {
            return $this->errorResponse('Tenant context missing', 400);
        }

        $siteDiary = $this->scopedQuery($tenantId)->whereKey($id)->first();

        // OWN-2026-024 S0.14: acting on a record follows the rule for opening it (S0.13); a record the user may not see is
        // answered exactly like a missing one and is not changed (VisibleRecordScope).
        if (!$siteDiary instanceof SiteDiary || !\App\Support\VisibleRecordScope::siteDiary(Auth::user(), $siteDiary)) {
            return $this->notFound('Không tìm thấy nhật ký.');
        }

        $this->authorize('approve', $siteDiary);

        if ((string) $siteDiary->status !== SiteDiary::STATUS_SUBMITTED) {
            return $this->validationError([
                'status' => ['Chỉ phê duyệt được nhật ký đã gửi duyệt.'],
            ]);
        }

        $approved = ['status' => SiteDiary::STATUS_APPROVED, 'approved_by' => (string) $user->id, 'approved_at' => now()];
        if (!$this->changeWhile($siteDiary, SiteDiary::STATUS_SUBMITTED, $approved, null, (string) Auth::id())) {
            $this->authorize('approve', $siteDiary->fresh() ?? $siteDiary); // refused if the approver wrote into it meanwhile

            return $this->validationError(['status' => ['Chỉ phê duyệt được nhật ký đã gửi duyệt.']]);
        }
        $this->audit($request, 'site_diary.approve', $siteDiary, 200);
        app(\App\Services\SiteWorkNotices::class)->diaryApproved((string) $siteDiary->getKey(), (string) Auth::id());

        return $this->zenaSuccessResponse(
            $this->serialize($siteDiary->fresh() ?? $siteDiary),
            'Site diary approved successfully'
        );
    }

    /** OWN-2026-024 S0.18 (Owner, 2026-12-19): a reviewer sends a submitted diary back as a draft, saying why. */
    public function return(Request $request, string $id): JsonResponse
    {
        $user = Auth::user();

        if (!$user) {
            return $this->unauthorized('Authentication required');
        }

        $tenantId = $this->tenantId($request);
        if ($tenantId === '') {
            return $this->errorResponse('Tenant context missing', 400);
        }

        $siteDiary = $this->scopedQuery($tenantId)->whereKey($id)->first();

        // As S0.14: a diary the user may not see is answered exactly like a missing one and is not changed.
        if (!$siteDiary instanceof SiteDiary || !\App\Support\VisibleRecordScope::siteDiary($user, $siteDiary)) {
            return $this->notFound('Không tìm thấy nhật ký.');
        }

        $this->authorize('return', $siteDiary);

        $reason = $request->input('reason');
        $reason = is_string($reason) ? trim($reason) : $reason;
        $validator = Validator::make(['reason' => $reason], ['reason' => ['required', 'string', 'max:2000']], [
            'reason.required' => 'Cần ghi lý do trả lại.',
            'reason.string' => 'Lý do trả lại phải là chữ.',
            'reason.max' => 'Lý do trả lại dài tối đa 2000 ký tự.',
        ]);
        if ($validator->fails()) {
            return $this->validationError($validator->errors());
        }

        $returned = ['status' => SiteDiary::STATUS_DRAFT, 'return_reason' => $reason, 'returned_by' => (string) Auth::id(), 'returned_at' => now()];
        if (!$this->changeWhile($siteDiary, SiteDiary::STATUS_SUBMITTED, $returned)) {
            return $this->validationError(['status' => ['Chỉ trả lại được nhật ký đã gửi duyệt.']]);
        }
        $this->audit($request, 'site_diary.return', $siteDiary, 200, ['return_reason' => $reason]);
        app(\App\Services\SiteWorkNotices::class)->diaryReturned((string) $siteDiary->getKey(), (string) Auth::id());

        return $this->zenaSuccessResponse(
            $this->serialize($siteDiary->fresh() ?? $siteDiary),
            'Site diary returned successfully'
        );
    }

    /**
     * Writes $changes only while the row still has $status, under a row lock: an edit can never land on a diary that was
     * approved a moment earlier, and two reviewers cannot both decide.
     *
     * $editor, given when the content changes, is remembered as one of its writers (who may not approve it) only if something
     * really changed. $approver, given when approving, must still have written none of the locked row.
     *
     * @param array<string, mixed> $changes
     */
    private function changeWhile(SiteDiary $siteDiary, string $status, array $changes, ?string $editor = null, ?string $approver = null): bool
    {
        return DB::transaction(static function () use ($siteDiary, $status, $changes, $editor, $approver): bool {
            $query = SiteDiary::query()->whereKey($siteDiary->getKey());
            $query->lockForUpdate();
            $locked = $query->first();
            if (!$locked instanceof SiteDiary || (string) $locked->getAttribute('status') !== $status) {
                return false;
            }

            if ($approver !== null && $locked->wasWrittenBy($approver)) {
                return false;
            }
            $locked->fill($changes);
            if ($editor !== null && $locked->isDirty() && !$locked->wasWrittenBy($editor)) {
                $locked->setAttribute('edited_by', [...(array) $locked->getAttribute('edited_by'), $editor]);
            }

            return $locked->save();
        });
    }

    /** @param array<string, mixed> $meta */
    private function audit(Request $request, string $action, SiteDiary $siteDiary, int $status, array $meta = []): void
    {
        $this->auditLogger->log($request, $action, 'site_diary', (string) $siteDiary->getKey(), $status, (string) $siteDiary->getAttribute('project_id'), (string) $siteDiary->getAttribute('tenant_id'), null, $meta === [] ? null : $meta);
    }
}
