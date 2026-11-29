<?php

namespace App\Worker;

use App\Factory\Skills;
use App\Runs\Design;
use App\Runs\Memory;
use Closure;
use Illuminate\Support\Facades\File;
use RuntimeException;
use Symfony\Component\Process\Process;

/**
 * Runs one job on this machine: clone the repo, put Claude Code or Codex to
 * work on a new branch, then commit and push what it did.
 */
class Runner
{
    /** Send progress to the server at most this often, in seconds. */
    public const REPORT_EVERY = 5;

    /** Set when the worker is told to stop: the agent is stopped and the run goes back to the queue. */
    private bool $stopping = false;

    public function __construct(private Client $client) {}

    /** Stop the run in progress (if any) and hand it back to the server, so the next worker start picks it up. */
    public function stop(): void
    {
        $this->stopping = true;
    }

    public function stopping(): bool
    {
        return $this->stopping;
    }

    /**
     * Subscription slugs this machine can run: one login folder per slug,
     * plus the slugs marked as your everyday CLI login.
     *
     * @return list<string>
     */
    public static function signedIn(): array
    {
        $dirs = File::isDirectory($root = (string) config('droids.worker.logins'))
            ? array_map('basename', File::directories($root))
            : [];

        return array_values(array_unique(array_filter([...$dirs, ...array_values((array) config('droids.worker.default_login'))])));
    }

    /**
     * @param  array<string, mixed>  $job
     * @param  Closure(string): void  $say  prints a line for the person watching the worker
     * @return array<string, mixed> what was sent to the server as the result
     */
    public function run(array $job, Closure $say): array
    {
        $id = (int) $job['id'];
        $dir = rtrim((string) config('droids.worker.workspace'), '/')."/run-{$id}";
        $output = new AgentOutput((string) $job['provider']);

        try {
            File::deleteDirectory($dir);
            File::ensureDirectoryExists(dirname($dir));

            $kind = (string) ($job['kind'] ?? 'build');
            $build = self::isBuild($job);
            if (! empty($job['repo'])) {
                $say("Cloning {$job['repo']}");
                // Builds and reviews need history to diff against; conversations only read the latest code.
                $depth = $build || $kind === 'review' ? [] : ['--depth=1'];
                $this->git(['clone', '--filter=blob:none', ...$depth, $this->remote((string) $job['repo'], (string) $job['clone_token']), $dir], dirname($dir));
            } else {
                File::ensureDirectoryExists($dir);
            }
            $base = $this->baseRef($job, $dir);
            if ($kind === 'build') {
                // A new card starts from the work branch (develop) when the project has one.
                $this->git(['checkout', '-b', (string) $job['branch'], ...($base !== 'origin/HEAD' ? [$base] : [])], $dir);
            } elseif ($kind === 'fix' || $kind === 'review') {
                $this->git(['checkout', (string) $job['branch']], $dir); // the pull request's branch, from origin
            }
            $this->placeDesign($job, $dir);
            $memory = $this->placeMemory($job, $dir);
            $this->placeSkills($job, $dir);
            if ($build) {
                $this->git(['config', 'user.name', trim("{$job['droid']['unit']} {$job['droid']['name']}")], $dir);
                $this->git(['config', 'user.email', 'droids@users.noreply.github.com'], $dir);
            }

            $say("Running {$job['provider']} ({$job['model']}) on {$job['subscription']['name']}");
            $exit = $this->agent($job, $dir, $output, $say);

            if ($this->stopping) {
                return $this->interrupted($id, $output, $say);
            }
            if ($exit === null) {
                return $this->finish($id, ['status' => 'failed', 'error' => 'Cancelled from Droids.'], $output);
            }
            if ($output->limited) {
                return $this->finish($id, ['status' => 'limited', 'limited_until' => $output->limitedUntil, 'error' => $output->error ?? 'Usage limit reached.'], $output);
            }
            if ($exit !== 0) {
                return $this->finish($id, ['status' => 'failed', 'error' => $output->error ?: "The {$job['provider']} CLI exited with code {$exit}."], $output);
            }

            $pushed = $build && $this->commitAndPush($job, $dir, $say, $base);
            $result = ['status' => 'succeeded', 'pushed' => $pushed];
            if ($memory !== null && is_file($file = $dir.'/'.Memory::FILE) && ($edited = (string) file_get_contents($file)) !== $memory) {
                $result += ['memory' => $edited, 'memory_base' => $memory];
                $say('Sending the updated shared memory');
            }
            if ($kind === 'design') {
                $result['design'] = $this->collectDesign($dir);
                $say('Sending '.count($result['design']).' design file(s)');
            }

            return $this->finish($id, $result, $output);
        } catch (\Throwable $e) {
            if ($this->stopping) {
                return $this->interrupted($id, $output, $say); // e.g. Ctrl+C also reached git
            }

            return $this->finish($id, ['status' => 'failed', 'error' => $this->redact($e->getMessage(), $job)], $output);
        } finally {
            File::deleteDirectory($dir);
        }
    }

    /**
     * Run the CLI, streaming its output into progress reports.
     *
     * @param  array<string, mixed>  $job
     * @param  Closure(string): void  $say
     * @return int|null exit code, or null when the server cancelled the run
     */
    private function agent(array $job, string $dir, AgentOutput $output, Closure $say): ?int
    {
        $process = new Process($this->command($job), $dir, $this->env($job), null, (int) config('droids.worker.timeout') * 60);
        $process->start();

        $buffer = '';
        $log = '';
        $lastReport = 0.0;
        $cancelled = false;

        $flush = function (bool $force = false) use (&$log, &$lastReport, &$cancelled, $job, $output) {
            if (! $force && microtime(true) - $lastReport < self::REPORT_EVERY) {
                return;
            }
            $lastReport = microtime(true);
            if (! $this->client->progress((int) $job['id'], $output->step, $output->progress(), $log)) {
                $cancelled = true;
            }
            $log = '';
        };

        while ($process->isRunning() && ! $cancelled && ! $this->stopping) {
            $process->checkTimeout();
            $buffer .= $process->getIncrementalOutput();
            while (($pos = strpos($buffer, "\n")) !== false) {
                $line = substr($buffer, 0, $pos);
                $buffer = substr($buffer, $pos + 1);
                if (($text = $output->line($line)) !== null) {
                    $log .= $text."\n";
                    $say($text);
                }
            }
            $flush();
            usleep(200_000);
        }

        if ($cancelled || $this->stopping) {
            $process->stop(5);

            return null;
        }

        foreach (explode("\n", $buffer.$process->getIncrementalOutput()) as $line) {
            if (($text = $output->line($line)) !== null) {
                $log .= $text."\n";
            }
        }
        $stderr = trim($process->getErrorOutput());
        if ($stderr !== '') {
            $output->line($stderr); // catches usage-limit messages printed to stderr
            $log .= $stderr."\n";
            if ($process->getExitCode() !== 0 && $output->error === null) {
                $output->error = mb_substr($stderr, -2000);
            }
        }
        $flush(true);

        return $process->getExitCode() ?? 1;
    }

    /**
     * @param  array<string, mixed>  $job
     * @return list<string>
     */
    private function command(array $job): array
    {
        $bin = (string) config("droids.worker.bin.{$job['provider']}");
        $prompt = (string) $job['prompt'];
        $model = (string) $job['model'];

        // Builds and fixes change the code; reviews and conversations may only read it.
        if (self::isBuild($job)) {
            return $job['provider'] === 'codex'
                ? [$bin, 'exec', '--json', '--model', $model, '--dangerously-bypass-approvals-and-sandbox', '--skip-git-repo-check', $prompt]
                : [$bin, '-p', $prompt, '--model', $model, '--output-format', 'stream-json', '--verbose', '--dangerously-skip-permissions'];
        }

        // A designer may write, but only in the design folder (Codex's sandbox can't narrow it, and the clone is thrown away).
        $design = ($job['kind'] ?? '') === 'design';
        $folder = './'.Design::DIR.'/**';
        $tools = match ($job['kind'] ?? '') {
            'review' => 'Read,Grep,Glob,LS,Bash(git diff:*),Bash(git log:*),Bash(git show:*)',
            'design' => "Read,Grep,Glob,LS,Edit({$folder}),Write({$folder}),Edit(./".Memory::FILE.')',
            default => 'Read,Grep,Glob,LS',
        };
        // Tools the droid's managers granted it, from the catalog or the person's Tool requests.
        $granted = array_filter(is_array($job['tools'] ?? null) ? $job['tools'] : [], fn ($t) => is_string($t) && Skills::validPattern($t));
        if ($granted !== []) {
            $tools .= ','.implode(',', $granted);
        }

        return $job['provider'] === 'codex'
            ? [$bin, 'exec', '--json', '--model', $model, '--sandbox', $design ? 'workspace-write' : 'read-only', '--skip-git-repo-check', $prompt]
            : [$bin, '-p', $prompt, '--model', $model, '--output-format', 'stream-json', '--verbose', '--allowedTools', $tools];
    }

    /**
     * Put the project's design in the working folder, kept out of git so a build never commits it.
     *
     * @param  array<string, mixed>  $job
     */
    private function placeDesign(array $job, string $dir): void
    {
        $files = is_array($job['design'] ?? null) ? $job['design'] : [];
        if ($files === [] && ($job['kind'] ?? '') !== 'design') {
            return;
        }
        $root = $dir.'/'.Design::DIR;
        File::ensureDirectoryExists($root);
        foreach ($files as $f) {
            $path = (string) ($f['path'] ?? '');
            if (! Design::validPath($path)) {
                continue;
            }
            File::ensureDirectoryExists(dirname("{$root}/{$path}"));
            File::put("{$root}/{$path}", (string) ($f['content'] ?? ''));
        }
        $this->exclude($dir);
    }

    /**
     * Put the project's shared memory in the working folder, and return what was written.
     *
     * @param  array<string, mixed>  $job
     */
    private function placeMemory(array $job, string $dir): ?string
    {
        if (! is_string($job['memory'] ?? null)) {
            return null;
        }
        File::ensureDirectoryExists(dirname($dir.'/'.Memory::FILE));
        File::put($dir.'/'.Memory::FILE, $job['memory']);
        $this->exclude($dir);

        return $job['memory'];
    }

    /**
     * Put the droid's skill files in .claude/skills, beside any the repository has, kept out of git.
     *
     * @param  array<string, mixed>  $job
     */
    private function placeSkills(array $job, string $dir): void
    {
        $skills = is_array($job['skills'] ?? null) ? $job['skills'] : [];
        foreach ($skills as $skill) {
            $name = (string) ($skill['name'] ?? '');
            if (preg_match('/^'.preg_quote(Skills::PREFIX, '/').'[a-z0-9-]{1,60}$/', $name) !== 1) {
                continue;
            }
            File::ensureDirectoryExists("{$dir}/".Skills::DIR."/{$name}");
            File::put("{$dir}/".Skills::DIR."/{$name}/SKILL.md", (string) ($skill['content'] ?? ''));
        }
        if ($skills !== []) {
            $this->exclude($dir, '/'.Skills::DIR.'/'.Skills::PREFIX.'*/');
        }
    }

    /** Keep the .droids folder (or another path) out of git, so a build never commits it. */
    private function exclude(string $dir, string $path = '/.droids/'): void
    {
        $file = "{$dir}/.git/info/exclude";
        if (! File::isDirectory("{$dir}/.git") || (File::exists($file) && str_contains(File::get($file), $path))) {
            return;
        }
        File::ensureDirectoryExists(dirname($file));
        File::append($file, "\n{$path}\n");
    }

    /**
     * The design folder after a designer run, to save on the server.
     *
     * @return list<array{path: string, content: string}>
     */
    private function collectDesign(string $dir): array
    {
        $root = $dir.'/'.Design::DIR;
        if (! File::isDirectory($root)) {
            return [];
        }
        $out = [];
        foreach (File::allFiles($root, true) as $file) {
            $path = str_replace('\\', '/', $file->getRelativePathname());
            if (! Design::validPath($path) || $file->getSize() > Design::MAX_BYTES || $file->isLink()) {
                continue;
            }
            $content = (string) File::get($file->getPathname());
            if (! mb_check_encoding($content, 'UTF-8')) {
                continue; // text only: images and fonts stay out
            }
            $out[] = ['path' => $path, 'content' => $content];
            if (count($out) >= Design::MAX_FILES) {
                break;
            }
        }
        usort($out, fn (array $a, array $b) => strcmp($a['path'], $b['path']));

        return $out;
    }

    /** @param array<string, mixed> $job */
    private static function isBuild(array $job): bool
    {
        return in_array($job['kind'] ?? 'build', ['build', 'fix'], true);
    }

    /**
     * Point the CLI at the subscription's login folder, or its API key.
     *
     * @param  array<string, mixed>  $job
     * @return array<string, string>
     */
    private function env(array $job): array
    {
        $sub = (array) $job['subscription'];
        $env = ['DROIDS_RUN' => (string) $job['id']];
        $folder = rtrim((string) config('droids.worker.logins'), '/').'/'.$sub['slug'];

        if (! empty($sub['api_key'])) {
            return $env + ($job['provider'] === 'codex'
                ? ['OPENAI_API_KEY' => (string) $sub['api_key'], 'CODEX_API_KEY' => (string) $sub['api_key']]
                : ['ANTHROPIC_API_KEY' => (string) $sub['api_key']]);
        }
        if (File::isDirectory($folder)) {
            return $env + [$job['provider'] === 'codex' ? 'CODEX_HOME' : 'CLAUDE_CONFIG_DIR' => $folder];
        }

        return $env; // the everyday login
    }

    /**
     * The remote branch card work starts from: the job's base (develop) when the clone
     * has it, else the repository's default branch.
     *
     * @param  array<string, mixed>  $job
     */
    private function baseRef(array $job, string $dir): string
    {
        $base = is_string($job['base'] ?? null) ? trim($job['base']) : '';
        if ($base === '' || empty($job['repo'])) {
            return 'origin/HEAD';
        }
        try {
            $this->git(['rev-parse', '--verify', '--quiet', "origin/{$base}"], $dir);

            return "origin/{$base}";
        } catch (\Throwable) {
            return 'origin/HEAD';
        }
    }

    /** @param array<string, mixed> $job */
    private function commitAndPush(array $job, string $dir, Closure $say, string $base): bool
    {
        if (trim($this->git(['status', '--porcelain'], $dir)) !== '') {
            $this->git(['add', '-A'], $dir);
            $this->git(['commit', '-m', (string) $job['commit_message']], $dir);
        }

        // A fix adds to a branch that is already pushed; a new build is measured against the work branch.
        $base = ($job['kind'] ?? 'build') === 'fix' ? "origin/{$job['branch']}" : $base;
        $ahead = (int) trim($this->git(['rev-list', '--count', "{$base}..HEAD"], $dir));
        if ($ahead === 0) {
            $say('No changes to push');

            return false;
        }

        $say("Pushing {$ahead} commit(s) to {$job['branch']}");
        $this->git(['remote', 'set-url', 'origin', $this->remote((string) $job['repo'], $this->client->token((int) $job['id']))], $dir);
        $this->git(['push', '-u', 'origin', (string) $job['branch']], $dir);

        return true;
    }

    private function remote(string $repo, string $token): string
    {
        $host = rtrim((string) config('droids.worker.git_host'), '/');

        return str_starts_with($host, 'https://')
            ? 'https://x-access-token:'.$token.'@'.substr($host, 8)."/{$repo}.git"
            : "{$host}/{$repo}.git";
    }

    /** @param list<string> $args */
    private function git(array $args, string $cwd): string
    {
        $process = new Process(['git', ...$args], $cwd, ['GIT_TERMINAL_PROMPT' => '0'], null, 600);
        $process->run();
        if (! $process->isSuccessful()) {
            throw new RuntimeException('git '.$args[0].' failed: '.trim($process->getErrorOutput() ?: $process->getOutput()));
        }

        return $process->getOutput();
    }

    /**
     * The worker is stopping (a restart, Ctrl+C): hand the run back so it starts over on the next claim.
     *
     * @param  Closure(string): void  $say
     * @return array<string, mixed>
     */
    private function interrupted(int $id, AgentOutput $output, Closure $say): array
    {
        $say('Worker stopping: handing the run back to the queue');

        return $this->finish($id, ['status' => 'interrupted', 'error' => 'The worker stopped before the run finished.', 'log' => "The worker stopped before the run finished. The run is back in the queue.\n"], $output);
    }

    /**
     * @param  array<string, mixed>  $result
     * @return array<string, mixed>
     */
    private function finish(int $id, array $result, AgentOutput $output): array
    {
        $result += [
            'summary' => $output->summary,
            'cost' => $output->cost,
            'tokens_in' => $output->tokensIn,
            'tokens_out' => $output->tokensOut,
        ];
        $this->client->finish($id, $result);

        return $result;
    }

    /** @param array<string, mixed> $job */
    private function redact(string $text, array $job): string
    {
        return str_replace((string) ($job['clone_token'] ?? '~'), '***', $text);
    }
}
