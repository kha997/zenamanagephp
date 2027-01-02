<?php

declare(strict_types=1);

namespace App\Services;

use App\Exceptions\SubmittalTransitionConflictException;
use App\Exceptions\SubmittalTransitionNotAllowedException;
use App\Models\EventRecord;
use App\Models\Notification;
use App\Models\Project;
use App\Models\Submittal;
use App\Models\SubmittalRevision;
use App\Models\User;
use App\Support\DashboardProjectScope;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class SubmittalLifecycleService
{
    /**
     * @param array<string, mixed> $data
     * @param array<string, mixed> $context
     */
    public function updateContent(Submittal $submittal, array $data, array $context): Submittal
    {
        DB::transaction(function () use ($submittal, $data, $context) {
            /** @var Submittal $locked */
            $locked = Submittal::query()
                ->where('id', $submittal->id)
                ->where('tenant_id', $submittal->tenant_id)
                ->lockForUpdate()
                ->firstOrFail();

            if (!in_array($locked->status, [Submittal::STATUS_DRAFT, Submittal::STATUS_REVISING], true)) {
                throw new SubmittalTransitionNotAllowedException(
                    'Chỉ có thể sửa nội dung khi ở trạng thái draft hoặc revising.'
                );
            }

            $allowedFields = array_flip([
                'title',
                'description',
                'submittal_type',
                'specification_section',
                'due_date',
                'contractor',
                'manufacturer',
                'file_url',
                'attachments',
            ]);
            $safeData = array_intersect_key($data, $allowedFields);

            $locked->update($safeData);

            EventRecord::query()->create([
                'tenant_id' => (string) $locked->tenant_id,
                'project_id' => $locked->project_id,
                'aggregate_type' => 'submittal',
                'aggregate_id' => (string) $locked->id,
                'event_key' => 'submittal.content_updated',
                'actor_user_id' => $context['actor_user_id'] ?? null,
                'payload' => ['fields' => array_keys($safeData)],
                'occurred_at' => now(),
            ]);
        });

        return $submittal->fresh();
    }

    /** @param array<string, mixed> $context */
    public function submit(Submittal $submittal, array $context): Submittal
    {
        $isResubmit = false;

        DB::transaction(function () use ($submittal, $context, &$isResubmit) {
            /** @var Submittal $locked */
            $locked = Submittal::query()
                ->where('id', $submittal->id)
                ->where('tenant_id', $submittal->tenant_id)
                ->lockForUpdate()
                ->firstOrFail();

            if (!Submittal::canTransition($locked->status, Submittal::STATUS_SUBMITTED)) {
                throw new SubmittalTransitionNotAllowedException(
                    'Chỉ draft hoặc revising mới submit được.'
                );
            }

            $nextRevisionNo = (int) (SubmittalRevision::query()
                ->where('submittal_id', $locked->id)
                ->max('revision_no')) + 1;

            SubmittalRevision::query()->create([
                'tenant_id' => (string) $locked->tenant_id,
                'submittal_id' => (string) $locked->id,
                'revision_no' => $nextRevisionNo,
                'revision_summary' => $context['revision_summary'] ?? null,
                'title' => $locked->title,
                'description' => $locked->description,
                'file_url' => $locked->file_url,
                'attachment_manifest' => $locked->attachments,
                'submitted_by' => $context['actor_user_id'] ?? null,
                'submitted_at' => now(),
                'created_at' => now(),
            ]);

            $locked->update([
                'status' => Submittal::STATUS_SUBMITTED,
                'current_revision_no' => $nextRevisionNo,
                'submitted_by' => $context['actor_user_id'] ?? $locked->submitted_by,
                'submitted_at' => now(),
            ]);

            EventRecord::query()->create([
                'tenant_id' => (string) $locked->tenant_id,
                'project_id' => $locked->project_id,
                'aggregate_type' => 'submittal',
                'aggregate_id' => (string) $locked->id,
                'event_key' => $nextRevisionNo > 1 ? 'submittal.resubmitted' : 'submittal.submitted',
                'actor_user_id' => $context['actor_user_id'] ?? null,
                'payload' => ['revision_no' => $nextRevisionNo],
                'occurred_at' => now(),
            ]);

            $isResubmit = $nextRevisionNo > 1;
        });

        $fresh = $submittal->fresh();

        if ($isResubmit) {
            $this->notifyLastRejector($fresh, $context['actor_user_id'] ?? null);
        } else {
            $this->notify(
                $fresh,
                // OWN-2026-024 S0.43: the project's PM as before, and whoever can decide; the PM role may not approve.
                fn () => [Project::query()->whereKey($fresh->project_id)->value('pm_id'), ...$this->deciderIds($fresh, 'submittal.approve')],
                'submittal_submitted',
                'Submittal chờ duyệt: ',
                $context['actor_user_id'] ?? null
            );
        }

        return $fresh;
    }

    /** @param array<string, mixed> $context */
    public function approve(Submittal $submittal, array $context): Submittal
    {
        return $this->decide(
            $submittal,
            $context,
            Submittal::STATUS_APPROVED,
            'approved',
            $context['approval_comments'] ?? null
        );
    }

    /** @param array<string, mixed> $context */
    public function reject(Submittal $submittal, array $context): Submittal
    {
        return $this->decide(
            $submittal,
            $context,
            Submittal::STATUS_REJECTED,
            'rejected',
            $context['rejection_reason'] ?? null,
            $context['rejection_comments'] ?? null
        );
    }

    /** @param array<string, mixed> $context */
    private function decide(
        Submittal $submittal,
        array $context,
        string $targetStatus,
        string $decision,
        ?string $comments,
        ?string $decisionComments = null
    ): Submittal {
        DB::transaction(function () use ($submittal, $context, $targetStatus, $decision, $comments, $decisionComments) {
            /** @var Submittal $locked */
            $locked = Submittal::query()
                ->where('id', $submittal->id)
                ->where('tenant_id', $submittal->tenant_id)
                ->lockForUpdate()
                ->firstOrFail();

            if (!Submittal::canTransition($locked->status, $targetStatus)) {
                throw new SubmittalTransitionNotAllowedException(
                    "Chỉ submitted mới có thể chuyển sang {$targetStatus}."
                );
            }

            $revision = SubmittalRevision::query()
                ->where('submittal_id', $locked->id)
                ->where('revision_no', $locked->current_revision_no)
                ->lockForUpdate()
                ->first();

            if (!$revision) {
                throw new SubmittalTransitionConflictException('Không tìm thấy revision đang chờ quyết định.');
            }

            $affected = SubmittalRevision::query()
                ->where('id', $revision->id)
                ->whereNull('decision')
                ->update([
                    'decision' => $decision,
                    'decided_by' => $context['actor_user_id'] ?? null,
                    'decided_at' => now(),
                    'decision_comments' => $decisionComments ?? $comments,
                ]);

            if ($affected === 0) {
                throw new SubmittalTransitionConflictException('Revision đã có quyết định trước đó.');
            }

            $mirror = ['status' => $targetStatus];

            if ($decision === 'approved') {
                $mirror['approved_by'] = $context['actor_user_id'] ?? null;
                $mirror['approved_at'] = now();
                $mirror['approval_comments'] = $comments;
            } else {
                $mirror['rejected_by'] = $context['actor_user_id'] ?? null;
                $mirror['rejected_at'] = now();
                $mirror['rejection_reason'] = $comments;
                $mirror['rejection_comments'] = $decisionComments;
            }

            $locked->update($mirror);

            EventRecord::query()->create([
                'tenant_id' => (string) $locked->tenant_id,
                'project_id' => $locked->project_id,
                'aggregate_type' => 'submittal',
                'aggregate_id' => (string) $locked->id,
                'event_key' => "submittal.{$decision}",
                'actor_user_id' => $context['actor_user_id'] ?? null,
                'payload' => ['revision_no' => $locked->current_revision_no],
                'occurred_at' => now(),
            ]);
        });

        $fresh = $submittal->fresh();

        $this->notify(
            $fresh,
            fn () => [$fresh->submitted_by],
            $decision === 'approved' ? 'submittal_approved' : 'submittal_rejected',
            $decision === 'approved' ? 'Submittal đã được duyệt: ' : 'Submittal bị từ chối: ',
            $context['actor_user_id'] ?? null
        );

        return $fresh;
    }

    /** @param array<string, mixed> $context */
    public function startRevision(Submittal $submittal, array $context): Submittal
    {
        DB::transaction(function () use ($submittal, $context) {
            /** @var Submittal $locked */
            $locked = Submittal::query()
                ->where('id', $submittal->id)
                ->where('tenant_id', $submittal->tenant_id)
                ->lockForUpdate()
                ->firstOrFail();

            if (!Submittal::canTransition($locked->status, Submittal::STATUS_REVISING)) {
                throw new SubmittalTransitionNotAllowedException(
                    'Chỉ rejected mới mở lại để sửa được.'
                );
            }

            $lastRevision = SubmittalRevision::query()
                ->where('submittal_id', $locked->id)
                ->orderByDesc('revision_no')
                ->first();

            $locked->update([
                'status' => Submittal::STATUS_REVISING,
                'title' => $lastRevision->title ?? $locked->title,
                'description' => $lastRevision->description ?? $locked->description,
                'file_url' => $lastRevision->file_url ?? $locked->file_url,
                'attachments' => $lastRevision->attachment_manifest ?? $locked->attachments,
            ]);

            EventRecord::query()->create([
                'tenant_id' => (string) $locked->tenant_id,
                'project_id' => $locked->project_id,
                'aggregate_type' => 'submittal',
                'aggregate_id' => (string) $locked->id,
                'event_key' => 'submittal.revision_started',
                'actor_user_id' => $context['actor_user_id'] ?? null,
                'payload' => [],
                'occurred_at' => now(),
            ]);
        });

        return $submittal->fresh();
    }

    private function notifyLastRejector(Submittal $submittal, ?string $actorUserId): void
    {
        $this->notify(
            $submittal,
            function () use ($submittal, $actorUserId): array {
                $rejector = SubmittalRevision::query()
                    ->where('submittal_id', $submittal->id)
                    ->where('decision', 'rejected')
                    ->orderByDesc('revision_no')
                    ->value('decided_by');

                // Whoever rejected it last, also when that person sends it again; if that person can no longer reject,
                // everybody who can approve except the sender.
                $rejectors = array_map(strtolower(...), $this->deciderIds($submittal, 'submittal.reject'));

                return in_array(strtolower((string) $rejector), $rejectors, true)
                    ? [$rejector]
                    : self::without($this->deciderIds($submittal, 'submittal.approve'), $actorUserId);
            },
            'submittal_resubmitted',
            'Submittal đã được nộp lại: '
        );
    }

    /**
     * The people who can take this decision (submittal.approve or submittal.reject) on the submittal: active, of the company,
     * holding the permission and seeing the project (the rules of SubmittalPolicy and VisibleRecordScope).
     *
     * @return list<string>
     */
    private function deciderIds(Submittal $submittal, string $permission): array
    {
        return User::query()
            ->where('tenant_id', (string) $submittal->tenant_id)
            ->where('is_active', true)
            ->whereHas('roles.permissions', static fn ($query) => $query->where('name', $permission))
            ->get()
            ->filter(static fn (User $user): bool => $user->hasPermission($permission)
                && DashboardProjectScope::allows($user, (string) $submittal->project_id))
            ->map(static fn (User $user): string => (string) $user->id)
            ->values()
            ->all();
    }

    /**
     * The ids without $excluded and without empty ones, each person once; ids are compared as MySQL does, whatever their case.
     *
     * @param array<int, mixed> $ids
     * @return list<string>
     */
    private static function without(array $ids, mixed $excluded): array
    {
        $kept = [];
        foreach ($ids as $id) {
            $kept[strtolower((string) $id)] ??= (string) $id;
        }
        unset($kept[''], $kept[strtolower((string) $excluded)]);

        return array_values($kept);
    }

    /**
     * Runs after the workflow transaction has committed: resolving the recipients and creating the notices are both
     * best-effort, a failure is logged and never fails the transition, nor keeps the other people from being told. Each
     * person gets one notice, and $actorUserId, when given, gets none.
     *
     * @param callable(): array<int, mixed> $resolveRecipients
     */
    private function notify(
        Submittal $submittal,
        callable $resolveRecipients,
        string $type,
        string $titlePrefix,
        ?string $actorUserId = null
    ): void {
        try {
            $recipientIds = self::without($resolveRecipients(), $actorUserId);
        } catch (\Throwable $e) {
            $this->logNoticeFailure($submittal, $e);

            return;
        }

        foreach ($recipientIds as $recipientId) {
            try {
                Notification::query()->create([
                    'tenant_id' => (string) $submittal->tenant_id,
                    'user_id' => $recipientId,
                    'type' => $type,
                    'title' => $titlePrefix . $submittal->submittal_number,
                    'body' => $submittal->title,
                    'link_url' => ($recipient = User::query()->find($recipientId)) instanceof User ? SiteWorkNotices::linkFor($recipient, $submittal) : null,
                    'project_id' => $submittal->project_id,
                ]);
            } catch (\Throwable $e) {
                $this->logNoticeFailure($submittal, $e);
            }
        }
    }

    private function logNoticeFailure(Submittal $submittal, \Throwable $e): void
    {
        Log::error('submittal.notification_failed', [
            'submittal_id' => $submittal->id,
            'error' => $e->getMessage(),
        ]);
    }
}
