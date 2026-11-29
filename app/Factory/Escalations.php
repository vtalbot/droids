<?php

namespace App\Factory;

use App\GitHub\RepositoryWriter;
use App\Http\Controllers\Factory\DroidController;
use App\Models\Activity;
use App\Models\ChatMessage;
use App\Models\Droid;
use App\Models\EngineModel;
use App\Models\Escalation;
use App\Models\Project;
use App\Models\Run;
use App\Models\Task;
use App\Runs\Memory;
use App\Runs\Orchestration;
use App\Runs\RunQueue;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/**
 * Hands problems up the hierarchy. A droid that cannot finish writes up the
 * problem with options, steps off the card, and the nearest seat above decides
 * with one verb, within what its level may decide, or hands it up again.
 * Every loop guard lives here, in code: one way up, a bounce check, a daily
 * cap per card, a timeout per seat and batching at the top.
 */
class Escalations
{
    /** Escalations one card may raise in a day before the next one is parked. */
    public const MAX_PER_DAY = 3;

    /** Minutes a decide run may wait for a worker before the card goes up a seat. */
    public const DECIDE_TIMEOUT = 30;

    /** Minutes between two decide runs of a Director or the CEO, which decide in batches. */
    public const BATCH_MINUTES = 60;

    /** Escalations one decide run looks at. */
    public const MAX_BATCH = 5;

    /** Hours a decided problem counts as a bounce when it comes back on the same card. */
    public const BOUNCE_HOURS = 24;

    public const VERBS = ['decide', 'reshape', 'reassign', 'consult', 'escalate', 'defer', 'drop', 'reserve'];

    /** Matters only the person decides: a seat marks them reserved and they wait in the person's inbox. */
    public const RESERVED = [
        'money' => 'spending money or changing subscriptions',
        'secrets' => 'secrets, credentials and API keys',
        'production' => 'deploying to production, DNS and domains',
        'delete' => 'deleting data, repositories or environments',
        'external' => 'messages to people outside the factory',
    ];

    public function __construct(
        private Hierarchy $hierarchy,
        private RunQueue $runs,
        private AssignDroid $assign,
        private RepositoryWriter $writer,
        private Memory $memory,
    ) {}

    /**
     * Raise a problem: the droid steps off its card and the nearest seat above
     * gets it. A card with a pending escalation keeps that one.
     *
     * @param  list<array{option: string, tradeoffs?: string}>  $options
     */
    public function open(Project $project, ?Task $task, ?Droid $from, string $kind, string $problem, array $options = [], ?int $recommend = null, ?string $tried = null): Escalation
    {
        if ($task && ($pending = Escalation::where('task_id', $task->id)->whereIn('status', Escalation::HOLDING)->first())) {
            return $pending;
        }
        $problem = Str::limit(trim($problem) ?: 'It could not finish and did not say why.', 3000);
        $signature = self::signature($problem);
        $history = [];

        // The same problem decided lately on this card: that decision did not hold, so start above it.
        $bounced = $task ? Escalation::where('task_id', $task->id)->where('signature', $signature)->where('status', 'decided')
            ->where('decided_at', '>', now()->subHours(self::BOUNCE_HOURS))->latest('id')->first() : null;
        if ($bounced) {
            $history = $bounced->history ?? [];
            if ($by = $bounced->decision['by'] ?? null) {
                $history[] = ['droid' => (int) $by, 'unit' => (string) ($bounced->decision['unit'] ?? ''), 'level' => null, 'note' => 'Its decision did not hold.', 'at' => now()->toIso8601String()];
            }
        }

        $escalation = Escalation::create([
            'project_id' => $project->id,
            'task_id' => $task?->id,
            'from_droid_id' => $from?->id,
            'department' => $from->department ?? 'engineering',
            'kind' => $kind,
            'problem' => $problem,
            'tried' => $tried ? Str::limit(trim($tried), 2000) : null,
            'options' => array_slice($options, 0, 4) ?: null,
            'recommend' => $recommend !== null && isset($options[$recommend]) ? $recommend : null,
            'history' => $history,
            'signature' => $signature,
        ]);
        // The manager's daily meeting looks for why it got stuck, so the next card does not.
        if ($from) {
            app(Meetings::class)->report($from, $project, 'escalation', ($task ? "Stuck on #{$task->number} {$task->title}: " : '').$problem);
        }

        // The droid steps off the card, so it can take other work while the card is decided.
        if ($from && $task && ($from->task_id === $task->id)) {
            $this->runs->release($from);
        }

        $raised = $task ? Escalation::where('task_id', $task->id)->where('created_at', '>', now()->subDay())->count() : 1;
        if ($raised > self::MAX_PER_DAY) {
            $escalation->update(['status' => 'parked']);
            $this->say($project, $from, "#{$task->number} came back up ".($raised - 1).' times today, so I parked it for the CEO\'s digest instead of starting more runs.');

            return $escalation;
        }

        $this->route($escalation);

        return $escalation->refresh();
    }

    /** Send an escalation to the next seat it has not passed yet, or park it when none is left. */
    public function route(Escalation $escalation): void
    {
        $passed = $escalation->passedThrough();
        $decider = null;
        $from = $escalation->from;
        if ($from) {
            foreach ($this->hierarchy->chain($from, $escalation->project) as $seat) {
                if (! in_array($seat->id, $passed, true)) {
                    $decider = $seat;
                    break;
                }
            }
        } else {
            $decider = Droid::where('project_id', $escalation->project_id)->where('level', Hierarchy::PRODUCT_OWNER)->orderBy('unit')->first();
        }

        if (! $decider) {
            $escalation->update(['status' => 'parked', 'to_droid_id' => null, 'run_id' => null]);
            $task = $escalation->task;
            $this->say($escalation->project, $from, ($task ? "#{$task->number}" : 'A problem').' went up every seat without a decision, so it is parked for the person to look at on the overview.');

            return;
        }

        $escalation->update(['status' => 'open', 'to_droid_id' => $decider->id, 'run_id' => null, 'routed_at' => now()]);
        $task = $escalation->task;
        $this->say($escalation->project, $from, ($task ? "I handed #{$task->number}" : 'I handed a problem')." to {$decider->unit} {$decider->name}, the ".Hierarchy::levelName($decider->level).': '.Str::limit($escalation->problem, 300));
        $this->dispatch($decider);
    }

    /**
     * Start decide runs for seats with escalations waiting, and move escalations
     * whose seat did not answer in time up one seat. Runs every autopilot tick.
     *
     * @return int decide runs started
     */
    public function tick(): int
    {
        $this->timeouts();
        $started = 0;
        $deciders = Escalation::where('status', 'open')->whereNotNull('to_droid_id')->distinct()->pluck('to_droid_id');
        foreach (Droid::whereIn('id', $deciders)->get() as $droid) {
            $started += $this->dispatch($droid) ? 1 : 0;
        }

        return $started;
    }

    /** Queue one decide run for the seat's waiting escalations, unless it is busy or batching. */
    public function dispatch(Droid $droid): bool
    {
        if (Run::where('droid_id', $droid->id)->whereIn('kind', ['decide', 'consult'])->whereIn('status', Run::ACTIVE)->exists()) {
            return false;
        }
        if (Hierarchy::isGlobal($droid->level) && Run::where('droid_id', $droid->id)->where('kind', 'decide')->where('created_at', '>', now()->subMinutes(self::BATCH_MINUTES))->exists()) {
            return false; // Directors and the CEO decide at most once an hour, everything waiting at once
        }
        $waiting = Escalation::where('to_droid_id', $droid->id)->where('status', 'open')->orderBy('id')->limit(self::MAX_BATCH)->get();
        if ($waiting->isEmpty()) {
            return false;
        }
        $run = Run::create([
            'droid_id' => $droid->id,
            'project_id' => $waiting->pluck('project_id')->unique()->count() === 1 ? $waiting->first()->project_id : null,
            'kind' => 'decide',
            'topic' => 'decide:'.$waiting->pluck('id')->implode('-'),
            'input' => 'Decide the escalations above.',
            'status' => 'queued',
        ]);
        Escalation::whereIn('id', $waiting->pluck('id'))->update(['status' => 'deciding', 'run_id' => $run->id]);

        return true;
    }

    /** Escalations whose decide run never started, or failed, go up one seat. */
    public function timeouts(): void
    {
        $stale = Escalation::with('run', 'to')->whereIn('status', ['deciding', 'consulting'])->get()->filter(function (Escalation $e) {
            $run = $e->run;

            return ! $run || $run->status === 'failed' || $run->status === 'cancelled'
                || ($run->status === 'queued' && $run->created_at?->lt(now()->subMinutes(self::DECIDE_TIMEOUT)));
        });
        foreach ($stale as $e) {
            if ($e->status === 'consulting') {
                // The peer did not answer: the decider decides without it.
                $e->update(['status' => 'open', 'run_id' => null, 'consult' => [...($e->consult ?? []), 'answer' => '(no answer)']]);

                continue;
            }
            if ($e->run && $e->run->status === 'queued') {
                $e->run->update(['status' => 'cancelled', 'error' => 'Nobody picked up the decision in time', 'finished_at' => now()]);
            }
            $this->passUp($e, $e->to, 'Did not decide in time.');
        }
    }

    /**
     * The escalations a decide run covers, still waiting on that run.
     *
     * @return Collection<int, Escalation>
     */
    public static function forRun(Run $run): Collection
    {
        $ids = array_map('intval', explode('-', Str::after((string) $run->topic, ':')));

        return Escalation::with(['project', 'task', 'from'])->whereIn('id', $ids)->where('run_id', $run->id)->get();
    }

    /**
     * The decide run's prompt context: each escalation, the seat's authority and the verbs.
     *
     * @return list<string>
     */
    public function context(Run $run): array
    {
        $droid = $run->droid;
        $level = $droid->level ?? Hierarchy::EXECUTOR;
        $lines = [
            'You are a '.Hierarchy::levelName($droid->level).' in the droid hierarchy. Droids below you could not finish their work and handed it up to you with what they tried and the options they see. Decide each one so the work keeps moving without the person: they only see a global view of the projects.',
            '',
        ];
        foreach (self::forRun($run) as $e) {
            $lines = [...$lines, ...$this->describe($e), ''];
        }

        return [...$lines,
            'What you may decide at your level:',
            ...array_map(fn (string $l) => "- {$l}", $this->authority($level)),
            'Anything else goes up: use "escalate" with your own recommendation added. The person is never asked; the seat above you is.',
            'The only exception is a reserved matter, which no droid decides: '.implode('; ', array_map(fn (string $k, string $v) => "{$k} ({$v})", array_keys(self::RESERVED), self::RESERVED)).'. For one, use "reserve" with its "category" and a "question" the person can answer in a sentence, plus your "recommendation".',
            '',
            'Give one decision per escalation, by its id, with one "verb":',
            '- "decide": settle it. Put the answer the droid needs in "answer" (pick an option with "option", its number, when one fits). The card goes back to Ready with your answer, to the same droid when it is free.',
            '- "reshape": rewrite the card. "criteria" replaces its acceptance criteria; "split" lists titles of smaller cards to create in Ideas.',
            '- "reassign": give the card to another droid on the project by unit in "droid", and optionally a bigger model in "model".',
            '- "consult": ask one other droid a question first ("to" by unit, "question"). You get its answer and decide then. Only once per escalation.',
            '- "escalate": hand it up, with your recommendation in "recommendation".',
            '- "defer": move the card back to Ideas for a later milestone. "drop": close the card as not planned, with "why".',
            'Prefer deciding over escalating when the choice is yours to make. Recommendations from below are a starting point, not an order.',
            'In "remember", write lessons so this problem does not come back: "scope" is "project" (this project only), "department" or "level" (every project, so never name a project there), with an optional "level" (0 executors and up).',
            'Write "message" for the project discussion: one or two sentences per decision, naming the card and what you decided.',
        ];
    }

    /**
     * Apply a decide run's answer. Escalations left without a valid decision go up a seat.
     *
     * @param  array<mixed>  $data
     */
    public function apply(Run $run, array $data): void
    {
        $decider = $run->droid;
        $pending = self::forRun($run)->keyBy('id');
        foreach (is_array($data['decisions'] ?? null) ? $data['decisions'] : [] as $d) {
            if (! is_array($d) || ! is_numeric($d['id'] ?? null) || ! ($e = $pending->pull((int) $d['id']))) {
                continue;
            }
            $this->decideOne($e, $decider, $d);
        }
        foreach ($pending as $e) {
            $this->passUp($e, $decider, 'Gave no decision.');
        }

        foreach (is_array($data['remember'] ?? null) ? array_slice($data['remember'], 0, 5) : [] as $r) {
            if (is_array($r) && is_string($r['text'] ?? null)) {
                $project = $run->project ?? self::forProject($r);
                $this->memory->write($decider, is_string($r['scope'] ?? null) ? $r['scope'] : 'project', $r['text'], $project, is_numeric($r['level'] ?? null) ? (int) $r['level'] : null);
            }
        }
        if (is_string($data['message'] ?? null) && $run->project) {
            $this->say($run->project, $decider, Str::limit($data['message'], 2000));
        }
    }

    /** A peer's answer to a consult: the decider decides again with it. */
    public function consulted(Run $run, string $answer): void
    {
        $id = (int) Str::after((string) $run->topic, ':');
        $e = Escalation::whereKey($id)->where('status', 'consulting')->where('run_id', $run->id)->first();
        if (! $e) {
            return;
        }
        $e->update(['status' => 'open', 'run_id' => null, 'consult' => [...($e->consult ?? []), 'answer' => Str::limit($answer, 2000)]]);
        if ($e->to) {
            $this->dispatch($e->to);
        }
    }

    /** @return list<string> */
    public function consultContext(Run $run): array
    {
        $id = (int) Str::after((string) $run->topic, ':');
        $e = Escalation::with(['project', 'task', 'from', 'to'])->find($id);
        if (! $e) {
            return ['The question you were asked is gone. Say so in "message".'];
        }

        return [
            "{$e->to?->unit} {$e->to?->name}, the ".Hierarchy::levelName($e->to?->level).', is deciding a problem and asks for your view before deciding.',
            '',
            ...$this->describe($e),
            '',
            'Their question to you: '.($e->consult['question'] ?? ''),
            'Answer it in "message", from what you know of the code, the design or the plan. Be specific and short.',
        ];
    }

    /** @param  array<mixed>  $d */
    private function decideOne(Escalation $e, Droid $decider, array $d): void
    {
        $verb = in_array($d['verb'] ?? null, self::VERBS, true) ? $d['verb'] : 'escalate';
        $level = $decider->level ?? Hierarchy::EXECUTOR;
        if (! $this->allowed($verb, $level, $d)) {
            $this->passUp($e, $decider, "Wanted to {$verb}, which is above its level. ".$this->text($d['answer'] ?? $d['recommendation'] ?? $d['why'] ?? null, 400));

            return;
        }

        $done = match ($verb) {
            'decide' => $this->decided($e, $decider, $this->text($d['answer'] ?? null, 3000) ?? $this->optionText($e, $d['option'] ?? null)),
            'reshape' => $this->reshaped($e, $decider, $this->text($d['criteria'] ?? null, 3000), array_slice(array_values(array_filter(is_array($d['split'] ?? null) ? $d['split'] : [], 'is_string')), 0, 5)),
            'reassign' => $this->reassigned($e, $decider, $d['droid'] ?? null, $this->text($d['model'] ?? null, 60)),
            'consult' => $this->consult($e, $decider, $d['to'] ?? null, $this->text($d['question'] ?? null, 1000)),
            'defer' => $this->deferred($e, $decider),
            'drop' => $this->dropped($e, $decider, $this->text($d['why'] ?? null, 500)),
            'reserve' => $this->reserved($e, $decider, $d['category'] ?? null, $this->text($d['question'] ?? null, 1000), $this->text($d['recommendation'] ?? null, 1000)),
            default => false,
        };
        if (! $done) {
            $this->passUp($e, $decider, $this->text($d['recommendation'] ?? $d['answer'] ?? null, 1000) ?? 'Handed it up.');
        }
    }

    /**
     * What a level may decide, in plain words, matching allowed().
     *
     * @return list<string>
     */
    public function authority(int $level): array
    {
        $out = ['decide: answer the question or pick the approach', 'consult one peer', 'escalate'];
        if ($level >= Hierarchy::LEAD) {
            $out[] = 'reshape: split a card into smaller ones';
            $out[] = 'reassign within your department, with at most one model step';
        }
        if ($level >= Hierarchy::PRODUCT_OWNER) {
            $out[] = 'reshape: rewrite acceptance criteria (scope)';
            $out[] = 'defer or drop cards';
        }
        if ($level >= Hierarchy::PRODUCER) {
            $out[] = 'reassign to any droid on the project, on any model';
        }
        if ($level >= Hierarchy::DIRECTOR) {
            $out[] = 'architecture changes and department standards';
        }
        if ($level >= Hierarchy::CEO) {
            $out[] = 'milestone goals, project priorities and releases';
        }

        return $out;
    }

    /** @param  array<mixed>  $d */
    private function allowed(string $verb, int $level, array $d): bool
    {
        return match ($verb) {
            'decide', 'consult', 'escalate', 'reserve' => true,
            'reshape' => $level >= Hierarchy::LEAD && (empty($d['criteria']) || $level >= Hierarchy::PRODUCT_OWNER),
            'reassign' => $level >= Hierarchy::LEAD,
            'defer', 'drop' => $level >= Hierarchy::PRODUCT_OWNER,
            default => false,
        };
    }

    /** @param  array<string, mixed>  $extra */
    private function decided(Escalation $e, ?Droid $decider, ?string $answer, array $extra = []): bool
    {
        if (! $answer) {
            return false;
        }
        $this->close($e, $decider, ['verb' => 'decide', 'answer' => $answer, ...$extra]);
        $task = $e->task;
        if (! $task) {
            return true;
        }
        $task->update([
            'question' => Str::limit($e->problem, 500),
            'question_for' => $decider->role ?? 'person',
            'answer' => Str::limit($answer, 4000),
            'column' => $task->column === 'progress' ? 'ready' : $task->column,
            // A card still in Ideas is triaged again with the answer.
            ...($task->column === 'backlog' ? ['triaged_at' => null] : []),
        ]);
        // Back to the droid that raised it, when it is free; else autopilot hands the card out.
        $from = $e->from;
        if ($from && $task->column === 'ready' && ! $task->builder_id && $from->status === 'idle' && ! $from->task_id
            && in_array($from->role, DroidController::BUILDING_ROLES, true) && ! $task->openBlockers()) {
            ($this->assign)($task->fresh() ?? $task, $from, 'builder');
        } elseif ($task->column === 'review' && $task->builder && $task->pullRequest) {
            $this->runs->queueFix($task->fresh() ?? $task, $task->pullRequest, 'Your '.($decider->role ?? 'person').' decided: '.$answer, extraRound: true);
        }

        return true;
    }

    /** A reserved matter: it waits in the person's inbox with the seat's question and recommendation. */
    private function reserved(Escalation $e, Droid $decider, mixed $category, ?string $question, ?string $recommendation): bool
    {
        if (! is_string($category) || ! isset(self::RESERVED[$category]) || ! $question) {
            return false;
        }
        $e->update([
            'status' => 'reserved',
            'to_droid_id' => null,
            'run_id' => null,
            'decision' => ['verb' => 'reserve', 'category' => $category, 'question' => $question, 'recommendation' => $recommendation, 'by' => $decider->id, 'unit' => $decider->unit],
        ]);
        $this->say($e->project, $decider, ($e->task ? "#{$e->task->number}" : 'A problem').' needs the person ('.self::RESERVED[$category]."): {$question}");

        return true;
    }

    /**
     * The person answers a reserved or parked escalation, or reverses a decision
     * a seat made: the card goes on with the person's answer.
     */
    public function personDecides(Escalation $e, string $answer): bool
    {
        if (! in_array($e->status, ['reserved', 'parked', 'decided'], true)) {
            return false;
        }
        $previous = $e->status === 'decided' ? $e->decision : null;

        return $this->decided($e, null, Str::limit(trim($answer), 3000, ''), $previous ? ['reverses' => Arr::except($previous, ['reverses'])] : []);
    }

    /** The person hands a reserved or parked escalation back to the droids, with a note. */
    public function handBack(Escalation $e, ?string $note): void
    {
        if (! in_array($e->status, ['reserved', 'parked'], true)) {
            return;
        }
        $history = [...($e->history ?? []), ['droid' => 0, 'unit' => 'person', 'level' => null, 'note' => 'The person handed it back: '.($note ? Str::limit($note, 500) : 'decide it yourselves.'), 'at' => now()->toIso8601String()]];
        $first = $this->hierarchy->manager($e->from ?? new Droid(['level' => Hierarchy::EXECUTOR, 'department' => $e->department]), $e->project, $e->department);
        $e->update(['status' => 'open', 'history' => $history, 'decision' => null, 'to_droid_id' => $first?->id, 'routed_at' => now()]);
        if ($first) {
            $this->dispatch($first);
        } else {
            $e->update(['status' => 'parked']);
        }
    }

    /** @param  list<string>  $split */
    private function reshaped(Escalation $e, Droid $decider, ?string $criteria, array $split): bool
    {
        $task = $e->task;
        if (! $task || (! $criteria && $split === [])) {
            return false;
        }
        $project = $e->project;
        $made = [];
        if ($project->isLinked()) {
            if ($criteria) {
                rescue(fn () => $this->writer->appendToIssue($project, $task->number, "## Acceptance criteria (revised by {$decider->unit} {$decider->name})\n\n{$criteria}"), null, false);
            }
            foreach ($split as $title) {
                $new = rescue(fn () => $this->writer->createIssue($project, Str::limit(trim($title), 200, ''), $task->labels ?? [], $task->feature?->milestone, "Split from #{$task->number} by {$decider->unit} {$decider->name}."), null, false);
                if ($new) {
                    $made[] = $new->number;
                }
            }
        }
        $answer = trim(($criteria ? "New acceptance criteria:\n{$criteria}\n" : '').($made ? 'Split into #'.implode(', #', $made).'.' : ''));
        $this->close($e, $decider, ['verb' => 'reshape', 'answer' => $answer, 'split' => $made]);
        $task->update(['question' => Str::limit($e->problem, 500), 'question_for' => $decider->role, 'answer' => Str::limit($answer, 4000), 'column' => $task->column === 'progress' ? 'ready' : $task->column]);

        return true;
    }

    private function reassigned(Escalation $e, Droid $decider, mixed $unit, ?string $model): bool
    {
        $task = $e->task;
        $to = is_string($unit) ? Droid::where('project_id', $e->project_id)->where(fn ($q) => $q->where('unit', strtoupper(trim(Str::before(trim($unit), ' '))))->orWhere('name', trim($unit)))->first() : null;
        if (! $task || ! $to || ! in_array($to->role, DroidController::BUILDING_ROLES, true) || $to->task_id || $task->openBlockers()) {
            return false;
        }
        $level = $decider->level ?? Hierarchy::EXECUTOR;
        if ($level < Hierarchy::PRODUCER && $to->department !== $decider->department) {
            return false;
        }
        if ($model && $model !== $to->model && in_array($model, EngineModel::labels()[$to->provider] ?? [], true) && ! Orchestration::modelJustChanged($to)) {
            $to->update(['model' => $model]);
            Activity::create(['droid_id' => $to->id, 'text' => "switched to {$model}, by {$decider->name}: to take #{$task->number}"]);
        }
        $this->close($e, $decider, ['verb' => 'reassign', 'droid' => $to->unit, 'model' => $to->model]);
        if ($task->column === 'progress') {
            $task->update(['column' => 'ready', 'builder_id' => null]);
        }
        $fresh = $task->fresh();
        if ($fresh && in_array($fresh->column, ['ready', 'backlog'], true)) {
            ($this->assign)($fresh, $to, 'builder');
        }

        return true;
    }

    private function consult(Escalation $e, Droid $decider, mixed $unit, ?string $question): bool
    {
        if (! $question || $e->consult !== null || ! is_string($unit)) {
            return false;
        }
        $key = strtoupper(trim(Str::before(trim($unit), ' ')));
        $peer = Droid::where('unit', $key)->whereKeyNot($decider->id)->whereNotIn('role', ['HR'])
            ->where(fn ($q) => $q->where('project_id', $e->project_id)->orWhereNull('project_id'))->first();
        if (! $peer) {
            return false;
        }
        $run = Run::create([
            'droid_id' => $peer->id,
            'project_id' => $e->project_id,
            'kind' => 'consult',
            'topic' => "consult:{$e->id}",
            'input' => $question,
            'status' => 'queued',
        ]);
        $e->update(['status' => 'consulting', 'run_id' => $run->id, 'consult' => ['droid' => $peer->id, 'unit' => $peer->unit, 'question' => $question]]);

        return true;
    }

    private function deferred(Escalation $e, Droid $decider): bool
    {
        $task = $e->task;
        if (! $task || in_array($task->column, ['review', 'done'], true)) {
            return false;
        }
        $task->update(['column' => 'backlog', 'builder_id' => null, 'triaged_at' => now(), 'question' => null]);
        $this->close($e, $decider, ['verb' => 'defer']);

        return true;
    }

    private function dropped(Escalation $e, Droid $decider, ?string $why): bool
    {
        $task = $e->task;
        if (! $task || $task->column === 'done') {
            return false;
        }
        if ($e->project->isLinked()) {
            rescue(fn () => $this->writer->closeIssue($e->project, $task->number), null, false);
        }
        $task->update(['column' => 'done', 'builder_id' => null]);
        $this->close($e, $decider, ['verb' => 'drop', 'why' => $why]);

        return true;
    }

    /** Hand the escalation to the seat above $by, with what $by said added. */
    private function passUp(Escalation $e, ?Droid $by, string $note): void
    {
        $history = $e->history ?? [];
        if ($by) {
            $history[] = ['droid' => $by->id, 'unit' => $by->unit, 'level' => $by->level, 'note' => Str::limit($note, 1000), 'at' => now()->toIso8601String()];
        }
        $e->update(['history' => $history]);
        $this->route($e->refresh());
    }

    /** @param  array<string, mixed>  $decision */
    private function close(Escalation $e, ?Droid $decider, array $decision): void
    {
        $e->update([
            'status' => 'decided',
            'decided_at' => now(),
            'run_id' => null,
            'decision' => [...$decision, 'by' => $decider?->id, 'unit' => $decider->unit ?? 'person'],
        ]);
        $task = $e->task;
        if (! $decider) {
            return; // the person's own answer needs no feed line about a droid
        }
        Activity::create(['droid_id' => $decider->id, 'text' => 'Decided '.($task ? "#{$task->number}" : 'an escalation').": {$decision['verb']}".(isset($decision['answer']) ? ' – '.Str::limit((string) $decision['answer'], 200) : '')]);
    }

    /** @return list<string> */
    private function describe(Escalation $e): array
    {
        $task = $e->task;
        $from = $e->from;
        $lines = [
            "Escalation {$e->id} on {$e->project->name}".($task ? ", card #{$task->number} {$task->title} ({$task->column})" : '').':',
            '- Raised by '.($from ? "{$from->unit} {$from->name}, a {$from->role}" : 'the autopilot').": {$e->problem}",
        ];
        if ($e->tried) {
            $lines[] = "- Tried: {$e->tried}";
        }
        foreach ($e->options ?? [] as $i => $o) {
            $lines[] = "- Option {$i}: {$o['option']}".(! empty($o['tradeoffs']) ? " ({$o['tradeoffs']})" : '').($e->recommend === $i ? ' – recommended' : '');
        }
        foreach ($e->history ?? [] as $h) {
            $lines[] = "- {$h['unit']} handed it up: ".($h['note'] ?? '');
        }
        if ($task?->answer && $task->question) {
            $lines[] = '- Earlier answer on this card: '.Str::limit($task->answer, 500);
        }
        if (! empty($e->consult['answer'])) {
            $lines[] = "- You asked {$e->consult['unit']}: {$e->consult['question']} It answered: {$e->consult['answer']}";
        }

        return $lines;
    }

    private function optionText(Escalation $e, mixed $option): ?string
    {
        return is_numeric($option) && isset($e->options[(int) $option]) ? 'Go with: '.$e->options[(int) $option]['option'] : null;
    }

    /**
     * The project a lesson names, for decide runs that cover several projects.
     *
     * @param  array<mixed>  $r
     */
    private static function forProject(array $r): ?Project
    {
        return is_string($r['project'] ?? null) ? Project::where('slug', $r['project'])->first() : null;
    }

    private function say(Project $project, ?Droid $droid, string $text): void
    {
        $droid ??= Droid::where('project_id', $project->id)->where('role', 'Orchestrator')->orderBy('unit')->first();
        if (! $droid) {
            return;
        }
        ChatMessage::create(['droid_id' => $droid->id, 'topic' => "discuss:{$project->slug}", 'kind' => 'agent', 'payload' => ['text' => $text]]);
    }

    private function text(mixed $value, int $limit): ?string
    {
        return is_string($value) && trim($value) !== '' ? Str::limit(trim($value), $limit, '') : null;
    }

    /** A short fingerprint of a problem, to spot the same one coming back. */
    public static function signature(string $problem): string
    {
        $words = preg_split('/\W+/u', Str::lower($problem), -1, PREG_SPLIT_NO_EMPTY) ?: [];

        return sha1(implode(' ', array_slice($words, 0, 12)));
    }

    /**
     * An escalate block a builder put at the end of its summary, if any:
     * ```escalate {"problem": ..., "tried": ..., "options": [...], "recommend": 0} ```
     *
     * @return array{problem: string, tried: string|null, options: list<array{option: string, tradeoffs?: string}>, recommend: int|null}|null
     */
    public static function parseBlock(string $summary): ?array
    {
        if (preg_match('/```escalate\s*(\{.*?\})\s*```/s', $summary, $m) !== 1) {
            return null;
        }
        $data = json_decode($m[1], true);
        if (! is_array($data) || ! is_string($data['problem'] ?? null)) {
            return null;
        }
        $options = [];
        foreach (is_array($data['options'] ?? null) ? $data['options'] : [] as $o) {
            $text = is_array($o) ? ($o['option'] ?? null) : $o;
            if (is_string($text) && trim($text) !== '') {
                $option = ['option' => Str::limit(trim($text), 500)];
                if (is_array($o) && is_string($o['tradeoffs'] ?? null) && trim($o['tradeoffs']) !== '') {
                    $option['tradeoffs'] = Str::limit(trim($o['tradeoffs']), 500);
                }
                $options[] = $option;
            }
        }

        return [
            'problem' => $data['problem'],
            'tried' => is_string($data['tried'] ?? null) ? $data['tried'] : null,
            'options' => $options,
            'recommend' => is_numeric($data['recommend'] ?? null) ? (int) $data['recommend'] : null,
        ];
    }
}
