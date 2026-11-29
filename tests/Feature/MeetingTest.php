<?php

namespace Tests\Feature;

use App\Factory\Meetings;
use App\Factory\Skills;
use App\Models\Droid;
use App\Models\Meeting;
use App\Models\MemoryEntry;
use App\Models\Problem;
use App\Models\Project;
use App\Models\Run;
use App\Models\Skill;
use App\Models\Task;
use App\Models\ToolRequest;
use App\Models\User;
use App\Runs\Conversation;
use App\Runs\RunQueue;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Daily bottom-up meetings, the skills and tools they hand out, and the person's Tool requests list. */
class MeetingTest extends TestCase
{
    use RefreshDatabase;

    private Project $project;

    private Task $task;

    private int $n = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->project = Project::create(['slug' => 'shop', 'name' => 'Shop', 'repo' => 'vtalbot/shop', 'board' => 'Roadmap', 'color' => 'red']);
        $this->task = $this->project->tasks()->create(['number' => 4, 'title' => 'Add checkout', 'column' => 'progress', 'position' => 1]);
    }

    private function droid(string $role, ?Project $project = null, bool $global = false): Droid
    {
        $this->n++;

        return Droid::create([
            'slug' => "d{$this->n}", 'unit' => sprintf('CL-%02d', $this->n), 'name' => "Droid{$this->n}",
            'provider' => 'claude', 'model' => 'Sonnet 5.5', 'role' => $role, 'project_id' => $global ? null : ($project ?? $this->project)->id,
        ]);
    }

    private function failBuild(Droid $builder, string $error): Run
    {
        $run = Run::create(['droid_id' => $builder->id, 'task_id' => $this->task->id, 'kind' => 'build', 'status' => 'running', 'branch' => 'droids/4-checkout', 'started_at' => now()]);

        return app(RunQueue::class)->finish($run, ['status' => 'failed', 'error' => $error]);
    }

    private function hold(Run $run, array $data): void
    {
        $run->summary = json_encode($data);
        $run->status = 'succeeded';
        app(Conversation::class)->answer($run);
        $run->save();
    }

    public function test_a_failed_run_lands_with_the_managers_meeting_and_counts_up(): void
    {
        $builder = $this->droid('Builder');
        $lead = $this->droid('Tech Lead');

        $this->failBuild($builder, 'npm ci failed: missing lockfile');
        $this->failBuild($builder, 'npm ci failed: missing lockfile');

        $problem = Problem::sole();
        $this->assertSame([$lead->id, $builder->id, 'failed', 2, 'open'], [$problem->owner_id, $problem->droid_id, $problem->kind, $problem->occurrences, $problem->status]);

        $cancelled = Run::create(['droid_id' => $builder->id, 'task_id' => $this->task->id, 'kind' => 'build', 'status' => 'running', 'branch' => 'x']);
        app(RunQueue::class)->finish($cancelled, ['status' => 'failed', 'error' => 'Cancelled from Droids.']);
        $this->assertSame(1, Problem::count(), 'a cancelled run is not a problem');
    }

    public function test_nobody_above_means_no_meeting(): void
    {
        $builder = $this->droid('Builder');
        $this->failBuild($builder, 'tests failed');

        $this->assertSame(0, Problem::count());
        $this->assertSame(0, app(Meetings::class)->tick());
    }

    public function test_meetings_run_bottom_up_once_a_day(): void
    {
        $builder = $this->droid('Builder');
        $lead = $this->droid('Tech Lead');
        $owner = $this->droid('Planner');
        app(Meetings::class)->report($builder, $this->project, 'failed', 'Tests time out on CI');
        app(Meetings::class)->report($lead, $this->project, 'escalation', 'Two cards need the same migration');

        $this->assertSame(1, app(Meetings::class)->tick(), 'the Lead meets first');
        $meeting = Meeting::sole();
        $this->assertSame($lead->id, $meeting->droid_id);
        $run = Run::where('kind', 'meeting')->sole();
        $this->assertSame("meeting:{$meeting->id}", $run->topic);
        $context = implode("\n", app(Meetings::class)->context($run));
        $this->assertStringContainsString('Tests time out on CI', $context);
        $this->assertStringContainsString("{$builder->unit} {$builder->name}: Builder", $context);
        $this->assertStringNotContainsString('same migration', $context, 'the Product Owner\'s problem is not on the Lead\'s agenda');

        $this->assertSame(0, app(Meetings::class)->tick(), 'the Product Owner waits for the Lead');

        $this->hold($run, ['message' => 'Short one.', 'fixes' => [['problem' => Problem::where('owner_id', $lead->id)->value('id'), 'fix' => 'rule', 'cause' => 'No timeout set', 'rule' => 'Set a test timeout of 60 seconds.']]]);
        $this->assertSame('held', $meeting->fresh()->status);
        $this->assertStringContainsString(Meetings::RULES_HEADER."\n- Set a test timeout of 60 seconds.", (string) $builder->fresh()->instructions);

        $this->assertSame(1, app(Meetings::class)->tick());
        $this->assertSame($owner->id, Meeting::latest('id')->value('droid_id'));
        $this->assertSame(0, app(Meetings::class)->tick(), 'once a day');
    }

    public function test_a_meeting_hands_out_skills_tools_and_lessons_and_escalates_the_rest(): void
    {
        $builder = $this->droid('Builder');
        $lead = $this->droid('Tech Lead');
        $owner = $this->droid('Planner');
        $meetings = app(Meetings::class);
        $p = fn (string $s) => $meetings->report($builder, $this->project, 'failed', $s)->id;
        $ids = [$p('Did not know how to run the e2e suite'), $p('Could not read the Stripe docs'), $p('Needs a database client'), $p('Forgot the changelog again'), $p('Needs a product call on refunds')];

        $meetings->tick();
        $run = Run::where('kind', 'meeting')->sole();
        $this->hold($run, ['message' => 'Done.', 'fixes' => [
            ['problem' => $ids[0], 'fix' => 'skill', 'cause' => 'No know-how', 'skill' => ['name' => 'Run e2e', 'description' => 'How to run the e2e suite', 'body' => "1. npm run e2e\n2. Read the report"]],
            ['problem' => $ids[1], 'fix' => 'tool', 'tool' => 'web-fetch'],
            ['problem' => $ids[2], 'fix' => 'tool', 'tool' => 'psql', 'cause' => 'Needs to inspect rows'],
            ['problem' => $ids[3], 'fix' => 'memory', 'lesson' => 'Every PR adds a changelog line.', 'scope' => 'project'],
            ['problem' => $ids[4], 'fix' => 'escalate', 'why' => 'Refund policy is a product call'],
            ['problem' => 999, 'fix' => 'dismiss'],
        ]]);

        $skill = Skill::sole();
        $this->assertSame(['run-e2e', 'droid', $builder->id, $lead->id], [$skill->name, $skill->scope, $skill->droid_id, $skill->author_id]);
        $this->assertSame(['web-fetch'], $builder->fresh()->tools);
        $request = ToolRequest::sole();
        $this->assertSame(['psql', $builder->id, $lead->id, 'open'], [$request->tool, $request->droid_id, $request->requested_by_id, $request->status]);
        $lesson = MemoryEntry::sole();
        $this->assertSame(['project', 0, $this->project->id], [$lesson->scope, $lesson->level, $lesson->project_id]);
        $this->assertSame(4, Problem::where('status', 'fixed')->count());
        $up = Problem::find($ids[4]);
        $this->assertSame([$owner->id, 'open', null], [$up->owner_id, $up->status, $up->meeting_id]);

        // The builder's runs now carry the skill and the tool.
        $files = app(Skills::class)->files($builder->fresh(), $this->project);
        $this->assertSame(['droids-find-skill', 'droids-run-e2e'], array_column($files, 'name'));
        $this->assertStringContainsString("name: droids-run-e2e\ndescription: \"How to run the e2e suite\"", $files[1]['content']);
        $this->assertSame(['WebFetch'], Skills::allowedTools($builder->fresh()));
        $this->assertStringContainsString('droids-run-e2e: How to run the e2e suite', implode("\n", app(Skills::class)->promptLines($builder->fresh(), $this->project)));

        // The escalated problem is on the Product Owner's agenda the same day.
        $this->assertSame(1, $meetings->tick());
        $this->assertStringContainsString('product call on refunds', implode("\n", $meetings->context(Run::where('droid_id', $owner->id)->sole())));
    }

    public function test_a_problem_that_comes_back_after_its_fix_skips_a_level(): void
    {
        $builder = $this->droid('Builder');
        $lead = $this->droid('Tech Lead');
        $owner = $this->droid('Planner');
        $meetings = app(Meetings::class);
        $first = $meetings->report($builder, $this->project, 'failed', 'Lint fails on import order');
        $first->update(['status' => 'fixed', 'fixed_at' => now(), 'fix' => ['type' => 'rule', 'detail' => 'Sort imports', 'by' => $lead->unit]]);

        $again = $meetings->report($builder, $this->project, 'failed', 'Lint fails on import order');

        $this->assertNotSame($first->id, $again->id);
        $this->assertSame(['recurring', $owner->id, $first->id], [$again->kind, $again->owner_id, $again->recurs_id]);
        $this->assertStringContainsString('came back after', $again->summary);
    }

    public function test_a_droid_asks_for_a_skill_from_the_library(): void
    {
        $other = Project::create(['slug' => 'blog', 'name' => 'Blog', 'repo' => 'vtalbot/blog', 'board' => 'Roadmap', 'color' => 'blue']);
        $builder = $this->droid('Builder');
        $lead = $this->droid('Tech Lead');
        $elsewhere = $this->droid('Builder', $other);
        Skill::create(['name' => 'stripe-webhooks', 'description' => 'Handle Stripe webhooks', 'body' => '...', 'scope' => 'department', 'department' => 'engineering']);
        Skill::create(['name' => 'blog-theme', 'description' => 'The blog theme', 'body' => '...', 'scope' => 'droid', 'droid_id' => $elsewhere->id, 'project_id' => $other->id]);

        $finder = app(Skills::class)->files($builder, $this->project)[0]['content'];
        $this->assertStringContainsString('web-search: Search the web', $finder);
        $this->assertStringNotContainsString('blog-theme', $finder, 'another project\'s skills never show');
        $this->assertSame(['droids-find-skill', 'droids-stripe-webhooks'], array_column(app(Skills::class)->files($builder, $this->project), 'name'), 'department skills reach every project');

        $run = Run::create(['droid_id' => $builder->id, 'project_id' => $this->project->id, 'kind' => 'chat', 'topic' => 'discuss:shop', 'status' => 'running', 'input' => 'hi']);
        app(RunQueue::class)->finish($run, ['status' => 'succeeded', 'summary' => "{\"message\": \"Done.\"}\n```request\n{\"skill\": \"e2e-testing\", \"tool\": \"web-search\", \"why\": \"To check the Playwright docs\"}\n```"]);

        $problem = Problem::sole();
        $this->assertSame(['request', $lead->id], [$problem->kind, $problem->owner_id]);
        $this->assertStringContainsString('the skill "e2e-testing" and the tool "web-search": To check the Playwright docs', $problem->summary);
    }

    public function test_skills_for_every_project_never_name_one(): void
    {
        $director = $this->droid('Director', global: true);
        $skills = app(Skills::class);

        $this->assertNull($skills->write($director, 'department', ['name' => 'deploy', 'description' => 'Deploy Shop', 'body' => 'Run the Shop deploy script.']));
        $this->assertNotNull($skills->write($director, 'department', ['name' => 'deploy', 'description' => 'Deploy safely', 'body' => 'Check the release notes first.']));
        $this->assertNull(Skill::sole()->project_id);
    }

    public function test_the_person_grants_or_dismisses_tool_requests(): void
    {
        $this->actingAs(User::factory()->create());
        $builder = $this->droid('Builder');
        $lead = $this->droid('Tech Lead');
        $request = app(Skills::class)->requestTool($lead, $builder, 'psql', 'Inspect rows');
        $other = app(Skills::class)->requestTool($lead, $builder, 'docker', 'Run services');

        $this->getJson('/factory/state')->assertOk();
        $this->postJson("/factory/tool-requests/{$request->id}/grant", ['grant' => 'rm -rf /'])->assertStatus(422);
        $this->postJson("/factory/tool-requests/{$request->id}/grant", ['grant' => 'Bash(psql:*)'])->assertOk()
            ->assertJsonPath('store.toolRequests.1.status', 'granted');
        $this->assertSame(['Bash(psql:*)'], $builder->fresh()->tools);
        $this->assertSame(['Bash(psql:*)'], Skills::allowedTools($builder->fresh()));

        $this->postJson("/factory/tool-requests/{$other->id}/dismiss")->assertOk();
        $this->assertSame('dismissed', $other->fresh()->status);
    }
}
