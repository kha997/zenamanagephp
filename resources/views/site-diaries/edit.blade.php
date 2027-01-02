@extends('layouts.operator')

@section('title', 'Sửa nhật ký công trường')
@section('page_title', 'Sửa nhật ký công trường')

@section('content')
    <x-ui.page-header
        title="Sửa nhật ký ngày {{ optional($siteDiary->diary_date)->format('d/m/Y') }}"
        description="{{ $siteDiary->project?->name ?? '' }}{{ $siteDiary->project?->code ? ' (' . $siteDiary->project->code . ')' : '' }}"
    >
        <x-ui.button-link :href="route('operator.site-diaries.show', $siteDiary->id)" variant="secondary">Quay lại</x-ui.button-link>
    </x-ui.page-header>

    @include('site-diaries._returned')

    <x-ui.card title="Thông tin nhật ký">
        @if ($errors->any())
            <div class="operator-error-list">
                <ul class="space-y-1 text-sm">
                    @foreach ($errors->all() as $error)
                        <li>{{ $error }}</li>
                    @endforeach
                </ul>
            </div>
        @endif

        <form method="POST" action="{{ route('operator.site-diaries.update', $siteDiary->id) }}" class="space-y-5">
            @csrf
            @method('PUT')

            <div class="operator-form-grid">
                @include('site-diaries._conditions')
            </div>

            @include('site-diaries._content')

            <button type="submit" class="operator-button operator-button-primary">Lưu nhật ký</button>
        </form>
    </x-ui.card>
@endsection
