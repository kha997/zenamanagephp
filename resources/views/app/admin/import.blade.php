@extends('layouts.operator')

@section('title', 'Nhập từ tệp')
@section('page_title', 'Nhập từ tệp')

@section('content')
    {{-- OWN-2026-024 S0.46: import users, projects and tasks from a file. --}}
    <x-ui.page-header title="Nhập từ tệp" description="Đưa dự án, công việc hoặc người dùng vào phần mềm từ tệp Excel (.xlsx) hoặc CSV." />

    @if ($errors->any())
        <ul class="mb-3 space-y-1 text-sm text-red-700" role="alert" data-testid="import-errors">@foreach ($errors->all() as $message)<li>{{ $message }}</li>@endforeach</ul>
    @endif

    @if ($done = session('import_done'))
        <div class="mb-4 space-y-1 text-sm text-emerald-700" role="status" data-testid="import-done">
            <p><strong>Đã nhập {{ $done['count'] }} dòng ({{ $done['label'] }}).</strong></p>
            @if ($done['ignored'] !== [])
                <p class="text-amber-700">Các cột không dùng đến: {{ implode(', ', $done['ignored']) }}.</p>
            @endif
            @if ($done['type'] === 'users')
                <p class="text-slate-700">Người mới chưa có vai trò. Vào trang Tài khoản để chọn vai trò và cấp mật khẩu cho từng người.</p>
            @endif
        </div>
    @endif

    <div class="space-y-6">
    @if ($refused = session('import_refused'))
        <x-ui.card title="Chưa nhập được">
            <div class="space-y-3 p-4 text-sm" role="alert" data-testid="import-refused">
                <p class="text-red-700">{{ $refused['message'] }}</p>
                @if ($refused['rows'] !== [])
                    <x-ui.data-table :headers="['Dòng trong tệp', 'Cần sửa']">
                        @foreach ($refused['rows'] as $error)
                            <tr><td>{{ $error['row'] }}</td><td>{{ $error['message'] }}</td></tr>
                        @endforeach
                    </x-ui.data-table>
                    @if ($refused['more'] > 0)
                        <p>Còn {{ $refused['more'] }} lỗi khác.</p>
                    @endif
                @endif
            </div>
        </x-ui.card>
    @endif

    <x-ui.card title="1. Tải tệp mẫu">
        <div class="flex flex-wrap gap-3 p-4">
            @foreach ($types as $type => $label)
                <x-ui.button-link :href="route('app.admin.import.template', $type)" variant="secondary">Mẫu {{ mb_strtolower($label) }}</x-ui.button-link>
            @endforeach
        </div>
        <p class="px-4 pb-4 text-sm text-slate-600">Điền từ dòng 2 của trang đầu, giữ nguyên dòng tiêu đề. Trang "Huong dan" trong tệp giải thích từng cột.</p>
    </x-ui.card>

    <x-ui.card title="2. Chọn tệp để nhập">
        <form method="POST" action="{{ route('app.admin.import.store') }}" enctype="multipart/form-data" class="space-y-4 p-4" data-testid="import-form" onsubmit="this.querySelector('button[type=submit]').disabled = true">
            @csrf
            <div class="operator-form-grid">
                <div class="operator-field">
                    <label for="import_type">Loại dữ liệu</label>
                    <select id="import_type" name="type" class="operator-select" required>
                        <option value="">Chọn loại</option>
                        @foreach ($types as $type => $label)
                            <option value="{{ $type }}" @selected(old('type') === $type)>{{ $label }}</option>
                        @endforeach
                    </select>
                </div>
                @isset($types['tasks'])
                    <div class="operator-field">
                        <label for="import_project">Dự án nhận công việc (chỉ khi nhập công việc)</label>
                        <select id="import_project" name="project_id" class="operator-select">
                            <option value="">{{ $projects->isEmpty() ? 'Bạn chưa tham gia dự án nào' : 'Chọn dự án' }}</option>
                            @foreach ($projects as $project)
                                <option value="{{ $project->id }}" @selected(old('project_id') === (string) $project->id)>{{ $project->name }}{{ $project->code ? ' (' . $project->code . ')' : '' }}</option>
                            @endforeach
                        </select>
                    </div>
                @endisset
                <div class="operator-field">
                    <label for="import_file">Tệp .xlsx hoặc .csv (tối đa 9 MB)</label>
                    <input id="import_file" name="file" type="file" accept=".xlsx,.csv" class="operator-input" required>
                </div>
            </div>
            <ul class="list-disc space-y-1 pl-5 text-sm text-slate-600">
                <li>Mỗi lần tối đa 1.000 dự án hoặc công việc, 50 người dùng.</li>
                <li>Nếu một dòng sai, cả tệp không được nhập và trang này chỉ ra dòng cần sửa.</li>
                <li>Nhập lại cùng một tệp sẽ tạo công việc trùng, và dự án trùng nếu dự án không có mã.</li>
            </ul>
            <button type="submit" class="operator-button operator-button-primary">Nhập tệp</button>
        </form>
    </x-ui.card>
    </div>
@endsection
