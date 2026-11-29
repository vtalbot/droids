<?php

namespace App\Models;

use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property int $id
 * @property int $droid_id
 * @property int|null $task_id
 * @property int|null $parent_run_id the run that spawned it
 * @property int $depth
 * @property string|null $tree_state null, waiting (for its children) or continued (a later run carries on)
 * @property int|null $project_id
 * @property int|null $subscription_id
 * @property int|null $worker_id
 * @property string $kind
 * @property bool $autonomous started by the factory, not asked by the person
 * @property string|null $model the model id the worker ran it on
 * @property string|null $topic
 * @property string|null $input
 * @property string $status
 * @property string|null $branch
 * @property int|null $pr_number
 * @property int $attempts
 * @property string|null $summary
 * @property string|null $error
 * @property string|null $log
 * @property float $cost
 * @property int $tokens_in
 * @property int $tokens_out
 * @property CarbonInterface|null $started_at
 * @property CarbonInterface|null $heartbeat_at
 * @property CarbonInterface|null $finished_at
 * @property-read Droid $droid
 * @property-read Task|null $task
 * @property-read Project|null $project
 * @property-read Subscription|null $subscription
 * @property-read Worker|null $worker
 */
class Run extends Model
{
    public const ACTIVE = ['queued', 'running'];

    /** Runs that answer in a conversation instead of building a task. */
    public const ASK_KINDS = ['chat', 'plan', 'propose', 'reflect', 'design', 'recruit', 'triage', 'suggest', 'unblock', 'answer', 'orchestrate', 'decide', 'consult', 'brief', 'meeting'];

    /** Runs a droid does on a task: build it, fix it after a review, or review its pull request. */
    public const TASK_KINDS = ['build', 'fix', 'review'];

    /** Keep the stored log to its last 64 KB. */
    public const LOG_LIMIT = 65536;

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'cost' => 'float',
            'autonomous' => 'boolean',
            'started_at' => 'datetime',
            'heartbeat_at' => 'datetime',
            'finished_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<Droid, $this> */
    public function droid(): BelongsTo
    {
        return $this->belongsTo(Droid::class);
    }

    /** @return BelongsTo<Task, $this> */
    public function task(): BelongsTo
    {
        return $this->belongsTo(Task::class);
    }

    /** @return BelongsTo<Project, $this> */
    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class);
    }

    /** Builds and fixes change the code and push to the task's branch. */
    public function isBuild(): bool
    {
        return in_array($this->kind, ['build', 'fix'], true);
    }

    public function isReview(): bool
    {
        return $this->kind === 'review';
    }

    /** Plan, propose, reflect, design, recruit and chat answer in a conversation instead of working on a task. */
    public function isConversation(): bool
    {
        return in_array($this->kind, self::ASK_KINDS, true);
    }

    /** @return BelongsTo<Run, $this> */
    public function parent(): BelongsTo
    {
        return $this->belongsTo(Run::class, 'parent_run_id');
    }

    /** @return BelongsTo<Subscription, $this> */
    public function subscription(): BelongsTo
    {
        return $this->belongsTo(Subscription::class);
    }

    /** @return BelongsTo<Worker, $this> */
    public function worker(): BelongsTo
    {
        return $this->belongsTo(Worker::class);
    }

    public function appendLog(string $text): void
    {
        $log = ($this->log ?? '').$text;
        $this->log = strlen($log) > self::LOG_LIMIT ? substr($log, -self::LOG_LIMIT) : $log;
    }
}
