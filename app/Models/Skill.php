<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * A skill file a manager wrote for its reports, placed in .claude/skills when
 * they run (see App\Factory\Skills).
 *
 * @property int $id
 * @property string $name
 * @property string $description
 * @property string $body
 * @property string $scope droid, department or project
 * @property int|null $project_id
 * @property string|null $department
 * @property int|null $droid_id
 * @property int|null $author_id
 * @property int|null $problem_id
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
class Skill extends Model
{
    protected $guarded = [];

    /** @return BelongsTo<Droid, $this> */
    public function author(): BelongsTo
    {
        return $this->belongsTo(Droid::class, 'author_id');
    }

    /** @return BelongsTo<Droid, $this> */
    public function droid(): BelongsTo
    {
        return $this->belongsTo(Droid::class);
    }

    /** @return BelongsTo<Project, $this> */
    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class);
    }
}
