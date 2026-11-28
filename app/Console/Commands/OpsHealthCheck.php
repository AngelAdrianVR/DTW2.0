<?php

namespace App\Console\Commands;

use App\Mail\OpsAlert;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Throwable;

/**
 * Revisa lo que suele romperse en silencio en un sistema en producción:
 * jobs fallidos o atorados, respaldos que dejaron de generarse y un scheduler
 * que ya no corre. Se ejecuta cada hora y avisa por correo.
 *
 * El latido lo escribe la tarea `ops-heartbeat` cada 5 minutos desde
 * `routes/console.php`; si ese valor se queda viejo, el cron dejó de llamar a
 * `schedule:run`.
 */
class OpsHealthCheck extends Command
{
    protected $signature = 'ops:health
        {--no-mail : Sólo reporta en consola, no envía correo}';

    protected $description = 'Verifica colas, respaldos y scheduler; alerta por correo si algo está mal.';

    public function handle(): int
    {
        $checks = $this->checks();
        $failures = array_values(array_filter($checks, fn (array $check): bool => ! $check['ok']));

        $this->table(
            ['Chequeo', 'Estado', 'Detalle'],
            array_map(fn (array $check): array => [
                $check['name'],
                $check['ok'] ? 'OK' : 'ATENCIÓN',
                $check['detail'],
            ], $checks),
        );

        if ($failures === []) {
            $this->info('Todo en orden.');

            return self::SUCCESS;
        }

        $this->warn(sprintf('%d chequeo(s) requieren atención.', count($failures)));

        if (! $this->option('no-mail')) {
            $this->alertByMail($failures);
        }

        return self::FAILURE;
    }

    /**
     * @return array<int, array{name: string, ok: bool, detail: string}>
     */
    private function checks(): array
    {
        return [
            $this->checkFailedJobs(),
            $this->checkJobsBacklog(),
            $this->checkLatestBackup(),
            $this->checkHeartbeat(),
        ];
    }

    /**
     * @return array{name: string, ok: bool, detail: string}
     */
    private function checkFailedJobs(): array
    {
        $window = (int) config('ops.failed_jobs_window_hours', 24);
        $threshold = (int) config('ops.failed_jobs_threshold', 0);

        if (! Schema::hasTable('failed_jobs')) {
            return $this->result('Jobs fallidos', true, 'La tabla failed_jobs no existe todavía.');
        }

        $count = DB::table('failed_jobs')
            ->where('failed_at', '>=', now()->subHours($window))
            ->count();

        return $this->result(
            'Jobs fallidos',
            $count <= $threshold,
            $count === 0
                ? sprintf('Sin fallos en las últimas %d h.', $window)
                : sprintf('%d job(s) fallidos en las últimas %d h. Revisa: php artisan queue:failed', $count, $window),
        );
    }

    /**
     * @return array{name: string, ok: bool, detail: string}
     */
    private function checkJobsBacklog(): array
    {
        if (! Schema::hasTable('jobs')) {
            return $this->result('Cola pendiente', true, 'La tabla jobs no existe todavía.');
        }

        $threshold = (int) config('ops.jobs_backlog_threshold', 100);
        $maxAge = (int) config('ops.jobs_max_age_minutes', 30);

        $pending = DB::table('jobs')->count();
        $oldest = DB::table('jobs')->min('created_at');
        $oldestAge = $oldest
            ? CarbonImmutable::createFromTimestamp((int) $oldest, (string) config('app.timezone'))
            : null;

        $stale = $oldestAge !== null && $oldestAge->lessThan(now()->subMinutes($maxAge));
        $ok = $pending <= $threshold && ! $stale;

        $detail = $pending === 0
            ? 'La cola está vacía.'
            : sprintf('%d job(s) pendientes; el más antiguo espera desde %s.', $pending, $oldestAge?->format('d/m/Y H:i') ?? '—');

        if ($stale) {
            $detail .= sprintf(' Hay jobs con más de %d min sin procesarse: revisa el worker (`php artisan queue:work`).', $maxAge);
        }

        return $this->result('Cola pendiente', $ok, $detail);
    }

    /**
     * @return array{name: string, ok: bool, detail: string}
     */
    private function checkLatestBackup(): array
    {
        $maxAge = (int) config('ops.backup_max_age_hours', 36);
        $path = trim((string) config('backup.path', 'backups'), '/');
        $disk = Storage::disk((string) config('backup.disk', 'local'));

        try {
            $files = collect($disk->files($path))
                ->filter(fn (string $file): bool => str_ends_with($file, '.sql.gz'))
                ->sortDesc()
                ->values();
        } catch (Throwable $exception) {
            return $this->result('Respaldo reciente', false, 'No se pudo leer el disco de respaldos: '.$exception->getMessage());
        }

        if ($files->isEmpty()) {
            return $this->result('Respaldo reciente', false, 'No hay respaldos en '.$path.'. Ejecuta: php artisan db:backup');
        }

        $latest = (string) $files->first();
        $modifiedAt = CarbonImmutable::createFromTimestamp(
            $disk->lastModified($latest),
            (string) config('app.timezone'),
        );
        $ok = $modifiedAt->greaterThan(now()->subHours($maxAge));

        return $this->result(
            'Respaldo reciente',
            $ok,
            sprintf('%s · %s', basename($latest), $modifiedAt->format('d/m/Y H:i')),
        );
    }

    /**
     * @return array{name: string, ok: bool, detail: string}
     */
    private function checkHeartbeat(): array
    {
        $maxAge = (int) config('ops.heartbeat_max_age_minutes', 15);
        $key = (string) config('ops.heartbeat_cache_key', 'ops:last_run');
        $lastRun = Cache::get($key);

        if ($lastRun === null) {
            return $this->result(
                'Scheduler',
                false,
                'Sin latido registrado. Verifica que el cron llame a `php artisan schedule:run` cada minuto.',
            );
        }

        $lastRunAt = CarbonImmutable::parse((string) $lastRun);
        $ok = $lastRunAt->greaterThan(now()->subMinutes($maxAge));

        return $this->result(
            'Scheduler',
            $ok,
            $ok
                ? 'Último latido: '.$lastRunAt->format('d/m/Y H:i')
                : sprintf(
                    'Último latido %s (hace %d min). El scheduler dejó de correr.',
                    $lastRunAt->format('d/m/Y H:i'),
                    (int) $lastRunAt->diffInMinutes(now()),
                ),
        );
    }

    /**
     * @return array{name: string, ok: bool, detail: string}
     */
    private function result(string $name, bool $ok, string $detail): array
    {
        return ['name' => $name, 'ok' => $ok, 'detail' => $detail];
    }

    /**
     * @param  array<int, array{name: string, ok: bool, detail: string}>  $failures
     */
    private function alertByMail(array $failures): void
    {
        $to = (string) config('ops.email');

        if ($to === '') {
            return;
        }

        $summary = implode("\n", array_map(
            fn (array $failure): string => '· '.$failure['name'].': '.$failure['detail'],
            $failures,
        ));

        try {
            Mail::to($to)->send(new OpsAlert(
                alertTitle: 'Revisión de operación con pendientes',
                summary: sprintf("Se detectaron %d problema(s):\n%s", count($failures), $summary),
                details: array_map(fn (array $failure): array => [
                    'label' => $failure['name'],
                    'value' => $failure['detail'],
                ], $failures),
                severity: 'critical',
            ));
        } catch (Throwable $exception) {
            Log::error('No se pudo enviar la alerta de ops:health.', ['exception' => $exception]);
        }
    }
}
