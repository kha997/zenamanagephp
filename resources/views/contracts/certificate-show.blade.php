@extends('layouts.operator')

@section('title', 'Nghiệm thu Kỳ ' . $certificate->period_no . ' — HĐ ' . $contract->code)
@section('page_title', 'Nghiệm thu Kỳ ' . $certificate->period_no)

@section('content')
    <x-ui.page-header
        :title="'Nghiệm thu Kỳ ' . $certificate->period_no"
        :description="$contract->code . ' — ' . $contract->title"
    >
        <x-ui.template-dropdown :links="$certificateTemplates->map(fn ($tpl) => [
            'label' => $tpl->name,
            'href' => route('operator.contracts.certificates.documents.render', [$contract->id, $certificate->id, $tpl->id]),
        ])->all()" />
        <x-ui.button-link :href="route('operator.contracts.show', $contract->id)" variant="secondary">Quay lại hợp đồng</x-ui.button-link>
    </x-ui.page-header>

    @if ($errors->any())
        <div class="operator-error-list mb-4" role="alert">
            <ul class="space-y-1 text-sm">
                @foreach (array_unique($errors->all()) as $error)
                    <li>{{ $error }}</li>
                @endforeach
            </ul>
        </div>
    @endif

    @php
        $canEdit = $certificate->status === 'draft' && auth()->user()?->hasPermission('payment_certificate.create');
        // A suggested recovery follows today's settings; the amount typed by hand is shown as it was saved.
        $advanceShown = $certificate->advance_deduction_manual ? $certificate->advance_deduction : $suggestedAdvance;
        // At most three decimals, as stored, and none that are only zeros.
        $qty = static fn (float $value): string => rtrim(rtrim(number_format($value, 3, ',', '.'), '0'), ',');
    @endphp

    <div class="space-y-6">
        {{-- Header info --}}
        <x-ui.card title="Thông tin chứng chỉ">
            <div class="grid gap-4 sm:grid-cols-2 lg:grid-cols-4">
                <x-ui.field-value label="Kỳ" :value="'Kỳ ' . $certificate->period_no" />
                <x-ui.field-value label="Từ ngày" :value="$certificate->period_from->format('d/m/Y')" />
                <x-ui.field-value label="Đến ngày" :value="$certificate->period_to->format('d/m/Y')" />
                <x-ui.field-value label="Tổng kỳ này" :value="number_format($certificate->total_this_period)" />
            </div>
            <div class="mt-3">
                <span class="text-xs font-medium text-slate-500">Trạng thái: </span>
                <x-ui.status-badge :status="$certificate->status" />
            </div>
        </x-ui.card>

        @if ($canEdit)
            <form id="certificate-form" method="POST" action="{{ route('operator.contracts.certificates.lines.save', [$contract->id, $certificate->id]) }}" class="hidden">
                @csrf
            </form>
        @endif

        {{-- Line summaries table --}}
        <x-ui.card title="Khối lượng chi tiết">
            @if (empty($lineSummaries))
                <p class="text-sm text-slate-500">Chưa có dòng BOQ nào.</p>
            @else
                <div class="overflow-x-auto">
                    <table class="w-full text-sm">
                        <thead>
                            <tr class="border-b border-slate-200 text-left text-xs font-medium uppercase text-slate-500">
                                <th class="px-2 py-2">Mã</th>
                                <th class="px-2 py-2">Tên</th>
                                <th class="px-2 py-2 text-right">KL HĐ</th>
                                <th class="px-2 py-2 text-right">Lũy kế trước</th>
                                <th class="px-2 py-2 text-right">Kỳ này</th>
                                <th class="px-2 py-2 text-right">Còn lại</th>
                                <th class="px-2 py-2 text-right">%</th>
                                <th class="px-2 py-2 text-right">Đơn giá</th>
                                <th class="px-2 py-2 text-right">Thành tiền</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach ($boqLines as $item)
                                @php $summary = $lineSummaries[$item->id] ?? null; @endphp
                                @if ($summary)
                                    <tr class="border-b border-slate-100 {{ $summary['over_quantity'] ? 'bg-amber-50' : '' }}">
                                        <td class="px-2 py-2 font-medium">{{ $item->code }}</td>
                                        <td class="px-2 py-2">{{ $item->name }}</td>
                                        <td class="px-2 py-2 text-right">{{ $qty($summary['contract_qty']) }}</td>
                                        <td class="px-2 py-2 text-right">{{ $qty($summary['prev_qty']) }}</td>
                                        <td class="px-2 py-2 text-right">
                                            @if ($canEdit)
                                                <input type="number" min="0" step="any" form="certificate-form" name="lines[{{ $item->id }}]"
                                                    value="{{ old('lines.' . $item->id, $summary['this_qty']) }}"
                                                    aria-label="Khối lượng kỳ này: {{ $item->name }}" class="w-28 text-right operator-input" />
                                            @else
                                                {{ $qty($summary['this_qty']) }}
                                            @endif
                                        </td>
                                        <td class="px-2 py-2 text-right">{{ $qty($summary['remaining_qty']) }}</td>
                                        <td class="px-2 py-2 text-right">
                                            {{ number_format($summary['percent_done'], 1) }}%
                                            @if ($summary['over_quantity'])
                                                <span class="ml-1 rounded bg-amber-200 px-1.5 py-0.5 text-xs font-medium text-amber-800">Vượt KL</span>
                                            @endif
                                        </td>
                                        <td class="px-2 py-2 text-right">{{ $summary['unit_price'] !== null ? number_format($summary['unit_price'], 0, ',', '.') : '—' }}</td>
                                        <td class="px-2 py-2 text-right font-medium">{{ number_format($summary['amount_this_period'], 0, ',', '.') }}</td>
                                    </tr>
                                @endif
                            @endforeach
                        </tbody>
                        <tfoot>
                            <tr class="border-t-2 border-slate-300 font-semibold">
                                <td colspan="8" class="px-2 py-2 text-right">Tổng kỳ này</td>
                                <td class="px-2 py-2 text-right">{{ number_format($certificate->total_this_period, 0, ',', '.') }}</td>
                            </tr>
                        </tfoot>
                    </table>
                </div>
            @endif
        </x-ui.card>

        {{-- Deduction summary --}}
        @if ($certificate->total_this_period > 0)
            <x-ui.card title="Tổng kết khấu trừ">
                <div class="space-y-2 text-sm">
                    <div class="flex justify-between">
                        <span class="text-slate-600">Giá trị khối lượng kỳ này</span>
                        <span class="font-medium">{{ number_format($certificate->total_this_period, 0, ',', '.') }} {{ $contract->currency }}</span>
                    </div>

                    @php $retentionPercent = (float) $contract->retention_percent; @endphp
                    @if ($retentionPercent > 0)
                        <div class="flex justify-between">
                            <span class="text-slate-600">− Giữ lại ({{ $retentionPercent }}%)</span>
                            <span class="text-rose-600">− {{ number_format($certificate->retention_amount, 0, ',', '.') }} {{ $contract->currency }}</span>
                        </div>
                    @endif

                    @if ((float) $contract->advance_amount > 0)
                        @php $advancePercent = (float) $contract->advance_recovery_percent; @endphp
                        <div class="flex justify-between items-center">
                            <span class="text-slate-600">− Thu hồi tạm ứng{{ $advancePercent > 0 ? ' (' . $advancePercent . '%)' : '' }}</span>
                            @if ($canEdit)
                                <div class="flex items-center gap-2">
                                    <span class="text-xs text-slate-500">gợi ý {{ number_format($suggestedAdvance, 0, ',', '.') }}, còn lại {{ number_format(max($advanceRemaining, 0), 0, ',', '.') }}</span>
                                    <input type="number" min="0" max="{{ max($advanceRemaining, 0) }}" step="any" form="certificate-form"
                                        name="advance_deduction" value="{{ old('advance_deduction', $advanceShown) }}"
                                        aria-label="Thu hồi tạm ứng" class="w-32 text-right operator-input" />
                                    <input type="hidden" form="certificate-form" name="advance_deduction_shown" value="{{ old('advance_deduction_shown', $advanceShown) }}" />
                                </div>
                            @else
                                <span class="text-rose-600">− {{ number_format($certificate->advance_deduction, 0, ',', '.') }} {{ $contract->currency }}</span>
                            @endif
                        </div>
                    @endif

                    <div class="border-t border-slate-200 pt-2 flex justify-between font-semibold text-base">
                        <span>= Đề nghị thanh toán</span>
                        <span>{{ number_format($certificate->net_payable, 0, ',', '.') }} {{ $contract->currency }}</span>
                    </div>
                </div>
            </x-ui.card>
        @endif

        {{-- Action buttons --}}
        @if ($canEdit)
            <div class="flex flex-wrap gap-3">
                <button type="submit" form="certificate-form" class="operator-button operator-button-secondary">Lưu khối lượng</button>
                <button type="submit" form="certificate-form" formaction="{{ route('operator.contracts.certificates.submit', [$contract->id, $certificate->id]) }}" class="operator-button operator-button-primary">Gửi nghiệm thu</button>
            </div>
        @endif

        @if ($certificate->status === 'submitted' && auth()->user()?->hasPermission('payment_certificate.approve'))
            <div class="flex flex-wrap gap-3">
                <form method="POST" action="{{ route('operator.contracts.certificates.approve', [$contract->id, $certificate->id]) }}">
                    @csrf
                    <button type="submit" class="operator-button operator-button-primary">Duyệt nghiệm thu</button>
                </form>
                <form method="POST" action="{{ route('operator.contracts.certificates.return', [$contract->id, $certificate->id]) }}">
                    @csrf
                    <button type="submit" class="operator-button operator-button-secondary">Trả về nháp</button>
                </form>
            </div>
        @endif

        @if ($certificate->status === 'approved' && auth()->user()?->hasPermission('payment_certificate.view'))
            <a href="{{ route('operator.contracts.certificates.pdf', [$contract->id, $certificate->id]) }}" class="operator-button operator-button-secondary" target="_blank">Xuất biên bản</a>
        @endif
    </div>
@endsection
