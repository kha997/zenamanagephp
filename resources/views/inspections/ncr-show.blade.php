@extends('layouts.operator')

@section('title', 'NCR ' . $ncr->ncr_number)
@section('page_title', 'NCR ' . $ncr->ncr_number)

@section('content')
    <x-ui.page-header
        :title="'NCR ' . $ncr->ncr_number"
        :description="$ncr->title"
    >
        <x-ui.button-link :href="route('operator.inspections.show', $inspectionId)" variant="secondary">Quay lại phiên kiểm định</x-ui.button-link>
    </x-ui.page-header>

    @if (session('error'))
        <div class="operator-error-list">{{ session('error') }}</div>
    @endif

    <div class="grid gap-6 lg:grid-cols-3">
        <div class="lg:col-span-2 space-y-6">
            <x-ui.card title="Mô tả điểm không phù hợp">
                <div class="whitespace-pre-line text-slate-800">{{ $ncr->description }}</div>
            </x-ui.card>

            @include('site-photos._card')

            @if ($ncr->root_cause || $ncr->corrective_action || $ncr->preventive_action || $ncr->resolution)
                <x-ui.card title="Phân tích và xử lý">
                    <div class="space-y-4">
                        @if ($ncr->root_cause)
                            <x-ui.field-value label="Nguyên nhân gốc" :value="$ncr->root_cause" />
                        @endif
                        @if ($ncr->corrective_action)
                            <x-ui.field-value label="Hành động khắc phục" :value="$ncr->corrective_action" />
                        @endif
                        @if ($ncr->preventive_action)
                            <x-ui.field-value label="Hành động phòng ngừa" :value="$ncr->preventive_action" />
                        @endif
                        @if ($ncr->resolution)
                            <x-ui.field-value label="Kết quả xử lý" :value="$ncr->resolution" />
                        @endif
                    </div>
                </x-ui.card>
            @endif

            @php
                $nextStatus = match ($ncr->status) {
                    'open' => 'in_progress',
                    'in_progress' => 'resolved',
                    'resolved' => 'closed',
                    default => null,
                };
                $nextLabel = match ($nextStatus) {
                    'in_progress' => 'Bắt đầu xử lý',
                    'resolved' => 'Đánh dấu đã khắc phục',
                    'closed' => 'Đóng NCR',
                    default => null,
                };
            @endphp

            {{-- OWN-2026-024 S0.19: its assignee moves a defect forward; the project's manager or the Owner closes it. --}}
            @if ($nextStatus !== null && ($nextStatus === 'closed' ? $mayClose : $mayUpdate))
                <x-ui.card :title="$nextLabel">
                    {{-- Photo errors are shown at the photos. --}}
                    @php
                        $formErrors = collect($errors->getMessages())->reject(fn ($messages, $field) => str_starts_with($field, 'photo'))->flatten();
                    @endphp
                    @if ($formErrors->isNotEmpty())
                        <div class="operator-error-list">
                            <ul class="space-y-1 text-sm">
                                @foreach ($formErrors as $error)
                                    <li>{{ $error }}</li>
                                @endforeach
                            </ul>
                        </div>
                    @endif

                    <form method="POST" action="{{ route('operator.inspections.ncrs.update-status', ['inspection' => $inspectionId, 'ncr' => $ncr->id]) }}" class="space-y-4">
                        @csrf
                        <input type="hidden" name="status" value="{{ $nextStatus }}">

                        @if ($nextStatus === 'resolved')
                            <div class="operator-field">
                                <label for="root_cause">Nguyên nhân gốc</label>
                                <textarea id="root_cause" name="root_cause" class="operator-textarea">{{ old('root_cause', $ncr->root_cause) }}</textarea>
                            </div>
                            <div class="operator-field">
                                <label for="corrective_action">Hành động khắc phục</label>
                                <textarea id="corrective_action" name="corrective_action" class="operator-textarea">{{ old('corrective_action', $ncr->corrective_action) }}</textarea>
                            </div>
                            <div class="operator-field">
                                <label for="resolution">Kết quả xử lý</label>
                                <textarea id="resolution" name="resolution" class="operator-textarea">{{ old('resolution', $ncr->resolution) }}</textarea>
                            </div>
                        @endif

                        <button type="submit" class="operator-button operator-button-primary">{{ $nextLabel }}</button>
                    </form>
                </x-ui.card>
            @endif

            @if ($mayAssign && $ncr->status !== 'closed')
                <x-ui.card title="Người xử lý">
                    <form method="POST" action="{{ route('operator.inspections.ncrs.update-assignee', ['inspection' => $inspectionId, 'ncr' => $ncr->id]) }}" class="space-y-4">
                        @csrf
                        <div class="operator-field">
                            <label for="assigned_to">Giao cho</label>
                            <select id="assigned_to" name="assigned_to" class="operator-select" required>
                                <option value="">Chọn người xử lý</option>
                                @foreach ($assignees as $assignee)
                                    <option value="{{ $assignee->id }}" @selected((string) old('assigned_to', $ncr->assigned_to) === (string) $assignee->id)>{{ $assignee->name }}</option>
                                @endforeach
                            </select>
                            @error('assigned_to')<span class="text-sm text-rose-600">{{ $message }}</span>@enderror
                        </div>
                        <button type="submit" class="operator-button operator-button-secondary">Lưu người xử lý</button>
                    </form>
                </x-ui.card>
            @endif

            <x-ui.card title="Task CAPA">
                <div class="space-y-4">
                    @forelse ($ncr->capaTasks as $capaTask)
                        <x-ui.field-value
                            :label="$capaTask->title ?? $capaTask->name"
                            :value="match($capaTask->status) { 'pending' => 'Chờ xử lý', 'in_progress' => 'Đang làm', 'completed' => 'Hoàn thành', 'on_hold' => 'Tạm dừng', 'cancelled' => 'Đã huỷ', default => $capaTask->status } . ($capaTask->end_date ? ' — hạn ' . $capaTask->end_date->format('d/m/Y') : '')"
                        />
                    @empty
                        <p class="text-sm text-slate-600">Chưa có task CAPA cho NCR này.</p>
                    @endforelse

                    @if ($ncr->status !== 'closed' && $mayOpenTask)
                        <form method="POST" action="{{ route('operator.inspections.ncrs.capa-tasks.store', ['inspection' => $inspectionId, 'ncr' => $ncr->id]) }}">
                            @csrf
                            <button type="submit" class="operator-button operator-button-secondary">Tạo task CAPA</button>
                        </form>
                    @endif
                </div>
            </x-ui.card>
        </div>

        <div class="space-y-6">
            <x-ui.card title="Thông tin">
                <div class="space-y-4">
                    <x-ui.field-value label="Trạng thái" :value="match($ncr->status) { 'open' => 'Đang mở', 'in_progress' => 'Đang xử lý', 'resolved' => 'Đã khắc phục', 'closed' => 'Đã đóng', default => $ncr->status }" />
                    <x-ui.field-value label="Mức độ" :value="match($ncr->severity) { 'critical' => 'Nghiêm trọng', 'high' => 'Cao', 'medium' => 'Trung bình', 'low' => 'Thấp', default => $ncr->severity }" />
                    <x-ui.field-value label="Phiên kiểm định" :value="$ncr->inspection?->title" />
                    <x-ui.field-value label="Người tạo" :value="$ncr->creator?->name" />
                    <x-ui.field-value label="Giao cho" :value="$ncr->assignee?->name ?? 'Chưa giao'" />
                    <x-ui.field-value label="Ngày tạo" :value="\App\Support\SiteTime::format($ncr->created_at, 'd/m/Y H:i')" />
                    <x-ui.field-value label="Ngày khắc phục" :value="\App\Support\SiteTime::format($ncr->resolved_at, 'd/m/Y H:i')" />
                </div>
            </x-ui.card>
        </div>
    </div>
@endsection
