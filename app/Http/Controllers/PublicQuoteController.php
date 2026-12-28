<?php

namespace App\Http\Controllers;

use App\Models\Quote;
use App\Models\QuoteItem;
use App\Models\QuoteResponse;
use App\Models\SiteSetting;
use App\Services\QuoteNotifier;
use App\Services\QuoteTotalsService;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;

/**
 * Cotización pública: la que el cliente abre desde el link que se le manda
 * por WhatsApp, sin cuenta ni contraseña.
 *
 * El token es la única credencial, así que aquí no se expone nada interno
 * (horas presupuestadas, payload de la calculadora, correo/teléfono del
 * prospecto). Todo lo que se muestra es lo mismo que ya viaja en el PDF.
 */
class PublicQuoteController extends Controller
{
    public function __construct(
        private QuoteTotalsService $totals,
        private QuoteNotifier $notifier,
    ) {}

    public function show(Request $request, Quote $quote)
    {
        // Abrir el link cuenta la visita y mueve la cotización a "Enviado",
        // pero no genera aviso: la campana sólo debe sonar cuando el cliente
        // acepta, rechaza o deja un comentario.
        $this->registerView($request, $quote);

        $quote->load([
            'client:id,name,tax_id,address,regimen_fiscal',
            'items.includedInItem',
            'responses.user:id,name',
            'bankAccount',
        ]);

        // La IP, el User-Agent y los datos del dispositivo son evidencia para
        // DTW: no hace falta devolverlos en la página pública.
        $quote->setRelation('responses', $quote->responses->map(
            fn (QuoteResponse $response) => $response->makeHidden(['ip_address', 'user_agent', 'device_info'])
        ));

        return Inertia::render('Quote/Public/Show', [
            'quote' => $this->publicQuote($quote),
            'canDecide' => $quote->isDecidable(),
            'signatureEnabled' => SiteSetting::quoteSignatureEnabled(),
            'contact' => [
                'email' => config('dtw.contact_email'),
                'whatsapp' => config('dtw.whatsapp'),
                'whatsapp_display' => config('dtw.whatsapp_display'),
            ],
        ]);
    }

    /**
     * El cliente acepta el paquete completo o solo algunos conceptos.
     */
    public function accept(Request $request, Quote $quote)
    {
        if (! $quote->isDecidable()) {
            return back()->with('flash', [
                'message' => 'Esta cotización ya no está disponible para aceptar. Escríbenos para reactivarla.',
                'type' => 'error',
            ]);
        }

        $validated = $request->validate([
            // El nombre y el correo son opcionales: el equipo ya tiene al
            // cliente de la cotización y no queremos frenar la aceptación.
            'name' => 'nullable|string|max:255',
            'email' => 'nullable|email|max:255',
            'items' => 'nullable|array',
            'items.*' => 'integer',
            'comment' => 'nullable|string|max:2000',
            'signature' => [
                'nullable',
                'string',
                'max:2000000',
                function (string $attribute, mixed $value, \Closure $fail) {
                    if (! is_string($value) || ! str_starts_with($value, 'data:image/png;base64,')) {
                        $fail('La firma digital no tiene un formato válido.');
                    }
                },
            ],
            'device' => 'nullable|array',
        ]);

        if ($quote->items()->exists()) {
            $this->applySelection($quote, $validated['items'] ?? []);
        }

        // La hora de aceptación debe ser la de esta confirmación, aunque la
        // cotización se haya reabierto después de un rechazo.
        $quote->accepted_at = now();

        $this->totals->accept($quote);

        $signature = SiteSetting::quoteSignatureEnabled()
            ? ($validated['signature'] ?? null)
            : null;

        $this->logResponse(
            $request,
            $quote,
            'accepted',
            $validated,
            $quote->accepted_subtotal ?? $quote->amount,
            $signature,
            $this->deviceInfo($validated['device'] ?? []),
        );
        $this->notifier->accepted($quote);

        return redirect()
            ->route('quotes.public.show', $quote->public_token)
            ->with('flash', [
                'message' => '¡Gracias! Registramos tu aceptación y el equipo de DTW se pondrá en contacto.',
                'type' => 'success',
            ]);
    }

    public function reject(Request $request, Quote $quote)
    {
        if (! $quote->isDecidable()) {
            return back()->with('flash', [
                'message' => 'Esta cotización ya no está disponible para rechazar.',
                'type' => 'error',
            ]);
        }

        $validated = $request->validate([
            'name' => 'nullable|string|max:255',
            'email' => 'nullable|email|max:255',
            'comment' => 'nullable|string|max:2000',
        ]);

        $quote->status = 'Rechazado';
        $quote->rejected_at = $quote->rejected_at ?? now();
        $this->totals->clearAcceptanceTotal($quote);
        $quote->save();

        $this->logResponse($request, $quote, 'rejected', $validated);
        $this->notifier->rejected($quote, $validated['comment'] ?? null);

        return redirect()
            ->route('quotes.public.show', $quote->public_token)
            ->with('flash', [
                'message' => 'Gracias por avisarnos. Si algo cambió, escríbenos y lo revisamos.',
                'type' => 'success',
            ]);
    }

    /**
     * Comentario del cliente dentro del hilo (dudas, cambios de alcance, etc.).
     */
    public function comment(Request $request, Quote $quote)
    {
        $validated = $request->validate([
            // Lo único que pedimos es el texto; el nombre es opcional.
            'name' => 'nullable|string|max:255',
            'email' => 'nullable|email|max:255',
            'body' => 'required|string|max:2000',
        ]);

        $response = $this->logResponse($request, $quote, 'comment', $validated);
        $this->notifier->commented($quote, $response->body);

        return back()->with('flash', [
            'message' => 'Comentario enviado. El equipo de DTW lo verá en la cotización.',
            'type' => 'success',
        ]);
    }

    /**
     * Marca los conceptos elegidos. Los obligatorios siempre quedan dentro.
     *
     * Un servicio incluido no puede ir solo: aceptarlo arrastra al servicio que
     * lo incluye (misma regla que la hoja pública).
     */
    private function applySelection(Quote $quote, array $selectedIds): void
    {
        $ids = collect($selectedIds)->map(fn ($id) => (int) $id)->unique();

        $items = $quote->items()->get()->keyBy(fn (QuoteItem $item) => $item->getKey());
        $hasRequired = $items->contains(fn (QuoteItem $item) => $item->is_required);

        if ($ids->isEmpty() && ! $hasRequired) {
            throw ValidationException::withMessages([
                'items' => 'Selecciona al menos un servicio para continuar.',
            ]);
        }

        $selected = [];

        foreach ($items as $id => $item) {
            $selected[$id] = $item->is_required || $ids->contains($id);
        }

        foreach ($items as $id => $item) {
            $parentId = $item->included_in_item_id;

            if ($selected[$id] && $parentId && $items->has($parentId)) {
                $selected[$parentId] = true;
            }
        }

        foreach ($items as $id => $item) {
            $item->is_selected = $selected[$id];
            $item->save();
        }
    }

    private function logResponse(
        Request $request,
        Quote $quote,
        string $type,
        array $data,
        ?float $subtotal = null,
        ?string $signature = null,
        ?array $device = null,
    ): QuoteResponse {
        return QuoteResponse::create([
            'quote_id' => $quote->getKey(),
            'type' => $type,
            'author' => 'client',
            // Si el cliente no escribió su nombre, el hilo se firma con el
            // cliente de la cotización: el panel nunca queda con "Cliente" a
            // secas y no le pedimos datos que DTW ya tiene.
            'author_name' => $data['name'] ?? $quote->client?->name,
            'author_email' => $data['email'] ?? null,
            'body' => isset($data['body']) ? trim((string) $data['body']) : ($data['comment'] ?? null),
            'subtotal' => $subtotal,
            'items_snapshot' => $this->totals->snapshot($quote->items()->get()),
            'signature' => $signature,
            'ip_address' => $request->ip(),
            'user_agent' => Str::limit((string) $request->userAgent(), 250, ''),
            'device_info' => $device,
        ]);
    }

    /**
     * Sólo se guardan las llaves conocidas y como texto corto: el navegador
     * manda estos datos y no queremos que un cliente cualquiera llene la
     * columna con basura arbitraria.
     *
     * @param  array<string, mixed>  $device
     * @return array<string, string|bool>|null
     */
    private function deviceInfo(array $device): ?array
    {
        $allowed = ['type', 'os', 'browser', 'model', 'platform', 'screen', 'language', 'timezone'];
        $clean = [];

        foreach ($allowed as $key) {
            if (! array_key_exists($key, $device)) {
                continue;
            }

            $value = $device[$key];

            if (! is_scalar($value)) {
                continue;
            }

            $text = trim((string) $value);

            if ($text === '') {
                continue;
            }

            $clean[$key] = Str::limit($text, 160, '');
        }

        return $clean === [] ? null : $clean;
    }

    /**
     * Primera visita: cuenta la vista y, si seguía en "Pendiente", la pasa a
     * "Enviado". Abrir el link ya es evidencia de que la cotización se envió,
     * pero no dispara ninguna notificación.
     */
    private function registerView(Request $request, Quote $quote): void
    {
        $sessionKey = 'quote_public_viewed_'.$quote->getKey();

        if ($request->session()->has($sessionKey)) {
            return;
        }

        $request->session()->put($sessionKey, true);

        $quote->views_count = (int) ($quote->views_count ?? 0) + 1;
        $quote->viewed_at = $quote->viewed_at ?? now();

        if ($quote->status === 'Pendiente') {
            $quote->status = 'Enviado';
            $quote->sent_at = $quote->sent_at ?? now();
        }

        // Ver no es editar: no debe mover `updated_at` ni el orden del panel.
        $quote->timestamps = false;
        $quote->save();
    }

    private function publicQuote(Quote $quote): Quote
    {
        return $quote->makeHidden([
            'user_id',
            'project_id',
            'budgeted_hours',
            'calculator_payload',
            'client_email',
            'client_phone',
            'company',
            'industry',
            'employees',
        ]);
    }
}
