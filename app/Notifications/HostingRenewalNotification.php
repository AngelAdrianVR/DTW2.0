<?php

namespace App\Notifications;

use Illuminate\Notifications\Notification;

/**
 * Aviso de renovación de hosting (por vencer o ya vencido) para la campana del
 * navbar.
 *
 * Hermano de `QuoteActivityNotification`: se guarda en la tabla `notifications`
 * (canal `database`) con lo que la campana necesita para pintarse sin volver a
 * consultar la base (tipo, hosting, cliente, proveedor, monto y la URL del
 * servicio).
 *
 * `due_date` viaja en los datos porque es la llave con la que
 * `HostingRenewalNotifier` evita repetir el mismo aviso cada mañana: mientras
 * la fecha de pago no cambie, el aviso ya existe.
 */
class HostingRenewalNotification extends Notification
{
    /** Entró en la ventana de renovación: todavía no vence. */
    public const KIND_DUE_SOON = 'hosting_due_soon';

    /** Ya pasó la fecha de pago. */
    public const KIND_OVERDUE = 'hosting_overdue';

    public function __construct(
        public string $kind,
        public int $hostingId,
        public string $dueDate,
        public string $title,
        public string $message,
        public ?string $client = null,
        public ?string $provider = null,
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
            'hosting_id' => $this->hostingId,
            'due_date' => $this->dueDate,
            'title' => $this->title,
            'message' => $this->message,
            'client' => $this->client,
            'provider' => $this->provider,
            'amount' => $this->amount,
            'url' => $this->url ?? route('hosting-clients.index'),
        ];
    }
}
