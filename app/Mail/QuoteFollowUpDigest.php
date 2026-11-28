<?php

namespace App\Mail;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

/**
 * F2-4 · Un solo correo al día con las cotizaciones enviadas que ya vencieron
 * y las que llevan demasiado tiempo sin movimiento.
 *
 * No cambia el estado de nada: cerrar o reenviar una propuesta lo decide una
 * persona. Por eso tampoco existe un estado `Vencida` en la base.
 */
class QuoteFollowUpDigest extends Mailable implements ShouldQueue
{
    use Queueable, SerializesModels;

    /**
     * @param  array<int, array<string, mixed>>  $expired
     * @param  array<int, array<string, mixed>>  $stale
     */
    public function __construct(
        public array $expired,
        public array $stale,
        public int $days = 15,
    ) {}

    public function envelope(): Envelope
    {
        return new Envelope(
            subject: sprintf(
                'DTW · Cotizaciones: %d vencida(s) y %d sin seguimiento',
                count($this->expired),
                count($this->stale),
            ),
        );
    }

    public function content(): Content
    {
        return new Content(
            view: 'mail.quote-follow-up',
            with: [
                'expired' => $this->expired,
                'stale' => $this->stale,
                'days' => $this->days,
                'expiredTotal' => (float) array_sum(array_column($this->expired, 'amount')),
                'staleTotal' => (float) array_sum(array_column($this->stale, 'amount')),
            ],
        );
    }
}
