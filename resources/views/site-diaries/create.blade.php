@extends('layouts.operator')

@php
    $today = now(\App\Models\SiteDiary::SITE_TIMEZONE)->toDateString();
@endphp

@section('title', 'Tạo nhật ký công trường')
@section('page_title', 'Tạo nhật ký công trường')

@section('content')
    <x-ui.page-header
        title="Tạo nhật ký công trường"
        description="Ghi nhận thông tin công trường theo ngày. Mỗi dự án chỉ có một nhật ký cho mỗi ngày."
    >
        <x-ui.button-link :href="route('operator.site-diaries.index')" variant="secondary">Quay lại</x-ui.button-link>
    </x-ui.page-header>

    <x-ui.card title="Thông tin nhật ký">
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

        <form method="POST" action="{{ route('operator.site-diaries.store') }}" enctype="multipart/form-data" class="space-y-5">
            @csrf

            <div class="operator-form-grid">
                <div class="operator-field">
                    <label for="project_id">Dự án</label>
                    <select id="project_id" name="project_id" class="operator-select" required>
                        <option value="">Chọn dự án</option>
                        @foreach ($projects as $project)
                            <option value="{{ $project->id }}" @selected(old('project_id') === (string) $project->id)>
                                {{ $project->name }}{{ $project->code ? ' (' . $project->code . ')' : '' }}
                            </option>
                        @endforeach
                    </select>
                </div>

                <div class="operator-field">
                    <label for="diary_date">Ngày</label>
                    <input id="diary_date" name="diary_date" type="date" class="operator-input" value="{{ old('diary_date', $today) }}" max="{{ $today }}" required>
                </div>

                @include('site-diaries._conditions', ['siteDiary' => null])
            </div>

            @include('site-diaries._content', ['siteDiary' => null])

            @include('site-photos._picker', ['pickerId' => 'site_photos', 'required' => false])

            <button type="submit" class="operator-button operator-button-primary">Tạo nhật ký</button>
        </form>

        <script>
            (function () {
                var autofillByProject = @js($autofillByProject);
                var fieldIds = ['weather', 'temperature', 'manpower_count', 'equipment_used'];
                var touched = {};

                fieldIds.forEach(function (fieldId) {
                    touched[fieldId] = false;
                    var el = document.getElementById(fieldId);
                    if (!el) {
                        return;
                    }
                    el.addEventListener('input', function () {
                        touched[fieldId] = true;
                    });
                });

                var projectSelect = document.getElementById('project_id');
                if (!projectSelect) {
                    return;
                }

                projectSelect.addEventListener('change', function () {
                    var data = autofillByProject[projectSelect.value];
                    if (!data) {
                        return;
                    }

                    fieldIds.forEach(function (fieldId) {
                        if (touched[fieldId]) {
                            return;
                        }
                        if (!(fieldId in data) || data[fieldId] === null) {
                            return;
                        }

                        var el = document.getElementById(fieldId);
                        if (el) {
                            el.value = data[fieldId];
                        }
                    });
                });
            })();
        </script>
    </x-ui.card>
@endsection
