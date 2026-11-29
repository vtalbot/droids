<?php

namespace App\Runs;

use App\Factory\AssignDroid;
use App\Factory\Escalations;
use App\Http\Controllers\Factory\DroidController;
use App\Models\Activity;
use App\Models\ChatMessage;
use App\Models\Droid;
use App\Models\EngineModel;
use App\Models\Project;
use App\Models\Run;
use App\Models\Task;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/**
 * A project's Orchestrator droid: it reads the crew and the board, then says
 * who works on which card, which crew droid answers a stuck builder's
 * question, and which droids move to a bigger or smaller model or learn a new
 * standing rule. This class writes its prompt and applies what it decided,
 * keeping only the moves the board allows.
 */
class Orchestration
{
    /** Task runs per droid the Orchestrator reads to judge its model. */
    public const RECENT_RUNS = 6;

    /** A droid whose model changed this recently keeps it, so models do not flip back and forth. */
    public const MODEL_HOLD_HOURS = 12;

    /** Moves of each kind one run may make. */
    public const MAX_MOVES = 5;

    /** Header of the rules the Orchestrator adds to a droid's instructions. */
    public const SKILLS_HEADER = 'Rules from the Orchestrator:';

    /** Roles that never take cards or answer builders. */
    private const STAFF = ['HR', 'Triager', 'Mechanic', 'Orchestrator', 'Director', 'CEO'];

    public function __construct(private AssignDroid $assign, private RunQueue $runs, private Memory $memory) {}

    /**
     * What needs a look on the project, one line each, or an empty list when the
     * board can wait. It is the run's input, so an unchanged board is not looked at twice.
     *
     * @return list<string>
     */
    public static function attention(Project $project): array
    {
        $out = [];
        $crew = Droid::where('project_id', $project->id)->whereNotIn('role', self::STAFF)->with('task')->orderBy('unit')->get();
        foreach ($crew as $d) {
            $task = $d->task;
            if (! $task) {
                continue;
            }
            if ($d->status === 'needs') {
                $out[] = "{$d->unit} {$d->name} stopped on #{$task->number} without changes.";
            } elseif ($d->status === 'blocked' && ($failed = RunQueue::lastFailure($d)) && $failed->finished_at?->lt(now()->subMinutes(15))) {
                // The Mechanic gets the first look; a droid still blocked after that needs another plan.
                $out[] = "{$d->unit} {$d->name} is still blocked on #{$task->number}.";
            } elseif ($task->builder_id === $d->id && $task->openBlockers()) {
                $out[] = "{$d->unit} {$d->name} holds #{$task->number}, which waits on #".implode(', #', $task->openBlockers()).'.';
            }
        }

        $idle = $crew->where('status', 'idle')->whereIn('role', DroidController::BUILDING_ROLES)->whereNull('task_id');
        if (! $project->auto_build && $idle->isNotEmpty()) {
            $ready = $project->tasks()->where('column', 'ready')->whereNull('builder_id')->orderByRaw(Task::BY_PRIORITY)->orderBy('position')->get()
                ->filter(fn (Task $t) => ! $t->openBlockers());
            if ($ready->isNotEmpty()) {
                $out[] = $ready->count().' Ready card(s) without a builder while '.$idle->pluck('name')->implode(', ').' wait.';
            }
        }

        // Enough finished work since the last look to judge whether each droid's model fits.
        $since = Run::where('project_id', $project->id)->where('kind', 'orchestrate')->where('status', 'succeeded')->max('id') ?? 0;
        foreach ($crew as $d) {
            $done = Run::where('droid_id', $d->id)->whereIn('kind', Run::TASK_KINDS)->whereIn('status', ['succeeded', 'failed'])->where('id', '>', $since)->count();
            if ($done >= 3) {
                $out[] = "{$d->unit} {$d->name} finished {$done} runs since the last look.";
            }
        }

        return $out;
    }

    /** @return list<string> */
    public function context(Run $run): array
    {
        $project = $run->project;
        if (! $project) {
            return ['You are the Orchestrator, but no project is selected. Say so in "message".'];
        }
        $crew = Droid::where('project_id', $project->id)->whereKeyNot($run->droid_id)->with('task')->orderBy('unit')->get();
        $models = [];
        foreach (EngineModel::labels() as $provider => $labels) {
            $models[] = "- {$provider}: ".implode(', ', $labels);
        }

        return [
            "You are the Orchestrator of {$project->name} ({$project->repo}). You keep cards moving: you decide which droid works on which card, you get a stuck builder the answer it needs from the right crew droid, and you keep each droid on a model and with standing rules that fit its work.",
            $project->auto_build ? 'Autopilot hands Ready cards to idle builders on its own; step in where it picked badly or a card is stuck.' : 'Autopilot does not build on this project, so idle builders wait for you to give them Ready cards.',
            '',
            'The crew:',
            ...($crew->isEmpty() ? ['- Nobody else is on the crew.'] : $crew->map(fn (Droid $d) => $this->droidLine($d))->all()),
            '',
            'Open cards on the board (Ideas cards are not triaged yet and cannot be built):',
            ...$this->cardLines($project),
            '',
            'Models each engine can use, as you must write them:',
            ...$models,
            'On Claude, Opus is the most capable and the most expensive, Sonnet is the middle, and Haiku is the lightest.',
            '',
            'What changed since your last look:',
            ...array_map(fn (string $l) => "- {$l}", array_filter(explode("\n", (string) $run->input))),
            '',
            'What you can do, each in its list. Leave a list empty when nothing needs changing: doing nothing is a good answer.',
            '- "unassign": take a droid off its card, which goes back to Ready. Do it when the droid holds a card whose blockers are not merged, when it stopped and another droid is a better fit, or when it is stuck and nobody can help it.',
            '- "assign": put a droid on a card "as" builder (a Builder, Fixer, Docs or Tester droid, on a Ready card whose blockers are all merged) or reviewer (a Reviewer, never the card\'s own builder). Never assign a card still in Ideas or one that waits on an open card. A droid busy on another card is left alone, unless it is stuck there.',
            '- "ask": when a builder stopped with a question, send it to the crew droid that can answer, by unit: the Planner for scope and priorities, the Designer for screens and styles, a Reviewer or another builder for code. Write the question so it stands on its own. The builder starts again with the answer.',
            '- "escalate": a problem you cannot settle from your seat (a choice between departments, architecture, a goal): hand it up the hierarchy with the "problem", two or three "options" with trade-offs and the one you "recommend" (its number). Never leave it for the person.',
            '- "models": move a droid to another model of its engine. Go smaller when its recent runs all passed quickly on small or light cards (docs, chores, small fixes) on a big model. Go bigger when it failed, stopped or needed several review rounds on work its model is too small for. Change only with evidence from its runs above, at most one step at a time, and never for a droid marked "model just changed".',
            '- "skills": add one short standing rule to a droid\'s instructions when its runs show the same mistake twice, such as forgetting tests or a convention. Write it as an instruction to that droid, in one sentence, and never repeat a rule it already has.',
            'Write "message" for the person in the project discussion: two to four sentences on what you changed and why, naming droids and cards. When you changed nothing, say in one sentence that the board looks right.',
        ];
    }

    /**
     * Apply what the Orchestrator decided, keeping only the moves the board allows,
     * and post what it said with the list of what actually changed.
     *
     * @param  array<mixed>  $data
     */
    public function apply(Run $run, array $data, string $raw = ''): void
    {
        $project = $run->project;
        $done = [];
        if ($project) {
            $crew = Droid::where('project_id', $project->id)->whereKeyNot($run->droid_id)->get()->keyBy(fn (Droid $d) => strtoupper($d->unit));
            $done = [
                ...$this->unassign($run, $crew, $this->items($data['unassign'] ?? null)),
                ...$this->assignCards($run, $project, $crew, $this->items($data['assign'] ?? null)),
                ...$this->ask($run, $project, $crew, $this->items($data['ask'] ?? null)),
                ...$this->escalate($run, $project, $this->items($data['escalate'] ?? null)),
                ...$this->models($run, $crew, $this->items($data['models'] ?? null)),
                ...$this->skills($run, $crew, $this->items($data['skills'] ?? null)),
            ];
            $this->memory->remember($project, $run->droid, Memory::facts($data['remember'] ?? null));
        }

        $text = is_string($data['message'] ?? null) ? Str::limit($data['message'], 3000) : ($raw !== '' ? Str::limit($raw, 3000) : 'I looked at the board but could not decide anything.');
        if ($done !== []) {
            $text .= "\n\nWhat I changed:\n".implode("\n", array_map(fn (string $l) => "- {$l}", $done));
        }
        ChatMessage::create([
            'droid_id' => $run->droid_id,
            'topic' => Conversation::storedTopic((string) $run->topic),
            'kind' => 'agent',
            'payload' => array_filter([
                'text' => $text,
                'reasoning' => is_string($data['reasoning'] ?? null) ? Str::limit($data['reasoning'], 1000) : null,
            ]),
        ]);
    }

    /**
     * @param  Collection<string, Droid>  $crew
     * @param  list<array<mixed>>  $items
     * @return list<string>
     */
    private function unassign(Run $run, Collection $crew, array $items): array
    {
        $done = [];
        foreach ($items as $item) {
            $d = $this->droid($crew, $item['droid'] ?? null);
            if (! $d || ! $d->task_id || $this->running($d)) {
                continue;
            }
            $number = $d->task?->number;
            $this->runs->release($d);
            $why = $this->text($item['why'] ?? null, 200);
            Activity::create(['droid_id' => $d->id, 'text' => "taken off #{$number} by {$run->droid->name}".($why ? ": {$why}" : '')]);
            $done[] = "Took {$d->unit} {$d->name} off #{$number}".($why ? ": {$why}" : '.');
        }

        return $done;
    }

    /**
     * @param  Collection<string, Droid>  $crew
     * @param  list<array<mixed>>  $items
     * @return list<string>
     */
    private function assignCards(Run $run, Project $project, Collection $crew, array $items): array
    {
        $done = [];
        foreach ($items as $item) {
            $d = $this->droid($crew, $item['droid'] ?? null);
            $task = is_numeric($item['number'] ?? null) ? $project->tasks()->where('number', (int) $item['number'])->first() : null;
            $as = ($item['as'] ?? 'builder') === 'reviewer' ? 'reviewer' : 'builder';
            if (! $d || ! $task || in_array($task->column, ['backlog', 'done'], true)) {
                continue;
            }
            $d->refresh();
            if ($as === 'builder') {
                if (! in_array($d->role, DroidController::BUILDING_ROLES, true) || $task->builder_id === $d->id || $task->openBlockers()) {
                    continue;
                }
                if (! $this->free($d, $task)) {
                    continue;
                }
                // The card's current builder steps aside, unless it is running right now.
                if ($task->builder && $task->builder->isNot($d)) {
                    if ($this->running($task->builder)) {
                        continue;
                    }
                    $this->runs->release($task->builder);
                    $task->refresh();
                }
            } else {
                if ($d->role !== 'Reviewer' || $task->builder_id === $d->id || $task->reviewer_id === $d->id || RunQueue::busyElsewhere($d, $task) && ! $this->stuck($d)) {
                    continue;
                }
            }
            if ($d->task_id && $d->task_id !== $task->id && $this->stuck($d)) {
                $this->runs->release($d);
                $d->refresh();
            }
            ($this->assign)($task->fresh() ?? $task, $d, $as);
            $done[] = ($as === 'builder' ? 'Gave' : 'Asked')." {$d->unit} {$d->name} ".($as === 'builder' ? "#{$task->number} to build." : "to review #{$task->number}.");
        }

        return $done;
    }

    /**
     * Send a stuck builder's question to the crew droid that can answer. The builder
     * starts again with the answer when it comes back.
     *
     * @param  Collection<string, Droid>  $crew
     * @param  list<array<mixed>>  $items
     * @return list<string>
     */
    private function ask(Run $run, Project $project, Collection $crew, array $items): array
    {
        $done = [];
        foreach ($items as $item) {
            $to = $this->droid($crew, $item['to'] ?? null);
            $task = is_numeric($item['number'] ?? null) ? $project->tasks()->where('number', (int) $item['number'])->first() : null;
            $question = $this->text($item['question'] ?? null, 500);
            if (! $to || ! $task || ! $question || in_array($to->role, self::STAFF, true) || $task->builder_id === $to->id) {
                continue;
            }
            // Once per card: a card already asked about waits for that answer.
            if (! $this->conversation()->askForBuilder($task, $question, $to)) {
                continue;
            }
            $done[] = "Asked {$to->unit} {$to->name} about #{$task->number}: {$question}";
        }

        return $done;
    }

    /**
     * Hand problems the Orchestrator cannot settle up the hierarchy.
     *
     * @param  list<array<mixed>>  $items
     * @return list<string>
     */
    private function escalate(Run $run, Project $project, array $items): array
    {
        $done = [];
        foreach ($items as $item) {
            $task = is_numeric($item['number'] ?? null) ? $project->tasks()->where('number', (int) $item['number'])->first() : null;
            $problem = $this->text($item['problem'] ?? null, 2000);
            if (! $problem) {
                continue;
            }
            $parsed = Escalations::parseBlock('```escalate '.json_encode(['problem' => $problem, 'options' => $item['options'] ?? [], 'recommend' => $item['recommend'] ?? null]).' ```');
            $e = app(Escalations::class)->open($project, $task, $run->droid, 'question', $problem, $parsed['options'] ?? [], $parsed['recommend'] ?? null);
            $done[] = 'Handed '.($task ? "#{$task->number}" : 'a problem').' up'.($e->to ? " to {$e->to->unit} {$e->to->name}" : '').": {$problem}";
        }

        return $done;
    }

    /**
     * @param  Collection<string, Droid>  $crew
     * @param  list<array<mixed>>  $items
     * @return list<string>
     */
    private function models(Run $run, Collection $crew, array $items): array
    {
        $done = [];
        foreach ($items as $item) {
            $d = $this->droid($crew, $item['droid'] ?? null);
            $model = $this->text($item['model'] ?? null, 60);
            if (! $d || ! $model || $model === $d->model || ! in_array($model, EngineModel::labels()[$d->provider] ?? [], true) || self::modelJustChanged($d)) {
                continue;
            }
            $from = $d->model;
            $d->update(['model' => $model]);
            $why = $this->text($item['why'] ?? null, 200);
            Activity::create(['droid_id' => $d->id, 'text' => "switched to {$model}, by {$run->droid->name}".($why ? ": {$why}" : '')]);
            $done[] = "Moved {$d->unit} {$d->name} from {$from} to {$model}".($why ? ": {$why}" : '.');
        }

        return $done;
    }

    /**
     * @param  Collection<string, Droid>  $crew
     * @param  list<array<mixed>>  $items
     * @return list<string>
     */
    private function skills(Run $run, Collection $crew, array $items): array
    {
        $done = [];
        foreach ($items as $item) {
            $d = $this->droid($crew, $item['droid'] ?? null);
            $rule = $this->text($item['rule'] ?? null, 300);
            if (! $d || ! $rule) {
                continue;
            }
            $current = trim((string) $d->instructions);
            if (Str::contains(Str::lower($current), Str::lower(rtrim($rule, '.')))) {
                continue;
            }
            $next = str_contains($current, self::SKILLS_HEADER)
                ? "{$current}\n- {$rule}"
                : trim($current."\n\n".self::SKILLS_HEADER."\n- {$rule}");
            if (mb_strlen($next) > 5000) {
                continue;
            }
            $d->update(['instructions' => $next]);
            Activity::create(['droid_id' => $d->id, 'text' => "learned a rule from {$run->droid->name}: {$rule}"]);
            $done[] = "Taught {$d->unit} {$d->name}: {$rule}";
        }

        return $done;
    }

    private function conversation(): Conversation
    {
        // Resolved late: Conversation builds this class when it applies a run.
        return app(Conversation::class);
    }

    /** Whether the droid's model changed in the last MODEL_HOLD_HOURS. */
    public static function modelJustChanged(Droid $droid): bool
    {
        return Activity::where('droid_id', $droid->id)->where('text', 'like', 'switched to %')
            ->where('created_at', '>', now()->subHours(self::MODEL_HOLD_HOURS))->exists();
    }

    private function droidLine(Droid $d): string
    {
        $line = "- {$d->unit} {$d->name}: {$d->role} on {$d->provider} {$d->model}, {$d->status}";
        if ($d->task) {
            $line .= " on #{$d->task->number}";
        }
        if ($d->step && in_array($d->status, ['needs', 'blocked'], true)) {
            $line .= ' ('.($d->status === 'needs' ? 'it said' : 'error').': '.Str::limit($d->step, 300).')';
        }
        if (self::modelJustChanged($d)) {
            $line .= ', model just changed';
        }
        $runs = Run::with('task')->where('droid_id', $d->id)->whereIn('kind', Run::TASK_KINDS)->whereIn('status', ['succeeded', 'failed'])
            ->latest('id')->limit(self::RECENT_RUNS)->get();
        if ($runs->isNotEmpty()) {
            $line .= '. Recent runs: '.$runs->map(function (Run $r) {
                $minutes = $r->started_at && $r->finished_at ? (int) round($r->started_at->diffInMinutes($r->finished_at)) : null;
                $labels = $r->task?->labels ? ' ['.implode(', ', $r->task->labels).']' : '';

                return "#{$r->task?->number}{$labels} {$r->kind} {$r->status}".($minutes !== null ? " in {$minutes} min" : '').($r->model ? " on {$r->model}" : '');
            })->implode('; ');
        }
        $rules = Str::of((string) $d->instructions)->after(self::SKILLS_HEADER)->trim();
        if (str_contains((string) $d->instructions, self::SKILLS_HEADER) && $rules->isNotEmpty()) {
            $line .= '. Rules it has: '.$rules->replace("\n", ' ')->limit(400);
        }

        return $line;
    }

    /** @return list<string> */
    private function cardLines(Project $project): array
    {
        $out = [];
        $tasks = $project->tasks()->where('column', '!=', 'done')->with(['builder', 'reviewer'])->orderByRaw(Task::BY_PRIORITY)->orderBy('position')->limit(60)->get();
        $names = ['backlog' => 'Ideas', 'ready' => 'Ready', 'progress' => 'Building', 'review' => 'Reviewing'];
        foreach ($tasks as $t) {
            /** @var Task $t */
            $bits = [$names[$t->column] ?? $t->column];
            if ($t->priorityName()) {
                $bits[] = $t->priorityName();
            }
            if ($t->builder) {
                $bits[] = "builder {$t->builder->unit}";
            }
            if ($t->reviewer) {
                $bits[] = "reviewer {$t->reviewer->unit}";
            }
            if ($open = $t->openBlockers()) {
                $bits[] = 'waits on #'.implode(', #', $open);
            }
            $line = "- #{$t->number} {$t->title}".($t->labels ? ' ['.implode(', ', $t->labels).']' : '').' ('.implode(', ', $bits).')';
            if ($t->question) {
                $line .= ' Question'.($t->question_for ? " for the {$t->question_for}" : ' for the person').': '.Str::limit($t->question, 200).($t->answer ? ' Answer: '.Str::limit($t->answer, 300) : ' (no answer yet)');
            }
            $out[] = $line;
        }

        return $out ?: ['- None.'];
    }

    /** A droid that can take this card: idle, already on it, or stuck on another card. */
    private function free(Droid $d, Task $task): bool
    {
        return $d->task_id === null || $d->task_id === $task->id || $d->status === 'idle' || $this->stuck($d);
    }

    /** Stopped or blocked on its card, so taking it off loses no work. */
    private function stuck(Droid $d): bool
    {
        return in_array($d->status, ['needs', 'blocked'], true);
    }

    /** Whether a worker is running one of the droid's task runs right now. */
    private function running(Droid $d): bool
    {
        return Run::where('droid_id', $d->id)->whereIn('kind', Run::TASK_KINDS)->where('status', 'running')->exists();
    }

    /** @param  Collection<string, Droid>  $crew */
    private function droid(Collection $crew, mixed $unit): ?Droid
    {
        if (! is_string($unit)) {
            return null;
        }
        // "CL-03" or "CL-03 Bolt".
        $key = strtoupper(trim(Str::before(trim($unit), ' ')));

        return $crew->get($key) ?? $crew->first(fn (Droid $d) => strcasecmp($d->name, trim($unit)) === 0);
    }

    /** @return list<array<mixed>> */
    private function items(mixed $list): array
    {
        return array_values(array_slice(array_filter(is_array($list) ? $list : [], 'is_array'), 0, self::MAX_MOVES));
    }

    private function text(mixed $value, int $limit): ?string
    {
        return is_string($value) && trim($value) !== '' ? Str::limit(trim($value), $limit, '') : null;
    }
}
