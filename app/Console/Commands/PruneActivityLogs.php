<?php

namespace App\Console\Commands;

use App\Models\ActivityLog;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

/**
 * Poda la bitácora de auditoría. `activity_logs` guarda una fila por cambio y
 * no hace falta conservarla para siempre: 12 meses alcanzan para investigar un
 * cobro o un borrado y mantienen la tabla liviana.
 *
 * Se ejecuta sola el día 1 de cada mes desde `routes/console.php`.
 */
class PruneActivityLogs extends Command
{
    /**
     * Piso de seguridad: `--days=1` por un dedazo no debe vaciar la bitácora.
     */
    private const MIN_DAYS = 30;

    protected $signature = 'activity:prune
        {--days=365 : Días de bitácora a conservar (mínimo 30)}
        {--dry-run : Sólo cuenta lo que se borraría, sin borrar}';

    protected $description = 'Borra de la bitácora los registros más antiguos que N días.';

    public function handle(): int
    {
        $requested = (int) $this->option('days');
        $days = max(self::MIN_DAYS, $requested);
        $cutoff = now()->subDays($days);

        if ($days !== $requested) {
            $this->warn(sprintf('Se conserva como mínimo %d días; se usa %d.', self::MIN_DAYS, $days));
        }

        $query = ActivityLog::query()->where('created_at', '<', $cutoff);

        if ($this->option('dry-run')) {
            $this->info(sprintf(
                'Se borrarían %d registro(s) anteriores a %s (retención de %d días).',
                $query->count(),
                $cutoff->toDateString(),
                $days,
            ));

            return self::SUCCESS;
        }

        $deleted = 0;

        // Por bloques: un DELETE de toda la tabla bloquea la base en un servidor
        // modesto. Borrar los ids ya recorridos es seguro con chunkById.
        $query->select('id')->chunkById(1000, function ($logs) use (&$deleted): void {
            $deleted += ActivityLog::query()->whereKey($logs->pluck('id'))->delete();
        });

        $this->info(sprintf(
            'Se borraron %d registro(s) anteriores a %s (retención de %d días).',
            $deleted,
            $cutoff->toDateString(),
            $days,
        ));

        if ($deleted > 0) {
            Log::info('Bitácora de auditoría podada.', [
                'deleted' => $deleted,
                'cutoff' => $cutoff->toDateString(),
            ]);
        }

        return self::SUCCESS;
    }
}
