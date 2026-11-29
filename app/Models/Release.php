<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * A release pull request from a project's work branch to its release branch.
 *
 * @property int $id
 * @property int $project_id
 * @property int|null $milestone_id
 * @property int $number
 * @property string $title
 * @property string $tag
 * @property string|null $notes
 * @property string $state open, merged or closed
 * @property string|null $head_sha
 * @property list<array{name: string, state: string}>|null $checks
 * @property Carbon|null $merged_at
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
class Release extends Model
{
    protected $guarded = [];

    protected function casts(): array
    {
        return ['checks' => 'array', 'merged_at' => 'datetime'];
    }

    /** @return BelongsTo<Project, $this> */
    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class);
    }

    /** @return BelongsTo<Milestone, $this> */
    public function milestone(): BelongsTo
    {
        return $this->belongsTo(Milestone::class);
    }

    public function url(): string
    {
        return "https://github.com/{$this->project->repo}/pull/{$this->number}";
    }
}
