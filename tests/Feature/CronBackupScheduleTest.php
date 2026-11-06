<?php

namespace Tests\Feature;

use App\Models\Backup;
use App\Enums\RoleName;
use App\Enums\UserStatus;
use App\Models\User;
use App\Notifications\BackupNotification;
use App\Services\BackupService;
use App\Services\SettingService;
use Illuminate\Contracts\Notifications\Dispatcher;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Schedule;
use Illuminate\Support\Facades\Storage;
use Mockery;
use RuntimeException;
use Tests\TestCase;

/**
 * Scheduled backup rules of POST /api/cron/backup. The clock is frozen on
 * 5 November 2026 in Malawi time (Africa/Blantyre) for every test.
 */
class CronBackupScheduleTest extends TestCase
{
    use RefreshDatabase;

    protected bool $seed = true;

    protected function setUp(): void
    {
        parent::setUp();

        config(['health_passport.cron_secret' => 'test-cron-secret']);
        Storage::fake('local');
        Notification::fake();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    private function at(string $time): void
    {
        Carbon::setTestNow(Carbon::parse('2026-11-05 '.$time.':00', 'Africa/Blantyre'));
    }

    private function configure(string $time, string $enabled = '1'): void
    {
        app(SettingService::class)->update(['backup_time' => $time, 'backup_enabled' => $enabled]);
    }

    private function callBackup()
    {
        return $this->withHeader('Authorization', 'Bearer test-cron-secret')
            ->postJson('/api/cron/backup');
    }

    private function duplicateError(string $key): QueryException
    {
        $message = "Duplicate entry '2026-11-05' for key '{$key}'";
        $pdo = new \PDOException("SQLSTATE[23000]: Integrity constraint violation: 1062 {$message}");
        $pdo->errorInfo = ['23000', 1062, $message];

        return new QueryException(
            'mysql',
            'insert into `backups` (`scheduled_for`) values (?)',
            ['2026-11-05'],
            $pdo
        );
    }

    // ---- Time rules ----

    public function test_backup_runs_after_the_configured_time(): void
    {
        $this->configure('02:00');
        $this->at('09:30');

        $this->callBackup()
            ->assertOk()
            ->assertJsonPath('results.status', 'run');

        $this->assertDatabaseHas('backups', [
            'scheduled_for' => '2026-11-05',
            'status' => Backup::COMPLETED,
            'trigger' => 'scheduled',
        ]);
    }

    public function test_backup_waits_before_the_configured_time(): void
    {
        $this->configure('02:00');
        $this->at('01:59');

        $this->callBackup()
            ->assertOk()
            ->assertJsonPath('results.status', 'not_yet');

        $this->assertDatabaseCount('backups', 0);
    }

    public function test_a_malformed_stored_time_falls_back_to_0200(): void
    {
        // "2:00" has no leading zero. Compared as text it would sort after "09:30".
        $this->configure('2:00');
        $this->at('09:30');

        $this->callBackup()
            ->assertOk()
            ->assertJsonPath('results.status', 'run');
    }

    public function test_the_backup_date_follows_malawi_time_near_midnight(): void
    {
        // 00:30 in Malawi is still the previous day in UTC.
        $this->configure('00:15');
        $this->at('00:30');

        $this->callBackup()
            ->assertOk()
            ->assertJsonPath('results.status', 'run')
            ->assertJsonPath('results.scheduled_for', '2026-11-05');

        $this->assertDatabaseHas('backups', ['scheduled_for' => '2026-11-05']);
    }

    // ---- Existing rows ----

    public function test_a_stale_running_row_is_marked_failed(): void
    {
        $this->configure('02:00');

        $this->at('02:30');
        $row = Backup::create([
            'status' => Backup::RUNNING,
            'trigger' => 'scheduled',
            'scheduled_for' => '2026-11-05',
        ]);

        $this->at('03:00');

        $this->callBackup()
            ->assertStatus(409)
            ->assertJsonPath('results.status', 'previous_attempt_failed');

        $this->assertSame(Backup::FAILED, $row->fresh()->status);
        $this->assertStringContainsString('did not finish within 10 minutes', $row->fresh()->error);
        $admin = User::query()->active()->role(RoleName::SystemAdmin->value)->firstOrFail();
        Notification::assertSentTo($admin, BackupNotification::class);
        Notification::assertSentToTimes($admin, BackupNotification::class, 1);

        $this->callBackup()->assertStatus(409);
        Notification::assertSentToTimes($admin, BackupNotification::class, 1);
    }

    public function test_a_recent_running_row_blocks_a_second_run(): void
    {
        $this->configure('02:00');

        $this->at('02:55');
        $row = Backup::create([
            'status' => Backup::RUNNING,
            'trigger' => 'scheduled',
            'scheduled_for' => '2026-11-05',
        ]);

        $this->at('03:00');

        $this->callBackup()
            ->assertOk()
            ->assertJsonPath('results.status', 'already_running');

        $this->assertSame(Backup::RUNNING, $row->fresh()->status);
    }

    // ---- Duplicate-key handling ----

    public function test_a_scheduled_for_duplicate_returns_the_existing_status(): void
    {
        $this->configure('02:00');
        $this->at('03:00');

        $this->mock(BackupService::class, function ($mock) {
            $mock->shouldReceive('existingScheduled')->once()->with('2026-11-05')->andReturn(null);
            $mock->shouldReceive('existingScheduled')->once()->with('2026-11-05')->andReturnUsing(
                fn () => Backup::query()->where('scheduled_for', '2026-11-05')->first()
            );
            $mock->shouldReceive('runScheduled')->once()->andReturnUsing(function () {
                // Another request wins the race and saves today's backup first.
                Backup::create([
                    'status' => Backup::COMPLETED,
                    'trigger' => 'scheduled',
                    'scheduled_for' => '2026-11-05',
                ]);

                throw $this->duplicateError('backups.backups_scheduled_for_unique');
            });
        });

        $this->callBackup()
            ->assertOk()
            ->assertJsonPath('results.status', 'already_run');
    }

    public function test_a_duplicate_on_another_key_is_rethrown(): void
    {
        $this->configure('02:00');
        $this->at('03:00');
        $this->withoutExceptionHandling();
        $this->expectException(QueryException::class);

        $this->mock(BackupService::class, function ($mock) {
            $mock->shouldReceive('existingScheduled')->once()->with('2026-11-05')->andReturn(null);
            $mock->shouldReceive('runScheduled')->once()->andReturnUsing(function () {
                Backup::create([
                    'status' => Backup::COMPLETED,
                    'trigger' => 'scheduled',
                    'scheduled_for' => '2026-11-05',
                ]);

                throw $this->duplicateError('backups.some_other_unique');
            });
        });

        $this->callBackup();
    }

    // ---- Failure path ----

    public function test_a_failed_backup_is_recorded_and_not_retried_the_same_day(): void
    {
        $this->configure('02:00');
        $this->at('03:00');

        $failing = Mockery::mock(Filesystem::class);
        $failing->shouldIgnoreMissing();
        $failing->shouldReceive('writeStream')->andThrow(new \RuntimeException('disk full'));
        Storage::set('failing', $failing);
        config(['health_passport.backup.disk' => 'failing']);

        $this->callBackup()
            ->assertStatus(500)
            ->assertJsonPath('results.status', 'failed');

        $this->assertDatabaseHas('backups', [
            'scheduled_for' => '2026-11-05',
            'trigger' => 'scheduled',
            'status' => Backup::FAILED,
        ]);

        // A second ping the same day must not start another backup.
        $this->callBackup()
            ->assertStatus(409)
            ->assertJsonPath('results.status', 'previous_attempt_failed');

        $this->assertDatabaseCount('backups', 1);
    }

    public function test_scheduler_uses_the_current_database_backup_time(): void
    {
        $this->configure('03:00');
        $this->at('02:59');
        Artisan::shouldReceive('call')->once()->with('backup:run --scheduled')->andReturn(0);

        $event = collect(Schedule::events())->first(
            fn ($event) => $event->getSummaryForDisplay() === 'scheduled-backup'
        );
        $this->assertNotNull($event);

        $event->run(app());
        $this->at('03:00');
        $event->run(app());
    }

    public function test_disabled_database_setting_prevents_scheduler_execution(): void
    {
        $this->configure('02:00', '0');
        $this->at('03:00');
        Artisan::shouldReceive('call')->never();

        $event = collect(Schedule::events())->first(
            fn ($event) => $event->getSummaryForDisplay() === 'scheduled-backup'
        );
        $this->assertNotNull($event);

        $event->run(app());
    }

    public function test_cli_and_http_paths_do_not_create_duplicate_daily_records(): void
    {
        $this->configure('02:00');
        $this->at('03:00');

        $this->callBackup()->assertOk()->assertJsonPath('results.status', 'run');
        $this->artisan('backup:run --scheduled')->assertExitCode(0);

        $this->assertDatabaseCount('backups', 1);
        $this->assertDatabaseHas('backups', [
            'scheduled_for' => '2026-11-05',
            'trigger' => 'scheduled',
            'status' => Backup::COMPLETED,
        ]);
    }

    public function test_cli_and_http_paths_handle_an_existing_failed_backup_consistently(): void
    {
        $this->configure('02:00');
        $this->at('03:00');
        Backup::create([
            'status' => Backup::FAILED,
            'trigger' => 'scheduled',
            'scheduled_for' => '2026-11-05',
            'error' => 'Previous scheduled backup failed.',
        ]);

        $this->artisan('backup:run --scheduled')->assertExitCode(1);
        $this->callBackup()
            ->assertStatus(409)
            ->assertJsonPath('ok', false)
            ->assertJsonPath('results.status', 'previous_attempt_failed');

        $this->assertDatabaseCount('backups', 1);
    }

    public function test_cli_stale_run_transition_notifies_once_and_http_observes_failure(): void
    {
        $this->configure('02:00');
        $this->at('02:30');
        $row = Backup::create([
            'status' => Backup::RUNNING,
            'trigger' => 'scheduled',
            'scheduled_for' => '2026-11-05',
        ]);
        $this->at('03:00');

        $this->artisan('backup:run --scheduled')->assertExitCode(1);

        $this->assertSame(Backup::FAILED, $row->fresh()->status);
        $admin = User::query()->active()->role(RoleName::SystemAdmin->value)->firstOrFail();
        Notification::assertSentToTimes($admin, BackupNotification::class, 1);

        $this->callBackup()->assertStatus(409);
        Notification::assertSentToTimes($admin, BackupNotification::class, 1);
        $this->assertDatabaseCount('backups', 1);
    }

    public function test_manual_backup_ignores_scheduled_settings(): void
    {
        $this->configure('23:59', '0');
        $this->at('03:00');
        $admin = User::query()->active()->role(RoleName::SystemAdmin->value)->firstOrFail();

        $this->actingAs($admin)->post(route('admin.backups.store'))->assertSessionHas('success');

        $this->assertDatabaseHas('backups', [
            'trigger' => 'manual',
            'scheduled_for' => null,
            'status' => Backup::COMPLETED,
        ]);
    }

    public function test_notification_failure_for_one_administrator_does_not_change_backup_or_block_another(): void
    {
        $first = User::query()->active()->role(RoleName::SystemAdmin->value)->firstOrFail();
        $second = User::query()->create([
            'name' => 'Second System Administrator',
            'email' => 'second-system-admin@example.test',
            'password' => 'test-password',
            'status' => UserStatus::Active,
        ]);
        $second->assignRole(RoleName::SystemAdmin->value);

        $dispatcher = Mockery::mock(Dispatcher::class);
        $recipients = [];
        $dispatcher->shouldReceive('send')->twice()->andReturnUsing(
            function ($notifiable, $notification) use ($first, &$recipients): void {
                $recipients[] = $notifiable->id;

                if ($notifiable->id === $first->id) {
                    throw new RuntimeException('Simulated notification delivery failure.');
                }
            }
        );
        $this->app->instance(Dispatcher::class, $dispatcher);

        $backup = app(BackupService::class)->run('manual');

        $this->assertSame(Backup::COMPLETED, $backup->fresh()->status);
        $this->assertNull($backup->fresh()->error);
        $this->assertContains($second->id, $recipients);
    }
}
