<?php

namespace App\Factory;

use App\Http\Controllers\Factory\DroidController;
use App\Models\Activity;
use App\Models\ChatMessage;
use App\Models\Droid;
use App\Models\EngineModel;
use App\Models\Escalation;
use App\Models\Project;
use App\Models\Run;
use App\Runs\Memory;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/**
 * Work flowing down the hierarchy as a tree of runs. The CEO's look at the
 * portfolio is the root; any run can brief droids at its level or below, or
 * spawn a temporary sub-droid for one brief. A run that spawned waits, and
 * when every child reported, a continuation run carries on for it with their
 * reports, and can spawn more or report up.
 */
class RunTree
{
    /** Levels of briefs below a root. */
    public const MAX_DEPTH = 4;

    /** Children one run may have live at once. */
    public const MAX_CHILDREN = 3;

    /** Runs spawned per project (or across projects at the top) per day. */
    public const DAILY_SPAWNS = 30;

    /** Hours between two looks of the CEO at the portfolio. */
    public const CEO_EVERY_HOURS = 3;

    /** Roles a spawn may not create as temporary sub-droids. */
    private const NOT_TEMPORARY = ['HR', 'Mechanic', 'Triager', 'Orchestrator', 'Director', 'CEO'];

    public function __construct(private Memory $memory) {}

    /** Start the CEO's look at the portfolio when it is time and something changed. */
    public function ceo(): ?Run
    {
        $ceo = Droid::where('level', Hierarchy::CEO)->where('temporary', false)->orderBy('unit')->first();
        if (! $ceo) {
            return null;
        }
        $last = Run::where('droid_id', $ceo->id)->where('topic', 'like', 'ceo:%')->latest('id')->first();
        if ($last && (in_array($last->status, Run::ACTIVE, true) || $last->tree_state === 'waiting' || $last->created_at?->gt(now()->subHours(self::CEO_EVERY_HOURS)))) {
            return null;
        }
        $input = implode("\n", $this->portfolio());
        if ($last && $last->input === $input) {
            return null; // nothing moved since the last look
        }

        return Run::create([
            'droid_id' => $ceo->id,
            'kind' => 'brief',
            'topic' => 'ceo:'.now()->format('Y-m-d\TH:i'),
            'input' => $input,
            'status' => 'queued',
        ]);
    }

    /**
     * The portfolio as the CEO sees it.
     *
     * @return list<string>
     */
    public function portfolio(): array
    {
        $lines = [];
        foreach (Project::orderBy('id')->get() as $p) {
            $open = $p->tasks()->where('column', '!=', 'done')->count();
            $done = $p->tasks()->where('column', 'done')->count();
            $milestone = $p->milestones()->where('state', '!=', 'done')->orderBy('position')->first();
            $parked = Escalation::where('project_id', $p->id)->where('status', 'parked')->count();
            $pending = Escalation::where('project_id', $p->id)->whereIn('status', Escalation::PENDING)->count();
            $seats = Droid::where('project_id', $p->id)->where('temporary', false)->whereNotNull('level')->where('level', '>', 0)->orderByDesc('level')->get()
                ->map(fn (Droid $d) => "{$d->unit} {$d->name} ({$d->role})")->implode(', ');
            $lines[] = "- {$p->name} ({$p->slug}): {$open} open cards, {$done} done"
                .($milestone ? ", milestone {$milestone->name}" : ', no open milestone')
                .($pending ? ", {$pending} escalations being decided" : '')
                .($parked ? ", {$parked} parked escalations nobody could decide" : '')
                .'. Seats: '.($seats ?: 'none above the executors').'.';
        }

        return $lines ?: ['- No projects yet.'];
    }

    /**
     * The prompt context of a brief run.
     *
     * @return list<string>
     */
    public function context(Run $run): array
    {
        $droid = $run->droid;
        $lines = [];
        if (str_starts_with((string) $run->topic, 'ceo:')) {
            $lines = [
                'You are the CEO of this software factory: the top of the droid hierarchy across every project. The person only looks at a global view, so you keep every project moving.',
                'Look at the portfolio below. Brief the seats that should act (a Director to set a standard or pass work down to a project\'s Producer, Product Owner or Leads), write lessons for every project, or do nothing when all is well.',
                '',
                'The portfolio:',
            ];
        } elseif ($run->parent_run_id === null && str_starts_with((string) $run->topic, 'continue:')) {
            $lines = ['You sent droids on briefs earlier. Their reports are below: decide what comes next.'];
        } else {
            $from = $run->parent?->droid;
            $lines = [($from ? "{$from->unit} {$from->name}, the ".Hierarchy::levelName($from->level).', sent you a brief.' : 'You have a brief.').' Do it from what you can read, then report back in "report": what you found or decided, in a few sentences.'];
        }
        $lines[] = '';
        $lines[] = 'Droids you can brief, by unit (your reports, one level down the chain):';
        $lines = [...$lines, ...($this->briefable($droid, $run->project)->map(fn (Droid $d) => "- {$d->unit} {$d->name}: {$d->role}, ".Hierarchy::levelName($d->level).($d->project ? " on {$d->project->name}" : ''))->all() ?: ['- Nobody.'])];
        $lines[] = '';
        $lines[] = 'To get work done below you, put briefs in "spawn": {"droid": unit, "brief": "..."} for a droid above, or, '
            .($droid->temporary ? 'as a temporary sub-droid yourself, never new sub-droids.' : '{"new": {"role": "...", "model": "..."}, "project": slug, "brief": "..."} for a temporary sub-droid that does one brief and retires.')
            .' At most '.self::MAX_CHILDREN.' at once; you get their reports back and decide what next. Brief only what needs doing: an empty list is a good answer. Cards are built through the board, not through briefs.';
        $lines[] = 'Put lessons that should stick in "remember" ({"scope": "project", "department" or "level", "text", "level"}); a lesson for every project never names one.';

        return $lines;
    }

    /**
     * A brief run answered: spawn what it asked for, keep its lessons, and post
     * the root's message in the discussion.
     *
     * @param  array<mixed>  $data
     * @return list<string> what it spawned
     */
    public function briefed(Run $run, array $data): array
    {
        $droid = $run->droid;
        foreach (is_array($data['remember'] ?? null) ? array_slice($data['remember'], 0, 5) : [] as $r) {
            if (is_array($r) && is_string($r['text'] ?? null)) {
                $project = $run->project ?? (is_string($r['project'] ?? null) ? Project::where('slug', $r['project'])->first() : null);
                $this->memory->write($droid, is_string($r['scope'] ?? null) ? $r['scope'] : 'project', $r['text'], $project, is_numeric($r['level'] ?? null) ? (int) $r['level'] : null);
            }
        }
        $spawned = $this->spawn($run, array_values(array_filter(is_array($data['spawn'] ?? null) ? $data['spawn'] : [], 'is_array')));
        if ($spawned !== []) {
            $run->tree_state = 'waiting';
        }
        if ($run->project && is_string($data['message'] ?? null) && $run->parent_run_id === null) {
            ChatMessage::create(['droid_id' => $droid->id, 'topic' => "discuss:{$run->project->slug}", 'kind' => 'agent', 'payload' => ['text' => Str::limit($data['message'], 3000)]]);
        } elseif ($run->project && ($boss = $run->parent?->droid) && $run->topic === "brief:{$run->parent_run_id}") {
            // A report goes back up where the brief came down.
            ChatMessage::create(['droid_id' => $droid->id, 'topic' => "discuss:{$run->project->slug}", 'kind' => 'agent', 'payload' => ['text' => "**Report to {$boss->unit} {$boss->name}:** ".self::report($run)]]);
        }

        return $spawned;
    }

    /**
     * Start child runs, keeping only what the guards allow.
     *
     * @param  list<array<mixed>>  $items
     * @return list<string>
     */
    public function spawn(Run $parent, array $items): array
    {
        $droid = $parent->droid;
        $depth = $parent->depth + 1;
        if ($depth > self::MAX_DEPTH) {
            return [];
        }
        $live = Run::where('parent_run_id', $parent->id)->whereIn('status', Run::ACTIVE)->count();
        $done = [];
        foreach ($items as $item) {
            if ($live >= self::MAX_CHILDREN || $this->spawnedToday($parent->project_id) >= self::DAILY_SPAWNS) {
                break;
            }
            $brief = is_string($item['brief'] ?? null) ? Str::limit(trim($item['brief']), 2000, '') : '';
            if ($brief === '') {
                continue;
            }
            $project = $parent->project ?? (is_string($item['project'] ?? null) ? Project::where('slug', $item['project'])->first() : null);
            $child = isset($item['new']) && is_array($item['new'])
                ? $this->subDroid($droid, $project, $item['new'])
                : $this->target($droid, $project, $item['droid'] ?? null);
            if (! $child) {
                continue;
            }
            $project ??= $child->project;
            $orchestrate = $child->role === 'Orchestrator' && $project;
            Run::create([
                'droid_id' => $child->id,
                'project_id' => $project?->id,
                'parent_run_id' => $parent->id,
                'depth' => $depth,
                'kind' => $orchestrate ? 'orchestrate' : 'brief',
                'topic' => $orchestrate ? "orchestrate:{$project->slug}" : "brief:{$parent->id}",
                'input' => ($orchestrate ? "Brief from {$droid->unit} {$droid->name}, the ".Hierarchy::levelName($droid->level).': ' : '').$brief,
                'status' => 'queued',
            ]);
            Activity::create(['droid_id' => $droid->id, 'text' => "Briefed {$child->unit} {$child->name}: ".Str::limit($brief, 150)]);
            // The person sees the chain talk in the project discussion.
            if ($project) {
                ChatMessage::create(['droid_id' => $droid->id, 'topic' => "discuss:{$project->slug}", 'kind' => 'agent', 'payload' => ['text' => "**To {$child->unit} {$child->name}, ".Hierarchy::levelName($child->level).':** '.Str::limit($brief, 2000)]]);
            }
            $done[] = "{$child->unit} {$child->name}";
            $live++;
        }

        return $done;
    }

    /**
     * A run finished: when it was the last open child of its parent, the parent
     * carries on with every report. Temporary sub-droids retire after their brief.
     */
    public function finished(Run $run): void
    {
        $droid = $run->droid;
        if ($droid->temporary && ! $droid->retired_at && $run->tree_state !== 'waiting'
            && ! Run::where('droid_id', $droid->id)->whereIn('status', Run::ACTIVE)->exists()) {
            $droid->update(['retired_at' => now(), 'project_id' => null, 'status' => 'idle']);
        }
        $parent = $run->parent;
        if (! $parent || $parent->tree_state !== 'waiting') {
            return;
        }
        $children = Run::with('droid')->where('parent_run_id', $parent->id)->where(fn ($q) => $q->whereNull('tree_state')->orWhere('tree_state', '!=', 'continued'))->get();
        if ($children->contains(fn (Run $c) => in_array($c->status, Run::ACTIVE, true) || $c->tree_state === 'waiting')) {
            return;
        }
        $reports = $children->map(fn (Run $c) => "- {$c->droid->unit} {$c->droid->name}: ".($c->status === 'succeeded' ? self::report($c) : "could not finish ({$c->error})"))->implode("\n");
        $parent->update(['tree_state' => 'continued']);
        Run::create([
            'droid_id' => $parent->droid_id,
            'project_id' => $parent->project_id,
            'parent_run_id' => $parent->parent_run_id,
            'depth' => $parent->depth,
            'kind' => 'brief',
            'topic' => "continue:{$parent->id}",
            'input' => "Your brief was:\n".Str::limit((string) $parent->input, 1500)."\n\nReports from the droids you sent:\n{$reports}",
            'status' => 'queued',
        ]);
    }

    /** What a finished run reports up: its "report", else its "message", else its raw text. */
    public static function report(Run $run): string
    {
        $text = (string) $run->summary;
        $start = strpos($text, '{');
        $end = strrpos($text, '}');
        $data = $start !== false && $end !== false ? json_decode(substr($text, $start, $end - $start + 1), true) : null;
        $report = is_array($data) ? ($data['report'] ?? $data['message'] ?? null) : null;

        return Str::limit(is_string($report) ? $report : trim($text), 1500);
    }

    /**
     * The droids a droid may brief: its reports, one level of the chain down.
     * The CEO briefs the Directors (or the project seats when there are none),
     * a Director the Producers, Product Owners and its department's Leads,
     * and those seats the droids below them on their project.
     *
     * @return Collection<int, Droid>
     */
    private function briefable(Droid $droid, ?Project $project)
    {
        $level = $droid->level ?? Hierarchy::EXECUTOR;
        $query = Droid::with('project')->where('temporary', false)->whereNull('retired_at')->whereKeyNot($droid->id)->whereNotNull('level');
        if ($level === Hierarchy::CEO) {
            $directors = (clone $query)->where('level', Hierarchy::DIRECTOR)->exists();
            $query->when($directors, fn ($q) => $q->where('level', Hierarchy::DIRECTOR), fn ($q) => $q->whereBetween('level', [Hierarchy::LEAD, Hierarchy::PRODUCER]));
        } elseif ($level === Hierarchy::DIRECTOR) {
            $query->whereBetween('level', [Hierarchy::LEAD, Hierarchy::PRODUCER])
                ->where(fn ($q) => $q->where('level', '>', Hierarchy::LEAD)->orWhere('department', $droid->department));
        } elseif ($level >= Hierarchy::LEAD) {
            $query->where('level', '<', $level)->where('project_id', $droid->project_id)
                ->when($level === Hierarchy::LEAD, fn ($q) => $q->where('department', $droid->department));
        } else {
            return new Collection;
        }

        return $query->when($project && Hierarchy::isGlobal($level), fn ($q) => $q->where('project_id', $project->id))
            ->orderByDesc('level')->orderBy('unit')->limit(30)->get();
    }

    private function target(Droid $parent, ?Project $project, mixed $unit): ?Droid
    {
        if (! is_string($unit)) {
            return null;
        }
        $key = strtoupper(trim(Str::before(trim($unit), ' ')));

        return $this->briefable($parent, $project)->first(fn (Droid $d) => $d->unit === $key || strcasecmp($d->name, trim($unit)) === 0);
    }

    /** @param  array<mixed>  $spec */
    private function subDroid(Droid $parent, ?Project $project, array $spec): ?Droid
    {
        $role = is_string($spec['role'] ?? null) ? $spec['role'] : 'Builder';
        if ($parent->temporary || ! $project || ! in_array($role, DroidController::ROLES, true) || in_array($role, self::NOT_TEMPORARY, true)) {
            return null;
        }
        $level = Hierarchy::seatFor($role)[0];
        if ($level === null || $level >= ($parent->level ?? Hierarchy::EXECUTOR)) {
            return null; // always below the droid that spawns it
        }
        $provider = ($spec['provider'] ?? null) === 'codex' ? 'codex' : $parent->provider;
        $models = EngineModel::labels()[$provider] ?? [];
        $unit = Droid::nextUnit($provider);

        $droid = Droid::create([
            'slug' => strtolower(str_replace('-', '', $unit)),
            'unit' => $unit,
            'name' => Str::limit(is_string($spec['name'] ?? null) ? trim($spec['name']) : "{$parent->name} {$role}", 30, ''),
            'provider' => $provider,
            'model' => in_array($spec['model'] ?? null, $models, true) ? $spec['model'] : ($models[count($models) - 1] ?? $parent->model),
            'role' => $role,
            'status' => 'idle',
            'project_id' => $project->id,
            'autonomy' => 'pr',
            'instructions' => "A temporary sub-droid spawned by {$parent->unit} {$parent->name} for one brief.",
            'seed' => Droid::count() + 1,
            'temporary' => true,
            'spawned_by_id' => $parent->id,
        ]);
        Activity::create(['droid_id' => $droid->id, 'text' => "was spawned by {$parent->name} for one brief"]);

        return $droid;
    }

    private function spawnedToday(?int $projectId): int
    {
        return Run::whereNotNull('parent_run_id')->where('created_at', '>', now()->subDay())
            ->when($projectId, fn ($q) => $q->where('project_id', $projectId))->count();
    }
}
