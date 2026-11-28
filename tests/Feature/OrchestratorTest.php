<?php

namespace Tests\Feature;

use App\Models\Activity;
use App\Models\ChatMessage;
use App\Models\Droid;
use App\Models\GithubApp;
use App\Models\GithubInstallation;
use App\Models\Project;
use App\Models\Run;
use App\Models\Subscription;
use App\Models\SubscriptionSchedule;
use App\Models\Task;
use App\Models\Worker;
use App\Runs\Conversation;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/** The Orchestrator: when it looks, and the moves it is allowed to make. */
class OrchestratorTest extends TestCase
{
    use RefreshDatabase;

    private static ?string $pem = null;

    private Project $project;

    private Task $task;

    private Droid $builder;

    private Droid $orchestrator;

    private string $token;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        if (self::$pem === null) {
            $key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
            openssl_pkey_export($key, $pem);
            self::$pem = $pem;
        }
        GithubApp::create(['app_id' => 1, 'slug' => 'droids', 'name' => 'Droids', 'html_url' => 'https://github.com/apps/droids', 'client_id' => 'Iv1.x', 'private_key' => self::$pem, 'webhook_secret' => 'hook']);
        $installation = GithubInstallation::create(['installation_id' => 42, 'account_login' => 'vtalbot']);
        $this->project = Project::create(['slug' => 'droids', 'name' => 'Droids', 'repo' => 'vtalbot/droids', 'board' => 'Roadmap', 'color' => 'red', 'github_installation_id' => $installation->id]);
        $this->task = $this->project->tasks()->create(['number' => 7, 'title' => 'Add dark mode', 'column' => 'progress', 'position' => 1]);
        $this->builder = Droid::create(['slug' => 'cog', 'unit' => 'CX-01', 'name' => 'Cog', 'provider' => 'codex', 'model' => 'GPT-6.2-Sol', 'role' => 'Builder', 'project_id' => $this->project->id, 'status' => 'needs', 'task_id' => $this->task->id, 'step' => 'Finished without changes: should dark mode follow the system setting?']);
        $this->task->update(['builder_id' => $this->builder->id]);
        $this->orchestrator = Droid::create(['slug' => 'conductor', 'unit' => 'CL-09', 'name' => 'Baton', 'provider' => 'claude', 'model' => 'Sonnet 5.5', 'role' => 'Orchestrator', 'project_id' => $this->project->id]);
        Subscription::create(['slug' => 'claude-max', 'provider' => 'claude', 'name' => 'Claude Max', 'color' => 'red', 'enabled' => true]);
        SubscriptionSchedule::create(['provider' => 'claude', 'grid' => array_fill(0, 7, array_fill(0, 24, 'claude-max'))]);
        [, $this->token] = Worker::issue('MacBook');
    }

    public function test_it_looks_when_a_builder_stops_but_not_twice_at_the_same_board(): void
    {
        $this->artisan('droids:autopilot')->assertSuccessful();
        $look = Run::where('kind', 'orchestrate')->sole();
        $this->assertSame(['orchestrate:droids', 'CX-01 Cog stopped on #7 without changes.'], [$look->topic, $look->input]);

        // Not while it runs, and not again within ten minutes.
        $this->artisan('droids:autopilot')->assertSuccessful();
        $look->update(['status' => 'succeeded']);
        $this->artisan('droids:autopilot')->assertSuccessful();
        $this->assertSame(1, Run::where('kind', 'orchestrate')->count());

        // Later, the same board is not looked at again; a changed one is.
        $this->travel(11)->minutes();
        $this->artisan('droids:autopilot')->assertSuccessful();
        $this->assertSame(1, Run::where('kind', 'orchestrate')->count());

        $this->builder->update(['status' => 'idle', 'task_id' => null]);
        $other = $this->project->tasks()->create(['number' => 8, 'title' => 'Fix login', 'column' => 'progress', 'position' => 2, 'blocked_by' => [7]]);
        $this->builder->update(['status' => 'working', 'task_id' => $other->id]);
        $other->update(['builder_id' => $this->builder->id]);
        $this->artisan('droids:autopilot')->assertSuccessful();
        $this->assertSame('CX-01 Cog holds #8, which waits on #7.', Run::where('kind', 'orchestrate')->latest('id')->value('input'));
    }

    public function test_a_board_that_needs_nothing_is_left_alone(): void
    {
        $this->builder->update(['status' => 'working', 'step' => '']);
        $this->artisan('droids:autopilot')->assertSuccessful();

        $this->assertSame(0, Run::where('kind', 'orchestrate')->count());
    }

    public function test_it_routes_the_question_resizes_models_and_teaches_rules(): void
    {
        $planner = Droid::create(['slug' => 'mira', 'unit' => 'CL-04', 'name' => 'Mira', 'provider' => 'claude', 'model' => 'Opus 5.5', 'role' => 'Planner', 'project_id' => $this->project->id]);
        $docs = Droid::create(['slug' => 'quill', 'unit' => 'CL-05', 'name' => 'Quill', 'provider' => 'claude', 'model' => 'Opus 5.5', 'role' => 'Docs', 'project_id' => $this->project->id]);
        $docsCard = $this->project->tasks()->create(['number' => 3, 'title' => 'Document the API', 'column' => 'done', 'position' => 3, 'labels' => ['docs']]);
        Run::create(['droid_id' => $docs->id, 'task_id' => $docsCard->id, 'kind' => 'build', 'status' => 'succeeded', 'model' => 'opus', 'started_at' => now()->subMinutes(5), 'finished_at' => now()]);
        $this->artisan('droids:autopilot')->assertSuccessful();

        Http::fake(['api.github.com/app/installations/42/access_tokens' => Http::response(['token' => 'ghs_fresh'], 201), 'api.github.com/*' => Http::response([])]);
        $job = $this->withToken($this->token)->postJson('/api/worker/claim', ['subscriptions' => ['claude-max']])->assertOk()->json('run');
        $this->assertSame('orchestrate', $job['kind']);
        $this->assertStringContainsString('CX-01 Cog: Builder on codex GPT-6.2-Sol, needs on #7 (it said: Finished without changes: should dark mode follow the system setting?)', $job['prompt']);
        $this->assertStringContainsString('#3 [docs] build succeeded in 5 min on opus', $job['prompt']);
        $this->assertStringContainsString('claude: Opus 5.5, Sonnet 5.5, Haiku 5.5', $job['prompt']);

        $summary = json_encode([
            'message' => 'Cog asked a product question, so Mira answers it. Quill moves to Haiku for docs.',
            'ask' => [['number' => 7, 'to' => 'CL-04', 'question' => 'Should dark mode follow the system setting?']],
            'models' => [
                ['droid' => 'CL-05', 'model' => 'Haiku 5.5', 'why' => 'docs pass quickly'],
                ['droid' => 'CX-01', 'model' => 'Claude 9000'],
            ],
            'skills' => [['droid' => 'CX-01 Cog', 'rule' => 'Ask in the issue before guessing product behaviour.']],
        ]);
        $this->withToken($this->token)->postJson("/api/worker/runs/{$job['id']}/finish", ['status' => 'succeeded', 'summary' => $summary])->assertOk();

        $answer = Run::where('kind', 'answer')->sole();
        $this->assertSame([$planner->id, 'answer:droids:7', 'Should dark mode follow the system setting?'], [$answer->droid_id, $answer->topic, $answer->input]);
        $this->assertSame('Planner', $this->task->fresh()->question_for);
        $this->assertSame('Haiku 5.5', $docs->fresh()->model);
        $this->assertSame('GPT-6.2-Sol', $this->builder->fresh()->model);
        $this->assertSame("Rules from the Orchestrator:\n- Ask in the issue before guessing product behaviour.", $this->builder->fresh()->instructions);

        $said = ChatMessage::where('topic', 'discuss:droids')->latest('id')->first()->payload['text'];
        $this->assertStringContainsString("What I changed:\n- Asked CL-04 Mira about #7", $said);
        $this->assertStringContainsString('- Moved CL-05 Quill from Opus 5.5 to Haiku 5.5: docs pass quickly', $said);
        $this->assertStringNotContainsString('Claude 9000', $said);
    }

    public function test_it_hands_a_stuck_card_to_another_builder_but_not_a_blocked_card(): void
    {
        $bolt = Droid::create(['slug' => 'bolt', 'unit' => 'CL-02', 'name' => 'Bolt', 'provider' => 'claude', 'model' => 'Sonnet 5.5', 'role' => 'Builder', 'project_id' => $this->project->id]);
        $reviewer = Droid::create(['slug' => 'lens', 'unit' => 'CL-03', 'name' => 'Lens', 'provider' => 'claude', 'model' => 'Opus 5.5', 'role' => 'Reviewer', 'project_id' => $this->project->id]);
        $this->project->tasks()->create(['number' => 9, 'title' => 'Theme picker', 'column' => 'ready', 'position' => 4, 'blocked_by' => [7]]);
        $run = Run::create(['droid_id' => $this->orchestrator->id, 'project_id' => $this->project->id, 'kind' => 'orchestrate', 'topic' => 'orchestrate:droids', 'status' => 'running', 'summary' => json_encode([
            'message' => 'Bolt takes over #7.',
            'unassign' => [['droid' => 'CX-01', 'why' => 'it stopped on a question Bolt can settle']],
            'assign' => [
                ['number' => 7, 'droid' => 'CL-02', 'as' => 'builder'],
                ['number' => 9, 'droid' => 'CX-01', 'as' => 'builder'],
                ['number' => 7, 'droid' => 'CL-03', 'as' => 'reviewer'],
                ['number' => 7, 'droid' => 'CL-09', 'as' => 'builder'],
            ],
        ])]);

        app(Conversation::class)->answer($run);

        $task = $this->task->fresh();
        $this->assertSame([$bolt->id, $reviewer->id, 'progress'], [$task->builder_id, $task->reviewer_id, $task->column]);
        $this->assertSame(['idle', null], [$this->builder->fresh()->status, $this->builder->fresh()->task_id]);
        $this->assertSame(['working', $task->id], [$bolt->fresh()->status, $bolt->fresh()->task_id]);
        $this->assertNull($this->project->tasks()->where('number', 9)->value('builder_id'));
        $this->assertSame(1, Run::where('kind', 'build')->where('droid_id', $bolt->id)->count());
    }

    public function test_a_model_that_just_changed_is_kept(): void
    {
        Activity::create(['droid_id' => $this->builder->id, 'text' => 'switched to GPT-6.2-Sol, by Wrench']);
        $run = Run::create(['droid_id' => $this->orchestrator->id, 'project_id' => $this->project->id, 'kind' => 'orchestrate', 'topic' => 'orchestrate:droids', 'status' => 'running', 'summary' => json_encode([
            'message' => 'Cog goes lighter.',
            'models' => [['droid' => 'CX-01', 'model' => 'GPT-6-Luna']],
        ])]);

        app(Conversation::class)->answer($run);

        $this->assertSame('GPT-6.2-Sol', $this->builder->fresh()->model);
        $this->assertSame('Cog goes lighter.', ChatMessage::latest('id')->first()->payload['text']);
    }
}
