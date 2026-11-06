<?php

namespace App\Services;

use App\Enums\RoleName;
use App\Models\Backup;
use App\Models\User;
use App\Notifications\BackupNotification;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Spatie\Permission\PermissionRegistrar;
use Throwable;

/**
 * Makes and restores copies of the database.
 *
 * A backup is one file. The first line describes it. Every other line holds a
 * block of rows from one table, compressed and encrypted with the application
 * key, so the file is useless to anyone who does not also hold that key. The
 * last line marks the end, which lets a cut off file be recognised.
 *
 * Because it only reads and writes rows through the database layer, it works
 * on any database the application supports and needs no command line tools.
 */
class BackupService
{
    public const FORMAT = 'dhp-backup-1';

    public function __construct(private readonly SettingService $settings) {}

    public function run(string $trigger, ?User $by = null): Backup
    {
        return $this->runWithOutcome($trigger, $by)['backup'];
    }

    /**
     * Run the scheduled path and report whether this call created the record.
     *
     * @return array{backup: Backup, created: bool}
     */
    public function runScheduled(): array
    {
        return $this->runWithOutcome('scheduled', null);
    }

    /**
     * @return array{backup: Backup, created: bool}
     */
    private function runWithOutcome(string $trigger, ?User $by = null): array
    {
        $scheduledFor = null;
        if ($trigger === 'scheduled') {
            $scheduledFor = now()->tz('Africa/Blantyre')->format('Y-m-d');

            $existing = $this->existingScheduled($scheduledFor);

            if ($existing) {
                return ['backup' => $existing, 'created' => false];
            }
        }

        $disk = Storage::disk(config('health_passport.backup.disk'));
        $directory = config('health_passport.backup.directory');
        $filename = 'dhp-'.now()->format('Ymd-His').'.dhpbak';
        $path = "{$directory}/{$filename}";

        try {
            $backup = Backup::create([
                'status' => 'running',
                'trigger' => $trigger,
                'created_by' => $by?->id,
                'scheduled_for' => $scheduledFor,
            ]);
        } catch (QueryException $exception) {
            if ($scheduledFor === null || ! self::isScheduledForDuplicate($exception)) {
                throw $exception;
            }

            $existing = $this->existingScheduled($scheduledFor);

            if ($existing) {
                return ['backup' => $existing, 'created' => false];
            }

            throw $exception;
        }

        // The file is written locally first because an S3 disk has no local
        // path to fopen. It is then streamed to the configured disk, which
        // works for local storage as well as S3 and R2.
        $temporary = tempnam(sys_get_temp_dir(), 'dhp-backup-');

        try {
            if ($temporary === false) {
                throw new RuntimeException('A temporary file for the backup could not be created.');
            }

            $disk->makeDirectory($directory);
            $this->write($temporary);

            $handle = fopen($temporary, 'rb');

            if (! $handle) {
                throw new RuntimeException('The temporary backup file could not be read.');
            }

            try {
                $writeResult = $disk->writeStream($path, $handle);
            } finally {
                fclose($handle);
            }

            // Treat a false result from writeStream as upload failure
            if ($writeResult === false) {
                throw new RuntimeException('Cloudflare R2 upload failed: writeStream returned false');
            }

            // Verify the remote object exists and has the correct size
            if (! $disk->exists($path)) {
                throw new RuntimeException('Cloudflare R2 upload failed: remote object not found');
            }

            $remoteSize = $disk->size($path);
            $tempSize = filesize($temporary);
            if ($tempSize === false) {
                throw new RuntimeException('Cloudflare R2 upload failed: could not determine temporary file size');
            }
            if ($remoteSize !== $tempSize) {
                throw new RuntimeException(
                    'Cloudflare R2 upload failed: size mismatch (remote=' . $remoteSize . ' temp=' . $tempSize . ')'
                );
            }

            $backup->update([
                'filename' => $filename,
                'size_bytes' => $remoteSize,
                'status' => Backup::COMPLETED,
            ]);

            // Retention cleanup runs only after a successful backup
            try {
                $this->removeExpired();
            } catch (Throwable $e) {
                // A retention-cleanup failure must never change a successfully
                // completed backup to FAILED or delete its newly uploaded file.
                // Log and continue – the backup is still valid.
                report($e);
            }
        } catch (Throwable $exception) {
            report($exception);

            try {
                $disk->delete($path);
            } catch (Throwable) {
                // The upload may not have created anything to delete.
            }

            $backup->update(['status' => Backup::FAILED, 'error' => mb_substr($exception->getMessage(), 0, 500)]);
        } finally {
            if (is_string($temporary) && is_file($temporary)) {
                @unlink($temporary);
            }
        }

        $this->notifyAdministrators($backup->fresh());

        return ['backup' => $backup->fresh(), 'created' => true];
    }

    /**
     * Return today's scheduled backup, marking an abandoned run failed once.
     */
    public function existingScheduled(string $scheduledFor): ?Backup
    {
        $existing = Backup::query()->where('scheduled_for', $scheduledFor)->first();

        if (! $existing || $existing->status !== Backup::RUNNING
            || ! $existing->created_at
            || ! $existing->created_at->lt(now()->subMinutes(10))) {
            return $existing;
        }

        $updated = Backup::query()
            ->whereKey($existing->id)
            ->where('status', Backup::RUNNING)
            ->where('created_at', '<', now()->subMinutes(10))
            ->update([
                'status' => Backup::FAILED,
                'error' => 'The scheduled backup did not finish within 10 minutes.',
            ]);

        if ($updated > 0) {
            $existing->refresh();
            $this->notifyAdministrators($existing);

            return $existing;
        }

        return Backup::query()->whereKey($existing->id)->first();
    }

    public static function isScheduledForDuplicate(QueryException $exception): bool
    {
        $message = strtolower($exception->getMessage());
        $sqlState = (string) ($exception->errorInfo[0] ?? '');
        $driverCode = (int) ($exception->errorInfo[1] ?? 0);

        if ($driverCode === 1062 && str_contains($message, 'backups_scheduled_for_unique')) {
            return true;
        }

        if ($sqlState === '23505' && str_contains($message, 'backups_scheduled_for_unique')) {
            return true;
        }

        return $sqlState === '23000'
            && $driverCode === 19
            && str_contains($message, 'unique constraint failed: backups.scheduled_for');
    }

    /**
     * Replaces the data in the database with the contents of a backup file.
     * The database must already have the same structure, so run the migrations first.
     *
     * @return array<string, int> Rows restored for each table.
     */
    public function restore(string $absolutePath): array
    {
        $handle = fopen($absolutePath, 'rb');

        if (! $handle) {
            throw new RuntimeException('The backup file could not be opened.');
        }

        $meta = json_decode((string) fgets($handle), true);

        if (($meta['format'] ?? null) !== self::FORMAT) {
            fclose($handle);
            throw new RuntimeException('This is not a backup file made by this system.');
        }

        $restored = [];
        $finished = false;
        $tables = array_values(array_filter($meta['tables'] ?? [], fn ($table) => Schema::hasTable($table)));

        Schema::disableForeignKeyConstraints();

        try {
            DB::transaction(function () use ($handle, $tables, &$restored, &$finished) {
                if (DB::getDriverName() === 'sqlite') {
                    // SQLite cannot switch foreign keys off inside a transaction, but it can postpone the check.
                    DB::statement('PRAGMA defer_foreign_keys = ON');
                }

                // Everything is cleared first, so a cascading delete can never remove restored rows.
                foreach ($tables as $table) {
                    DB::table($table)->delete();
                }

                while (($line = fgets($handle)) !== false) {
                    $line = trim($line);

                    if ($line === '') {
                        continue;
                    }

                    if (str_starts_with($line, '{')) {
                        $finished = (json_decode($line, true)['end'] ?? false) === true;

                        continue;
                    }

                    $block = json_decode(gzuncompress(Crypt::decryptString($line)), true, 512, JSON_THROW_ON_ERROR);
                    $table = $block['table'];

                    if (! in_array($table, $tables, true)) {
                        continue;
                    }

                    if ($block['rows'] !== []) {
                        DB::table($table)->insert($block['rows']);
                    }

                    $restored[$table] = ($restored[$table] ?? 0) + count($block['rows']);
                }

                if (! $finished) {
                    throw new RuntimeException('The backup file is incomplete, so nothing was restored.');
                }
            });
        } finally {
            fclose($handle);
            Schema::enableForeignKeyConstraints();
        }

        $this->settings->flush();
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        return $restored;
    }

    public function path(Backup $backup): string
    {
        return config('health_passport.backup.directory').'/'.$backup->filename;
    }

    public function delete(Backup $backup): void
    {
        if ($backup->filename) {
            Storage::disk(config('health_passport.backup.disk'))->delete($this->path($backup));
        }

        $backup->delete();
    }

    private function write(string $file): void
    {
        $handle = fopen($file, 'wb');

        if (! $handle) {
            throw new RuntimeException('The backup file could not be created. Check that the storage folder is writable.');
        }

        try {
            $skip = config('health_passport.backup.skip_tables');
            $chunk = (int) config('health_passport.backup.chunk_rows');
            // Only this system's own tables are saved. A shared database may hold tables
            // from other projects, and those are neither ours to copy nor safe to read.
            $owned = $this->ownTables();
            // Lists only this database. A shared server may hold the same table
            // names in another schema (for example the provider's default one),
            // and without a schema they would each be listed twice. SQLite has no
            // separate schemas, so its single schema is listed by passing null.
            $schema = DB::getDriverName() === 'sqlite' ? null : DB::connection()->getDatabaseName();
            $existing = collect(Schema::getTables($schema))->pluck('name');
            $tables = $existing->filter(fn ($name) => in_array($name, $owned, true))->reject(fn ($name) => in_array($name, $skip, true))->sort()->values();
            $ignored = $existing->diff($tables)->reject(fn ($name) => in_array($name, $skip, true))->sort()->values();
            $total = 0;

            fwrite($handle, json_encode([
                'format' => self::FORMAT,
                'created_at' => now()->toIso8601String(),
                'application' => config('app.name'),
                'tables' => $tables->all(),
                'ignored_tables' => $ignored->all(),
            ])."\n");

            foreach ($tables as $table) {
                $rows = [];

                foreach (DB::table($table)->cursor() as $row) {
                    $rows[] = (array) $row;
                    $total++;

                    if (count($rows) >= $chunk) {
                        $this->writeBlock($handle, $table, $rows);
                        $rows = [];
                    }
                }

                if ($rows !== [] || ! DB::table($table)->exists()) {
                    $this->writeBlock($handle, $table, $rows);
                }
            }

            fwrite($handle, json_encode(['end' => true, 'rows' => $total])."\n");
        } finally {
            fclose($handle);
        }
    }

    /**
     * @param  resource  $handle
     * @param  array<int, array<string, mixed>>  $rows
     */
    private function writeBlock($handle, string $table, array $rows): void
    {
        $json = json_encode(['table' => $table, 'rows' => $rows], JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR);

        fwrite($handle, Crypt::encryptString(gzcompress($json, 6))."\n");
    }

    /**
     * The tables created by this application's migrations.
     *
     * @return array<int, string>
     */
    private function ownTables(): array
    {
        $fromMigrations = collect(glob(database_path('migrations/*.php')) ?: [])
            ->flatMap(function (string $file) {
                preg_match_all("/Schema::create\(\s*['\"]([^'\"]+)['\"]/", (string) file_get_contents($file), $matches);

                return $matches[1];
            });

        $permissionTables = collect(config('permission.table_names', []))->values()->filter()->all();

        return $fromMigrations
            ->merge($permissionTables)
            ->unique()
            ->values()
            ->all();
    }

    /**
     * Deletes copies older than the retention period, always keeping the three newest.
     */
    private function removeExpired(): void
    {
        $days = max(1, (int) $this->settings->get('backup_retention_days', '30'));

        $keep = Backup::query()->where('status', Backup::COMPLETED)->latest('id')->limit(3)->pluck('id');

        Backup::query()
            ->where('created_at', '<', now()->subDays($days))
            ->whereNotIn('id', $keep)
            ->get()
            ->each(fn (Backup $old) => $this->delete($old));
    }

    private function notifyAdministrators(Backup $backup): void
    {
        try {
            $administrators = User::query()->active()->role(RoleName::SystemAdmin->value)->get();
        } catch (Throwable $exception) {
            report($exception);

            return;
        }

        foreach ($administrators as $administrator) {
            try {
                $administrator->notify(new BackupNotification($backup));
            } catch (Throwable $exception) {
                report($exception);
            }
        }
    }
}
