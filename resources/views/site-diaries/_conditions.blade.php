{{-- Manpower and weather: shared by the create and edit forms ($siteDiary is null when creating). --}}
<div class="operator-field">
    <label for="manpower_count">Số nhân lực</label>
    <input id="manpower_count" name="manpower_count" type="number" min="0" class="operator-input" value="{{ old('manpower_count', $siteDiary?->manpower_count ?? 0) }}">
</div>

<div class="operator-field">
    <label for="weather">Thời tiết</label>
    <input id="weather" name="weather" type="text" class="operator-input" value="{{ old('weather', $siteDiary?->weather) }}" placeholder="Nắng, mưa, âm u...">
</div>

<div class="operator-field">
    <label for="temperature">Nhiệt độ</label>
    <input id="temperature" name="temperature" type="text" class="operator-input" value="{{ old('temperature', $siteDiary?->temperature) }}" placeholder="28-34°C">
</div>
