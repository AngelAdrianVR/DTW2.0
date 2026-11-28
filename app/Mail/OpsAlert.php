<?php

namespace App\Mail;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

/**
 * Alerta operativa: respaldos fallidos, colas atoradas o el scheduler sin
 * correr. Se encola para no bloquear el comando que detectó el problema (si el
 * propio SMTP falla, el correo queda en `failed_jobs`).
 */
class OpsAlert extends Mailable implements ShouldQueue
{
    use Queueable, SerializesModels;

    /**
     * @param  array<int, array{label: string, value: string}>  $details
     */
    public function __construct(
        public string $alertTitle,
        public string $summary,
        public array $details = [],
        public string $severity = 'warning',
    ) {}

    public function envelope(): Envelope
    {
        return new Envelope(
            subject: '['.strtoupper($this->severity).'] DTW · '.$this->alertTitle,
        );
    }

    public function content(): Content
    {
        return new Content(
            view: 'mail.ops-alert',
            with: [
                'alertTitle' => $this->alertTitle,
                'summary' => $this->summary,
                'details' => $this->details,
                'severity' => $this->severity,
            ],
        );
    }
}
