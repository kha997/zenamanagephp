<?php

declare(strict_types=1);

namespace App\Support;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;

/**
 * OWN-2026-024 S0.56: who created, changed or deleted a project, with the values, in audit_logs.
 *
 * Call it inside the transaction of the change, so that the change and its row are stored together or not at all. A change of
 * the project manager also has its own row (ProjectPmAssignment). Progress and cost worked out by the system are not recorded.
 */
final class ProjectAudit
{
    public const CREATED = 'project.created';

    public const UPDATED = 'project.updated';

    public const DELETED = 'project.deleted';

    private const NUMBERS = ['budget_total', 'budget_planned', 'budget_actual', 'actual_cost', 'estimated_hours', 'actual_hours', 'progress', 'completion_percentage'];

    private const FIELDS = ['name', 'code', 'description', 'status', 'budget_total', 'start_date', 'end_date', 'client_id', 'pm_id'];

    public static function created(string $actorId, Model $project, string $source): void
    {
        self::write($actorId, $project, self::CREATED, null, self::summary($project), $source);
    }

    public static function deleted(string $actorId, Model $project, string $source): void
    {
        self::write($actorId, $project, self::DELETED, self::summary($project), null, $source);
    }

    /**
     * @param array<string, mixed> $before the project's getAttributes() before it was saved
     * @param array<string, mixed> $meta
     * @param array<string, mixed>|null $after the values to compare; by default what the last save of this model wrote
     */
    public static function updated(string $actorId, Model $project, array $before, string $source, array $meta = [], ?array $after = null): void
    {
        $after ??= Arr::except($project->getChanges(), ['updated_at']);
        // getChanges() of an earlier save stays on the model when this one changed nothing: such values are equal here.
        $changed = array_keys(array_filter($after, static fn (mixed $value, string $key): bool => !self::same($key, $before[$key] ?? null, $value), ARRAY_FILTER_USE_BOTH));
        if ($changed === []) {
            return;
        }

        self::write($actorId, $project, self::UPDATED, Arr::only($before, $changed), Arr::only($after, $changed), $source, $meta);
    }

    /**
     * @param array<string, mixed>|null $old
     * @param array<string, mixed>|null $new
     * @param array<string, mixed> $meta
     */
    private static function write(string $actorId, Model $project, string $action, ?array $old, ?array $new, string $source, array $meta = []): void
    {
        $projectId = (string) $project->getKey();

        DB::table('audit_logs')->insert([
            'user_id' => $actorId,
            'action' => $action,
            'entity_type' => 'project',
            'entity_id' => $projectId,
            'project_id' => $projectId,
            'tenant_id' => (string) $project->getAttribute('tenant_id'),
            'old_data' => $old === null ? null : json_encode($old, JSON_THROW_ON_ERROR),
            'new_data' => $new === null ? null : json_encode($new, JSON_THROW_ON_ERROR),
            'ip_address' => request()->ip(),
            'user_agent' => request()->userAgent(),
            'route' => request()->path(),
            'method' => request()->method(),
            'meta' => json_encode(['source' => $source] + array_filter($meta, static fn (mixed $value): bool => $value !== null), JSON_THROW_ON_ERROR),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    /** The database gives a number back as another type or with other decimals than it was given ("50.00", 50). In a text, "007" and "7" differ. */
    private static function same(string $key, mixed $before, mixed $after): bool
    {
        return $before === $after || (in_array($key, self::NUMBERS, true) && is_numeric($before) && is_numeric($after) && (float) $before === (float) $after);
    }

    /** @return array<string, mixed> */
    private static function summary(Model $project): array
    {
        return array_filter(Arr::only($project->getAttributes(), self::FIELDS), static fn (mixed $value): bool => $value !== null);
    }
}
