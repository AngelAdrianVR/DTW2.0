<?php

namespace App\Http\Controllers;

use App\Models\Quote;
use App\Models\QuoteResponse;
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
        // Abrir el link es la señal de que la cotización llegó al cliente: se
        // avisa a la campana del panel (sólo la primera vez).
        if ($this->registerView($request, $quote)) {
            $this->notifier->viewed($quote);
        }

        $quote->load([
            'client:id,name,tax_id,address,regimen_fiscal',
            'items',
            'responses.user:id,name',
        ]);

        return Inertia::render('Quote/Public/Show', [
            'quote' => $this->publicQuote($quote),
            'canDecide' => $quote->isDecidable(),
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
        ]);

        if ($quote->items()->exists()) {
            $this->applySelection($quote, $validated['items'] ?? []);
        }

        $this->totals->accept($quote);

        $this->logResponse($request, $quote, 'accepted', $validated, $quote->accepted_subtotal ?? $quote->amount);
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
     * Vista imprimible sin sesión: misma plantilla que usa el panel.
     *
     * Acepta `?items=1,2,3` con los conceptos que el cliente tiene marcados en
     * pantalla. Así el PDF (y el "Guardar como PDF" del navegador) muestra
     * exactamente lo que autorizó, con el total calculado sólo sobre eso.
     */
    public function pdf(Request $request, Quote $quote)
    {
        $quote->load('client:id,name,tax_id,address,regimen_fiscal', 'items');

        return Inertia::render('Quote/Public/Print', [
            'quote' => $this->publicQuote($quote),
            'selectedIds' => $this->selectionFromRequest($request, $quote),
        ]);
    }

    /**
     * Traduce `?items=` a la lista de ids que el documento debe cobrar.
     *
     * Devuelve `null` cuando el parámetro no viene (la hoja usa lo que ya está
     * guardado) y sólo acepta ids que pertenezcan a esta cotización. Los
     * conceptos obligatorios siempre quedan dentro, igual que al aceptar.
     */
    private function selectionFromRequest(Request $request, Quote $quote): ?array
    {
        if (! $request->query->has('items')) {
            return null;
        }

        $raw = $request->query('items', '');

        $requested = collect(explode(',', is_array($raw) ? implode(',', $raw) : (string) $raw))
            ->map(fn ($id) => (int) trim($id))
            ->filter()
            ->unique();

        return $quote->items
            ->filter(fn ($item) => $item->is_required || $requested->contains($item->getKey()))
            ->map(fn ($item) => $item->getKey())
            ->values()
            ->all();
    }

    /**
     * Marca los conceptos elegidos. Los obligatorios siempre quedan dentro.
     */
    private function applySelection(Quote $quote, array $selectedIds): void
    {
        $ids = collect($selectedIds)->map(fn ($id) => (int) $id)->unique();

        $items = $quote->items()->get();
        $hasRequired = $items->contains(fn ($item) => $item->is_required);

        if ($ids->isEmpty() && ! $hasRequired) {
            throw ValidationException::withMessages([
                'items' => 'Selecciona al menos un servicio para continuar.',
            ]);
        }

        foreach ($items as $item) {
            $item->is_selected = $item->is_required || $ids->contains($item->getKey());
            $item->save();
        }
    }

    private function logResponse(Request $request, Quote $quote, string $type, array $data, ?float $subtotal = null): QuoteResponse
    {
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
            'ip_address' => $request->ip(),
            'user_agent' => Str::limit((string) $request->userAgent(), 250, ''),
        ]);
    }

    /**
     * Primera visita: cuenta la vista y, si seguía en "Pendiente", la pasa a
     * "Enviado". Abrir el link ya es evidencia de que la cotización se envió.
     *
     * Devuelve `true` sólo cuando es la primera vez que alguien la abre (nunca
     * había `viewed_at`): así la campana avisa una sola vez.
     */
    private function registerView(Request $request, Quote $quote): bool
    {
        $sessionKey = 'quote_public_viewed_'.$quote->getKey();

        if ($request->session()->has($sessionKey)) {
            return false;
        }

        $request->session()->put($sessionKey, true);

        $firstView = $quote->viewed_at === null;

        $quote->views_count = (int) ($quote->views_count ?? 0) + 1;
        $quote->viewed_at = $quote->viewed_at ?? now();

        if ($quote->status === 'Pendiente') {
            $quote->status = 'Enviado';
            $quote->sent_at = $quote->sent_at ?? now();
        }

        // Ver no es editar: no debe mover `updated_at` ni el orden del panel.
        $quote->timestamps = false;
        $quote->save();

        return $firstView;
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
