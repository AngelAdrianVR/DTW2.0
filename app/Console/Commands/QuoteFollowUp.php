<?php

namespace App\Console\Commands;

use App\Mail\QuoteFollowUpDigest;
use App\Models\Quote;
use Carbon\CarbonInterface;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Throwable;

/**
 * F2-4 · Seguimiento de cotizaciones enviadas.
 *
 * `quotes.valid_until` existía desde siempre y nada lo vigilaba: una propuesta
 * podía quedar vencida semanas sin que nadie la retomara, y otra podía seguir
 * "Enviada" durante meses sin una sola llamada.
 *
 * El comando sólo avisa. No inventa un estado `Vencida` ni cambia nada: los
 * estados actuales están cableados en `QuoteController@updateStatus` y en
 * `Quote/Index.vue`, y tocarlos arrastra el flujo de pagos.
 */
class QuoteFollowUp extends Command
{
    /**
     * Único estado que se vigila: lo enviado y sin respuesta.
     */
    private const SENT = 'Enviado';

    protected $signature = 'quotes:follow-up
        {--days= : Días sin movimiento para considerar una cotización abandonada (por defecto config ops.quote_follow_up_days)}
        {--dry-run : Sólo lista en consola, sin enviar correo}';

    protected $description = 'Avisa por correo de las cotizaciones enviadas que vencieron o siguen sin seguimiento.';

    public function handle(): int
    {
        $days = $this->dias();
        $today = now()->startOfDay();
        $cutoff = now()->subDays($days);

        $expired = $this->enviadas()
            ->whereNotNull('valid_until')
            ->where('valid_until', '<', $today->toDateString())
            ->orderBy('valid_until')
            ->get()
            ->map(fn (Quote $quote): array => $this->fila($quote, $today, 'Vencida'))
            ->all();

        $expiredIds = array_column($expired, 'id');

        // Las vencidas ya salen arriba: no se repiten como "sin seguimiento"
        // para no inflar el conteo del correo.
        $stale = $this->enviadas()
            ->when($expiredIds !== [], fn (Builder $query): Builder => $query->whereNotIn('id', $expiredIds))
            ->where(function (Builder $query) use ($cutoff): void {
                $query
                    ->where(fn (Builder $sent): Builder => $sent->whereNotNull('sent_at')->where('sent_at', '<', $cutoff))
                    ->orWhere(fn (Builder $draft): Builder => $draft->whereNull('sent_at')->where('updated_at', '<', $cutoff));
            })
            ->orderBy('sent_at')
            ->get()
            ->map(fn (Quote $quote): array => $this->fila($quote, $today, 'Sin seguimiento'))
            ->all();

        $this->info(sprintf(
            '%d cotización(es) enviadas ya vencieron; %d llevan más de %d día(s) sin movimiento.',
            count($expired),
            count($stale),
            $days,
        ));

        if ($expired === [] && $stale === []) {
            $this->info('Sin cotizaciones pendientes de seguimiento: no se envía correo.');

            return self::SUCCESS;
        }

        $this->table(
            ['Código', 'Cliente', 'Motivo', 'Enviada', 'Vence', 'Monto'],
            array_map(fn (array $fila): array => [
                $fila['code'],
                $fila['client'],
                $fila['reason_label'],
                $fila['sent_at'],
                $fila['valid_until'],
                $fila['amount'] > 0 ? '$'.number_format($fila['amount'], 2) : '—',
            ], array_merge($expired, $stale)),
        );

        if ($this->option('dry-run')) {
            $this->comment('Dry-run: no se envía correo.');

            return self::SUCCESS;
        }

        $this->notify($expired, $stale, $days);

        return self::SUCCESS;
    }

    /**
     * Cotizaciones en estado `Enviado`, con cliente y responsable para el correo.
     *
     * @return Builder<Quote>
     */
    private function enviadas(): Builder
    {
        return Quote::query()
            ->with(['client:id,name', 'user:id,name'])
            ->where('status', self::SENT);
    }

    /**
     * Ventana de aviso: `--days` manda; si no se pasa, la configuración.
     */
    private function dias(): int
    {
        $option = $this->option('days');

        if ($option !== null && $option !== '') {
            return max(1, (int) $option);
        }

        return max(1, (int) config('ops.quote_follow_up_days', 15));
    }

    /**
     * Una fila lista para la consola y para el correo.
     *
     * @return array{id: int, code: string, title: string, client: string, owner: string, amount: float, sent_at: string, valid_until: string, days_since_sent: int, days_expired: int, reason_label: string}
     */
    private function fila(Quote $quote, CarbonInterface $today, string $reason): array
    {
        $sentAt = $quote->sent_at ?? $quote->updated_at;
        $validUntil = $quote->valid_until;

        $diasDesdeEnvio = $sentAt ? (int) round($sentAt->copy()->startOfDay()->diffInDays($today, false)) : 0;
        $diasVencida = $validUntil ? (int) round($validUntil->copy()->startOfDay()->diffInDays($today, false)) : 0;

        $reasonLabel = $reason === 'Vencida'
            ? sprintf('Vencida hace %d día(s)', max(1, $diasVencida))
            : sprintf('Enviada hace %d día(s)', $diasDesdeEnvio);

        return [
            'id' => $quote->id,
            'code' => $quote->quote_code,
            'title' => $quote->title,
            'client' => $quote->client?->name ?? $quote->client_name ?? $quote->company ?? 'Sin cliente',
            'owner' => $quote->user?->name ?? 'Sin responsable',
            'amount' => (float) $quote->final_amount,
            'sent_at' => $sentAt?->format('d/m/Y') ?? '—',
            'valid_until' => $validUntil?->format('d/m/Y') ?? 'Sin fecha',
            'days_since_sent' => $diasDesdeEnvio,
            'days_expired' => $diasVencida,
            'reason_label' => $reasonLabel,
        ];
    }

    /**
     * @param  array<int, array<string, mixed>>  $expired
     * @param  array<int, array<string, mixed>>  $stale
     */
    private function notify(array $expired, array $stale, int $days): void
    {
        $to = (string) config('ops.email');

        if ($to === '') {
            $this->warn('No hay destinatario configurado (DTW_OPS_EMAIL); no se envía correo.');

            return;
        }

        try {
            Mail::to($to)->send(new QuoteFollowUpDigest($expired, $stale, $days));
            $this->info('Aviso de seguimiento enviado a '.$to.'.');
        } catch (Throwable $exception) {
            Log::error('No se pudo enviar el aviso de seguimiento de cotizaciones.', [
                'exception' => $exception,
                'expired' => count($expired),
                'stale' => count($stale),
            ]);

            $this->error('No se pudo enviar el correo: '.$exception->getMessage());
        }
    }
}
