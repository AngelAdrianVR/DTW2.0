<?php

namespace App\Http\Controllers;

use App\Models\tpspDeliveryPayment;
use App\Models\tpspInventoryMovement;
use App\Models\tpspKitComponent;
use App\Models\tpspProduct;
use App\Models\tpspProductionOrder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class TpspProductionOrderController extends Controller
{
    /**
     * Muestra la lista de órdenes de producción.
     */
    public function index()
    {
        // Se agregó orderBy('created_at', 'desc') para mostrar la más nueva arriba
        // Y withSum() para calcular totales y abonos en tiempo real y mostrar "Cerrada / Pagada"
        $orders = TpspProductionOrder::with('product')
            ->withSum(['inventoryMovements as total_price_sum' => function ($query) {
                $query->where('type', 'Venta');
            }], 'total_price')
            ->withSum(['inventoryMovements as amount_paid_sum' => function ($query) {
                $query->where('type', 'Venta');
            }], 'amount_paid')
            ->orderBy('created_at', 'desc')
            ->get();

        return $orders;
    }

    /**
     * Almacena una nueva orden de producción.
     * Descuenta los materiales del inventario al momento de crearla.
     */
    public function store(Request $request)
    {
        $validatedData = $request->validate([
            'product_id' => 'required|exists:tpsp_products,id',
            'quantity_requested' => 'required|integer|min:1',
            'due_date' => 'nullable|date',
            'notes' => 'nullable|string',
        ]);

        $nextId = (TpspProductionOrder::max('id') ?? 0) + 1;
        $validatedData['order_number'] = 'TPSP-'.str_pad($nextId, 4, '0', STR_PAD_LEFT);
        $validatedData['status'] = 'Pendiente';

        $warnings = [];
        $kitProduct = tpspProduct::find($validatedData['product_id']);
        $quantityRequested = $validatedData['quantity_requested'];

        if ($kitProduct && $kitProduct->is_kit) {
            $components = tpspKitComponent::where('kit_product_id', $kitProduct->id)
                ->with('componentProduct')
                ->get();

            try {
                DB::beginTransaction();

                $order = TpspProductionOrder::create($validatedData);

                foreach ($components as $component) {
                    $componentProduct = $component->componentProduct;
                    if (! $componentProduct) {
                        continue;
                    }

                    $requiredQty = $component->quantity_required * $quantityRequested;

                    // Descontar del inventario (permite quedar negativo)
                    $componentProduct->decrement('stock', $requiredQty);
                    $componentProduct->refresh();

                    tpspInventoryMovement::create([
                        'product_id' => $component->component_product_id,
                        'quantity' => -$requiredQty,
                        'type' => 'Consumo_Produccion',
                        'reference_type' => TpspProductionOrder::class,
                        'reference_id' => $order->id,
                        'notes' => "Consumo inicial para Kit: {$kitProduct->name}. Orden: {$order->order_number} ({$quantityRequested} unid.)",
                    ]);

                    if ($componentProduct->stock < 0) {
                        $warnings[] = "⚠️ {$componentProduct->name}: stock en NEGATIVO ({$componentProduct->stock}) tras descontar {$requiredQty} para producir {$quantityRequested} unidad(es).";
                    }
                }

                DB::commit();
            } catch (\Exception $e) {
                DB::rollBack();

                return response()->json(['message' => 'Error al crear la orden: '.$e->getMessage()], 500);
            }
        } else {
            $order = TpspProductionOrder::create($validatedData);
        }

        $order->load('product');

        $response = $order->toArray();
        if (! empty($warnings)) {
            $response['warnings'] = $warnings;
        }

        return response()->json($response, 201);
    }

    /**
     * Actualiza los campos básicos de una orden de producción.
     * Ajusta el inventario de componentes según el delta de cantidad.
     */
    public function update(Request $request, $id)
    {
        $order = TpspProductionOrder::findOrFail($id);
        $oldQuantity = $order->quantity_requested;
        $oldProduced = (int) $order->quantity_produced;
        $delivered = (int) ($order->quantity_delivered ?? 0);

        $validatedData = $request->validate([
            'quantity_requested' => 'required|integer|min:1',
            'due_date' => 'nullable|date',
            'notes' => 'nullable|string',
            // Corrección de la producción ya registrada. Es opcional, pero
            // obligatoria cuando se quiere bajar la meta por debajo de lo producido.
            'quantity_produced' => 'nullable|integer|min:0',
        ]);

        $newQuantity = (int) $validatedData['quantity_requested'];
        $newProduced = array_key_exists('quantity_produced', $validatedData) && $validatedData['quantity_produced'] !== null
            ? (int) $validatedData['quantity_produced']
            : $oldProduced;
        $delta = $newQuantity - $oldQuantity;

        // No se puede pedir menos de lo que ya se entregó al cliente.
        if ($newQuantity < $delivered) {
            return response()->json([
                'message' => "Ya entregaste {$delivered} unidad(es): la cantidad solicitada no puede ser menor.",
            ], 422);
        }

        // Si la orden ya tiene producción y la meta baja, hay que corregir también
        // la producción registrada (así no hay que borrar la orden para arreglarla).
        if ($newQuantity < $oldProduced && ! $request->has('quantity_produced')) {
            return response()->json([
                'message' => 'No puedes reducir la cantidad solicitada por debajo de lo ya producido ('.$oldProduced.' unidades).',
                'requires_production_adjustment' => true,
            ], 422);
        }

        if ($newProduced > $newQuantity) {
            return response()->json([
                'message' => "La producción registrada ({$newProduced}) no puede ser mayor que la cantidad solicitada ({$newQuantity}).",
            ], 422);
        }

        if ($newProduced < $delivered) {
            return response()->json([
                'message' => "No puedes dejar la producción ({$newProduced}) por debajo de lo ya entregado ({$delivered}).",
            ], 422);
        }

        $warnings = [];
        $kitProduct = tpspProduct::find($order->product_id);
        $components = collect();

        if ($kitProduct && $kitProduct->is_kit) {
            $components = tpspKitComponent::where('kit_product_id', $kitProduct->id)
                ->with('componentProduct')
                ->get();

            // Solo ajustar inventario si hay un delta real
            if ($delta != 0) {
                try {
                    DB::beginTransaction();

                    foreach ($components as $component) {
                        $componentProduct = $component->componentProduct;
                        if (! $componentProduct) {
                            continue;
                        }

                        $adjustQty = $component->quantity_required * abs($delta);

                        if ($delta > 0) {
                            // === AUMENTO: descontar materiales del inventario ===
                            $componentProduct->decrement('stock', $adjustQty);
                            // Refrescar para obtener el stock real después del decremento
                            $componentProduct->refresh();

                            tpspInventoryMovement::create([
                                'product_id' => $component->component_product_id,
                                'quantity' => -$adjustQty,
                                'type' => 'Consumo_Produccion',
                                'reference_type' => TpspProductionOrder::class,
                                'reference_id' => $order->id,
                                'notes' => "Consumo por ampliación de orden: {$kitProduct->name}. Orden: {$order->order_number} (+{$delta} unid.)",
                            ]);

                            if ($componentProduct->stock < 0) {
                                $warnings[] = "⚠️ {$componentProduct->name}: stock en NEGATIVO ({$componentProduct->stock}) tras descontar {$adjustQty} para cubrir el aumento de {$delta} unidad(es).";
                            }
                        } else {
                            // === DISMINUCIÓN: regresar materiales al inventario ===
                            $componentProduct->increment('stock', $adjustQty);
                            $componentProduct->refresh();

                            tpspInventoryMovement::create([
                                'product_id' => $component->component_product_id,
                                'quantity' => $adjustQty,
                                'type' => 'Ajuste',
                                'reference_type' => TpspProductionOrder::class,
                                'reference_id' => $order->id,
                                'notes' => "Devolución por reducción de orden: {$kitProduct->name}. Orden: {$order->order_number} ({$delta} unid.)",
                            ]);
                        }
                    }

                    DB::commit();
                } catch (\Exception $e) {
                    DB::rollBack();

                    return response()->json(['message' => 'Error al ajustar inventario: '.$e->getMessage()], 500);
                }
            }

            // === SIEMPRE: Calcular proyección de inventario para lo que falta producir ===
            $remainingToProduce = $newQuantity - $newProduced;

            foreach ($components as $component) {
                $componentProduct = $component->componentProduct;
                if (! $componentProduct) {
                    continue;
                }

                $neededTotal = $component->quantity_required * $remainingToProduce;
                // Re-leer el stock fresco
                $freshProduct = tpspProduct::find($componentProduct->id);
                $futureStock = $freshProduct ? ($freshProduct->stock - $neededTotal) : ($componentProduct->stock - $neededTotal);

                if ($futureStock < 0) {
                    // Evitar duplicar la advertencia si ya se agregó arriba
                    $alreadyWarned = false;
                    foreach ($warnings as $w) {
                        if (str_contains($w, $componentProduct->name) && str_contains($w, 'negativo')) {
                            $alreadyWarned = true;
                            break;
                        }
                    }
                    if (! $alreadyWarned) {
                        $warnings[] = "⚠️ {$componentProduct->name}: stock actual ({$freshProduct?->stock}) insuficiente. Faltarían ".abs($futureStock)." para completar las {$remainingToProduce} unidades restantes.";
                    }
                }
            }
        }

        // === Corrección de la producción ya registrada ===
        // El kit terminado vive en el inventario: si se corrige a la baja se
        // descuenta lo que "sobraba" y si se corrige al alza se suma.
        $producedDelta = $newProduced - $oldProduced;

        if ($producedDelta !== 0 && $kitProduct) {
            $kitProduct->increment('stock', $producedDelta);

            tpspInventoryMovement::create([
                'product_id' => $kitProduct->id,
                'quantity' => $producedDelta,
                'type' => 'Ajuste',
                'reference_type' => TpspProductionOrder::class,
                'reference_id' => $order->id,
                'notes' => "Corrección de producción registrada: {$kitProduct->name}. Orden: {$order->order_number} (".($producedDelta > 0 ? '+' : '')."{$producedDelta} unid.).",
            ]);
        }

        $order->quantity_requested = $newQuantity;
        $order->quantity_produced = $newProduced;

        if (array_key_exists('due_date', $validatedData)) {
            $order->due_date = $validatedData['due_date'];
        }

        if (array_key_exists('notes', $validatedData)) {
            $order->notes = $validatedData['notes'];
        }

        // Recalcular el estado para no dejar la orden "Completado" con entregas
        // pendientes (o al revés) después de mover las cantidades.
        if ($order->status !== 'Cancelado') {
            if ($delivered >= $newQuantity) {
                $order->status = 'Completado';
            } elseif ($order->status === 'Completado') {
                $order->status = 'En Progreso';
            } elseif ($newProduced > 0 && $order->status === 'Pendiente') {
                $order->status = 'En Progreso';
            } elseif ($newProduced === 0 && $delivered === 0 && $order->status === 'En Progreso') {
                $order->status = 'Pendiente';
            }
        }

        $order->save();
        $order->load('product');

        $response = $order->toArray();
        if (! empty($warnings)) {
            $response['warnings'] = $warnings;
        }

        return response()->json($response);
    }

    /**
     * Elimina una orden de producción. Devuelve los materiales al inventario
     * si no ha iniciado producción.
     */
    public function destroy($id)
    {
        $order = TpspProductionOrder::findOrFail($id);

        if ($order->quantity_produced > 0 || $order->quantity_delivered > 0) {
            return response()->json(['message' => 'No se puede eliminar una orden que ya tiene producción o entregas registradas.'], 422);
        }

        try {
            DB::beginTransaction();

            // Devolver materiales al inventario si es un kit
            $kitProduct = tpspProduct::find($order->product_id);
            if ($kitProduct && $kitProduct->is_kit) {
                $components = tpspKitComponent::where('kit_product_id', $kitProduct->id)
                    ->with('componentProduct')
                    ->get();

                foreach ($components as $component) {
                    $componentProduct = $component->componentProduct;
                    if (! $componentProduct) {
                        continue;
                    }

                    $returnQty = $component->quantity_required * $order->quantity_requested;

                    $componentProduct->increment('stock', $returnQty);

                    tpspInventoryMovement::create([
                        'product_id' => $component->component_product_id,
                        'quantity' => $returnQty,
                        'type' => 'Ajuste',
                        'reference_type' => TpspProductionOrder::class,
                        'reference_id' => $order->id,
                        'notes' => "Devolución por cancelación de orden: {$kitProduct->name}. Orden: {$order->order_number}.",
                    ]);
                }
            }

            $order->delete();
            DB::commit();
        } catch (\Exception $e) {
            DB::rollBack();

            return response()->json(['message' => 'Error al eliminar la orden: '.$e->getMessage()], 500);
        }

        return response()->noContent();
    }

    /**
     * Devuelve el historial de entregas de una orden.
     */
    public function deliveries($id)
    {
        $order = TpspProductionOrder::findOrFail($id);

        $deliveries = tpspInventoryMovement::where('reference_type', TpspProductionOrder::class)
            ->where('reference_id', $order->id)
            ->where('type', 'Venta')
            ->orderBy('created_at', 'desc')
            ->get();

        return response()->json($deliveries);
    }

    /**
     * Novedad: Registra o actualiza el pago de una entrega en específico.
     * Recuerda crear la ruta en tu api.php para apuntar a esta función.
     */
    public function updateDeliveryPayment(Request $request, $deliveryId)
    {
        $validatedData = $request->validate([
            'amount_paid' => 'required|numeric|min:0',
            'payment_date' => 'nullable|date',
        ]);

        $movement = tpspInventoryMovement::findOrFail($deliveryId);

        $movement->update([
            'amount_paid' => $validatedData['amount_paid'],
            'payment_date' => $validatedData['payment_date'],
        ]);

        return response()->json($movement);
    }

    /**
     * Actualiza el estado de la orden.
     */
    public function updateStatus(Request $request, $id)
    {
        $order = TpspProductionOrder::findOrFail($id);

        $validatedData = $request->validate([
            'status' => 'required|string|in:En Progreso,Cancelado',
        ]);

        if (in_array($order->status, ['Completado', 'Cancelado'])) {
            return response()->json(['message' => 'Esta orden ya no puede cambiar de estado.'], 422);
        }

        $order->update(['status' => $validatedData['status']]);

        return response()->json($order->load('product'));
    }

    /**
     * Agrega progreso a una orden.
     * Los materiales ya fueron descontados en store()/update(), aquí solo se
     * registra el avance y se incrementa el stock del producto kit terminado.
     */
    public function addProgress(Request $request, $id)
    {
        $order = TpspProductionOrder::findOrFail($id);

        $validated = $request->validate([
            'quantity' => 'required|integer|min:1',
        ]);

        $quantityToAdd = $validated['quantity'];

        if (in_array($order->status, ['Completado', 'Cancelado'])) {
            throw ValidationException::withMessages(['quantity' => 'No se puede agregar progreso a una orden completada o cancelada.']);
        }

        $newTotalProduced = $order->quantity_produced + $quantityToAdd;

        if ($newTotalProduced > $order->quantity_requested) {
            throw ValidationException::withMessages(['quantity' => 'La cantidad producida no puede exceder la cantidad solicitada.']);
        }

        try {
            DB::beginTransaction();

            $kitProduct = tpspProduct::find($order->product_id);

            // Los materiales ya fueron descontados del inventario en store()/update().
            // Aquí solo registramos la entrada de producción y subimos el stock del kit.

            $order->quantity_produced = $newTotalProduced;

            if ($order->status == 'Pendiente') {
                $order->status = 'En Progreso';
            }
            $order->save();

            tpspInventoryMovement::create([
                'product_id' => $order->product_id,
                'quantity' => $quantityToAdd,
                'type' => 'Entrada_Produccion',
                'reference_type' => tpspProductionOrder::class,
                'reference_id' => $order->id,
                'notes' => 'Entrada por producción. Orden: '.$order->order_number,
            ]);

            if ($kitProduct) {
                $kitProduct->increment('stock', $quantityToAdd);
            } else {
                throw new \Exception('No se encontró el producto asociado.');
            }

            DB::commit();

            return response()->json($order->load('product'));

        } catch (ValidationException $e) {
            DB::rollBack();
            throw $e;
        } catch (\Exception $e) {
            DB::rollBack();

            return response()->json(['message' => 'Error al procesar el progreso: '.$e->getMessage()], 500);
        }
    }

    /**
     * Registra la entrega (Venta) de una orden y la marca como Completada.
     */
    public function deliverOrder(Request $request, $id)
    {
        $order = TpspProductionOrder::findOrFail($id);

        $validated = $request->validate([
            'quantity' => 'required|integer|min:1',
            'delivery_date' => 'required|date',
            'unit_price' => 'required|numeric|min:0',
        ]);

        if (in_array($order->status, ['Completado', 'Cancelado'])) {
            return response()->json(['message' => 'Esta orden ya fue completada o cancelada.'], 422);
        }

        $quantityToDeliver = $validated['quantity'];
        $availableToDeliver = $order->quantity_produced - ($order->quantity_delivered ?? 0);

        if ($quantityToDeliver > $availableToDeliver) {
            return response()->json(['message' => 'No tienes suficiente producción disponible para entregar esa cantidad.'], 422);
        }

        try {
            DB::beginTransaction();

            $totalPrice = $quantityToDeliver * $validated['unit_price'];

            $movement = tpspInventoryMovement::create([
                'product_id' => $order->product_id,
                'quantity' => -$quantityToDeliver,
                'type' => 'Venta',
                'unit_price' => $validated['unit_price'],
                'total_price' => $totalPrice,
                // Inicializamos como no pagado por defecto
                'amount_paid' => 0,
                'reference_type' => tpspProductionOrder::class,
                'reference_id' => $order->id,
                'notes' => 'Entrega de '.$quantityToDeliver.' unidades. Orden: '.$order->order_number,
                'created_at' => $validated['delivery_date'],
            ]);

            $product = tpspProduct::find($order->product_id);
            if ($product) {
                $product->decrement('stock', $quantityToDeliver);
            }

            $order->quantity_delivered = ($order->quantity_delivered ?? 0) + $quantityToDeliver;

            if ($order->quantity_delivered >= $order->quantity_requested) {
                $order->status = 'Completado';
            }

            $order->save();

            DB::commit();

            // Se devuelve la orden (compatibilidad) y el id de la entrega recién
            // creada, para que el modal pueda abonar sobre ella en el mismo paso.
            $response = $order->load('product')->toArray();
            $response['delivery_id'] = $movement->id;

            return response()->json($response);

        } catch (\Exception $e) {
            DB::rollBack();

            return response()->json(['message' => 'Error al procesar la entrega: '.$e->getMessage()], 500);
        }
    }

    /**
     * Devuelve todo lo que necesita el modal "Gestionar orden" en una sola
     * llamada: avance de producción, entregas y el desglose de abonos.
     */
    public function summary($id)
    {
        $order = TpspProductionOrder::with('product')->findOrFail($id);

        $deliveries = tpspInventoryMovement::with(['payments' => function ($query) {
            $query->orderBy('payment_date')->orderBy('id');
        }])
            ->where('reference_type', TpspProductionOrder::class)
            ->where('reference_id', $order->id)
            ->where('type', 'Venta')
            ->orderBy('created_at')
            ->orderBy('id')
            ->get();

        $totalSold = round((float) $deliveries->sum('total_price'), 2);
        $totalPaid = round((float) $deliveries->sum('amount_paid'), 2);

        $deliveriesPayload = $deliveries->map(function ($delivery) {
            $total = round((float) $delivery->total_price, 2);
            $paid = round((float) $delivery->amount_paid, 2);
            $paymentsSum = round((float) $delivery->payments->sum('amount'), 2);

            return [
                'id' => $delivery->id,
                'quantity' => abs((int) $delivery->quantity),
                'delivery_date' => optional($delivery->created_at)->toDateString(),
                'unit_price' => round((float) $delivery->unit_price, 2),
                'total_price' => $total,
                'amount_paid' => $paid,
                'balance' => round($total - $paid, 2),
                'notes' => $delivery->notes,
                // Abonos capturados antes de existir esta bitácora: se muestran
                // aparte para que el desglose cuadre con el acumulado.
                'legacy_paid' => max(0, round($paid - $paymentsSum, 2)),
                'payments' => $delivery->payments->map(function ($payment) {
                    return [
                        'id' => $payment->id,
                        'amount' => round((float) $payment->amount, 2),
                        'payment_date' => optional($payment->payment_date)->toDateString(),
                        'method' => $payment->method,
                        'notes' => $payment->notes,
                    ];
                })->values(),
            ];
        })->values();

        return response()->json([
            'order' => $order,
            'progress' => [
                'requested' => (int) $order->quantity_requested,
                'produced' => (int) $order->quantity_produced,
                'delivered' => (int) ($order->quantity_delivered ?? 0),
                'pending_to_produce' => max(0, (int) $order->quantity_requested - (int) $order->quantity_produced),
                'available_to_deliver' => max(0, (int) $order->quantity_produced - (int) ($order->quantity_delivered ?? 0)),
                'can_move' => ! in_array($order->status, ['Completado', 'Cancelado'], true),
            ],
            'deliveries' => $deliveriesPayload,
            'totals' => [
                'total_sold' => $totalSold,
                'total_paid' => $totalPaid,
                'balance' => round($totalSold - $totalPaid, 2),
            ],
        ]);
    }

    /**
     * Registra un abono sobre una entrega. Se permiten varios abonos por
     * entrega; el acumulado `amount_paid` se mantiene sincronizado.
     */
    public function storePayment(Request $request, $deliveryId)
    {
        $validated = $request->validate([
            'amount' => 'required|numeric|min:0.01',
            'payment_date' => 'nullable|date',
            'method' => 'nullable|string|max:60',
            'notes' => 'nullable|string|max:500',
        ]);

        $movement = tpspInventoryMovement::findOrFail($deliveryId);

        if ($movement->type !== 'Venta') {
            return response()->json(['message' => 'Solo se pueden registrar abonos sobre entregas.'], 422);
        }

        $total = round((float) $movement->total_price, 2);
        $paid = round((float) $movement->amount_paid, 2);
        $balance = round($total - $paid, 2);
        $amount = round((float) $validated['amount'], 2);

        if ($amount > $balance + 0.009) {
            return response()->json([
                'message' => 'El abono ($'.number_format($amount, 2).') excede el saldo pendiente ($'.number_format(max($balance, 0), 2).').',
            ], 422);
        }

        try {
            DB::beginTransaction();

            $payment = $movement->payments()->create([
                'amount' => $amount,
                'payment_date' => $validated['payment_date'] ?? now()->toDateString(),
                'method' => $validated['method'] ?? null,
                'notes' => $validated['notes'] ?? null,
            ]);

            $movement->update([
                'amount_paid' => round($paid + $amount, 2),
                'payment_date' => $payment->payment_date,
            ]);

            DB::commit();
        } catch (\Exception $e) {
            DB::rollBack();

            return response()->json(['message' => 'Error al registrar el abono: '.$e->getMessage()], 500);
        }

        return response()->json([
            'payment' => [
                'id' => $payment->id,
                'amount' => $amount,
                'payment_date' => optional($payment->payment_date)->toDateString(),
                'method' => $payment->method,
                'notes' => $payment->notes,
            ],
            'amount_paid' => round($paid + $amount, 2),
            'balance' => round($total - ($paid + $amount), 2),
        ], 201);
    }

    /**
     * Elimina un abono capturado por error y recalcula el saldo de la entrega.
     */
    public function destroyPayment($deliveryId, $paymentId)
    {
        $movement = tpspInventoryMovement::findOrFail($deliveryId);

        $payment = tpspDeliveryPayment::where('tpsp_inventory_movement_id', $movement->id)
            ->findOrFail($paymentId);

        try {
            DB::beginTransaction();

            $amount = round((float) $payment->amount, 2);
            $payment->delete();

            $newPaid = max(0, round((float) $movement->amount_paid - $amount, 2));

            $movement->update([
                'amount_paid' => $newPaid,
                'payment_date' => $movement->payments()->max('payment_date'),
            ]);

            DB::commit();
        } catch (\Exception $e) {
            DB::rollBack();

            return response()->json(['message' => 'Error al eliminar el abono: '.$e->getMessage()], 500);
        }

        return response()->json([
            'amount_paid' => $newPaid,
            'balance' => round((float) $movement->total_price - $newPaid, 2),
        ]);
    }

    /**
     * Edita un abono ya capturado (monto, fecha, método o nota) y recalcula
     * lo pagado de la entrega sin permitir pasarse del total.
     */
    public function updatePayment(Request $request, $deliveryId, $paymentId)
    {
        $validated = $request->validate([
            'amount' => 'required|numeric|min:0.01',
            'payment_date' => 'nullable|date',
            'method' => 'nullable|string|max:60',
            'notes' => 'nullable|string|max:500',
        ]);

        $movement = tpspInventoryMovement::findOrFail($deliveryId);

        if ($movement->type !== 'Venta') {
            return response()->json(['message' => 'Solo se pueden editar abonos sobre entregas.'], 422);
        }

        $payment = tpspDeliveryPayment::where('tpsp_inventory_movement_id', $movement->id)
            ->findOrFail($paymentId);

        $total = round((float) $movement->total_price, 2);
        $amount = round((float) $validated['amount'], 2);

        // Otros abonos de la bitácora + abonos heredados (capturados antes de
        // que existiera la bitácora), que no se editan desde aquí.
        $otherPayments = round((float) $movement->payments()->where('id', '!=', $payment->id)->sum('amount'), 2);
        $legacyPaid = max(0, round((float) $movement->amount_paid - (float) $movement->payments()->sum('amount'), 2));
        $newPaid = round($legacyPaid + $otherPayments + $amount, 2);
        $available = max(0, round($total - $legacyPaid - $otherPayments, 2));

        if ($amount > $available + 0.009) {
            return response()->json([
                'message' => 'El abono ($'.number_format($amount, 2).') excede el saldo pendiente ($'.number_format($available, 2).').',
            ], 422);
        }

        try {
            DB::beginTransaction();

            $payment->update([
                'amount' => $amount,
                'payment_date' => $validated['payment_date']
                    ?? optional($payment->payment_date)->toDateString()
                    ?? now()->toDateString(),
                'method' => $validated['method'] ?? null,
                'notes' => $validated['notes'] ?? null,
            ]);

            $movement->update([
                'amount_paid' => $newPaid,
                'payment_date' => $movement->payments()->max('payment_date'),
            ]);

            DB::commit();
        } catch (\Exception $e) {
            DB::rollBack();

            return response()->json(['message' => 'Error al actualizar el abono: '.$e->getMessage()], 500);
        }

        return response()->json([
            'payment' => [
                'id' => $payment->id,
                'amount' => $amount,
                'payment_date' => optional($payment->payment_date)->toDateString(),
                'method' => $payment->method,
                'notes' => $payment->notes,
            ],
            'amount_paid' => $newPaid,
            'balance' => round($total - $newPaid, 2),
        ]);
    }

    /**
     * Edita una entrega ya registrada (cantidad, precio unitario y fecha).
     *
     * Recalcula el stock del kit (la entrega lo había descontado), el total de
     * la venta y lo entregado de la orden. Si la orden estaba Completada y la
     * corrección deja entregas pendientes, regresa a En Progreso.
     */
    public function updateDelivery(Request $request, $deliveryId)
    {
        $validated = $request->validate([
            'quantity' => 'required|integer|min:1',
            'unit_price' => 'required|numeric|min:0',
            'delivery_date' => 'nullable|date',
        ]);

        $movement = tpspInventoryMovement::findOrFail($deliveryId);

        if ($movement->type !== 'Venta' || $movement->reference_type !== TpspProductionOrder::class) {
            return response()->json(['message' => 'Solo se pueden editar entregas de órdenes de producción.'], 422);
        }

        $order = TpspProductionOrder::find($movement->reference_id);

        if (! $order) {
            return response()->json(['message' => 'No se encontró la orden de la entrega.'], 404);
        }

        $oldQty = abs((int) $movement->quantity);
        $newQty = (int) $validated['quantity'];
        $newUnitPrice = round((float) $validated['unit_price'], 2);
        $newTotal = round($newQty * $newUnitPrice, 2);
        $deliveredOthers = max(0, (int) ($order->quantity_delivered ?? 0) - $oldQty);

        if ($deliveredOthers + $newQty > (int) $order->quantity_produced) {
            return response()->json([
                'message' => 'No puedes entregar más de lo producido ('.(int) $order->quantity_produced.' unidades).',
            ], 422);
        }

        $paid = round((float) $movement->amount_paid, 2);

        if ($newTotal + 0.009 < $paid) {
            return response()->json([
                'message' => 'El total de la entrega ($'.number_format($newTotal, 2).') no puede quedar por debajo de lo ya abonado ($'.number_format($paid, 2).').',
            ], 422);
        }

        try {
            DB::beginTransaction();

            // La entrega descontó el kit del inventario: se ajusta la diferencia.
            $product = tpspProduct::find($order->product_id);
            if ($product) {
                $product->increment('stock', $oldQty - $newQty);
            }

            $attributes = [
                'quantity' => -$newQty,
                'unit_price' => $newUnitPrice,
                'total_price' => $newTotal,
                'notes' => 'Entrega de '.$newQty.' unidades. Orden: '.$order->order_number,
            ];

            if (! empty($validated['delivery_date'])) {
                $attributes['created_at'] = $validated['delivery_date'];
            }

            $movement->update($attributes);

            $order->quantity_delivered = $deliveredOthers + $newQty;
            $this->syncOrderStatus($order);
            $order->save();

            DB::commit();
        } catch (\Exception $e) {
            DB::rollBack();

            return response()->json(['message' => 'Error al actualizar la entrega: '.$e->getMessage()], 500);
        }

        return response()->json([
            'message' => 'Entrega actualizada.',
            'delivery_id' => $movement->id,
            'total_price' => $newTotal,
            'balance' => round($newTotal - $paid, 2),
        ]);
    }

    /**
     * Elimina una entrega capturada por error. Regresa las unidades al stock
     * del kit, borra sus abonos y recalcula lo entregado y el estado.
     */
    public function destroyDelivery($deliveryId)
    {
        $movement = tpspInventoryMovement::findOrFail($deliveryId);

        if ($movement->type !== 'Venta' || $movement->reference_type !== TpspProductionOrder::class) {
            return response()->json(['message' => 'Solo se pueden eliminar entregas de órdenes de producción.'], 422);
        }

        $order = TpspProductionOrder::find($movement->reference_id);

        if (! $order) {
            return response()->json(['message' => 'No se encontró la orden de la entrega.'], 404);
        }

        try {
            DB::beginTransaction();

            $qty = abs((int) $movement->quantity);

            $product = tpspProduct::find($order->product_id);
            if ($product) {
                $product->increment('stock', $qty);
            }

            // Los abonos de la entrega se van con ella (también hay cascada en FK).
            $movement->payments()->delete();
            $movement->delete();

            $order->quantity_delivered = max(0, (int) ($order->quantity_delivered ?? 0) - $qty);
            $this->syncOrderStatus($order);
            $order->save();

            DB::commit();
        } catch (\Exception $e) {
            DB::rollBack();

            return response()->json(['message' => 'Error al eliminar la entrega: '.$e->getMessage()], 500);
        }

        return response()->json(['message' => 'Entrega eliminada.']);
    }

    /**
     * Recalcula el estado de la orden según lo producido y lo entregado.
     * Nunca toca las órdenes canceladas.
     */
    private function syncOrderStatus(TpspProductionOrder $order): void
    {
        if ($order->status === 'Cancelado') {
            return;
        }

        $requested = (int) $order->quantity_requested;
        $produced = (int) $order->quantity_produced;
        $delivered = (int) ($order->quantity_delivered ?? 0);

        if ($delivered >= $requested && $delivered > 0) {
            $order->status = 'Completado';
        } elseif ($delivered > 0 || $produced > 0) {
            $order->status = 'En Progreso';
        } else {
            $order->status = 'Pendiente';
        }
    }
}
