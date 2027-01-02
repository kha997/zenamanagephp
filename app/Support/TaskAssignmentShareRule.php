<?php

declare(strict_types=1);

namespace App\Support;

/**
 * OWN-2026-024 M4: the one rule both TaskAssignment models enforce on write — a row may not be created, nor its share
 * changed, to "unrecorded" (NULL or blank). Kept outside App\Services so the models do not depend on the Services layer
 * (deptrac: Models depend on nothing); App\Services\TaskAssignmentShares::assertRecorded() delegates here.
 */
final class TaskAssignmentShareRule
{
    /** @throws \LogicException when a new assignment row would be written without a recorded share (M4) */
    public static function assertRecorded(mixed $percent): void
    {
        if ($percent === null || $percent === '') {
            throw new \LogicException('OWN-2026-024 M4: a task assignment cannot be created without a recorded split_percent.');
        }
    }
}
