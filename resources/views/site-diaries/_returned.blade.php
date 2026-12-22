@if ($siteDiary->status === 'draft' && $siteDiary->return_reason)
    <div class="rounded-xl border border-amber-200 bg-amber-50 p-4 text-sm text-amber-800" role="status">
        <div class="font-semibold">Nhật ký được trả lại để sửa</div>
        <p class="mt-1 whitespace-pre-line">{{ $siteDiary->return_reason }}</p>
        <div class="mt-1 text-xs">{{ $siteDiary->returner?->name ?? '—' }} · {{ $siteDiary->returned_at?->timezone(\App\Models\SiteDiary::SITE_TIMEZONE)->format('d/m/Y H:i') }}</div>
    </div>
@endif
