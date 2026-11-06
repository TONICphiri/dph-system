<?php

namespace App\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Artisan;
use App\Models\Backup;
use App\Services\BackupService;
use App\Services\SettingService;
use Illuminate\Support\Carbon;

/**
 * Background work for hosts that cannot run a system scheduler. An external
 * cron calls these endpoints with the shared secret; servers with cron should
 * use `php artisan schedule:run` instead.
 */
class CronController extends Controller
{
    public function reminders(Request $request): JsonResponse
    {
        $this->authorizeCron($request);

        $exitCode = Artisan::call('reminders:send');

        return $this->result([
            'reminders:send' => [
                'exit_code' => $exitCode,
                'output' => trim(Artisan::output()),
            ],
        ], $exitCode === 0);
    }

    public function maintenance(Request $request): JsonResponse
    {
        $this->authorizeCron($request);

        $results = [];
        $ok = true;

        foreach ([
            'patients:separate-adults' => [],
            'audit:prune' => [],
        ] as $command => $arguments) {
            $exitCode = Artisan::call($command, $arguments);

            $results[$command] = [
                'exit_code' => $exitCode,
                'output' => trim(Artisan::output()),
            ];

            $ok = $ok && $exitCode === 0;
        }

        return $this->result($results, $ok);
    }

    public function backup(Request $request): JsonResponse
    {
        $this->authorizeCron($request);

        $settings = app(SettingService::class);

        if ($settings->get('backup_enabled', '1') !== '1') {
            return $this->result(['status' => 'disabled'], true);
        }

        $backupTime = (string) $settings->get('backup_time', '02:00');
        if (! preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $backupTime)) {
            $backupTime = '02:00';
        }

        $now = now()->tz('Africa/Blantyre');
        $currentDate = $now->format('Y-m-d');
        $due = Carbon::parse($currentDate.' '.$backupTime, 'Africa/Blantyre');

        if ($now->lt($due)) {
            return $this->result(['status' => 'not_yet'], true);
        }

        $backups = app(BackupService::class);
        $existing = $backups->existingScheduled($currentDate);

        if ($existing) {
            return $this->existingStatus($existing);
        }

        try {
            $outcome = $backups->runScheduled();
            $backup = $outcome['backup'];

            if ($backup->status === Backup::COMPLETED) {
                return $this->result([
                    'status' => $outcome['created'] ? 'run' : 'already_run',
                    'scheduled_for' => $currentDate,
                ], true);
            }

            if (! $outcome['created']) {
                return $this->existingStatus($backup);
            }

            return $this->result(['status' => 'failed'], false);
        } catch (\Illuminate\Database\QueryException $e) {
            if (! BackupService::isScheduledForDuplicate($e)) {
                throw $e;
            }

            $existing = $backups->existingScheduled($currentDate);

            if ($existing) {
                return $this->existingStatus($existing);
            }

            throw $e;
        }
    }

    private function existingStatus(Backup $existing): JsonResponse
    {
        return match ($existing->status) {
            Backup::COMPLETED => $this->result(['status' => 'already_run'], true),
            Backup::FAILED => $this->result([
                'status' => 'previous_attempt_failed',
                'error' => $existing->error ?: 'The previous scheduled backup failed.',
            ], false, 409),
            default => $this->result(['status' => 'already_running'], true),
        };
    }

    private function authorizeCron(Request $request): void
    {
        $secret = (string) config('health_passport.cron_secret');

        abort_unless(
            $secret !== '' && hash_equals($secret, (string) $request->bearerToken()),
            401,
            'The cron secret is missing or incorrect.',
        );
    }

    /**
     * @param  array<string, array{exit_code: int, output: string}>  $results
     */
    private function result(array $results, bool $ok, ?int $failureStatus = null): JsonResponse
    {
        return response()->json([
            'ok' => $ok,
            'results' => $results,
        ], $ok ? 200 : ($failureStatus ?? 500));
    }
}
