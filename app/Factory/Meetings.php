<?php

namespace App\Factory;

use App\GitHub\RepositoryWriter;
use App\Models\Activity;
use App\Models\Droid;
use App\Models\Meeting;
use App\Models\Problem;
use App\Models\Project;
use App\Models\Run;
use App\Models\Skill;
use App\Runs\Memory;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/**
 * Daily meetings, bottom up. Every problem a droid hits (a failed run, an
 * escalation, a request for a skill or a tool) lands with its manager. Once a
 * day each manager holds a meeting on its open problems, Leads first, and for
 * each one finds the root cause and a fix that stops it coming back: a rule, a
 * skill, a tool, a lesson or a card. What needs more authority goes up to the
 * next meeting. A problem that comes back after its fix skips a level.
 */
class Meetings
{
    public const FIXES = ['rule', 'skill', 'tool', 'memory', 'card', 'escalate', 'dismiss'];

    /** Days a fix must hold before the same problem is new again. */
    public const RECUR_DAYS = 7;

    /** Problems one meeting takes, the most frequent first. */
    public const MAX_AGENDA = 12;

    public const RULES_HEADER = 'Rules from your manager:';

    public function __construct(
        private Hierarchy $hierarchy,
        private Skills $skills,
        private Memory $memory,
        private RepositoryWriter $writer,
    ) {}

    /**
     * Note a problem for the manager of the droid that hit it. The same open
     * problem counts up; one that comes back after its fix goes a level higher.
     */
    public function report(Droid $droid, ?Project $project, string $kind, string $summary): ?Problem
    {
        $summary = Str::limit(trim($summary), 2000);
        if ($summary === '') {
            return null;
        }
        $project ??= $droid->project;
        $owner = $this->hierarchy->manager($droid, $project);
        if (! $owner) {
            return null; // nobody above holds a meeting
        }
        $signature = Escalations::signature($summary);

        $fixed = Problem::with('owner')->where('signature', $signature)->where('project_id', $project?->id)->where('status', 'fixed')
            ->where('fixed_at', '>', now()->subDays(self::RECUR_DAYS))->latest('id')->first();
        if ($fixed) {
            $above = $fixed->owner ? $this->hierarchy->manager($fixed->owner, $project, $droid->department) : null;
            $owner = $above ?? $fixed->owner ?? $owner;
            $kind = 'recurring';
            $fix = $fixed->fix ?? [];
            $summary = Str::limit('It came back after '.($fix['by'] ?? 'a').' fix ('.($fix['type'] ?? '?').': '.Str::limit((string) ($fix['detail'] ?? ''), 200).'). '.$summary, 2000);
        }

        $open = Problem::where('owner_id', $owner->id)->where('signature', $signature)->where('status', 'open')->first();
        if ($open) {
            $open->update(['occurrences' => $open->occurrences + 1, 'history' => [...($open->history ?? []), $this->note($droid, 'Hit it again.')]]);

            return $open;
        }

        return Problem::create([
            'project_id' => $project?->id,
            'droid_id' => $droid->id,
            'owner_id' => $owner->id,
            'kind' => $kind,
            'summary' => $summary,
            'signature' => $signature,
            'recurs_id' => $fixed?->id,
            'history' => [],
        ]);
    }

    /** A request block in a run's answer: the droid asks its manager for a skill or a tool. */
    public function requested(Run $run): ?Problem
    {
        $request = Skills::parseRequest((string) $run->summary);
        if (! $request || Problem::where('droid_id', $run->droid_id)->where('kind', 'request')->where('created_at', '>', now()->subDay())->count() >= Skills::DAILY_REQUESTS) {
            return null;
        }
        $asks = implode(' and ', array_filter([$request['skill'] ? "the skill \"{$request['skill']}\"" : null, $request['tool'] ? "the tool \"{$request['tool']}\"" : null]));

        return $this->report($run->droid, $run->task->project ?? $run->project, 'request', "Asks for {$asks}: {$request['why']}");
    }

    /**
     * Start today's meetings, bottom up: a manager meets once the meetings
     * below it are done, so what they escalate joins its agenda the same day.
     */
    public function tick(): int
    {
        $today = now()->toDateString();
        $hosts = Droid::whereIn('id', Problem::where('status', 'open')->whereNull('meeting_id')->select('owner_id'))
            ->where('temporary', false)->whereNull('retired_at')->orderBy('level')->orderBy('unit')->get();
        $started = 0;
        foreach ($hosts as $host) {
            if (Meeting::where('droid_id', $host->id)->whereDate('held_on', $today)->exists()) {
                continue;
            }
            $below = Meeting::whereDate('held_on', $today)->where('status', 'queued')
                ->whereHas('droid', fn ($q) => $q->where('level', '<', $host->level ?? Hierarchy::EXECUTOR))->exists();
            if ($below) {
                continue;
            }
            $this->start($host, $today);
            $started++;
        }

        return $started;
    }

    private function start(Droid $host, string $today): Meeting
    {
        $meeting = Meeting::create(['droid_id' => $host->id, 'project_id' => $host->project_id, 'held_on' => $today]);
        $agenda = Problem::where('owner_id', $host->id)->where('status', 'open')->whereNull('meeting_id')
            ->orderByDesc('occurrences')->orderBy('id')->limit(self::MAX_AGENDA)->get();
        Problem::whereIn('id', $agenda->pluck('id'))->update(['meeting_id' => $meeting->id]);
        $run = Run::create([
            'droid_id' => $host->id,
            'project_id' => $host->project_id,
            'kind' => 'meeting',
            'topic' => "meeting:{$meeting->id}",
            'input' => 'Hold today\'s meeting: find the root cause of each problem on the agenda and fix it so it does not come back.',
            'status' => 'queued',
        ]);
        $meeting->update(['run_id' => $run->id]);

        return $meeting;
    }

    public static function forRun(Run $run): ?Meeting
    {
        return str_starts_with((string) $run->topic, 'meeting:') ? Meeting::with('problems.droid', 'problems.project')->find((int) Str::after((string) $run->topic, 'meeting:')) : null;
    }

    /**
     * The prompt context of a meeting run.
     *
     * @return list<string>
     */
    public function context(Run $run): array
    {
        $host = $run->droid;
        $meeting = self::forRun($run);
        $lines = [
            'You host today\'s meeting with the droids who report to you. Each problem below is one they hit since the last meeting.',
            'For each, find the root cause, then pick the fix that stops it coming back, not one that only gets past it today:',
            '- "rule": a one-sentence standing instruction for a droid ("rule"), when it keeps making the same mistake.',
            '- "skill": a skill file ({"name", "description", "body"} in "skill", "scope" droid, department or project), when it lacks know-how. The body is Markdown steps it can follow.',
            '- "tool": a tool for a droid ("tool": a catalog key, or the tool it needs). Catalog tools are granted at once; anything else goes on the person\'s Tool requests list.',
            '- "memory": a lesson every droid in a scope should know ("lesson", "scope" project, department or level).',
            '- "card": a card to fix the cause in the code or the setup ("card": {"title", "body"}).',
            '- "escalate": when the fix needs authority above you, or the same fix failed before; say why in "why".',
            '- "dismiss": when it was a one-off with nothing to change.',
            'Point a fix at a droid with "droid" (unit); it defaults to the droid that hit the problem.',
            '',
            'Your reports:',
            ...($this->reports($host)->map(fn (Droid $d) => "- {$d->unit} {$d->name}: {$d->role}".($d->project ? " on {$d->project->name}" : '')
                .($d->tools ? '; tools: '.implode(', ', $d->tools) : '')
                .(($skills = $this->skills->visible($d, $d->project)->pluck('name')->all()) ? '; skills: '.implode(', ', $skills) : ''))->all() ?: ['- Nobody directly.']),
            '',
            'The tool catalog: '.collect(Skills::CATALOG)->map(fn (array $t, string $k) => "{$k} ({$t[1]})")->implode('; '),
            'Skills already written you can give: '.(Skill::where(fn ($q) => $q->whereNull('project_id')->when($host->project_id, fn ($q) => $q->orWhere('project_id', $host->project_id)))->orderBy('name')->pluck('name')->unique()->implode(', ') ?: 'none'),
            '',
            'The agenda:',
        ];
        foreach ($meeting->problems ?? [] as $p) {
            $lines[] = "- Problem {$p->id} ({$p->kind}".($p->occurrences > 1 ? ", {$p->occurrences} times" : '').'), from '.($p->droid ? "{$p->droid->unit} {$p->droid->name} ({$p->droid->role})" : 'a droid')
                .($p->project ? " on {$p->project->name}" : '').': '.Str::limit($p->summary, 600);
        }

        return $lines;
    }

    /**
     * The meeting answered: apply each fix, send up what it escalated, and keep the notes.
     *
     * @param  array<mixed>  $data
     * @return list<string> what changed
     */
    public function held(Run $run, array $data): array
    {
        $meeting = self::forRun($run);
        if (! $meeting) {
            return [];
        }
        $host = $run->droid;
        $problems = $meeting->problems->keyBy('id');
        $done = [];
        foreach (is_array($data['fixes'] ?? null) ? array_slice($data['fixes'], 0, self::MAX_AGENDA * 2) : [] as $item) {
            if (! is_array($item) || ! ($p = $problems->get((int) ($item['problem'] ?? 0))) || $p->status !== 'open') {
                continue;
            }
            $line = $this->fix($host, $p, $item);
            if ($line !== null) {
                $done[] = $line;
            }
        }
        // What the meeting did not get to waits for the next one.
        Problem::where('meeting_id', $meeting->id)->where('status', 'open')->where('owner_id', $host->id)->update(['meeting_id' => null]);

        $notes = is_string($data['message'] ?? null) ? $data['message'] : '';
        $meeting->update(['status' => 'held', 'notes' => Str::limit(trim($notes."\n\n".implode("\n", array_map(fn ($l) => "- {$l}", $done))), 6000)]);
        Activity::create(['droid_id' => $host->id, 'text' => "Held the daily meeting: {$problems->count()} problems, ".count($done).' fixes']);

        return $done;
    }

    /** A meeting run failed: its agenda waits for tomorrow. */
    public function failed(Run $run): void
    {
        if ($meeting = self::forRun($run)) {
            $meeting->update(['status' => 'failed']);
            Problem::where('meeting_id', $meeting->id)->where('status', 'open')->update(['meeting_id' => null]);
        }
    }

    /** @param  array<mixed>  $item */
    private function fix(Droid $host, Problem $p, array $item): ?string
    {
        $type = is_string($item['fix'] ?? null) ? $item['fix'] : '';
        if (! in_array($type, self::FIXES, true)) {
            return null;
        }
        $cause = self::text($item['cause'] ?? null, 500);
        $project = $p->project;
        $target = $this->target($host, $item['droid'] ?? null, $p);

        if ($type === 'escalate') {
            $above = $this->hierarchy->manager($host, $project, $p->droid?->department);
            $note = $this->note($host, 'Escalated: '.(self::text($item['why'] ?? null, 300) ?? $cause ?? 'needs more authority'));
            $p->update($above
                ? ['owner_id' => $above->id, 'meeting_id' => null, 'history' => [...($p->history ?? []), $note]]
                : ['status' => 'escalated', 'history' => [...($p->history ?? []), $note]]);

            return 'Problem '.$p->id.' goes up to '.($above ? "{$above->unit} {$above->name}" : 'the person\'s view: nobody sits higher');
        }
        if ($type === 'dismiss') {
            $p->update(['status' => 'dismissed', 'fix' => ['type' => 'dismiss', 'cause' => $cause, 'by' => $host->unit]]);

            return null;
        }

        $detail = match ($type) {
            'rule' => $target ? $this->rule($host, $target, self::text($item['rule'] ?? null, 300)) : null,
            'skill' => $this->skill($host, $target, $p, $item),
            'tool' => $this->tool($host, $target, $p, self::text($item['tool'] ?? null, 120), $cause),
            'memory' => $this->lesson($host, $p, $item, $target),
            default => $this->card($host, $p, $item),
        };
        if ($detail === null) {
            $p->update(['history' => [...($p->history ?? []), $this->note($host, "A {$type} fix could not be applied.")]]);

            return null;
        }
        $p->update(['status' => 'fixed', 'fixed_at' => now(), 'fix' => ['type' => $type, 'cause' => $cause, 'detail' => $detail, 'by' => $host->unit, 'droid' => $target?->unit]]);

        return $detail;
    }

    private function rule(Droid $host, Droid $target, ?string $rule): ?string
    {
        if (! $rule) {
            return null;
        }
        $current = (string) $target->instructions;
        if (str_contains(Str::lower($current), Str::lower($rule))) {
            return "{$target->unit} already had the rule: {$rule}";
        }
        $next = str_contains($current, self::RULES_HEADER) ? "{$current}\n- {$rule}" : trim($current."\n\n".self::RULES_HEADER."\n- {$rule}");
        if (mb_strlen($next) > 5000) {
            return null;
        }
        $target->update(['instructions' => $next]);
        Activity::create(['droid_id' => $target->id, 'text' => "learned a rule from {$host->name}'s meeting: {$rule}"]);

        return "Taught {$target->unit} {$target->name}: {$rule}";
    }

    /** @param  array<mixed>  $item */
    private function skill(Droid $host, ?Droid $target, Problem $p, array $item): ?string
    {
        $scope = in_array($item['scope'] ?? null, ['droid', 'department', 'project'], true) ? $item['scope'] : 'droid';
        $spec = is_array($item['skill'] ?? null) ? $item['skill'] : [];
        // Giving an existing skill by name copies it to the droid.
        if (is_string($spec['name'] ?? null) && ! isset($spec['body']) && ($existing = $this->givable($host, $spec['name']))) {
            $spec = ['name' => $existing->name, 'description' => $existing->description, 'body' => $existing->body];
        }
        $skill = $this->skills->write($host, $scope, $spec, $target, $p->project ?? $host->project, $p->id);
        if (! $skill) {
            return null;
        }
        Activity::create(['droid_id' => $host->id, 'text' => "Wrote the skill {$skill->name} for ".($scope === 'droid' && $target ? "{$target->unit} {$target->name}" : "the {$scope}")]);

        return "Skill {$skill->name} for ".($scope === 'droid' && $target ? "{$target->unit} {$target->name}" : ($scope === 'department' ? "the {$skill->department} department" : 'the project'));
    }

    private function tool(Droid $host, ?Droid $target, Problem $p, ?string $tool, ?string $cause): ?string
    {
        if (! $tool || ! $target) {
            return null;
        }
        if ($key = Skills::catalogKey($tool)) {
            $this->skills->grant($target, $key);
            Activity::create(['droid_id' => $target->id, 'text' => "was given the {$key} tool by {$host->name}"]);

            return "Gave {$target->unit} {$target->name} the {$key} tool";
        }
        $request = $this->skills->requestTool($host, $target, $tool, $cause ?? $p->summary, $p->project, $p->id);

        return "Asked the person for {$request->tool} for {$target->unit} {$target->name}";
    }

    /** @param  array<mixed>  $item */
    private function lesson(Droid $host, Problem $p, array $item, ?Droid $target): ?string
    {
        $text = self::text($item['lesson'] ?? null, 300);
        $scope = in_array($item['scope'] ?? null, ['project', 'department', 'level'], true) ? $item['scope'] : 'project';
        // Lessons are for the reports, so they read from their level up.
        $entry = $text ? $this->memory->write($host, $scope, $text, $p->project ?? $host->project, $target->level ?? Hierarchy::EXECUTOR) : null;

        return $entry ? "Lesson for the {$scope}: {$entry->text}" : null;
    }

    /** @param  array<mixed>  $item */
    private function card(Droid $host, Problem $p, array $item): ?string
    {
        $card = is_array($item['card'] ?? null) ? $item['card'] : [];
        $title = self::text($card['title'] ?? null, 200);
        $project = $p->project ?? $host->project;
        if (! $title || ! $project?->isLinked()) {
            return null;
        }
        $body = trim((self::text($card['body'] ?? null, 4000) ?? '')."\n\n---\nRoot cause found in {$host->unit} {$host->name}'s daily meeting, from: ".Str::limit($p->summary, 500));
        $task = rescue(fn () => $this->writer->createIssue($project, $title, [], null, $body), null, false);

        return $task ? "Opened #{$task->number} {$title}" : null;
    }

    /**
     * Droids reporting to the host, directly or through empty seats.
     *
     * @return Collection<int, Droid>
     */
    private function reports(Droid $host): Collection
    {
        return Droid::with('project')->where('temporary', false)->whereKeyNot($host->id)
            ->when(! Hierarchy::isGlobal($host->level), fn ($q) => $q->where('project_id', $host->project_id))
            ->where(fn ($q) => $q->whereNull('level')->orWhere('level', '<', $host->level ?? Hierarchy::EXECUTOR))
            ->orderByDesc('level')->orderBy('unit')->get()
            ->filter(fn (Droid $d) => in_array($host->id, array_map(fn (Droid $m) => $m->id, $this->hierarchy->chain($d)), true))
            ->values();
    }

    /** The droid a fix is for: a report of the host, or the one that hit the problem. */
    private function target(Droid $host, mixed $unit, Problem $p): ?Droid
    {
        $reports = $this->reports($host);
        if (is_string($unit) && trim($unit) !== '') {
            $key = strtoupper(trim(Str::before(trim($unit), ' ')));
            $found = $reports->first(fn (Droid $d) => $d->unit === $key || strcasecmp($d->name, trim($unit)) === 0);
            if ($found) {
                return $found;
            }
        }

        return $p->droid && $reports->contains('id', $p->droid->id) ? $p->droid : null;
    }

    private function givable(Droid $host, string $name): ?Skill
    {
        return Skill::where('name', Str::slug($name))
            ->where(fn ($q) => $q->whereNull('project_id')->when($host->project_id, fn ($q) => $q->orWhere('project_id', $host->project_id)))
            ->latest('id')->first();
    }

    /** @return array{unit: string, note: string, at: string} */
    private function note(Droid $droid, string $note): array
    {
        return ['unit' => $droid->unit, 'note' => $note, 'at' => now()->toIso8601String()];
    }

    private static function text(mixed $value, int $limit): ?string
    {
        return is_string($value) && trim($value) !== '' ? Str::limit(trim($value), $limit, '') : null;
    }
}
