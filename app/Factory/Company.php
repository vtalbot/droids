<?php

namespace App\Factory;

use App\Models\Escalation;
use App\Models\Problem;
use App\Models\Project;
use App\Models\Release;
use App\Models\Run;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/**
 * The person's global view: every project in one row, the CEO's latest look,
 * the decisions the hierarchy made (any of which the person can reverse), and
 * the short inbox of what only the person decides.
 */
class Company
{
    /** Days of decisions the log shows. */
    public const LOG_DAYS = 14;

    /**
     * @param  Collection<int, Project>  $projects
     * @param  Collection<int, string>  $slugs  project id => slug
     * @param  Collection<int, string>  $droidSlugs  droid id => slug
     * @return array<string, mixed>
     */
    public function toArray(Collection $projects, Collection $slugs, Collection $droidSlugs): array
    {
        $escalations = Escalation::with('task')->where(fn ($q) => $q->whereIn('status', ['parked', 'reserved', ...Escalation::PENDING])
            ->orWhere(fn ($q) => $q->where('status', 'decided')->where('decided_at', '>', now()->subDays(self::LOG_DAYS))))
            ->latest('id')->limit(300)->get();
        $card = fn (Escalation $e) => $e->task ? ['n' => $e->task->number, 'title' => $e->task->title] : null;

        return [
            'portfolio' => $projects->map(fn (Project $p) => $this->row($p, $escalations->where('project_id', $p->id)))->values(),
            'digest' => $this->digest($droidSlugs),
            'inbox' => $escalations->whereIn('status', ['reserved', 'parked'])->map(fn (Escalation $e) => array_filter([
                'id' => $e->id,
                'project' => $slugs[$e->project_id] ?? null,
                'card' => $card($e),
                'status' => $e->status,
                'category' => $e->status === 'reserved' ? ($e->decision['category'] ?? null) : null,
                'categoryLabel' => $e->status === 'reserved' ? (Escalations::RESERVED[$e->decision['category'] ?? ''] ?? null) : null,
                'question' => $e->status === 'reserved' ? ($e->decision['question'] ?? null) : null,
                'recommendation' => $e->status === 'reserved' ? ($e->decision['recommendation'] ?? null) : null,
                'problem' => Str::limit($e->problem, 600),
                'options' => $e->options ? array_map(fn (array $o) => $o['option'], $e->options) : null,
                'from' => $e->from_droid_id ? ($droidSlugs[$e->from_droid_id] ?? null) : null,
                'by' => is_numeric($e->decision['by'] ?? null) ? ($droidSlugs[(int) $e->decision['by']] ?? null) : null,
                'when' => $e->updated_at?->diffForHumans(),
            ], fn ($v) => $v !== null))->values(),
            // Problems no meeting could fix, all the way up.
            'unsolved' => Problem::where('status', 'escalated')->latest('id')->limit(30)->get()->map(fn (Problem $p) => array_filter([
                'id' => $p->id,
                'project' => $p->project_id ? ($slugs[$p->project_id] ?? null) : null,
                'droid' => $p->droid_id ? ($droidSlugs[$p->droid_id] ?? null) : null,
                'summary' => Str::limit($p->summary, 400),
                'note' => Str::limit((string) (collect($p->history ?? [])->last()['note'] ?? ''), 300) ?: null,
                'when' => $p->updated_at?->diffForHumans(),
            ], fn ($v) => $v !== null))->values(),
            'decisions' => $escalations->where('status', 'decided')->sortByDesc('decided_at')->take(60)->map(fn (Escalation $e) => array_filter([
                'id' => $e->id,
                'project' => $slugs[$e->project_id] ?? null,
                'card' => $card($e),
                'problem' => Str::limit($e->problem, 300),
                'verb' => $e->decision['verb'] ?? null,
                'answer' => $this->decisionText($e),
                'by' => is_numeric($e->decision['by'] ?? null) ? ($droidSlugs[(int) $e->decision['by']] ?? null) : null,
                'person' => ($e->decision['unit'] ?? null) === 'person' ?: null,
                'reverses' => isset($e->decision['reverses']) ? ($e->decision['reverses']['unit'] ?? 'a droid') : null,
                'when' => $e->decided_at?->diffForHumans(),
            ], fn ($v) => $v !== null))->values(),
        ];
    }

    /**
     * @param  Collection<int, Escalation>  $escalations
     * @return array<string, mixed>
     */
    private function row(Project $p, Collection $escalations): array
    {
        $columns = $p->tasks()->pluck('column')->countBy();
        $milestone = $p->milestones->firstWhere('state', '!=', 'done');
        $tasks = $milestone ? $milestone->features->flatMap->tasks : collect();
        $release = Release::where('project_id', $p->id)->latest('id')->first();
        $waiting = $escalations->whereIn('status', ['reserved', 'parked'])->count();
        $deciding = $escalations->whereIn('status', Escalation::PENDING)->count();
        $moving = (int) ($columns['progress'] ?? 0) + (int) ($columns['review'] ?? 0);

        return array_filter([
            'project' => $p->slug,
            'milestone' => $milestone ? ['name' => $milestone->name, 'done' => $tasks->where('column', 'done')->count(), 'total' => $tasks->count(), 'due' => $milestone->due_on?->format('M j')] : null,
            'ideas' => (int) ($columns['backlog'] ?? 0),
            'ready' => (int) ($columns['ready'] ?? 0),
            'progress' => (int) ($columns['progress'] ?? 0),
            'review' => (int) ($columns['review'] ?? 0),
            'done' => (int) ($columns['done'] ?? 0),
            'deciding' => $deciding,
            'waiting' => $waiting,
            'release' => $release ? ['tag' => $release->tag, 'state' => $release->state, 'when' => ($release->merged_at ?? $release->created_at)?->diffForHumans()] : null,
            'health' => match (true) {
                $waiting > 0 => 'attention',
                $deciding > 0 => 'deciding',
                $moving > 0 => 'moving',
                default => 'idle',
            },
        ], fn ($v) => $v !== null);
    }

    /**
     * The CEO's latest look at the portfolio, with the briefs it sent and what came back.
     *
     * @param  Collection<int, string>  $droidSlugs
     * @return array<string, mixed>|null
     */
    private function digest(Collection $droidSlugs): ?array
    {
        $root = Run::where('topic', 'like', 'ceo:%')->where('status', 'succeeded')->latest('id')->first();
        if (! $root) {
            return null;
        }
        $briefs = Run::with('droid')->where('parent_run_id', $root->id)->orderBy('id')->get();
        $continued = Run::where('topic', "continue:{$root->id}")->latest('id')->first();

        return array_filter([
            'ceo' => $droidSlugs[$root->droid_id] ?? null,
            'when' => $root->finished_at?->diffForHumans() ?? $root->updated_at?->diffForHumans(),
            'message' => self::message($root),
            'briefs' => $briefs->map(fn (Run $r) => array_filter([
                'droid' => $droidSlugs[$r->droid_id] ?? null,
                'brief' => Str::limit(Str::after((string) $r->input, ': '), 400),
                'status' => $r->status,
                'report' => $r->status === 'succeeded' ? RunTree::report($r) : null,
            ], fn ($v) => $v !== null))->values()->all(),
            'followUp' => $continued && $continued->status === 'succeeded' ? self::message($continued) : null,
        ], fn ($v) => $v !== null && $v !== []);
    }

    /** A run's "message", else its report. */
    private static function message(Run $run): ?string
    {
        $text = (string) $run->summary;
        $start = strpos($text, '{');
        $end = strrpos($text, '}');
        $data = $start !== false && $end !== false ? json_decode(substr($text, $start, $end - $start + 1), true) : null;
        $message = is_array($data) && is_string($data['message'] ?? null) ? $data['message'] : null;

        return $message !== null ? Str::limit($message, 3000) : (trim($text) !== '' ? RunTree::report($run) : null);
    }

    private function decisionText(Escalation $e): ?string
    {
        $d = $e->decision ?? [];
        $text = match ($d['verb'] ?? null) {
            'reassign' => 'Gave it to '.($d['droid'] ?? '?').(isset($d['model']) ? " on {$d['model']}" : ''),
            'defer' => 'Moved it back to Ideas',
            'drop' => 'Closed it as not planned'.(isset($d['why']) ? ": {$d['why']}" : ''),
            default => $d['answer'] ?? null,
        };

        return is_string($text) ? Str::limit($text, 600) : null;
    }
}
