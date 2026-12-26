<?php declare(strict_types=1);

namespace Src\CoreProject\Resources;

use App\Http\Resources\BaseApiResource;

/**
 * Task Assignment API Resource
 * Transform TaskAssignment model data for API responses
 */
class TaskAssignmentResource extends BaseApiResource
{
    /**
     * Transform the resource into an array.
     *
     * @param  \Illuminate\Http\Request  $request
     * @return array
     */
    public function toArray($request): array
    {
        return [
            'id' => $this->id,
            'ulid' => $this->formatUlid($this->ulid),
            'task_id' => $this->task_id,
            'user_id' => $this->user_id,
            // OWN-2026-024 SPLIT-PERCENT: the stored column is split_percent; `split_percentage` is kept as the existing
            // response key (compatibility) and now carries the stored value instead of an always-empty attribute.
            'split_percent' => $this->formatDecimal($this->split_percent),
            'split_percentage' => $this->formatDecimal($this->split_percent),
            'assigned_at' => $this->formatDateTime($this->assigned_at),
            'created_at' => $this->formatDateTime($this->created_at),
            'updated_at' => $this->formatDateTime($this->updated_at),
            
            // Relationships
            'task' => $this->includeRelationship('task', TaskResource::class),
            'user' => $this->includeRelationship('user', UserResource::class),
            
            // Computed properties
            'estimated_hours' => $this->formatDecimal($this->getEstimatedHours()),
            'actual_hours' => $this->formatDecimal($this->getActualHours()),
        ];
    }
    
    /**
     * Get estimated hours for this assignment
     */
    private function getEstimatedHours(): ?float
    {
        // OWN-2026-024 M4: an unrecorded share is unknown, so this assignment's hours are unknown too (never 0).
        if ($this->split_percent === null) {
            return null;
        }
        if (!$this->task || !$this->task->estimated_hours) {
            return 0.0;
        }
        
        return (float) ($this->task->estimated_hours * $this->split_percent / 100);
    }
    
    /**
     * Get actual hours for this assignment
     */
    private function getActualHours(): ?float
    {
        // OWN-2026-024 M4: an unrecorded share is unknown, so this assignment's hours are unknown too (never 0).
        if ($this->split_percent === null) {
            return null;
        }
        if (!$this->task || !$this->task->actual_hours) {
            return 0.0;
        }
        
        return (float) ($this->task->actual_hours * $this->split_percent / 100);
    }
}