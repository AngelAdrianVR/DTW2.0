<?php

namespace App\Http\Controllers;

use App\Models\tpspInventoryMovement;
use App\Models\tpspKitComponent;
use App\Models\tpspProduct;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class TpspProductController extends Controller
{
    /**
     * Muestra una lista de los productos.
     */
    public function index(Request $request)
    {
        $query = TpspProduct::query();

        if ($request->boolean('is_kit')) {
            $query->where('is_kit', true);
        }

        $products = $query->orderBy('name')->get();

        $products->each(function ($product) {
            $product->image_url = $product->getFirstMediaUrl('products', 'thumb') ?: null;
        });

        return $products;
    }

    /**
     * Almacena un nuevo producto.
     */
    public function store(Request $request)
    {
        $validatedData = $request->validate([
            'name' => 'required|string|max:255',
            'sku' => 'nullable|string|unique:tpsp_products,sku',
            'category' => ['required', 'string', Rule::in(['Material', 'Insumo', 'Empaque', 'Producto Terminado'])],
            'unit_of_measure' => ['required', 'string', Rule::in(['Pieza', 'Mililitro', 'Gramo', 'Kit', 'Kilogramo', 'Metro', 'Rollo', 'Litro'])],
            'stock' => 'required|numeric',
            'is_kit' => 'required|boolean',
            'is_public' => 'boolean', // NUEVO: Validación de visibilidad pública
        ]);

        // Si no se envía is_public, forzamos a true por defecto
        if (! isset($validatedData['is_public'])) {
            $validatedData['is_public'] = true;
        }

        $product = TpspProduct::create($validatedData);

        if ($request->hasFile('image')) {
            $product->addMediaFromRequest('image')->toMediaCollection('products');
        }

        $product->image_url = $product->getFirstMediaUrl('products', 'thumb') ?: null;

        return response()->json($product, 201);
    }

    public function show(TpspProduct $product)
    {
        $product->image_url = $product->getFirstMediaUrl('products', 'thumb') ?: null;

        return $product;
    }

    public function update(Request $request, TpspProduct $product)
    {
        $validatedData = $request->validate([
            'name' => 'required|string|max:255',
            'sku' => ['nullable', 'string', Rule::unique('tpsp_products', 'sku')->ignore($product->id)],
            'category' => ['required', 'string', Rule::in(['Material', 'Insumo', 'Empaque', 'Producto Terminado'])],
            'unit_of_measure' => ['required', 'string', Rule::in(['Pieza', 'Mililitro', 'Gramo', 'Kit', 'Kilogramo', 'Metro', 'Rollo', 'Litro'])],
            'stock' => 'required|numeric',
            'is_kit' => 'required|boolean',
            'is_public' => 'boolean', // NUEVO: Validación de visibilidad pública
        ]);

        // Prevención en caso de que is_public venga nulo por el frontend
        if (! isset($validatedData['is_public'])) {
            $validatedData['is_public'] = false;
        }

        $product->update($validatedData);

        if ($request->hasFile('image')) {
            $product->clearMediaCollection('products');
            $product->addMediaFromRequest('image')->toMediaCollection('products');
        }

        $product->load('media');
        $product->image_url = $product->getFirstMediaUrl('products', 'thumb') ?: null;

        return response()->json($product);
    }

    public function destroy(TpspProduct $product)
    {
        $product->loadCount(['inventoryMovements', 'productionOrders']);

        if ($product->inventory_movements_count > 0) {
            return response()->json(['message' => 'No se puede eliminar: El producto tiene movimientos de inventario asociados.'], 409);
        }

        if ($product->production_orders_count > 0) {
            return response()->json(['message' => 'No se puede eliminar: El producto tiene órdenes de producción asociadas.'], 409);
        }

        $product->delete();

        return response()->noContent();
    }

    public function adjustStock(Request $request, TpspProduct $product)
    {
        $validatedData = $request->validate([
            'quantity' => 'required|numeric',
            'type' => 'required|string',
            'notes' => 'nullable|string',
        ]);

        if ($validatedData['quantity'] == 0) {
            return response()->json(['message' => 'La cantidad a ajustar no puede ser cero.'], 422);
        }

        // Bloquear Devolución de producto si el stock ya está en negativo
        if ($validatedData['type'] === 'Devolución de producto' && $product->stock < 0) {
            return response()->json([
                'message' => 'No se puede registrar una devolución porque el producto ya tiene stock negativo ('.$product->stock.'). Regulariza el inventario primero con una Entrada o Compra.',
            ], 422);
        }

        try {
            DB::beginTransaction();

            $product->stock += $validatedData['quantity'];
            $product->save();

            tpspInventoryMovement::create([
                'product_id' => $product->id,
                'quantity' => $validatedData['quantity'],
                'type' => $validatedData['type'],
                'notes' => $validatedData['notes'],
                'reference_type' => tpspProduct::class,
                'reference_id' => $product->id,
            ]);

            DB::commit();

            $product->image_url = $product->getFirstMediaUrl('products', 'thumb') ?: null;

            return response()->json($product);

        } catch (\Exception $e) {
            DB::rollBack();

            return response()->json(['message' => 'Error al ajustar stock: '.$e->getMessage()], 500);
        }
    }

    /**
     * Materiales que pide un kit para una cantidad de unidades, contra el stock
     * actual. Lo consume TPSP/KitRequirementsPanel.vue para avisar de faltantes
     * ANTES de crear la orden de producción, en lugar de descubrirlo cuando el
     * inventario ya quedó en negativo.
     */
    public function requirements(Request $request, TpspProduct $product)
    {
        $validatedData = $request->validate([
            'quantity' => 'nullable|numeric|min:1',
        ]);

        $quantity = (float) ($validatedData['quantity'] ?? 1);

        $components = tpspKitComponent::where('kit_product_id', $product->id)
            ->with('componentProduct')
            ->get()
            ->map(function (tpspKitComponent $component) use ($quantity) {
                $componentProduct = $component->componentProduct;

                if (! $componentProduct) {
                    return null;
                }

                $requiredPerUnit = (float) $component->quantity_required;
                $requiredTotal = $requiredPerUnit * $quantity;
                $stock = (float) $componentProduct->stock;

                return [
                    'product_id' => $componentProduct->id,
                    'name' => $componentProduct->name,
                    'sku' => $componentProduct->sku,
                    'unit_of_measure' => $componentProduct->unit_of_measure,
                    'quantity_required' => $requiredPerUnit,
                    'required_total' => $requiredTotal,
                    'stock' => $stock,
                    'shortage' => max(0, $requiredTotal - $stock),
                    // Cuántos kits alcanzan a producirse con el stock actual.
                    'max_units' => $requiredPerUnit > 0
                        ? (int) floor($stock / $requiredPerUnit)
                        : null,
                ];
            })
            ->filter()
            ->values();

        return response()->json([
            'product_id' => $product->id,
            'product_name' => $product->name,
            'is_kit' => (bool) $product->is_kit,
            'quantity' => $quantity,
            'components' => $components,
            'has_shortage' => $components->contains(fn ($component) => $component['shortage'] > 0),
            'max_producible' => $components->isEmpty() ? null : $components->min('max_units'),
        ]);
    }

    /**
     * Entrada rápida de inventario para uno o varios productos.
     * Es el atajo del modal de órdenes: si al kit le falta material se repone
     * aquí mismo (movimiento + stock) sin pasar por la pestaña de Productos.
     */
    public function supply(Request $request)
    {
        $validatedData = $request->validate([
            'items' => ['required', 'array', 'min:1'],
            'items.*.product_id' => ['required', 'integer', 'exists:tpsp_products,id'],
            'items.*.quantity' => ['required', 'numeric', 'gt:0'],
            'type' => ['nullable', 'string', Rule::in(['Entrada de material', 'Compra', 'Ajuste'])],
            'notes' => ['nullable', 'string', 'max:500'],
            'kit_product_id' => ['nullable', 'integer', 'exists:tpsp_products,id'],
        ]);

        $type = $validatedData['type'] ?? 'Entrada de material';
        $kit = isset($validatedData['kit_product_id'])
            ? tpspProduct::find($validatedData['kit_product_id'])
            : null;

        try {
            $supplied = DB::transaction(function () use ($validatedData, $type, $kit) {
                $supplied = [];

                foreach ($validatedData['items'] as $item) {
                    // lockForUpdate evita que dos reposiciones simultáneas pisen
                    // el mismo stock.
                    $product = tpspProduct::lockForUpdate()->find($item['product_id']);

                    if (! $product) {
                        continue;
                    }

                    $quantity = (float) $item['quantity'];

                    if ($quantity <= 0) {
                        continue;
                    }

                    $product->increment('stock', $quantity);

                    tpspInventoryMovement::create([
                        'product_id' => $product->id,
                        'quantity' => $quantity,
                        'type' => $type,
                        'notes' => $validatedData['notes']
                            ?? 'Entrada de inventario'.($kit ? " para producir: {$kit->name}." : '.'),
                        'reference_type' => tpspProduct::class,
                        'reference_id' => $kit?->id ?? $product->id,
                    ]);

                    $supplied[] = [
                        'product_id' => $product->id,
                        'name' => $product->name,
                        'quantity' => $quantity,
                        'stock' => (float) $product->fresh()->stock,
                    ];
                }

                return $supplied;
            });
        } catch (\Exception $e) {
            return response()->json(['message' => 'Error al registrar la entrada: '.$e->getMessage()], 500);
        }

        return response()->json([
            'message' => 'Entrada de inventario registrada.',
            'items' => $supplied,
        ], 201);
    }

    public function movements(TpspProduct $product)
    {
        $movements = tpspInventoryMovement::where('product_id', $product->id)
            ->orderBy('created_at', 'desc')
            ->get();

        return response()->json($movements);
    }
}
