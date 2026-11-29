<?php

namespace App\Factory;

use App\GitHub\RepositoryWriter;
use App\Models\Feature;
use App\Models\Milestone;
use App\Models\Project;
use App\Models\Task;
use Illuminate\Support\Facades\DB;

/**
 * Creates cards and milestones on a project, as GitHub issues and milestones
 * when it is linked: for the person's create buttons and the droids that plan on their own.
 */
class Cards
{
    public function __construct(private RepositoryWriter $writer) {}

    /**
     * @param  list<array{title: string, labels?: list<string>, engine?: string|null, body?: string|null, feature?: int|null, milestone?: int|null, feature_name?: string|null}>  $tasks
     * @return list<int> the new card numbers
     */
    public function create(Project $project, array $tasks): array
    {
        if ($project->isLinked()) {
            return array_map(function (array $t) use ($project) {
                $feature = $this->featureFor($project, $t);
                $task = $this->writer->createIssue($project, $t['title'], $t['labels'] ?? [], $feature?->milestone, $t['body'] ?? null);
                $task->update(['engine' => $t['engine'] ?? null, 'feature_id' => $feature->id ?? $task->feature_id]);
                if ($blockers = Task::blockersIn($t['body'] ?? null)) {
                    $task->blockOn($blockers);
                }

                return $task->number;
            }, $tasks);
        }

        return DB::transaction(function () use ($tasks, $project) {
            $next = (int) $project->tasks()->max('number') + 1;
            $position = (int) $project->tasks()->max('position') + 1;
            $numbers = [];
            foreach ($tasks as $t) {
                $feature = $this->featureFor($project, $t);
                $task = $project->tasks()->create([
                    'number' => $next,
                    'title' => $t['title'],
                    'column' => 'backlog',
                    'labels' => $t['labels'] ?? [],
                    'engine' => $t['engine'] ?? null,
                    'feature_id' => $feature?->id,
                    'position' => $position++,
                ]);
                if ($blockers = Task::blockersIn($t['body'] ?? null)) {
                    $task->blockOn($blockers);
                }
                $numbers[] = $next++;
            }

            return $numbers;
        });
    }

    /** Add a milestone, on GitHub too when the project is linked. */
    public function milestone(Project $project, string $name, ?string $dueOn = null, ?string $goal = null): Milestone
    {
        $number = $project->isLinked() ? $this->writer->createMilestone($project, $name, $dueOn, $goal) : null;

        // A webhook for the new GitHub milestone may land first, so match on its number.
        $milestone = $number
            ? $project->milestones()->firstOrNew(['github_number' => $number])
            : $project->milestones()->make();
        $milestone->fill([
            'name' => $name,
            'due_on' => $dueOn,
            'goal' => $goal,
            'state' => $milestone->exists ? $milestone->state : 'planned',
            'position' => $milestone->exists ? $milestone->position : (int) $project->milestones()->max('position') + 1,
        ])->save();

        return $milestone;
    }

    /** @param array<string, mixed> $t */
    private function featureFor(Project $project, array $t): ?Feature
    {
        if (isset($t['feature'])) {
            return Feature::whereKey((int) $t['feature'])->whereHas('milestone', fn ($q) => $q->where('project_id', $project->id))->firstOrFail();
        }
        if (! isset($t['milestone'])) {
            return null;
        }
        $milestone = $project->milestones()->findOrFail((int) $t['milestone']);
        $name = trim((string) ($t['feature_name'] ?? '')) ?: 'Unsorted';
        $feature = $milestone->features()->whereRaw('lower(name) = ?', [mb_strtolower($name)])->first();

        return $feature ?? $milestone->features()->create([
            'name' => $name,
            'position' => (int) $milestone->features()->max('position') + 1,
        ]);
    }
}
