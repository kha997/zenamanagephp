<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Models\Contract;
use App\Models\ContractPayment;
use App\Models\Treasury\TreasuryPaymentRoute;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

class ContractPaymentController extends BaseApiController
{
    private function tenantId(Request $request): string
    {
        $tenantId = $request->attributes->get('tenant_id')
            ?? app('current_tenant_id')
            ?? data_get(Auth::user(), 'tenant_id');

        return $tenantId ? (string) $tenantId : '';
    }

    private function findContractOrFail(string $tenantId, string $contractId): Contract
    {
        /** @var Contract $contract */
        $contract = Contract::query()
            ->where('tenant_id', $tenantId)
            ->whereKey($contractId)
            ->firstOrFail();

        return $contract;
    }

    private function findPaymentOrFail(string $tenantId, string $contractId, string $paymentId): ContractPayment
    {
        /** @var ContractPayment $payment */
        $payment = ContractPayment::query()
            ->where('tenant_id', $tenantId)
            ->where('contract_id', $contractId)
            ->whereKey($paymentId)
            ->firstOrFail();

        return $payment;
    }

    /** Reads the instalment again under a row lock; call inside a transaction. */
    private static function lock(ContractPayment $payment): ContractPayment
    {
        $query = ContractPayment::query();
        $query->lockForUpdate();

        return $query->findOrFail($payment->id);
    }

    public function index(Request $request, string $contract): JsonResponse
    {
        $tenantId = $this->tenantId($request);
        if ($tenantId === '') {
            return $this->errorResponse('Tenant context missing', 400);
        }

        try {
            $this->findContractOrFail($tenantId, $contract);
        } catch (ModelNotFoundException) {
            return $this->notFound('Contract not found');
        }

        $this->authorize('viewAny', ContractPayment::class);

        $perPage = min((int) $request->input('per_page', 15), 100);

        $payments = ContractPayment::query()
            ->where('tenant_id', $tenantId)
            ->where('contract_id', $contract)
            ->orderBy('due_date')
            ->paginate($perPage);

        return $this->successResponse([
            'items' => $payments->items(),
            'pagination' => [
                'page' => $payments->currentPage(),
                'per_page' => $payments->perPage(),
                'total' => $payments->total(),
                'last_page' => $payments->lastPage(),
            ],
        ], 'Contract payments retrieved successfully');
    }

    public function store(Request $request, string $contract): JsonResponse
    {
        $tenantId = $this->tenantId($request);
        if ($tenantId === '') {
            return $this->errorResponse('Tenant context missing', 400);
        }

        try {
            $this->findContractOrFail($tenantId, $contract);
        } catch (ModelNotFoundException) {
            return $this->notFound('Contract not found');
        }

        $this->authorize('create', ContractPayment::class);

        $validator = Validator::make($request->all(), [
            'name' => ['required', 'string', 'max:255'],
            'amount' => ['required', 'numeric', 'min:0'],
            'due_date' => ['nullable', 'date'],
            'status' => ['nullable', Rule::in(ContractPayment::VALID_STATUSES)],
            'paid_at' => ['nullable', 'date'],
            'note' => ['nullable', 'string'],
        ]);

        if ($validator->fails()) {
            return $this->validationError($validator->errors());
        }

        $values = [
            'tenant_id' => $tenantId,
            'contract_id' => $contract,
            'name' => $request->string('name')->value(),
            'amount' => (float) $request->input('amount'),
            'due_date' => $request->input('due_date'),
            'status' => (string) $request->input('status', ContractPayment::STATUS_PLANNED),
            'paid_at' => $request->input('paid_at'),
            'note' => $request->input('note'),
        ];

        try {
            $payment = DB::transaction(static function () use ($contract, $values): ContractPayment {
                Contract::lockForNewRecord($contract);

                return ContractPayment::query()->create($values);
            });
        } catch (ModelNotFoundException) {
            return $this->notFound('Contract not found');
        }

        return $this->successResponse($payment, 'Contract payment created successfully', 201);
    }

    public function update(Request $request, string $contract, string $payment): JsonResponse
    {
        $tenantId = $this->tenantId($request);
        if ($tenantId === '') {
            return $this->errorResponse('Tenant context missing', 400);
        }

        try {
            $this->findContractOrFail($tenantId, $contract);
        } catch (ModelNotFoundException) {
            return $this->notFound('Contract not found');
        }

        try {
            $paymentModel = $this->findPaymentOrFail($tenantId, $contract, $payment);
        } catch (ModelNotFoundException) {
            return $this->notFound('Contract payment not found');
        }

        $this->authorize('update', $paymentModel);

        $validator = Validator::make($request->all(), [
            'name' => ['sometimes', 'required', 'string', 'max:255'],
            'amount' => ['sometimes', 'required', 'numeric', 'min:0'],
            'due_date' => ['nullable', 'date'],
            'status' => ['sometimes', Rule::in(ContractPayment::VALID_STATUSES)],
            'paid_at' => ['nullable', 'date'],
            'note' => ['nullable', 'string'],
        ]);

        if ($validator->fails()) {
            return $this->validationError($validator->errors());
        }

        $changes = $request->only(['name', 'amount', 'due_date', 'status', 'paid_at', 'note']);
        // OWN-2026-024 S0.48: as on the contract page (S0.47), money the treasury follows is not taken back or altered here.
        $updated = DB::transaction(static function () use ($paymentModel, $changes): bool {
            $locked = self::lock($paymentModel);
            $locked->fill($changes);
            if ($locked->isDirty(['status', 'amount', 'paid_at']) && $locked->isFollowedByTreasury()) {
                return false;
            }
            $locked->save();

            return true;
        });
        if (!$updated) {
            return $this->validationError(['payment' => ['Tiền của đợt này đã được truy vết ở Ngân quỹ. Hủy tuyến tiền trước khi đổi trạng thái, số tiền hoặc ngày thu.']]);
        }

        return $this->successResponse($paymentModel->fresh(), 'Contract payment updated successfully');
    }

    public function destroy(Request $request, string $contract, string $payment): JsonResponse
    {
        $tenantId = $this->tenantId($request);
        if ($tenantId === '') {
            return $this->errorResponse('Tenant context missing', 400);
        }

        try {
            $this->findContractOrFail($tenantId, $contract);
        } catch (ModelNotFoundException) {
            return $this->notFound('Contract not found');
        }

        try {
            $paymentModel = $this->findPaymentOrFail($tenantId, $contract, $payment);
        } catch (ModelNotFoundException) {
            return $this->notFound('Contract payment not found');
        }

        $this->authorize('delete', $paymentModel);

        // The treasury keeps its routes, cancelled ones too, and they refer to the instalment (foreign key).
        $deleted = DB::transaction(static function () use ($paymentModel): bool {
            $locked = self::lock($paymentModel);
            if (TreasuryPaymentRoute::query()->where('tenant_id', $locked->tenant_id)->where('linked_contract_payment_id', $locked->id)->exists()) {
                return false;
            }
            $locked->delete();

            return true;
        });
        if (!$deleted) {
            return $this->validationError(['payment' => ['Đợt này đã có tuyến tiền ở Ngân quỹ nên không xóa được.']]);
        }

        return $this->successResponse(null, 'Contract payment deleted successfully');
    }
}
