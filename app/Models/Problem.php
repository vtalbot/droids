<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * A problem a droid hit, waiting for its manager's daily meeting to find the
 * root cause and a fix that stops it coming back (see App\Factory\Meetings).
 *
 * @property int $id
 * @property int|null $project_id
 * @property int|null $droid_id who hit it
 * @property int|null $owner_id the manager whose meeting takes it
 * @property string $kind failed, escalation, request or recurring
 * @property string $summary
 * @property string $signature
 * @property int $occurrences
 * @property string $status open, fixed, escalated or dismissed
 * @property array<string, mixed>|null $fix
 * @property list<array{unit: string, note: string, at: string}>|null $history
 * @property int|null $meeting_id
 * @property int|null $recurs_id
 * @property Carbon|null $fixed_at
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
class Problem extends Model
{
    protected $guarded = [];

    protected function casts(): array
    {
        return ['fix' => 'array', 'history' => 'array', 'fixed_at' => 'datetime'];
    }

    /** @return BelongsTo<Project, $this> */
    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class);
    }

    /** @return BelongsTo<Droid, $this> */
    public function droid(): BelongsTo
    {
        return $this->belongsTo(Droid::class);
    }

    /** @return BelongsTo<Droid, $this> */
    public function owner(): BelongsTo
    {
        return $this->belongsTo(Droid::class, 'owner_id');
    }

    /** @return BelongsTo<Meeting, $this> */
    public function meeting(): BelongsTo
    {
        return $this->belongsTo(Meeting::class);
    }
}
