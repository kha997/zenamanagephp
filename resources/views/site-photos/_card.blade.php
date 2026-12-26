{{-- OWN-2026-024 S0.33: the photos of a diary, an inspection or a defect ($photoCard from SitePhotoService::card()). --}}
@php
    // Adding is closed: a refusal has no picker to stand at. An error of the other form on the page is not the card's.
    $photoRefusal = $photoCard !== null && $photoCard['add'] === null && old('photo_picker', 'site_photos') === 'site_photos' ? ($errors->first('photos*') ?: $errors->first('photo_caption')) : '';
@endphp
@if ($photoCard !== null && ($photoCard['items'] !== [] || $photoCard['add'] !== null || $photoRefusal !== ''))
    <x-ui.card title="Ảnh ({{ count($photoCard['items']) }})" data-testid="site-photos">
        <div class="space-y-5">
            @if ($photoRefusal !== '')
                <p class="text-sm text-rose-600" role="alert">{{ $photoRefusal }}</p>
            @endif
            @if ($photoCard['items'] !== [])
                <div class="grid grid-cols-2 gap-4 md:grid-cols-3">
                    @foreach ($photoCard['items'] as $item)
                        <figure class="space-y-1" data-testid="site-photo">
                            <a href="{{ $item['url'] }}" target="_blank" rel="noopener">
                                <img src="{{ $item['url'] }}" loading="lazy" class="h-40 w-full rounded-lg bg-slate-100 object-cover" alt="{{ $item['photo']->caption ?? 'Ảnh ' . $loop->iteration }}">
                            </a>
                            <figcaption class="text-xs text-slate-500">
                                @if ($item['photo']->caption)
                                    <span class="block text-sm text-slate-800">{{ $item['photo']->caption }}</span>
                                @endif
                                {{ $item['photo']->uploader?->name ?? '—' }} · {{ \App\Support\SiteTime::format($item['photo']->created_at, 'd/m/Y H:i') }}
                            </figcaption>
                            @if ($item['remove'] !== null)
                                <form method="POST" action="{{ $item['remove'] }}" onsubmit="return confirm('Xóa ảnh này?')">
                                    @csrf
                                    @method('DELETE')
                                    <button type="submit" class="operator-button operator-button-inline" aria-label="Xóa ảnh {{ $loop->iteration }}">Xóa</button>
                                </form>
                            @endif
                        </figure>
                    @endforeach
                </div>
            @endif

            @if ($photoCard['add'] !== null)
                <form method="POST" action="{{ $photoCard['add'] }}" enctype="multipart/form-data" class="space-y-4">
                    @csrf
                    @include('site-photos._picker', ['pickerId' => 'site_photos', 'required' => true])
                    @if ($photoCard['diary'])
                        <p class="text-sm text-slate-500">Người thêm hoặc xóa ảnh được tính là người viết nhật ký, nên không tự phê duyệt nhật ký này.</p>
                    @endif
                    <button type="submit" class="operator-button operator-button-secondary">Thêm ảnh</button>
                </form>
            @endif
        </div>
    </x-ui.card>
@endif
