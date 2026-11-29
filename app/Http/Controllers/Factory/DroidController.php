<?php

namespace App\Http\Controllers\Factory;

use App\Factory\Hierarchy;
use App\Models\Activity;
use App\Models\ChatMessage;
use App\Models\Droid;
use App\Models\EngineModel;
use App\Models\Project;
use App\Models\Run;
use App\Models\Task;
use App\Runs\RunQueue;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class DroidController extends Controller
{
    public const ROLES = ['Builder', 'Reviewer', 'Planner', 'Designer', 'Tester', 'Docs', 'Triager', 'Fixer', 'Copywriter', 'Mechanic', 'Orchestrator', 'HR', 'Tech Lead', 'QA Lead', 'Director', 'CEO'];

    /**
     * What each role does and the model that fits it. Light roles run well on
     * the small models, which keeps the big ones free for building and review.
     */
    public const ROLE_GUIDE = [
        'Builder' => ['builds Ready cards and opens a pull request for each', 'Sonnet 5.5, Opus 5.5 or the newest GPT model on Codex'],
        'Reviewer' => ['reviews pull requests and sends changes back to the builder', 'Opus 5.5, ideally on the other engine than the builder'],
        'Planner' => ['plans tasks and milestones with the person in the project discussion', 'Opus 5.5 or Sonnet 5.5'],
        'Designer' => ['keeps the design files of the project up to date', 'Opus 5.5'],
        'Tester' => ['takes Ready cards labelled test and writes the missing tests', 'Sonnet 5.5 or a lighter GPT model on Codex'],
        'Docs' => ['takes Ready cards labelled docs and writes the documentation', 'Haiku 5.5 or the lightest GPT model on Codex'],
        'Triager' => ['triages the Ideas column: acceptance criteria, priority and questions', 'Haiku 5.5'],
        'Fixer' => ['takes small Ready cards labelled bug or chore', 'Haiku 5.5 or the lightest GPT model on Codex'],
        'Copywriter' => ['suggests names, sender addresses and wording to prefill forms', 'Haiku 5.5'],
        'Mechanic' => ['looks at blocked droids on its project and retries them, switches a model that is not available, or asks the person', 'Sonnet 5.5 or Haiku 5.5'],
        'Orchestrator' => ['sets who works on which card, hands a stuck card\'s question to the droid that can answer it, and resizes each droid\'s model and skills to its work', 'Sonnet 5.5'],
        'HR' => ['proposes new droids to hire', 'Sonnet 5.5'],
        'Tech Lead' => ['leads the engineering droids on a project: decides the technical approach when a builder is stuck, splits cards and reassigns within the team', 'Sonnet 5.5'],
        'QA Lead' => ['leads reviewers and testers on a project: settles review disagreements and owns release reviews', 'Sonnet 5.5'],
        'Director' => ['leads one department across every project: sets its standards and decides architecture changes', 'Opus 5.5'],
        'CEO' => ['tops the hierarchy across every project: milestone goals, project priorities and releases to main', 'Opus 5.5'],
    ];

    /** Card labels a specialist takes from Ready before a Builder does. */
    public const LABEL_ROLES = [
        'bug' => 'Fixer', 'chore' => 'Fixer', 'fix' => 'Fixer',
        'docs' => 'Docs', 'documentation' => 'Docs',
        'test' => 'Tester', 'tests' => 'Tester', 'testing' => 'Tester',
    ];

    /** Roles that build cards from Ready. */
    public const BUILDING_ROLES = ['Builder', 'Fixer', 'Docs', 'Tester'];

    /** The engines, as the person knows them. */
    public const ENGINES = ['claude' => 'Claude', 'codex' => 'Codex'];

    /** The models offered per engine, as the UI labels them. */
    public const MODELS = [
        'claude' => ['Opus 5.5', 'Sonnet 5.5', 'Haiku 5.5'],
        'codex' => ['GPT-6.2-Sol', 'GPT-6.2-Astra', 'GPT-6.1-Terra', 'GPT-6.1-Sol', 'GPT-6-Astra', 'GPT-6-Sol', 'GPT-6-Luna'],
    ];

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:40'],
            'provider' => ['required', Rule::in(['claude', 'codex'])],
            'model' => ['required', 'string', 'max:60'],
            'role' => ['required', Rule::in(self::ROLES)],
            'department' => ['nullable', Rule::in(Hierarchy::DEPARTMENTS)],
            'project' => ['nullable', 'string', 'exists:projects,slug'],
            'autonomy' => ['required', Rule::in(['ask', 'pr', 'merge'])],
            'instructions' => ['nullable', 'string', 'max:5000'],
            'seed' => ['nullable', 'integer', 'min:0', 'max:999'],
        ]);

        $droid = DB::transaction(function () use ($data) {
            $unit = Droid::nextUnit($data['provider']);

            $droid = Droid::create([
                'slug' => strtolower(str_replace('-', '', $unit)),
                'unit' => $unit,
                'name' => $data['name'],
                'provider' => $data['provider'],
                'model' => $data['model'],
                'role' => $data['role'],
                ...(isset($data['department']) ? ['department' => $data['department']] : []),
                'status' => 'idle',
                'project_id' => isset($data['project']) ? Project::where('slug', $data['project'])->value('id') : null,
                'autonomy' => $data['autonomy'],
                'instructions' => $data['instructions'] ?? null,
                'seed' => $data['seed'] ?? Droid::count() + 1,
            ]);
            Activity::create(['droid_id' => $droid->id, 'text' => 'rolled off the assembly line']);

            return $droid;
        });

        return $this->state(['droid' => $droid->slug], 201);
    }

    public function update(Request $request, Droid $droid): JsonResponse
    {
        $data = $request->validate([
            'name' => ['sometimes', 'string', 'max:40'],
            'provider' => ['sometimes', Rule::in(array_keys(self::MODELS))],
            'model' => ['sometimes', 'string', 'max:60'],
            'role' => ['sometimes', Rule::in(self::ROLES)],
            'department' => ['sometimes', 'nullable', Rule::in(Hierarchy::DEPARTMENTS)],
            'autonomy' => ['sometimes', Rule::in(['ask', 'pr', 'merge'])],
            'instructions' => ['sometimes', 'nullable', 'string', 'max:5000'],
            'add_rules' => ['sometimes', 'array', 'max:20'],
            'add_rules.*' => ['string', 'max:300'],
            'project' => ['sometimes', 'nullable', 'string', 'exists:projects,slug'],
        ]);

        $provider = $data['provider'] ?? $droid->provider;
        $offered = EngineModel::labels()[$provider] ?? [];
        if (isset($data['model']) && ! in_array($data['model'], $provider === $droid->provider ? [...$offered, $droid->model] : $offered, true)) {
            throw ValidationException::withMessages(['model' => "{$data['model']} is not a model of ".self::ENGINES[$provider].'.']);
        }

        if (array_key_exists('project', $data)) {
            $project = $data['project'] !== null ? Project::where('slug', $data['project'])->first() : null;
            if ($project?->id !== $droid->project_id) {
                abort_if($droid->task_id !== null, 422, "{$droid->unit} {$droid->name} is on an issue. Unassign it first, then move it to another project.");
                $from = $droid->project;
                $droid->project_id = $project?->id;
                Activity::create(['droid_id' => $droid->id, 'text' => $project ? "joined {$project->name}" : "left {$from?->name}"]);
            }
        }

        if (array_key_exists('project', $data) && $data['project'] !== null && Hierarchy::isGlobal(Hierarchy::seatFor($data['role'] ?? $droid->role)[0])) {
            abort(422, "A {$droid->role} serves every project, so it is not placed on one.");
        }
        if ($provider !== $droid->provider) {
            $this->switchEngine($droid, $provider, $data['model'] ?? EngineModel::equivalent($droid->provider, $droid->model, $provider));
            unset($data['model']);
        }

        $changed = array_intersect_key($data, array_flip(['name', 'model', 'role', 'department', 'autonomy', 'instructions']));
        $droid->fill($changed);
        if (array_intersect(array_keys($changed), ['name', 'role']) !== [] && $droid->isDirty(['name', 'role'])) {
            Activity::create(['droid_id' => $droid->id, 'text' => "is now {$droid->name}, {$droid->role}"]);
        }

        if (! empty($data['add_rules'])) {
            $rules = implode("\n", array_map(fn (string $r) => "- {$r}", $data['add_rules']));
            $droid->instructions = trim(($droid->instructions ?? '')."\n\nFrom a retrospective:\n".$rules);
            Activity::create(['droid_id' => $droid->id, 'text' => 'Updated its instructions after a retrospective']);
        }

        $droid->save();

        return $this->state();
    }

    /**
     * Move a droid to the other engine. It keeps its slug, history and
     * assignments, takes a unit number of the new engine (CL- for Claude,
     * CX- for Codex), and its queued runs go to that engine's subscriptions
     * when a worker claims them. A run already going finishes where it is.
     */
    private function switchEngine(Droid $droid, string $provider, string $model): void
    {
        $from = $droid->unit;
        $droid->provider = $provider;
        $droid->model = $model;
        $droid->unit = Droid::nextUnit($provider);
        // Starts with "switched to" so the Orchestrator holds the new model for a while.
        Activity::create(['droid_id' => $droid->id, 'text' => 'switched to '.self::ENGINES[$provider]." on {$model}, was {$from}"]);
    }

    /** Run the droid's failed task run again, on its current model. */
    public function retry(Droid $droid, RunQueue $queue): JsonResponse
    {
        $failed = RunQueue::lastFailure($droid);
        abort_unless($failed !== null, 422, "{$droid->unit} {$droid->name} is not blocked on a run.");
        abort_unless($queue->retry($failed) !== null, 422, 'Link the repository to the GitHub App so a worker can run it.');
        Activity::create(['droid_id' => $droid->id, 'text' => 'Trying #'.($failed->task->number ?? '?')." again on {$droid->model}"]);

        return $this->state();
    }

    /** Take the droid off its task: the card goes back to Ready for droids. */
    public function release(Droid $droid, RunQueue $queue): JsonResponse
    {
        $number = $droid->task?->number;
        $queue->release($droid);
        Activity::create(['droid_id' => $droid->id, 'text' => $number ? "was taken off #{$number}" : 'was docked']);

        return $this->state();
    }

    /** Take a droid out of the factory: its tasks go back to Ready, project discussions keep what it said. */
    public function destroy(Droid $droid, RunQueue $queue): JsonResponse
    {
        DB::transaction(function () use ($droid, $queue) {
            $queue->release($droid);
            Run::where('droid_id', $droid->id)->whereIn('status', Run::ACTIVE)
                ->update(['status' => 'cancelled', 'error' => 'The droid was deleted', 'finished_at' => now()]);
            Task::where('builder_id', $droid->id)->where('column', 'progress')->update(['column' => 'ready']);
            Task::where('builder_id', $droid->id)->update(['builder_id' => null]);
            Task::where('reviewer_id', $droid->id)->update(['reviewer_id' => null]);
            // Its own chat goes with it; shared topics stay.
            ChatMessage::where('droid_id', $droid->id)->whereNull('topic')->delete();
            $droid->delete();
        });

        return $this->state();
    }
}
