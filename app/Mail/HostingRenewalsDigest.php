<?php

namespace App\Mail;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

/**
 * F2-3 · Un solo correo al día con las renovaciones de hosting que necesitan
 * atención: primero lo vencido, después lo que vence en la ventana.
 *
 * Va encolado como el resto de los avisos internos; si el SMTP falla, el
 * correo queda en `failed_jobs` y `ops:health` lo reporta.
 */
class HostingRenewalsDigest extends Mailable implements ShouldQueue
{
    use Queueable, SerializesModels;

    /**
     * @param  array<int, array<string, mixed>>  $overdue
     * @param  array<int, array<string, mixed>>  $upcoming
     */
    public function __construct(
        public array $overdue,
        public array $upcoming,
        public int $days = 7,
    ) {}

    public function envelope(): Envelope
    {
        return new Envelope(
            subject: sprintf(
                'DTW · Hostings: %d vencido(s) y %d por vencer',
                count($this->overdue),
                count($this->upcoming),
            ),
        );
    }

    public function content(): Content
    {
        return new Content(
            view: 'mail.hosting-renewals',
            with: [
                'overdue' => $this->overdue,
                'upcoming' => $this->upcoming,
                'days' => $this->days,
                'overdueTotal' => (float) array_sum(array_column($this->overdue, 'amount')),
                'upcomingTotal' => (float) array_sum(array_column($this->upcoming, 'amount')),
            ],
        );
    }
}
