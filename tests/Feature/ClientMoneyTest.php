<?php

namespace Tests\Feature;

use App\Models\Client;
use App\Models\ClientPayment;
use App\Models\Quote;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * F2-10 · Lo que ve el usuario en el panel de clientes: facturado vs cobrado.
 *
 * `total_billed` suma el monto con descuento de las cotizaciones aceptadas o
 * pagadas (sin IVA ni retención); el saldo de cada cotización del modal usa
 * `final_amount`, que sí incluye IVA y resta la retención.
 */
class ClientMoneyTest extends TestCase
{
    use RefreshDatabase;

    private Client $client;

    private Quote $accepted;

    protected function setUp(): void
    {
        parent::setUp();

        $this->client = Client::create([
            'name' => 'Ferretería del Norte',
            'status' => 'Cliente',
            'regimen_fiscal' => 'persona_moral',
        ]);

        $this->accepted = Quote::create([
            'client_id' => $this->client->id,
            'title' => 'Sitio web',
            'amount' => 10000,
            'percentage_discount' => 10,
            'needs_invoice' => true,
            'aplica_retencion' => true,
            'isr_retention' => 112.5,
            'quote_code' => 'COT-TEST-'.Str::upper(Str::random(6)),
            'status' => 'Aceptado',
        ]);

        Quote::create([
            'client_id' => $this->client->id,
            'title' => 'Cotización sin aceptar',
            'amount' => 5000,
            'quote_code' => 'COT-TEST-'.Str::upper(Str::random(6)),
            'status' => 'Pendiente',
        ]);

        ClientPayment::create([
            'client_id' => $this->client->id,
            'quote_id' => $this->accepted->id,
            'amount' => 2000,
            'payment_date' => '2026-03-10',
        ]);
    }

    private function props(TestResponse $response): array
    {
        $page = $response->viewData('page');

        $this->assertIsArray($page);

        return $page['props'];
    }

    public function test_el_panel_suma_solo_las_cotizaciones_aceptadas_y_aplica_el_descuento(): void
    {
        $admin = User::factory()->create();

        $props = $this->props($this->actingAs($admin)->get('/clients')->assertOk());
        $fila = $props['clients'][0];

        $this->assertEqualsWithDelta(9000.0, (float) $fila['total_billed'], 0.01);
        $this->assertEqualsWithDelta(2000.0, (float) $fila['total_paid'], 0.01);
        $this->assertCount(1, $fila['quotes']);
    }

    public function test_el_modal_de_pagos_muestra_el_total_con_iva_y_retencion(): void
    {
        $admin = User::factory()->create();

        $props = $this->props($this->actingAs($admin)->get('/clients')->assertOk());
        $cotizacion = $props['clients'][0]['quotes'][0];

        // 10,000 − 10% = 9,000; + IVA 16% = 10,440; − retención 112.50
        $this->assertEqualsWithDelta(10327.5, (float) $cotizacion['final_amount'], 0.01);
    }

    public function test_la_ficha_del_cliente_separa_lo_facturado_de_lo_cobrado(): void
    {
        $admin = User::factory()->create();

        $props = $this->props($this->actingAs($admin)->get('/clients/'.$this->client->id)->assertOk());

        $this->assertEqualsWithDelta(9000.0, (float) $props['total_billed'], 0.01);
        $this->assertEqualsWithDelta(2000.0, (float) $props['total_paid'], 0.01);
    }
}
