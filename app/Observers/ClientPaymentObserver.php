<?php

namespace App\Observers;

use App\Models\ClientPayment;
use App\Models\Quote;
use App\Services\QuoteBalanceService;

/**
 * Mantiene sincronizado el estado de la cotización cada vez que se crea,
 * edita o elimina un pago, sin importar desde qué pantalla ocurra.
 */
class ClientPaymentObserver
{
    public function __construct(private QuoteBalanceService $balances) {}

    /**
     * Se dispara tanto en `created` como en `updated` (evento `saved`).
     */
    public function saved(ClientPayment $payment): void
    {
        $this->syncQuote($payment->quote_id);

        // Si el pago se movió de cotización, la anterior también cambió de saldo.
        $previousQuoteId = $payment->getOriginal('quote_id');

        if ($previousQuoteId && (string) $previousQuoteId !== (string) $payment->quote_id) {
            $this->syncQuote($previousQuoteId);
        }
    }

    public function deleted(ClientPayment $payment): void
    {
        $this->syncQuote($payment->quote_id);
    }

    private function syncQuote(int|string|null $quoteId): void
    {
        if (! $quoteId) {
            return;
        }

        $quote = Quote::find($quoteId);

        if ($quote) {
            $this->balances->syncStatus($quote);
        }
    }
}
