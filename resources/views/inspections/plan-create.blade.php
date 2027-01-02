@extends('layouts.operator')

@section('title', 'Tạo kế hoạch QC')
@section('page_title', 'Tạo kế hoạch QC')

@section('content')
    {{-- OWN-2026-024 S0.19: a QC plan for a project the user manages (its manager or the company Owner). --}}
    <x-ui.page-header
        title="Tạo kế hoạch QC"
        description="Kế hoạch QC cho một dự án bạn quản lý. Phiên kiểm định được lập từ kế hoạch này."
    >
        <x-ui.button-link :href="route('operator.inspections.create')" variant="secondary">Quay lại</x-ui.button-link>
    </x-ui.page-header>

    @if (session('error'))
        <div class="operator-error-list">{{ session('error') }}</div>
    @endif

    <x-ui.card title="Thông tin kế hoạch QC">
        @if ($errors->any())
            <div class="operator-error-list">
                <ul class="space-y-1 text-sm">
                    @foreach ($errors->all() as $error)
                        <li>{{ $error }}</li>
                    @endforeach
                </ul>
            </div>
        @endif

        @if ($projects->isEmpty())
            <div class="rounded-xl border border-amber-200 bg-amber-50 p-4 text-sm text-amber-800">
                Bạn chưa quản lý dự án nào, nên chưa thể tạo kế hoạch QC.
            </div>
        @else
            <form method="POST" action="{{ route('operator.qc-plans.store') }}" class="space-y-5">
                @csrf

                <div class="operator-form-grid">
                    <div class="operator-field">
                        <label for="project_id">Dự án <span class="text-rose-600">*</span></label>
                        <select id="project_id" name="project_id" class="operator-select" required>
                            <option value="">Chọn dự án</option>
                            @foreach ($projects as $project)
                                <option value="{{ $project->id }}" @selected(old('project_id') === (string) $project->id)>{{ $project->name }}@if ($project->code) ({{ $project->code }})@endif</option>
                            @endforeach
                        </select>
                        @error('project_id')<span class="text-sm text-rose-600">{{ $message }}</span>@enderror
                    </div>

                    <div class="operator-field">
                        <label for="start_date">Ngày bắt đầu</label>
                        <input id="start_date" name="start_date" type="date" class="operator-input" value="{{ old('start_date') }}">
                        @error('start_date')<span class="text-sm text-rose-600">{{ $message }}</span>@enderror
                    </div>

                    <div class="operator-field">
                        <label for="end_date">Ngày kết thúc</label>
                        <input id="end_date" name="end_date" type="date" class="operator-input" value="{{ old('end_date') }}">
                        @error('end_date')<span class="text-sm text-rose-600">{{ $message }}</span>@enderror
                    </div>
                </div>

                <div class="operator-field">
                    <label for="title">Tiêu đề <span class="text-rose-600">*</span></label>
                    <input id="title" name="title" type="text" class="operator-input" value="{{ old('title') }}" maxlength="255" required>
                    @error('title')<span class="text-sm text-rose-600">{{ $message }}</span>@enderror
                </div>

                <div class="operator-field">
                    <label for="description">Mô tả</label>
                    <textarea id="description" name="description" class="operator-textarea" maxlength="2000">{{ old('description') }}</textarea>
                    @error('description')<span class="text-sm text-rose-600">{{ $message }}</span>@enderror
                </div>

                <button type="submit" class="operator-button operator-button-primary">Tạo kế hoạch QC</button>
            </form>
        @endif
    </x-ui.card>
@endsection
