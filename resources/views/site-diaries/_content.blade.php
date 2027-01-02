{{-- What was done that day: shared by the create and edit forms ($siteDiary is null when creating). --}}
<div class="operator-field">
    <label for="work_performed">Công việc thực hiện</label>
    <textarea id="work_performed" name="work_performed" class="operator-textarea" required>{{ old('work_performed', $siteDiary?->work_performed) }}</textarea>
</div>

<div class="operator-field">
    <label for="equipment_used">Thiết bị sử dụng</label>
    <textarea id="equipment_used" name="equipment_used" class="operator-textarea">{{ old('equipment_used', $siteDiary?->equipment_used) }}</textarea>
</div>

<div class="operator-field">
    <label for="materials_delivered">Vật tư nhập về</label>
    <textarea id="materials_delivered" name="materials_delivered" class="operator-textarea">{{ old('materials_delivered', $siteDiary?->materials_delivered) }}</textarea>
</div>

<div class="operator-field">
    <label for="safety_notes">Ghi chú an toàn</label>
    <textarea id="safety_notes" name="safety_notes" class="operator-textarea">{{ old('safety_notes', $siteDiary?->safety_notes) }}</textarea>
</div>

<div class="operator-form-grid">
    <div class="operator-field">
        <label for="visitors">Khách/đoàn kiểm tra</label>
        <textarea id="visitors" name="visitors" class="operator-textarea">{{ old('visitors', $siteDiary?->visitors) }}</textarea>
    </div>

    <div class="operator-field">
        <label for="delays_issues">Chậm trễ / sự cố</label>
        <textarea id="delays_issues" name="delays_issues" class="operator-textarea">{{ old('delays_issues', $siteDiary?->delays_issues) }}</textarea>
    </div>
</div>
