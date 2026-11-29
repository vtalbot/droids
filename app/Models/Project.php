<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property string $slug
 * @property string $name
 * @property string $repo
 * @property string $board
 * @property string $color
 * @property int|null $github_installation_id
 * @property int|null $github_repo_id
 * @property Carbon|null $synced_at
 * @property array<string, mixed>|null $stats
 * @property array<string, mixed>|null $cloud_snapshot
 * @property string|null $cloud_application_id
 * @property Carbon|null $cloud_synced_at
 * @property string|null $memory
 * @property int|null $memory_droid_id
 * @property Carbon|null $memory_updated_at
 * @property string|null $domain the domain whose DNS the project manages on Cloudflare
 * @property string|null $resend_domain_id
 * @property bool $auto_triage the project's Planner triages the Ideas column
 * @property bool $auto_build idle builders on the project take cards from Ready for droids
 * @property bool $auto_merge the autopilot merges approved pull requests with passing checks
 * @property bool $auto_plan the Product Owner plans cards and the Producer proposes what comes next, on their own
 * @property string $work_branch card pull requests merge here (develop by default)
 * @property string|null $release_branch releases merge here; null is the repository's default branch
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
class Project extends Model
{
    protected $guarded = [];

    /** @var array<string, mixed> */
    protected $attributes = ['work_branch' => 'develop', 'auto_plan' => true];

    protected function casts(): array
    {
        return [
            'stats' => 'array',
            'cloud_snapshot' => 'array',
            'synced_at' => 'datetime',
            'cloud_synced_at' => 'datetime',
            'memory_updated_at' => 'datetime',
            'auto_triage' => 'boolean',
            'auto_build' => 'boolean',
            'auto_merge' => 'boolean',
            'auto_plan' => 'boolean',
        ];
    }

    /** @return BelongsTo<GithubInstallation, $this> */
    public function installation(): BelongsTo
    {
        return $this->belongsTo(GithubInstallation::class, 'github_installation_id');
    }

    public function isLinked(): bool
    {
        return $this->github_installation_id !== null;
    }

    /** @return array{0: string, 1: string} */
    public function ownerAndName(): array
    {
        [$owner, $name] = explode('/', $this->repo, 2);

        return [$owner, $name];
    }

    /** @return HasMany<DesignFile, $this> */
    public function designFiles(): HasMany
    {
        return $this->hasMany(DesignFile::class)->orderBy('path');
    }

    /** @return HasMany<Milestone, $this> */
    public function milestones(): HasMany
    {
        // The roadmap runs by due date; milestones without one come last, in the order they were added.
        return $this->hasMany(Milestone::class)->orderByRaw('due_on is null')->orderBy('due_on')->orderBy('position');
    }

    /** Make the soonest-due planned milestone the active one when none is. */
    public function ensureActiveMilestone(): void
    {
        if ($this->milestones()->where('state', 'active')->exists()) {
            return;
        }
        $this->milestones()->where('state', 'planned')->first()?->update(['state' => 'active']);
    }

    /** @return HasMany<Release, $this> */
    public function releases(): HasMany
    {
        return $this->hasMany(Release::class)->orderByDesc('id');
    }

    /** @return HasMany<Task, $this> */
    public function tasks(): HasMany
    {
        return $this->hasMany(Task::class);
    }

    /** @return HasMany<Droid, $this> */
    public function droids(): HasMany
    {
        return $this->hasMany(Droid::class);
    }
}
