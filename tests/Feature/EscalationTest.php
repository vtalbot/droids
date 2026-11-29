<?php

namespace Tests\Feature;

use App\Factory\Escalations;
use App\Models\Droid;
use App\Models\Escalation;
use App\Models\MemoryEntry;
use App\Models\Project;
use App\Models\Run;
use App\Models\Task;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class EscalationTest extends TestCase
{
    use RefreshDatabase;

    private Project $project;

    private Task $task;

    private int $n = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->project = Project::create(['slug' => 'shop', 'name' => 'Shop', 'repo' => 'vtalbot/shop', 'board' => 'Roadmap', 'color' => 'red']);
        $this->task = $this->project->tasks()->create(['number' => 7, 'title' => 'Add checkout', 'column' => 'ready', 'position' => 1]);
    }

    private function droid(string $role, bool $onProject = true, array $extra = []): Droid
    {
        $this->n++;

        return Droid::create([
            'slug' => "d{$this->n}", 'unit' => sprintf('CL-%02d', $this->n), 'name' => "Droid{$this->n}",
            'provider' => 'claude', 'model' => 'Sonnet 5.5', 'role' => $role, 'project_id' => $onProject ? $this->project->id : null, ...$extra,
        ]);
    }

    private function escalations(): Escalations
    {
        return app(Escalations::class);
    }

    /** Answer the decide run queued for the escalation's seat. */
    private function decide(Escalation $e, array $decision, array $extra = []): void
    {
        $run = Run::where('kind', 'decide')->where('droid_id', $e->fresh()->to_droid_id)->whereIn('status', Run::ACTIVE)->latest('id')->firstOrFail();
        $run->update(['status' => 'succeeded']);
        $this->escalations()->apply($run->fresh(), ['decisions' => [['id' => $e->id, ...$decision]], ...$extra]);
    }

    public function test_a_lead_cannot_drop_a_card_so_it_goes_up(): void
    {
        $builder = $this->droid('Builder');
        $lead = $this->droid('Tech Lead');
        $owner = $this->droid('Planner');
        $e = $this->escalations()->open($this->project, $this->task, $builder, 'stuck', 'The payment API has no sandbox.');
        $this->assertTrue($e->to->is($lead));

        $this->decide($e, ['verb' => 'drop', 'why' => 'Not worth it.']);

        $e->refresh();
        $this->assertSame(['deciding', $owner->id], [$e->status, $e->to_droid_id], 'the Product Owner may drop, so it decides');
        $this->assertStringContainsString('Wanted to drop', $e->history[0]['note']);

        $this->decide($e, ['verb' => 'drop', 'why' => 'Not worth it.']);
        $this->assertSame(['decided', 'done'], [$e->fresh()->status, $this->task->fresh()->column]);
    }

    public function test_escalations_climb_one_way_and_park_at_the_top(): void
    {
        $builder = $this->droid('Builder');
        $lead = $this->droid('Tech Lead');
        $ceo = $this->droid('CEO', false);
        $e = $this->escalations()->open($this->project, $this->task, $builder, 'stuck', 'Which database?');

        $this->decide($e, ['verb' => 'escalate', 'recommendation' => 'Postgres.']);
        $this->assertTrue($e->fresh()->to->is($ceo), 'empty seats are skipped');

        $this->decide($e, ['verb' => 'escalate', 'recommendation' => 'Ask someone.']);
        $this->assertSame(['parked', null], [$e->fresh()->status, $e->fresh()->to_droid_id], 'never back down to a seat it passed');
        $this->assertSame([$lead->unit, $ceo->unit], array_column($e->fresh()->history, 'unit'));
    }

    public function test_a_decision_hands_the_card_back_to_the_droid_that_raised_it(): void
    {
        $builder = $this->droid('Builder');
        $this->droid('Tech Lead');
        $this->task->update(['column' => 'progress', 'builder_id' => $builder->id]);
        $builder->update(['status' => 'needs', 'task_id' => $this->task->id]);

        $e = $this->escalations()->open($this->project, $this->task, $builder, 'stuck', 'Which payment provider?', [['option' => 'Stripe'], ['option' => 'Paddle']], 0);
        $this->assertSame(['idle', null], [$builder->fresh()->status, $builder->fresh()->task_id], 'it stepped off the card');

        $this->decide($e, ['verb' => 'decide', 'option' => 0]);

        $this->assertSame($builder->id, $this->task->fresh()->builder_id);
        $this->assertSame('Go with: Stripe', $this->task->fresh()->answer);
        $this->assertSame('working', $builder->fresh()->status);
    }

    public function test_the_same_problem_coming_back_skips_the_seat_whose_decision_did_not_hold(): void
    {
        $builder = $this->droid('Builder');
        $lead = $this->droid('Tech Lead');
        $owner = $this->droid('Planner');
        $e = $this->escalations()->open($this->project, $this->task, $builder, 'stuck', 'Tests fail on CI only.');
        $this->decide($e, ['verb' => 'decide', 'answer' => 'Retry with a clean cache.']);

        $again = $this->escalations()->open($this->project, $this->task->fresh(), $builder->fresh(), 'stuck', 'Tests fail on CI only!');

        $this->assertNotSame($e->id, $again->id);
        $this->assertTrue($again->to->is($owner), 'it starts above the Lead');
        $this->assertNotContains($lead->id, [$again->to_droid_id]);
    }

    public function test_a_card_raising_too_many_escalations_in_a_day_is_parked(): void
    {
        $builder = $this->droid('Builder');
        $this->droid('Tech Lead');
        foreach (range(1, Escalations::MAX_PER_DAY) as $i) {
            $e = $this->escalations()->open($this->project, $this->task, $builder, 'stuck', "Problem number {$i} is different.");
            $this->decide($e, ['verb' => 'decide', 'answer' => 'Try again.']);
        }

        $last = $this->escalations()->open($this->project, $this->task, $builder, 'stuck', 'Yet another different problem.');

        $this->assertSame('parked', $last->status);
        $this->assertSame(Escalations::MAX_PER_DAY, Run::where('kind', 'decide')->count(), 'no run for the parked one');
    }

    public function test_a_seat_that_does_not_answer_in_time_is_skipped(): void
    {
        $builder = $this->droid('Builder');
        $lead = $this->droid('Tech Lead');
        $owner = $this->droid('Planner');
        $e = $this->escalations()->open($this->project, $this->task, $builder, 'stuck', 'Which queue driver?');

        $this->travel(Escalations::DECIDE_TIMEOUT + 1)->minutes();
        $this->escalations()->tick();

        $this->assertTrue($e->fresh()->to->is($owner));
        $this->assertSame('cancelled', Run::where('droid_id', $lead->id)->value('status'));
    }

    public function test_directors_and_the_ceo_decide_in_hourly_batches(): void
    {
        $ceo = $this->droid('CEO', false);
        $builder = $this->droid('Builder');
        $first = $this->escalations()->open($this->project, $this->task, $builder, 'stuck', 'First problem here.');
        $other = $this->project->tasks()->create(['number' => 8, 'title' => 'Other', 'column' => 'ready', 'position' => 2]);
        $second = $this->escalations()->open($this->project, $other, $builder, 'stuck', 'Second problem there.');

        $this->assertSame(1, Run::where('droid_id', $ceo->id)->count());
        $this->assertSame('open', $second->fresh()->status, 'waits for the next batch');

        Run::where('droid_id', $ceo->id)->update(['status' => 'succeeded']);
        $this->escalations()->tick();
        $this->assertSame(1, Run::where('droid_id', $ceo->id)->count(), 'not before the hour');

        $this->travel(Escalations::BATCH_MINUTES + 1)->minutes();
        $this->escalations()->tick();
        $this->assertSame(2, Run::where('droid_id', $ceo->id)->count());
        $this->assertSame("decide:{$second->id}", Run::where('droid_id', $ceo->id)->latest('id')->value('topic'));
        $this->assertSame('deciding', $first->fresh()->status);
    }

    public function test_a_decider_can_consult_a_peer_once_then_decides(): void
    {
        $builder = $this->droid('Builder');
        $lead = $this->droid('Tech Lead');
        $designer = $this->droid('Designer');
        $e = $this->escalations()->open($this->project, $this->task, $builder, 'stuck', 'Where does the cart icon go?');

        $this->decide($e, ['verb' => 'consult', 'to' => $designer->unit, 'question' => 'Where should the cart icon sit?']);
        $consult = Run::where('kind', 'consult')->sole();
        $this->assertSame([$designer->id, 'consulting'], [$consult->droid_id, $e->fresh()->status]);
        $this->assertStringContainsString('Where should the cart icon sit?', implode("\n", $this->escalations()->consultContext($consult)));

        $this->escalations()->consulted($consult, 'Top right, next to the avatar.');
        $this->assertSame('deciding', $e->fresh()->status, 'back with the Lead');
        $run = Run::where('kind', 'decide')->where('droid_id', $lead->id)->latest('id')->first();
        $this->assertStringContainsString('It answered: Top right, next to the avatar.', implode("\n", $this->escalations()->context($run)));

        // A second consult is not allowed: it goes up instead.
        $this->decide($e, ['verb' => 'consult', 'to' => $designer->unit, 'question' => 'Again?']);
        $this->assertSame(1, Run::where('kind', 'consult')->count());
    }

    public function test_a_lead_reassigns_only_within_its_department(): void
    {
        $builder = $this->droid('Builder');
        $other = $this->droid('Builder');
        $lead = $this->droid('Tech Lead');
        $e = $this->escalations()->open($this->project, $this->task, $builder, 'stuck', 'Too big for me.');

        $this->decide($e, ['verb' => 'reassign', 'droid' => $other->unit, 'model' => 'Opus 5.5']);

        $this->assertSame('decided', $e->fresh()->status);
        $this->assertSame([$other->id, 'Opus 5.5'], [$this->task->fresh()->builder_id, $other->fresh()->model]);
        $this->assertNotNull($lead);
    }

    public function test_deciders_write_lessons_that_stay_in_scope(): void
    {
        $builder = $this->droid('Builder');
        $this->droid('Tech Lead');
        $e = $this->escalations()->open($this->project, $this->task, $builder, 'stuck', 'Migrations clash.');

        $this->decide($e, ['verb' => 'decide', 'answer' => 'Rebase first.'], ['remember' => [
            ['scope' => 'department', 'text' => 'Rebase on develop before adding a migration.', 'level' => 0],
            ['scope' => 'department', 'text' => 'Shop migrations clash a lot.'],
        ]]);

        $this->assertSame(['Rebase on develop before adding a migration.'], MemoryEntry::pluck('text')->all(), 'a lesson naming a project is refused');
    }

    public function test_builders_are_told_how_to_escalate_and_the_block_is_parsed(): void
    {
        $parsed = Escalations::parseBlock("Stuck.\n```escalate\n{\"problem\": \"No API key\", \"options\": [\"Mock it\", {\"option\": \"Wait\", \"tradeoffs\": \"slow\"}], \"recommend\": 0}\n```");

        $this->assertSame('No API key', $parsed['problem']);
        $this->assertSame([['option' => 'Mock it'], ['option' => 'Wait', 'tradeoffs' => 'slow']], $parsed['options']);
        $this->assertSame(0, $parsed['recommend']);
        $this->assertNull(Escalations::parseBlock('No block here.'));
    }
}
