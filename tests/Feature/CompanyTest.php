<?php

namespace Tests\Feature;

use App\Factory\Escalations;
use App\Models\Droid;
use App\Models\Escalation;
use App\Models\Problem;
use App\Models\Project;
use App\Models\Run;
use App\Models\Task;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** The Company page: portfolio, CEO digest, the person's inbox of reserved matters, and reversing decisions. */
class CompanyTest extends TestCase
{
    use RefreshDatabase;

    private Project $project;

    private Task $task;

    private int $n = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->actingAs(User::factory()->create());
        $this->project = Project::create(['slug' => 'shop', 'name' => 'Shop', 'repo' => 'vtalbot/shop', 'board' => 'Roadmap', 'color' => 'red']);
        $this->task = $this->project->tasks()->create(['number' => 7, 'title' => 'Add checkout', 'column' => 'progress', 'position' => 1]);
    }

    private function droid(string $role, bool $onProject = true): Droid
    {
        $this->n++;

        return Droid::create([
            'slug' => "d{$this->n}", 'unit' => sprintf('CL-%02d', $this->n), 'name' => "Droid{$this->n}",
            'provider' => 'claude', 'model' => 'Sonnet 5.5', 'role' => $role, 'project_id' => $onProject ? $this->project->id : null,
        ]);
    }

    private function decide(Escalation $e, array $decision): void
    {
        $run = Run::where('kind', 'decide')->where('droid_id', $e->fresh()->to_droid_id)->whereIn('status', Run::ACTIVE)->latest('id')->firstOrFail();
        $run->update(['status' => 'succeeded']);
        app(Escalations::class)->apply($run->fresh(), ['decisions' => [['id' => $e->id, ...$decision]]]);
    }

    public function test_the_home_page_is_the_company_page(): void
    {
        $this->get('/')->assertRedirect('/company');
        $this->get('/company')->assertOk();
    }

    public function test_a_reserved_matter_waits_for_the_person_and_their_answer_moves_the_card(): void
    {
        $builder = $this->droid('Builder');
        $this->droid('Tech Lead');
        $e = app(Escalations::class)->open($this->project, $this->task, $builder, 'stuck', 'The Stripe live key is missing.');
        $this->assertStringContainsString('"reserve"', implode("\n", app(Escalations::class)->context(Run::where('kind', 'decide')->sole())));

        $this->decide($e, ['verb' => 'reserve', 'category' => 'secrets', 'question' => 'Can you add the Stripe live key?', 'recommendation' => 'Add it to the production environment.']);

        $e->refresh();
        $this->assertSame(['reserved', null], [$e->status, $e->to_droid_id]);
        $this->getJson('/factory/state')->assertOk()
            ->assertJsonPath('store.company.inbox.0.question', 'Can you add the Stripe live key?')
            ->assertJsonPath('store.company.inbox.0.category', 'secrets')
            ->assertJsonPath('store.company.portfolio.0.health', 'attention');

        // A new problem on the card keeps waiting on the person rather than starting more runs.
        $this->assertTrue(app(Escalations::class)->open($this->project, $this->task, $builder, 'stuck', 'Still no key.')->is($e));

        $this->postJson("/factory/escalations/{$e->id}/answer", ['answer' => 'Added it as STRIPE_SECRET.'])->assertOk()
            ->assertJsonPath('store.company.decisions.0.person', true);
        $this->assertSame('decided', $e->fresh()->status);
        $task = $this->task->fresh();
        $this->assertSame(['person', 'Added it as STRIPE_SECRET.', $builder->id], [$task->question_for, $task->answer, $task->builder_id], 'back to the droid that raised it');
    }

    public function test_a_reserve_outside_the_reserved_matters_goes_up(): void
    {
        $builder = $this->droid('Builder');
        $this->droid('Tech Lead');
        $owner = $this->droid('Planner');
        $e = app(Escalations::class)->open($this->project, $this->task, $builder, 'stuck', 'Which button color?');

        $this->decide($e, ['verb' => 'reserve', 'category' => 'taste', 'question' => 'Blue or green?']);

        $this->assertSame(['deciding', $owner->id], [$e->fresh()->status, $e->fresh()->to_droid_id]);
    }

    public function test_the_person_reverses_a_decision(): void
    {
        $builder = $this->droid('Builder');
        $lead = $this->droid('Tech Lead');
        $e = app(Escalations::class)->open($this->project, $this->task, $builder, 'stuck', 'Which database?');
        $this->decide($e, ['verb' => 'decide', 'answer' => 'SQLite.']);

        $this->getJson('/factory/state')->assertJsonPath('store.company.decisions.0.answer', 'SQLite.');
        $this->postJson("/factory/escalations/{$e->id}/answer", ['answer' => 'Postgres, we need it in production.'])->assertOk()
            ->assertJsonPath('store.company.decisions.0.reverses', $lead->unit);

        $this->assertSame('Postgres, we need it in production.', $this->task->fresh()->answer);
        $this->assertSame($lead->unit, $e->fresh()->decision['reverses']['unit']);
    }

    public function test_a_parked_card_goes_back_to_the_droids(): void
    {
        $builder = $this->droid('Builder');
        $lead = $this->droid('Tech Lead');
        $e = app(Escalations::class)->open($this->project, $this->task, $builder, 'stuck', 'Which queue?');
        $this->decide($e, ['verb' => 'escalate', 'recommendation' => 'No idea.']);
        $this->assertSame('parked', $e->fresh()->status);

        $this->postJson("/factory/escalations/{$e->id}/hand-back", ['note' => 'Use Redis.'])->assertOk();

        $e->refresh();
        $this->assertSame(['deciding', $lead->id], [$e->status, $e->to_droid_id]);
        $this->assertStringContainsString('Use Redis.', collect($e->history)->last()['note']);
    }

    public function test_the_portfolio_digest_and_unsolved_problems(): void
    {
        $ceo = $this->droid('CEO', false);
        $owner = $this->droid('Planner');
        $root = Run::create(['droid_id' => $ceo->id, 'kind' => 'brief', 'topic' => 'ceo:2026-11-29T10:00', 'status' => 'succeeded', 'summary' => '{"message": "Shop needs a re-plan."}', 'finished_at' => now()]);
        Run::create(['droid_id' => $owner->id, 'project_id' => $this->project->id, 'parent_run_id' => $root->id, 'depth' => 1, 'kind' => 'brief', 'topic' => "brief:{$root->id}", 'status' => 'succeeded', 'input' => 'Re-plan checkout.', 'summary' => '{"report": "Moved checkout first."}']);
        $problem = Problem::create(['project_id' => $this->project->id, 'kind' => 'failed', 'summary' => 'No database client anywhere.', 'signature' => 'x', 'status' => 'escalated']);

        $this->getJson('/factory/state')->assertOk()
            ->assertJsonPath('store.company.portfolio.0.project', 'shop')
            ->assertJsonPath('store.company.portfolio.0.progress', 1)
            ->assertJsonPath('store.company.portfolio.0.health', 'moving')
            ->assertJsonPath('store.company.digest.message', 'Shop needs a re-plan.')
            ->assertJsonPath('store.company.digest.briefs.0.report', 'Moved checkout first.')
            ->assertJsonPath('store.company.unsolved.0.summary', 'No database client anywhere.');

        $this->postJson("/factory/problems/{$problem->id}/dismiss")->assertOk()->assertJsonCount(0, 'store.company.unsolved');
    }
}
