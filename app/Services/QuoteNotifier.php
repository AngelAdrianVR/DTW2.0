<?php

namespace App\Services;

use App\Models\Quote;
use App\Models\User;
use App\Notifications\QuoteActivityNotification;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;

/**
 * Avisos de lo que pasa en el link público de una cotización.
 *
 * El cliente no tiene cuenta: cuando acepta, rechaza, comenta o abre el link,
 * aquí se decide a quién avisarle en el panel (al dueño de la cotización y a los
 * administradores, sin repetir a nadie) y se guarda el aviso que alimenta la
 * campana del navbar.
 */
class QuoteNotifier
{
    public function accepted(Quote $quote): void
    {
        $this->notify(
            $quote,
            QuoteActivityNotification::KIND_ACCEPTED,
            'Cotización aceptada',
            sprintf(
                '%s aceptó %s por %s.',
                $this->clientName($quote),
                $this->code($quote),
                $this->money($quote->accepted_subtotal ?? $quote->quotedBase()),
            ),
            $quote->accepted_subtotal ?? $quote->quotedBase(),
        );
    }

    public function rejected(Quote $quote, ?string $reason = null): void
    {
        $message = sprintf('%s rechazó %s.', $this->clientName($quote), $this->code($quote));

        if (filled($reason)) {
            $message .= ' Dejó un comentario: “'.Str::limit(trim((string) $reason), 90).'”';
        }

        $this->notify($quote, QuoteActivityNotification::KIND_REJECTED, 'Cotización rechazada', $message);
    }

    public function commented(Quote $quote, ?string $body = null): void
    {
        $this->notify(
            $quote,
            QuoteActivityNotification::KIND_COMMENT,
            'Nuevo comentario del cliente',
            sprintf(
                '%s comentó en %s: “%s”',
                $this->clientName($quote),
                $this->code($quote),
                Str::limit(trim((string) $body), 90) ?: 'sin texto',
            ),
        );
    }

    /**
     * Sólo se manda una vez por cotización: el llamador verifica que sea la
     * primera visita (`viewed_at` vacío), así no suena la campana cada vez que
     * el cliente abre el mismo link.
     */
    public function viewed(Quote $quote): void
    {
        $this->notify(
            $quote,
            QuoteActivityNotification::KIND_VIEWED,
            'Abrieron tu cotización',
            sprintf('%s abrió %s. Es buen momento para darle seguimiento.', $this->clientName($quote), $this->code($quote)),
        );
    }

    /**
     * A quién le suena la campana: al dueño de la cotización y a los
     * administradores (son quienes cierran tratos). Si no hay ninguno, a todo el
     * equipo, para que el aviso nunca se pierda.
     *
     * @return Collection<int, User>
     */
    private function recipients(Quote $quote): Collection
    {
        $team = User::query()
            ->where(function ($query) use ($quote) {
                $query->where('role', User::ROLE_ADMIN);

                if ($quote->user_id) {
                    $query->orWhere('id', $quote->user_id);
                }
            })
            ->orderBy('id')
            ->get();

        return $team->isNotEmpty() ? $team : User::query()->orderBy('id')->get();
    }

    private function notify(Quote $quote, string $kind, string $title, string $message, ?float $amount = null): void
    {
        $recipients = $this->recipients($quote);

        if ($recipients->isEmpty()) {
            return;
        }

        Notification::send($recipients, new QuoteActivityNotification(
            kind: $kind,
            quoteId: (int) $quote->getKey(),
            quoteCode: $this->code($quote),
            title: $title,
            message: $message,
            client: $this->clientName($quote),
            amount: $amount,
            url: route('quotes.show', $quote->getKey()),
        ));
    }

    private function clientName(Quote $quote): string
    {
        $name = $quote->client?->name ?: $quote->client_name;

        return filled($name) ? (string) $name : 'El cliente';
    }

    private function code(Quote $quote): string
    {
        return (string) ($quote->quote_code ?: 'COT-'.$quote->getKey());
    }

    private function money(float $amount): string
    {
        return '$'.number_format($amount, 2);
    }
}
