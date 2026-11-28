<?php

namespace App\Console\Commands;

use App\Mail\OpsAlert;
use App\Services\BackupService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Throwable;

/**
 * Respaldo diario de la base de datos (y opcionalmente de los archivos).
 *
 * Programado en `routes/console.php`. Pensado para correr con el scheduler:
 *
 *   php artisan schedule:run   (cada minuto desde cron)
 *
 * Restaurar un respaldo de MySQL:
 *
 *   gunzip -c storage/app/private/backups/db-mysql-AAAA-MM-DD_HHMMSS.sql.gz | mysql -u usuario -p base
 */
class BackupDatabase extends Command
{
    protected $signature = 'db:backup
        {--include-storage : Incluye storage/app/public (documentos e imágenes) en un .zip}
        {--keep= : Días de respaldos a conservar (por defecto BACKUP_KEEP_DAYS)}
        {--keep-monthly= : Copias mensuales a conservar (por defecto BACKUP_KEEP_MONTHLY)}
        {--no-prune : No rota los respaldos viejos en esta ejecución}
        {--notify : Envía el resumen por correo aunque todo salga bien}
        {--dry-run : Muestra la configuración sin escribir archivos}';

    protected $description = 'Genera un respaldo comprimido de la base de datos y rota los respaldos antiguos.';

    public function handle(BackupService $backups): int
    {
        if ($this->option('dry-run')) {
            $this->line('Disco: '.$backups->disk());
            $this->line('Carpeta: '.$backups->directory());
            $this->line('Días a conservar: '.($this->option('keep') ?? config('backup.keep_days')));
            $this->line('Copias mensuales: '.($this->option('keep-monthly') ?? config('backup.keep_monthly')));
            $this->line('mysqldump: '.(config('backup.mysqldump') ?: 'no configurado (volcado por PDO)'));

            return self::SUCCESS;
        }

        $startedAt = microtime(true);

        try {
            $database = $backups->createDatabaseBackup();

            $files = $this->option('include-storage')
                ? $backups->createStorageArchive()
                : null;

            $pruned = $this->option('no-prune')
                ? []
                : $backups->prune($this->intOption('keep'), $this->intOption('keep-monthly'));

            $this->info(sprintf(
                'Respaldo de base de datos: %s (%s, %d tablas, %d filas)',
                $database['path'],
                $this->humanBytes($database['bytes']),
                $database['tables'],
                $database['rows'],
            ));

            if ($files) {
                $this->info(sprintf(
                    'Respaldo de archivos: %s (%s, %d archivos)',
                    $files['path'],
                    $this->humanBytes($files['bytes']),
                    $files['files'],
                ));
            }

            $this->info(sprintf('Respaldos antiguos eliminados: %d', count($pruned)));

            if ($this->option('notify')) {
                $this->notify($database, $files, $pruned, $startedAt);
            }

            return self::SUCCESS;
        } catch (Throwable $exception) {
            $this->alertFailure($exception);

            return self::FAILURE;
        }
    }

    /**
     * @param  array{path: string, bytes: int, tables: int, rows: int}  $database
     * @param  array{path: string, bytes: int, files: int}|null  $files
     * @param  array<int, string>  $pruned
     */
    private function notify(array $database, ?array $files, array $pruned, float $startedAt): void
    {
        $to = (string) config('backup.notify_email');

        if ($to === '') {
            return;
        }

        try {
            Mail::to($to)->send(new OpsAlert(
                alertTitle: 'Respaldo completado',
                summary: 'El respaldo programado terminó correctamente.',
                details: [
                    ['label' => 'Base de datos', 'value' => $database['path'].' ('.$this->humanBytes($database['bytes']).')'],
                    ['label' => 'Tablas / filas', 'value' => $database['tables'].' / '.$database['rows']],
                    ['label' => 'Archivos', 'value' => $files ? $files['path'].' ('.$files['files'].')' : 'no incluidos'],
                    ['label' => 'Respaldos eliminados', 'value' => (string) count($pruned)],
                    ['label' => 'Duración', 'value' => sprintf('%.1f s', microtime(true) - $startedAt)],
                ],
                severity: 'info',
            ));
        } catch (Throwable $exception) {
            Log::warning('No se pudo enviar el resumen del respaldo.', ['exception' => $exception]);
        }
    }

    private function alertFailure(Throwable $exception): void
    {
        $this->error('Respaldo fallido: '.$exception->getMessage());

        Log::error('db:backup falló.', ['exception' => $exception]);

        $to = (string) config('backup.notify_email');

        if ($to === '') {
            return;
        }

        try {
            Mail::to($to)->send(new OpsAlert(
                alertTitle: 'Respaldo de base de datos fallido',
                summary: 'El respaldo programado no se pudo completar. Revisa el log y vuelve a ejecutar `php artisan db:backup`.',
                details: [
                    ['label' => 'Error', 'value' => $exception->getMessage()],
                    ['label' => 'Disco', 'value' => (string) config('backup.disk')],
                    ['label' => 'Carpeta', 'value' => (string) config('backup.path')],
                ],
                severity: 'critical',
            ));
        } catch (Throwable $mailException) {
            Log::error('No se pudo enviar la alerta de respaldo fallido.', ['exception' => $mailException]);
        }
    }

    private function intOption(string $name): ?int
    {
        $value = $this->option($name);

        return $value === null ? null : (int) $value;
    }

    private function humanBytes(int $bytes): string
    {
        $units = ['B', 'KB', 'MB', 'GB'];
        $index = 0;

        while ($bytes >= 1024 && $index < count($units) - 1) {
            $bytes /= 1024;
            $index++;
        }

        return sprintf('%.1f %s', $bytes, $units[$index]);
    }
}
