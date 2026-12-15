<?php

namespace App\Http\Controllers;

use App\Mail\LeadNotification;
use App\Models\BankAccount;
use App\Models\Client;
use App\Models\ClientPayment;
use App\Models\Project;
use App\Models\Quote;
use App\Models\QuoteResponse;
use App\Services\QuoteTotalsService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Spatie\MediaLibrary\MediaCollections\Models\Media;

class QuoteController extends Controller
{
    public function index(Request $request)
    {
        $this->authorize('viewAny', Quote::class);

        $filters = $request->only(['search', 'status', 'sortField', 'sortOrder']);

        $sortField = $request->input('sortField', 'id');
        $sortOrder = $request->input('sortOrder', -1);
        $direction = ($sortOrder == 1 || $sortOrder === 'asc') ? 'asc' : 'desc';

        $search = $request->input('search');
        $status = $request->input('status');

        $quotes = Quote::query()
            ->select('quotes.*')
            ->with(['client:id,name,tax_id', 'client.contacts', 'project:id,name,quote_id'])
            ->withCount('items')
            ->withSum('payments as total_paid', 'amount')
            ->when($search, function ($query, $search) {
                $query->where(function ($q) use ($search) {
                    $q->where('quotes.id', 'like', "%{$search}%")
                        ->orWhere('quotes.status', 'like', "%{$search}%")
                        ->orWhere('quotes.title', 'like', "%{$search}%")
                        ->orWhere('quotes.amount', 'like', "%{$search}%")
                        ->orWhereHas('client', function ($clientQuery) use ($search) {
                            $clientQuery->where('name', 'like', "%{$search}%");
                        })
                        ->orWhere('quotes.client_name', 'like', "%{$search}%")
                        ->orWhereHas('project', function ($projectQuery) use ($search) {
                            $projectQuery->where('name', 'like', "%{$search}%");
                        });
                });
            })
            ->when($status, function ($query, $status) {
                $query->where('quotes.status', $status);
            });

        // La base contractual es lo aceptado por el cliente cuando existe;
        // si no, el monto cotizado. Ordenar por `amount` mentiría en las
        // cotizaciones donde el cliente aceptó solo algunos servicios.
        $finalAmountSql = '(
            (COALESCE(quotes.accepted_subtotal, quotes.amount) * (1 - COALESCE(quotes.percentage_discount, 0) / 100.0))
            * CASE WHEN quotes.needs_invoice = 1 THEN 1.16 ELSE 1.0 END
            - CASE WHEN quotes.aplica_retencion = 1 THEN COALESCE(quotes.isr_retention, 0) ELSE 0 END
        )';

        if ($sortField === 'client') {
            $clientTable = (new Client)->getTable();
            $quotes->orderByRaw("COALESCE((SELECT name FROM {$clientTable} WHERE {$clientTable}.id = quotes.client_id), quotes.client_name) $direction");
        } elseif ($sortField === 'final_amount' || $sortField === 'amount') {
            $quotes->orderByRaw("$finalAmountSql $direction");
        } elseif ($sortField === 'total_paid') {
            $quotes->orderBy('total_paid', $direction);
        } elseif ($sortField === 'balance') {
            $paymentTable = (new ClientPayment)->getTable();
            $quotes->orderByRaw("($finalAmountSql - COALESCE((SELECT SUM(amount) FROM {$paymentTable} WHERE {$paymentTable}.quote_id = quotes.id), 0)) $direction");
        } elseif ($sortField === 'project.name') {
            $projectTable = (new Project)->getTable();
            $quotes->orderByRaw("(SELECT name FROM {$projectTable} WHERE {$projectTable}.quote_id = quotes.id) $direction");
        } else {
            $validColumns = ['id', 'title', 'status', 'created_at', 'updated_at'];
            if (in_array($sortField, $validColumns)) {
                $quotes->orderBy('quotes.'.$sortField, $direction);
            } else {
                $quotes->orderBy('quotes.id', 'desc');
            }
        }

        $quotes = $quotes->paginate(15)->withQueryString();

        return Inertia::render('Quote/Index', [
            'quotes' => $quotes,
            'filters' => $filters,
        ]);
    }

    public function create()
    {
        $this->authorize('create', Quote::class);

        return Inertia::render('Quote/Create', [
            'clients' => Client::select('id', 'name', 'tax_id', 'address', 'regimen_fiscal')->get(),
            'bankAccounts' => BankAccount::orderBy('bank_name')->orderBy('id')->get(),
        ]);
    }

    public function store(Request $request)
    {
        $this->authorize('create', Quote::class);

        $pricingMode = $this->pricingMode($request);

        $validated = $request->validate([
            'client_id' => 'required|exists:clients,id',
            'title' => 'required|string|max:255',
            'description' => 'nullable|string',
            'amount' => [$pricingMode === 'global' ? 'required' : 'nullable', 'numeric', 'min:0'],
            'amount_usd' => 'nullable|numeric|min:0',
            'currency' => ['nullable', Rule::in(['MXN', 'USD'])],
            'valid_until' => 'required|date',
            'payment_type' => 'required|string|max:255',
            'work_days' => 'required|integer|min:1',
            'budgeted_hours' => 'nullable|integer|min:0',
            'percentage_discount' => 'nullable|numeric|min:0|max:100',
            'show_process' => 'required|boolean',
            'show_benefits' => 'required|boolean',
            'show_bank_info' => 'required|boolean',
            'bank_account_id' => ['nullable', Rule::exists('bank_accounts', 'id')],
            'show_tax_breakdown' => 'required|boolean',
            'show_item_quantities' => 'sometimes|boolean',
            'needs_invoice' => 'required|boolean',
            'items' => 'array|max:60',
            'items.*.name' => 'required|string|max:255',
            'items.*.description' => 'nullable|string|max:1000',
            'items.*.quantity' => 'nullable|numeric|min:0.01|max:9999',
            'items.*.unit_price' => 'nullable|numeric|min:0',
            'items.*.included_in' => 'nullable|integer|min:0',
            'items.*.is_required' => 'nullable|boolean',
            'items.*.is_selected' => 'nullable|boolean',
        ]);

        $items = $validated['items'] ?? [];

        // Una cotización por conceptos sin conceptos sería un documento en $0.
        if ($pricingMode === 'services' && count($items) === 0) {
            throw ValidationException::withMessages([
                'items' => 'Agrega al menos un servicio a la cotización.',
            ]);
        }

        $this->validateIncludedReferences($pricingMode === 'services' ? $items : []);

        // Calcular retención ISR (RESICO): solo Persona Moral + Factura.
        // El servicio de totales la vuelve a calcular sobre la base final.
        $isrRetention = $this->computeIsrRetention(
            (float) ($validated['amount'] ?? 0),
            (float) ($validated['percentage_discount'] ?? 0),
            (bool) $validated['needs_invoice'],
            (int) $validated['client_id']
        );

        $quote = Quote::create([
            'client_id' => $validated['client_id'],
            'user_id' => auth()->id(),
            'title' => $validated['title'],
            'description' => $validated['description'] ?? null,
            'amount' => $validated['amount'] ?? 0,
            // En modo global el monto siempre es en pesos; la referencia en
            // dólares sobra cuando el precio ya se captura por concepto.
            'amount_usd' => $pricingMode === 'services' ? null : ($validated['amount_usd'] ?? null),
            'currency' => $pricingMode === 'services' ? ($validated['currency'] ?? 'MXN') : 'MXN',
            'valid_until' => $validated['valid_until'],
            'payment_type' => $validated['payment_type'],
            'work_days' => $validated['work_days'],
            'budgeted_hours' => $validated['budgeted_hours'] ?? null,
            'percentage_discount' => $validated['percentage_discount'] ?? 0,
            'show_process' => $validated['show_process'],
            'show_benefits' => $validated['show_benefits'],
            'show_bank_info' => $validated['show_bank_info'],
            'bank_account_id' => $validated['bank_account_id'] ?? null,
            'show_tax_breakdown' => $validated['show_tax_breakdown'],
            'show_item_quantities' => $validated['show_item_quantities'] ?? true,
            'needs_invoice' => $validated['needs_invoice'],
            'isr_retention' => $isrRetention,
            'aplica_retencion' => true, // Nuevas cotizaciones: aplicar regla RESICO
            'quote_code' => $this->generateQuoteCode(),
            'status' => 'Pendiente',
            'origin' => 'Interno',
        ]);

        $this->saveItems($quote, $pricingMode, $items);

        return redirect()->route('quotes.show', $quote->id)->with('flash', [
            'message' => 'Cotización creada con éxito.',
            'type' => 'success',
        ]);
    }

    public function show(Quote $quote)
    {
        $this->authorize('view', $quote);

        $quote->load('client.contacts', 'media', 'payments.media', 'items.includedInItem', 'responses.user:id,name', 'bankAccount');

        return Inertia::render('Quote/Show', [
            'quote' => $quote,
            'whatsappPhone' => $quote->whatsappPhone(),
        ]);
    }

    public function edit(Quote $quote)
    {
        $this->authorize('update', $quote);

        if ($quote->status === 'Pagado') {
            return $this->pagadaNoSeEdita();
        }

        $quote->load('items.includedInItem', 'bankAccount');

        return Inertia::render('Quote/Edit', [
            'quote' => $quote,
            'clients' => Client::select('id', 'name', 'tax_id', 'address', 'regimen_fiscal')->get(),
            'bankAccounts' => BankAccount::orderBy('bank_name')->orderBy('id')->get(),
        ]);
    }

    public function update(Request $request, Quote $quote)
    {
        $this->authorize('update', $quote);

        // `Pagado` es un estado contable: para corregir el contenido primero se
        // regresa a Aceptado, así los pagos y el saldo siguen cuadrando.
        if ($quote->status === 'Pagado') {
            return $this->pagadaNoSeEdita();
        }

        $pricingMode = $this->pricingMode($request);

        $validated = $request->validate([
            'client_id' => 'required|exists:clients,id',
            'title' => 'required|string|max:255',
            'description' => 'nullable|string',
            'amount' => [$pricingMode === 'global' ? 'required' : 'nullable', 'numeric', 'min:0'],
            'amount_usd' => 'nullable|numeric|min:0',
            'currency' => ['nullable', Rule::in(['MXN', 'USD'])],
            'valid_until' => 'required|date',
            'payment_type' => 'required|string|max:255',
            'work_days' => 'required|integer|min:1',
            'budgeted_hours' => 'nullable|integer|min:0',
            'percentage_discount' => 'nullable|numeric|min:0|max:100',
            'show_process' => 'required|boolean',
            'show_benefits' => 'required|boolean',
            'show_bank_info' => 'required|boolean',
            'bank_account_id' => ['nullable', Rule::exists('bank_accounts', 'id')],
            'show_tax_breakdown' => 'required|boolean',
            'show_item_quantities' => 'sometimes|boolean',
            'needs_invoice' => 'required|boolean',
            'items' => 'array|max:60',
            'items.*.name' => 'required|string|max:255',
            'items.*.description' => 'nullable|string|max:1000',
            'items.*.quantity' => 'nullable|numeric|min:0.01|max:9999',
            'items.*.unit_price' => 'nullable|numeric|min:0',
            'items.*.included_in' => 'nullable|integer|min:0',
            'items.*.is_required' => 'nullable|boolean',
            'items.*.is_selected' => 'nullable|boolean',
        ]);

        $items = $validated['items'] ?? [];
        unset($validated['items'], $validated['pricing_mode']);

        if ($pricingMode === 'services' && count($items) === 0) {
            throw ValidationException::withMessages([
                'items' => 'Agrega al menos un servicio a la cotización.',
            ]);
        }

        $this->validateIncludedReferences($pricingMode === 'services' ? $items : []);

        if ($pricingMode === 'global') {
            $validated['amount'] = (float) ($validated['amount'] ?? 0);
        } else {
            // En modo conceptos el monto se calcula de la lista, no del formulario.
            unset($validated['amount']);
        }

        // La moneda es una sola para todos los conceptos. El monto global se
        // captura en pesos, así que nunca hereda el USD de los servicios.
        $validated['currency'] = $pricingMode === 'services'
            && ($validated['currency'] ?? $quote->currency ?? 'MXN') === 'USD'
            ? 'USD'
            : 'MXN';
        $validated['amount_usd'] = $pricingMode === 'services' ? null : ($validated['amount_usd'] ?? null);

        // Retención provisional; el servicio de totales la recalcula sobre la
        // base contractual ya guardada (monto cotizado o total aceptado).
        $validated['isr_retention'] = $this->computeIsrRetention(
            (float) ($validated['amount'] ?? $quote->amount),
            (float) ($validated['percentage_discount'] ?? 0),
            (bool) $validated['needs_invoice'],
            (int) $validated['client_id']
        );

        $quote->update($validated);

        $this->saveItems($quote, $pricingMode, $items);

        $message = 'Cotización actualizada con éxito.';

        if ($quote->accepted_subtotal !== null) {
            $message .= ' Total aceptado: $'.number_format((float) $quote->accepted_subtotal, 2).' '.($quote->currency ?: 'MXN').'.';
        }

        return redirect()->route('quotes.show', $quote->id)->with('flash', [
            'message' => $message,
            'type' => 'success',
        ]);
    }

    public function destroy(Quote $quote)
    {
        $this->authorize('delete', $quote);

        if (in_array($quote->status, ['Aceptado', 'Pagado'])) {
            return back()->with('flash', [
                'message' => 'No se puede eliminar una cotización aceptada o pagada.',
                'type' => 'error',
            ]);
        }

        $quote->delete();

        return back()->with('flash', [
            'message' => 'Cotización eliminada correctamente.',
            'type' => 'success',
        ]);
    }

    public function updateStatus(Request $request, Quote $quote)
    {
        $this->authorize('update', $quote);

        $validated = $request->validate([
            'status' => ['required', Rule::in(['Enviado', 'Aceptado', 'Rechazado', 'Pagado'])],
            'date' => ['nullable', 'date'],
        ]);

        $canUpdate = false;

        // Si es un pase directo a "Pagado" desde cualquier estado activo (Pendiente, Enviado, Aceptado)
        if ($validated['status'] === 'Pagado' && in_array($quote->status, ['Pendiente', 'Enviado', 'Aceptado'])) {
            $canUpdate = true;
            // Si nos envían la fecha desde Vue (del último pago), la usamos.
            if (! empty($validated['date'])) {
                $quote->paid_at = $validated['date'];
            } else {
                // Si no, buscamos el último pago registrado en base de datos.
                $latestPayment = $quote->payments()->latest('payment_date')->first();
                $quote->paid_at = $latestPayment ? $latestPayment->payment_date : now();
            }

            // Si pasó a pagado directo sin ser aceptado (e.g. Enviado -> Pagado), automáticamente aceptamos también.
            if (! $quote->accepted_at) {
                $quote->accepted_at = $quote->paid_at;
            }
        }
        // Lógica de transiciones regulares
        else {
            switch ($quote->status) {
                case 'Pendiente':
                    if ($validated['status'] === 'Enviado') {
                        $canUpdate = true;
                        if (! $quote->sent_at) {
                            $quote->sent_at = now();
                        }
                    }
                    break;
                case 'Enviado':
                    if (in_array($validated['status'], ['Aceptado', 'Rechazado'])) {
                        $canUpdate = true;
                        if ($validated['status'] === 'Aceptado' && ! $quote->accepted_at) {
                            $quote->accepted_at = now();
                        } elseif ($validated['status'] === 'Rechazado' && ! $quote->rejected_at) {
                            $quote->rejected_at = now();
                        }
                    }
                    break;
                case 'Rechazado':
                    if (in_array($validated['status'], ['Aceptado', 'Enviado'])) {
                        $canUpdate = true;
                        if ($validated['status'] === 'Aceptado' && ! $quote->accepted_at) {
                            $quote->accepted_at = now();
                        }
                    }
                    break;
                case 'Aceptado':
                    if (in_array($validated['status'], ['Enviado', 'Rechazado'])) {
                        $canUpdate = true;
                        if ($validated['status'] === 'Rechazado' && ! $quote->rejected_at) {
                            $quote->rejected_at = now();
                        }
                    }
                    break;
                case 'Pagado':
                    if (in_array($validated['status'], ['Aceptado'])) {
                        $canUpdate = true; // Permite regresar a aceptado si se revierte un pago
                    }
                    break;
            }
        }

        if (! $canUpdate) {
            return back()->with('flash', [
                'message' => 'No se puede cambiar al estado seleccionado.',
                'type' => 'error',
            ]);
        }

        $quote->status = $validated['status'];

        $totals = app(QuoteTotalsService::class);

        if (in_array($quote->status, ['Aceptado', 'Pagado'], true)) {
            // Aceptar fija el total aceptado con los conceptos marcados. El
            // admin puede ajustar esa selección editando la cotización.
            $totals->applyTotals($quote, $quote->items()->get());
        } else {
            // Rechazar o reabrir: se vuelve a cobrar el monto cotizado.
            $totals->clearAcceptanceTotal($quote);
        }

        $quote->save();

        $message = 'Estado de la cotización actualizado.';

        if ($quote->accepted_subtotal !== null) {
            $message .= ' Total aceptado: $'.number_format((float) $quote->accepted_subtotal, 2).' '.($quote->currency ?: 'MXN').'.';
        }

        return back()->with('flash', [
            'message' => $message,
            'type' => 'success',
        ]);
    }

    public function updateDates(Request $request, Quote $quote)
    {
        $this->authorize('update', $quote);

        $validated = $request->validate([
            'field' => ['required', Rule::in(['created_at', 'sent_at', 'accepted_at', 'rejected_at', 'paid_at'])],
            'date' => 'required|date',
        ]);

        $field = $validated['field'];
        $quote->$field = $validated['date'];

        $quote->timestamps = false;
        $quote->save();

        return back()->with('flash', [
            'message' => 'Fecha actualizada correctamente.',
            'type' => 'success',
        ]);
    }

    public function handleWebRequest(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'client_name' => 'required|string|max:255',
            'client_email' => 'required|email|max:255',
            'client_phone' => 'required|string|max:50',
            'company' => 'required|string|max:255',
            'industry' => 'required|string|max:255',
            'employees' => 'nullable|string|max:50',
            'title' => 'nullable|string|max:255',
            'description' => 'required|string|max:5000',
            'locale' => 'nullable|string|in:es,en',
            // Resultado opcional de la calculadora financiera de la landing.
            // Los porcentajes se validan con un techo amplio y se acotan
            // en normalizeCalculatorPayload() para no rechazar un lead válido.
            'calculator' => 'nullable|array',
            'calculator.scenario' => 'nullable|string|max:50',
            'calculator.scenario_label' => 'nullable|string|max:255',
            'calculator.monthly_cost' => 'nullable|numeric|min:0|max:999999999',
            'calculator.recoverable' => 'nullable|numeric|min:0|max:999999999',
            'calculator.annual_saving' => 'nullable|numeric|min:0|max:999999999',
            'calculator.improvement' => 'nullable|numeric|min:0|max:1000',
            'calculator.inputs' => 'nullable|array',
        ]);

        if ($validator->fails()) {
            return back()->withErrors($validator)->withInput();
        }

        $calculator = $this->normalizeCalculatorPayload($request->input('calculator'));
        $description = trim((string) $request->input('description')).$this->buildCalculatorSummary($calculator);
        $industry = (string) $request->input('industry');

        try {
            $quote = Quote::create([
                'user_id' => null,
                'client_name' => $request->input('client_name'),
                'client_email' => $request->input('client_email'),
                'client_phone' => $request->input('client_phone'),
                'company' => $request->input('company'),
                'industry' => $industry,
                'employees' => $request->input('employees'),
                'calculator_payload' => $calculator,
                'locale' => $request->input('locale') ?: app()->getLocale(),
                'quote_code' => $this->generateQuoteCode(),
                'title' => $request->input('title') ?: Str::limit('Diagnóstico gratuito · '.$industry, 250, ''),
                'description' => $description,
                'amount' => 0.00,
                'status' => 'Pendiente',
                'origin' => 'Web',
                'valid_until' => now()->addDays(30),
            ]);
        } catch (\Exception $e) {
            Log::error('Error al crear la cotización: '.$e->getMessage());

            return back()->with('flash', [
                'message' => 'Hubo un problema al enviar tu solicitud. Por favor, intenta de nuevo más tarde.',
                'type' => 'error',
            ]);
        }

        $this->notifyNewLead($quote);

        return back()->with('flash', [
            'message' => '¡Tu solicitud ha sido enviada con éxito!',
            'type' => 'success',
        ]);
    }

    /**
     * Limpia y acota el payload de la calculadora antes de guardarlo.
     * Devuelve null cuando el prospecto no usó la calculadora.
     */
    private function normalizeCalculatorPayload($calculator): ?array
    {
        if (! is_array($calculator) || empty($calculator)) {
            return null;
        }

        $money = function ($value): float {
            return round(max(0, (float) $value), 2);
        };

        $inputs = [];
        if (isset($calculator['inputs']) && is_array($calculator['inputs'])) {
            foreach ($calculator['inputs'] as $key => $value) {
                if (! is_string($key)) {
                    continue;
                }

                $inputs[Str::limit($key, 60, '')] = is_numeric($value)
                    ? round((float) $value, 4)
                    : Str::limit((string) $value, 120, '');
            }
        }

        // La mejora es un porcentaje: se acota entre 0 y 100.
        $improvement = min(100, max(0, round((float) ($calculator['improvement'] ?? 0), 2)));

        return [
            'scenario' => isset($calculator['scenario'])
                ? Str::limit((string) $calculator['scenario'], 50, '')
                : null,
            'scenario_label' => isset($calculator['scenario_label'])
                ? Str::limit((string) $calculator['scenario_label'], 120, '')
                : null,
            'monthly_cost' => $money($calculator['monthly_cost'] ?? 0),
            'recoverable' => $money($calculator['recoverable'] ?? 0),
            'annual_saving' => $money($calculator['annual_saving'] ?? 0),
            'improvement' => $improvement,
            'inputs' => $inputs,
        ];
    }

    /**
     * Añade al texto libre del prospecto un resumen legible de la calculadora
     * para que el lead sea interpretable desde el panel de cotizaciones.
     */
    private function buildCalculatorSummary(?array $calculator): string
    {
        if (! $calculator) {
            return '';
        }

        $money = fn ($value) => '$'.number_format((float) $value, 2).' MXN';

        $lines = [
            '',
            '',
            '--- Resumen de la calculadora financiera ---',
            'Escenario: '.($calculator['scenario_label'] ?: ($calculator['scenario'] ?: 'No especificado')),
            'Costo mensual estimado del problema: '.$money($calculator['monthly_cost']),
            'Monto recuperable al mes: '.$money($calculator['recoverable']),
            'Ahorro potencial anual: '.$money($calculator['annual_saving']),
            'Mejora estimada: '.number_format((float) $calculator['improvement'], 1).'%',
        ];

        if (! empty($calculator['inputs'])) {
            $pairs = [];
            foreach ($calculator['inputs'] as $key => $value) {
                $pairs[] = $key.': '.$value;
            }
            $lines[] = 'Datos capturados -> '.implode(' · ', $pairs);
        }

        return implode("\n", $lines);
    }

    /**
     * Avisa al equipo por correo. Nunca interrumpe el envío del prospecto:
     * si el correo falla, el lead ya quedó guardado y solo se registra un warning.
     */
    private function notifyNewLead(Quote $quote): void
    {
        $recipient = config('dtw.lead_email');

        if (empty($recipient)) {
            return;
        }

        try {
            Mail::to($recipient)->send(new LeadNotification($quote));
        } catch (\Throwable $e) {
            Log::warning('No se pudo enviar la notificación del lead '.$quote->quote_code.': '.$e->getMessage());
        }
    }

    /**
     * Calcula la retención de ISR (1.25%) para el régimen RESICO.
     * Solo aplica si el cliente es Persona Moral y la cotización requiere factura.
     */
    private function computeIsrRetention(float $amount, float $percentageDiscount, bool $needsInvoice, int $clientId): float
    {
        return app(QuoteTotalsService::class)
            ->isrRetentionFor($amount, $percentageDiscount, $needsInvoice, $clientId);
    }

    /**
     * Guarda los conceptos según el modo de precio y recalcula los totales.
     *
     * En modo `global` la lista de conceptos no define el precio, así que se
     * descarta: dejar conceptos viejos haría que la vista previa mostrara
     * servicios que ya no forman parte del monto.
     */
    private function saveItems(Quote $quote, string $pricingMode, array $items): void
    {
        $totals = app(QuoteTotalsService::class);

        $totals->syncItems($quote, $pricingMode === 'services' ? $items : []);
        $totals->recalculate($quote);
    }

    /**
     * Valida las referencias «Incluido en» que manda el formulario.
     *
     * `included_in` es el índice (base 0) del servicio padre dentro del mismo
     * arreglo de `items`. El padre debe tener precio y no puede ser el mismo
     * renglón; un servicio con precio tampoco puede ir «incluido en» otro.
     */
    private function validateIncludedReferences(array $items): void
    {
        $rows = array_values($items);
        $errors = [];

        foreach ($rows as $index => $row) {
            if (! array_key_exists('included_in', $row) || $row['included_in'] === null || $row['included_in'] === '') {
                continue;
            }

            $hasPrice = array_key_exists('unit_price', $row) && $row['unit_price'] !== null && $row['unit_price'] !== '';

            if ($hasPrice) {
                $errors["items.{$index}.included_in"] = 'Solo un servicio «Sin costo» puede estar incluido en otro.';
                continue;
            }

            $parentIndex = filter_var($row['included_in'], FILTER_VALIDATE_INT);
            $parent = $parentIndex === false ? null : ($rows[$parentIndex] ?? null);

            if ($parentIndex === $index) {
                $errors["items.{$index}.included_in"] = 'Un servicio no puede estar incluido en sí mismo.';
            } elseif ($parent === null || trim((string) ($parent['name'] ?? '')) === '') {
                $errors["items.{$index}.included_in"] = 'Selecciona el servicio que incluye a este concepto.';
            } elseif (! array_key_exists('unit_price', $parent) || $parent['unit_price'] === null || $parent['unit_price'] === '') {
                $errors["items.{$index}.included_in"] = 'El servicio que incluye debe tener precio.';
            }
        }

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }
    }

    /**
     * `services` = el precio sale de los conceptos; `global` = monto único.
     */
    private function pricingMode(Request $request): string
    {
        $mode = $request->input('pricing_mode');

        if (in_array($mode, ['global', 'services'], true)) {
            return $mode;
        }

        // Compatibilidad: los formularios antiguos no mandan pricing_mode.
        return count((array) $request->input('items', [])) > 0 ? 'services' : 'global';
    }

    /**
     * Las cotizaciones pagadas no se editan: se regresan a `Aceptado`, se
     * corrige y se vuelven a marcar. Así el saldo y los pagos siguen cuadrando.
     */
    private function pagadaNoSeEdita()
    {
        return back()->with('flash', [
            'message' => 'La cotización está pagada. Regrésala a Aceptado para poder editarla.',
            'type' => 'error',
        ]);
    }

    /**
     * Respuesta del equipo dentro del hilo público de la cotización.
     */
    public function storeResponse(Request $request, Quote $quote)
    {
        $this->authorize('view', $quote);

        $validated = $request->validate([
            'body' => 'required|string|max:2000',
        ]);

        QuoteResponse::create([
            'quote_id' => $quote->getKey(),
            'type' => 'comment',
            'author' => 'team',
            'user_id' => $request->user()->id,
            'author_name' => $request->user()->name,
            'author_email' => $request->user()->email,
            'body' => trim($validated['body']),
        ]);

        return back()->with('flash', [
            'message' => 'Respuesta enviada. El cliente la verá en el link de la cotización.',
            'type' => 'success',
        ]);
    }

    private function generateQuoteCode()
    {
        $year = date('Y');
        $lastQuote = Quote::whereYear('created_at', $year)->latest('id')->first();
        $nextNumber = $lastQuote ? (int) substr($lastQuote->quote_code, -4) + 1 : 1;

        return 'COT-'.$year.'-'.str_pad($nextNumber, 4, '0', STR_PAD_LEFT);
    }

    public function storeInvoice(Request $request, Quote $quote)
    {
        $this->authorize('update', $quote);

        $request->validate([
            'invoice_file' => 'required|file|mimes:pdf,jpg,jpeg,png,xml|max:5120',
        ]);

        try {
            $quote->addMediaFromRequest('invoice_file')
                ->toMediaCollection('invoices');
        } catch (\Exception $e) {
            Log::error('Error al subir archivo de factura: '.$e->getMessage());

            return back()->with('flash', [
                'message' => 'Hubo un problema al subir el archivo.',
                'type' => 'error',
            ]);
        }

        return back()->with('flash', [
            'message' => 'Factura adjuntada con éxito.',
            'type' => 'success',
        ]);
    }

    public function destroyInvoice(Quote $quote, Media $media)
    {
        $this->authorize('update', $quote);

        if ($media->model_id !== $quote->id || $media->model_type !== Quote::class) {
            return back()->with('flash', ['message' => 'Acción no autorizada.', 'type' => 'error']);
        }
        $media->delete();

        return back()->with('flash', ['message' => 'Archivo eliminado correctamente.', 'type' => 'success']);
    }
}
