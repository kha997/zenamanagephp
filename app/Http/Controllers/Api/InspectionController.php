<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Api\BaseApiController as ApiBaseController;
use App\Models\Ncr;
use App\Models\Notification;
use App\Models\Project;
use App\Models\QcInspection;
use App\Models\QcPlan;
use App\Models\Task;
use App\Models\User;
use App\Models\WorkInstanceFieldValue;
use App\Models\WorkInstanceStep;
use App\Services\ZenaAuditLogger;
use App\Support\InspectionAuthority;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\InputBag;

class InspectionController extends ApiBaseController
{
    /** OWN-2026-024 S0.19: Vietnamese answers, shared with the web pages. */
    public const FORBIDDEN = 'Bạn không có quyền thực hiện thao tác này.';

    public const PLAN_NOT_MANAGED = 'Chỉ chọn kế hoạch QC của dự án bạn quản lý.';

    public const PROJECT_NOT_MANAGED = 'Chỉ lập kế hoạch QC cho dự án bạn quản lý.';

    public const INSPECTOR_NOT_ELIGIBLE = 'Người kiểm định phải là quản lý hoặc thành viên của dự án.';

    public const ASSIGNEE_NOT_ELIGIBLE = 'Người xử lý phải là quản lý hoặc thành viên của dự án.';

    public const STATUS_PROHIBITED = 'Trạng thái chỉ đổi qua bước kiểm định và hoàn tất.';

    public const WRONG_INSPECTION_STATUS = 'Phiên kiểm định không ở trạng thái cho phép thao tác này.';

    public const WRONG_NCR_STATUS = 'NCR không ở trạng thái cho phép thao tác này.';

    public const NCR_CLOSED = 'NCR đã đóng, không đổi được người xử lý.';

    public const PLAN_HAS_DEFECTS = 'Phiên kiểm định đã có NCR nên không chuyển sang kế hoạch của dự án khác.';

    /** @var array<string, string> */
    public const MESSAGES = [
        'required' => 'Vui lòng nhập :attribute.',
        'string' => ':attribute không hợp lệ.',
        'max' => ':attribute không được dài quá :max ký tự.',
        'date' => ':attribute không phải là ngày hợp lệ.',
        'after_or_equal' => ':attribute phải từ :date trở đi.',
        'in' => ':attribute không hợp lệ.',
        'array' => ':attribute không hợp lệ.',
    ];

    /** @var array<string, string> */
    public const ATTRIBUTES = [
        'project_id' => 'dự án', 'qc_plan_id' => 'kế hoạch QC', 'title' => 'tiêu đề', 'description' => 'mô tả',
        'inspection_date' => 'ngày kiểm định', 'inspector_id' => 'người kiểm định', 'start_date' => 'ngày bắt đầu',
        'end_date' => 'ngày kết thúc', 'assigned_to' => 'người xử lý', 'severity' => 'mức độ', 'status' => 'trạng thái',
        'findings' => 'phát hiện', 'recommendations' => 'đề xuất',
    ];

    public function __construct(private ZenaAuditLogger $auditLogger)
    {
    }

    private function tenantId(): string
    {
        $tenantId = request()->attributes->get('tenant_id');

        if (!$tenantId && app()->bound('current_tenant_id')) {
            $tenantId = app('current_tenant_id');
        }

        if (!$tenantId) {
            throw new \RuntimeException('Tenant context missing');
        }

        return (string) $tenantId;
    }

    private function inspectionQuery(array $relations = null): Builder
    {
        $relations ??= [
            'qcPlan:id,title,project_id',
            'inspector:id,name',
            'workInstanceStep.workInstance.templateVersion.template',
            'workInstanceStep.values',
        ];

        $query = QcInspection::query()
            ->where('tenant_id', $this->tenantId());
        // S0.19: only an inspection the user may see; any other one is answered like a missing one.
        InspectionAuthority::listInspections($query, Auth::user());

        if (!empty($relations)) {
            $query->with($relations);
        }

        return $query;
    }

    private function inspectionForTenant(string $id, array $relations = null): QcInspection
    {
        return $this->inspectionQuery($relations)
            ->where('id', $id)
            ->firstOrFail();
    }

    private function ncrQuery(QcInspection $inspection): Builder
    {
        return Ncr::query()
            ->with([
                'creator:id,name,email',
                'assignee:id,name,email',
                'inspection:id,qc_plan_id,title,status,inspection_date',
                'capaTasks:id,ncr_id,name,title,status,end_date,assigned_to',
            ])
            ->where('tenant_id', $this->tenantId())
            ->where('inspection_id', (string) $inspection->id)
            ->tap(static fn (Builder $query) => InspectionAuthority::listDefects($query, Auth::user(), $inspection));
    }

    private function ncrForInspection(QcInspection $inspection, string $ncrId): Ncr
    {
        return $this->ncrQuery($inspection)
            ->whereKey($ncrId)
            ->firstOrFail();
    }

    private function qcPlanForTenant(string $planId): ?QcPlan
    {
        return QcPlan::where('id', $planId)
            ->where('tenant_id', $this->tenantId())
            ->first();
    }

    /**
     * Display a listing of inspections.
     */
    public function index(Request $request): JsonResponse
    {
        try {
            $user = Auth::user();

            if (!$user) {
                return $this->unauthorized('Authentication required');
            }

            $query = $this->inspectionQuery();

            if ($request->has('qc_plan_id')) {
                $query->where('qc_plan_id', $request->input('qc_plan_id'));
            }

            if ($request->has('project_id')) {
                $query->whereHas('qcPlan', function ($q) use ($request) {
                    $q->where('project_id', $request->input('project_id'));
                });
            }

            if ($request->has('status')) {
                $query->where('status', $request->input('status'));
            }

            if ($request->has('inspector_id')) {
                $query->where('inspector_id', $request->input('inspector_id'));
            }

            if ($request->has('search')) {
                $search = $request->input('search');
                $query->where(function ($q) use ($search) {
                    $q->where('title', 'like', "%{$search}%")
                      ->orWhere('description', 'like', "%{$search}%");
                });
            }

            $perPage = $request->input('per_page', $this->defaultLimit);
            $perPage = min($perPage, $this->maxLimit);

            $inspections = $query->orderBy('inspection_date', 'desc')->paginate($perPage);
            $inspections->getCollection()->transform(fn (QcInspection $inspection): array => $this->transformInspection($inspection));

            return $this->listSuccessResponse($inspections, 'Inspections retrieved successfully');
        } catch (\Exception $e) {
            return $this->serverError('Failed to retrieve inspections: ' . $e->getMessage());
        }
    }

    /**
     * Store a newly created inspection.
     */
    public function store(Request $request): JsonResponse
    {
        try {
            $user = Auth::user();

            if (!$user) {
                return $this->unauthorized('Authentication required');
            }

            $validator = Validator::make($request->all(), [
                'qc_plan_id' => 'required|string',
                'title' => 'required|string|max:255',
                'description' => 'nullable|string',
                'inspection_date' => 'required|date',
                'inspector_id' => 'required|string',
                'work_instance_step_id' => 'nullable|string',
                'checklist_results' => 'nullable|array',
            ], self::MESSAGES, self::ATTRIBUTES);

            if ($validator->fails()) {
                return $this->validationError($validator->errors());
            }

            // S0.19: a plan of a project the user manages (its manager or the Owner); any other plan, of this company or
            // not, gets the same answer. The inspector takes part in that project.
            $plan = $this->qcPlanForTenant((string) $request->input('qc_plan_id'));
            $project = $plan?->getRelationValue('project');
            if (!$plan || !$project instanceof Project || !InspectionAuthority::managesProject($user, $project)) {
                return $this->validationError(['qc_plan_id' => [self::PLAN_NOT_MANAGED]]);
            }
            if (!InspectionAuthority::eligible($project, $request->input('inspector_id'))) {
                return $this->validationError(['inspector_id' => [self::INSPECTOR_NOT_ELIGIBLE]]);
            }

            $linkedStep = $this->resolveInspectionStepForPlan($plan, $request->input('work_instance_step_id'));
            if ($request->filled('work_instance_step_id') && !$linkedStep) {
                return $this->errorResponse('Inspection checklist instance not available for this QC plan', 422);
            }

            $checklistResults = $request->input('checklist_results');
            if ($linkedStep) {
                $checklistResults = is_array($checklistResults)
                    ? $this->normalizeChecklistResults($linkedStep, $checklistResults)
                    : $this->defaultChecklistResults($linkedStep);
            }

            $inspection = DB::transaction(function () use ($request, $plan, $linkedStep, $checklistResults): QcInspection {
                $inspection = QcInspection::create([
                    'tenant_id' => $this->tenantId(),
                    'qc_plan_id' => $plan->id,
                    'title' => $request->input('title'),
                    'description' => $request->input('description'),
                    'inspection_date' => $request->input('inspection_date'),
                    'inspector_id' => $request->input('inspector_id'),
                    'work_instance_step_id' => $linkedStep?->id,
                    'checklist_results' => $checklistResults,
                    'status' => 'scheduled',
                ]);

                if ($linkedStep && is_array($checklistResults) && $checklistResults !== []) {
                    $this->syncChecklistValuesToStep($linkedStep, $checklistResults);
                }

                return $inspection;
            });

            $inspection->load([
                'qcPlan:id,title,project_id',
                'inspector:id,name',
                'workInstanceStep.workInstance.templateVersion.template',
                'workInstanceStep.values',
            ]);

            $this->auditLogger->log(
                $request,
                'zena.inspection.create',
                'inspection',
                (string) $inspection->id,
                201,
                $plan->project_id,
                $this->tenantId()
            );
            app(\App\Services\SiteWorkNotices::class)->inspectionAssigned((string) $inspection->getKey(), (string) Auth::id());

            return $this->successResponse($this->transformInspection($inspection), 'Inspection created successfully', 201);
        } catch (\Exception $e) {
            return $this->serverError('Failed to create inspection: ' . $e->getMessage());
        }
    }

    /**
     * Display the specified inspection.
     */
    public function show(string $id): JsonResponse
    {
        try {
            $user = Auth::user();

            if (!$user) {
                return $this->unauthorized('Authentication required');
            }

            $inspection = $this->inspectionForTenant($id, [
                'qcPlan:id,title,project_id',
                'inspector:id,name',
                'workInstanceStep.workInstance.templateVersion.template',
                'workInstanceStep.values',
            ]);

            return $this->successResponse($this->transformInspection($inspection), 'Inspection retrieved successfully');
        } catch (ModelNotFoundException $e) {
            return $this->notFound('Inspection not found');
        } catch (\Exception $e) {
            return $this->serverError('Failed to retrieve inspection: ' . $e->getMessage());
        }
    }

    /**
     * Update the specified inspection.
     */
    public function update(Request $request, string $id): JsonResponse
    {
        try {
            $user = Auth::user();

            if (!$user) {
                return $this->unauthorized('Authentication required');
            }

            $inspection = $this->inspectionForTenant($id);
            if (!InspectionAuthority::manages($user, $inspection)) {
                return $this->forbidden(self::FORBIDDEN);
            }

            $validator = Validator::make($request->all(), [
                'qc_plan_id' => 'sometimes|string',
                'title' => 'sometimes|string|max:255',
                'description' => 'nullable|string',
                'inspection_date' => 'nullable|date',
                'inspector_id' => 'sometimes|string',
                // S0.19: the status moves only through conduct and complete.
                'status' => 'prohibited',
                'work_instance_step_id' => 'nullable|string',
                'checklist_results' => 'nullable|array',
            ], self::MESSAGES + ['prohibited' => self::STATUS_PROHIBITED], self::ATTRIBUTES);

            if ($validator->fails()) {
                return $this->validationError($validator->errors());
            }

            $data = $request->only([
                'title',
                'description',
                'inspection_date',
                'inspector_id',
            ]);

            $project = InspectionAuthority::project($inspection);
            if ($request->has('qc_plan_id')) {
                $plan = $this->qcPlanForTenant((string) $request->input('qc_plan_id'));
                $project = $plan?->getRelationValue('project');

                if (!$plan || !$project instanceof Project || !InspectionAuthority::managesProject($user, $project)) {
                    return $this->validationError(['qc_plan_id' => [self::PLAN_NOT_MANAGED]]);
                }

                // Review F2: its defects carry the project; an inspection with defects stays in its project.
                $current = InspectionAuthority::project($inspection);
                if ((string) $current?->getKey() !== (string) $project->getKey()
                    && Ncr::query()->where('inspection_id', (string) $inspection->getKey())->exists()) {
                    return $this->validationError(['qc_plan_id' => [self::PLAN_HAS_DEFECTS]]);
                }

                $data['qc_plan_id'] = $plan->id;
            }
            $inspector = $request->input('inspector_id', $inspection->getAttribute('inspector_id'));
            if (($request->has('inspector_id') || $request->has('qc_plan_id')) && !InspectionAuthority::eligible($project, $inspector)) {
                return $this->validationError(['inspector_id' => [self::INSPECTOR_NOT_ELIGIBLE]]);
            }

            if ($request->has('work_instance_step_id')) {
                $plan = $inspection->qcPlan ?? $this->qcPlanForTenant((string) $inspection->qc_plan_id);
                $linkedStep = $plan ? $this->resolveInspectionStepForPlan($plan, $request->input('work_instance_step_id')) : null;

                if ($request->filled('work_instance_step_id') && !$linkedStep) {
                    return $this->errorResponse('Inspection checklist instance not available for this QC plan', 422);
                }

                $data['work_instance_step_id'] = $linkedStep?->id;

                if ($linkedStep && $request->has('checklist_results')) {
                    $data['checklist_results'] = is_array($request->input('checklist_results'))
                        ? $this->normalizeChecklistResults($linkedStep, $request->input('checklist_results', []))
                        : [];
                }
            }

            $inspectorBefore = (string) $inspection->getAttribute('inspector_id');
            $dayBefore = $inspection->getAttribute('inspection_date')?->toDateString();
            $inspection->update(array_filter($data, fn ($value) => $value !== null));

            $inspection->load([
                'qcPlan:id,title,project_id',
                'inspector:id,name',
                'workInstanceStep.workInstance.templateVersion.template',
                'workInstanceStep.values',
            ]);

            $this->auditLogger->log(
                $request,
                'zena.inspection.update',
                'inspection',
                (string) $inspection->id,
                200,
                $inspection->qcPlan?->project_id,
                $this->tenantId()
            );
            // Correcting a finished inspection asks nothing of its inspector.
            if ($inspection->getAttribute('status') !== 'completed') {
                $notices = app(\App\Services\SiteWorkNotices::class);
                if ((string) $inspection->getAttribute('inspector_id') !== $inspectorBefore) {
                    $notices->inspectionAssigned((string) $inspection->getKey(), (string) Auth::id());
                } elseif ($inspection->getAttribute('inspection_date')?->toDateString() !== $dayBefore) {
                    $notices->inspectionRescheduled((string) $inspection->getKey(), (string) Auth::id());
                }
            }

            return $this->successResponse($this->transformInspection($inspection), 'Inspection updated successfully');
        } catch (ModelNotFoundException $e) {
            return $this->notFound('Inspection not found');
        } catch (\Exception $e) {
            return $this->serverError('Failed to update inspection: ' . $e->getMessage());
        }
    }

    /**
     * Remove the specified inspection.
     */
    public function destroy(Request $request, string $id): JsonResponse
    {
        try {
            $user = Auth::user();

            if (!$user) {
                return $this->unauthorized('Authentication required');
            }

            $inspection = $this->inspectionForTenant($id);
            if (!InspectionAuthority::manages($user, $inspection)) {
                return $this->forbidden(self::FORBIDDEN);
            }

            $projectId = $inspection->qcPlan?->project_id;
            $inspection->delete();

            $this->auditLogger->log(
                $request,
                'zena.inspection.delete',
                'inspection',
                (string) $inspection->id,
                200,
                $projectId,
                $this->tenantId()
            );

            return $this->successResponse(null, 'Inspection deleted successfully');
        } catch (ModelNotFoundException $e) {
            return $this->notFound('Inspection not found');
        } catch (\Exception $e) {
            return $this->serverError('Failed to delete inspection: ' . $e->getMessage());
        }
    }

    /**
     * Reschedule an inspection that has not started (S0.19: the project's manager or the Owner).
     */
    public function schedule(Request $request, string $id): JsonResponse
    {
        try {
            $user = Auth::user();

            if (!$user) {
                return $this->unauthorized('Authentication required');
            }

            $inspection = $this->inspectionForTenant($id);
            if (!InspectionAuthority::manages($user, $inspection)) {
                return $this->forbidden(self::FORBIDDEN);
            }

            $validator = Validator::make($request->all(), [
                'inspection_date' => 'required|date',
            ], self::MESSAGES, self::ATTRIBUTES);

            if ($validator->fails()) {
                return $this->validationError($validator->errors());
            }

            $dayBefore = $inspection->getAttribute('inspection_date')?->toDateString();
            // A started or finished inspection is not sent back to "scheduled".
            $changed = $this->changeWhile($inspection, ['scheduled'], fn (QcInspection $locked): array => [
                'inspection_date' => $request->input('inspection_date'),
            ], static fn (QcInspection $locked): bool => InspectionAuthority::manages($user, $locked));
            if ($changed === 'forbidden') {
                return $this->forbidden(self::FORBIDDEN);
            }
            if ($changed !== 'ok') {
                return $this->errorResponse(self::WRONG_INSPECTION_STATUS, 422, ['current_status' => (string) $inspection->fresh()?->getAttribute('status')]);
            }
            $inspection = $inspection->fresh() ?? $inspection;

            $inspection->load([
                'qcPlan:id,title,project_id',
                'inspector:id,name',
                'workInstanceStep.workInstance.templateVersion.template',
                'workInstanceStep.values',
            ]);

            $this->auditLogger->log(
                $request,
                'zena.inspection.schedule',
                'inspection',
                (string) $inspection->id,
                200,
                $inspection->qcPlan?->project_id,
                $this->tenantId()
            );
            if ($inspection->getAttribute('inspection_date')?->toDateString() !== $dayBefore) {
                app(\App\Services\SiteWorkNotices::class)->inspectionRescheduled((string) $inspection->getKey(), (string) Auth::id());
            }

            return $this->successResponse($this->transformInspection($inspection), 'Inspection scheduled successfully');
        } catch (ModelNotFoundException $e) {
            return $this->notFound('Inspection not found');
        } catch (\Exception $e) {
            return $this->serverError('Failed to schedule inspection: ' . $e->getMessage());
        }
    }

    /**
     * Conduct an inspection (S0.19: its inspector or the project's manager; from scheduled or in progress).
     */
    public function conduct(Request $request, string $id): JsonResponse
    {
        return $this->carryOut($request, $id, ['scheduled', 'in_progress'], 'in_progress', 'zena.inspection.conduct', 'Inspection conducted successfully');
    }

    /**
     * Complete an inspection (S0.19: its inspector or the project's manager; only once it is in progress).
     */
    public function complete(Request $request, string $id): JsonResponse
    {
        return $this->carryOut($request, $id, ['in_progress'], 'completed', 'zena.inspection.complete', 'Inspection completed successfully');
    }

    /**
     * @param list<string> $from
     */
    private function carryOut(Request $request, string $id, array $from, string $to, string $action, string $message): JsonResponse
    {
        try {
            $user = Auth::user();

            if (!$user) {
                return $this->unauthorized('Authentication required');
            }

            $inspection = $this->inspectionForTenant($id);
            if (!InspectionAuthority::carriesOut($user, $inspection)) {
                return $this->forbidden(self::FORBIDDEN);
            }

            $validator = Validator::make($request->all(), [
                'findings' => 'nullable|string',
                'recommendations' => 'nullable|string',
                'checklist_results' => 'nullable|array',
                'photos' => 'nullable|array',
            ], self::MESSAGES, self::ATTRIBUTES);

            if ($validator->fails()) {
                return $this->validationError($validator->errors());
            }

            $changed = $this->changeWhile($inspection, $from, function (QcInspection $locked) use ($request, $to): array {
                $checklistResults = $request->input('checklist_results', $locked->checklist_results);
                $step = $locked->workInstanceStep;

                if ($step) {
                    $checklistResults = is_array($request->input('checklist_results'))
                        ? $this->normalizeChecklistResults($step, $request->input('checklist_results'))
                        : $locked->checklist_results;
                }

                if ($step && is_array($checklistResults)) {
                    $this->syncChecklistValuesToStep($step, $checklistResults);
                    $step->update(array_filter([
                        'status' => $to,
                        'started_at' => $step->started_at ?? now(),
                        'completed_at' => $to === 'completed' ? now() : null,
                    ], static fn ($value) => $value !== null));
                }

                // Leaving a field out keeps what was written before.
                return [
                    'status' => $to,
                    'findings' => $request->input('findings', $locked->getAttribute('findings')),
                    'recommendations' => $request->input('recommendations', $locked->getAttribute('recommendations')),
                    'checklist_results' => $checklistResults,
                    'photos' => $request->input('photos', $locked->getAttribute('photos')),
                ];
            }, static fn (QcInspection $locked): bool => InspectionAuthority::carriesOut($user, $locked));
            if ($changed === 'forbidden') {
                return $this->forbidden(self::FORBIDDEN);
            }
            if ($changed !== 'ok') {
                return $this->errorResponse(self::WRONG_INSPECTION_STATUS, 422, ['current_status' => (string) $inspection->fresh()?->getAttribute('status')]);
            }
            $inspection = $inspection->fresh() ?? $inspection;

            $inspection->load([
                'qcPlan:id,title,project_id',
                'inspector:id,name',
                'workInstanceStep.workInstance.templateVersion.template',
                'workInstanceStep.values',
            ]);

            $this->auditLogger->log(
                $request,
                $action,
                'inspection',
                (string) $inspection->getKey(),
                200,
                InspectionAuthority::project($inspection)?->getKey(),
                $this->tenantId()
            );

            return $this->successResponse($this->transformInspection($inspection), $message);
        } catch (ModelNotFoundException $e) {
            return $this->notFound('Inspection not found');
        } catch (\Exception $e) {
            return $this->serverError('Failed to update inspection: ' . $e->getMessage());
        }
    }

    /**
     * Applies the changes only while the inspection, read again under a row lock, is in one of $from and the user may still act
     * on it (S0.19). Answers 'ok', 'status' or 'forbidden'.
     *
     * @param list<string> $from
     * @param callable(QcInspection): array<string, mixed> $changes
     * @param callable(QcInspection): bool $stillAllowed
     */
    private function changeWhile(QcInspection $inspection, array $from, callable $changes, callable $stillAllowed): string
    {
        return DB::transaction(static function () use ($inspection, $from, $changes, $stillAllowed): string {
            $query = QcInspection::query()->whereKey($inspection->getKey());
            $query->lockForUpdate();
            $locked = $query->first();
            if (!$locked instanceof QcInspection) {
                return 'status';
            }
            // Review F3: who may act is read again too (the inspector or the plan may have changed meanwhile).
            $locked->load('qcPlan.project');
            if (!$stillAllowed($locked)) {
                return 'forbidden';
            }
            if (!in_array((string) $locked->getAttribute('status'), $from, true)) {
                return 'status';
            }
            $locked->update($changes($locked));

            return 'ok';
        });
    }

    public function listNcrs(Request $request, string $inspection): JsonResponse
    {
        try {
            if (!Auth::user()) {
                return $this->unauthorized('Authentication required');
            }

            $inspectionModel = $this->inspectionForTenant($inspection, ['qcPlan:id,project_id,title']);
            $query = $this->ncrQuery($inspectionModel);

            if ($request->filled('status')) {
                $query->where('status', $request->input('status'));
            }

            if ($request->filled('severity')) {
                $query->where('severity', $request->input('severity'));
            }

            $perPage = min((int) $request->input('per_page', $this->defaultLimit), $this->maxLimit);
            $ncrs = $query->orderByDesc('created_at')->paginate($perPage);
            $ncrs->getCollection()->transform(fn (Ncr $ncr): array => $this->transformNcr($ncr));

            return $this->listSuccessResponse($ncrs, 'Inspection NCRs retrieved successfully');
        } catch (ModelNotFoundException $e) {
            return $this->notFound('Inspection not found');
        } catch (\Exception $e) {
            return $this->serverError('Failed to retrieve inspection NCRs: ' . $e->getMessage());
        }
    }

    public function storeNcr(Request $request, string $inspection): JsonResponse
    {
        try {
            $user = Auth::user();

            if (!$user) {
                return $this->unauthorized('Authentication required');
            }

            $inspectionModel = $this->inspectionForTenant($inspection, ['qcPlan:id,project_id,title']);
            if (!InspectionAuthority::carriesOut($user, $inspectionModel)) {
                return $this->forbidden(self::FORBIDDEN);
            }

            $validator = Validator::make($request->all(), [
                'title' => 'required|string|max:255',
                'description' => 'required|string',
                'severity' => 'nullable|in:low,medium,high,critical',
                'assigned_to' => 'nullable|string',
                'root_cause' => 'nullable|string',
                'corrective_action' => 'nullable|string',
                'preventive_action' => 'nullable|string',
                'resolution' => 'nullable|string',
            ], self::MESSAGES, self::ATTRIBUTES);

            if ($validator->fails()) {
                return $this->validationError($validator->errors());
            }

            if ($request->filled('assigned_to') && !InspectionAuthority::eligible(InspectionAuthority::project($inspectionModel), $request->input('assigned_to'))) {
                return $this->validationError(['assigned_to' => [self::ASSIGNEE_NOT_ELIGIBLE]]);
            }

            $ncr = Ncr::create([
                'project_id' => (string) $inspectionModel->project_id,
                'tenant_id' => $this->tenantId(),
                'inspection_id' => (string) $inspectionModel->id,
                'ncr_number' => $this->nextNcrNumber($inspectionModel),
                'title' => (string) $request->input('title'),
                'description' => (string) $request->input('description'),
                'status' => 'open',
                'severity' => (string) $request->input('severity', 'medium'),
                'created_by' => (string) $user->id,
                'assigned_to' => $request->input('assigned_to'),
                'root_cause' => $request->input('root_cause'),
                'corrective_action' => $request->input('corrective_action'),
                'preventive_action' => $request->input('preventive_action'),
                'resolution' => $request->input('resolution'),
            ]);

            $ncr->load([
                'creator:id,name,email',
                'assignee:id,name,email',
                'inspection:id,qc_plan_id,title,status,inspection_date',
            ]);

            $this->notifyNcr($ncr, $ncr->getAttribute('assigned_to'), 'ncr_assigned', 'NCR assigned to you: ', 'ncr.assigned', (string) Auth::id());

            $this->auditLogger->log(
                $request,
                'zena.inspection.ncr.create',
                'ncr',
                (string) $ncr->id,
                201,
                (string) $inspectionModel->project_id,
                $this->tenantId()
            );

            return $this->successResponse($this->transformNcr($ncr), 'Inspection NCR created successfully', 201);
        } catch (ModelNotFoundException $e) {
            return $this->notFound('Inspection not found');
        } catch (\Exception $e) {
            return $this->serverError('Failed to create inspection NCR: ' . $e->getMessage());
        }
    }

    public function showNcr(string $inspection, string $ncr): JsonResponse
    {
        try {
            if (!Auth::user()) {
                return $this->unauthorized('Authentication required');
            }

            $inspectionModel = $this->inspectionForTenant($inspection, ['qcPlan:id,project_id,title']);
            $ncrModel = $this->ncrForInspection($inspectionModel, $ncr);

            return $this->successResponse($this->transformNcr($ncrModel), 'Inspection NCR retrieved successfully');
        } catch (ModelNotFoundException $e) {
            return $this->notFound('Inspection NCR not found');
        } catch (\Exception $e) {
            return $this->serverError('Failed to retrieve inspection NCR: ' . $e->getMessage());
        }
    }

    /**
     * GAP-014c: create the CAPA task for an NCR from its task handoff and link it to the NCR.
     */
    public function storeNcrCapaTask(Request $request, string $inspection, string $ncr, TaskController $taskController): JsonResponse
    {
        try {
            if (!Auth::user()) {
                return $this->unauthorized('Authentication required');
            }

            $inspectionModel = $this->inspectionForTenant($inspection, ['qcPlan:id,project_id,title']);
            $ncrModel = $this->ncrForInspection($inspectionModel, $ncr);
            // S0.19: the corrective task is the manager's; the task rule (O-17) then applies as before.
            if (!InspectionAuthority::manages(Auth::user(), $inspectionModel)) {
                return $this->forbidden(self::FORBIDDEN);
            }

            if ($ncrModel->getAttribute('status') === 'closed') {
                return $this->errorResponse('A closed NCR cannot get a new CAPA task', 422, [
                    'current_status' => 'closed',
                ]);
            }

            $payload = $this->transformNcr($ncrModel)['task_handoff']['payload'];

            $taskRequest = Request::create($request->getUri(), 'POST', $payload, $request->cookies->all(), [], $request->server->all());
            $taskRequest->headers->replace($request->headers->all());
            $taskRequest->setJson(new InputBag($payload));
            foreach ($request->attributes->all() as $key => $value) {
                $taskRequest->attributes->set($key, $value);
            }
            $taskRequest->setUserResolver($request->getUserResolver());

            return $taskController->store($taskRequest);
        } catch (ModelNotFoundException $e) {
            return $this->notFound('Inspection NCR not found');
        } catch (\Exception $e) {
            return $this->serverError('Failed to create CAPA task: ' . $e->getMessage());
        }
    }

    public function updateNcrStatus(Request $request, string $inspection, string $ncr): JsonResponse
    {
        try {
            if (!Auth::user()) {
                return $this->unauthorized('Authentication required');
            }

            $inspectionModel = $this->inspectionForTenant($inspection, ['qcPlan:id,project_id,title']);
            $ncrModel = $this->ncrForInspection($inspectionModel, $ncr);

            $validator = Validator::make($request->all(), [
                'status' => 'required|in:open,in_progress,resolved,closed',
                'root_cause' => 'nullable|string',
                'corrective_action' => 'nullable|string',
                'preventive_action' => 'nullable|string',
                'resolution' => 'nullable|string',
            ], self::MESSAGES, self::ATTRIBUTES);

            if ($validator->fails()) {
                return $this->validationError($validator->errors());
            }

            $targetStatus = (string) $request->input('status');
            // S0.19: its assignee moves a defect forward; the project's manager or the Owner closes it.
            $allowed = $targetStatus === 'closed'
                ? InspectionAuthority::manages(Auth::user(), $inspectionModel)
                : InspectionAuthority::updatesDefect(Auth::user(), $ncrModel, $inspectionModel);
            if (!$allowed) {
                return $this->forbidden(self::FORBIDDEN);
            }
            $allowedTransitions = [
                'open' => ['in_progress'],
                'in_progress' => ['resolved'],
                'resolved' => ['closed'],
                'closed' => [],
            ];

            if (!in_array($targetStatus, $allowedTransitions[$ncrModel->status] ?? [], true)) {
                return $this->errorResponse(self::WRONG_NCR_STATUS, 422, [
                    'current_status' => $ncrModel->status,
                    'target_status' => $targetStatus,
                ]);
            }

            $update = [
                'status' => $targetStatus,
                'root_cause' => $request->input('root_cause', $ncrModel->root_cause),
                'corrective_action' => $request->input('corrective_action', $ncrModel->corrective_action),
                'preventive_action' => $request->input('preventive_action', $ncrModel->preventive_action),
                'resolution' => $request->input('resolution', $ncrModel->resolution),
            ];

            if ($targetStatus === 'resolved') {
                $update['resolved_at'] = now();
            }

            if ($targetStatus === 'closed') {
                $update['closed_at'] = now();
            }

            $actor = Auth::user();
            $moved = DB::transaction(static function () use ($ncrModel, $inspectionModel, $actor, $allowedTransitions, $targetStatus, $update): string {
                $query = Ncr::query()->whereKey($ncrModel->getKey());
                $query->lockForUpdate();
                $locked = $query->first();
                if (!$locked instanceof Ncr) {
                    return 'status';
                }
                // Review F3: a defect reassigned meanwhile is no longer the previous assignee's to move.
                if ($targetStatus !== 'closed' && !InspectionAuthority::updatesDefect($actor, $locked, $inspectionModel)) {
                    return 'forbidden';
                }
                if (!in_array($targetStatus, $allowedTransitions[(string) $locked->getAttribute('status')] ?? [], true)) {
                    return 'status';
                }
                $locked->update($update);

                return 'ok';
            });
            if ($moved === 'forbidden') {
                return $this->forbidden(self::FORBIDDEN);
            }
            if ($moved !== 'ok') {
                return $this->errorResponse(self::WRONG_NCR_STATUS, 422, [
                    'current_status' => (string) $ncrModel->fresh()?->getAttribute('status'),
                    'target_status' => $targetStatus,
                ]);
            }
            $ncrModel = $ncrModel->fresh() ?? $ncrModel;

            $actorId = (string) Auth::id();
            if ($targetStatus === 'resolved') {
                $this->notifyNcr($ncrModel, $ncrModel->getAttribute('created_by'), 'ncr_resolved', 'NCR resolved: ', 'ncr.resolved', $actorId);
            } elseif ($targetStatus === 'closed') {
                $this->notifyNcr($ncrModel, $ncrModel->getAttribute('assigned_to'), 'ncr_closed', 'NCR closed: ', 'ncr.closed', $actorId);
            }

            $ncrModel->load([
                'creator:id,name,email',
                'assignee:id,name,email',
                'inspection:id,qc_plan_id,title,status,inspection_date',
            ]);

            $this->auditLogger->log(
                $request,
                'zena.inspection.ncr.status',
                'ncr',
                (string) $ncrModel->id,
                200,
                (string) $inspectionModel->project_id,
                $this->tenantId()
            );

            return $this->successResponse($this->transformNcr($ncrModel), 'Inspection NCR status updated successfully');
        } catch (ModelNotFoundException $e) {
            return $this->notFound('Inspection NCR not found');
        } catch (\Exception $e) {
            return $this->serverError('Failed to update inspection NCR status: ' . $e->getMessage());
        }
    }

    /**
     * S0.19: the project's manager or the Owner names or changes who works on a defect, so none is stuck without one.
     */
    public function updateNcrAssignee(Request $request, string $inspection, string $ncr): JsonResponse
    {
        try {
            $user = Auth::user();
            if (!$user) {
                return $this->unauthorized('Authentication required');
            }

            $inspectionModel = $this->inspectionForTenant($inspection, ['qcPlan:id,project_id,title']);
            $ncrModel = $this->ncrForInspection($inspectionModel, $ncr);
            if (!InspectionAuthority::manages($user, $inspectionModel)) {
                return $this->forbidden(self::FORBIDDEN);
            }

            $validator = Validator::make($request->all(), ['assigned_to' => 'required|string'], self::MESSAGES, self::ATTRIBUTES);
            if ($validator->fails()) {
                return $this->validationError($validator->errors());
            }
            if (!InspectionAuthority::eligible(InspectionAuthority::project($inspectionModel), $request->input('assigned_to'))) {
                return $this->validationError(['assigned_to' => [self::ASSIGNEE_NOT_ELIGIBLE]]);
            }
            $assignee = (string) $request->input('assigned_to');
            $reassigned = DB::transaction(static function () use ($ncrModel, $assignee): bool {
                $query = Ncr::query()->whereKey($ncrModel->getKey());
                $query->lockForUpdate();
                $locked = $query->first();
                if (!$locked instanceof Ncr || (string) $locked->getAttribute('status') === 'closed') {
                    return false;
                }
                $locked->update(['assigned_to' => $assignee]);

                return true;
            });
            if (!$reassigned) {
                return $this->errorResponse(self::NCR_CLOSED, 422, ['current_status' => 'closed']);
            }
            $ncrModel = $ncrModel->fresh() ?? $ncrModel;
            $this->notifyNcr($ncrModel, $ncrModel->getAttribute('assigned_to'), 'ncr_assigned', 'NCR assigned to you: ', 'ncr.assigned', (string) $user->getAuthIdentifier());
            $ncrModel->load(['creator:id,name,email', 'assignee:id,name,email', 'inspection:id,qc_plan_id,title,status,inspection_date']);

            $this->auditLogger->log($request, 'zena.inspection.ncr.assign', 'ncr', (string) $ncrModel->getKey(), 200, (string) InspectionAuthority::project($inspectionModel)?->getKey(), $this->tenantId());

            return $this->successResponse($this->transformNcr($ncrModel), 'Inspection NCR assignee updated successfully');
        } catch (ModelNotFoundException $e) {
            return $this->notFound('Inspection NCR not found');
        } catch (\Exception $e) {
            return $this->serverError('Failed to update inspection NCR assignee: ' . $e->getMessage());
        }
    }

    /**
     * S0.19: a QC plan, for a project the user manages (its manager or the Owner). Nothing created one before.
     */
    public function storePlan(Request $request): JsonResponse
    {
        try {
            $user = Auth::user();
            if (!$user) {
                return $this->unauthorized('Authentication required');
            }

            $validator = Validator::make($request->all(), [
                'project_id' => 'required|string',
                'title' => 'required|string|max:255',
                'description' => 'nullable|string|max:2000',
                'start_date' => 'nullable|date',
                'end_date' => 'nullable|date|after_or_equal:start_date',
            ], self::MESSAGES, self::ATTRIBUTES);
            if ($validator->fails()) {
                return $this->validationError($validator->errors());
            }

            $project = Project::query()->where('tenant_id', $this->tenantId())->whereKey((string) $request->input('project_id'))->first();
            if (!$project instanceof Project || !InspectionAuthority::managesProject($user, $project)) {
                return $this->validationError(['project_id' => [self::PROJECT_NOT_MANAGED]]);
            }

            $plan = QcPlan::query()->create([
                'tenant_id' => $this->tenantId(),
                'project_id' => (string) $project->getKey(),
                'title' => (string) $request->input('title'),
                'description' => $request->input('description'),
                'start_date' => $request->input('start_date'),
                'end_date' => $request->input('end_date'),
                'status' => 'active',
                'created_by' => (string) $user->getAuthIdentifier(),
            ]);

            $this->auditLogger->log($request, 'zena.qc_plan.create', 'qc_plan', (string) $plan->getKey(), 201, (string) $project->getKey(), $this->tenantId());

            return $this->successResponse($plan->only(['id', 'project_id', 'title', 'description', 'start_date', 'end_date', 'status']), 'QC plan created successfully', 201);
        } catch (\Exception $e) {
            return $this->serverError('Failed to create QC plan: ' . $e->getMessage());
        }
    }

    private function resolveInspectionStepForPlan(QcPlan $plan, mixed $stepId): ?WorkInstanceStep
    {
        if (!is_string($stepId) || $stepId === '') {
            return null;
        }

        return WorkInstanceStep::query()
            ->with(['workInstance.templateVersion.template', 'values'])
            ->where('tenant_id', $this->tenantId())
            ->whereKey($stepId)
            ->where('type', 'inspection')
            ->whereHas('workInstance', function (Builder $query) use ($plan): void {
                $query->where('tenant_id', $this->tenantId())
                    ->where('project_id', $plan->project_id);
            })
            ->first();
    }

    /**
     * @param array<int, array<string, mixed>> $checklistResults
     * @return array<int, array<string, mixed>>
     */
    private function normalizeChecklistResults(WorkInstanceStep $step, array $checklistResults): array
    {
        $incomingByItemKey = collect($checklistResults)
            ->filter(fn ($item): bool => is_array($item))
            ->keyBy(function (array $item): string {
                $itemKey = $item['item_key'] ?? null;
                if (is_string($itemKey) && $itemKey !== '') {
                    return $itemKey;
                }

                $fieldKey = $item['field_key'] ?? null;

                return is_string($fieldKey) ? Str::after($fieldKey, 'checklist:') : '';
            });

        return collect($this->defaultChecklistResults($step))
            ->map(function (array $item) use ($incomingByItemKey): array {
                $incoming = $incomingByItemKey->get((string) $item['item_key']);

                if (!is_array($incoming)) {
                    return $item;
                }

                $result = $incoming['result'] ?? $incoming['value'] ?? null;
                if (is_bool($result)) {
                    $result = $result ? 'pass' : 'fail';
                }

                return [
                    'item_key' => $item['item_key'],
                    'field_key' => $item['field_key'],
                    'label' => $item['label'],
                    'required' => $item['required'],
                    'result' => is_scalar($result) ? (string) $result : null,
                    'notes' => is_scalar($incoming['notes'] ?? null) ? (string) $incoming['notes'] : null,
                ];
            })
            ->values()
            ->all();
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function defaultChecklistResults(WorkInstanceStep $step): array
    {
        return collect($step->snapshot_fields_json ?? [])
            ->filter(fn ($field): bool => is_array($field) && str_starts_with((string) ($field['field_key'] ?? ''), 'checklist:'))
            ->map(static function (array $field): array {
                $fieldKey = (string) ($field['field_key'] ?? '');

                return [
                    'item_key' => Str::after($fieldKey, 'checklist:'),
                    'field_key' => $fieldKey,
                    'label' => (string) ($field['label'] ?? $fieldKey),
                    'required' => (bool) ($field['required'] ?? false),
                    'result' => null,
                    'notes' => null,
                ];
            })
            ->values()
            ->all();
    }

    /**
     * @param array<int, array<string, mixed>> $checklistResults
     */
    private function syncChecklistValuesToStep(WorkInstanceStep $step, array $checklistResults): void
    {
        foreach ($checklistResults as $item) {
            if (!is_array($item)) {
                continue;
            }

            $fieldKey = $item['field_key'] ?? null;
            if (!is_string($fieldKey) || !str_starts_with($fieldKey, 'checklist:')) {
                $itemKey = $item['item_key'] ?? null;
                if (!is_string($itemKey) || $itemKey === '') {
                    continue;
                }

                $fieldKey = 'checklist:' . $itemKey;
            }

            WorkInstanceFieldValue::query()->updateOrCreate(
                [
                    'tenant_id' => $this->tenantId(),
                    'work_instance_step_id' => (string) $step->id,
                    'field_key' => $fieldKey,
                ],
                [
                    'value_string' => null,
                    'value_number' => null,
                    'value_date' => null,
                    'value_datetime' => null,
                    'value_json' => [
                        'result' => $item['result'] ?? null,
                        'notes' => $item['notes'] ?? null,
                    ],
                ]
            );
        }
    }

    /**
     * @return array<string, mixed>|null
     */
    private function generatedChecklistPayload(?WorkInstanceStep $step): ?array
    {
        if (!$step) {
            return null;
        }

        $valuesByFieldKey = $step->values->keyBy('field_key');
        $items = collect($this->defaultChecklistResults($step))
            ->map(function (array $item) use ($valuesByFieldKey): array {
                $value = $valuesByFieldKey->get((string) $item['field_key']);
                $current = is_array($value?->value_json) ? $value->value_json : null;

                return [
                    'item_key' => $item['item_key'],
                    'field_key' => $item['field_key'],
                    'label' => $item['label'],
                    'required' => $item['required'],
                    'result' => $current['result'] ?? $value?->value_string,
                    'notes' => $current['notes'] ?? null,
                ];
            })
            ->values()
            ->all();

        return [
            'work_instance_id' => (string) ($step->work_instance_id ?? ''),
            'work_instance_step_id' => (string) $step->id,
            'step_key' => (string) ($step->step_key ?? ''),
            'step_type' => (string) ($step->type ?? ''),
            'template_id' => (string) ($step->workInstance?->templateVersion?->template?->id ?? ''),
            'template_code' => (string) ($step->workInstance?->templateVersion?->template?->code ?? ''),
            'template_name' => (string) ($step->workInstance?->templateVersion?->template?->name ?? ''),
            'template_version_id' => (string) ($step->workInstance?->templateVersion?->id ?? ''),
            'template_semver' => (string) ($step->workInstance?->templateVersion?->semver ?? ''),
            'items' => $items,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function transformInspection(QcInspection $inspection): array
    {
        return array_merge($inspection->toArray(), [
            'generated_checklist' => $this->generatedChecklistPayload($inspection->workInstanceStep),
        ]);
    }

    /**
     * Best-effort in-app NCR notification: a failure is logged and never fails the request.
     */
    private function notifyNcr(Ncr $ncr, mixed $recipientId, string $type, string $titlePrefix, string $eventKey, string $actorId): void
    {
        try {
            if (!$recipientId || (string) $recipientId === $actorId) {
                return;
            }

            Notification::query()->create([
                'tenant_id' => (string) $ncr->getAttribute('tenant_id'),
                'user_id' => (string) $recipientId,
                'type' => $type,
                'priority' => Notification::PRIORITY_NORMAL,
                // notifications.title is VARCHAR(255); the NCR title alone may already be 255 characters.
                'title' => mb_substr($titlePrefix . $ncr->getAttribute('title'), 0, 255),
                'link_url' => ($recipient = User::query()->find((string) $recipientId)) instanceof User ? \App\Services\SiteWorkNotices::linkFor($recipient, $ncr) : null,
                'body' => $ncr->getAttribute('ncr_number'),
                'channel' => Notification::CHANNEL_INAPP,
                'event_key' => $eventKey,
                'project_id' => $ncr->getAttribute('project_id'),
                'data' => [
                    'ncr_id' => (string) $ncr->getKey(),
                    'inspection_id' => (string) $ncr->getAttribute('inspection_id'),
                    'ncr_status' => (string) $ncr->getAttribute('status'),
                ],
            ]);
        } catch (\Throwable $e) {
            Log::error('ncr.notification_failed', [
                'ncr_id' => (string) $ncr->getKey(),
                'error' => $e->getMessage(),
            ]);
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function transformNcr(Ncr $ncr): array
    {
        $projectId = (string) ($ncr->project_id ?? $ncr->inspection?->project_id ?? '');
        // GAP-014c: fit the generated CAPA task fields within the task API limits (name/title 255, description 2000).
        $title = mb_substr(sprintf('CAPA %s %s', (string) $ncr->ncr_number, (string) $ncr->title), 0, 255);

        return [
            'id' => (string) $ncr->id,
            'inspection_id' => (string) $ncr->inspection_id,
            'project_id' => $projectId,
            'ncr_number' => (string) $ncr->ncr_number,
            'title' => (string) $ncr->title,
            'description' => (string) $ncr->description,
            'status' => (string) $ncr->status,
            'severity' => (string) $ncr->severity,
            'root_cause' => $ncr->root_cause,
            'corrective_action' => $ncr->corrective_action,
            'preventive_action' => $ncr->preventive_action,
            'resolution' => $ncr->resolution,
            'resolved_at' => optional($ncr->resolved_at)->toISOString(),
            'closed_at' => optional($ncr->closed_at)->toISOString(),
            'inspection' => [
                'id' => (string) $ncr->inspection?->id,
                'title' => $ncr->inspection?->title,
                'status' => $ncr->inspection?->status,
                'inspection_date' => optional($ncr->inspection?->inspection_date)->toDateString(),
            ],
            'creator' => $ncr->creator ? [
                'id' => (string) $ncr->creator->id,
                'name' => $ncr->creator->name,
                'email' => $ncr->creator->email,
            ] : null,
            'assignee' => $ncr->assignee ? [
                'id' => (string) $ncr->assignee->id,
                'name' => $ncr->assignee->name,
                'email' => $ncr->assignee->email,
            ] : null,
            'task_handoff' => [
                'owner_route' => route('api.zena.tasks.store', [], false),
                'method' => 'POST',
                'payload' => [
                    'project_id' => $projectId,
                    'name' => $title,
                    'title' => $title,
                    'description' => mb_substr(trim(implode("\n\n", array_filter([
                        'Corrective action handoff from inspection-owned NCR.',
                        'NCR: ' . (string) $ncr->ncr_number,
                        'Inspection: ' . (string) ($ncr->inspection?->title ?? ''),
                        (string) $ncr->description,
                        $ncr->corrective_action ? 'Corrective action: ' . $ncr->corrective_action : null,
                        $ncr->preventive_action ? 'Preventive action: ' . $ncr->preventive_action : null,
                    ]))), 0, 2000),
                    'status' => 'pending',
                    'priority' => $this->mapNcrSeverityToTaskPriority((string) $ncr->severity),
                    'tags' => ['inspection-ncr-capa'],
                    'ncr_id' => (string) $ncr->getKey(),
                ],
            ],
            'capa_tasks' => $this->capaTasksFor($ncr)
                ->map(static fn (Task $task): array => [
                    'id' => (string) $task->id,
                    'name' => (string) ($task->title ?? $task->name),
                    'status' => (string) $task->status,
                    'end_date' => $task->end_date?->toDateString(),
                    'assignee_id' => $task->getAttribute('assignee_id') ? (string) $task->getAttribute('assignee_id') : null,
                ])
                ->values()
                ->all(),
            'created_at' => optional($ncr->created_at)->toISOString(),
            'updated_at' => optional($ncr->updated_at)->toISOString(),
        ];
    }

    /**
     * @return EloquentCollection<int, Task>
     */
    private function capaTasksFor(Ncr $ncr): EloquentCollection
    {
        if (!$ncr->relationLoaded('capaTasks')) {
            $ncr->load('capaTasks:id,ncr_id,name,title,status,end_date,assigned_to');
        }

        $tasks = $ncr->getRelation('capaTasks');

        return $tasks instanceof EloquentCollection ? $tasks : new EloquentCollection();
    }

    private function nextNcrNumber(QcInspection $inspection): string
    {
        $prefix = 'NCR-' . Str::upper(Str::substr((string) $inspection->id, -6));
        $sequence = Ncr::query()
            ->where('tenant_id', $this->tenantId())
            ->where('inspection_id', (string) $inspection->id)
            ->count() + 1;

        return sprintf('%s-%03d', $prefix, $sequence);
    }

    private function mapNcrSeverityToTaskPriority(string $severity): string
    {
        return match ($severity) {
            'critical' => 'critical',
            'high' => 'high',
            'low' => 'low',
            default => 'medium',
        };
    }
}
