<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// Despublica el contenido de la landing que ya pasó su fecha de expiración.
Schedule::command('content:unpublish-expired')
    ->dailyAt('01:00')
    ->withoutOverlapping()
    ->description('Despublica contenido web vencido');

// --- Respaldos -----------------------------------------------------------------
// Respaldo diario de la base de datos; los domingos además se comprimen los
// archivos públicos (documentos de clientes, comprobantes, imágenes).
// Requiere que el cron del servidor llame a `php artisan schedule:run` cada minuto.
Schedule::command('db:backup')
    ->dailyAt('03:00')
    ->withoutOverlapping(120)
    ->description('Respaldo diario de la base de datos');

Schedule::command('db:backup --include-storage')
    ->weeklyOn(0, '04:30')
    ->withoutOverlapping(120)
    ->description('Respaldo semanal de base de datos + archivos');

// --- Salud de la operación -----------------------------------------------------
Schedule::command('ops:health')
    ->hourlyAt(15)
    ->withoutOverlapping(30)
    ->description('Revisa colas, respaldos y scheduler y alerta por correo');

// Limpia los jobs fallidos de más de 14 días para que `failed_jobs` no crezca sin control.
Schedule::command('queue:prune-failed --hours=336')
    ->weeklyOn(1, '05:00')
    ->description('Limpia jobs fallidos de más de 14 días');

// Retención de la bitácora: 12 meses de cambios sensibles. Ver docs/operacion.md §8.
Schedule::command('activity:prune --days=365')
    ->monthlyOn(1, '05:30')
    ->withoutOverlapping(60)
    ->description('Poda la bitácora de auditoría (retención 12 meses)');

// --- Avisos de negocio ---------------------------------------------------------
// Renovaciones de hosting (F2-3) y seguimiento de cotizaciones (F2-4): un solo
// correo al día por tema, con lo vencido y lo que está por vencer. Ninguno de
// los dos comandos cambia estados: suspender un hosting o cerrar una propuesta
// es una decisión de una persona.
Schedule::command('hosting:renewals')
    ->dailyAt('08:00')
    ->withoutOverlapping(30)
    ->description('Avisa de hostings vencidos y por vencer');

Schedule::command('quotes:follow-up')
    ->dailyAt('08:10')
    ->withoutOverlapping(30)
    ->description('Avisa de cotizaciones vencidas o sin seguimiento');

// Latido del scheduler: `ops:health` lo lee para detectar que el cron dejó de correr.
Schedule::call(function () {
    Cache::forever(
        (string) config('ops.heartbeat_cache_key', 'ops:last_run'),
        now()->toIso8601String(),
    );
})
    ->everyFiveMinutes()
    ->name('ops-heartbeat')
    ->description('Marca de vida del scheduler');
