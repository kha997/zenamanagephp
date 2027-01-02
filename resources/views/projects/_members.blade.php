{{-- OWN-2026-024 Design Pilot v0.1 — project members (UAT step 3). Members are the O-17 participants: they may be given work. --}}
<x-ui.card title="Thành viên dự án ({{ $members->count() }})">
    @if (session('status'))
        <p class="mb-3 text-sm text-emerald-700" role="status">{{ session('status') }}</p>
    @endif

    <p class="mb-3 text-sm text-slate-600">
        PM: <span class="font-medium text-slate-900">{{ $project->manager?->name ?? 'Chưa có PM' }}</span>.
        Chỉ PM và thành viên dự án mới được giao việc trong dự án này.
    </p>

    @if ($members->isEmpty())
        <p class="text-sm text-slate-500">Dự án chưa có thành viên nào.</p>
    @else
        <x-ui.data-table :headers="$canManageMembers ? ['Nhân viên', 'Vai trò dự án', ''] : ['Nhân viên', 'Vai trò dự án']">
            @foreach ($members as $member)
                <tr>
                    <td>
                        <span class="font-medium text-slate-900">{{ $member->name }}</span>
                        @if ($canManageMembers)
                            <span class="block text-xs text-slate-500">{{ $member->email }}</span>
                        @endif
                    </td>
                    <td class="text-sm text-slate-600">{{ $member->roles }}</td>
                    @if ($canManageMembers)
                        <td class="text-right">
                            <form method="POST" action="{{ route('app.projects.members.destroy', [$project->id, $member->user_id]) }}"
                                  data-confirm="Gỡ {{ $member->name }} khỏi dự án?" onsubmit="return confirm(this.dataset.confirm);">
                                @csrf
                                <button type="submit" class="operator-button operator-button-secondary">Gỡ</button>
                            </form>
                        </td>
                    @endif
                </tr>
            @endforeach
        </x-ui.data-table>
    @endif

    @if ($canManageMembers)
        <form method="POST" action="{{ route('app.projects.members.store', $project->id) }}" class="mt-4 flex flex-wrap items-end gap-3" data-project-member-form>
            @csrf
            <div class="operator-field min-w-56 flex-1">
                <label for="member_user_id">Thêm nhân viên</label>
                <select id="member_user_id" name="user_id" class="operator-select" required>
                    <option value="">-- Chọn nhân viên --</option>
                    @foreach ($memberCandidates as $candidate)
                        <option value="{{ $candidate->id }}">{{ $candidate->name }} ({{ $candidate->email }})</option>
                    @endforeach
                </select>
            </div>
            <div class="operator-field min-w-48">
                <label for="member_role_id">Vai trò dự án</label>
                <select id="member_role_id" name="role_id" class="operator-select" @if ($projectRoles->isNotEmpty() || !$canCreateDefaultRole) required @endif>
                    @if ($projectRoles->isEmpty() && $canCreateDefaultRole)
                        <option value="">Thành viên dự án (tạo mới, không kèm quyền nào)</option>
                    @else
                        <option value="">-- Chọn vai trò --</option>
                    @endif
                    @foreach ($projectRoles as $role)
                        <option value="{{ $role->id }}">{{ $role->name }}</option>
                    @endforeach
                </select>
            </div>
            <button type="submit" class="operator-button operator-button-primary">Thêm vào dự án</button>
        </form>
        @if ($projectRoles->isEmpty() && !$canCreateDefaultRole)
            <p class="mt-2 text-sm text-amber-700">Công ty chưa có vai trò dự án nào. Liên hệ quản trị viên để tạo.</p>
        @endif
        @error('user_id')<p class="mt-2 text-sm text-rose-600">{{ $message }}</p>@enderror
        @error('role_id')<p class="mt-2 text-sm text-rose-600">{{ $message }}</p>@enderror
    @endif
</x-ui.card>
