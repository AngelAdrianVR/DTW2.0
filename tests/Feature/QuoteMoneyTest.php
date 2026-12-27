<?php

namespace Tests\Feature;

use App\Models\Client;
use App\Models\ClientPayment;
use App\Models\Quote;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * F2-10 · Cotizaciones: retención, transiciones de estado y borrado.
 *
 * La retención RESICO (1.25%) solo aplica a persona moral con factura; el
 * estado no puede saltarse pasos y una cotización aceptada o pagada no se borra.
 */
class QuoteMoneyTest extends TestCase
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
            'description' => 'Diseño y desarrollo del sitio',
            'amount' => 10000,
            'amount_usd' => null,
            'valid_until' => '2026-04-30',
            'payment_type' => '50% anticipo, 50% contra entrega',
            'work_days' => 20,
            'budgeted_hours' => 60,
            'percentage_discount' => 0,
            'show_process' => false,
            'show_benefits' => false,
            'show_bank_info' => true,
            'show_tax_breakdown' => true,
            'needs_invoice' => true,
        ], $override);
    }

    private function cotizacion(array $attributes = []): Quote
    {
        return Quote::create(array_merge([
            'client_id' => $this->client->id,
            'title' => 'Sitio web',
            'amount' => 10000,
            'quote_code' => 'COT-TEST-'.Str::upper(Str::random(6)),
            'status' => 'Enviado',
        ], $attributes));
    }

    public function test_crear_una_cotizacion_a_persona_moral_con_factura_cobra_retencion(): void
    {
        $admin = User::factory()->create();

        $this->actingAs($admin)
            ->post('/quotes', $this->datos())
            ->assertRedirect();

        $quote = Quote::firstOrFail();

        $this->assertSame('Pendiente', $quote->status);
        $this->assertTrue($quote->aplica_retencion);
        $this->assertEqualsWithDelta(125.0, $quote->isr_retention, 0.01);
        $this->assertEqualsWithDelta(11475.0, $quote->final_amount, 0.01);
    }

    public function test_una_persona_fisica_no_lleva_retencion(): void
    {
        $this->client->update(['regimen_fiscal' => 'persona_fisica']);
        $admin = User::factory()->create();

        $this->actingAs($admin)->post('/quotes', $this->datos());

        $quote = Quote::firstOrFail();

        $this->assertEqualsWithDelta(0.0, $quote->isr_retention, 0.01);
        $this->assertEqualsWithDelta(11600.0, $quote->final_amount, 0.01);
    }

    public function test_sin_factura_no_se_retiene(): void
    {
        $admin = User::factory()->create();

        $this->actingAs($admin)->post('/quotes', $this->datos(['needs_invoice' => false]));

        $quote = Quote::firstOrFail();

        $this->assertEqualsWithDelta(0.0, $quote->isr_retention, 0.01);
        $this->assertEqualsWithDelta(10000.0, $quote->final_amount, 0.01);
    }

    public function test_el_monto_en_dolares_se_guarda_como_referencia(): void
    {
        $admin = User::factory()->create();

        $this->actingAs($admin)->post('/quotes', $this->datos(['amount_usd' => 555.5]));

        $this->assertEqualsWithDelta(555.5, Quote::firstOrFail()->amount_usd, 0.01);
    }

    public function test_no_se_puede_aceptar_una_cotizacion_recien_creada(): void
    {
        $admin = User::factory()->create();
        $quote = $this->cotizacion(['status' => 'Pendiente']);

        $this->actingAs($admin)
            ->put('/quotes/'.$quote->id.'/status', ['status' => 'Aceptado'])
            ->assertSessionHas('flash.type', 'error');

        $this->assertSame('Pendiente', $quote->fresh()->status);
    }

    public function test_el_pase_directo_a_pagado_completa_las_fechas(): void
    {
        $admin = User::factory()->create();
        $quote = $this->cotizacion(['status' => 'Enviado']);

        $this->actingAs($admin)
            ->put('/quotes/'.$quote->id.'/status', ['status' => 'Pagado', 'date' => '2026-03-10'])
            ->assertSessionHas('flash.type', 'success');

        $quote->refresh();

        $this->assertSame('Pagado', $quote->status);
        $this->assertSame('2026-03-10', $quote->paid_at->toDateString());
        $this->assertNotNull($quote->accepted_at);
    }

    public function test_rechazar_una_cotizacion_enviada_guarda_la_fecha(): void
    {
        $admin = User::factory()->create();
        $quote = $this->cotizacion(['status' => 'Enviado']);

        $this->actingAs($admin)
            ->put('/quotes/'.$quote->id.'/status', ['status' => 'Rechazado'])
            ->assertSessionHas('flash.type', 'success');

        $quote->refresh();

        $this->assertSame('Rechazado', $quote->status);
        $this->assertNotNull($quote->rejected_at);
    }

    public function test_no_se_puede_borrar_una_cotizacion_pagada(): void
    {
        $admin = User::factory()->create();
        $quote = $this->cotizacion(['status' => 'Pagado']);

        $this->actingAs($admin)
            ->delete('/quotes/'.$quote->id)
            ->assertSessionHas('flash.type', 'error');

        $this->assertDatabaseHas('quotes', ['id' => $quote->id]);
    }

    /**
     * Borrar una cotización pendiente con pagos no borra el dinero recibido:
     * el pago sigue existiendo y queda sin cotización asignada.
     */
    public function test_borrar_una_cotizacion_pendiente_desliga_sus_pagos(): void
    {
        $admin = User::factory()->create();
        $quote = $this->cotizacion(['status' => 'Pendiente']);
        $payment = ClientPayment::create([
            'client_id' => $this->client->id,
            'quote_id' => $quote->id,
            'amount' => 1000,
            'payment_date' => '2026-03-10',
        ]);

        $this->actingAs($admin)->delete('/quotes/'.$quote->id);

        $this->assertDatabaseMissing('quotes', ['id' => $quote->id]);
        $this->assertDatabaseHas('client_payments', ['id' => $payment->id, 'quote_id' => null]);
        $this->assertDatabaseHas('clients', ['id' => $this->client->id]);
    }

    /**
     * `Pagado` es un estado contable: el contenido se corrige regresando la
     * cotización a Aceptado, no editándola por debajo.
     */
    public function test_una_cotizacion_pagada_no_se_edita_hasta_regresarla_a_aceptado(): void
    {
        $admin = User::factory()->create();
        $quote = $this->cotizacion(['status' => 'Pagado']);

        $this->actingAs($admin)
            ->put('/quotes/'.$quote->id, $this->datos(['title' => 'Otro título']))
            ->assertSessionHas('flash.type', 'error');

        $this->actingAs($admin)
            ->get('/quotes/'.$quote->id.'/edit')
            ->assertSessionHas('flash.type', 'error');

        $this->assertSame('Sitio web', $quote->fresh()->title);

        $quote->update(['status' => 'Aceptado']);

        $this->actingAs($admin)
            ->put('/quotes/'.$quote->id, $this->datos(['title' => 'Otro título']))
            ->assertSessionHas('flash.type', 'success');

        $this->assertSame('Otro título', $quote->fresh()->title);
    }

    /**
     * Marcar "Pagado" a mano no inventa dinero: no crea pagos y el saldo sigue
     * igual hasta que alguien registre el cobro.
     */
    public function test_marcar_pagado_a_mano_no_crea_pagos_ni_mueve_el_saldo(): void
    {
        $admin = User::factory()->create();
        $quote = $this->cotizacion(['status' => 'Aceptado']);

        $this->actingAs($admin)
            ->put('/quotes/'.$quote->id.'/status', ['status' => 'Pagado'])
            ->assertSessionHas('flash.type', 'success');

        $this->assertDatabaseCount('client_payments', 0);
        $this->assertEqualsWithDelta(10000.0, $quote->fresh()->balance, 0.01);
    }
}
