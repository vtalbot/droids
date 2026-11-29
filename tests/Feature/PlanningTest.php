<?php

namespace Tests\Feature;

use App\Factory\Planning;
use App\Factory\RunTree;
use App\Models\ChatMessage;
use App\Models\Droid;
use App\Models\Milestone;
use App\Models\Project;
use App\Models\Run;
use App\Runs\Conversation;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** The Product Owner and the Producer plan on their own, and briefs flow down the chain one level at a time. */
class PlanningTest extends TestCase
{
    use RefreshDatabase;

    private Project $project;

    private int $n = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->project = Project::create(['slug' => 'shop', 'name' => 'Shop', 'repo' => 'vtalbot/shop', 'board' => 'Roadmap', 'color' => 'red']);
    }

    private function droid(string $role, bool $onProject = true, array $extra = []): Droid
    {
        $this->n++;

        return Droid::create([
            'slug' => "d{$this->n}", 'unit' => sprintf('CL-%02d', $this->n), 'name' => "Droid{$this->n}",
            'provider' => 'claude', 'model' => 'Sonnet 5.5', 'role' => $role, 'project_id' => $onProject ? $this->project->id : null, ...$extra,
        ]);
    }

    private function answer(Run $run, array $data): void
    {
        $run->summary = json_encode($data);
        $run->status = 'succeeded';
        app(Conversation::class)->answer($run);
        $run->save();
    }

    private function milestone(string $name, ?string $due = null, int $position = 1): Milestone
    {
        return $this->project->milestones()->create(['name' => $name, 'state' => 'planned', 'position' => $position, 'due_on' => $due, 'goal' => "Ship {$name}"]);
    }

    public function test_the_product_owner_plans_the_next_milestone_on_its_own(): void
    {
        $owner = $this->droid('Planner');
        $this->milestone('Later', '2027-03-01', 1);
        $this->milestone('Checkout', '2027-01-15', 2);

        $run = app(Planning::class)->plan($this->project);

        $this->assertSame([$owner->id, 'plan', true, 'plan:shop'], [$run->droid_id, $run->kind, $run->autonomous, $run->topic]);
        $this->assertStringContainsString('milestone Checkout, due Jan 15', $run->input, 'the earliest due date goes first');
        $this->assertStringContainsString('Your task:', app(Conversation::class)->prompt($run));
        $this->assertNull(app(Planning::class)->plan($this->project), 'one plan at a time');

        $this->answer($run, ['message' => 'Planned checkout.', 'drafts' => [
            ['title' => 'Cart page', 'body' => 'Shows the cart.', 'engine' => 'codex', 'milestone' => 'Checkout', 'feature' => 'Cart'],
            ['title' => 'Pay with card', 'body' => 'Stripe.', 'milestone' => 'Checkout', 'feature' => 'Payment'],
        ]]);

        $tasks = $this->project->tasks()->orderBy('number')->get();
        $this->assertSame(['Cart page', 'Pay with card'], $tasks->pluck('title')->all());
        $this->assertSame(['backlog', 'Checkout', 'Cart'], [$tasks[0]->column, $tasks[0]->feature->milestone->name, $tasks[0]->feature->name]);
        $card = ChatMessage::where('topic', 'plan:shop')->where('kind', 'drafts')->sole();
        $this->assertSame([1, 2], $card->payload['created']);
        $this->assertTrue(ChatMessage::where('topic', 'plan:shop')->where('kind', 'agent')->where('payload->text', 'Planned checkout.')->exists(), 'the person sees it in the planning chat');

        $this->travel(Planning::EVERY_HOURS + 1)->hours();
        $this->assertStringContainsString('milestone Later', app(Planning::class)->plan($this->project)->input, 'Checkout has cards now, and two cards is a short queue');
    }

    public function test_nothing_is_planned_while_the_queue_is_full(): void
    {
        $this->droid('Planner');
        $this->milestone('Checkout');
        foreach (range(1, Planning::LOW_WATER) as $i) {
            $this->project->tasks()->create(['number' => $i, 'title' => "Card {$i}", 'column' => 'ready', 'position' => $i]);
        }

        $this->assertNull(app(Planning::class)->plan($this->project));
        $this->project->update(['auto_plan' => false]);
        $this->assertSame(0, app(Planning::class)->tick());
    }

    public function test_the_persons_own_plan_waits_for_their_click(): void
    {
        $owner = $this->droid('Planner');
        $run = Run::create(['droid_id' => $owner->id, 'project_id' => $this->project->id, 'kind' => 'plan', 'topic' => 'plan:shop', 'status' => 'running', 'input' => 'Plan it']);

        $this->answer($run, ['message' => 'Here.', 'drafts' => [['title' => 'Cart page']]]);

        $this->assertSame(0, $this->project->tasks()->count());
    }

    public function test_the_producer_proposes_the_next_milestone_when_everything_ahead_is_planned(): void
    {
        $this->droid('Planner');
        $producer = $this->droid('Orchestrator');
        $done = $this->milestone('Launch', '2027-01-10');
        $done->update(['state' => 'done']);

        $this->assertNull(app(Planning::class)->plan($this->project), 'nothing left to plan');
        $run = app(Planning::class)->propose($this->project);
        $this->assertSame([$producer->id, 'propose', true], [$run->droid_id, $run->kind, $run->autonomous]);

        $this->answer($run, ['message' => 'Next: accounts.', 'proposals' => [
            ['kind' => 'milestone', 'title' => 'Accounts', 'why' => 'Customers keep asking to save their address.', 'effort' => 'L · 6 tasks'],
            ['kind' => 'feature', 'title' => 'Sign in', 'why' => 'Needed for accounts.'],
            ['kind' => 'milestone', 'title' => 'Second milestone', 'why' => 'Only the first is added.'],
        ]]);

        $accounts = $this->project->milestones()->where('name', 'Accounts')->sole();
        $this->assertSame(['planned', '2027-01-24', 'Customers keep asking to save their address.'], [$accounts->state, $accounts->due_on->toDateString(), $accounts->goal]);
        $this->assertSame(['Sign in'], $accounts->features()->pluck('name')->all());
        $this->assertFalse($this->project->milestones()->where('name', 'Second milestone')->exists());
        $this->assertSame(['Accounts', 'Sign in'], ChatMessage::where('kind', 'proposals')->sole()->payload['added']);

        // The Product Owner plans the new milestone on the next tick.
        $this->assertSame('plan', app(Planning::class)->plan($this->project)?->kind);
    }

    public function test_briefs_flow_down_the_chain_one_level_at_a_time(): void
    {
        $ceo = $this->droid('CEO', false);
        $director = $this->droid('Director', false, ['department' => 'engineering']);
        $producer = $this->droid('Orchestrator');
        $techLead = $this->droid('Tech Lead');
        $qaLead = $this->droid('QA Lead');
        $builder = $this->droid('Builder');
        $tester = $this->droid('Tester');
        $tree = app(RunTree::class);
        $run = fn (Droid $d, ?Project $p = null) => Run::create(['droid_id' => $d->id, 'project_id' => $p?->id, 'kind' => 'brief', 'topic' => 'brief:x', 'status' => 'running']);
        $all = fn (Run $r) => $tree->spawn($r, collect([$director, $producer, $techLead, $qaLead, $builder, $tester])->map(fn (Droid $d) => ['droid' => $d->unit, 'brief' => 'Look.'])->all());

        $this->assertSame(["{$director->unit} {$director->name}"], $all($run($ceo)), 'the CEO briefs the Directors');
        $this->assertSame(["{$producer->unit} {$producer->name}", "{$techLead->unit} {$techLead->name}"], $all($run($director, $this->project)), 'a Director briefs the Producer and its own Leads');
        $this->assertSame(["{$builder->unit} {$builder->name}"], $all($run($techLead, $this->project)), 'a Lead briefs its own executors');
        $this->assertSame([], $all($run($builder, $this->project)), 'executors brief nobody');

        // The brief and the report show in the project discussion.
        $child = Run::where('droid_id', $builder->id)->where('parent_run_id', '!=', null)->sole();
        $this->answer($child, ['report' => 'The tests pass.']);
        $said = ChatMessage::where('topic', 'discuss:shop')->pluck('payload')->pluck('text')->all();
        $this->assertContains("**To {$builder->unit} {$builder->name}, Executor:** Look.", $said);
        $this->assertContains("**Report to {$techLead->unit} {$techLead->name}:** The tests pass.", $said);
    }
}
