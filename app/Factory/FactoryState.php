<?php

namespace App\Factory;

use App\Models\Activity;
use App\Models\ChatMessage;
use App\Models\CloudConnection;
use App\Models\DesignFile;
use App\Models\Droid;
use App\Models\EngineModel;
use App\Models\Escalation;
use App\Models\GithubApp;
use App\Models\Meeting;
use App\Models\MemoryEntry;
use App\Models\Milestone;
use App\Models\Problem;
use App\Models\Project;
use App\Models\PullRequest;
use App\Models\Run;
use App\Models\Skill;
use App\Models\Subscription;
use App\Models\SubscriptionSchedule;
use App\Models\Task;
use App\Models\ToolRequest;
use App\Models\Worker;
use App\Runs\SubscriptionPicker;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/**
 * Builds the client-side factory store the UI renders from: projects, droids,
 * board issues, PRs, roadmap, subscriptions and schedule, activity and chats.
 * Keys use slugs ("store", "cl07") and "project:number" for tasks.
 */
class FactoryState
{
    public function __construct(private Hierarchy $hierarchy) {}

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        $projects = Project::with(['milestones.features.tasks', 'milestones.releases'])->orderBy('id')->get();
        $droids = Droid::with(['project', 'task'])->orderBy('id')->get();
        $tasks = Task::with(['project', 'builder', 'reviewer'])->orderBy('position')->orderBy('id')->get();

        $slugs = $projects->pluck('slug', 'id');
        $droidSlugs = $droids->pluck('slug', 'id');
        $deciding = Escalation::whereIn('status', Escalation::PENDING)->whereNotNull('task_id')->whereNotNull('to_droid_id')->pluck('to_droid_id', 'task_id');

        return [
            'projects' => $projects->map(fn (Project $p) => $this->project($p))->values(),
            // Retired sub-droids stay in the slug map for the feed and runs, but leave the roster.
            'droids' => $droids->whereNull('retired_at')->map(fn (Droid $d) => [
                'id' => $d->slug,
                'unit' => $d->unit,
                'name' => $d->name,
                'provider' => $d->provider,
                'model' => $d->model,
                'role' => $d->role,
                'level' => $d->level,
                'department' => $d->department,
                'manager' => $this->hierarchy->manager($d)?->slug,
                'temporary' => $d->temporary ?: null,
                'status' => $d->status,
                'project' => $d->project?->slug,
                'task' => $d->task?->number,
                'step' => $d->step,
                'progress' => $d->progress,
                'minutes' => $d->minutes,
                'cost' => $d->cost,
                'seed' => $d->seed,
                'autonomy' => $d->autonomy,
                'instructions' => $d->instructions,
                'tools' => $d->tools ?: null,
            ])->values(),
            'issues' => $tasks->map(fn (Task $t) => array_filter([
                'n' => $t->number,
                'project' => $slugs[$t->project_id],
                'title' => $t->title,
                'col' => $t->column,
                'labels' => $t->labels ?? [],
                'question' => $t->question,
                'questionFor' => $t->question ? $t->question_for : null,
                'priority' => $t->priorityName(),
                'builder' => $t->builder_id ? $droidSlugs[$t->builder_id] : null,
                'reviewer' => $t->reviewer_id ? $droidSlugs[$t->reviewer_id] : null,
                'engine' => $t->engine,
                'blockedBy' => $t->blocked_by ?: null,
                // The seat deciding what happens to the card, while a droid's escalation waits.
                'deciding' => isset($deciding[$t->id]) ? ($droidSlugs[$deciding[$t->id]] ?? null) : null,
            ], fn ($v) => $v !== null))->values(),
            'prs' => $this->pullRequests($slugs),
            'roadmap' => $projects->mapWithKeys(fn (Project $p) => [$p->slug => $p->milestones->map(fn (Milestone $m) => $this->milestone($p, $m))->values()]),
            'subs' => $this->subscriptions(),
            'paused' => Subscription::where('enabled', false)->pluck('slug')->mapWithKeys(fn ($s) => [$s => true]),
            'schedule' => $this->schedule(),
            'feed' => Activity::latest()->latest('id')->limit(30)->get()->map(fn (Activity $a) => [
                'droid' => $droidSlugs[$a->droid_id],
                'text' => $a->text,
                'min' => (int) $a->created_at?->diffInMinutes(now(), true),
            ])->values(),
            'chats' => $this->chats($droidSlugs),
            // Sample projects carry stored stats; real ones are computed from their tasks, pull requests and runs.
            'stats' => $projects->mapWithKeys(fn (Project $p) => [$p->slug => $p->stats ?? app(ProjectStats::class)->for($p)]),
            'cloud' => $projects->mapWithKeys(fn (Project $p) => [$p->slug => $p->cloud_snapshot]),
            'github' => ['configured' => GithubApp::current() !== null],
            'cloudConnected' => CloudConnection::current() !== null,
            'design' => $this->design($slugs, $droidSlugs),
            // What the hierarchy learned, scoped to a project, a department, a level or a droid.
            'lessons' => MemoryEntry::latest('id')->limit(300)->get()->map(fn (MemoryEntry $m) => array_filter([
                'id' => $m->id,
                'scope' => $m->scope,
                'project' => $m->project_id ? ($slugs[$m->project_id] ?? null) : null,
                'department' => $m->department,
                'level' => $m->level,
                'droid' => $m->droid_id ? ($droidSlugs[$m->droid_id] ?? null) : null,
                'by' => $m->author_id ? ($droidSlugs[$m->author_id] ?? null) : null,
                'text' => $m->text,
                'when' => $m->created_at?->diffForHumans(),
            ], fn ($v) => $v !== null))->values(),
            // Skill files managers wrote, the tools they asked the person for, and the daily meetings.
            'skills' => Skill::latest('id')->limit(200)->get()->map(fn (Skill $s) => array_filter([
                'id' => $s->id,
                'name' => $s->name,
                'description' => $s->description,
                'body' => $s->body,
                'scope' => $s->scope,
                'project' => $s->project_id ? ($slugs[$s->project_id] ?? null) : null,
                'department' => $s->department,
                'droid' => $s->droid_id ? ($droidSlugs[$s->droid_id] ?? null) : null,
                'by' => $s->author_id ? ($droidSlugs[$s->author_id] ?? null) : null,
                'when' => $s->updated_at?->diffForHumans(),
            ], fn ($v) => $v !== null))->values(),
            'toolRequests' => ToolRequest::where(fn ($q) => $q->where('status', 'open')->orWhere('decided_at', '>', now()->subDays(14)))
                ->orderByRaw("status = 'open' desc")->latest('id')->limit(100)->get()->map(fn (ToolRequest $r) => array_filter([
                    'id' => $r->id,
                    'tool' => $r->tool,
                    'reason' => $r->reason,
                    'status' => $r->status,
                    'grant' => $r->grant,
                    'droid' => $r->droid_id ? ($droidSlugs[$r->droid_id] ?? null) : null,
                    'by' => $r->requested_by_id ? ($droidSlugs[$r->requested_by_id] ?? null) : null,
                    'project' => $r->project_id ? ($slugs[$r->project_id] ?? null) : null,
                    'when' => $r->created_at?->diffForHumans(),
                ], fn ($v) => $v !== null))->values(),
            'toolCatalog' => collect(Skills::CATALOG)->map(fn (array $t, string $key) => ['key' => $key, 'label' => $t[0], 'description' => $t[1]])->values(),
            'meetings' => Meeting::with('problems')->where('held_on', '>=', now()->subDays(7)->toDateString())->latest('held_on')->latest('id')->limit(40)->get()
                ->map(fn (Meeting $m) => array_filter([
                    'id' => $m->id,
                    'host' => $droidSlugs[$m->droid_id] ?? null,
                    'project' => $m->project_id ? ($slugs[$m->project_id] ?? null) : null,
                    'day' => $m->held_on->toDateString(),
                    'status' => $m->status,
                    'notes' => $m->notes,
                    'problems' => $m->problems->map(fn (Problem $p) => array_filter([
                        'id' => $p->id,
                        'kind' => $p->kind,
                        'summary' => Str::limit($p->summary, 400),
                        'occurrences' => $p->occurrences,
                        'status' => $p->status,
                        'droid' => $p->droid_id ? ($droidSlugs[$p->droid_id] ?? null) : null,
                        'fix' => $p->fix['type'] ?? null,
                        'detail' => is_string($p->fix['detail'] ?? null) ? $p->fix['detail'] : null,
                        'cause' => is_string($p->fix['cause'] ?? null) ? $p->fix['cause'] : null,
                    ], fn ($v) => $v !== null))->values(),
                ], fn ($v) => $v !== null))->values(),
            // The person's global view: portfolio, the CEO's digest, decisions and what only the person decides.
            'company' => app(Company::class)->toArray($projects, $slugs, $droidSlugs),
            'memory' => $projects->filter(fn (Project $p) => $p->memory !== null)->mapWithKeys(fn (Project $p) => [$p->slug => [
                'text' => $p->memory,
                'by' => $p->memory_droid_id ? ($droidSlugs[$p->memory_droid_id] ?? null) : null,
                'updated' => $p->memory_updated_at?->diffForHumans(),
            ]]),
            'runs' => $this->runs($slugs),
            'asks' => $this->asks(),
            // The models to offer per engine, with the ones workers found.
            'models' => EngineModel::labels(),
            'workers' => [
                'total' => Worker::count(),
                'online' => Worker::where('last_seen_at', '>', now()->subMinutes(2))->count(),
            ],
        ];
    }

    /**
     * Each engine's weekly grid, 7 days x 24 hours. An engine nobody has painted
     * yet gets an empty (paused) grid, so the Schedule tab has something to paint.
     *
     * @return array<string, list<list<string>>>
     */
    private function schedule(): array
    {
        $out = [];
        foreach (['claude', 'codex'] as $provider) {
            $grid = SubscriptionSchedule::where('provider', $provider)->first()->grid ?? [];
            $days = [];
            for ($d = 0; $d < 7; $d++) {
                $hours = [];
                for ($h = 0; $h < 24; $h++) {
                    $hours[] = $grid[$d][$h] ?? '';
                }
                $days[] = $hours;
            }
            $out[$provider] = $days;
        }

        return $out;
    }

    /**
     * Conversations waiting on a worker, with the reason when no worker can take them.
     *
     * @return array<string, array<string, string>>
     */
    private function asks(): array
    {
        $runs = Run::with('droid')->whereIn('kind', Run::ASK_KINDS)->whereIn('status', Run::ACTIVE)->get();
        $online = Worker::where('last_seen_at', '>', now()->subMinutes(2))->get();
        $signedIn = [];
        foreach ($online as $w) {
            foreach ($w->subscriptions ?? [] as $slug) {
                $signedIn[] = $slug;
            }
        }
        $picker = app(SubscriptionPicker::class);

        $asks = [];
        foreach ($runs as $r) {
            $why = $r->status === 'queued' && $online->isNotEmpty()
                ? $picker->blocker($r->droid->provider, $signedIn, true)
                : null;
            $asks[(string) $r->topic] = array_filter(['kind' => $r->kind, 'status' => $r->status, 'why' => $why]);
        }

        return $asks;
    }

    /** @return array<string, mixed> */
    private function project(Project $p): array
    {
        $milestone = $p->milestones->firstWhere('state', 'active') ?? $p->milestones->firstWhere('state', 'planned');
        $tasks = $milestone
            ? $milestone->features->flatMap(fn ($f) => $f->tasks)
            : $p->tasks()->get();

        return [
            'id' => $p->slug,
            'name' => $p->name,
            'repo' => $p->repo,
            'board' => $p->board,
            'color' => $p->color,
            'linked' => $p->isLinked(),
            'autoTriage' => $p->auto_triage,
            'autoBuild' => $p->auto_build,
            'autoPlan' => $p->auto_plan,
            'autoMerge' => $p->auto_merge,
            'workBranch' => $p->work_branch,
            'releaseBranch' => $p->release_branch,
            'release' => ($r = $p->releases()->first()) ? [
                'number' => $r->number,
                'title' => $r->title,
                'tag' => $r->tag,
                'state' => $r->state,
                'url' => "https://github.com/{$p->repo}/pull/{$r->number}",
            ] : null,
            'synced' => $p->synced_at?->diffForHumans(),
            'milestone' => $milestone->name ?? 'No milestone',
            'due' => $milestone?->due_on?->format('M j') ?? '',
            'done' => $tasks->where('column', 'done')->count(),
            'total' => $tasks->count(),
        ];
    }

    /** @return array<string, mixed> */
    private function milestone(Project $p, Milestone $m): array
    {
        $release = $m->releases->first(fn ($r) => $r->state !== 'closed');

        return [
            'id' => 'm'.$m->id,
            'name' => $m->name,
            'due' => $m->due_on?->format('M j') ?? '',
            'dueOn' => $m->due_on?->toDateString(),
            'state' => $m->state,
            'release' => $release ? [
                'number' => $release->number,
                'tag' => $release->tag,
                'state' => $release->state,
                'url' => "https://github.com/{$p->repo}/pull/{$release->number}",
                'checks' => collect($release->checks ?? [])->countBy('state')->all(),
            ] : null,
            'goal' => $m->goal ?? '',
            'features' => $m->features->map(fn ($f) => [
                'id' => 'f'.$f->id,
                'name' => $f->name,
                'tasks' => $f->tasks->map(fn (Task $t) => array_filter([
                    'n' => $t->number,
                    'title' => $t->title,
                    'done' => $t->column === 'done' ?: null,
                ], fn ($v) => $v !== null))->values(),
            ])->values(),
        ];
    }

    /**
     * The latest run of each task, keyed like PRs ("project:number").
     *
     * @param  Collection<int, string>  $slugs
     * @return array<string, mixed>
     */
    private function runs(Collection $slugs): array
    {
        $out = [];
        $latest = Run::with(['task', 'droid', 'subscription'])->whereIn('id', Run::selectRaw('max(id)')->whereNotNull('task_id')->groupBy('task_id'))->get();
        // What happened on each card, newest first: builds, reviews and fixes, with when.
        $history = Run::with('droid')->whereIn('task_id', $latest->pluck('task_id'))->whereIn('kind', Run::TASK_KINDS)
            ->latest('id')->get()->groupBy('task_id');
        foreach ($latest as $run) {
            if (! $run->task) {
                continue;
            }
            $out[$slugs[$run->task->project_id].':'.$run->task->number] = [
                'id' => $run->id,
                'kind' => $run->kind,
                'status' => $run->status,
                'droid' => $run->droid->slug,
                'subscription' => $run->subscription?->name,
                'branch' => $run->branch,
                'pr' => $run->pr_number,
                'error' => $run->error,
                'cost' => $run->cost,
                'started' => $run->started_at?->diffForHumans(),
                'log' => $run->log ? mb_substr($run->log, -6000) : '',
                'history' => $history->get($run->task_id, collect())->take(12)->map(fn (Run $r) => array_filter([
                    'kind' => $r->kind,
                    'status' => $r->status,
                    'droid' => $r->droid->name,
                    'at' => ($r->finished_at ?? $r->started_at ?? $r->created_at)?->toIso8601String(),
                    'error' => $r->status === 'failed' || $r->status === 'cancelled' ? Str::limit((string) $r->error, 140) : null,
                ]))->values()->all(),
            ];
        }

        return $out;
    }

    /**
     * @param  Collection<int, string>  $slugs
     * @return array<string, mixed>
     */
    private function pullRequests(Collection $slugs): array
    {
        $out = [];
        foreach (PullRequest::with('task')->orderBy('id')->get() as $pr) {
            if (! $pr->task) {
                continue;
            }
            $out[$slugs[$pr->task->project_id].':'.$pr->task->number] = [
                'n' => $pr->number,
                'title' => $pr->title,
                'branch' => $pr->branch,
                'state' => $pr->state,
                'add' => $pr->additions,
                'del' => $pr->deletions,
                'commits' => $pr->commits,
                'files' => $pr->files,
                'checks' => $pr->checks ?? [],
                'reviews' => $pr->reviews ?? [],
                'url' => $pr->url,
            ];
        }

        return $out;
    }

    /** @return array<int, array<string, mixed>> */
    private function subscriptions(): array
    {
        $workers = Worker::orderBy('name')->get(['name', 'subscriptions']);
        // Tokens per subscription and weekday (0 = Monday), this week.
        $tokens = [];
        $runs = Run::whereNotNull('subscription_id')->where('created_at', '>=', now()->startOfWeek())
            ->get(['subscription_id', 'tokens_in', 'tokens_out', 'created_at']);
        foreach ($runs as $r) {
            $day = ($r->created_at->dayOfWeekIso ?? 1) - 1;
            $tokens[$r->subscription_id][$day] = ($tokens[$r->subscription_id][$day] ?? 0) + $r->tokens_in + $r->tokens_out;
        }

        return Subscription::orderBy('id')->get()->map(function (Subscription $s) use ($workers, $tokens) {
            $on = [];
            foreach ($s->usesApiKey() ? [] : $workers as $w) {
                if (in_array($s->slug, $w->subscriptions ?? [], true)) {
                    $on[] = $w->name;
                }
            }

            return $this->subscription($s, $on, $tokens[$s->id] ?? []);
        })->values()->all();
    }

    /**
     * @param  list<string>  $signedInOn  names of workers that reported a login for this subscription
     * @param  array<int, int>  $tokens  tokens used this week, by weekday (0 = Monday)
     * @return array<string, mixed>
     */
    private function subscription(Subscription $s, array $signedInOn, array $tokens = []): array
    {
        $days = [];
        for ($d = 0; $d < 7; $d++) {
            $days[] = $tokens[$d] ?? 0;
        }
        $peak = max($days);
        $windows = [];
        foreach ($s->windows ?? [] as $w) {
            $resets = isset($w['resets_at']) ? Carbon::parse($w['resets_at']) : null;
            $windows[] = [
                'label' => $w['label'],
                'used' => $w['used'],
                'resets' => $resets ? ($resets->isFuture() ? 'resets '.$resets->diffForHumans() : 'reset '.$resets->diffForHumans()) : (string) ($w['resets'] ?? ''),
            ];
        }

        return array_filter([
            'id' => $s->slug,
            'provider' => $s->provider,
            'name' => $s->name,
            'account' => $s->account ?? '',
            'auth' => $signedInOn ? 'Signed in on '.implode(', ', $signedInOn) : ($s->auth ?? ''),
            'api' => $s->usesApiKey(),
            'signedInOn' => $signedInOn,
            'color' => $s->color,
            'windows' => $windows,
            'usageAt' => $s->usage_at?->diffForHumans(),
            // With runs this week, the bars are tokens per day; sample data keeps its own.
            'week' => $peak > 0 ? array_map(fn (int $t) => round($t / $peak, 3), $days) : ($s->usage_at ? $days : ($s->week ?? $days)),
            'tokens' => $peak > 0 || $s->usage_at ? ['days' => $days, 'week' => array_sum($days)] : null,
            'spend' => $s->spend_cap !== null ? ['used' => $s->spend_used ?? 0.0, 'cap' => $s->spend_cap] : null,
        ], fn ($v) => $v !== null);
    }

    /**
     * Each project's design files, without their content (the Design tab loads it).
     *
     * @param  Collection<int, string>  $slugs
     * @param  Collection<int, string>  $droidSlugs
     * @return array<string, list<array{path: string, size: int, by: string|null, updated: string|null}>>
     */
    private function design(Collection $slugs, Collection $droidSlugs): array
    {
        $out = [];
        $files = DesignFile::query()->select(['project_id', 'path', 'droid_id', 'updated_at'])
            ->selectRaw('length(content) as size')->orderBy('path')->get();
        foreach ($files as $f) {
            $out[$slugs[$f->project_id]][] = [
                'path' => $f->path,
                'size' => (int) $f->getAttribute('size'),
                'by' => $f->droid_id ? ($droidSlugs[$f->droid_id] ?? null) : null,
                'updated' => $f->updated_at?->diffForHumans(),
            ];
        }

        return $out;
    }

    /**
     * @param  Collection<int, string>  $droidSlugs
     * @return array<string, list<array<string, mixed>>>
     */
    private function chats(Collection $droidSlugs): array
    {
        $out = [];
        foreach (ChatMessage::orderBy('id')->get() as $m) {
            $key = $m->topic ?? ($m->droid_id ? ($droidSlugs[$m->droid_id] ?? null) : null);
            if ($key === null) {
                continue; // a deleted droid's own chat
            }
            $out[$key][] = ['id' => $m->id, 'kind' => $m->kind, ...$m->payload];
        }

        return $out;
    }
}
