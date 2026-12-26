@extends('layouts.operator')

@section('title', ($task->name ?? $task->title) . ' — Chi tiết công việc')
@section('page_title', 'Chi tiết công việc')

@section('content')
    <x-ui.page-header
        title="{{ $task->name ?? $task->title }}"
        description="Thuộc dự án: {{ $task->project?->name ?? '—' }}"
    >
        <x-ui.button-link href="/app/tasks" variant="secondary">Quay lại</x-ui.button-link>
        <x-ui.button-link href="/app/tasks/{{ $task->id }}/edit">Sửa công việc</x-ui.button-link>
    </x-ui.page-header>

    <x-ui.card title="Thông tin công việc">
        <div class="operator-form-grid">
            <x-ui.field-value label="Trạng thái">
                <x-ui.status-badge :status="$task->status" />
            </x-ui.field-value>
            <x-ui.field-value label="Ưu tiên" :value="$task->priority ?? '—'" />
            <x-ui.field-value label="Tiến độ" :value="((int) $task->progress_percent) . '%'" />
            <x-ui.field-value label="Bắt đầu" :value="$task->start_date ? \Illuminate\Support\Carbon::parse($task->start_date)->format('d/m/Y') : '—'" />
            <x-ui.field-value label="Kết thúc" :value="$task->end_date ? \Illuminate\Support\Carbon::parse($task->end_date)->format('d/m/Y') : '—'" />
            <x-ui.field-value label="Dự án">
                @if ($task->project)
                    @if (\App\Support\DashboardProjectScope::allowsFor(auth()->user(), (string) $task->project->id))
                        <a href="/app/projects/{{ $task->project->id }}" class="operator-link">{{ $task->project->name }}</a>
                    @else
                        {{ $task->project->name }}
                    @endif
                @else
                    —
                @endif
            </x-ui.field-value>
        </div>

        @if ($task->description)
            <p class="mt-4 whitespace-pre-line text-sm text-slate-700">{{ $task->description }}</p>
        @endif
    </x-ui.card>

    {{-- OWN-2026-024 Design Pilot v0.1 — giao việc (UAT step 5) --}}
    <x-ui.card title="Người phụ trách">
        @if (session('status'))
            <p class="mb-3 text-sm text-emerald-700" role="status">{{ session('status') }}</p>
        @endif
        <p class="text-sm text-slate-700" data-task-assignee>
            @if ($assignee)
                <span class="font-medium text-slate-900">{{ $assignee->name }}</span>
                <span class="text-slate-500">({{ $assignee->email }})</span>
            @else
                <span class="text-slate-500">Chưa giao cho ai.</span>
            @endif
        </p>

        @if ($canAssign)
            @if ($assigneeCandidates->isEmpty())
                <p class="mt-3 text-sm text-amber-700">Dự án chưa có thành viên. Thêm nhân viên vào dự án trước khi giao việc.</p>
            @else
                <form method="POST" action="{{ route('app.tasks.assignee.update', $task->id) }}" class="mt-3 flex flex-wrap items-end gap-3" data-task-assign-form>
                    @csrf
                    <div class="operator-field min-w-56 flex-1">
                        <label for="assignee_id">{{ $assignee ? 'Giao lại cho' : 'Giao cho' }}</label>
                        <select id="assignee_id" name="assignee_id" class="operator-select" required>
                            <option value="">-- Chọn người phụ trách --</option>
                            @foreach ($assigneeCandidates as $candidate)
                                <option value="{{ $candidate->id }}" @selected($assignee && $assignee->id === $candidate->id)>{{ $candidate->name }} ({{ $candidate->email }})</option>
                            @endforeach
                        </select>
                    </div>
                    <button type="submit" class="operator-button operator-button-primary">Giao việc</button>
                </form>
                <p class="mt-2 text-xs text-slate-500">Chỉ PM và thành viên dự án có trong danh sách. Người được giao sẽ thấy việc này trong "Việc của tôi".</p>
            @endif
        @endif
        @error('assignee_id')<p class="mt-2 text-sm text-rose-600">{{ $message }}</p>@enderror
    </x-ui.card>

    {{-- OWN-2026-024 DOC-TASK-1 — tài liệu của công việc --}}
    <x-ui.card title="Tài liệu">
        <div data-task-documents>
            @if ($taskDocuments->isEmpty())
                <p class="text-sm text-slate-500">Chưa có tài liệu nào cho việc này.</p>
            @else
                <ul class="divide-y divide-slate-100 text-sm">
                    @foreach ($taskDocuments as $taskDocument)
                        <li class="flex flex-wrap items-baseline justify-between gap-2 py-2">
                            <span class="font-medium text-slate-900">{{ $taskDocument->title }}</span>
                            <span class="text-xs text-slate-500">{{ $taskDocument->original_name }} · {{ \App\Support\SiteTime::format($taskDocument->created_at, 'd/m/Y H:i') }}</span>
                        </li>
                    @endforeach
                </ul>
            @endif
            @if (auth()->user()?->hasPermission('document.create'))
                <a href="{{ '/app/documents/create?' . http_build_query(['project_id' => (string) $task->project_id, 'task_id' => (string) $task->id]) }}" class="mt-3 inline-block text-sm font-medium text-blue-700 hover:underline">Tải tài liệu cho việc này</a>
            @endif
        </div>
    </x-ui.card>

    {{-- Khối vướng mắc --}}
    @if (auth()->user()?->hasPermission('task.update'))
        @if ($task->blocked_at)
            <div class="rounded border border-red-200 bg-red-50 p-4">
                <div class="mb-2 font-semibold text-red-700">Đang vướng</div>
                <p class="mb-2 text-sm text-red-800">{{ $task->blocker_note }}</p>
                <p class="mb-3 text-xs text-red-500">Ghi nhận lúc {{ \App\Support\SiteTime::format($task->blocked_at, 'd/m/Y H:i') }}</p>
                <form method="POST" action="{{ route('app.tasks.unblock', $task->id) }}">
                    @csrf
                    <button type="submit" class="inline-flex items-center rounded bg-red-600 px-3 py-1.5 text-sm font-medium text-white hover:bg-red-700">Gỡ vướng</button>
                </form>
            </div>
        @else
            <x-ui.card title="Báo vướng">
                <form method="POST" action="{{ route('app.tasks.block', $task->id) }}" class="flex flex-wrap items-end gap-3">
                    @csrf
                    <div class="operator-field flex-1 min-w-64">
                        <label for="blocker_note">Nội dung vướng mắc</label>
                        <textarea id="blocker_note" name="blocker_note" rows="2" maxlength="1000" class="operator-input" required placeholder="Mô tả vấn đề đang gặp...">{{ old('blocker_note') }}</textarea>
                    </div>
                    <button type="submit" class="operator-button operator-button-primary">Báo vướng</button>
                </form>
            </x-ui.card>
        @endif
    @elseif ($task->blocked_at)
        <div class="rounded border border-red-200 bg-red-50 p-4">
            <div class="mb-1 font-semibold text-red-700">Đang vướng</div>
            <p class="text-sm text-red-800">{{ $task->blocker_note }}</p>
        </div>
    @endif

    <div class="flex flex-wrap gap-3">
        <x-ui.button-link href="/app/tasks/{{ $task->id }}/documents" variant="secondary">Tài liệu</x-ui.button-link>
        <x-ui.button-link href="/app/tasks/{{ $task->id }}/history" variant="secondary">Lịch sử</x-ui.button-link>
    </div>
@endsection
