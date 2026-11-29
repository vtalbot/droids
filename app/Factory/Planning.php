<?php

namespace App\Factory;

use App\Models\ChatMessage;
use App\Models\Droid;
use App\Models\Milestone;
use App\Models\Project;
use App\Models\Run;
use Illuminate\Support\Str;

/**
 * The Product Owner and the Producer keep each project's road ahead full, on
 * their own. When the next milestone has no cards and the queue runs low, the
 * Product Owner plans its cards; when every milestone ahead is planned and the
 * queue runs low, the Producer proposes the next milestone. Their drafts and
 * proposals are created at once and posted in the project's planning chat,
 * where the person talks to the same two droids.
 */
class Planning
{
    /** Cards not done below which the road ahead counts as running low. */
    public const LOW_WATER = 3;

    /** Hours between two plans, or two proposals, a droid makes on its own. */
    public const EVERY_HOURS = 6;

    /** Days after the last due date a proposed milestone is due. */
    public const MILESTONE_DAYS = 14;

    public function __construct(private Cards $cards) {}

    /** The project's Product Owner: the droid in its level-2 seat. */
    public static function productOwner(Project $project): ?Droid
    {
        return self::seat($project, Hierarchy::PRODUCT_OWNER);
    }

    /** The project's Producer: the droid in its level-3 seat. */
    public static function producer(Project $project): ?Droid
    {
        return self::seat($project, Hierarchy::PRODUCER);
    }

    /** @return int runs started */
    public function tick(): int
    {
        $started = 0;
        foreach (Project::where('auto_plan', true)->orderBy('id')->get() as $project) {
            $started += $this->plan($project) || $this->propose($project) ? 1 : 0;
        }

        return $started;
    }

    /** The Product Owner plans the cards of the next milestone that has none, when the queue runs low. */
    public function plan(Project $project): ?Run
    {
        $owner = self::productOwner($project);
        $milestone = $this->unplanned($project);
        if (! $owner || ! $milestone || $this->open($project) >= self::LOW_WATER || $this->busy($owner, $project)) {
            return null;
        }
        $input = "Plan the cards for the milestone {$milestone->name}".($milestone->due_on ? ", due {$milestone->due_on->format('M j')}" : '').'.'
            .($milestone->goal ? ' Its goal: '.rtrim($milestone->goal, '.').'.' : '')
            ." Draft every card it needs to reach that goal, each with \"milestone\": \"{$milestone->name}\" and the feature it belongs to.";

        return $this->start($owner, $project, 'plan', $input);
    }

    /** The Producer proposes the next milestone when every milestone ahead is planned and the queue runs low. */
    public function propose(Project $project): ?Run
    {
        $producer = self::producer($project);
        if (! $producer || $this->unplanned($project) || $this->open($project) >= self::LOW_WATER || $this->busy($producer, $project)) {
            return null;
        }
        $input = 'The milestones ahead are planned and the queue is running low. Propose what this project should do next: put the one milestone that matters most first, as "kind": "milestone", with the features it needs after it.';

        return $this->start($producer, $project, 'propose', $input);
    }

    /**
     * An autonomous plan answered: its drafts become cards at once.
     *
     * @param  list<array{title: string, body: string, labels: list<string>, engine: string, size: string, milestone?: string, feature?: string}>  $drafts
     * @return list<int> card numbers
     */
    public function drafted(Run $run, array $drafts, ChatMessage $card): array
    {
        $project = $run->project;
        if (! $project || $drafts === []) {
            return [];
        }
        $milestones = $project->milestones()->get();
        $tasks = array_map(function (array $d) use ($milestones) {
            $milestone = isset($d['milestone']) ? $milestones->first(fn (Milestone $m) => strcasecmp($m->name, $d['milestone']) === 0) : null;

            return [
                'title' => $d['title'],
                'body' => $d['body'],
                'labels' => $d['labels'],
                'engine' => $d['engine'],
                'milestone' => $milestone?->id,
                'feature_name' => $milestone ? ($d['feature'] ?? null) : null,
            ];
        }, $drafts);
        $numbers = rescue(fn () => $this->cards->create($project, $tasks), [], true);
        if ($numbers !== []) {
            $card->update(['payload' => [...$card->payload, 'created' => $numbers]]);
        }

        return $numbers;
    }

    /**
     * An autonomous proposal answered: the first milestone is added, with the features after it.
     *
     * @param  list<array{kind: string, title: string, why: string, effort: string, engine: string}>  $proposals
     * @return list<string> what was added
     */
    public function proposed(Run $run, array $proposals, ChatMessage $card): array
    {
        $project = $run->project;
        if (! $project || $proposals === []) {
            return [];
        }
        $added = [];
        $first = collect($proposals)->firstWhere('kind', 'milestone');
        $milestone = null;
        if ($first) {
            $last = $project->milestones()->whereNotNull('due_on')->max('due_on');
            $due = ($last ? now()->parse($last)->max(now()) : now())->addDays(self::MILESTONE_DAYS)->toDateString();
            $milestone = rescue(fn () => $this->cards->milestone($project, $first['title'], $due, Str::limit($first['why'], 300, '') ?: null), null, true);
            if ($milestone) {
                $added[] = $first['title'];
            }
        }
        $milestone ??= $this->unplanned($project);
        if ($milestone) {
            foreach (collect($proposals)->where('kind', 'feature')->take(4) as $f) {
                if (! $milestone->features()->whereRaw('lower(name) = ?', [mb_strtolower($f['title'])])->exists()) {
                    $milestone->features()->create(['name' => $f['title'], 'position' => (int) $milestone->features()->max('position') + 1]);
                    $added[] = $f['title'];
                }
            }
        }
        if ($added !== []) {
            $card->update(['payload' => [...$card->payload, 'added' => $added]]);
        }

        return $added;
    }

    /** The first milestone ahead, by due date, with no cards yet. */
    private function unplanned(Project $project): ?Milestone
    {
        return Milestone::where('project_id', $project->id)->where('state', '!=', 'done')
            ->whereDoesntHave('features.tasks')
            ->orderByRaw('due_on is null')->orderBy('due_on')->orderBy('position')->first();
    }

    /** Cards not done yet: the queue ahead of the builders. */
    private function open(Project $project): int
    {
        return $project->tasks()->where('column', '!=', 'done')->count();
    }

    /** Already planning or proposing, or did so lately. */
    private function busy(Droid $droid, Project $project): bool
    {
        return Run::where('topic', "plan:{$project->slug}")->whereIn('status', Run::ACTIVE)->exists()
            || Run::where('droid_id', $droid->id)->where('topic', "plan:{$project->slug}")->where('autonomous', true)
                ->where('created_at', '>', now()->subHours(self::EVERY_HOURS))->exists();
    }

    private function start(Droid $droid, Project $project, string $kind, string $input): Run
    {
        // The person sees the request in the planning chat, as if it were theirs.
        ChatMessage::create(['droid_id' => $droid->id, 'topic' => "plan:{$project->slug}", 'kind' => 'agent', 'payload' => ['text' => $kind === 'plan'
            ? "The queue is running low, so I'm planning the next milestone's cards."
            : "Every milestone ahead is planned, so I'm proposing what comes next.", ]]);

        return Run::create([
            'droid_id' => $droid->id,
            'project_id' => $project->id,
            'kind' => $kind,
            'autonomous' => true,
            'topic' => "plan:{$project->slug}",
            'input' => $input,
            'status' => 'queued',
        ]);
    }

    private static function seat(Project $project, int $level): ?Droid
    {
        return Droid::where('project_id', $project->id)->where('level', $level)->where('temporary', false)->whereNull('retired_at')->orderBy('unit')->first();
    }
}
