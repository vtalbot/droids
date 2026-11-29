<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * A problem a droid could not solve, handed up the hierarchy with its options
 * until a seat with the authority decides (see App\Factory\Escalations).
 *
 * @property int $id
 * @property int $project_id
 * @property int|null $task_id
 * @property int|null $from_droid_id
 * @property int|null $to_droid_id the seat deciding it now
 * @property string|null $department the department the work belongs to
 * @property string $kind stuck, question, blocked or review
 * @property string $problem
 * @property string|null $tried
 * @property list<array{option: string, tradeoffs?: string}>|null $options
 * @property int|null $recommend index into options
 * @property list<array{droid: int, unit: string, level: int|null, note?: string, at: string}>|null $history
 * @property array{droid: int, unit: string, question: string, answer?: string}|null $consult
 * @property array<string, mixed>|null $decision
 * @property string $status open, deciding, consulting, decided, parked or reserved (waits for the person)
 * @property string $signature
 * @property int|null $run_id
 * @property Carbon|null $routed_at
 * @property Carbon|null $decided_at
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
class Escalation extends Model
{
    /** Still waiting for a decision. */
    public const PENDING = ['open', 'deciding', 'consulting'];

    /** Waiting for someone: a seat, or the person on a reserved matter. Cards with one are not built. */
    public const HOLDING = [...self::PENDING, 'reserved'];

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'options' => 'array',
            'history' => 'array',
            'consult' => 'array',
            'decision' => 'array',
            'routed_at' => 'datetime',
            'decided_at' => 'datetime',
        ];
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

    /** @return BelongsTo<Droid, $this> */
    public function from(): BelongsTo
    {
        return $this->belongsTo(Droid::class, 'from_droid_id');
    }

    /** @return BelongsTo<Droid, $this> */
    public function to(): BelongsTo
    {
        return $this->belongsTo(Droid::class, 'to_droid_id');
    }

    /** @return BelongsTo<Run, $this> */
    public function run(): BelongsTo
    {
        return $this->belongsTo(Run::class);
    }

    /** @return list<int> droids this escalation already passed through, the one that raised it first */
    public function passedThrough(): array
    {
        return array_values(array_unique(array_filter([$this->from_droid_id, ...array_column($this->history ?? [], 'droid')])));
    }
}
