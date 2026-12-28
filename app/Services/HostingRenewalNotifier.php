<?php

namespace App\Services;

use App\Models\HostingClient;
use App\Models\User;
use App\Notifications\HostingRenewalNotification;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;

/**
 * Renovaciones de hosting en la campana del navbar.
 *
 * El correo diario (`hosting:renewals`) ya listaba lo vencido y lo que vence en
 * la ventana; esto lo lleva también a la campana, para que quien no abre el
 * buzón lo vea al entrar al panel.
 *
 * Se avisa una sola vez por hosting y por motivo (por vencer / vencido), con la
 * fecha de pago como llave: si se registra el pago y `next_payment_date` avanza,
 * el ciclo siguiente vuelve a avisar. El correo sí se repite cada mañana
 * mientras el servicio siga pendiente (es un recordatorio); la campana no,
 * porque un aviso repetido todos los días deja de ser un aviso.
 */
class HostingRenewalNotifier
{
    /**
     * El hosting ya pasó su fecha de pago.
     *
     * @return bool  true si se creó el aviso (false si ya existía o no hay a quién avisar)
     */
    public function overdue(HostingClient $hosting): bool
    {
        return $this->notify($hosting, HostingRenewalNotification::KIND_OVERDUE);
    }

    /**
     * El hosting vence dentro de la ventana de aviso.
     *
     * @return bool  true si se creó el aviso (false si ya existía o no hay a quién avisar)
     */
    public function dueSoon(HostingClient $hosting): bool
    {
        return $this->notify($hosting, HostingRenewalNotification::KIND_DUE_SOON);
    }

    private function notify(HostingClient $hosting, string $kind): bool
    {
        $due = $hosting->next_payment_date;

        if ($due === null) {
            return false;
        }

        $dueDate = $due->toDateString();

        if ($this->alreadyNotified($hosting, $kind, $dueDate)) {
            return false;
        }

        $recipients = $this->recipients();

        if ($recipients->isEmpty()) {
            return false;
        }

        // Mismo cálculo que `HostingRenewals::fila()`: positivo = días vencido,
        // cero = vence hoy, negativo = días que faltan.
        $days = (int) round($due->copy()->startOfDay()->diffInDays(now()->startOfDay(), false));
        $client = $hosting->client?->name ?: 'Sin cliente';
        $provider = (string) $hosting->service_provider;

        Notification::send($recipients, new HostingRenewalNotification(
            kind: $kind,
            hostingId: (int) $hosting->getKey(),
            dueDate: $dueDate,
            title: $this->title($kind),
            message: $this->message($kind, $client, $provider, $due, $days),
            client: $client,
            provider: $provider,
            amount: $hosting->payment_amount !== null ? (float) $hosting->payment_amount : null,
            url: route('hosting-clients.show', $hosting->getKey()),
        ));

        return true;
    }

    private function title(string $kind): string
    {
        return $kind === HostingRenewalNotification::KIND_OVERDUE
            ? 'Hosting vencido'
            : 'Hosting por vencer';
    }

    private function message(string $kind, string $client, string $provider, CarbonInterface $due, int $days): string
    {
        $date = $due->format('d/m/Y');

        if ($kind === HostingRenewalNotification::KIND_OVERDUE) {
            return sprintf(
                '%s: el hosting de %s venció el %s (hace %d día(s)).',
                $client,
                $provider,
                $date,
                max(1, $days),
            );
        }

        if ($days === 0) {
            return sprintf('%s: el hosting de %s vence hoy (%s).', $client, $provider, $date);
        }

        return sprintf(
            '%s: el hosting de %s vence el %s (en %d día(s)).',
            $client,
            $provider,
            $date,
            abs($days),
        );
    }

    /**
     * A quién le suena la campana: a los administradores (son quienes cobran y
     * deciden si se suspende). Si no hay ninguno, a todo el equipo, para que el
     * aviso nunca se pierda. Mismo criterio que `QuoteNotifier`.
     *
     * @return Collection<int, User>
     */
    private function recipients(): Collection
    {
        $admins = User::query()
            ->where('role', User::ROLE_ADMIN)
            ->orderBy('id')
            ->get();

        return $admins->isNotEmpty() ? $admins : User::query()->orderBy('id')->get();
    }

    /**
     * ¿Ya se avisó de este hosting, por este motivo y para esta fecha de pago?
     *
     * El aviso guardado es el registro: no hace falta una columna extra en
     * `hosting_clients`. Se decodifica en PHP para que funcione igual en MySQL
     * y en SQLite (las pruebas corren sobre SQLite).
     */
    private function alreadyNotified(HostingClient $hosting, string $kind, string $dueDate): bool
    {
        return DB::table('notifications')
            ->where('type', HostingRenewalNotification::class)
            ->get(['data'])
            ->contains(function (object $row) use ($hosting, $kind, $dueDate): bool {
                $data = json_decode((string) $row->data, true);

                return is_array($data)
                    && (int) ($data['hosting_id'] ?? 0) === (int) $hosting->getKey()
                    && ($data['kind'] ?? null) === $kind
                    && ($data['due_date'] ?? null) === $dueDate;
            });
    }
}
