<?php

namespace Tests\Feature;

use App\Worker\Service;
use Illuminate\Process\PendingProcess;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;
use Tests\TestCase;

class ServiceTest extends TestCase
{
    private string $home;

    protected function setUp(): void
    {
        parent::setUp();
        $this->home = sys_get_temp_dir().'/droids-service-test-'.uniqid();
        File::ensureDirectoryExists($this->home);
        config(['droids.worker.server' => 'https://droids.test', 'droids.worker.token' => 'dw_test']);
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->home);
        parent::tearDown();
    }

    private function on(string $os): Service
    {
        $service = new Service($os, $this->home);
        $this->app->instance(Service::class, $service);

        return $service;
    }

    private function assertRan(string $command): void
    {
        Process::assertRan(fn (PendingProcess $p) => implode(' ', (array) $p->command) === $command);
    }

    public function test_the_systemd_unit_runs_the_worker_from_the_checkout(): void
    {
        $unit = $this->on('Linux')->definition('/usr/bin/php8.5', '/home/v/My Droids', '/home/v/.local/bin:/usr/bin');

        $this->assertStringContainsString('ExecStart="/usr/bin/php8.5" "/home/v/My Droids/artisan" droids:work', $unit);
        $this->assertStringContainsString('WorkingDirectory=/home/v/My Droids', $unit);
        $this->assertStringContainsString('Environment="PATH=/home/v/.local/bin:/usr/bin"', $unit);
        $this->assertStringContainsString('Restart=always', $unit);
        $this->assertStringContainsString('KillMode=mixed', $unit);
        $this->assertStringStartsWith('[Unit]', $unit);
    }

    public function test_the_launchd_plist_is_valid_and_keeps_the_worker_alive(): void
    {
        $plist = $this->on('Darwin')->definition('/opt/homebrew/bin/php', '/Users/v/code/droids & co', '/opt/homebrew/bin:/usr/bin');

        $xml = simplexml_load_string($plist);
        $this->assertNotFalse($xml);
        $this->assertStringContainsString('<string>com.droids.worker</string>', $plist);
        $this->assertStringContainsString('<string>/Users/v/code/droids &amp; co/artisan</string>', $plist);
        $this->assertStringContainsString('<key>KeepAlive</key>', $plist);
        $this->assertStringContainsString("<string>{$this->home}/.droids/worker.log</string>", $plist);
    }

    public function test_install_writes_the_unit_and_starts_it_with_systemd(): void
    {
        Process::fake(['*show-user*' => Process::result('yes'), '*' => Process::result()]);
        $service = $this->on('Linux');

        $this->artisan('droids:service install --php=/usr/bin/php')->assertSuccessful()
            ->expectsOutputToContain('php artisan droids:service restart');

        $this->assertFileExists("{$this->home}/.config/systemd/user/droids-worker.service");
        $this->assertSame($service->file(), "{$this->home}/.config/systemd/user/droids-worker.service");
        $this->assertRan('systemctl --user daemon-reload');
        $this->assertRan('systemctl --user enable droids-worker');
        $this->assertRan('systemctl --user restart droids-worker');
        Process::assertDidntRun(fn (PendingProcess $p) => str_starts_with(implode(' ', (array) $p->command), 'loginctl enable-linger'));
    }

    public function test_install_turns_on_lingering_so_the_worker_outlives_the_ssh_session(): void
    {
        Process::fake(['*show-user*' => Process::result('no'), '*' => Process::result()]);
        $this->on('Linux');

        $this->artisan('droids:service install')->assertSuccessful();

        Process::assertRan(fn (PendingProcess $p) => str_starts_with(implode(' ', (array) $p->command), 'loginctl enable-linger'));
        $this->assertRan('systemctl --user restart droids-worker');
    }

    public function test_restart_on_macos_kicks_the_running_agent(): void
    {
        Process::fake();
        $this->on('Darwin');
        File::ensureDirectoryExists("{$this->home}/Library/LaunchAgents");
        File::put("{$this->home}/Library/LaunchAgents/com.droids.worker.plist", '<plist/>');

        $this->artisan('droids:service restart')->assertSuccessful();

        $this->assertRan('launchctl kickstart -k gui/'.posix_getuid().'/com.droids.worker');
    }

    public function test_restart_before_install_explains_what_to_do(): void
    {
        Process::fake();
        $this->on('Linux');

        $this->artisan('droids:service restart')->assertFailed()
            ->expectsOutputToContain('php artisan droids:service install');
        Process::assertNothingRan();
    }

    public function test_other_systems_are_told_to_use_droids_work(): void
    {
        $this->on('Windows');

        $this->artisan('droids:service install')->assertFailed()->expectsOutputToContain('php artisan droids:work');
    }
}
