<?php

namespace App\Console\Commands;

use App\Mail\HostingRenewalsDigest;
use App\Models\HostingClient;
use App\Services\HostingRenewalNotifier;
use Carbon\CarbonInterface;
use Illuminate\Console\Command;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Throwable;

/**
 * F2-3 · Nadie revisaba las renovaciones de hosting.
 *
 * `next_payment_date` sólo avanza cuando alguien registra un pago
 * (`HostingClientController@storePayment`), así que un servicio podía vencer,
 * seguir "Activo" y cobrarse tarde (o nunca) sin que nadie lo notara.
 *
 * El comando sólo avisa: no suspende ni cambia estados. Suspender un hosting
 * es una decisión comercial, no una tarea programada.
 *
 * El aviso sale por dos lados: el correo diario (a `ops.email`) y la campana
 * del panel (`HostingRenewalNotifier`), que sí es de una sola vez por hosting
 * y por vencimiento.
 *
 * Se ejecuta a diario desde `routes/console.php`.
 */
class HostingRenewals extends Command
{
    protected $signature = 'hosting:renewals
        {--days= : Días hacia adelante que se consideran "por vencer" (por defecto config ops.hosting_renewals_days)}
        {--dry-run : Sólo lista en consola, sin enviar correo ni avisar en la campana}';

    protected $description = 'Avisa por correo y en la campana de los hostings internos vencidos y por vencer.';

    public function handle(): int
    {
        $days = $this->dias();
        $today = now()->startOfDay();

        // Sólo servicios internos (los que se cobran) y activos: un hosting
        // externo es un registro y uno suspendido ya se decidió.
        $overdueHostings = HostingClient::query()
            ->with('client:id,name')
            ->where('hosting_type', 'Interno')
            ->where('status', 'Activo')
            ->whereNotNull('next_payment_date')
            ->where('next_payment_date', '<', $today->toDateString())
            ->orderBy('next_payment_date')
            ->get();

        $upcomingHostings = HostingClient::query()
            ->with('client:id,name')
            ->where('hosting_type', 'Interno')
            ->where('status', 'Activo')
            ->whereNotNull('next_payment_date')
            ->whereBetween('next_payment_date', [
                $today->toDateString(),
                $today->copy()->addDays($days)->toDateString(),
            ])
            ->orderBy('next_payment_date')
            ->get();

        // Se conservan los modelos (no sólo las filas) porque la campana los
        // necesita para armar el aviso; las filas son para la consola y el correo.
        $overdue = $overdueHostings->map(fn (HostingClient $hosting): array => $this->fila($hosting, $today))->all();
        $upcoming = $upcomingHostings->map(fn (HostingClient $hosting): array => $this->fila($hosting, $today))->all();

        $this->info(sprintf(
            '%d vencido(s) y %d por vencer en los próximos %d día(s).',
            count($overdue),
            count($upcoming),
            $days,
        ));

        if ($overdue === [] && $upcoming === []) {
            $this->info('Sin renovaciones vencidas ni próximas: no se envía correo.');

            return self::SUCCESS;
        }

        // Se listan en una sola tabla, vencidos primero: es el orden en el que
        // conviene atenderlos.
        $this->table(
            ['Cliente', 'Proveedor', 'Vence', 'Estado', 'Monto'],
            array_map(fn (array $fila): array => [
                $fila['client'],
                $fila['service_provider'],
                $fila['date'],
                $fila['status_label'],
                $fila['amount'] > 0 ? '$'.number_format($fila['amount'], 2) : '—',
            ], array_merge($overdue, $upcoming)),
        );

        if ($this->option('dry-run')) {
            $this->comment('Dry-run: no se envía correo ni se avisa en la campana.');

            return self::SUCCESS;
        }

        $this->avisarCampana($overdueHostings, $upcomingHostings);

        $this->notify($overdue, $upcoming, $days);

        return self::SUCCESS;
    }

    /**
     * Campana del navbar: un aviso por hosting y por motivo.
     *
     * `HostingRenewalNotifier` se salta los avisos que ya existen para ese
     * vencimiento (si no, la campana tendría el mismo aviso cada mañana), así
     * que aquí sólo se cuenta lo creado para dejarlo en la salida del comando.
     *
     * @param  Collection<int, HostingClient>  $overdue
     * @param  Collection<int, HostingClient>  $upcoming
     */
    private function avisarCampana(Collection $overdue, Collection $upcoming): void
    {
        $notifier = app(HostingRenewalNotifier::class);
        $creados = 0;

        foreach ($overdue as $hosting) {
            $creados += $notifier->overdue($hosting) ? 1 : 0;
        }

        foreach ($upcoming as $hosting) {
            $creados += $notifier->dueSoon($hosting) ? 1 : 0;
        }

        $this->info($creados > 0
            ? sprintf('%d aviso(s) nuevo(s) en la campana.', $creados)
            : 'La campana no tiene avisos nuevos.');
    }

    /**
     * Ventana de aviso: `--days` manda; si no se pasa, la configuración.
     */
    private function dias(): int
    {
        $option = $this->option('days');

        if ($option !== null && $option !== '') {
            return max(0, (int) $option);
        }

        return max(0, (int) config('ops.hosting_renewals_days', 7));
    }

    /**
     * Una fila lista para la consola y para el correo.
     *
     * @return array{id: int, client: string, service_provider: string, date: string, days: int, status_label: string, amount: float}
     */
    private function fila(HostingClient $hosting, CarbonInterface $today): array
    {
        $fecha = $hosting->next_payment_date;
        $dias = $fecha ? (int) round($fecha->copy()->startOfDay()->diffInDays($today, false)) : 0;

        return [
            'id' => $hosting->id,
            'client' => $hosting->client?->name ?? 'Sin cliente',
            'service_provider' => $hosting->service_provider,
            'date' => $fecha?->format('d/m/Y') ?? '—',
            'days' => $dias,
            'status_label' => match (true) {
                $dias > 0 => sprintf('Vencido hace %d día(s)', $dias),
                $dias === 0 => 'Vence hoy',
                default => sprintf('Vence en %d día(s)', abs($dias)),
            },
            'amount' => (float) ($hosting->payment_amount ?? 0),
        ];
    }

    /**
     * @param  array<int, array<string, mixed>>  $overdue
     * @param  array<int, array<string, mixed>>  $upcoming
     */
    private function notify(array $overdue, array $upcoming, int $days): void
    {
        $to = (string) config('ops.email');

        if ($to === '') {
            $this->warn('No hay destinatario configurado (DTW_OPS_EMAIL); no se envía correo.');

            return;
        }

        try {
            Mail::to($to)->send(new HostingRenewalsDigest($overdue, $upcoming, $days));
            $this->info('Aviso de renovaciones enviado a '.$to.'.');
        } catch (Throwable $exception) {
            // Un SMTP caído no debe tumbar el scheduler: queda en el log y el
            // problema se ve en ops:health, no aquí.
            Log::error('No se pudo enviar el aviso de renovaciones de hosting.', [
                'exception' => $exception,
                'overdue' => count($overdue),
                'upcoming' => count($upcoming),
            ]);

            $this->error('No se pudo enviar el correo: '.$exception->getMessage());
        }
    }
}
