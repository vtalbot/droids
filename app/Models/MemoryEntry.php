<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * One fact in the droids' scoped memory (see App\Runs\Memory::visible).
 *
 * @property int $id
 * @property string $scope project, department, level or droid
 * @property int|null $project_id
 * @property string|null $department
 * @property int $level droids read it at this level and above
 * @property int|null $droid_id
 * @property int|null $author_id
 * @property string $text
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
class MemoryEntry extends Model
{
    protected $table = 'memories';

    protected $guarded = [];

    public const SCOPES = ['project', 'department', 'level', 'droid'];

    /** @return BelongsTo<Project, $this> */
    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class);
    }

    /** @return BelongsTo<Droid, $this> */
    public function author(): BelongsTo
    {
        return $this->belongsTo(Droid::class, 'author_id');
    }
}
