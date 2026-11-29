<?php

namespace Tests\Feature;

use App\Factory\RunTree;
use App\Models\Droid;
use App\Models\Project;
use App\Models\Run;
use App\Models\User;
use App\Runs\Conversation;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class RunTreeTest extends TestCase
{
    use RefreshDatabase;

    private Project $project;

    private int $n = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->project = Project::create(['slug' => 'shop', 'name' => 'Shop', 'repo' => 'vtalbot/shop', 'board' => 'Roadmap', 'color' => 'red']);
    }

    private function droid(string $role, bool $onProject = true): Droid
    {
        $this->n++;

        return Droid::create([
            'slug' => "d{$this->n}", 'unit' => sprintf('CL-%02d', $this->n), 'name' => "Droid{$this->n}",
            'provider' => 'claude', 'model' => 'Sonnet 5.5', 'role' => $role, 'project_id' => $onProject ? $this->project->id : null,
        ]);
    }

    /** Finish a run the way the worker does: answer, save, then tell the tree. */
    private function complete(Run $run, array $data): Run
    {
        $run->summary = json_encode($data);
        $run->status = 'succeeded';
        app(Conversation::class)->answer($run);
        $run->save();
        app(RunTree::class)->finished($run);

        return $run->fresh();
    }

    public function test_the_ceo_looks_at_the_portfolio_every_few_hours_when_something_moved(): void
    {
        $this->assertNull(app(RunTree::class)->ceo(), 'no CEO, no look');
        $ceo = $this->droid('CEO', false);

        $root = app(RunTree::class)->ceo();
        $this->assertSame([$ceo->id, 'brief'], [$root->droid_id, $root->kind]);
        $this->assertStringContainsString('Shop (shop): 0 open cards', $root->input);
        $this->assertStringContainsString('You are the CEO', implode("\n", app(RunTree::class)->context($root)));

        $this->complete($root, ['message' => 'All quiet.']);
        $this->travel(RunTree::CEO_EVERY_HOURS + 1)->hours();
        $this->assertNull(app(RunTree::class)->ceo(), 'nothing changed');

        $this->project->tasks()->create(['number' => 1, 'title' => 'New card', 'column' => 'backlog', 'position' => 1]);
        $this->assertNotNull(app(RunTree::class)->ceo());
    }

    public function test_briefs_flow_down_and_reports_flow_back_up(): void
    {
        $ceo = $this->droid('CEO', false);
        $owner = $this->droid('Planner');
        $root = app(RunTree::class)->ceo();

        $this->complete($root, ['message' => 'Re-planning Shop.', 'spawn' => [['droid' => $owner->unit, 'brief' => 'Re-plan the milestone around checkout.']]]);
        $this->assertSame('waiting', $root->fresh()->tree_state);
        $child = Run::where('parent_run_id', $root->id)->sole();
        $this->assertSame([$owner->id, 'brief', 1, $this->project->id], [$child->droid_id, $child->kind, $child->depth, $child->project_id]);
        $this->assertStringContainsString("{$ceo->unit} {$ceo->name}, the CEO, sent you a brief.", implode("\n", app(RunTree::class)->context($child)));

        $this->complete($child, ['message' => 'Done.', 'report' => 'Moved checkout first; two cards deferred.']);

        $this->assertSame('continued', $root->fresh()->tree_state);
        $next = Run::where('topic', "continue:{$root->id}")->sole();
        $this->assertSame([$ceo->id, null, 0], [$next->droid_id, $next->parent_run_id, $next->depth]);
        $this->assertStringContainsString("- {$owner->unit} {$owner->name}: Moved checkout first; two cards deferred.", $next->input);
    }

    public function test_a_droid_cannot_brief_above_its_level(): void
    {
        $lead = $this->droid('Tech Lead');
        $owner = $this->droid('Planner');
        $builder = $this->droid('Builder');
        $parent = Run::create(['droid_id' => $lead->id, 'project_id' => $this->project->id, 'kind' => 'brief', 'topic' => 'brief:x', 'status' => 'running']);

        $spawned = app(RunTree::class)->spawn($parent, [['droid' => $owner->unit, 'brief' => 'Decide scope.'], ['droid' => $builder->unit, 'brief' => 'Check the tests.']]);

        $this->assertSame(["{$builder->unit} {$builder->name}"], $spawned);
    }

    public function test_temporary_sub_droids_do_one_brief_and_retire(): void
    {
        $lead = $this->droid('Tech Lead');
        $parent = Run::create(['droid_id' => $lead->id, 'project_id' => $this->project->id, 'kind' => 'brief', 'topic' => 'brief:x', 'status' => 'running', 'tree_state' => 'waiting']);

        app(RunTree::class)->spawn($parent, [
            ['new' => ['role' => 'Builder', 'model' => 'Haiku 5.5'], 'brief' => 'Find why the build is slow.'],
            ['new' => ['role' => 'Director'], 'brief' => 'Not allowed.'],
            ['new' => ['role' => 'Planner'], 'brief' => 'Above the Lead.'],
        ]);

        $temp = Droid::where('temporary', true)->sole();
        $this->assertSame(['Builder', 'Haiku 5.5', $lead->id, $this->project->id], [$temp->role, $temp->model, $temp->spawned_by_id, $temp->project_id]);
        $child = Run::where('droid_id', $temp->id)->sole();

        // It may not spawn sub-droids of its own.
        $this->assertSame([], app(RunTree::class)->spawn($child, [['new' => ['role' => 'Builder'], 'brief' => 'Recurse.']]));

        $parent->update(['status' => 'succeeded']);
        $this->complete($child, ['report' => 'The asset step takes 4 minutes.']);
        $this->assertNotNull($temp->fresh()->retired_at);
        $this->assertNull($temp->fresh()->project_id);

        $this->actingAs(User::factory()->create());
        $slugs = collect($this->getJson('/factory/state')->json('store.droids'))->pluck('id');
        $this->assertNotContains($temp->slug, $slugs, 'retired sub-droids leave the roster');
    }

    public function test_the_tree_is_bounded(): void
    {
        $lead = $this->droid('Tech Lead');
        $builders = collect(range(1, 4))->map(fn () => $this->droid('Builder'));
        $parent = Run::create(['droid_id' => $lead->id, 'project_id' => $this->project->id, 'kind' => 'brief', 'topic' => 'brief:x', 'status' => 'running']);

        $spawned = app(RunTree::class)->spawn($parent, $builders->map(fn (Droid $b) => ['droid' => $b->unit, 'brief' => 'Look.'])->all());
        $this->assertCount(RunTree::MAX_CHILDREN, $spawned);

        $deep = Run::create(['droid_id' => $lead->id, 'project_id' => $this->project->id, 'kind' => 'brief', 'topic' => 'brief:y', 'status' => 'running', 'depth' => RunTree::MAX_DEPTH]);
        $this->assertSame([], app(RunTree::class)->spawn($deep, [['droid' => $builders[3]->unit, 'brief' => 'Deeper.']]));
    }

    public function test_a_brief_to_the_producer_becomes_an_orchestrator_look(): void
    {
        $ceo = $this->droid('CEO', false);
        $producer = $this->droid('Orchestrator');
        $root = app(RunTree::class)->ceo();

        app(RunTree::class)->spawn($root, [['droid' => $producer->unit, 'brief' => 'Two builders are idle; rebalance.']]);

        $child = Run::where('parent_run_id', $root->id)->sole();
        $this->assertSame(['orchestrate', 'orchestrate:shop'], [$child->kind, $child->topic]);
        $this->assertStringStartsWith("Brief from {$ceo->unit} {$ceo->name}, the CEO: Two builders", $child->input);
    }
}
