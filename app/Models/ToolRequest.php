<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * A tool a manager wants for a droid that is not in the catalog: the person
 * grants it (with an allowed-tools pattern) or dismisses it.
 *
 * @property int $id
 * @property int|null $droid_id
 * @property int|null $requested_by_id
 * @property int|null $project_id
 * @property int|null $problem_id
 * @property string $tool
 * @property string $reason
 * @property string $status open, granted or dismissed
 * @property string|null $grant
 * @property Carbon|null $decided_at
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
class ToolRequest extends Model
{
    protected $guarded = [];

    protected function casts(): array
    {
        return ['decided_at' => 'datetime'];
    }

    /** @return BelongsTo<Droid, $this> */
    public function droid(): BelongsTo
    {
        return $this->belongsTo(Droid::class);
    }

    /** @return BelongsTo<Droid, $this> */
    public function requestedBy(): BelongsTo
    {
        return $this->belongsTo(Droid::class, 'requested_by_id');
    }

    /** @return BelongsTo<Project, $this> */
    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class);
    }
}
