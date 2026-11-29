<?php

namespace App\Http\Controllers\Factory;

use App\Factory\Autopilot;
use App\GitHub\RepositorySync;
use App\Models\GithubInstallation;
use App\Models\Project;
use App\Models\Run;
use App\Runs\Conversation;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

class ProjectController extends Controller
{
    /** A git branch name: letters, digits, dots, dashes, underscores and slashes, no "..". */
    private const BRANCH = 'regex:/^(?!.*\.\.)(?![\/.-])[A-Za-z0-9._\/-]+(?<![\/.])$/';

    private const COLORS = [
        'oklch(0.6 0.1 220)', 'oklch(0.58 0.15 145)', 'oklch(0.62 0.16 330)',
        'oklch(0.66 0.14 85)', 'oklch(0.55 0.17 280)', 'oklch(0.6 0.13 190)',
    ];

    public function store(Request $request, RepositorySync $sync): JsonResponse
    {
        $data = $request->validate([
            'repo' => ['required', 'string', 'max:140', 'regex:/^[A-Za-z0-9_.-]+\/[A-Za-z0-9_.-]+$/', 'unique:projects,repo'],
            'board' => ['nullable', 'string', 'max:120'],
            'installation' => ['nullable', 'integer', 'exists:github_installations,installation_id'],
        ], ['repo.regex' => 'Use the owner/repo form, like vtalbot/droids.']);

        $name = Str::afterLast($data['repo'], '/');
        $slug = $base = Str::slug($name) ?: 'project';
        for ($i = 2; Project::where('slug', $slug)->exists(); $i++) {
            $slug = "{$base}-{$i}";
        }

        $project = Project::create([
            'slug' => $slug,
            'name' => Str::headline($name),
            'repo' => $data['repo'],
            'board' => $data['board'] ?? 'Roadmap',
            'color' => self::COLORS[Project::count() % count(self::COLORS)],
            'github_installation_id' => isset($data['installation'])
                ? GithubInstallation::where('installation_id', $data['installation'])->value('id')
                : null,
        ]);

        $warning = null;
        if ($project->isLinked()) {
            try {
                $sync->sync($project);
            } catch (\Throwable $e) {
                report($e);
                $warning = 'Connected, but the first sync with GitHub failed. Try Sync again from the board.';
            }
        }

        return $this->state(['project' => $project->slug, 'warning' => $warning], 201);
    }

    public function update(Request $request, Project $project): JsonResponse
    {
        $data = $request->validate([
            'name' => ['sometimes', 'required', 'string', 'max:80'],
            'auto_triage' => ['sometimes', 'boolean'],
            'auto_build' => ['sometimes', 'boolean'],
            'auto_merge' => ['sometimes', 'boolean'],
            'auto_plan' => ['sometimes', 'boolean'],
            'work_branch' => ['sometimes', 'required', 'string', 'max:100', self::BRANCH],
            'release_branch' => ['sometimes', 'nullable', 'string', 'max:100', self::BRANCH],
        ]);
        if (isset($data['name'])) {
            $data['name'] = trim($data['name']);
        }
        if (array_key_exists('release_branch', $data)) {
            $data['release_branch'] = trim((string) $data['release_branch']) ?: null;
        }

        $project->update($data);

        return $this->state();
    }

    /** Look at Ideas again: cards waiting on the person get another triage, which can send the question to a droid. */
    public function triage(Request $request, Project $project, Autopilot $autopilot): JsonResponse
    {
        $data = $request->validate(['ready' => ['sometimes', 'boolean']]);
        $reset = 0;
        if ($data['ready'] ?? false) {
            // Ready cards no droid took yet go back to Ideas, to be checked again (blockers, criteria).
            $reset += $project->tasks()->where('column', 'ready')->whereNull('builder_id')
                ->update(['column' => 'backlog', 'triaged_at' => null]);
        }
        $reset += $project->tasks()->where('column', 'backlog')->whereNull('builder_id')
            ->whereNotNull('question')->whereNull('question_for')->update(['triaged_at' => null]);
        $reset = max($reset, Conversation::triageCandidates($project)->count());
        $started = $autopilot->triage($project);
        $droid = Autopilot::triager($project);
        $running = Run::where('topic', "triage:{$project->slug}")->whereIn('status', Run::ACTIVE)->exists();
        $message = match (true) {
            ! $droid => 'Add a Triager or Planner droid to the crew first.',
            $started => "{$droid->unit} {$droid->name} will triage ".($reset === 1 ? '1 card' : "{$reset} cards").' as soon as a worker picks it up.',
            $running => 'A triage is already queued or running. These cards are next.',
            default => 'Nothing in Ideas needs triage right now.',
        };

        return $this->state(['reset' => $reset, 'started' => $started, 'message' => $message]);
    }
}
