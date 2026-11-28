<?php

namespace App\Mail;

use App\Models\Quote;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

/**
 * Aviso interno que recibe el equipo de DTW cuando entra un lead
 * desde el formulario de la landing.
 *
 * Se encola (`ShouldQueue`) para que el prospecto no espere a que responda el
 * servidor SMTP. El controlador sigue protegiendo el envío con try/catch: si
 * el encolado falla, la solicitud del prospecto se guarda igualmente.
 */
class LeadNotification extends Mailable implements ShouldQueue
{
    use Queueable, SerializesModels;

    public function __construct(public Quote $quote) {}

    public function envelope(): Envelope
    {
        $company = $this->quote->company ?: $this->quote->client_name;

        return new Envelope(
            subject: 'Nuevo lead web · '.$company.' · '.$this->quote->quote_code,
        );
    }

    public function content(): Content
    {
        return new Content(
            view: 'mail.lead-notification',
            with: [
                'quote' => $this->quote,
                'calculator' => $this->quote->calculator_payload,
            ],
        );
    }
}
