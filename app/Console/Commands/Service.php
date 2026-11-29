<?php

namespace App\Console\Commands;

use App\Worker\Service as WorkerService;
use Illuminate\Console\Command;
use RuntimeException;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;

class Service extends Command
{
    protected $signature = 'droids:service
        {action=status : install, start, stop, restart, status, logs or uninstall}
        {--php= : PHP binary the service runs (default: the one running this command)}
        {--lines=100 : Lines of output to show with logs}
        {--follow : Keep showing new output with logs}';

    protected $description = 'Run the droids worker as a background service (systemd on Linux, launchd on macOS) and restart it from any shell';

    public function handle(WorkerService $service): int
    {
        if (! $service->supported()) {
            $this->error("Running the worker as a service works on Linux (systemd) and macOS (launchd), not {$service->os}. Start it with `php artisan droids:work` instead.");

            return self::FAILURE;
        }

        $action = (string) $this->argument('action');

        try {
            return match ($action) {
                'install' => $this->install($service),
                'uninstall' => $this->done($service->uninstall(...), 'Worker service removed.'),
                'start' => $this->done($service->start(...), 'Worker started.'),
                'stop' => $this->done($service->stop(...), 'Worker stopped. Any run in progress went back to the queue.'),
                'restart' => $this->done($service->restart(...), 'Worker restarted. Any run in progress went back to the queue and starts over.'),
                'status' => $this->status($service),
                'logs' => $this->logs($service),
                default => $this->unknown($action),
            };
        } catch (RuntimeException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }
    }

    private function install(WorkerService $service): int
    {
        if (! config('droids.worker.server') || ! config('droids.worker.token')) {
            $this->warn('DROIDS_SERVER and DROIDS_WORKER_TOKEN are not set in .env yet: the worker will start but cannot reach the server. See docs/worker.md.');
        }

        // Services start with a bare PATH, so keep the one from this shell: that is where claude and codex are.
        $path = (string) (getenv('PATH') ?: '/usr/local/bin:/usr/bin:/bin');
        $finder = new ExecutableFinder;
        foreach (['claude', 'codex'] as $cli) {
            $bin = (string) config("droids.worker.bin.{$cli}");
            if (! str_contains($bin, '/') && $finder->find($bin) === null) {
                $this->line("  <comment>{$bin} is not on this shell's PATH, so the worker won't find it either.</comment>");
            }
        }

        $php = (string) ($this->option('php') ?: PHP_BINARY);
        $service->install($php, base_path(), $path);
        $this->info('Worker service installed and started.');
        $this->line("  Definition: {$service->file()}");

        $user = (string) (getenv('USER') ?: get_current_user());
        if ($service->lingering($user) === false) {
            if ($service->enableLinger($user)) {
                $this->line("  Turned on lingering for {$user}, so the worker keeps running after you log out.");
            } else {
                $this->warn("  The worker stops when {$user} logs out. Run `sudo loginctl enable-linger {$user}` to keep it running.");
            }
        }
        $this->newLine();
        $this->line('  Restart it from any shell: <info>php artisan droids:service restart</info>');
        $this->line('  Watch it work:             <info>php artisan droids:service logs --follow</info>');
        $this->line('  Run install again after you change PATH, PHP or move the checkout.');

        return self::SUCCESS;
    }

    private function status(WorkerService $service): int
    {
        $this->line($service->status());

        return self::SUCCESS;
    }

    private function logs(WorkerService $service): int
    {
        $process = new Process($service->logsCommand(max(1, (int) $this->option('lines')), (bool) $this->option('follow')));
        $process->setTimeout(null);

        return $process->run(fn (string $type, string $out) => $this->output->write($out));
    }

    private function done(callable $action, string $message): int
    {
        $action();
        $this->info($message);

        return self::SUCCESS;
    }

    private function unknown(string $action): int
    {
        $this->error("Unknown action \"{$action}\". Use install, start, stop, restart, status, logs or uninstall.");

        return self::FAILURE;
    }
}
