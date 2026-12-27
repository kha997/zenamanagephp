<?php declare(strict_types=1);

namespace Src\Notification\Services;

use App\Models\User;
use Illuminate\Database\Eloquent\Collection;
use InvalidArgumentException;
use Src\Foundation\EventBus;
use Src\Foundation\Helpers\AuthHelper;
use Src\Notification\Models\NotificationRule;

/**
 * Service xử lý business logic cho Notification Rules
 * 
 * Chức năng chính:
 * - Quản lý quy tắc thông báo
 * - Đánh giá điều kiện thông báo
 * - Xử lý logic rules engine
 * - Quản lý preferences của user
 */
class NotificationRuleService
{
    /**
     * Tạo quy tắc thông báo mới
     * 
     * @param array $data
     * @return NotificationRule
     */
    public function createRule(array $data): NotificationRule
    {
        // Validate channels
        $this->validateChannels($data['channels'] ?? []);
        
        // Validate conditions nếu có
        if (!empty($data['conditions'])) {
            $this->validateConditions($data['conditions']);
        }

        $rule = NotificationRule::create([
            'user_id' => $data['user_id'],
            'tenant_id' => $this->resolveTenantId($data),
            'project_id' => $data['project_id'] ?? null,
            'event_key' => $data['event_key'],
            'min_priority' => $data['min_priority'] ?? 'normal',
            'channels' => $data['channels'] ?? ['inapp'],
            'is_enabled' => $data['is_enabled'] ?? true,
            'conditions' => $data['conditions'] ?? null,
            'description' => $data['description'] ?? null,
        ]);

        // Dispatch event
        EventBus::dispatch('Notification.Rule.Created', [
            'entityId' => $rule->id,
            'ruleId' => $rule->id,
            'actorId' => $rule->user_id,
            'userId' => $rule->user_id,
            'projectId' => $rule->project_id ?? 'system',
            'eventKey' => $rule->event_key,
            'timestamp' => now()->toISOString()
        ]);

        return $rule;
    }

    /**
     * Cập nhật quy tắc thông báo
     * 
     * @param string $ruleId
     * @param array $data
     * @param string $userId
     * @return NotificationRule|null
     */
    public function updateRule(string $ruleId, array $data, string $userId): ?NotificationRule
    {
        $rule = NotificationRule::where('ulid', $ruleId)
            ->where('user_id', $userId)
            ->first();

        if (!$rule) {
            return null;
        }

        // Validate channels nếu có update
        if (isset($data['channels'])) {
            $this->validateChannels($data['channels']);
        }
        
        // Validate conditions nếu có update
        if (isset($data['conditions'])) {
            $this->validateConditions($data['conditions']);
        }

        $oldData = $rule->toArray();
        $rule->update($data);

        // Dispatch event
        EventBus::dispatch('Notification.Rule.Updated', [
            'entityId' => $rule->id,
            'ruleId' => $rule->id,
            'actorId' => $rule->user_id,
            'userId' => $rule->user_id,
            'projectId' => $rule->project_id ?? 'system',
            'eventKey' => $rule->event_key,
            'oldData' => $oldData,
            'newData' => $rule->fresh()->toArray(),
            'timestamp' => now()->toISOString()
        ]);

        return $rule;
    }

    /**
     * Xóa quy tắc thông báo
     * 
     * @param string $ruleId
     * @param string $userId
     * @return bool
     */
    public function deleteRule(string $ruleId, string $userId): bool
    {
        $rule = NotificationRule::where('ulid', $ruleId)
            ->where('user_id', $userId)
            ->first();

        if (!$rule) {
            return false;
        }

        $ruleData = $rule->toArray();
        $rule->delete();

        // Dispatch event
        EventBus::dispatch('Notification.Rule.Deleted', [
            'entityId' => $ruleId,
            'ruleId' => $ruleId,
            'actorId' => $userId,
            'userId' => $userId,
            'projectId' => $rule->project_id ?? 'system',
            'ruleData' => $ruleData,
            'timestamp' => now()->toISOString()
        ]);

        return true;
    }

    /**
     * The user's own rules, newest first; with $projectId only those of that project. The project itself is not loaded: the user
     * may have left it since (OWN-2026-024 S0.39).
     *
     * @return Collection<int, NotificationRule>
     */
    public function getUserRules(string $userId, ?string $projectId = null, ?string $eventKey = null, ?bool $isEnabled = null): Collection
    {
        $query = NotificationRule::query()->where('user_id', $userId);
        if ($projectId !== null) {
            $query->where('project_id', $projectId);
        }
        if ($eventKey !== null) {
            $query->where('event_key', $eventKey);
        }
        if ($isEnabled !== null) {
            $query->where('is_enabled', $isEnabled);
        }

        return $query->orderByDesc('created_at')->orderByDesc('id')->get();
    }

    /**
     * Bật/tắt quy tắc thông báo
     * 
     * @param string $ruleId
     * @param bool $enabled
     * @param string $userId
     * @return bool
     */
    public function toggleRule(string $ruleId, bool $enabled, string $userId): bool
    {
        $rule = NotificationRule::where('ulid', $ruleId)
            ->where('user_id', $userId)
            ->first();

        if (!$rule) {
            return false;
        }

        $rule->is_enabled = $enabled;
        $rule->save();

        // Dispatch event
        EventBus::dispatch('Notification.Rule.Toggled', [
            'entityId' => $rule->id,
            'ruleId' => $rule->id,
            'actorId' => $userId,
            'userId' => $rule->user_id,
            'projectId' => $rule->project_id ?? 'system',
            'enabled' => $enabled,
            'timestamp' => now()->toISOString()
        ]);

        return true;
    }

    /**
     * Lấy quy tắc áp dụng cho một event cụ thể
     * 
     * @param string $userId
     * @param string $eventKey
     * @param int|null $projectId
     * @param string $priority
     * @param array $eventData
     * @return Collection
     */
    public function getApplicableRules(
        string $userId,
        string $eventKey,
        ?int $projectId = null,
        string $priority = 'normal',
        array $eventData = []
    ): Collection {
        $query = NotificationRule::query()
            ->forUser($userId)
            ->forEventKey($eventKey)
            ->enabled()
            ->where(function ($q) use ($priority) {
                $q->where('min_priority', '<=', $this->getPriorityLevel($priority))
                  ->orWhereNull('min_priority');
            });

        // Lọc theo project - bao gồm cả global rules (project_id = null)
        if ($projectId !== null) {
            $query->where(function ($q) use ($projectId) {
                $q->where('project_id', $projectId)
                  ->orWhereNull('project_id');
            });
        } else {
            $query->whereNull('project_id');
        }

        $rules = $query->get();

        // Lọc theo conditions
        return $rules->filter(function ($rule) use ($eventData) {
            return $rule->evaluateConditions($eventData);
        });
    }

    /**
     * Các sự kiện mà NotificationEventListener khai báo (OWN-2026-024 S0.41). Listener này hiện chưa được đăng ký ở đâu,
     * nên quy tắc lưu được nhưng chưa sự kiện nào tự gửi thông báo.
     *
     * @return list<array{event_key: string, label: string}>
     */
    public function getAvailableEvents(): array
    {
        $events = [
            'Project.Task.Completed' => 'Công việc hoàn thành',
            'Project.Task.Ready' => 'Công việc sẵn sàng thực hiện',
            'Project.Project.ProgressUpdated' => 'Tiến độ dự án thay đổi',
            'Project.Component.ProgressUpdated' => 'Tiến độ hạng mục thay đổi',
            'ChangeRequest.ChangeRequest.Approved' => 'Yêu cầu thay đổi được duyệt',
            'ChangeRequest.ChangeRequest.Rejected' => 'Yêu cầu thay đổi bị từ chối',
            'ChangeRequest.ChangeRequest.Submitted' => 'Yêu cầu thay đổi được gửi duyệt',
            'Document.Document.Approved' => 'Tài liệu được duyệt',
            'Document.Document.Created' => 'Tài liệu mới',
        ];

        return array_map(static fn (string $key, string $label): array => ['event_key' => $key, 'label' => $label], array_keys($events), $events);
    }

    /**
     * Tạo quy tắc mặc định cho user mới
     * 
     * @param string $userId
     * @return Collection
     */
    public function createDefaultRules(string $userId): Collection
    {
        $defaultRules = [
            [
                'user_id' => $userId,
                'event_key' => 'Task.Assigned',
                'min_priority' => 'normal',
                'channels' => ['inapp', 'email'],
                'description' => 'Thông báo khi được giao task mới'
            ],
            [
                'user_id' => $userId,
                'event_key' => 'Project.StatusChanged',
                'min_priority' => 'normal',
                'channels' => ['inapp'],
                'description' => 'Thông báo khi trạng thái dự án thay đổi'
            ],
            [
                'user_id' => $userId,
                'event_key' => 'ChangeRequest.Approved',
                'min_priority' => 'normal',
                'channels' => ['inapp', 'email'],
                'description' => 'Thông báo khi yêu cầu thay đổi được phê duyệt'
            ],
            [
                'user_id' => $userId,
                'event_key' => 'Document.Approved',
                'min_priority' => 'normal',
                'channels' => ['inapp'],
                'description' => 'Thông báo khi tài liệu được phê duyệt'
            ]
        ];

        $rules = collect();
        foreach ($defaultRules as $ruleData) {
            $rules->push($this->createRule($ruleData));
        }

        return $rules;
    }

    /**
     * Validate channels
     * 
     * @param array $channels
     * @throws InvalidArgumentException
     */
    private function validateChannels(array $channels): void
    {
        $validChannels = ['inapp', 'email', 'webhook'];
        
        foreach ($channels as $channel) {
            if (!in_array($channel, $validChannels)) {
                throw new InvalidArgumentException("Invalid channel: {$channel}");
            }
        }
    }

    /**
     * Validate conditions
     * 
     * @param array $conditions
     * @throws InvalidArgumentException
     */
    private function validateConditions(array $conditions): void
    {
        // Validate cấu trúc conditions
        // Ví dụ: ['field' => 'project_status', 'operator' => '=', 'value' => 'active']
        foreach ($conditions as $condition) {
            if (!isset($condition['field']) || !isset($condition['operator']) || !isset($condition['value'])) {
                throw new InvalidArgumentException('Invalid condition structure');
            }
            
            $validOperators = ['=', '!=', '>', '<', '>=', '<=', 'in', 'not_in', 'contains'];
            if (!in_array($condition['operator'], $validOperators)) {
                throw new InvalidArgumentException("Invalid operator: {$condition['operator']}");
            }
        }
    }

    /**
     * Chuyển đổi priority thành level số
     * 
     * @param string $priority
     * @return int
     */
    private function getPriorityLevel(string $priority): int
    {
        $levels = [
            'low' => 1,
            'normal' => 2,
            'critical' => 3
        ];

        return $levels[$priority] ?? 2;
    }

    /**
     * Resolve tenant ID from input or current user
     */
    private function resolveTenantId(array $data): ?string
    {
        if (!empty($data['tenant_id'])) {
            return (string) $data['tenant_id'];
        }

        $tenant = AuthHelper::user()?->tenant_id;
        if ($tenant) {
            return (string) $tenant;
        }

        if (!empty($data['user_id'])) {
            $user = User::find($data['user_id']);
            return $user ? (string) $user->tenant_id : null;
        }

        return null;
    }
}
