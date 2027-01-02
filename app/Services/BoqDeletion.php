<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Boq;
use App\Models\BoqLineItem;
use App\Models\Contract;
use Illuminate\Support\Facades\DB;

/**
 * OWN-2026-024 S0.51: a bill of quantities, or one line of it, is deleted only while no certificate and no treasury document
 * uses it. The database would remove the certificate lines with it, and refuse with an error for the treasury.
 */
final class BoqDeletion
{
    private const USES = [
        'payment_certificate_lines' => 'chứng chỉ thanh toán',
        'treasury_financial_documents' => 'chứng từ ở Ngân quỹ',
    ];

    /**
     * Deletes the bill, or only the given line of it.
     *
     * @return string|null why it was kept, or null when it was deleted
     */
    public function delete(Boq $boq, ?BoqLineItem $line = null): ?string
    {
        return DB::transaction(static function () use ($boq, $line): ?string {
            // The contract first, as when a certificate is saved.
            if ((string) $boq->contract_id !== '') {
                Contract::query()->withoutGlobalScopes()->whereKey($boq->contract_id)->lockForUpdate()->value('id');
            }
            Boq::query()->withoutGlobalScopes()->whereKey($boq->getKey())->lockForUpdate()->value('id');
            $lines = BoqLineItem::query()->withoutGlobalScopes()->where('boq_id', $boq->getKey());
            if ($line !== null) {
                $lines->whereKey($line->getKey());
            }
            $lineIds = $lines->orderBy('id')->lockForUpdate()->pluck('id');

            $uses = [];
            foreach (self::USES as $table => $label) {
                if (DB::table($table)->whereIn('boq_line_item_id', $lineIds)->exists()) {
                    $uses[] = $label;
                }
            }
            if ($uses !== []) {
                return ($line === null ? 'Bảng' : 'Dòng') . ' khối lượng đã dùng trong ' . implode(' và ', $uses) . ' nên không xóa được.';
            }
            ($line ?? $boq)->delete();

            return null;
        });
    }
}
