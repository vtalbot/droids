<?php

namespace Tests\Feature;

use App\Factory\Releases;
use App\Models\ChatMessage;
use App\Models\Droid;
use App\Models\GithubApp;
use App\Models\GithubInstallation;
use App\Models\Milestone;
use App\Models\Project;
use App\Models\Release;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class ReleaseTest extends TestCase
{
    use RefreshDatabase;

    private static ?string $pem = null;

    private Project $project;

    private Milestone $milestone;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        Carbon::setTestNow(Carbon::parse('2026-11-29 12:00'));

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
            'github_installation_id' => $installation->id, 'auto_build' => true, 'auto_merge' => true,
        ]);
        $this->milestone = $this->project->milestones()->create(['name' => 'Dark mode', 'state' => 'active', 'position' => 1]);
        $feature = $this->milestone->features()->create(['name' => 'Toggle', 'position' => 1]);
        foreach ([7 => 'Add the toggle', 8 => 'Remember the choice'] as $n => $title) {
            $this->project->tasks()->create(['number' => $n, 'title' => $title, 'column' => 'done', 'position' => $n, 'feature_id' => $feature->id]);
        }
        Droid::create(['slug' => 'baton', 'unit' => 'CL-09', 'name' => 'Baton', 'provider' => 'claude', 'model' => 'Sonnet 5.5', 'role' => 'Orchestrator', 'project_id' => $this->project->id]);
    }

    /** @return array<string, mixed> */
    private function github(array $extra = []): array
    {
        return $extra + [
            'api.github.com/app/installations/42/access_tokens' => Http::response(['token' => 'ghs_fresh'], 201),
            'api.github.com/repos/vtalbot/droids/git/ref/heads/develop' => Http::response(['object' => ['sha' => 'dev1']]),
            'api.github.com/repos/vtalbot/droids' => Http::response(['default_branch' => 'main']),
        ];
    }

    /** @return array<string, mixed> */
    private function releasePull(array $overrides = []): array
    {
        return array_merge([
            'number' => 40, 'state' => 'open', 'merged_at' => null, 'mergeable' => true,
            'head' => ['ref' => 'develop', 'sha' => 'dev1'], 'base' => ['ref' => 'main'],
        ], $overrides);
    }

    public function test_a_finished_milestone_opens_a_release_pull_request(): void
    {
        Http::fake($this->github([
            'api.github.com/repos/vtalbot/droids/compare/main...develop' => Http::response(['ahead_by' => 3]),
            'api.github.com/repos/vtalbot/droids/pulls' => Http::response($this->releasePull(), 201),
        ]));

        $this->assertSame('opened', app(Releases::class)->tick($this->project));

        Http::assertSent(fn (Request $r) => $r->method() === 'POST' && str_ends_with($r->url(), '/pulls')
            && $r['head'] === 'develop' && $r['base'] === 'main' && $r['title'] === 'Release Dark mode'
            && str_contains($r['body'], '- #7 Add the toggle') && str_contains($r['body'], '- #8 Remember the choice'));
        $release = Release::sole();
        $this->assertSame(40, $release->number);
        $this->assertSame('v2026.11.29', $release->tag);
        $this->assertSame($this->milestone->id, $release->milestone_id);
        $this->assertTrue(ChatMessage::where('topic', 'discuss:droids')->where('payload->text', 'like', '%release PR #40%')->exists());
    }

    public function test_an_unfinished_milestone_waits(): void
    {
        $this->project->tasks()->where('number', 8)->update(['column' => 'review']);
        Http::fake($this->github());

        $this->assertNull(app(Releases::class)->tick($this->project));
        $this->assertSame(0, Release::count());
        Http::assertNothingSent();
    }

    public function test_nothing_to_release_opens_nothing(): void
    {
        Http::fake($this->github([
            'api.github.com/repos/vtalbot/droids/compare/main...develop' => Http::response(['ahead_by' => 0]),
        ]));

        $this->assertNull(app(Releases::class)->tick($this->project));
        $this->assertSame(0, Release::count());
    }

    private function openRelease(): Release
    {
        return $this->project->releases()->create([
            'milestone_id' => $this->milestone->id, 'number' => 40, 'title' => 'Release Dark mode', 'tag' => 'v2026.11.29',
            'notes' => 'Notes', 'head_sha' => 'dev1',
        ]);
    }

    public function test_a_release_with_passing_checks_merges_with_a_merge_commit_and_a_tag(): void
    {
        $this->openRelease();
        Http::fake($this->github([
            'api.github.com/repos/vtalbot/droids/pulls/40/merge' => Http::response(['merged' => true]),
            'api.github.com/repos/vtalbot/droids/pulls/40' => Http::response($this->releasePull()),
            'api.github.com/repos/vtalbot/droids/commits/dev1/check-runs*' => Http::response(['check_runs' => [
                ['name' => 'tests', 'status' => 'completed', 'conclusion' => 'success', 'started_at' => '2026-11-29T11:00:00Z', 'completed_at' => '2026-11-29T11:02:00Z'],
            ]]),
            'api.github.com/repos/vtalbot/droids/releases' => Http::response(['id' => 1], 201),
        ]));

        $this->assertSame('merged', app(Releases::class)->tick($this->project));

        Http::assertSent(fn (Request $r) => $r->method() === 'PUT' && str_ends_with($r->url(), '/pulls/40/merge') && $r['merge_method'] === 'merge');
        Http::assertSent(fn (Request $r) => $r->method() === 'POST' && str_ends_with($r->url(), '/releases')
            && $r['tag_name'] === 'v2026.11.29' && $r['target_commitish'] === 'main');
        $this->assertSame('merged', Release::sole()->state);
        $this->assertSame('done', $this->milestone->fresh()->state);
    }

    public function test_a_release_with_failing_checks_stays_open(): void
    {
        $this->openRelease();
        Http::fake($this->github([
            'api.github.com/repos/vtalbot/droids/pulls/40' => Http::response($this->releasePull()),
            'api.github.com/repos/vtalbot/droids/commits/dev1/check-runs*' => Http::response(['check_runs' => [
                ['name' => 'tests', 'status' => 'completed', 'conclusion' => 'failure', 'started_at' => '2026-11-29T11:00:00Z', 'completed_at' => '2026-11-29T11:02:00Z'],
            ]]),
        ]));

        $this->assertNull(app(Releases::class)->tick($this->project));
        Http::assertNotSent(fn (Request $r) => str_ends_with($r->url(), '/merge'));
        $this->assertSame('open', Release::sole()->state);
    }

    public function test_without_auto_merge_a_release_waits_to_be_merged_on_github(): void
    {
        $this->project->update(['auto_merge' => false]);
        $this->openRelease();
        Http::fake($this->github([
            'api.github.com/repos/vtalbot/droids/pulls/40' => Http::response($this->releasePull(['state' => 'closed', 'merged_at' => '2026-11-29T11:30:00Z'])),
            'api.github.com/repos/vtalbot/droids/commits/dev1/check-runs*' => Http::response(['check_runs' => []]),
        ]));

        $this->assertSame('merged', app(Releases::class)->tick($this->project));
        Http::assertNotSent(fn (Request $r) => str_ends_with($r->url(), '/merge'));
        $this->assertSame('merged', Release::sole()->state);
    }

    public function test_branches_can_be_changed_from_the_project(): void
    {
        $this->actingAs(User::factory()->create())
            ->patchJson('/factory/projects/droids', ['work_branch' => 'next', 'release_branch' => 'production'])
            ->assertOk();
        $this->assertSame('next', $this->project->fresh()->work_branch);
        $this->assertSame('production', $this->project->fresh()->release_branch);

        $this->patchJson('/factory/projects/droids', ['work_branch' => '../evil'])->assertUnprocessable();
        $this->patchJson('/factory/projects/droids', ['release_branch' => ''])->assertOk();
        $this->assertNull($this->project->fresh()->release_branch);
    }
}
