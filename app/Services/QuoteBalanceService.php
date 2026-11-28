<?php

namespace App\Services;

use App\Models\ClientPayment;
use App\Models\Quote;
use Carbon\Carbon;
use Illuminate\Support\Facades\Log;

/**
 * Fuente única de verdad para saber cuánto se ha pagado de una cotización y
 * qué estado le corresponde.
 *
 * El saldo se compara contra `final_amount` (monto + IVA − descuento − ISR),
 * no contra `amount`. Compararlo contra `amount` marcaba como "Pagado" una
 * cotización facturada que en realidad seguía debiendo el IVA.
 *
 * Nota fiscal: `client_payments.amount` se registra con el monto bruto (el que
 * suma al total con IVA). Si algún día se registran pagos netos habrá que
 * añadir una bandera al pago antes de tocar esta comparación.
 */
class QuoteBalanceService
{
    /**
     * Tolerancia para errores de redondeo en columnas decimal(10,2)/float.
     */
    public const MONEY_TOLERANCE = 0.009;

    /**
     * Total pagado (bruto) de la cotización.
     */
    public function totalPaid(Quote $quote): float
    {
        return round((float) ClientPayment::where('quote_id', $quote->getKey())->sum('amount'), 2);
    }

    /**
     * Saldo pendiente: lo que falta por cobrar. Puede ser negativo si el
     * cliente pagó de más.
     */
    public function balance(Quote $quote): float
    {
        return round((float) $quote->final_amount - $this->totalPaid($quote), 2);
    }

    /**
     * ¿La cotización ya quedó cubierta en su totalidad?
     */
    public function isSettled(Quote $quote): bool
    {
        return $this->balance($quote) <= self::MONEY_TOLERANCE;
    }

    /**
     * Ajusta el estado de la cotización según el saldo real.
     *
     * Reglas:
     *  - Saldo cubierto y estado Pendiente/Enviado/Aceptado -> Pagado.
     *  - Saldo pendiente y estado Pagado -> Aceptado (se revierte).
     *  - Estado Rechazado nunca se sobreescribe: sólo se avisa en el log para
     *    que alguien revise el caso a mano.
     */
    public function syncStatus(Quote $quote): void
    {
        if ($quote->status === 'Rechazado') {
            if ($this->isSettled($quote)) {
                Log::warning('Cotización rechazada con pagos que cubren el total; requiere revisión manual.', [
                    'quote_id' => $quote->getKey(),
                    'quote_code' => $quote->quote_code,
                    'final_amount' => $quote->final_amount,
                    'total_paid' => $this->totalPaid($quote),
                ]);
            }

            return;
        }

        if ($this->isSettled($quote)) {
            $this->markAsPaid($quote);

            return;
        }

        $this->revertToAccepted($quote);
    }

    /**
     * Marca la cotización como pagada y completa las fechas de seguimiento.
     */
    private function markAsPaid(Quote $quote): void
    {
        $lastPaymentDate = ClientPayment::where('quote_id', $quote->getKey())->max('payment_date');
        $paidAt = $lastPaymentDate ? Carbon::parse($lastPaymentDate) : now();

        $needsSave = $quote->status !== 'Pagado' || $quote->paid_at === null;

        if ($needsSave) {
            $quote->status = 'Pagado';
            $quote->paid_at = $quote->paid_at ?? $paidAt;
            $quote->accepted_at = $quote->accepted_at ?? $paidAt;
            $quote->save();
        }

        // `Quote::booted()` sólo promueve al cliente cuando el estado pasa por
        // "Aceptado"; si el pago llegó directo desde Pendiente/Enviado ese hook
        // no se dispara, así que replicamos la regla aquí.
        $this->promoteProspectClient($quote);
    }

    /**
     * Revierte a "Aceptado" cuando el pago que cubría el total se eliminó o se
     * redujo.
     */
    private function revertToAccepted(Quote $quote): void
    {
        if ($quote->status !== 'Pagado') {
            return;
        }

        $quote->status = 'Aceptado';
        $quote->paid_at = null;
        $quote->save();
    }

    /**
     * Un prospecto con cotización pagada ya es cliente.
     */
    private function promoteProspectClient(Quote $quote): void
    {
        $client = $quote->client;

        if ($client && $client->status === 'Prospecto') {
            $client->status = 'Cliente';
            $client->save();
        }
    }
}
