<?php

namespace App\Http\Controllers\Factory;

use App\GitHub\RepositoryWriter;
use App\Models\Milestone;
use App\Models\Project;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class RoadmapController extends Controller
{
    public function storeMilestone(Request $request, Project $project, RepositoryWriter $writer): JsonResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'due_on' => ['nullable', 'date'],
            'goal' => ['nullable', 'string', 'max:300'],
        ]);

        $number = $project->isLinked()
            ? $this->github(fn () => $writer->createMilestone($project, $data['name'], $data['due_on'] ?? null, $data['goal'] ?? null))
            : null;

        // A webhook for the new GitHub milestone may land first, so match on its number.
        $milestone = $number
            ? $project->milestones()->firstOrNew(['github_number' => $number])
            : $project->milestones()->make();
        $milestone->fill([
            ...$data,
            'state' => $milestone->exists ? $milestone->state : 'planned',
            'position' => $milestone->exists ? $milestone->position : (int) $project->milestones()->max('position') + 1,
        ])->save();

        return $this->state([], 201);
    }

    /**
     * Edit a milestone's name, due date, goal or state, here and on its GitHub
     * milestone. Marking it shipped closes the GitHub milestone; reopening it opens it again.
     */
    public function updateMilestone(Request $request, Milestone $milestone, RepositoryWriter $writer): JsonResponse
    {
        $data = $request->validate([
            'name' => ['sometimes', 'required', 'string', 'max:120'],
            'due_on' => ['sometimes', 'nullable', 'date_format:Y-m-d'],
            'goal' => ['sometimes', 'nullable', 'string', 'max:300'],
            'state' => ['sometimes', 'in:planned,active,done'],
        ]);
        $project = $milestone->project;

        if ($milestone->github_number && $project->isLinked()) {
            $fields = array_filter([
                'title' => $data['name'] ?? null,
                'state' => isset($data['state']) && $data['state'] !== $milestone->state ? ($data['state'] === 'done' ? 'closed' : 'open') : null,
            ]);
            if (array_key_exists('goal', $data)) {
                $fields['description'] = (string) $data['goal'];
            }
            if (array_key_exists('due_on', $data)) {
                $fields['due_on'] = $data['due_on'];
            }
            if ($fields !== []) {
                $this->github(fn () => $writer->updateMilestone($project, $milestone->github_number, $fields));
            }
        }

        $state = $data['state'] ?? $milestone->state;
        if ($state === 'active') {
            // One milestone is in progress at a time.
            $project->milestones()->where('state', 'active')->whereKeyNot($milestone->id)->update(['state' => 'planned']);
        }
        $milestone->update($data);
        if ($state === 'done') {
            $project->ensureActiveMilestone();
        }

        return $this->state();
    }

    public function storeFeature(Request $request, Milestone $milestone): JsonResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:120'],
        ]);

        $milestone->features()->create([
            'name' => $data['name'],
            'position' => (int) $milestone->features()->max('position') + 1,
        ]);

        return $this->state([], 201);
    }
}
