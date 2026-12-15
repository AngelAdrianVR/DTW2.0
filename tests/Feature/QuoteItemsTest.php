<?php

namespace Tests\Feature;

use App\Models\Client;
use App\Models\ClientPayment;
use App\Models\Quote;
use App\Models\QuoteItem;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/**
 * Cotizaciones por conceptos: el monto se calcula de los servicios, el cliente
 * acepta sólo algunos y el saldo se cobra sobre lo aceptado.
 *
 * Estas pruebas son la red de seguridad del dinero: si alguien vuelve a tomar
 * `amount` en lugar de `accepted_subtotal` para cobrar, aquí truena.
 */
class QuoteItemsTest extends TestCase
{
    use RefreshDatabase;

    private Client $client;

    protected function setUp(): void
    {
        parent::setUp();

        $this->client = Client::create([
            'name' => 'Ferretería del Norte',
            'status' => 'Cliente',
            'regimen_fiscal' => 'persona_moral',
        ]);
    }

    private function datos(array $override = []): array
    {
        return array_merge([
            'client_id' => $this->client->id,
            'title' => 'Sitio web',
            'description' => 'Alcances generales del proyecto',
            'amount' => 999,
            'valid_until' => '2026-12-31',
            'payment_type' => '50% anticipo, 50% contra entrega',
            'work_days' => 20,
            'percentage_discount' => 0,
            'show_process' => false,
            'show_benefits' => false,
            'show_bank_info' => true,
            'show_tax_breakdown' => true,
            'needs_invoice' => false,
        ], $override);
    }

    /**
     * Conceptos base: 10,000 + 2,000 con precio y una capacitación incluida.
     */
    private function conceptos(): array
    {
        return [
            ['name' => 'Sitio web', 'quantity' => 1, 'unit_price' => 10000, 'is_selected' => true],
            ['name' => 'Hosting anual', 'quantity' => 1, 'unit_price' => 2000, 'is_selected' => true],
            ['name' => 'Capacitación', 'quantity' => 1, 'unit_price' => null, 'is_selected' => true],
        ];
    }

    private function cotizacionConItems(array $attributes = []): Quote
    {
        $quote = Quote::create(array_merge([
            'client_id' => $this->client->id,
            'title' => 'Sitio web',
            'amount' => 12000,
            'quote_code' => 'COT-TEST-'.Str::upper(Str::random(6)),
            'status' => 'Enviado',
            'valid_until' => '2026-12-31',
            'needs_invoice' => false,
            'aplica_retencion' => true,
        ], $attributes));

        foreach ([['Sitio web', 10000], ['Hosting anual', 2000], ['Capacitación', null]] as $index => [$name, $price]) {
            QuoteItem::create([
                'quote_id' => $quote->id,
                'name' => $name,
                'quantity' => 1,
                'unit_price' => $price,
                'is_selected' => true,
                'sort_order' => $index + 1,
            ]);
        }

        return $quote;
    }

    public function test_crear_con_conceptos_calcula_el_monto_de_los_servicios(): void
    {
        $admin = User::factory()->create();

        $this->actingAs($admin)->post('/quotes', $this->datos([
            'pricing_mode' => 'services',
            'items' => $this->conceptos(),
        ]))->assertRedirect();

        $quote = Quote::with('items')->firstOrFail();

        $this->assertEqualsWithDelta(12000.0, $quote->amount, 0.01);
        $this->assertCount(3, $quote->items);
        $this->assertNull($quote->accepted_subtotal);
        $this->assertEqualsWithDelta(10000.0, $quote->items->firstWhere('name', 'Sitio web')->subtotal, 0.01);
    }

    /**
     * La moneda se elige una vez y aplica a todos los servicios cotizados.
     * Sin moneda explícita, la cotización sigue naciendo en pesos.
     */
    public function test_la_moneda_de_los_servicios_se_guarda_en_la_cotizacion(): void
    {
        $admin = User::factory()->create();

        $this->actingAs($admin)->post('/quotes', $this->datos([
            'pricing_mode' => 'services',
            'currency' => 'USD',
            'items' => $this->conceptos(),
        ]))->assertRedirect();

        $this->assertSame('USD', Quote::firstOrFail()->currency);

        $sinMoneda = $this->datos([
            'pricing_mode' => 'services',
            'items' => $this->conceptos(),
        ]);

        $this->actingAs($admin)->post('/quotes', $sinMoneda)->assertRedirect();

        $this->assertSame('MXN', Quote::orderByDesc('id')->firstOrFail()->currency);
    }

    /**
     * Editar una cotización permite cambiar la moneda de todos sus servicios.
     */
    public function test_editar_permite_cambiar_la_moneda_de_los_servicios(): void
    {
        $admin = User::factory()->create();
        $quote = $this->cotizacionConItems(['currency' => 'MXN']);

        $this->actingAs($admin)->put("/quotes/{$quote->id}", $this->datos([
            'pricing_mode' => 'services',
            'currency' => 'USD',
            'items' => $this->conceptos(),
        ]))->assertRedirect();

        $this->assertSame('USD', $quote->fresh()->currency);
    }

    /**
     * El monto global se captura en pesos aunque el formulario mande USD:
     * no hay tipo de cambio ni cifra en dólares que conservar.
     */
    public function test_el_monto_global_siempre_se_guarda_en_pesos(): void
    {
        $admin = User::factory()->create();

        $this->actingAs($admin)->post('/quotes', $this->datos([
            'pricing_mode' => 'global',
            'currency' => 'USD',
            'amount' => 15000,
        ]))->assertRedirect();

        $quote = Quote::firstOrFail();

        $this->assertSame('MXN', $quote->currency);
        $this->assertNull($quote->amount_usd);
    }

    public function test_los_conceptos_incluidos_no_suman_al_total(): void
    {
        $admin = User::factory()->create();

        $this->actingAs($admin)->post('/quotes', $this->datos([
            'pricing_mode' => 'services',
            'items' => [
                ['name' => 'Sitio web', 'quantity' => 1, 'unit_price' => 5000],
                ['name' => 'Capacitación de cortesía', 'quantity' => 1, 'unit_price' => null],
            ],
        ]));

        $quote = Quote::firstOrFail();

        $this->assertEqualsWithDelta(5000.0, $quote->amount, 0.01);
        $this->assertEqualsWithDelta(0.0, $quote->items()->whereNull('unit_price')->first()->subtotal, 0.01);
    }

    public function test_aceptar_guarda_el_total_de_los_conceptos_marcados(): void
    {
        $admin = User::factory()->create();
        $quote = $this->cotizacionConItems();

        $this->actingAs($admin)
            ->put('/quotes/'.$quote->id.'/status', ['status' => 'Aceptado'])
            ->assertSessionHas('flash.type', 'success');

        $quote->refresh();

        $this->assertSame('Aceptado', $quote->status);
        $this->assertEqualsWithDelta(12000.0, $quote->accepted_subtotal, 0.01);
        $this->assertEqualsWithDelta(12000.0, $quote->final_amount, 0.01);
    }

    public function test_editar_una_cotizacion_aceptada_recalcula_lo_aceptado(): void
    {
        $admin = User::factory()->create();
        $quote = $this->cotizacionConItems();

        $this->actingAs($admin)->put('/quotes/'.$quote->id.'/status', ['status' => 'Aceptado']);

        $this->actingAs($admin)->put('/quotes/'.$quote->id, $this->datos([
            'pricing_mode' => 'services',
            'items' => [
                ['name' => 'Sitio web', 'quantity' => 1, 'unit_price' => 10000, 'is_selected' => true],
                ['name' => 'Hosting anual', 'quantity' => 1, 'unit_price' => 2000, 'is_selected' => false],
            ],
        ]))->assertRedirect();

        $quote->refresh();

        // `amount` sigue siendo todo lo cotizado...
        $this->assertEqualsWithDelta(12000.0, $quote->amount, 0.01);
        // ...pero se cobra sólo lo que quedó marcado.
        $this->assertEqualsWithDelta(10000.0, $quote->accepted_subtotal, 0.01);
        $this->assertEqualsWithDelta(10000.0, $quote->final_amount, 0.01);
        $this->assertSame('Aceptado', $quote->status);
    }

    public function test_el_iva_y_la_retencion_se_calculan_sobre_lo_aceptado(): void
    {
        $admin = User::factory()->create();
        $quote = $this->cotizacionConItems([
            'needs_invoice' => true,
            'accepted_at' => now(),
            'status' => 'Aceptado',
        ]);

        $this->actingAs($admin)->put('/quotes/'.$quote->id, $this->datos([
            'pricing_mode' => 'services',
            'needs_invoice' => true,
            'items' => [
                ['name' => 'Sitio web', 'quantity' => 1, 'unit_price' => 10000, 'is_selected' => true],
                ['name' => 'Hosting anual', 'quantity' => 1, 'unit_price' => 2000, 'is_selected' => false],
            ],
        ]));

        $quote->refresh();

        // 10,000 + IVA (1,600) − retención RESICO (125)
        $this->assertEqualsWithDelta(125.0, $quote->isr_retention, 0.01);
        $this->assertEqualsWithDelta(11475.0, $quote->final_amount, 0.01);
    }

    public function test_un_concepto_sin_costo_puede_guardarse_incluido_en_otro_servicio(): void
    {
        $admin = User::factory()->create();

        $this->actingAs($admin)->post('/quotes', $this->datos([
            'pricing_mode' => 'services',
            'items' => [
                ['name' => 'Sitio web', 'quantity' => 1, 'unit_price' => 12000, 'is_selected' => true],
                ['name' => 'Capacitación', 'quantity' => 1, 'unit_price' => null, 'included_in' => 0],
            ],
        ]))->assertRedirect();

        $quote = Quote::with('items.includedInItem')->firstOrFail();
        $sitio = $quote->items->firstWhere('name', 'Sitio web');
        $capacitacion = $quote->items->firstWhere('name', 'Capacitación');

        $this->assertSame($sitio->id, $capacitacion->included_in_item_id);
        $this->assertSame('Sitio web', $capacitacion->included_in_name);
        $this->assertEqualsWithDelta(12000.0, $quote->amount, 0.01);
    }

    /**
     * El índice del padre puede apuntar hacia adelante: el vínculo se resuelve
     * en una segunda pasada después de crear todos los conceptos.
     */
    public function test_el_padre_puede_ir_despues_del_concepto_incluido_en_la_lista(): void
    {
        $admin = User::factory()->create();

        $this->actingAs($admin)->post('/quotes', $this->datos([
            'pricing_mode' => 'services',
            'items' => [
                ['name' => 'Capacitación', 'quantity' => 1, 'unit_price' => null, 'included_in' => 1],
                ['name' => 'Sitio web', 'quantity' => 1, 'unit_price' => 12000],
            ],
        ]))->assertRedirect();

        $quote = Quote::with('items.includedInItem')->firstOrFail();

        $this->assertSame(
            $quote->items->firstWhere('name', 'Sitio web')->id,
            $quote->items->firstWhere('name', 'Capacitación')->included_in_item_id,
        );
    }

    public function test_rechaza_referencias_invalidas_de_incluido_en(): void
    {
        $admin = User::factory()->create();

        // Un servicio con precio no puede ir dentro de otro.
        $this->actingAs($admin)->post('/quotes', $this->datos([
            'pricing_mode' => 'services',
            'items' => [
                ['name' => 'Sitio web', 'quantity' => 1, 'unit_price' => 12000],
                ['name' => 'Hosting', 'quantity' => 1, 'unit_price' => 2000, 'included_in' => 0],
            ],
        ]))->assertSessionHasErrors('items.1.included_in');

        // No puede incluirse en sí mismo ni en un servicio sin precio.
        $this->actingAs($admin)->post('/quotes', $this->datos([
            'pricing_mode' => 'services',
            'items' => [
                ['name' => 'Capacitación', 'quantity' => 1, 'unit_price' => null, 'included_in' => 0],
                ['name' => 'Sitio web', 'quantity' => 1, 'unit_price' => 12000],
                ['name' => 'Manual', 'quantity' => 1, 'unit_price' => null, 'included_in' => 0],
            ],
        ]))->assertSessionHasErrors(['items.0.included_in', 'items.2.included_in']);

        // Un índice que no existe en la lista.
        $this->actingAs($admin)->post('/quotes', $this->datos([
            'pricing_mode' => 'services',
            'items' => [
                ['name' => 'Sitio web', 'quantity' => 1, 'unit_price' => 12000],
                ['name' => 'Capacitación', 'quantity' => 1, 'unit_price' => null, 'included_in' => 9],
            ],
        ]))->assertSessionHasErrors('items.1.included_in');

        $this->assertDatabaseCount('quotes', 0);
    }

    public function test_la_seleccion_de_los_incluidos_acompana_al_padre(): void
    {
        $admin = User::factory()->create();

        // Un incluido no obligatorio no puede quedar elegido si su padre no lo está.
        $this->actingAs($admin)->post('/quotes', $this->datos([
            'pricing_mode' => 'services',
            'items' => [
                ['name' => 'Sitio web', 'quantity' => 1, 'unit_price' => 12000, 'is_selected' => false],
                ['name' => 'Capacitación', 'quantity' => 1, 'unit_price' => null, 'is_selected' => true, 'included_in' => 0],
            ],
        ]))->assertRedirect();

        $quote = Quote::with('items')->orderByDesc('id')->firstOrFail();

        $this->assertFalse((bool) $quote->items->firstWhere('name', 'Sitio web')->is_selected);
        $this->assertFalse((bool) $quote->items->firstWhere('name', 'Capacitación')->is_selected);

        // Si el incluido es obligatorio, es el padre el que entra.
        $this->actingAs($admin)->post('/quotes', $this->datos([
            'pricing_mode' => 'services',
            'items' => [
                ['name' => 'Sitio web', 'quantity' => 1, 'unit_price' => 12000, 'is_selected' => false],
                ['name' => 'Capacitación', 'quantity' => 1, 'unit_price' => null, 'is_selected' => true, 'is_required' => true, 'included_in' => 0],
            ],
        ]))->assertRedirect();

        $quote = Quote::with('items')->orderByDesc('id')->firstOrFail();

        $this->assertTrue((bool) $quote->items->firstWhere('name', 'Sitio web')->is_selected);
        $this->assertTrue((bool) $quote->items->firstWhere('name', 'Capacitación')->is_selected);
    }

    public function test_la_visibilidad_de_las_cantidades_se_guarda_en_la_cotizacion(): void
    {
        $admin = User::factory()->create();

        // Sin el campo, las cotizaciones nuevas imprimen cantidad y precio unitario.
        $this->actingAs($admin)->post('/quotes', $this->datos([
            'pricing_mode' => 'services',
            'items' => $this->conceptos(),
        ]))->assertRedirect();

        $this->assertTrue((bool) Quote::firstOrFail()->show_item_quantities);

        // Al apagarlo, el documento del cliente lleva un solo precio por servicio.
        $this->actingAs($admin)->post('/quotes', $this->datos([
            'pricing_mode' => 'services',
            'show_item_quantities' => false,
            'items' => $this->conceptos(),
        ]))->assertRedirect();

        $apagada = Quote::orderByDesc('id')->firstOrFail();

        $this->assertFalse((bool) $apagada->show_item_quantities);

        // Y se puede volver a encender al editar.
        $this->actingAs($admin)->put("/quotes/{$apagada->id}", $this->datos([
            'pricing_mode' => 'services',
            'show_item_quantities' => true,
            'items' => $this->conceptos(),
        ]))->assertRedirect();

        $this->assertTrue((bool) $apagada->fresh()->show_item_quantities);
    }

    public function test_rechazar_vuelve_a_cobrar_el_monto_cotizado(): void
    {
        $admin = User::factory()->create();
        $quote = $this->cotizacionConItems(['accepted_subtotal' => 10000]);

        $this->actingAs($admin)->put('/quotes/'.$quote->id.'/status', ['status' => 'Rechazado']);

        $quote->refresh();

        $this->assertSame('Rechazado', $quote->status);
        $this->assertNull($quote->accepted_subtotal);
        $this->assertEqualsWithDelta(12000.0, $quote->final_amount, 0.01);
    }

    public function test_el_saldo_se_calcula_sobre_lo_aceptado(): void
    {
        $quote = $this->cotizacionConItems(['accepted_subtotal' => 10000, 'status' => 'Aceptado']);

        ClientPayment::create([
            'client_id' => $this->client->id,
            'quote_id' => $quote->id,
            'amount' => 4000,
            'payment_date' => '2026-03-10',
        ]);

        $this->assertEqualsWithDelta(6000.0, $quote->fresh()->balance, 0.01);
    }

    public function test_guardar_en_modo_global_descarta_los_conceptos(): void
    {
        $admin = User::factory()->create();
        $quote = $this->cotizacionConItems(['accepted_subtotal' => 10000]);

        $this->actingAs($admin)->put('/quotes/'.$quote->id, $this->datos([
            'pricing_mode' => 'global',
            'amount' => 15000,
        ]));

        $quote->refresh();

        $this->assertEqualsWithDelta(15000.0, $quote->amount, 0.01);
        $this->assertNull($quote->accepted_subtotal);
        $this->assertSame(0, $quote->items()->count());
    }

    public function test_una_cotizacion_por_conceptos_exige_al_menos_un_servicio(): void
    {
        $admin = User::factory()->create();

        $this->actingAs($admin)->post('/quotes', $this->datos([
            'pricing_mode' => 'services',
            'items' => [],
        ]))->assertSessionHasErrors('items');

        $this->assertDatabaseCount('quotes', 0);
    }

    public function test_el_equipo_puede_responder_en_el_hilo(): void
    {
        $admin = User::factory()->create();
        $quote = $this->cotizacionConItems();

        $this->actingAs($admin)
            ->post('/quotes/'.$quote->id.'/respuestas', ['body' => '¿Te agendo una llamada el jueves?'])
            ->assertSessionHas('flash.type', 'success');

        $this->assertDatabaseHas('quote_responses', [
            'quote_id' => $quote->id,
            'type' => 'comment',
            'author' => 'team',
            'user_id' => $admin->id,
        ]);
    }

    public function test_el_index_trae_conceptos_y_contacto_para_compartir_por_whatsapp(): void
    {
        $admin = User::factory()->create();
        $quote = $this->cotizacionConItems();

        $this->client->contacts()->create([
            'name' => 'Ana Pérez',
            'phone' => '3312345678',
        ]);

        $this->actingAs($admin)
            ->get('/quotes')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Quote/Index')
                ->where('quotes.data.0.id', $quote->id)
                ->where('quotes.data.0.items_count', 3)
                ->where('quotes.data.0.client.contacts.0.name', 'Ana Pérez'));
    }

    public function test_el_index_filtra_las_cotizaciones_por_estado(): void
    {
        $admin = User::factory()->create();
        $accepted = $this->cotizacionConItems(['status' => 'Aceptado']);

        $this->cotizacionConItems(['status' => 'Pendiente']);
        $this->cotizacionConItems(['status' => 'Rechazado']);

        $this->actingAs($admin)
            ->get('/quotes?status=Aceptado')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Quote/Index')
                ->where('filters.status', 'Aceptado')
                ->has('quotes.data', 1)
                ->where('quotes.data.0.id', $accepted->id));
    }
}
