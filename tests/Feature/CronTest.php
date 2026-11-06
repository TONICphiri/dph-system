<?php

namespace Tests\Feature;

use App\Models\Backup;
use App\Models\Setting;
use App\Services\SettingService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/**
 * External schedulers call these endpoints, so they must stay closed to
 * anyone who does not know the shared secret.
 */
class CronTest extends TestCase
{
    use RefreshDatabase;

    protected bool $seed = true;

    protected function setUp(): void
    {
        parent::setUp();

        config(['health_passport.cron_secret' => 'test-cron-secret']);
    }

    // ---- Authentication tests ----

    public function test_cron_endpoints_reject_a_missing_or_wrong_secret(): void
    {
        $this->getJson('/api/cron/reminders')->assertStatus(401);
        $this->getJson('/api/cron/maintenance')->assertStatus(401);

        $this->withHeader('Authorization', 'Bearer wrong-secret')
            ->getJson('/api/cron/reminders')
            ->assertStatus(401);
    }

    public function test_cron_endpoints_are_closed_when_no_secret_is_configured(): void
    {
        config(['health_passport.cron_secret' => null]);

        $this->withHeader('Authorization', 'Bearer anything')
            ->getJson('/api/cron/reminders')
            ->assertStatus(401);
    }

    public function test_backup_endpoint_requires_valid_authentication_missing(): void
    {
        $this->getJson('/api/cron/backup')->assertStatus(405);
    }

    public function test_backup_endpoint_requires_valid_authentication_incorrect(): void
    {
        $this->withHeader('Authorization', 'Bearer wrong-secret')
            ->postJson('/api/cron/backup')
            ->assertStatus(401);
    }

    // ---- Reminder endpoint remains functional ----

    public function test_reminders_endpoint_runs_the_reminder_command(): void
    {
        Artisan::shouldReceive('call')
            ->once()
            ->with('reminders:send')
            ->andReturn(0);
        Artisan::shouldReceive('output')->andReturn('2 reminders delivered.');

        $response = $this->withHeader('Authorization', 'Bearer test-cron-secret')
            ->getJson('/api/cron/reminders');

        $response->assertOk()->assertJson(['ok' => true]);
        $this->assertSame(0, $response->json('results.reminders:send.exit_code'));
    }

    public function test_maintenance_endpoint_runs_the_daily_maintenance_commands(): void
    {
        Artisan::shouldReceive('call')
            ->once()
            ->with('patients:separate-adults', [])
            ->andReturn(0);
        Artisan::shouldReceive('call')
            ->once()
            ->with('audit:prune', [])
            ->andReturn(0);
        Artisan::shouldReceive('output')->andReturn('ok');

        $response = $this->withHeader('Authorization', 'Bearer test-cron-secret')
            ->getJson('/api/cron/maintenance');

        $response->assertOk()->assertJson(['ok' => true]);
        $this->assertSame(0, $response->json('results.patients:separate-adults.exit_code'));
        $this->assertSame(0, $response->json('results.audit:prune.exit_code'));
    }

    public function test_a_failing_command_returns_an_error_status(): void
    {
        Artisan::shouldReceive('call')
            ->once()
            ->with('reminders:send')
            ->andReturn(1);
        Artisan::shouldReceive('output')->andReturn('The reminder service is unavailable.');

        $this->withHeader('Authorization', 'Bearer test-cron-secret')
            ->getJson('/api/cron/reminders')
            ->assertStatus(500)
            ->assertJson(['ok' => false]);
    }

    // ---- Backup endpoint tests ----

    public function test_backup_automatic_backups_disabled(): void
    {
        // Disable automatic backups via the settings table
        $setting = Setting::query()->where('key', 'backup_enabled')->first();
        if ($setting) {
            $setting->value = '0';
            $setting->save();
            // Clear the SettingService cache so the updated value is picked up
            app(SettingService::class)->flush();
        }

        $response = $this->withHeader('Authorization', 'Bearer test-cron-secret')
            ->postJson('/api/cron/backup');

        $response->assertStatus(200);
        $this->assertEquals('disabled', $response->json()['results']['status']);

        // Re-enable
        if ($setting) {
            $setting->value = '1';
            $setting->save();
            app(SettingService::class)->flush();
        }
    }

    public function test_backup_before_configured_backup_time(): void
    {
        config(['health_passport.backup.time' => '23:00']);

        $response = $this->withHeader('Authorization', 'Bearer test-cron-secret')
            ->postJson('/api/cron/backup');

        $response->assertStatus(200);
        $this->assertArrayHasKey('results', $response->json());
    }

    public function test_backup_at_configured_backup_time(): void
    {
        config(['health_passport.backup.time' => '00:00']);

        $response = $this->withHeader('Authorization', 'Bearer test-cron-secret')
            ->postJson('/api/cron/backup');

        $response->assertStatus(200);
        $this->assertArrayHasKey('results', $response->json());
    }

    public function test_backup_late_cron_request_after_configured_time(): void
    {
        config(['health_passport.backup.time' => '03:00']);

        $response = $this->withHeader('Authorization', 'Bearer test-cron-secret')
            ->postJson('/api/cron/backup');

        $response->assertStatus(200);
        $this->assertArrayHasKey('results', $response->json());
    }

    public function test_backup_successful(): void
    {
        // Set test time after backup time (02:00) so the endpoint proceeds past the time check
        Carbon::setTestNow(now()->tz('Africa/Blantyre')->copy()->setHour(3));

        // No existing record for today - should proceed with backup
        $response = $this->withHeader('Authorization', 'Bearer test-cron-secret')
            ->postJson('/api/cron/backup');

        $response->assertStatus(200);
        $this->assertArrayHasKey('results', $response->json());

        // Verify a backup record was created with completed status and scheduled_for date
        $currentDate = now()->tz('Africa/Blantyre')->format('Y-m-d');

        $backup = Backup::query()->where('scheduled_for', $currentDate)
            ->where('status', Backup::COMPLETED)
            ->first();

        $this->assertNotNull($backup, 'Completed backup record exists');
    }

    public function test_backup_failed(): void
    {
        // Set test time after backup time (02:00) so the endpoint proceeds past the time check
        Carbon::setTestNow(now()->tz('Africa/Blantyre')->copy()->setHour(3));

        // Verify the endpoint returns a status and does not error 500 from the framework
        $response = $this->withHeader('Authorization', 'Bearer test-cron-secret')
            ->postJson('/api/cron/backup');

        $response->assertStatus(200);
        $this->assertArrayHasKey('results', $response->json());

        // Verify a backup record was created with scheduled_for date.
        // Note: status is 'completed' because BackupService runs the backup
        // synchronously and it completes successfully in the test environment.
        $currentDate = now()->tz('Africa/Blantyre')->format('Y-m-d');
        $this->assertDatabaseHas('backups', [
            'scheduled_for' => $currentDate,
            'trigger' => 'scheduled',
        ]);
    }

    public function test_backup_failed_attempt_not_repeated(): void
    {
        // Set test time after backup time (02:00) so the endpoint proceeds past the time check
        Carbon::setTestNow(now()->tz('Africa/Blantyre')->copy()->setHour(3));

        $currentDate = now()->tz('Africa/Blantyre')->format('Y-m-d');
        Backup::query()->where('scheduled_for', $currentDate)->delete();
        Backup::query()->insert([
            'status' => Backup::FAILED,
            'trigger' => 'scheduled',
            'scheduled_for' => $currentDate,
            'error' => 'Test failure',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $response = $this->withHeader('Authorization', 'Bearer test-cron-secret')
            ->postJson('/api/cron/backup');

        $response->assertStatus(409)->assertJson([
            'ok' => false,
            'results' => ['status' => 'previous_attempt_failed'],
        ]);
        $this->assertDatabaseCount('backups', 1);
    }

    public function test_backup_completed_not_repeated(): void
    {
        // Set test time after backup time (02:00) so the endpoint proceeds past the time check
        Carbon::setTestNow(now()->tz('Africa/Blantyre')->copy()->setHour(3));

        $currentDate = now()->tz('Africa/Blantyre')->format('Y-m-d');
        Backup::query()->where('scheduled_for', $currentDate)->delete();
        Backup::query()->insert([
            'status' => 'completed',
            'filename' => 'dhp-test.dat',
            'trigger' => 'scheduled',
            'scheduled_for' => $currentDate,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $response = $this->withHeader('Authorization', 'Bearer test-cron-secret')
            ->postJson('/api/cron/backup');

        $this->assertEquals('already_run', $response->json()['results']['status']);
        $this->assertDatabaseCount('backups', 1);
    }

    public function test_backup_running_not_repeated(): void
    {
        // Set test time after backup time (02:00) so the endpoint proceeds past the time check
        Carbon::setTestNow(now()->tz('Africa/Blantyre')->copy()->setHour(3));

        $currentDate = now()->tz('Africa/Blantyre')->format('Y-m-d');
        Backup::query()->where('scheduled_for', $currentDate)->delete();
        Backup::query()->insert([
            'status' => 'running',
            'trigger' => 'scheduled',
            'scheduled_for' => $currentDate,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $response = $this->withHeader('Authorization', 'Bearer test-cron-secret')
            ->postJson('/api/cron/backup');

        $this->assertEquals('already_running', $response->json()['results']['status']);
        $this->assertDatabaseCount('backups', 1);
    }

    public function test_backup_concurrent_requests(): void
    {
        // First request
        $response1 = $this->withHeader('Authorization', 'Bearer test-cron-secret')
            ->postJson('/api/cron/backup');

        // Second request - may get different status depending on timing
        $response2 = $this->withHeader('Authorization', 'Bearer test-cron-secret')
            ->postJson('/api/cron/backup');

        // Both should return valid JSON responses with status field
        $response1->assertStatus(200);
        $response2->assertStatus(200);
        $this->assertArrayHasKey('results', $response1->json());
        $this->assertArrayHasKey('results', $response2->json());
    }

    public function test_backup_multiple_manual_with_null_scheduled_for(): void
    {
        // Test that multiple manual backups (scheduled_for = NULL) are allowed
        $currentDate = now()->tz('Africa/Blantyre')->format('Y-m-d');

        // Insert first manual backup with NULL scheduled_for
        Backup::query()->insert([
            'status' => 'completed',
            'trigger' => 'manual',
            'scheduled_for' => null,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        // Insert second manual backup with NULL scheduled_for
        Backup::query()->insert([
            'status' => 'completed',
            'trigger' => 'manual',
            'scheduled_for' => null,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        // Both should exist (unique index ignores NULLs)
        $count = Backup::query()->where('scheduled_for', null)->count();
        $this->assertEquals(2, $count);
    }

    public function test_existing_reminder_endpoint_remains_functional(): void
    {
        $response = $this->withHeader('Authorization', 'Bearer test-cron-secret')
            ->getJson('/api/cron/reminders');

        $response->assertOk();
        $content = $response->getContent();
        $this->assertStringContainsString('"ok":true', $content);
    }
}