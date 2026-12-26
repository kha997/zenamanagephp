{{-- OWN-2026-024 S0.33: choose photos. $pickerId keeps the ids of two pickers on one page apart; $required on the photo card. --}}
@php
    // Errors and the old caption belong to the picker that was sent; a refused removal names none and belongs to the card.
    $pickerSent = old('photo_picker', 'site_photos') === $pickerId;
    $photoErrors = $pickerSent ? collect($errors->get('photos*'))->merge($errors->get('photo_caption'))->flatten()->unique() : collect();
    $photoCaption = $pickerSent && is_string(old('photo_caption')) ? old('photo_caption') : '';
@endphp
<input type="hidden" name="photo_picker" value="{{ $pickerId }}">
<div class="operator-field">
    <label for="{{ $pickerId }}">Ảnh</label>
    <input id="{{ $pickerId }}" name="photos[]" type="file" class="operator-input" multiple accept="image/jpeg,image/png,image/webp" data-site-photos @required($required)>
    <span class="text-sm text-slate-500" data-site-photos-note aria-live="polite">JPG, PNG hoặc WEBP, tối đa {{ \App\Services\SitePhotoService::MAX_PER_UPLOAD }} ảnh mỗi lần.</span>
    <div><button type="button" class="operator-button operator-button-inline" data-site-photos-clear hidden>Bỏ chọn ảnh</button></div>
    @foreach ($photoErrors as $photoError)
        <span class="text-sm text-rose-600">{{ $photoError }}</span>
    @endforeach
</div>
<div class="operator-field">
    <label for="{{ $pickerId }}_caption">Ghi chú ảnh</label>
    <input id="{{ $pickerId }}_caption" name="photo_caption" type="text" maxlength="200" class="operator-input" value="{{ $photoCaption }}" placeholder="Ví dụ: trước khi sửa">
</div>
@once
    <script>
        // Photos are made smaller in the browser: a phone photo is several MB and one form carries at most 10 MB. If that
        // does not work the original is sent and the server checks it.
        document.addEventListener('DOMContentLoaded', function () {
            var MAX_SIDE = 1920, MAX_TOTAL = 9 * 1024 * 1024, MAX_COUNT = {{ \App\Services\SitePhotoService::MAX_PER_UPLOAD }};

            async function shrink(file) {
                try {
                    var image = await createImageBitmap(file, { imageOrientation: 'from-image' });
                    var scale = Math.min(1, MAX_SIDE / Math.max(image.width, image.height));
                    var canvas = document.createElement('canvas');
                    canvas.width = Math.max(1, Math.round(image.width * scale));
                    canvas.height = Math.max(1, Math.round(image.height * scale));
                    var context = canvas.getContext('2d');
                    context.fillStyle = '#ffffff';
                    context.fillRect(0, 0, canvas.width, canvas.height);
                    context.drawImage(image, 0, 0, canvas.width, canvas.height);
                    image.close();
                    var blob = await new Promise(function (done) { canvas.toBlob(done, 'image/jpeg', 0.85); });
                    return blob ? new File([blob], file.name.replace(/\.[^.]*$/, '') + '.jpg', { type: 'image/jpeg' }) : file;
                } catch (error) {
                    return file;
                }
            }

            document.querySelectorAll('input[data-site-photos]').forEach(function (input) {
                var note = input.parentElement.querySelector('[data-site-photos-note]');
                var clear = input.parentElement.querySelector('[data-site-photos-clear]');
                var hint = note.textContent, turn = 0;
                clear.addEventListener('click', function () {
                    input.value = '';
                    input.dispatchEvent(new Event('change'));
                    input.focus();
                });
                input.addEventListener('change', async function () {
                    var mine = ++turn;
                    var chosen = Array.from(input.files);
                    input.setCustomValidity('');
                    clear.hidden = chosen.length === 0;
                    if (chosen.length === 0) {
                        note.textContent = hint;
                        return;
                    }
                    if (chosen.length > MAX_COUNT) {
                        note.textContent = 'Mỗi lần thêm tối đa ' + MAX_COUNT + ' ảnh.';
                        input.setCustomValidity(note.textContent);
                        return;
                    }
                    note.textContent = 'Đang chuẩn bị ảnh…';
                    input.setCustomValidity('Đang chuẩn bị ảnh, vui lòng đợi.');
                    var ready = [];
                    for (var i = 0; i < chosen.length; i++) {
                        ready.push(await shrink(chosen[i]));
                        if (mine !== turn) { return; } // other photos were chosen meanwhile
                    }
                    try {
                        var transfer = new DataTransfer();
                        ready.forEach(function (file) { transfer.items.add(file); });
                        input.files = transfer.files;
                    } catch (error) { /* an old browser sends the originals */ }
                    var total = Array.from(input.files).reduce(function (sum, file) { return sum + file.size; }, 0);
                    note.textContent = total > MAX_TOTAL ? 'Ảnh quá nặng, hãy chọn ít ảnh hơn.' : 'Đã chọn ' + input.files.length + ' ảnh.';
                    input.setCustomValidity(total > MAX_TOTAL ? note.textContent : '');
                });
            });
        });
    </script>
@endonce
