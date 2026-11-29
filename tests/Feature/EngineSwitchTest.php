<?php

namespace Tests\Feature;

use App\Models\Activity;
use App\Models\Droid;
use App\Models\EngineModel;
use App\Models\Project;
use App\Models\Subscription;
use App\Models\SubscriptionSchedule;
use App\Models\User;
use App\Models\Worker;
use App\Runs\Orchestration;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** The person moves a droid between Claude and Codex (ChatGPT). */
class EngineSwitchTest extends TestCase
{
    use RefreshDatabase;

    private Project $project;

    protected function setUp(): void
    {
        parent::setUp();
        $this->actingAs(User::factory()->create());
        $this->project = Project::create(['slug' => 'droids', 'name' => 'Droids', 'repo' => 'vtalbot/droids', 'board' => 'Roadmap', 'color' => 'red']);
        Droid::create(['slug' => 'cl01', 'unit' => 'CL-01', 'name' => 'Atlas', 'provider' => 'claude', 'model' => 'Opus 5.5', 'role' => 'Planner', 'project_id' => $this->project->id]);
        Droid::create(['slug' => 'cx01', 'unit' => 'CX-01', 'name' => 'Vega', 'provider' => 'codex', 'model' => 'GPT-6-Sol', 'role' => 'Builder', 'project_id' => $this->project->id]);
    }

    public function test_a_droid_moves_to_codex_with_a_new_unit_and_keeps_its_slug(): void
    {
        $this->patchJson('/factory/droids/cl01', ['provider' => 'codex', 'model' => 'GPT-6.1-Terra'])->assertOk()
            ->assertJsonPath('store.droids.0.id', 'cl01');

        $d = Droid::where('slug', 'cl01')->first();
        $this->assertSame('codex', $d->provider);
        $this->assertSame('GPT-6.1-Terra', $d->model);
        $this->assertSame('CX-02', $d->unit);
        $this->assertSame($this->project->id, $d->project_id);
        $this->assertSame('switched to Codex on GPT-6.1-Terra, was CL-01', Activity::where('droid_id', $d->id)->latest('id')->value('text'));
        // The Orchestrator holds a model the person just picked.
        $this->assertTrue(Orchestration::modelJustChanged($d));
    }

    public function test_without_a_model_the_droid_takes_the_same_size_on_the_other_engine(): void
    {
        $this->patchJson('/factory/droids/cl01', ['provider' => 'codex'])->assertOk();
        $this->assertSame('GPT-6.2-Sol', Droid::where('slug', 'cl01')->value('model'));

        $this->patchJson('/factory/droids/cx01', ['provider' => 'claude'])->assertOk();
        $vega = Droid::where('slug', 'cx01')->first();
        $this->assertSame('Haiku 5.5', $vega->model);
        $this->assertSame('Sonnet 5.5', EngineModel::equivalent('codex', 'GPT-6.1-Sol', 'claude'));
        $this->assertSame('CL-01', $vega->unit); // Atlas left CL-01 free

        $this->assertSame('Haiku 5.5', EngineModel::equivalent('codex', 'GPT-6-Luna', 'claude'));
        $this->assertSame('GPT-6-Luna', EngineModel::equivalent('claude', 'Haiku 5.5', 'codex'));
    }

    public function test_the_model_must_belong_to_the_new_engine(): void
    {
        $this->patchJson('/factory/droids/cl01', ['provider' => 'codex', 'model' => 'Opus 5.5'])->assertJsonValidationErrors('model');
        $this->patchJson('/factory/droids/cl01', ['model' => 'GPT-6-Sol'])->assertJsonValidationErrors('model');
        $this->patchJson('/factory/droids/cl01', ['provider' => 'gemini'])->assertJsonValidationErrors('provider');
        $this->assertSame('claude', Droid::where('slug', 'cl01')->value('provider'));
    }

    public function test_a_queued_run_goes_to_the_new_engines_subscription(): void
    {
        Subscription::create(['slug' => 'chatgpt-pro', 'provider' => 'codex', 'name' => 'ChatGPT Pro', 'color' => 'blue', 'enabled' => true]);
        SubscriptionSchedule::create(['provider' => 'codex', 'grid' => array_fill(0, 7, array_fill(0, 24, 'chatgpt-pro'))]);
        $this->postJson('/factory/droids/cl01/ask', ['kind' => 'chat', 'project' => 'droids', 'text' => 'Hi'])->assertCreated();

        $this->patchJson('/factory/droids/cl01', ['provider' => 'codex', 'model' => 'GPT-6-Sol'])->assertOk();

        [, $token] = Worker::issue('MacBook');
        $this->withToken($token)->postJson('/api/worker/claim', ['subscriptions' => ['chatgpt-pro']])->assertOk()
            ->assertJsonPath('run.provider', 'codex')
            ->assertJsonPath('run.model', 'gpt-6-sol')
            ->assertJsonPath('run.subscription.slug', 'chatgpt-pro');
    }
}
