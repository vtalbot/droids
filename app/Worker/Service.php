<?php

namespace App\Worker;

use Illuminate\Contracts\Process\ProcessResult;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;
use RuntimeException;

/**
 * Runs `droids:work` as a background service of the signed-in user: a systemd
 * user unit on Linux, a launchd agent on macOS. Either one starts at boot (or
 * login), comes back if the worker crashes, and can be restarted from any shell.
 */
class Service
{
    public const NAME = 'droids-worker';

    public const LABEL = 'com.droids.worker';

    public function __construct(
        public readonly string $os = PHP_OS_FAMILY,
        private ?string $home = null,
    ) {
        $this->home ??= rtrim((string) ($_SERVER['HOME'] ?? getenv('HOME') ?: ''), '/');
    }

    public function supported(): bool
    {
        return $this->os === 'Linux' || $this->os === 'Darwin';
    }

    public function systemd(): bool
    {
        return $this->os === 'Linux';
    }

    /** Where the unit or plist file lives. */
    public function file(): string
    {
        return $this->systemd()
            ? "{$this->home}/.config/systemd/user/".self::NAME.'.service'
            : "{$this->home}/Library/LaunchAgents/".self::LABEL.'.plist';
    }

    /** The launchd log (systemd logs to the journal). */
    public function log(): string
    {
        return "{$this->home}/.droids/worker.log";
    }

    /** The unit or plist that starts `php artisan droids:work` from the checkout. */
    public function definition(string $php, string $base, string $path): string
    {
        return $this->systemd() ? $this->unit($php, $base, $path) : $this->plist($php, $base, $path);
    }

    private function unit(string $php, string $base, string $path): string
    {
        $esc = fn (string $v) => str_replace('%', '%%', $v); // systemd expands %-specifiers
        $q = fn (string $v) => '"'.addcslashes($esc($v), '"\\').'"';

        // KillMode=mixed sends SIGTERM to the worker only, so it can stop the agent itself
        // and hand the run back to the queue before systemd kills what is left.
        return <<<UNIT
            [Unit]
            Description=Droids worker (php artisan droids:work)

            [Service]
            Type=simple
            WorkingDirectory={$esc($base)}
            ExecStart={$q($php)} {$q($base.'/artisan')} droids:work
            Environment={$q('PATH='.$path)}
            Restart=always
            RestartSec=10
            KillMode=mixed
            TimeoutStopSec=90

            [Install]
            WantedBy=default.target

            UNIT;
    }

    private function plist(string $php, string $base, string $path): string
    {
        $x = fn (string $v) => htmlspecialchars($v, ENT_XML1 | ENT_QUOTES);
        $label = self::LABEL;

        return <<<PLIST
            <?xml version="1.0" encoding="UTF-8"?>
            <!DOCTYPE plist PUBLIC "-//Apple//DTD PLIST 1.0//EN" "http://www.apple.com/DTDs/PropertyList-1.0.dtd">
            <plist version="1.0">
            <dict>
                <key>Label</key>
                <string>{$label}</string>
                <key>ProgramArguments</key>
                <array>
                    <string>{$x($php)}</string>
                    <string>{$x($base.'/artisan')}</string>
                    <string>droids:work</string>
                </array>
                <key>WorkingDirectory</key>
                <string>{$x($base)}</string>
                <key>EnvironmentVariables</key>
                <dict>
                    <key>PATH</key>
                    <string>{$x($path)}</string>
                    <key>HOME</key>
                    <string>{$x($this->home)}</string>
                </dict>
                <key>RunAtLoad</key>
                <true/>
                <key>KeepAlive</key>
                <true/>
                <key>ThrottleInterval</key>
                <integer>10</integer>
                <key>ExitTimeOut</key>
                <integer>90</integer>
                <key>StandardOutPath</key>
                <string>{$x($this->log())}</string>
                <key>StandardErrorPath</key>
                <string>{$x($this->log())}</string>
            </dict>
            </plist>

            PLIST;
    }

    /** Write the definition and start the worker (restarting it if it was already running). */
    public function install(string $php, string $base, string $path): void
    {
        File::ensureDirectoryExists(dirname($this->file()));
        File::ensureDirectoryExists(dirname($this->log()));
        File::put($this->file(), $this->definition($php, $base, $path));

        if ($this->systemd()) {
            $this->must(['systemctl', '--user', 'daemon-reload']);
            $this->must(['systemctl', '--user', 'enable', self::NAME]);
            $this->must(['systemctl', '--user', 'restart', self::NAME]);

            return;
        }
        $this->run(['launchctl', 'bootout', $this->target()]); // not loaded yet is fine
        $this->must(['launchctl', 'bootstrap', $this->domain(), $this->file()]);
    }

    public function uninstall(): void
    {
        if ($this->systemd()) {
            $this->run(['systemctl', '--user', 'disable', '--now', self::NAME]);
            File::delete($this->file());
            $this->run(['systemctl', '--user', 'daemon-reload']);

            return;
        }
        $this->run(['launchctl', 'bootout', $this->target()]);
        File::delete($this->file());
    }

    public function start(): void
    {
        $this->installed();
        if ($this->systemd()) {
            $this->must(['systemctl', '--user', 'start', self::NAME]);

            return;
        }
        if (! $this->loaded()) {
            $this->must(['launchctl', 'bootstrap', $this->domain(), $this->file()]);
        }
    }

    public function stop(): void
    {
        $this->installed();
        if ($this->systemd()) {
            $this->must(['systemctl', '--user', 'stop', self::NAME]);

            return;
        }
        // KeepAlive would bring a killed worker straight back, so unload it until the next start.
        if ($this->loaded()) {
            $this->must(['launchctl', 'bootout', $this->target()]);
        }
    }

    public function restart(): void
    {
        $this->installed();
        if ($this->systemd()) {
            $this->must(['systemctl', '--user', 'restart', self::NAME]);

            return;
        }
        $this->loaded()
            ? $this->must(['launchctl', 'kickstart', '-k', $this->target()])
            : $this->must(['launchctl', 'bootstrap', $this->domain(), $this->file()]);
    }

    /** What the service manager says about the worker. */
    public function status(): string
    {
        $this->installed();
        $result = $this->systemd()
            ? $this->run(['systemctl', '--user', 'status', self::NAME, '--no-pager', '--lines=0'])
            : $this->run(['launchctl', 'print', $this->target()]);
        $out = trim($result->output()."\n".$result->errorOutput());

        if ($this->systemd()) {
            return $out;
        }
        if (! $this->loaded()) {
            return 'Stopped (run `php artisan droids:service start`).';
        }
        preg_match('/^\s*state = (.+)$/m', $out, $state);
        preg_match('/^\s*pid = (\d+)$/m', $out, $pid);
        preg_match('/^\s*last exit code = (.+)$/m', $out, $exit);

        return trim(($state[1] ?? 'loaded').(isset($pid[1]) ? " (pid {$pid[1]})" : '').(isset($exit[1]) ? ", last exit code {$exit[1]}" : ''));
    }

    /** @return list<string> the command that shows (and follows) the worker's output */
    public function logsCommand(int $lines, bool $follow): array
    {
        return $this->systemd()
            ? ['journalctl', '--user', '-u', self::NAME, '-n', (string) $lines, '--no-pager', ...($follow ? ['-f'] : [])]
            : ['tail', '-n', (string) $lines, ...($follow ? ['-f'] : []), $this->log()];
    }

    /** systemd user services stop at logout unless lingering is on. */
    public function lingering(string $user): ?bool
    {
        if (! $this->systemd()) {
            return null;
        }
        $result = $this->run(['loginctl', 'show-user', $user, '--property=Linger', '--value']);

        return $result->successful() ? trim($result->output()) === 'yes' : null;
    }

    public function enableLinger(string $user): bool
    {
        return $this->run(['loginctl', 'enable-linger', $user])->successful();
    }

    private function loaded(): bool
    {
        return $this->run(['launchctl', 'print', $this->target()])->successful();
    }

    private function domain(): string
    {
        $uid = function_exists('posix_getuid') ? posix_getuid() : (int) trim($this->run(['id', '-u'])->output());

        return "gui/{$uid}";
    }

    private function target(): string
    {
        return $this->domain().'/'.self::LABEL;
    }

    private function installed(): void
    {
        if (! File::exists($this->file())) {
            throw new RuntimeException('The worker service is not installed. Run `php artisan droids:service install` first.');
        }
    }

    /** @param list<string> $cmd */
    private function run(array $cmd): ProcessResult
    {
        return Process::timeout(120)->run($cmd);
    }

    /** @param list<string> $cmd */
    private function must(array $cmd): void
    {
        $result = $this->run($cmd);
        if (! $result->successful()) {
            throw new RuntimeException(implode(' ', $cmd).' failed: '.trim($result->errorOutput() ?: $result->output()));
        }
    }
}
