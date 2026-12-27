<?php

namespace Tests\Feature;

use App\Models\tpspKitComponent;
use App\Models\tpspProduct;
use App\Models\tpspProductionOrder;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class TpspProductionOrderTest extends TestCase
{
    use RefreshDatabase;

    private $user;

    protected function setUp(): void
    {
        parent::setUp();
        $this->user = User::factory()->create();
        $this->actingAs($this->user);
    }

    /**
     * Helper para inicializar un entorno base con un Kit y un Insumo relacionado.
     */
    private function createBaseKitEnvironment($insumoStock = 100, $qtyRequired = 3)
    {
        $insumo = tpspProduct::create([
            'name' => 'Insumo Base',
            'sku' => 'INS-01',
            'category' => 'Insumo',
            'unit_of_measure' => 'Pieza',
            'stock' => $insumoStock,
            'is_kit' => false,
            'is_public' => true,
        ]);

        $kit = tpspProduct::create([
            'name' => 'Kit Terminado',
            'sku' => 'KIT-01',
            'category' => 'Kit Terminado',
            'unit_of_measure' => 'Kit',
            'stock' => 0,
            'is_kit' => true,
            'is_public' => true,
        ]);

        tpspKitComponent::create([
            'kit_product_id' => $kit->id,
            'component_product_id' => $insumo->id,
            'quantity_required' => $qtyRequired,
        ]);

        return [$insumo, $kit];
    }

    /** @test */
    public function can_store_production_order_and_generates_correct_folio()
    {
        [$insumo, $kit] = $this->createBaseKitEnvironment();

        $response = $this->postJson('/tpsp/production-orders', [
            'product_id' => $kit->id,
            'quantity_requested' => 10,
            'due_date' => now()->addDays(5)->format('Y-m-d'),
        ]);

        $response->assertStatus(201);
        $response->assertJsonStructure(['id', 'order_number', 'status']);

        $this->assertDatabaseHas('tpsp_production_orders', [
            'product_id' => $kit->id,
            'order_number' => 'TPSP-0001',
            'status' => 'Pendiente',
            'quantity_requested' => 10,
        ]);
    }

    /** @test */
    public function cannot_update_order_meta_below_already_produced_quantity()
    {
        [$insumo, $kit] = $this->createBaseKitEnvironment(100, 1);

        $order = tpspProductionOrder::create([
            'product_id' => $kit->id,
            'quantity_requested' => 10,
            'quantity_produced' => 5,
            'order_number' => 'TPSP-0001',
            'status' => 'En Progreso',
        ]);

        $response = $this->putJson("/tpsp/production-orders/{$order->id}", [
            'quantity_requested' => 4,
            'due_date' => now()->format('Y-m-d'),
        ]);

        $response->assertStatus(422);
        $response->assertJsonFragment(['message' => 'No puedes reducir la cantidad solicitada por debajo de lo ya producido (5 unidades).']);
    }

    /** @test */
    public function add_progress_increments_kit_stock_without_consuming_insumos()
    {
        [$insumo, $kit] = $this->createBaseKitEnvironment(100, 3);

        $order = tpspProductionOrder::create([
            'product_id' => $kit->id,
            'quantity_requested' => 10,
            'quantity_produced' => 0,
            'order_number' => 'TPSP-0001',
            'status' => 'Pendiente',
        ]);

        $response = $this->postJson("/tpsp/production-orders/{$order->id}/add-progress", [
            'quantity' => 2,
        ]);

        $response->assertStatus(200);

        // Los insumos se descuentan al crear o editar la orden, no al registrar avance.
        $this->assertEquals(100, $insumo->fresh()->stock);
        $this->assertEquals(2, $kit->fresh()->stock);

        $this->assertDatabaseHas('tpsp_production_orders', [
            'id' => $order->id,
            'quantity_produced' => 2,
            'status' => 'En Progreso',
        ]);

        $this->assertDatabaseHas('tpsp_inventory_movements', [
            'product_id' => $kit->id,
            'quantity' => 2,
            'type' => 'Entrada_Produccion',
        ]);

        $this->assertDatabaseMissing('tpsp_inventory_movements', [
            'product_id' => $insumo->id,
            'type' => 'Consumo_Produccion',
        ]);
    }

    /** @test */
    public function creating_an_order_consumes_insumos_and_warns_when_stock_goes_negative()
    {
        [$insumo, $kit] = $this->createBaseKitEnvironment(2, 3);

        $response = $this->postJson('/tpsp/production-orders', [
            'product_id' => $kit->id,
            'quantity_requested' => 5,
            'due_date' => now()->addDays(5)->format('Y-m-d'),
        ]);

        // Se permite crear la orden aunque falte stock, pero se avisa del negativo.
        $response->assertStatus(201);
        $response->assertJsonCount(1, 'warnings');
        $this->assertStringContainsString('NEGATIVO', $response->json('warnings.0'));

        $this->assertEquals(-13, $insumo->fresh()->stock);

        $this->assertDatabaseHas('tpsp_inventory_movements', [
            'product_id' => $insumo->id,
            'quantity' => -15,
            'type' => 'Consumo_Produccion',
        ]);
    }

    /** @test */
    public function delivering_order_discounts_kit_stock_and_can_complete_the_order()
    {
        [$insumo, $kit] = $this->createBaseKitEnvironment();
        $kit->update(['stock' => 5]);

        $order = tpspProductionOrder::create([
            'product_id' => $kit->id,
            'quantity_requested' => 5,
            'quantity_produced' => 5,
            'quantity_delivered' => 0,
            'order_number' => 'TPSP-0001',
            'status' => 'En Progreso',
        ]);

        $response = $this->postJson("/tpsp/production-orders/{$order->id}/deliver", [
            'quantity' => 5,
            'delivery_date' => now()->format('Y-m-d'),
            'unit_price' => 150.00,
        ]);

        $response->assertStatus(200);

        $this->assertEquals(0, $kit->fresh()->stock);

        $this->assertDatabaseHas('tpsp_production_orders', [
            'id' => $order->id,
            'quantity_delivered' => 5,
            'status' => 'Completado',
        ]);

        $this->assertDatabaseHas('tpsp_inventory_movements', [
            'product_id' => $kit->id,
            'quantity' => -5,
            'type' => 'Venta',
            'total_price' => 750.00,
            'amount_paid' => 0.00,
        ]);
    }

    /** @test */
    public function requirements_endpoint_reports_shortage_and_max_producible()
    {
        [$insumo, $kit] = $this->createBaseKitEnvironment(4, 3);

        $response = $this->getJson("/tpsp/products/{$kit->id}/requirements?quantity=5");

        $response->assertOk();
        $response->assertJsonPath('is_kit', true);
        $response->assertJsonPath('has_shortage', true);
        $response->assertJsonPath('max_producible', 1);

        $component = $response->json('components.0');

        $this->assertSame($insumo->id, $component['product_id']);
        $this->assertEquals(3, $component['quantity_required']);
        $this->assertEquals(15, $component['required_total']);
        $this->assertEquals(4, $component['stock']);
        $this->assertEquals(11, $component['shortage']);
    }

    /** @test */
    public function supply_endpoint_registers_an_inventory_entry_and_unblocks_the_order()
    {
        [$insumo, $kit] = $this->createBaseKitEnvironment(0, 3);

        // Cantidades inválidas se rechazan sin tocar el inventario.
        $this->postJson('/tpsp/inventory/supply', [
            'items' => [['product_id' => $insumo->id, 'quantity' => 0]],
        ])->assertStatus(422);

        $response = $this->postJson('/tpsp/inventory/supply', [
            'items' => [['product_id' => $insumo->id, 'quantity' => 15]],
            'kit_product_id' => $kit->id,
        ]);

        $response->assertStatus(201);
        $this->assertEquals(15, $insumo->fresh()->stock);

        $this->assertDatabaseHas('tpsp_inventory_movements', [
            'product_id' => $insumo->id,
            'quantity' => 15,
            'type' => 'Entrada de material',
            'reference_id' => $kit->id,
        ]);

        // Con el material repuesto, la orden se crea sin alertas de negativo.
        $order = $this->postJson('/tpsp/production-orders', [
            'product_id' => $kit->id,
            'quantity_requested' => 5,
            'due_date' => now()->addDays(3)->format('Y-m-d'),
        ]);

        $order->assertStatus(201);
        $order->assertJsonMissingPath('warnings');
        $this->assertEquals(0, $insumo->fresh()->stock);
    }

    /** @test */
    public function update_can_lower_the_requested_quantity_when_the_registered_production_is_corrected()
    {
        [$insumo, $kit] = $this->createBaseKitEnvironment(100, 1);
        $kit->update(['stock' => 5]);

        $order = tpspProductionOrder::create([
            'product_id' => $kit->id,
            'quantity_requested' => 10,
            'quantity_produced' => 5,
            'quantity_delivered' => 0,
            'order_number' => 'TPSP-0001',
            'status' => 'En Progreso',
        ]);

        $response = $this->putJson("/tpsp/production-orders/{$order->id}", [
            'quantity_requested' => 6,
            'quantity_produced' => 3,
            'due_date' => now()->format('Y-m-d'),
        ]);

        $response->assertOk();

        $this->assertDatabaseHas('tpsp_production_orders', [
            'id' => $order->id,
            'quantity_requested' => 6,
            'quantity_produced' => 3,
            'status' => 'En Progreso',
        ]);

        // Se regresan al inventario los 2 kits que ya no se necesitan...
        $this->assertEquals(3, $kit->fresh()->stock);

        // ...y los insumos de las 4 unidades que ya no se van a producir.
        $this->assertEquals(104, $insumo->fresh()->stock);

        $this->assertDatabaseHas('tpsp_inventory_movements', [
            'product_id' => $kit->id,
            'quantity' => -2,
            'type' => 'Ajuste',
        ]);
    }

    /** @test */
    public function update_cannot_leave_less_requested_than_delivered()
    {
        [$insumo, $kit] = $this->createBaseKitEnvironment(100, 1);

        $order = tpspProductionOrder::create([
            'product_id' => $kit->id,
            'quantity_requested' => 10,
            'quantity_produced' => 5,
            'quantity_delivered' => 4,
            'order_number' => 'TPSP-0001',
            'status' => 'En Progreso',
        ]);

        $response = $this->putJson("/tpsp/production-orders/{$order->id}", [
            'quantity_requested' => 3,
            'quantity_produced' => 3,
        ]);

        $response->assertStatus(422);
        $this->assertStringContainsString('Ya entregaste 4', $response->json('message'));
    }

    /** @test */
    public function delivery_payments_support_several_abonos_and_can_be_removed()
    {
        [$insumo, $kit] = $this->createBaseKitEnvironment(100, 1);
        $kit->update(['stock' => 5]);

        $order = tpspProductionOrder::create([
            'product_id' => $kit->id,
            'quantity_requested' => 5,
            'quantity_produced' => 5,
            'quantity_delivered' => 0,
            'order_number' => 'TPSP-0001',
            'status' => 'En Progreso',
        ]);

        $delivery = $this->postJson("/tpsp/production-orders/{$order->id}/deliver", [
            'quantity' => 5,
            'delivery_date' => now()->format('Y-m-d'),
            'unit_price' => 100,
        ]);

        $delivery->assertOk();
        $deliveryId = $delivery->json('delivery_id');
        $this->assertNotNull($deliveryId);

        $this->postJson("/tpsp/production-orders/deliveries/{$deliveryId}/payments", [
            'amount' => 200,
            'method' => 'Efectivo',
        ])->assertStatus(201);

        $second = $this->postJson("/tpsp/production-orders/deliveries/{$deliveryId}/payments", [
            'amount' => 300,
            'method' => 'Transferencia',
        ])->assertStatus(201);

        $this->assertEquals(500, (float) $second->json('amount_paid'));
        $this->assertEquals(0, (float) $second->json('balance'));

        // Un abono mayor al saldo pendiente se rechaza.
        $this->postJson("/tpsp/production-orders/deliveries/{$deliveryId}/payments", [
            'amount' => 10,
        ])->assertStatus(422);

        $summary = $this->getJson("/tpsp/production-orders/{$order->id}/summary");
        $summary->assertOk();
        $this->assertEquals(500, (float) $summary->json('totals.total_sold'));
        $this->assertEquals(500, (float) $summary->json('totals.total_paid'));
        $this->assertEquals(0, (float) $summary->json('totals.balance'));
        $this->assertCount(2, $summary->json('deliveries.0.payments'));

        // Se puede deshacer un abono capturado por error.
        $paymentId = $summary->json('deliveries.0.payments.0.id');

        $undo = $this->deleteJson("/tpsp/production-orders/deliveries/{$deliveryId}/payments/{$paymentId}");
        $undo->assertOk();
        $this->assertEquals(300, (float) $undo->json('amount_paid'));

        $this->assertDatabaseHas('tpsp_inventory_movements', [
            'id' => $deliveryId,
            'amount_paid' => 300,
        ]);
    }
}
