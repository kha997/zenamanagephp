<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\ChangeRequest;
use App\Models\Ncr;
use App\Models\Notification;
use App\Models\Project;
use App\Models\QcInspection;
use App\Models\Rfi;
use App\Models\SiteDiary;
use App\Models\Submittal;
use App\Models\Task;
use App\Models\User;
use App\Support\InspectionAuthority;
use App\Support\SiteDiaryReviewers;
use App\Support\VisibleRecordScope;
use App\Support\VisibleTaskScope;
use Illuminate\Support\Facades\Log;

/**
 * OWN-2026-024 S0.48 — in-app notices of construction work: a task given or blocked, a site diary sent, approved or returned,
 * an inspection given or moved to another day, an RFI given or answered.
 *
 * Called by the controllers behind the screens after the change is stored, never by a model event: importing a thousand tasks
 * must not write a thousand notices. Only an active person of the same company who can open the record is told, never the one
 * who acted. A notice that fails is logged; the change it tells about stays. In-app only: these event keys are not among those
 * NotificationSlackObserver forwards.
 */
class SiteWorkNotices
{
    public function taskAssigned(string $taskId, string $assigneeId, string $actorId): void
    {
        $this->quietly('task.assigned', $taskId, function () use ($taskId, $assigneeId, $actorId): void {
            $task = Task::query()->findOrFail($taskId);
            $due = $task->getAttribute('end_date');
            $this->tell($assigneeId, $actorId, $task, 'task_assigned', 'task.assigned', 'Bạn được giao việc: ' . $this->taskName($task), $due instanceof \DateTimeInterface ? 'Hạn: ' . $due->format('d/m/Y') : '');
        });
    }

    public function taskBlocked(string $taskId, string $actorId): void
    {
        $this->quietly('task.blocked', $taskId, function () use ($taskId, $actorId): void {
            $task = Task::query()->findOrFail($taskId);
            $project = Project::query()->find($task->getAttribute('project_id'));
            $this->tell($project?->getAttribute('pm_id'), $actorId, $task, 'task_blocked', 'task.blocked', 'Công việc đang vướng: ' . $this->taskName($task), (string) $task->getAttribute('blocker_note'));
        });
    }

    /** The project's manager; when the manager may not approve it (it wrote some of it, or left), the company Owner. */
    public function diarySubmitted(string $diaryId, string $actorId): void
    {
        $this->quietly('site_diary.submitted', $diaryId, function () use ($diaryId, $actorId): void {
            $diary = SiteDiary::query()->findOrFail($diaryId);
            $reviewers = User::query()
                ->where('tenant_id', (string) $diary->getAttribute('tenant_id'))
                ->where('is_active', true)
                ->whereHas('roles.permissions', static fn ($query) => $query->where('name', 'site_diary.approve'))
                ->get()
                ->filter(static fn (User $user): bool => SiteDiaryReviewers::approvable($user, [$diary]) !== []);
            $project = $diary->getRelationValue('project');
            $pmId = $project instanceof Project ? (string) $project->getAttribute('pm_id') : '';
            $manager = $reviewers->filter(static fn (User $user): bool => (string) $user->id === $pmId);
            foreach ($manager->isNotEmpty() ? $manager : $reviewers as $reviewer) {
                $this->tell($reviewer->id, $actorId, $diary, 'site_diary_submitted', 'site_diary.submitted', 'Nhật ký chờ duyệt: ' . $this->diaryName($diary), '');
            }
        });
    }

    public function diaryApproved(string $diaryId, string $actorId): void
    {
        $this->quietly('site_diary.approved', $diaryId, function () use ($diaryId, $actorId): void {
            $diary = SiteDiary::query()->findOrFail($diaryId);
            $this->tell($diary->getAttribute('created_by'), $actorId, $diary, 'site_diary_approved', 'site_diary.approved', 'Nhật ký đã được duyệt: ' . $this->diaryName($diary), '');
        });
    }

    public function diaryReturned(string $diaryId, string $actorId): void
    {
        $this->quietly('site_diary.returned', $diaryId, function () use ($diaryId, $actorId): void {
            $diary = SiteDiary::query()->findOrFail($diaryId);
            $this->tell($diary->getAttribute('created_by'), $actorId, $diary, 'site_diary_returned', 'site_diary.returned', 'Nhật ký bị trả lại: ' . $this->diaryName($diary), 'Lý do: ' . $diary->getAttribute('return_reason'));
        });
    }

    public function inspectionAssigned(string $inspectionId, string $actorId): void
    {
        $this->inspection($inspectionId, $actorId, 'inspection_assigned', 'inspection.assigned', 'Bạn được giao kiểm tra: ');
    }

    public function inspectionRescheduled(string $inspectionId, string $actorId): void
    {
        $this->inspection($inspectionId, $actorId, 'inspection_rescheduled', 'inspection.rescheduled', 'Buổi kiểm tra đổi ngày: ');
    }

    public function rfiAssigned(string $rfiId, string $actorId): void
    {
        $this->quietly('rfi.assigned', $rfiId, function () use ($rfiId, $actorId): void {
            $rfi = Rfi::query()->findOrFail($rfiId);
            $this->tell($rfi->getAttribute('assigned_to'), $actorId, $rfi, 'rfi_assigned', 'rfi.assigned', 'Bạn được giao trả lời RFI: ' . $rfi->getAttribute('title'), (string) $rfi->getAttribute('rfi_number'));
        });
    }

    /** Whoever wrote the RFI and whoever asked, if that is somebody else. */
    public function rfiAnswered(string $rfiId, string $actorId): void
    {
        $this->quietly('rfi.answered', $rfiId, function () use ($rfiId, $actorId): void {
            $rfi = Rfi::query()->findOrFail($rfiId);
            foreach (array_unique([(string) $rfi->getAttribute('created_by'), (string) $rfi->getAttribute('asked_by')]) as $recipient) {
                $this->tell($recipient, $actorId, $rfi, 'rfi_answered', 'rfi.answered', 'RFI đã được trả lời: ' . $rfi->getAttribute('title'), (string) $rfi->getAttribute('rfi_number'));
            }
        });
    }

    /**
     * The page of the record inside the app, or null when this person could not open it (the notice then leads to the list of
     * notices, not to a refusal). The same conditions as the page: its route permission and the rule for one record.
     */
    public static function linkFor(User $user, Task|SiteDiary|QcInspection|Ncr|Rfi|Submittal|ChangeRequest $record): ?string
    {
        $id = (string) $record->getKey();
        if ((string) $user->tenant_id !== (string) $record->getAttribute('tenant_id')) {
            return null;
        }
        [$opens, $route, $parameters] = match (true) {
            $record instanceof Task => [VisibleTaskScope::allowsFor($user, $id), 'app.tasks.show', ['task' => $id]],
            $record instanceof SiteDiary => [$user->hasPermission('site_diary.view') && VisibleRecordScope::siteDiary($user, $record), 'operator.site-diaries.show', ['id' => $id]],
            $record instanceof QcInspection => [self::opensInspection($user, $id), 'operator.inspections.show', ['id' => $id]],
            $record instanceof Ncr => [self::opensDefect($user, $record), 'operator.inspections.ncrs.show', ['inspection' => (string) $record->getAttribute('inspection_id'), 'ncr' => $id]],
            $record instanceof Rfi => [$user->hasPermission('rfi.view') && Rfi::query()->whereKey($id)->tap(static fn ($query) => VisibleRecordScope::listRfis($query, $user))->exists(), 'operator.rfis.show', ['id' => $id]],
            $record instanceof Submittal => [$user->hasPermission('submittal.view') && Submittal::query()->whereKey($id)->tap(static fn ($query) => VisibleRecordScope::listSubmittals($query, $user))->exists(), 'operator.submittals.show', ['id' => $id]],
            $record instanceof ChangeRequest => [$user->hasPermission('change-request.view') && ChangeRequest::query()->whereKey($id)->tap(static fn ($query) => VisibleRecordScope::listChangeRequests($query, $user))->exists(), 'operator.change-requests.show', ['id' => $id]],
        };

        return $opens ? route($route, $parameters, false) : null;
    }

    private static function opensInspection(User $user, string $inspectionId): bool
    {
        return $user->hasPermission('inspection.view')
            && QcInspection::query()->whereKey($inspectionId)->tap(static fn ($query) => InspectionAuthority::listInspections($query, $user))->exists();
    }

    private static function opensDefect(User $user, Ncr $ncr): bool
    {
        $inspection = QcInspection::query()->find($ncr->getAttribute('inspection_id'));

        return $inspection instanceof QcInspection && self::opensInspection($user, (string) $inspection->getKey())
            && Ncr::query()->whereKey($ncr->getKey())->tap(static fn ($query) => InspectionAuthority::listDefects($query, $user, $inspection))->exists();
    }

    private function inspection(string $inspectionId, string $actorId, string $type, string $eventKey, string $prefix): void
    {
        $this->quietly($eventKey, $inspectionId, function () use ($inspectionId, $actorId, $type, $eventKey, $prefix): void {
            $inspection = QcInspection::query()->findOrFail($inspectionId);
            $day = $inspection->getAttribute('inspection_date');
            $this->tell($inspection->getAttribute('inspector_id'), $actorId, $inspection, $type, $eventKey, $prefix . $inspection->getAttribute('title'), $day instanceof \DateTimeInterface ? 'Ngày kiểm tra: ' . $day->format('d/m/Y') : '');
        });
    }

    private function tell(mixed $recipientId, string $actorId, Task|SiteDiary|QcInspection|Rfi $record, string $type, string $eventKey, string $title, string $body): void
    {
        $recipient = $recipientId === null || $recipientId === '' ? null : User::query()->where('is_active', true)->find((string) $recipientId);
        if (!$recipient instanceof User || (string) $recipient->id === $actorId) {
            return;
        }
        $link = self::linkFor($recipient, $record);
        if ($link === null) {
            return;
        }
        $projectId = $record instanceof QcInspection ? InspectionAuthority::project($record)?->getKey() : $record->getAttribute('project_id');
        Notification::query()->create([
            'tenant_id' => (string) $record->getAttribute('tenant_id'),
            'user_id' => (string) $recipient->id,
            'type' => $type,
            'priority' => Notification::PRIORITY_NORMAL,
            'title' => mb_substr($title, 0, 255), // notifications.title is VARCHAR(255)
            'body' => $body === '' ? null : $body,
            'link_url' => $link,
            'channel' => Notification::CHANNEL_INAPP,
            'event_key' => $eventKey,
            'project_id' => $projectId,
            'data' => ['record_id' => (string) $record->getKey(), 'actor_id' => $actorId],
        ]);
    }

    /** @param \Closure(): void $send */
    private function quietly(string $eventKey, string $recordId, \Closure $send): void
    {
        try {
            $send();
        } catch (\Throwable $e) {
            Log::error('site_work.notification_failed', ['event_key' => $eventKey, 'record_id' => $recordId, 'error' => $e->getMessage()]);
        }
    }

    private function taskName(Task $task): string
    {
        return (string) ($task->getAttribute('name') ?: $task->getAttribute('title'));
    }

    /** By its day and project: the diary number of the system is long and says nothing to a person. */
    private function diaryName(SiteDiary $diary): string
    {
        $day = $diary->getAttribute('diary_date');
        $project = $diary->getRelationValue('project');

        return ($day instanceof \DateTimeInterface ? 'ngày ' . $day->format('d/m/Y') : (string) $diary->getAttribute('diary_number'))
            . ($project instanceof Project ? ' – ' . $project->getAttribute('name') : '');
    }
}
