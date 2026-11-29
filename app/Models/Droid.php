<?php

namespace App\Models;

use App\Factory\Hierarchy;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property string $slug
 * @property string $unit
 * @property string $name
 * @property string $provider
 * @property string $model
 * @property string $role
 * @property int|null $level 0 executor … 5 CEO, null for staff (see Hierarchy)
 * @property string|null $department engineering, design, qa or product
 * @property bool $temporary a sub-droid spawned for one brief
 * @property int|null $spawned_by_id
 * @property Carbon|null $retired_at when a temporary sub-droid finished its brief
 * @property string $status
 * @property int|null $project_id
 * @property int|null $task_id
 * @property string $step
 * @property float $progress
 * @property int $minutes
 * @property float $cost
 * @property int $seed
 * @property string $autonomy
 * @property string|null $instructions
 * @property list<string>|null $tools catalog keys, or allowed-tools patterns the person granted
 * @property float|null $daily_budget
 */
class Droid extends Model
{
    protected $guarded = [];

    protected static function booted(): void
    {
        // A droid takes its role's seat, unless it was given one.
        static::saving(function (Droid $droid) {
            if (($droid->isDirty('role') || ! $droid->exists) && ! $droid->isDirty('level') && $droid->role) {
                [$level, $department] = Hierarchy::seatFor($droid->role);
                $droid->level = $level;
                if (! $droid->isDirty('department') || $droid->department === null) {
                    $droid->department = $department;
                }
            }
            // Directors and the CEO serve every project.
            if (Hierarchy::isGlobal($droid->level)) {
                $droid->project_id = null;
            }
        });
    }

    protected function casts(): array
    {
        return [
            'progress' => 'float',
            'cost' => 'float',
            'daily_budget' => 'float',
            'temporary' => 'boolean',
            'retired_at' => 'datetime',
            'tools' => 'array',
        ];
    }

    /** The next free unit number for an engine, like CL-07. */
    public static function nextUnit(string $provider): string
    {
        $prefix = $provider === 'claude' ? 'CL' : 'CX';
        $next = self::where('unit', 'like', "{$prefix}-%")->pluck('unit')->map(fn (string $u) => (int) substr($u, 3))->max() + 1;

        return sprintf('%s-%02d', $prefix, $next);
    }

    /** @return BelongsTo<Project, $this> */
    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class);
    }

    /** @return BelongsTo<Task, $this> */
    public function task(): BelongsTo
    {
        return $this->belongsTo(Task::class);
    }

    /** @return HasMany<Activity, $this> */
    public function activities(): HasMany
    {
        return $this->hasMany(Activity::class);
    }

    /** @return HasMany<ChatMessage, $this> */
    public function chatMessages(): HasMany
    {
        return $this->hasMany(ChatMessage::class);
    }
}
