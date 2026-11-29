<?php

namespace App\Factory;

use App\GitHub\RepositoryWriter;
use App\Http\Controllers\Factory\DroidController;
use App\Models\Activity;
use App\Models\Droid;
use App\Models\Escalation;
use App\Models\Project;
use App\Models\Run;
use App\Models\Task;
use App\Runs\Conversation;
use App\Runs\Orchestration;
use App\Runs\Review;
use App\Runs\RunQueue;
use Illuminate\Support\Collection;

/**
 * Moves cards along on projects that turned it on: the Planner triages the
 * Ideas column, and idle builders take cards from Ready for droids.
 */
class Autopilot
{
    public function __construct(
        private AssignDroid $assign,
        private RunQueue $runs,
        private Review $review,
        private RepositoryWriter $writer,
        private Releases $releases,
        private Escalations $escalations,
        private RunTree $tree,
        private Meetings $meetings,
        private Planning $planning,
    ) {}

    /** Times a Mechanic looks at the same task before leaving it to the person. */
    public const UNBLOCK_TRIES = 2;

    /** Minutes between two looks of a project's Orchestrator. */
    public const ORCHESTRATE_EVERY = 10;

    /** @return array{triage: int, assigned: int, unblock: int, followed: int, orchestrate: int, released: int, decide: int, ceo: int, meetings: int, planned: int} what it started */
    public function tick(): array
    {
        $out = ['triage' => 0, 'assigned' => 0, 'unblock' => $this->unblock(), 'followed' => 0, 'orchestrate' => $this->orchestrate(), 'released' => 0, 'decide' => $this->escalations->tick(), 'ceo' => $this->tree->ceo() ? 1 : 0, 'meetings' => $this->meetings->tick(), 'planned' => $this->planning->tick()];
        foreach (Project::where('auto_triage', true)->orWhere('auto_build', true)->orWhere('auto_merge', true)->get() as $project) {
            if ($project->auto_triage && $this->triage($project)) {
                $out['triage']++;
            }
            if ($project->auto_build || $project->auto_merge) {
                $out['followed'] += $this->followUp($project);
            }
            if ($project->auto_build) {
                $out['assigned'] += $this->build($project);
            }
        }
        // Milestones ship on every linked project, autopilot or not: a finished one
        // gets its release PR (merged by itself only with auto-merge on).
        foreach (Project::whereNotNull('github_installation_id')->get() as $project) {
            try {
                $out['released'] += $this->releases->tick($project) !== null ? 1 : 0;
            } catch (\Throwable $e) {
                report($e); // GitHub being down must not stop the rest of the tick
            }
        }

        return $out;
    }

    /**
     * A project's Mechanic looks at each droid that got blocked there: one look
     * per failed run, and at most UNBLOCK_TRIES per task.
     */
    public function unblock(): int
    {
        $started = 0;
        $mechanics = Droid::where('role', 'Mechanic')->whereNotNull('project_id')->orderBy('unit')->get()->groupBy('project_id');
        foreach ($mechanics as $projectId => $crew) {
            /** @var Droid $mechanic */
            $mechanic = $crew->first();
            $project = $mechanic->project;
            foreach (Droid::where('project_id', $projectId)->where('status', 'blocked')->get() as $blocked) {
                $failed = RunQueue::lastFailure($blocked);
                if (! $failed || ! $project) {
                    continue;
                }
                $topic = "unblock:{$project->slug}:{$failed->id}";
                $failedIds = Run::where('task_id', $failed->task_id)->where('status', 'failed')->pluck('id');
                $looked = Run::where('kind', 'unblock')->whereIn('topic', $failedIds->map(fn (int $id) => "unblock:{$project->slug}:{$id}"))->count();
                if (Run::where('topic', $topic)->exists() || $looked >= self::UNBLOCK_TRIES) {
                    continue;
                }
                Run::create([
                    'droid_id' => $mechanic->id,
                    'project_id' => $project->id,
                    'kind' => 'unblock',
                    'topic' => $topic,
                    'input' => "{$blocked->unit} {$blocked->name} is blocked on #".($failed->task->number ?? '?').'. Find out why and unblock it.',
                    'status' => 'queued',
                ]);
                $started++;
            }
        }

        return $started;
    }

    /**
     * A project's Orchestrator looks at the crew and the board when something
     * needs it (a stuck builder, a card it holds that waits on another, idle
     * builders with Ready cards, enough finished runs to judge models), at most
     * every ORCHESTRATE_EVERY minutes, and not twice at the same board.
     */
    public function orchestrate(): int
    {
        $started = 0;
        $orchestrators = Droid::where('role', 'Orchestrator')->whereNotNull('project_id')->orderBy('unit')->get()->groupBy('project_id');
        foreach ($orchestrators as $crew) {
            /** @var Droid $droid */
            $droid = $crew->first();
            $project = $droid->project;
            if (! $project) {
                continue;
            }
            $topic = "orchestrate:{$project->slug}";
            $last = Run::where('topic', $topic)->latest('id')->first();
            if ($last && (in_array($last->status, Run::ACTIVE, true) || $last->created_at?->gt(now()->subMinutes(self::ORCHESTRATE_EVERY)))) {
                continue;
            }
            $input = implode("\n", Orchestration::attention($project));
            if ($input === '' || ($last?->status === 'succeeded' && $last->input === $input)) {
                continue;
            }
            Run::create([
                'droid_id' => $droid->id,
                'project_id' => $project->id,
                'kind' => 'orchestrate',
                'topic' => $topic,
                'input' => $input,
                'status' => 'queued',
            ]);
            $started++;
        }

        return $started;
    }

    /** The droid that triages a project: its Triager, else its Planner, else its first droid. */
    public static function triager(Project $project): ?Droid
    {
        return Droid::where('project_id', $project->id)->orderByRaw("role = 'Triager' desc")->orderByRaw("role = 'Planner' desc")->orderBy('unit')->first();
    }

    /** Queue a triage run when Ideas has cards to look at and none is running. */
    public function triage(Project $project): bool
    {
        $topic = "triage:{$project->slug}";
        if (Run::where('topic', $topic)->whereIn('status', Run::ACTIVE)->exists()) {
            return false;
        }
        $droid = self::triager($project);
        if (! $droid || Conversation::triageCandidates($project)->isEmpty()) {
            return false;
        }
        Run::create([
            'droid_id' => $droid->id,
            'project_id' => $project->id,
            'kind' => 'triage',
            'topic' => $topic,
            'input' => 'Triage the cards in Ideas.',
            'status' => 'queued',
        ]);

        return true;
    }

    /**
     * Keep cards moving after the build: put cards whose builder moved on back in
     * Ready, send requested changes back to the builder, ask for a new review once
     * the fixes are pushed, and merge approved pull requests when the project allows it.
     */
    public function followUp(Project $project): int
    {
        $done = 0;
        $active = fn (Task $t) => Run::where('task_id', $t->id)->whereIn('kind', Run::TASK_KINDS)->whereIn('status', Run::ACTIVE)->exists();

        if ($project->auto_build) {
            foreach ($project->tasks()->where('column', 'progress')->whereNotNull('builder_id')->with(['builder', 'pullRequest'])->get() as $task) {
                /** @var Task $task */
                if ($task->builder?->task_id !== $task->id && ! $active($task)) {
                    // A card with its pull request open waits in review; one without goes back to Ready.
                    $open = $task->pullRequest && ! in_array($task->pullRequest->state, ['merged', 'closed'], true);
                    $task->update($open ? ['column' => 'review'] : ['builder_id' => null, 'column' => 'ready']);
                    $done++;
                }
            }
            $done += $this->dropUnready($project);
            // Free reviewers held on a card with nothing to review (they used to wait there for its pull request).
            foreach (Droid::where('project_id', $project->id)->where('status', 'working')->whereNotNull('task_id')->get() as $droid) {
                $held = Task::find($droid->task_id);
                $running = Run::where('droid_id', $droid->id)->whereIn('kind', Run::TASK_KINDS)->whereIn('status', Run::ACTIVE)->exists();
                if ($held && $held->reviewer_id === $droid->id && $held->builder_id !== $droid->id && ! $running) {
                    $droid->update(['status' => 'idle', 'task_id' => null, 'step' => '', 'progress' => 0]);
                    $done++;
                }
            }
        }
        if (! $project->isLinked()) {
            return $done;
        }

        foreach ($project->tasks()->where('column', 'review')->with(['pullRequest', 'builder', 'reviewer'])->get() as $task) {
            /** @var Task $task */
            $pr = $task->pullRequest;
            if (! $pr || $active($task)) {
                continue;
            }
            $lastReview = Run::where('task_id', $task->id)->where('kind', 'review')->where('status', 'succeeded')->latest('id')->first();
            $lastWork = Run::where('task_id', $task->id)->whereIn('kind', ['build', 'fix'])->where('status', 'succeeded')->latest('id')->first();
            $fixedSince = $lastWork && (! $lastReview || $lastWork->id > $lastReview->id);

            if ($project->auto_build && in_array($pr->state, ['changes', 'open'], true) && $fixedSince && ($lastReview || $pr->state === 'open')) {
                $reviewer = $this->freeReviewer($project, $task);
                if ($reviewer && $this->runs->queueReview($reviewer, $task)) {
                    $done++;
                }
            } elseif ($project->auto_build && $pr->state === 'changes') {
                $this->freeBuilder($project, $task);
                $feedback = $lastReview ? $this->review->feedback($lastReview)
                    : "A reviewer asked for changes on pull request #{$pr->number}. Read its review comments on GitHub and address them.";
                if ($this->runs->queueFix($task->fresh() ?? $task, $pr, $feedback)) {
                    $done++;
                }
            } elseif ($project->auto_merge && $pr->state === 'approved' && $this->mergeable($task)) {
                try {
                    $this->writer->merge($project, $pr);
                    $by = $task->reviewer ?? $task->builder;
                    if ($by) {
                        Activity::create(['droid_id' => $by->id, 'text' => "Merged PR #{$pr->number} for #{$task->number}"]);
                    }
                    $done++;
                } catch (\Throwable $e) {
                    report($e);
                }
            }
        }

        return $done;
    }

    /** Minutes a droid stays blocked or waiting on a card before it lets the card go. */
    public const STUCK_MINUTES = 30;

    /**
     * Let go of cards a builder should not hold: a card whose blockers are not merged
     * goes back to Ready (its build stops), and a droid blocked or waiting on a card
     * for STUCK_MINUTES with nothing left to try gives it back, so another can take it.
     */
    public function dropUnready(Project $project): int
    {
        $dropped = 0;
        $cards = $project->tasks()->where('column', 'progress')->whereNotNull('builder_id')->with(['builder', 'pullRequest'])->get();
        foreach ($cards as $task) {
            /** @var Task $task */
            $builder = $task->builder;
            if (! $builder || $builder->task_id !== $task->id) {
                continue;
            }
            $open = $task->pullRequest ? [] : $task->openBlockers();
            if ($open) {
                $this->runs->release($builder);
                Activity::create(['droid_id' => $builder->id, 'text' => "Put #{$task->number} back in Ready: it waits for ".implode(', ', array_map(fn (int $n) => "#{$n}", $open))]);
                $dropped++;

                continue;
            }
            if (! in_array($builder->status, ['blocked', 'needs'], true) || Run::where('task_id', $task->id)->whereIn('status', Run::ACTIVE)->exists()
                || Run::where('topic', "answer:{$project->slug}:{$task->number}")->whereIn('status', Run::ACTIVE)->exists()) {
                continue;
            }
            $last = Run::where('droid_id', $builder->id)->where('task_id', $task->id)->whereIn('kind', Run::TASK_KINDS)->latest('id')->first();
            $since = $last->finished_at ?? $last?->updated_at;
            if ($since && $since->gt(now()->subMinutes(self::STUCK_MINUTES))) {
                continue;
            }
            $why = $builder->status === 'blocked' ? 'blocked' : 'stuck';
            Activity::create(['droid_id' => $builder->id, 'text' => "Let go of #{$task->number} after being {$why} for a while and handed it up"]);
            $this->escalations->open($project, $task, $builder, 'blocked',
                "{$builder->unit} {$builder->name} was {$why} on this card for ".self::STUCK_MINUTES.' minutes: '.($builder->step ?: 'no detail'));
            if ($builder->fresh()?->task_id === $task->id) {
                $this->runs->release($builder);
            }
            $dropped++;
        }

        return $dropped;
    }

    /** Approved, every check passed, and nothing it is blocked by is still open. */
    private function mergeable(Task $task): bool
    {
        $states = array_column($task->pullRequest->checks ?? [], 'state');

        return ! array_intersect($states, ['fail', 'running', 'queued', 'pending']) && ! $task->openBlockers();
    }

    /** The card's reviewer, or an idle Reviewer on the crew when it has none, or its own is busy on another card. */
    private function freeReviewer(Project $project, Task $task): ?Droid
    {
        if ($task->reviewer && ! RunQueue::busyElsewhere($task->reviewer, $task)) {
            return $task->reviewer;
        }
        $reviewer = Droid::where('project_id', $project->id)->where('role', 'Reviewer')->where('status', 'idle')->whereNull('task_id')
            ->when($task->builder_id, fn ($q) => $q->whereKeyNot($task->builder_id))->orderBy('unit')->first();
        if ($reviewer) {
            $task->update(['reviewer_id' => $reviewer->id]);
        }

        return $reviewer ?? $task->reviewer;
    }

    /** Give the card an idle builder when its own was removed. */
    private function freeBuilder(Project $project, Task $task): void
    {
        if ($task->builder) {
            return;
        }
        $idle = Droid::where('project_id', $project->id)->whereIn('role', DroidController::BUILDING_ROLES)->where('status', 'idle')->whereNull('task_id')->orderBy('unit')->get();
        if ($droid = $this->builderFor($task, $idle)) {
            $task->update(['builder_id' => $droid->id]);
        }
    }

    /** Give Ready cards to the project's idle builders, highest priority first, the card's engine first. */
    public function build(Project $project): int
    {
        $idle = Droid::where('project_id', $project->id)->whereIn('role', DroidController::BUILDING_ROLES)->where('temporary', false)->where('status', 'idle')->whereNull('task_id')->orderBy('unit')->get();
        if ($idle->isEmpty()) {
            return 0;
        }
        $assigned = 0;
        // Highest priority first, then the order on the board.
        $cards = $project->tasks()->where('column', 'ready')->whereNull('builder_id')->orderByRaw(Task::BY_PRIORITY)->orderBy('position')->get();
        foreach ($cards as $task) {
            /** @var Task $task */
            if ($task->openBlockers()) {
                continue; // waits until the cards it depends on are merged
            }
            if (Escalation::where('task_id', $task->id)->whereIn('status', Escalation::HOLDING)->exists()) {
                continue; // a seat above decides what happens to it first; a parked card is free to try again
            }
            // A droid that failed or let go of this card lately leaves it to another one.
            $gaveUp = Run::where('task_id', $task->id)->whereIn('kind', ['build', 'fix'])->where('created_at', '>', now()->subHours(2))
                ->where(fn ($q) => $q->where('status', 'failed')->orWhere('error', 'like', '%was taken off the task'))->pluck('droid_id')->all();
            $droid = $this->builderFor($task, $idle->reject(fn (Droid $d) => in_array($d->id, $gaveUp, true))->values());
            if (! $droid) {
                if ($gaveUp) {
                    continue;
                }
                break;
            }
            ($this->assign)($task, $droid, 'builder');
            $idle = $idle->reject(fn (Droid $d) => $d->is($droid))->values();
            $assigned++;

            $reviewer = Droid::where('project_id', $project->id)->where('role', 'Reviewer')->where('status', 'idle')->whereNull('task_id')->first();
            if ($reviewer && ! $task->fresh()?->reviewer_id) {
                ($this->assign)($task->fresh() ?? $task, $reviewer, 'reviewer');
            }
        }

        return $assigned;
    }

    /**
     * The idle droid for a card: a specialist its labels call for (a Fixer for
     * bugs, Docs for docs), else a Builder; on the card's engine when possible.
     *
     * @param  Collection<int, Droid>  $idle
     */
    private function builderFor(Task $task, Collection $idle): ?Droid
    {
        $roles = collect($task->labels ?? [])->map(fn (string $l) => DroidController::LABEL_ROLES[strtolower($l)] ?? null)->filter()->unique()->values()->all();
        foreach ([...$roles, 'Builder'] as $role) {
            $pool = $idle->where('role', $role);
            $droid = $pool->first(fn (Droid $d) => $task->engine === null || $d->provider === $task->engine) ?? $pool->first();
            if ($droid) {
                return $droid;
            }
        }

        return null;
    }
}
