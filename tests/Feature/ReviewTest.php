<?php

namespace Tests\Feature;

use App\Factory\Autopilot;
use App\GitHub\RepositorySync;
use App\Models\Activity;
use App\Models\Droid;
use App\Models\Escalation;
use App\Models\GithubApp;
use App\Models\GithubInstallation;
use App\Models\Project;
use App\Models\PullRequest;
use App\Models\Run;
use App\Models\Subscription;
use App\Models\SubscriptionSchedule;
use App\Models\Task;
use App\Models\User;
use App\Models\Worker;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/** Reviewer droids: review the pull request on a worker, post the verdict, and loop fixes back to the builder. */
class ReviewTest extends TestCase
{
    use RefreshDatabase;

    private static ?string $pem = null;

    private Project $project;

    private Task $task;

    private Droid $builder;

    private Droid $reviewer;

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
        GithubApp::create([
            'app_id' => 1, 'slug' => 'droids', 'name' => 'Droids', 'html_url' => 'https://github.com/apps/droids',
            'client_id' => 'Iv1.x', 'private_key' => self::$pem, 'webhook_secret' => 'hook',
        ]);
        $installation = GithubInstallation::create(['installation_id' => 42, 'account_login' => 'vtalbot']);
        $this->project = Project::create([
            'slug' => 'droids', 'name' => 'Droids', 'repo' => 'vtalbot/droids', 'board' => 'Roadmap', 'color' => 'red',
            'github_installation_id' => $installation->id,
        ]);
        $this->task = $this->project->tasks()->create(['number' => 7, 'title' => 'Add dark mode toggle', 'column' => 'progress', 'position' => 1]);
        $this->builder = Droid::create(['slug' => 'cog', 'unit' => 'CL-01', 'name' => 'Cog', 'provider' => 'claude', 'model' => 'Sonnet 5.5', 'role' => 'Builder']);
        $this->reviewer = Droid::create(['slug' => 'rook', 'unit' => 'CL-02', 'name' => 'Rook', 'provider' => 'claude', 'model' => 'Opus 5.5', 'role' => 'Reviewer']);
        $this->task->update(['builder_id' => $this->builder->id]);

        Subscription::create(['slug' => 'claude-max', 'provider' => 'claude', 'name' => 'Claude Max', 'color' => 'red', 'enabled' => true]);
        SubscriptionSchedule::create(['provider' => 'claude', 'grid' => array_fill(0, 7, array_fill(0, 24, 'claude-max'))]);
        [, $this->token] = Worker::issue('MacBook');
        $this->actingAs(User::factory()->create());
    }

    private function openPr(): PullRequest
    {
        $this->task->update(['column' => 'review']);

        return PullRequest::create(['task_id' => $this->task->id, 'number' => 12, 'title' => 'Add dark mode toggle', 'branch' => 'droids/7-add-dark-mode-toggle', 'state' => 'open',
            'checks' => [['name' => 'tests', 'state' => 'failure']]]);
    }

    private function assignReviewer(): void
    {
        $this->postJson('/factory/projects/droids/tasks/7/assign', ['droid' => 'rook', 'as' => 'reviewer'])->assertOk();
    }

    /** @return array<string, mixed> */
    private function claim(array $extra = []): array
    {
        Http::fake([
            'api.github.com/app/installations/42/access_tokens' => Http::response(['token' => 'ghs_fresh'], 201),
            'api.github.com/repos/vtalbot/droids/issues/7' => Http::response(['body' => 'The toggle goes in the header.']),
            ...$extra,
        ]);

        return (array) $this->withToken($this->token)->postJson('/api/worker/claim', ['subscriptions' => ['claude-max']])->assertOk()->json('run');
    }

    private function finish(int $id, array $result): void
    {
        $this->withToken($this->token)->postJson("/api/worker/runs/{$id}/finish", $result)->assertOk();
    }

    private function review(string $verdict, array $comments = []): string
    {
        return json_encode(['verdict' => $verdict, 'summary' => 'The toggle works.', 'comments' => $comments]);
    }

    public function test_a_reviewer_waits_for_the_pull_request(): void
    {
        $this->assignReviewer();

        $this->assertSame(0, Run::count());
        $this->assertSame([$this->reviewer->id, 'idle'], [$this->task->fresh()->reviewer_id, $this->reviewer->fresh()->status], 'free to review other cards meanwhile');

        // A reviewer held on the card the old way is let go.
        $this->project->update(['auto_build' => true]);
        $this->reviewer->update(['status' => 'working', 'task_id' => $this->task->id, 'project_id' => $this->project->id, 'step' => "Waiting for #7's pull request"]);
        $this->artisan('droids:autopilot')->assertSuccessful();
        $this->assertSame(['idle', null], [$this->reviewer->fresh()->status, $this->reviewer->fresh()->task_id]);
    }

    public function test_assigning_a_reviewer_to_an_open_pull_request_queues_a_review(): void
    {
        $this->openPr();
        $this->assignReviewer();

        $run = Run::sole();
        $this->assertSame(['review', 'droids/7-add-dark-mode-toggle', 12], [$run->kind, $run->branch, $run->pr_number]);
        $this->assertSame('Queued: review PR #12', $this->reviewer->fresh()->step);

        $job = $this->claim();
        $this->assertSame('review', $job['kind']);
        $this->assertSame('droids/7-add-dark-mode-toggle', $job['branch']);
        $this->assertNull($job['commit_message']);
        $this->assertStringContainsString('git diff origin/HEAD...HEAD', $job['prompt']);
        $this->assertStringContainsString('failing on the pull request: tests', $job['prompt']);
    }

    public function test_a_builder_opening_a_pull_request_hands_it_to_the_reviewer(): void
    {
        $this->task->update(['reviewer_id' => $this->reviewer->id]);
        $build = Run::create(['droid_id' => $this->builder->id, 'task_id' => $this->task->id, 'kind' => 'build', 'status' => 'queued', 'branch' => 'droids/7-add-dark-mode-toggle']);
        $pull = [
            'id' => 9012, 'number' => 12, 'title' => 'Add dark mode toggle', 'state' => 'open', 'draft' => false, 'merged_at' => null,
            'body' => 'Closes #7', 'head' => ['ref' => 'droids/7-add-dark-mode-toggle', 'sha' => 'abc'], 'html_url' => 'https://github.com/vtalbot/droids/pull/12',
            'additions' => 20, 'deletions' => 1, 'commits' => 1, 'changed_files' => 2,
        ];
        $this->claim([
            'api.github.com/repos/vtalbot/droids/pulls/12/reviews*' => Http::response([]),
            'api.github.com/repos/vtalbot/droids/pulls/12' => Http::response($pull),
            'api.github.com/repos/vtalbot/droids/pulls' => Http::response($pull, 201),
            'api.github.com/repos/vtalbot/droids/commits/*' => Http::response(['check_runs' => []]),
            'api.github.com/repos/vtalbot/droids/git/ref/heads/develop' => Http::response(['object' => ['sha' => 'dev1']]),
            'api.github.com/repos/vtalbot/droids' => Http::response(['default_branch' => 'main']),
        ]);

        $this->finish($build->id, ['status' => 'succeeded', 'pushed' => true, 'summary' => 'Done.']);

        $review = Run::where('kind', 'review')->sole();
        $this->assertSame([$this->reviewer->id, 12, 'queued'], [$review->droid_id, $review->pr_number, $review->status]);
        $this->assertSame('idle', $this->builder->fresh()->status);
        $this->assertSame('working', $this->reviewer->fresh()->status);
    }

    public function test_an_approval_is_posted_as_a_comment_and_kept_as_the_verdict(): void
    {
        $this->openPr();
        $this->assignReviewer();
        $job = $this->claim(['api.github.com/repos/vtalbot/droids/pulls/12/reviews' => Http::response(['id' => 1])]);

        $this->finish($job['id'], ['status' => 'succeeded', 'summary' => $this->review('approve', [['path' => './src/theme.ts', 'line' => 4, 'body' => 'Nice.']])]);

        Http::assertSent(fn (Request $r) => $r->method() === 'POST' && str_ends_with($r->url(), '/pulls/12/reviews')
            && $r['event'] === 'COMMENT' && str_contains($r['body'], '**CL-02 Rook** (reviewer droid): Looks good to merge.')
            && $r['comments'] === [['path' => 'src/theme.ts', 'line' => 4, 'body' => 'Nice.', 'side' => 'RIGHT']]);
        $pr = PullRequest::sole();
        $this->assertSame('approved', $pr->state);
        $this->assertSame([['by' => 'CL-02', 'state' => 'approved', 'droid' => true]], $pr->reviews);
        $this->assertSame('idle', $this->reviewer->fresh()->status);
        $this->assertSame(0, Run::where('kind', 'fix')->count());
    }

    public function test_requested_changes_go_back_to_the_builder_and_come_back_for_review(): void
    {
        $this->openPr();
        $this->assignReviewer();
        $job = $this->claim(['api.github.com/repos/vtalbot/droids/pulls/12/reviews' => Http::response(['id' => 1])]);
        $this->finish($job['id'], ['status' => 'succeeded', 'summary' => $this->review('changes', [['path' => 'src/theme.ts', 'line' => 9, 'body' => 'Persist the choice.']])]);

        $this->assertSame('changes', PullRequest::sole()->state);
        $fix = Run::where('kind', 'fix')->sole();
        $this->assertSame([$this->builder->id, 'droids/7-add-dark-mode-toggle', 12], [$fix->droid_id, $fix->branch, $fix->pr_number]);
        $this->assertStringContainsString('- src/theme.ts:9: Persist the choice.', (string) $fix->input);
        $this->assertSame('working', $this->builder->fresh()->status);
        $this->assertTrue(Activity::where('text', 'Asked for changes on PR #12, sent back to Cog')->exists());

        $job = $this->claim();
        $this->assertSame('fix', $job['kind']);
        $this->assertSame('fix: address review on #7', $job['commit_message']);
        $this->assertStringContainsString('Persist the choice.', $job['prompt']);
        $this->assertStringContainsString('already holds the earlier work', $job['prompt']);

        $this->finish($job['id'], ['status' => 'succeeded', 'pushed' => true, 'summary' => 'Persisted it.']);

        Http::assertNotSent(fn (Request $r) => $r->method() === 'POST' && str_ends_with($r->url(), '/pulls'));
        $this->assertSame('queued', Run::where('kind', 'review')->latest('id')->value('status'), 'the fix goes back to the reviewer');
        $this->assertSame(2, Run::where('kind', 'review')->count());
    }

    public function test_after_two_rounds_of_fixes_the_call_goes_up_the_hierarchy(): void
    {
        $this->openPr();
        Run::create(['droid_id' => $this->builder->id, 'task_id' => $this->task->id, 'kind' => 'fix', 'status' => 'succeeded']);
        Run::create(['droid_id' => $this->builder->id, 'task_id' => $this->task->id, 'kind' => 'fix', 'status' => 'succeeded']);
        $this->assignReviewer();
        $job = $this->claim(['api.github.com/repos/vtalbot/droids/pulls/12/reviews' => Http::response(['id' => 1])]);

        $this->finish($job['id'], ['status' => 'succeeded', 'summary' => $this->review('changes')]);

        $this->assertSame(2, Run::where('kind', 'fix')->count());
        $this->assertTrue(Activity::where('text', 'Asked for changes on PR #12 for #7 again, and handed the call up')->exists());
        $escalation = Escalation::sole();
        $this->assertSame(['review', $this->task->id], [$escalation->kind, $escalation->task_id]);
        $this->assertStringContainsString('after 2 rounds of fixes', $escalation->problem);
    }

    public function test_a_busy_builder_keeps_its_card_and_gets_the_fix_once_free(): void
    {
        $this->project->update(['auto_build' => true]);
        $other = $this->project->tasks()->create(['number' => 8, 'title' => 'Other card', 'column' => 'progress', 'position' => 2, 'builder_id' => $this->builder->id]);
        $build = Run::create(['droid_id' => $this->builder->id, 'task_id' => $other->id, 'project_id' => $this->project->id, 'kind' => 'build', 'status' => 'running', 'heartbeat_at' => now()]);
        $this->builder->update(['status' => 'working', 'task_id' => $other->id]);
        $this->openPr();
        $this->assignReviewer();
        $job = $this->claim(['api.github.com/repos/vtalbot/droids/pulls/12/reviews' => Http::response(['id' => 1])]);
        $this->finish($job['id'], ['status' => 'succeeded', 'summary' => $this->review('changes', [['path' => 'src/theme.ts', 'line' => 9, 'body' => 'Persist the choice.']])]);

        $this->assertSame('running', $build->fresh()->status, 'the build on #8 goes on');
        $this->assertSame($other->id, $this->builder->fresh()->task_id);
        $this->assertSame(0, Run::where('kind', 'fix')->count());
        $this->assertTrue(Activity::where('text', 'Asked for changes on PR #12, for Cog once it is free')->exists());

        $build->update(['status' => 'succeeded']);
        $this->builder->update(['status' => 'idle', 'task_id' => null]);
        $this->artisan('droids:autopilot')->assertSuccessful();
        $fix = Run::where('kind', 'fix')->sole();
        $this->assertSame([$this->builder->id, 12], [$fix->droid_id, $fix->pr_number]);
        $this->assertStringContainsString('- src/theme.ts:9: Persist the choice.', (string) $fix->input);

        // Pushed: the reviewer looks again.
        $this->assertSame('progress', $this->task->fresh()->column, 'back with the builder while it fixes');
        $fix->update(['status' => 'succeeded']);
        Droid::query()->update(['status' => 'idle', 'task_id' => null]);
        $this->artisan('droids:autopilot')->assertSuccessful();
        $this->assertSame(2, Run::where('kind', 'review')->count());
        $this->assertSame('queued', Run::where('kind', 'review')->latest('id')->value('status'));
        $this->assertSame('review', $this->task->fresh()->column);
        $this->assertCount(3, $this->getJson('/factory/state')->json('store.runs')['droids:7']['history'], 'review, fix, review');
    }

    public function test_the_person_can_send_one_more_round_of_fixes(): void
    {
        $this->openPr()->update(['state' => 'changes']);
        Run::create(['droid_id' => $this->builder->id, 'task_id' => $this->task->id, 'kind' => 'fix', 'status' => 'succeeded']);
        Run::create(['droid_id' => $this->builder->id, 'task_id' => $this->task->id, 'kind' => 'fix', 'status' => 'succeeded']);
        Run::create(['droid_id' => $this->reviewer->id, 'task_id' => $this->task->id, 'kind' => 'review', 'status' => 'succeeded', 'summary' => $this->review('changes')]);

        $this->postJson('/factory/projects/droids/tasks/7/fix')->assertOk()->assertJsonPath('message', 'Cog will address the review on PR #12.');
        $this->assertSame(3, Run::where('kind', 'fix')->count());
        $this->assertSame('The toggle works.', Run::where('kind', 'fix')->latest('id')->value('input'));
        $this->postJson('/factory/projects/droids/tasks/7/fix')->assertStatus(422);
    }

    public function test_the_autopilot_merges_approved_pull_requests_with_passing_checks(): void
    {
        $pr = $this->openPr();
        $pr->update(['state' => 'approved', 'head_sha' => 'abc', 'checks' => [['name' => 'tests', 'state' => 'running']]]);
        $this->project->update(['auto_merge' => true]);
        Http::fake([
            'api.github.com/app/installations/42/access_tokens' => Http::response(['token' => 'ghs_fresh'], 201),
            'api.github.com/repos/vtalbot/droids/pulls/12/merge' => Http::response(['merged' => true]),
            'api.github.com/repos/vtalbot/droids/pulls/12' => Http::response(['id' => 99, 'number' => 12, 'title' => 'Add dark mode toggle', 'state' => 'closed', 'merged' => true, 'draft' => false, 'head' => ['ref' => 'droids/7-add-dark-mode-toggle', 'sha' => 'abc'], 'html_url' => 'https://github.com/vtalbot/droids/pull/12', 'body' => 'Closes #7']),
            'api.github.com/repos/vtalbot/droids/pulls/12/reviews*' => Http::response([]),
            'api.github.com/repos/vtalbot/droids/commits/abc/check-runs*' => Http::response(['check_runs' => []]),
        ]);

        $this->artisan('droids:autopilot')->assertSuccessful();
        Http::assertNotSent(fn (Request $r) => str_ends_with($r->url(), '/merge'));

        $pr->update(['checks' => [['name' => 'tests', 'state' => 'pass']]]);
        $this->task->update(['blocked_by' => [8]]);
        $this->project->tasks()->create(['number' => 8, 'title' => 'First', 'column' => 'review', 'position' => 2]);
        $this->artisan('droids:autopilot')->assertSuccessful();
        Http::assertNotSent(fn (Request $r) => str_ends_with($r->url(), '/merge'));

        $this->project->tasks()->where('number', 8)->update(['column' => 'done']);
        $this->artisan('droids:autopilot')->assertSuccessful();
        Http::assertSent(fn (Request $r) => $r->method() === 'PUT' && str_ends_with($r->url(), '/pulls/12/merge') && $r['sha'] === 'abc');
        $this->assertSame('done', $this->task->fresh()->column);
    }

    public function test_cards_go_back_to_triage_and_orphaned_cards_back_to_ready(): void
    {
        $this->project->update(['auto_build' => true]);
        $this->builder->update(['status' => 'working', 'task_id' => $this->task->id]);
        Run::create(['droid_id' => $this->builder->id, 'task_id' => $this->task->id, 'project_id' => $this->project->id, 'kind' => 'build', 'status' => 'running']);
        Droid::create(['slug' => 'atlas', 'unit' => 'CL-03', 'name' => 'Atlas', 'provider' => 'claude', 'model' => 'Opus 5.5', 'role' => 'Planner', 'project_id' => $this->project->id]);

        $this->postJson('/factory/projects/droids/tasks/7/triage')->assertOk()->assertJsonPath('message', '#7 is back in Ideas. CL-03 Atlas will triage it next.');
        $this->task->refresh();
        $this->assertSame(['backlog', null, null], [$this->task->column, $this->task->builder_id, $this->task->triaged_at]);
        $this->assertSame(['idle', null], [$this->builder->fresh()->status, $this->builder->fresh()->task_id]);
        $this->assertSame('cancelled', Run::where('kind', 'build')->value('status'));
        $this->assertSame(1, Run::where('kind', 'triage')->count());

        // A card left in progress by a builder that moved on goes back to Ready.
        $orphan = $this->project->tasks()->create(['number' => 9, 'title' => 'Orphan', 'column' => 'progress', 'position' => 3, 'builder_id' => $this->reviewer->id]);
        $this->artisan('droids:autopilot')->assertSuccessful();
        $this->assertSame(['ready', null], [$orphan->fresh()->column, $orphan->fresh()->builder_id]);

        $this->openPr();
        $this->postJson('/factory/projects/droids/tasks/7/triage')->assertStatus(422);
    }

    public function test_a_builder_lets_go_of_a_card_whose_blockers_are_not_merged(): void
    {
        $this->project->update(['auto_build' => true]);
        $this->builder->update(['project_id' => $this->project->id]);
        $this->project->tasks()->create(['number' => 8, 'title' => 'First', 'column' => 'review', 'position' => 2]);
        $this->postJson('/factory/projects/droids/tasks/7/assign', ['droid' => 'cog', 'as' => 'builder'])->assertOk();
        $this->task->update(['blocked_by' => [8]]);

        $this->artisan('droids:autopilot')->assertSuccessful();

        $this->assertSame(['ready', null], [$this->task->fresh()->column, $this->task->fresh()->builder_id]);
        $this->assertSame(['idle', null], [$this->builder->fresh()->status, $this->builder->fresh()->task_id]);
        $this->assertSame('cancelled', Run::where('kind', 'build')->value('status'));
        $this->assertTrue(Activity::where('text', 'Put #7 back in Ready: it waits for #8')->exists());
    }

    public function test_a_stuck_builder_hands_its_card_up_and_gets_it_back_with_the_decision(): void
    {
        $this->builder->update(['project_id' => $this->project->id]);
        Droid::create(['slug' => 'atlas', 'unit' => 'CL-03', 'name' => 'Atlas', 'provider' => 'claude', 'model' => 'Opus 5.5', 'role' => 'Planner', 'project_id' => $this->project->id]);
        $this->postJson('/factory/projects/droids/tasks/7/assign', ['droid' => 'cog', 'as' => 'builder'])->assertOk();
        $job = $this->claim();
        $this->assertStringContainsString('```escalate', $job['prompt']);
        $this->finish($job['id'], ['status' => 'succeeded', 'pushed' => false, 'summary' => "I could not pick a place.\n```escalate\n".json_encode([
            'problem' => 'Should the toggle live in the header or in settings?', 'tried' => 'Read the layout.',
            'options' => [['option' => 'Header', 'tradeoffs' => 'always visible'], ['option' => 'Settings']], 'recommend' => 0,
        ])."\n```"]);

        // It stepped off the card, and the Product Owner decides.
        $this->assertSame(['idle', null], [$this->builder->fresh()->status, $this->builder->fresh()->task_id]);
        $this->assertSame(['ready', null], [$this->task->fresh()->column, $this->task->fresh()->builder_id]);
        $escalation = Escalation::sole();
        $this->assertSame(['stuck', 'atlas', 'deciding', 0], [$escalation->kind, $escalation->to->slug, $escalation->status, $escalation->recommend]);
        $decide = Run::where('kind', 'decide')->sole();

        $job = $this->claim();
        $this->assertSame($decide->id, $job['id']);
        $this->assertStringContainsString('Should the toggle live in the header or in settings?', $job['prompt']);
        $this->assertStringContainsString('Option 0: Header (always visible) – recommended', $job['prompt']);
        $this->finish($job['id'], ['status' => 'succeeded', 'summary' => json_encode([
            'message' => 'On #7: in the header.',
            'decisions' => [['id' => $escalation->id, 'verb' => 'decide', 'answer' => 'On #7: in the header, next to the avatar.']],
        ])]);

        $this->assertSame('decided', $escalation->fresh()->status);
        $this->assertSame('working', $this->builder->fresh()->status);
        $job = $this->claim();
        $this->assertSame('build', $job['kind']);
        $this->assertStringContainsString("You stopped on this card earlier and asked:\nShould the toggle live in the header or in settings?", $job['prompt']);
        $this->assertStringContainsString('On #7: in the header, next to the avatar.', $job['prompt']);
    }

    public function test_a_droid_stuck_on_a_card_lets_it_go_to_another_builder(): void
    {
        $this->project->update(['auto_build' => true]);
        $this->builder->update(['project_id' => $this->project->id]);
        $other = Droid::create(['slug' => 'bolt', 'unit' => 'CL-04', 'name' => 'Bolt', 'provider' => 'claude', 'model' => 'Sonnet 5.5', 'role' => 'Builder', 'project_id' => $this->project->id]);
        $this->builder->update(['status' => 'blocked', 'task_id' => $this->task->id, 'step' => 'Tests would not pass.']);
        $failed = Run::create(['droid_id' => $this->builder->id, 'task_id' => $this->task->id, 'kind' => 'build', 'status' => 'failed', 'finished_at' => now()->subMinutes(10)]);

        $this->artisan('droids:autopilot')->assertSuccessful();
        $this->assertSame('blocked', $this->builder->fresh()->status, 'not for long enough yet');

        $failed->update(['finished_at' => now()->subMinutes(Autopilot::STUCK_MINUTES + 1)]);
        $this->artisan('droids:autopilot')->assertSuccessful();

        $this->assertSame('idle', $this->builder->fresh()->status);
        $this->assertSame($other->id, $this->task->fresh()->builder_id, 'another builder takes the card');
        $this->assertSame('progress', $this->task->fresh()->column);
    }

    public function test_comments_outside_the_diff_are_folded_into_the_review_body(): void
    {
        $this->openPr();
        $this->assignReviewer();
        $job = $this->claim(['api.github.com/repos/vtalbot/droids/pulls/12/reviews' => Http::sequence()
            ->push(['message' => 'Unprocessable Entity'], 422)
            ->push(['id' => 2])]);

        $this->finish($job['id'], ['status' => 'succeeded', 'summary' => $this->review('approve', [['path' => 'README.md', 'line' => 400, 'body' => 'Typo.']])]);

        Http::assertSent(fn (Request $r) => str_ends_with($r->url(), '/pulls/12/reviews') && ! isset($r['comments'])
            && str_contains($r['body'], '- `README.md:400` Typo.'));
        $this->assertNull(Run::where('kind', 'review')->value('error'));
    }

    public function test_the_sync_keeps_droid_verdicts(): void
    {
        $pr = $this->openPr();
        $pr->update(['reviews' => [['by' => 'CL-02', 'state' => 'changes', 'droid' => true]]]);
        Http::fake([
            'api.github.com/app/installations/42/access_tokens' => Http::response(['token' => 'ghs_fresh'], 201),
            'api.github.com/repos/vtalbot/droids/pulls/12/reviews*' => Http::response([['state' => 'COMMENTED', 'user' => ['login' => 'droids[bot]']]]),
            'api.github.com/repos/vtalbot/droids/commits/*' => Http::response(['check_runs' => []]),
        ]);

        app(RepositorySync::class)->upsertPull($this->project, [
            'id' => 9012, 'number' => 12, 'title' => 'Add dark mode toggle', 'state' => 'open', 'draft' => false, 'merged_at' => null,
            'body' => 'Closes #7', 'head' => ['ref' => 'droids/7-add-dark-mode-toggle', 'sha' => 'abc'], 'additions' => 1,
        ], true);

        $pr->refresh();
        $this->assertSame('changes', $pr->state);
        $this->assertContains(['by' => 'CL-02', 'state' => 'changes', 'droid' => true], $pr->reviews);
    }
}
