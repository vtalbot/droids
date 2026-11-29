<?php

namespace App\GitHub;

use App\Models\Milestone;
use App\Models\Project;
use App\Models\PullRequest;
use App\Models\Release;
use App\Models\Task;

/** Writes factory actions back to a linked GitHub repository. */
class RepositoryWriter
{
    public function __construct(private GitHub $github, private RepositorySync $sync) {}

    /**
     * Open an issue and mirror it as a task. GitHub assigns the number.
     *
     * @param  list<string>  $labels
     */
    public function createIssue(Project $project, string $title, array $labels = [], ?Milestone $milestone = null, ?string $body = null): Task
    {
        [$owner, $repo] = $project->ownerAndName();
        $issue = $this->github->forProject($project)->post("/repos/{$owner}/{$repo}/issues", array_filter([
            'title' => $title,
            'body' => $body ?: null,
            'labels' => $labels ?: null,
            'milestone' => $milestone?->github_number,
        ]))->json();

        return $this->sync->upsertIssue($project, $issue);
    }

    public function issueBody(Project $project, int $number): string
    {
        [$owner, $repo] = $project->ownerAndName();

        return trim((string) $this->github->forProject($project)->get("/repos/{$owner}/{$repo}/issues/{$number}")->json('body'));
    }

    /** Add a section to the end of an issue's description. */
    public function appendToIssue(Project $project, int $number, string $text): void
    {
        [$owner, $repo] = $project->ownerAndName();
        $body = $this->issueBody($project, $number);
        $this->github->forProject($project)->patch("/repos/{$owner}/{$repo}/issues/{$number}", [
            'body' => trim($body."\n\n".$text),
        ])->throw();
    }

    /** Close an issue the hierarchy decided not to build. */
    public function closeIssue(Project $project, int $number): void
    {
        [$owner, $repo] = $project->ownerAndName();
        $this->github->forProject($project)->patch("/repos/{$owner}/{$repo}/issues/{$number}", [
            'state' => 'closed',
            'state_reason' => 'not_planned',
        ])->throw();
    }

    public function createMilestone(Project $project, string $name, ?string $dueOn, ?string $goal): int
    {
        [$owner, $repo] = $project->ownerAndName();

        return (int) $this->github->forProject($project)->post("/repos/{$owner}/{$repo}/milestones", array_filter([
            'title' => $name,
            'description' => $goal,
            'due_on' => $dueOn ? $dueOn.'T23:59:59Z' : null,
        ]))->json('number');
    }

    /**
     * Change a GitHub milestone: title, description, due_on (YYYY-MM-DD, or null to clear) and state (open or closed).
     *
     * @param  array{title?: string, description?: string|null, due_on?: string|null, state?: string}  $fields
     */
    public function updateMilestone(Project $project, int $number, array $fields): void
    {
        [$owner, $repo] = $project->ownerAndName();
        if (array_key_exists('due_on', $fields)) {
            $fields['due_on'] = $fields['due_on'] ? $fields['due_on'].'T23:59:59Z' : null;
        }
        $this->github->forProject($project)->patch("/repos/{$owner}/{$repo}/milestones/{$number}", $fields)->throw();
    }

    /**
     * Post a review on a pull request, with optional inline comments on the new side of the diff.
     *
     * @param  list<array{path: string, line: int, body: string}>  $comments
     */
    public function createReview(Project $project, int $number, string $body, array $comments): void
    {
        [$owner, $repo] = $project->ownerAndName();
        $this->github->forProject($project)->post("/repos/{$owner}/{$repo}/pulls/{$number}/reviews", array_filter([
            'body' => $body,
            'event' => 'COMMENT',
            'comments' => array_map(fn (array $c) => [...$c, 'side' => 'RIGHT'], $comments) ?: null,
        ]))->throw();
    }

    /** Open a pull request for a droid's branch and mirror it on the task. */
    public function openPullRequest(Project $project, Task $task, string $branch, string $body): ?PullRequest
    {
        [$owner, $repo] = $project->ownerAndName();
        $http = $this->github->forProject($project);
        $base = $this->workBranch($project);

        $pull = $http->post("/repos/{$owner}/{$repo}/pulls", [
            'title' => $task->title,
            'head' => $branch,
            'base' => $base,
            'body' => $body,
        ])->json();

        return $this->sync->upsertPull($project, $pull);
    }

    /** The branch releases merge into: the project's choice, else the repository's default branch. */
    public function releaseBranch(Project $project): string
    {
        if ($project->release_branch) {
            return $project->release_branch;
        }
        [$owner, $repo] = $project->ownerAndName();

        return (string) ($this->github->forProject($project)->get("/repos/{$owner}/{$repo}")->json('default_branch') ?: 'main');
    }

    /**
     * The branch card pull requests merge into, created from the release branch
     * when it does not exist yet. Falls back to the release branch when it cannot be made.
     */
    public function workBranch(Project $project): string
    {
        $release = $this->releaseBranch($project);
        $work = trim((string) $project->work_branch);
        if ($work === '' || $work === $release) {
            return $release;
        }

        return $this->ensureBranch($project, $work, $release) ? $work : $release;
    }

    /** Whether $branch exists, creating it from the tip of $from when it does not. */
    public function ensureBranch(Project $project, string $branch, string $from): bool
    {
        [$owner, $repo] = $project->ownerAndName();
        // A missing branch is an answer here, not an error.
        $http = $this->github->forProject($project)->throwIf(fn () => false);
        if ($http->get("/repos/{$owner}/{$repo}/git/ref/heads/{$branch}")->successful()) {
            return true;
        }
        $sha = $http->get("/repos/{$owner}/{$repo}/git/ref/heads/{$from}")->json('object.sha');
        if (! is_string($sha) || $sha === '') {
            return false;
        }

        return $http->post("/repos/{$owner}/{$repo}/git/refs", ['ref' => "refs/heads/{$branch}", 'sha' => $sha])->successful();
    }

    /** Commits on the work branch that the release branch does not have yet, or null when GitHub could not compare them. */
    public function unreleasedCommits(Project $project, string $work, string $release): ?int
    {
        [$owner, $repo] = $project->ownerAndName();
        $response = $this->github->forProject($project)->throwIf(fn () => false)->get("/repos/{$owner}/{$repo}/compare/{$release}...{$work}");

        return $response->successful() ? (int) $response->json('ahead_by') : null;
    }

    /**
     * Open the pull request that takes the work branch to the release branch.
     *
     * @return array<string, mixed> the pull request as GitHub returns it
     */
    public function openRelease(Project $project, string $work, string $release, string $title, string $body): array
    {
        [$owner, $repo] = $project->ownerAndName();

        return $this->github->forProject($project)->post("/repos/{$owner}/{$repo}/pulls", [
            'title' => $title,
            'head' => $work,
            'base' => $release,
            'body' => $body,
        ])->throw()->json();
    }

    /**
     * A release pull request as GitHub has it now, with its checks.
     *
     * @return array{pull: array<string, mixed>, checks: list<array{name: string, state: string}>}
     */
    public function releaseState(Project $project, Release $release): array
    {
        [$owner, $repo] = $project->ownerAndName();
        $http = $this->github->forProject($project);
        $pull = $http->get("/repos/{$owner}/{$repo}/pulls/{$release->number}")->throw()->json();
        $runs = $http->get("/repos/{$owner}/{$repo}/commits/{$pull['head']['sha']}/check-runs", ['per_page' => 100])->json('check_runs') ?? [];

        return ['pull' => $pull, 'checks' => $this->sync->checks($runs)];
    }

    /**
     * Merge a release with a merge commit, so the work and release branches keep one
     * history, then tag it as a GitHub release.
     */
    public function mergeRelease(Project $project, Release $release, string $releaseBranch): void
    {
        [$owner, $repo] = $project->ownerAndName();
        $http = $this->github->forProject($project);
        $http->put("/repos/{$owner}/{$repo}/pulls/{$release->number}/merge", array_filter([
            'merge_method' => 'merge',
            'sha' => $release->head_sha,
            'commit_title' => "{$release->title} (#{$release->number})",
        ]))->throw();
        $http->post("/repos/{$owner}/{$repo}/releases", [
            'tag_name' => $release->tag,
            'target_commitish' => $releaseBranch,
            'name' => $release->title,
            'body' => (string) $release->notes,
        ])->throw();
    }

    public function merge(Project $project, PullRequest $pr): void
    {
        [$owner, $repo] = $project->ownerAndName();
        $this->github->forProject($project)->put("/repos/{$owner}/{$repo}/pulls/{$pr->number}/merge", array_filter([
            'merge_method' => 'squash',
            'sha' => $pr->head_sha,
        ]));
        $this->sync->refreshPull($project, $pr->number);
    }

    /** Re-run the failed GitHub Actions jobs behind a PR's checks. Returns how many were re-run. */
    public function rerunFailed(Project $project, PullRequest $pr): int
    {
        [$owner, $repo] = $project->ownerAndName();
        $http = $this->github->forProject($project);
        $count = 0;
        foreach ($pr->checks ?? [] as $check) {
            if ($check['state'] === 'fail' && ! empty($check['job'])) {
                $http->send('POST', "/repos/{$owner}/{$repo}/actions/jobs/{$check['job']}/rerun");
                $count++;
            }
        }
        if ($count) {
            $this->sync->refreshPull($project, $pr->number);
        }

        return $count;
    }
}
