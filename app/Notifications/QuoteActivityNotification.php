<?php

namespace App\Notifications;

use Illuminate\Notifications\Notification;

/**
 * Aviso de lo que pasa en una cotización, para la campana del navbar.
 *
 * Se guarda en la tabla `notifications` (canal `database`) con todo lo que la
 * campana necesita para pintarse sin volver a consultar la base: tipo, folio,
 * cliente, monto y la URL a la que lleva el clic.
 */
class QuoteActivityNotification extends Notification
{
    /** El cliente aceptó (total o algunos servicios). */
    public const KIND_ACCEPTED = 'accepted';

    /** El cliente dijo que no. */
    public const KIND_REJECTED = 'rejected';

    /** El cliente escribió en el hilo. */
    public const KIND_COMMENT = 'comment';

    /** El cliente abrió el link por primera vez. */
    public const KIND_VIEWED = 'viewed';

    public function __construct(
        public string $kind,
        public int $quoteId,
        public string $quoteCode,
        public string $title,
        public string $message,
        public ?string $client = null,
        public ?float $amount = null,
        public ?string $url = null,
    ) {}

    /**
     * @return array<int, string>
     */
    public function via(object $notifiable): array
    {
        return ['database'];
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(object $notifiable): array
    {
        return [
            'kind' => $this->kind,
            'quote_id' => $this->quoteId,
            'quote_code' => $this->quoteCode,
            'title' => $this->title,
            'message' => $this->message,
            'client' => $this->client,
            'amount' => $this->amount,
            'url' => $this->url ?? route('quotes.show', $this->quoteId),
        ];
    }
}
