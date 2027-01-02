<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Api\Concerns\ZenaContractResponseTrait;
use App\Models\Boq;
use App\Models\BoqLineItem;
use App\Models\Contract;
use App\Models\EventRecord;
use App\Models\Opportunity;
use App\Models\Project;
use App\Models\Quote;
use App\Models\QuoteLineItem;
use App\Services\Crm\OpportunityServiceLineClassificationService;
use App\Services\Crm\OpportunityStageTransitionService;
use App\Services\ZenaBoqIntegrationService;
use App\Support\ProjectPmAssignment;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Opportunity — pipeline sale 14 stage (spec crm-zena).
 * WON + convert = điểm nối phễu sale → vận hành dự án.
 */
class OpportunityController extends BaseApiController
{
    use ZenaContractResponseTrait;

    /** @var list<string> */
    private const RESPONSE_FIELDS = [
        'id',
        'tenant_id',
        'account_id',
        'opportunity_name',
        'service_category',
        'service_scope_summary',
        'pipeline_stage',
        'forecast_category',
        'estimated_fee',
        'estimated_project_value',
        'probability',
        'expected_close_date',
        'sales_owner_id',
        'technical_owner_id',
        'priority',
        'lost_reason',
        'converted_project_id',
        'created_by',
        'external_boq_project_code',
        'external_quote_id',
        'external_quote_snapshot',
        'external_quote_synced_at',
        'created_at',
        'updated_at',
    ];

    private function tenantId(Request $request): string
    {
        $tenantId = $request->attributes->get('tenant_id')
            ?? app('current_tenant_id')
            ?? Auth::user()?->tenant_id;

        return $tenantId ? (string) $tenantId : '';
    }

    private function scopedQuery(string $tenantId): Builder
    {
        return Opportunity::query()->forTenant($tenantId);
    }

    /**
     * @return array<string, mixed>
     */
    private function serialize(Opportunity $opportunity): array
    {
        return Arr::only($opportunity->attributesToArray(), self::RESPONSE_FIELDS);
    }

    private function recordEvent(Opportunity $opportunity, string $eventKey, array $payload): void
    {
        EventRecord::query()->create([
            'tenant_id' => (string) $opportunity->tenant_id,
            'project_id' => $opportunity->converted_project_id,
            'aggregate_type' => 'opportunity',
            'aggregate_id' => (string) $opportunity->id,
            'event_key' => $eventKey,
            'actor_user_id' => Auth::id() ? (string) Auth::id() : null,
            'payload' => $payload,
            'occurred_at' => now(),
        ]);
    }

    private function rules(string $tenantId): array
    {
        return [
            'account_id' => [
                'required',
                'string',
                Rule::exists('accounts', 'id')->where('tenant_id', $tenantId),
            ],
            'opportunity_name' => ['required', 'string', 'max:255'],
            'service_category' => ['nullable', Rule::in(Opportunity::VALID_SERVICE_CATEGORIES)],
            'service_scope_summary' => ['nullable', 'string', 'max:5000'],
            'forecast_category' => ['nullable', Rule::in(Opportunity::VALID_FORECAST_CATEGORIES)],
            'estimated_fee' => ['nullable', 'numeric', 'min:0'],
            'estimated_project_value' => ['nullable', 'numeric', 'min:0'],
            'probability' => ['nullable', 'integer', 'min:0', 'max:100'],
            'expected_close_date' => ['nullable', 'date'],
            'sales_owner_id' => [
                'nullable',
                'string',
                Rule::exists('users', 'id')->where('tenant_id', $tenantId),
            ],
            'technical_owner_id' => [
                'nullable',
                'string',
                Rule::exists('users', 'id')->where('tenant_id', $tenantId),
            ],
            'priority' => ['nullable', Rule::in(Opportunity::VALID_PRIORITIES)],
        ];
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

        $this->authorize('viewAny', Opportunity::class);

        $query = $this->scopedQuery($tenantId);

        if ($request->filled('pipeline_stage')) {
            $query->where('pipeline_stage', (string) $request->input('pipeline_stage'));
        }

        if ($request->filled('account_id')) {
            $query->where('account_id', (string) $request->input('account_id'));
        }

        if ($request->filled('sales_owner_id')) {
            $query->where('sales_owner_id', (string) $request->input('sales_owner_id'));
        }

        $opportunities = $query
            ->orderByDesc('updated_at')
            ->get()
            ->map(fn (Opportunity $opportunity): array => $this->serialize($opportunity))
            ->values();

        return $this->zenaSuccessResponse($opportunities, 'Opportunities retrieved successfully');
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

        $opportunity = $this->scopedQuery($tenantId)->whereKey($id)->first();

        if (!$opportunity instanceof Opportunity) {
            return $this->notFound('Opportunity not found');
        }

        $this->authorize('view', $opportunity);

        return $this->zenaSuccessResponse(
            $this->serialize($opportunity),
            'Opportunity retrieved successfully'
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

        $this->authorize('create', Opportunity::class);

        $validator = Validator::make($request->all(), $this->rules($tenantId));

        if ($validator->fails()) {
            return $this->validationError($validator->errors());
        }

        $opportunity = DB::transaction(function () use ($request, $tenantId, $user): Opportunity {
            $legacyCategory = $request->input('service_category');

            $opportunity = Opportunity::query()->create([
                'tenant_id' => $tenantId,
                'account_id' => (string) $request->input('account_id'),
                'opportunity_name' => (string) $request->input('opportunity_name'),
                'service_category' => $legacyCategory,
                'service_scope_summary' => $request->input('service_scope_summary'),
                'pipeline_stage' => Opportunity::STAGE_NEW_LEAD,
                'forecast_category' => (string) $request->input('forecast_category', 'pipeline'),
                'estimated_fee' => $request->input('estimated_fee'),
                'estimated_project_value' => $request->input('estimated_project_value'),
                'probability' => $request->input('probability'),
                'expected_close_date' => $request->input('expected_close_date'),
                'sales_owner_id' => $request->input('sales_owner_id', (string) $user->id),
                'technical_owner_id' => $request->input('technical_owner_id'),
                'priority' => (string) $request->input('priority', 'medium'),
                'created_by' => (string) $user->id,
            ]);

            // GAP-048 §4 — legacy->canonical synchronization, shared mapper,
            // same atomic operation as the Opportunity creation itself.
            $mappedLine = \App\Support\LegacyServiceCategoryMapper::mapToServiceLine($legacyCategory);
            if ($mappedLine !== null) {
                $opportunity->serviceLines()->create([
                    'service_line' => $mappedLine,
                    'provenance' => \App\Support\ServiceLineProvenance::INFERRED,
                    'source' => 'writer:store',
                ]);
            }

            return $opportunity;
        });

        $this->recordEvent($opportunity, 'crm.opportunity.created', [
            'opportunity_name' => $opportunity->opportunity_name,
            'service_category' => $opportunity->service_category,
        ]);

        return $this->zenaSuccessResponse(
            $this->serialize($opportunity->fresh() ?? $opportunity),
            'Opportunity created successfully',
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

        $opportunity = $this->scopedQuery($tenantId)->whereKey($id)->first();

        if (!$opportunity instanceof Opportunity) {
            return $this->notFound('Opportunity not found');
        }

        $this->authorize('update', $opportunity);

        if ($opportunity->isTerminal()) {
            return $this->validationError([
                'pipeline_stage' => ['Won/lost/no-bid opportunities can no longer be edited.'],
            ]);
        }

        $rules = $this->rules($tenantId);
        $rules['account_id'] = ['sometimes'] + $rules['account_id'];
        $rules['opportunity_name'] = ['sometimes', 'required', 'string', 'max:255'];

        $validator = Validator::make($request->all(), $rules);

        if ($validator->fails()) {
            return $this->validationError($validator->errors());
        }

        $opportunityId = $opportunity->id;
        $categoryChanging = $request->has('service_category');
        $incomingCategory = $request->input('service_category');

        $opportunity = DB::transaction(function () use ($opportunityId, $request, $categoryChanging, $incomingCategory): Opportunity {
            // Canonical lock order: Opportunity row first (GAP-048 §19).
            /** @var Opportunity $locked */
            $locked = Opportunity::query()
                ->whereKey($opportunityId)
                ->lockForUpdate()
                ->firstOrFail();

            $locked->fill($request->only([
                'account_id', 'opportunity_name', 'service_category', 'service_scope_summary',
                'forecast_category', 'estimated_fee', 'estimated_project_value', 'probability',
                'expected_close_date', 'sales_owner_id', 'technical_owner_id', 'priority',
            ]));
            $locked->save();

            if ($categoryChanging) {
                // GAP-048 §4 rule C — mapper-owned INFERRED reconciliation
                // only. A CONFIRMED row is structurally never selected by
                // the `provenance = INFERRED` filter below, so rule §4.2
                // ("CONFIRMED is never overwritten/demoted/deleted by the
                // legacy mapper") holds by construction.
                $mappedLine = \App\Support\LegacyServiceCategoryMapper::mapToServiceLine($incomingCategory);

                // GAP-048 §19/CONCURRENCY-3 — test-only failure-injection
                // seam, inert unless the exact env var below is set to '1'
                // (never true outside the CONCURRENCY-3 test/console
                // command). Proves the scalar mutation above rolls back
                // together with a failed canonical-reconciliation step,
                // inside the SAME transaction — no partially-applied state.
                if (($_SERVER['GAP048_SIMULATE_MAPPER_FAILURE'] ?? getenv('GAP048_SIMULATE_MAPPER_FAILURE')) === '1') {
                    throw new \RuntimeException('GAP-048 CONCURRENCY-3: simulated mapper reconciliation failure.');
                }

                $mapperOwnedRows = \App\Models\OpportunityServiceLine::query()
                    ->where('opportunity_id', $locked->id)
                    ->where('provenance', \App\Support\ServiceLineProvenance::INFERRED)
                    ->get();

                foreach ($mapperOwnedRows as $row) {
                    if ($row->service_line !== $mappedLine) {
                        $row->delete();
                    }
                }

                if ($mappedLine !== null) {
                    $exists = \App\Models\OpportunityServiceLine::query()
                        ->where('opportunity_id', $locked->id)
                        ->where('service_line', $mappedLine)
                        ->exists();

                    if (!$exists) {
                        $locked->serviceLines()->create([
                            'service_line' => $mappedLine,
                            'provenance' => \App\Support\ServiceLineProvenance::INFERRED,
                            'source' => 'writer:update',
                        ]);
                    }
                }
            }

            return $locked;
        });

        return $this->zenaSuccessResponse(
            $this->serialize($opportunity->fresh() ?? $opportunity),
            'Opportunity updated successfully'
        );
    }

    /**
     * GAP-048 §3/§5 — explicit "Confirm classification" write. The desired
     * canonical Service-Line set is submitted whole; the atomic
     * reconciliation service handles CONFIRMED promotion, mapper-owned
     * INFERRED removal, the lifecycle invariant, and the audit trail.
     */
    public function updateServiceLines(Request $request, string $id, OpportunityServiceLineClassificationService $service): JsonResponse
    {
        /** @var \App\Models\User|null $user */
        $user = Auth::user();
        if (!$user) {
            return $this->unauthorized('Authentication required');
        }

        $tenantId = $this->tenantId($request);
        if ($tenantId === '') {
            return $this->errorResponse('Tenant context missing', 400);
        }

        $opportunity = $this->scopedQuery($tenantId)->whereKey($id)->first();
        if (!$opportunity instanceof Opportunity) {
            return $this->notFound('Opportunity not found');
        }

        $this->authorize('update', $opportunity);

        $validator = Validator::make($request->all(), [
            'service_lines' => ['present', 'array'],
            'service_lines.*' => [Rule::in(\App\Support\ServiceLine::VALUES)],
        ]);
        if ($validator->fails()) {
            return $this->validationError($validator->errors());
        }

        try {
            $opportunity = $service->reconcile($user, $opportunity, $request->input('service_lines', []));
        } catch (ValidationException $exception) {
            return $this->validationError($exception->errors());
        }

        return $this->zenaSuccessResponse($this->serialize($opportunity), 'Service-Line classification updated successfully');
    }

    public function updateStage(Request $request, string $id): JsonResponse
    {
        if (!Auth::check()) {
            return $this->unauthorized('Authentication required');
        }

        $tenantId = $this->tenantId($request);
        if ($tenantId === '') {
            return $this->errorResponse('Tenant context missing', 400);
        }

        $opportunity = $this->scopedQuery($tenantId)->whereKey($id)->first();

        if (!$opportunity instanceof Opportunity) {
            return $this->notFound('Opportunity not found');
        }

        $this->authorize('update', $opportunity);

        $validator = Validator::make($request->all(), [
            'pipeline_stage' => ['required', 'string'],
            'lost_reason' => ['nullable', 'string', 'max:500'],
        ]);

        if ($validator->fails()) {
            return $this->validationError($validator->errors());
        }

        try {
            $opportunity = app(OpportunityStageTransitionService::class)->transition(
                $request->user(),
                $opportunity,
                (string) $request->input('pipeline_stage'),
                $request->input('lost_reason')
            );
        } catch (ValidationException $exception) {
            return $this->validationError($exception->errors());
        }

        return $this->zenaSuccessResponse(
            $this->serialize($opportunity),
            'Opportunity stage updated successfully'
        );
    }

    /**
     * WON → tạo Project (nối phễu sale sang vận hành).
     */
    /**
     * GAP-048 §12/§19 — defense-in-depth classification gate, Opportunity
     * row locked first (canonical lock order), re-checked under lock
     * inside this same transaction.
     *
     * @throws ValidationException if the Opportunity has zero CONFIRMED canonical Service Lines
     */
    private function convertOpportunityToProjectLocked(Opportunity $opportunity, Request $request, \App\Models\User $user, string $tenantId): Project
    {
        $project = DB::transaction(function () use ($opportunity, $request, $user, $tenantId): ?Project {
            /** @var Opportunity $locked */
            $locked = Opportunity::query()->whereKey($opportunity->id)->lockForUpdate()->firstOrFail();
            if (!$locked->hasConfirmedServiceLine()) {
                // Gate rejection: no mutation has happened yet, so letting
                // this transaction commit as a no-op is harmless — the
                // throw below (outside the closure) is what the caller
                // actually observes.
                return null;
            }

            $project = Project::query()->create([
                'tenant_id' => $tenantId,
                'name' => (string) $request->input('project_name', $opportunity->opportunity_name),
                'code' => 'PRJ-' . Str::upper(Str::random(8)),
                'description' => $opportunity->service_scope_summary,
                'status' => 'planning',
                'progress' => 0,
                'budget_total' => $opportunity->estimated_project_value ?? ($opportunity->estimated_fee ?? 0),
                'start_date' => $request->input('start_date'),
                'end_date' => $request->input('end_date'),
                'pm_id' => $this->firstPmId($locked, $user, $tenantId),
                'created_by' => (string) $user->id,
            ]);

            // OWN-2026-024 F-2: naming the first PM at conversion is an auditable appointment (same transaction as the project).
            $this->auditFirstPm($user, $project, 'crm.opportunity.convert');
            \App\Support\ProjectAudit::created((string) $user->id, $project, 'crm.opportunity.convert');

            $locked->converted_project_id = (string) $project->id;
            $locked->save();

            return $project;
        });

        if ($project === null) {
            throw ValidationException::withMessages([
                'service_line' => ['At least one confirmed Service Line is required before converting to a project.'],
            ]);
        }

        return $project;
    }

    /**
     * OWN-2026-024 F-2, Owner decision Option B (2026-12-04): the first PM named by a conversion. The candidate is unchanged
     * (technical owner, else sales owner), but it becomes PM only if it resolves to a user of this tenant whose STORED id is
     * exactly the candidate (F-3 rule: MySQL's case-insensitive collation also matches a case-changed copy, so the found id is
     * compared, never the raw input) and that user is not the converting user (O-16a covers conversion). Otherwise the project
     * is created without a PM and no PM audit is written; the conversion itself still succeeds. The converter may still be
     * appointed later by another authorised user through ProjectPmAssignment. Grants nothing.
     */
    private function firstPmId(Opportunity $opportunity, \Illuminate\Contracts\Auth\Authenticatable $user, string $tenantId): ?string
    {
        $candidate = $opportunity->technical_owner_id ?? $opportunity->sales_owner_id;
        if ($candidate === null || $candidate === '') {
            return null;
        }

        $found = \App\Models\User::query()->whereKey((string) $candidate)->where('tenant_id', $tenantId)->first(['id']);
        $foundId = $found === null ? null : (string) $found->getKey();

        return $foundId === (string) $candidate && $foundId !== (string) $user->getAuthIdentifier() ? $foundId : null;
    }

    /**
     * OWN-2026-024 F-2: record the PM named at conversion as `project.manager.changed` (before null, after the PM id), like
     * ProjectService::createProject does for 'project.create'. Call inside the conversion transaction. The PM itself comes from
     * firstPmId(), so a withheld self-appointment (no PM) writes no row.
     */
    private function auditFirstPm(\Illuminate\Contracts\Auth\Authenticatable $user, Project $project, string $source): void
    {
        $pmId = $project->getAttribute('pm_id');
        if ($pmId !== null && $pmId !== '') {
            ProjectPmAssignment::audit($user, $project, null, (string) $pmId, $source);
        }
    }

    public function convert(Request $request, string $id): JsonResponse
    {
        /** @var \App\Models\User|null $user */
        $user = Auth::user();

        if (!$user) {
            return $this->unauthorized('Authentication required');
        }

        $tenantId = $this->tenantId($request);
        if ($tenantId === '') {
            return $this->errorResponse('Tenant context missing', 400);
        }

        $opportunity = $this->scopedQuery($tenantId)->whereKey($id)->first();

        if (!$opportunity instanceof Opportunity) {
            return $this->notFound('Opportunity not found');
        }

        $this->authorize('convert', $opportunity);

        if ((string) $opportunity->pipeline_stage !== Opportunity::STAGE_WON) {
            return $this->validationError([
                'pipeline_stage' => ['Only won opportunities can be converted to a project.'],
            ]);
        }

        if ($opportunity->converted_project_id) {
            return $this->validationError([
                'converted_project_id' => ['Opportunity has already been converted.'],
            ]);
        }

        $validator = Validator::make($request->all(), [
            'project_name' => ['nullable', 'string', 'max:255'],
            'start_date' => ['nullable', 'date'],
            'end_date' => ['nullable', 'date', 'after_or_equal:start_date'],
        ]);

        if ($validator->fails()) {
            return $this->validationError($validator->errors());
        }

        try {
            $project = $this->convertOpportunityToProjectLocked($opportunity, $request, $user, $tenantId);
        } catch (ValidationException $exception) {
            return $this->validationError($exception->errors());
        }

        $this->recordEvent($opportunity, 'crm.opportunity.converted', [
            'project_id' => (string) $project->id,
            'project_name' => (string) $project->name,
        ]);

        return $this->zenaSuccessResponse(
            [
                'opportunity' => $this->serialize($opportunity->fresh() ?? $opportunity),
                'project' => [
                    'id' => (string) $project->id,
                    'name' => (string) $project->name,
                    'code' => (string) $project->code,
                ],
            ],
            'Opportunity converted to project successfully',
            201
        );
    }

    public function createContract(Request $request, string $id): JsonResponse
    {
        $user = Auth::user();

        if (!$user) {
            return $this->unauthorized('Authentication required');
        }

        $tenantId = $this->tenantId($request);
        if ($tenantId === '') {
            return $this->errorResponse('Tenant context missing', 400);
        }

        $opportunity = $this->scopedQuery($tenantId)->whereKey($id)->first();

        if (!$opportunity instanceof Opportunity) {
            return $this->notFound('Opportunity not found');
        }

        $existingContract = Contract::query()
            ->where('tenant_id', $tenantId)
            ->where('source_opportunity_id', $opportunity->id)
            ->first();

        if ($existingContract instanceof Contract) {
            return $this->zenaSuccessResponse(
                [
                    'contract_id' => (string) $existingContract->id,
                    'project_id' => (string) $existingContract->project_id,
                ],
                'A contract already exists for this opportunity'
            );
        }

        if ((string) $opportunity->pipeline_stage !== Opportunity::STAGE_WON) {
            return $this->validationError([
                'pipeline_stage' => ['Only won opportunities can generate a contract.'],
            ]);
        }

        $snapshot = $opportunity->external_quote_snapshot ?? [];
        $nativeQuote = Quote::query()
            ->where('opportunity_id', (string) $opportunity->id)
            ->where('tenant_id', $tenantId)
            ->where('status', Quote::STATUS_ACCEPTED)
            ->first();

        $hasExternalAccepted = ($snapshot['status'] ?? null) === 'ACCEPTED';
        $hasNativeAccepted = $nativeQuote instanceof Quote;

        if (!$hasNativeAccepted && !$hasExternalAccepted) {
            return $this->validationError([
                'quote' => ['Either a native accepted quote or an accepted external quote is required to generate a contract.'],
            ]);
        }

        // GAP-048 §12/§13/§19 (Gate-3 correction) — independent
        // createContract() gate: the one point where native-accepted and
        // external-accepted Quote paths converge (§13). ONE continuous
        // transaction holds the authoritative Opportunity row lock
        // (canonical lock order: Opportunity row FIRST) from the re-read
        // and CONFIRMED gate re-check, through the Project/Contract/BOQ
        // mutation and the audit EventRecord write(s), to commit — never
        // making the authoritative decision or mutation from the stale
        // pre-lock `$opportunity` model instance loaded above. A prior
        // implementation split this into 3 separate transactions (gate
        // check / Project creation / Contract creation), releasing the row
        // lock between the gate re-check and the mutation; that is the
        // exact defect this single transaction closes. `contract.create`
        // authorization is checked AFTER the gate re-check (preserving the
        // pre-existing response-ordering contract: a missing classification
        // is reported as 422 even for an actor who also lacks
        // `contract.create`) but still INSIDE the same transaction, so an
        // authorization failure rolls back any Project mutation already
        // made in this same request instead of leaving a partially-applied
        // state.
        // The classification gate returns null (no mutation attempted, so
        // letting the transaction commit as a no-op is harmless) rather
        // than throwing, so the outer scope decides the HTTP response —
        // mirroring the same established pattern already used by
        // convertOpportunityToProjectLocked() above, and avoiding a
        // cross-closure exception boundary PHPStan's flow analysis cannot
        // trace back to an enclosing try/catch.
        $contract = DB::transaction(function () use (
            $opportunity,
            $tenantId,
            $user,
            $hasNativeAccepted,
            $nativeQuote,
            $snapshot
        ): ?Contract {
            /** @var Opportunity $locked */
            $locked = Opportunity::query()->whereKey($opportunity->id)->lockForUpdate()->firstOrFail();

            if (!$locked->hasConfirmedServiceLine()) {
                return null;
            }

            $this->authorize('create', Contract::class);

            // OWN-2026-024 S0.52: a hidden (deleted) project takes no new contract; as before, a deleted one is replaced by a new project.
            $projectId = $locked->convertedProject()->exists() ? $locked->converted_project_id : null;
            $project = null;

            if (!$projectId) {
                $this->authorize('convert', $locked);

                $project = Project::query()->create([
                    'tenant_id' => $tenantId,
                    'name' => (string) $locked->opportunity_name,
                    'code' => 'PRJ-' . Str::upper(Str::random(8)),
                    'description' => $locked->service_scope_summary,
                    'status' => 'planning',
                    'progress' => 0,
                    'budget_total' => $locked->estimated_project_value ?? ($locked->estimated_fee ?? 0),
                    'pm_id' => $this->firstPmId($locked, $user, $tenantId),
                    'created_by' => (string) $user->id,
                ]);

                // OWN-2026-024 F-2: same audit as convert(), inside this transaction, so a later failure rolls it back too.
                $this->auditFirstPm($user, $project, 'crm.opportunity.create-contract');
                \App\Support\ProjectAudit::created((string) $user->id, $project, 'crm.opportunity.create-contract');

                $locked->converted_project_id = (string) $project->id;
                $locked->save();

                $projectId = (string) $project->id;

                $this->recordEvent($locked, 'crm.opportunity.converted', [
                    'project_id' => (string) $project->id,
                    'project_name' => (string) $project->name,
                ]);
            }

            $account = $locked->account;
            $clientName = $account?->display_name ?? '';

            $contract = Contract::query()->create([
                'tenant_id' => $tenantId,
                'project_id' => $projectId,
                'source_opportunity_id' => (string) $locked->id,
                'source_quote_id' => $hasNativeAccepted ? (string) $nativeQuote->id : ($locked->external_quote_id ?? null),
                'source_quote_revision' => $hasNativeAccepted ? $nativeQuote->revision_no : ($snapshot['revision'] ?? null),
                'code' => $this->generateContractCode(),
                'title' => 'Hợp đồng dịch vụ - ' . $clientName,
                'client_name' => $clientName,
                'total_value' => $hasNativeAccepted ? (float) ($nativeQuote->total ?: $nativeQuote->subtotal) : (float) ($snapshot['total'] ?? 0),
                'currency' => 'VND',
                'created_by' => (string) $user->id,
            ]);

            // When native quote: create BOQ + copy lines
            if ($hasNativeAccepted) {
                $boq = Boq::query()->create([
                    'tenant_id' => $tenantId,
                    'project_id' => $projectId,
                    'contract_id' => (string) $contract->id,
                    'code' => 'BOQ-' . $contract->code,
                    'name' => $clientName,
                ]);

                $quoteLines = QuoteLineItem::query()
                    ->where('quote_id', (string) $nativeQuote->id)
                    ->where('tenant_id', $tenantId)
                    ->orderBy('sort_order')
                    ->get();

                foreach ($quoteLines as $ql) {
                    BoqLineItem::query()->create([
                        'tenant_id' => $tenantId,
                        'boq_id' => (string) $boq->id,
                        'code' => $ql->code,
                        'name' => $ql->name,
                        'quantity' => $ql->quantity,
                        'unit' => $ql->unit,
                        'unit_price' => $ql->unit_price,
                    ]);
                }
            }

            $this->recordEvent($locked, 'crm.opportunity.contract_created', [
                'contract_id' => (string) $contract->id,
                'project_id' => $projectId,
                'total_value' => (float) $contract->total_value,
            ]);

            return $contract;
        });

        if ($contract === null) {
            return $this->validationError([
                'service_line' => ['At least one confirmed Service Line is required before generating a contract.'],
            ]);
        }

        $projectId = (string) $contract->project_id;

        return $this->zenaSuccessResponse(
            [
                'contract_id' => (string) $contract->id,
                'project_id' => $projectId,
            ],
            'Contract created successfully',
            201
        );
    }

    private function generateContractCode(): string
    {
        for ($attempt = 0; $attempt < 5; $attempt++) {
            $candidate = 'CTR-' . Str::upper(Str::random(8));
            if (!Contract::query()->where('code', $candidate)->exists()) {
                return $candidate;
            }
        }

        return 'CTR-' . Str::upper((string) Str::ulid());
    }

    public function linkExternalBoqProject(Request $request, string $id, ZenaBoqIntegrationService $boqService): JsonResponse
    {
        if (!Auth::check()) {
            return $this->unauthorized('Authentication required');
        }

        $tenantId = $this->tenantId($request);
        if ($tenantId === '') {
            return $this->errorResponse('Tenant context missing', 400);
        }

        if (!$boqService->isTenantAuthorized($tenantId)) {
            return $this->forbidden('This tenant is not authorized for the zena-boq-core integration');
        }

        $opportunity = $this->scopedQuery($tenantId)->whereKey($id)->first();

        if (!$opportunity instanceof Opportunity) {
            return $this->notFound('Opportunity not found');
        }

        $this->authorize('update', $opportunity);

        $validator = Validator::make($request->all(), [
            'external_boq_project_code' => ['required', 'string', 'max:100'],
        ]);

        if ($validator->fails()) {
            return $this->validationError($validator->errors());
        }

        $opportunity->external_boq_project_code = (string) $request->input('external_boq_project_code');
        $opportunity->save();

        return $this->zenaSuccessResponse(
            $this->serialize($opportunity->fresh() ?? $opportunity),
            'Opportunity linked to zena-boq-core project successfully'
        );
    }

    public function syncExternalQuote(Request $request, string $id, ZenaBoqIntegrationService $boqService): JsonResponse
    {
        if (!Auth::check()) {
            return $this->unauthorized('Authentication required');
        }

        $tenantId = $this->tenantId($request);
        if ($tenantId === '') {
            return $this->errorResponse('Tenant context missing', 400);
        }

        if (!$boqService->isTenantAuthorized($tenantId)) {
            return $this->forbidden('This tenant is not authorized for the zena-boq-core integration');
        }

        $opportunity = $this->scopedQuery($tenantId)->whereKey($id)->first();

        if (!$opportunity instanceof Opportunity) {
            return $this->notFound('Opportunity not found');
        }

        $this->authorize('update', $opportunity);

        if (!$opportunity->external_boq_project_code) {
            return $this->validationError([
                'external_boq_project_code' => ['Link this opportunity to a zena-boq-core project before syncing.'],
            ]);
        }

        $quote = $boqService->fetchLatestQuote((string) $opportunity->external_boq_project_code);

        if ($quote !== null) {
            $opportunity->external_quote_id = $quote['id'];
            $opportunity->external_quote_snapshot = [
                'revision' => $quote['revision'],
                'subtotal' => $quote['subtotal'],
                'vat_amount' => $quote['vat_amount'],
                'total' => $quote['total'],
                'status' => $quote['status'],
                'calibration' => $quote['calibration'],
                'issued_at' => $quote['issued_at'],
            ];
            $opportunity->external_quote_synced_at = now();
            $opportunity->save();

            $this->recordEvent($opportunity, 'crm.opportunity.boq_synced', [
                'external_quote_id' => $quote['id'],
                'total' => $quote['total'],
            ]);
        }
        // $quote === null: zena-boq-core unreachable or returned an error. Degrade gracefully —
        // keep whatever was already cached and do not overwrite external_quote_synced_at, so the
        // UI can keep showing "last synced at X" instead of silently going blank. Never a 500 here.

        return $this->zenaSuccessResponse(
            $this->serialize($opportunity->fresh() ?? $opportunity),
            $quote !== null ? 'Quote synced successfully' : 'Could not reach zena-boq-core — showing last synced data'
        );
    }
}
