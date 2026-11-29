<?php

namespace App\Factory;

use App\GitHub\RepositoryWriter;
use App\Models\Activity;
use App\Models\ChatMessage;
use App\Models\Droid;
use App\Models\Milestone;
use App\Models\Project;
use App\Models\Release;
use App\Models\Task;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

/**
 * Takes a project's work branch (develop) to its release branch (main): once
 * every card of a milestone is merged, it opens a release pull request with
 * notes, and once its checks pass it merges it with a merge commit and tags it.
 * The milestone ships when its release merges, or right away when its work
 * already reached the release branch (cards merged before develop existed).
 */
class Releases
{
    /** Minutes a release without any checks waits before it merges, so CI has time to start. */
    public const NO_CHECKS_WAIT = 10;

    /** Minutes between two looks at a finished milestone whose work is already released. */
    private const RECHECK_MINUTES = 10;

    public function __construct(private RepositoryWriter $writer) {}

    /**
     * What it did on the project this tick: "opened", "merged", "closed",
     * "shipped" or null. It runs on every linked project; only merging a
     * release waits for the project's auto-merge switch.
     */
    public function tick(Project $project): ?string
    {
        if (! $project->isLinked()) {
            return null;
        }
        $open = $project->releases()->where('state', 'open')->first();

        return $open ? $this->follow($project, $open) : $this->maybeOpen($project);
    }

    /**
     * Open a release for the first milestone whose cards are all merged, when
     * the work branch is ahead. A finished milestone whose work is already on
     * the release branch has nothing left to release, so it ships right away.
     */
    public function maybeOpen(Project $project): ?string
    {
        $shipped = null;
        foreach ($this->finishedMilestones($project) as $milestone) {
            if (Cache::has($key = "release-check:{$milestone->id}")) {
                continue;
            }
            $release = $this->writer->releaseBranch($project);
            $work = $this->writer->workBranch($project);
            $ahead = $work === $release ? 0 : $this->writer->unreleasedCommits($project, $work, $release);
            if ($ahead === null) {
                // GitHub could not compare the branches: look again later rather than guess.
                Cache::put($key, true, now()->addMinutes(self::RECHECK_MINUTES));

                continue;
            }
            if ($ahead === 0) {
                $this->ship($project, $milestone);
                $this->say($project, "Every card of {$milestone->name} is merged and already on {$release}, so there was nothing left to release. I marked it shipped.");
                $shipped = 'shipped';

                continue;
            }

            $title = "Release {$milestone->name}";
            $tag = $this->tag($project);
            $notes = $this->notes($project, $milestone);
            $pull = $this->writer->openRelease($project, $work, $release, $title, $notes);
            $project->releases()->create([
                'milestone_id' => $milestone->id,
                'number' => (int) $pull['number'],
                'title' => $title,
                'tag' => $tag,
                'notes' => $notes,
                'head_sha' => $pull['head']['sha'] ?? null,
            ]);
            $this->say($project, "Every card of {$milestone->name} is merged into {$work}, so I opened release PR #{$pull['number']} to {$release} as {$tag}.".($project->auto_merge ? '' : ' Auto-merge is off for this project, so merge it on GitHub when you are ready.'));

            return 'opened';
        }

        return $shipped;
    }

    /** Keep an open release in step with GitHub, and merge it once its checks pass. */
    public function follow(Project $project, Release $release): ?string
    {
        ['pull' => $pull, 'checks' => $checks] = $this->writer->releaseState($project, $release);
        $release->update(['head_sha' => $pull['head']['sha'] ?? $release->head_sha, 'checks' => $checks]);

        if (! empty($pull['merged_at'])) {
            $this->released($project, $release);

            return 'merged';
        }
        if (($pull['state'] ?? 'open') === 'closed') {
            $release->update(['state' => 'closed']);

            return 'closed';
        }
        if (! $project->auto_merge || ($pull['mergeable'] ?? null) === false || ! $this->checksPass($release)) {
            return null;
        }

        $this->writer->mergeRelease($project, $release, (string) ($pull['base']['ref'] ?? $this->writer->releaseBranch($project)));
        $this->released($project, $release);
        $this->say($project, "Release PR #{$release->number} passed its checks, so I merged it and tagged {$release->tag}.");

        return 'merged';
    }

    /** Every check passed, or there are none and CI had time to start. */
    private function checksPass(Release $release): bool
    {
        $checks = $release->checks ?? [];
        if ($checks === []) {
            return $release->created_at?->lt(now()->subMinutes(self::NO_CHECKS_WAIT)) ?? false;
        }

        return collect($checks)->every(fn (array $c) => $c['state'] === 'pass');
    }

    private function released(Project $project, Release $release): void
    {
        $release->update(['state' => 'merged', 'merged_at' => now()]);
        if ($release->milestone) {
            $this->ship($project, $release->milestone);
        }
    }

    /** Mark a milestone shipped, close it on GitHub so a sync keeps it shipped, and start the next one. */
    public function ship(Project $project, Milestone $milestone): void
    {
        $milestone->update(['state' => 'done']);
        if ($milestone->github_number && $project->isLinked()) {
            try {
                $this->writer->updateMilestone($project, $milestone->github_number, ['state' => 'closed']);
            } catch (\Throwable $e) {
                report($e); // shipped here either way; a merged release keeps it shipped on the next sync
            }
        }
        $project->ensureActiveMilestone();
    }

    /**
     * Open milestones with cards, all of them merged, that no release covers
     * yet (a closed release PR does not count), soonest due first.
     *
     * @return list<Milestone>
     */
    private function finishedMilestones(Project $project): array
    {
        $released = $project->releases()->whereIn('state', ['open', 'merged'])->whereNotNull('milestone_id')->pluck('milestone_id');
        $out = [];
        foreach ($project->milestones()->where('state', '!=', 'done')->whereNotIn('id', $released)->get() as $m) {
            $cards = Task::whereHas('feature', fn ($q) => $q->where('milestone_id', $m->id));
            if ((clone $cards)->exists() && ! (clone $cards)->where('column', '!=', 'done')->exists()) {
                $out[] = $m;
            }
        }

        return $out;
    }

    /** A date tag, with a counter when the project already released that day. */
    private function tag(Project $project): string
    {
        $base = 'v'.now()->format('Y.m.d');
        $taken = $project->releases()->where('tag', 'like', "{$base}%")->pluck('tag')->all();
        if (! in_array($base, $taken, true)) {
            return $base;
        }
        $n = 2;
        while (in_array("{$base}.{$n}", $taken, true)) {
            $n++;
        }

        return "{$base}.{$n}";
    }

    private function notes(Project $project, Milestone $milestone): string
    {
        $lines = ["Release of **{$milestone->name}**.".($milestone->goal ? ' '.Str::limit($milestone->goal, 300) : ''), '', '### Cards'];
        $cards = Task::whereHas('feature', fn ($q) => $q->where('milestone_id', $milestone->id))->orderBy('number')->get();
        foreach ($cards as $t) {
            $lines[] = "- #{$t->number} {$t->title}";
        }
        $since = $project->releases()->where('state', 'merged')->max('merged_at');
        $other = $project->tasks()->where('column', 'done')->whereNotIn('id', $cards->pluck('id'))->whereHas('pullRequest', fn ($q) => $q->where('state', 'merged'))
            ->when($since, fn ($q) => $q->where('updated_at', '>', $since))->orderBy('number')->limit(30)->get();
        if ($other->isNotEmpty()) {
            $lines[] = '';
            $lines[] = '### Also merged';
            foreach ($other as $t) {
                $lines[] = "- #{$t->number} {$t->title}";
            }
        }

        return implode("\n", $lines);
    }

    /** Post in the project discussion as its Orchestrator, when it has one. */
    private function say(Project $project, string $text): void
    {
        $orchestrator = Droid::where('project_id', $project->id)->where('role', 'Orchestrator')->orderBy('unit')->first();
        if (! $orchestrator) {
            return;
        }
        Activity::create(['droid_id' => $orchestrator->id, 'text' => $text]);
        ChatMessage::create(['droid_id' => $orchestrator->id, 'topic' => "discuss:{$project->slug}", 'kind' => 'agent', 'payload' => ['text' => $text]]);
    }
}
