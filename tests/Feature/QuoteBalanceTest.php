<?php

namespace Tests\Feature;

use App\Models\Client;
use App\Models\ClientPayment;
use App\Models\Quote;
use App\Services\QuoteBalanceService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * F2-10 · El saldo manda: cuánto falta por cobrar y qué estado le toca.
 *
 * Todo lo que se cobra pasa por QuoteBalanceService (lo invoca
 * ClientPaymentObserver en cada alta, edición o borrado de pago), así que estas
 * pruebas fijan las reglas que ven la ficha del cliente y el modal de pagos.
 */
class QuoteBalanceTest extends TestCase
{
    use RefreshDatabase;

    private function cotizacion(array $attributes = []): Quote
    {
        $client = Client::create([
            'name' => 'Cliente de prueba',
            'status' => 'Cliente',
            'regimen_fiscal' => 'persona_moral',
        ]);

        return Quote::create(array_merge([
            'client_id' => $client->id,
            'title' => 'Sitio web',
            'amount' => 10000,
            'quote_code' => 'COT-TEST-'.Str::upper(Str::random(6)),
            'status' => 'Aceptado',
            'needs_invoice' => false,
            'isr_retention' => 0,
            'aplica_retencion' => false,
        ], $attributes));
    }

    private function pago(Quote $quote, float $amount, string $fecha = '2026-03-10'): ClientPayment
    {
        return ClientPayment::create([
            'client_id' => $quote->client_id,
            'quote_id' => $quote->id,
            'amount' => $amount,
            'payment_date' => $fecha,
        ]);
    }

    private function saldo(Quote $quote): float
    {
        return app(QuoteBalanceService::class)->balance($quote->fresh());
    }

    public function test_un_pago_parcial_deja_saldo_pendiente_y_no_marca_pagado(): void
    {
        $quote = $this->cotizacion(['needs_invoice' => true]); // 11,600 con IVA

        $this->pago($quote, 5000);

        $this->assertSame('Aceptado', $quote->fresh()->status);
        $this->assertEqualsWithDelta(6600.0, $this->saldo($quote), 0.01);
    }

    public function test_dos_pagos_parciales_que_cubren_el_total_marcan_pagado(): void
    {
        $quote = $this->cotizacion(['needs_invoice' => true]);

        $this->pago($quote, 5000);
        $this->pago($quote, 6600);

        $this->assertSame('Pagado', $quote->fresh()->status);
        $this->assertEqualsWithDelta(0.0, $this->saldo($quote), 0.01);
    }

    /**
     * Regresión: el saldo se compara contra `final_amount`, no contra `amount`.
     * Compararlo contra `amount` marcaba como pagada una cotización facturada
     * que en realidad seguía debiendo el IVA.
     */
    public function test_el_saldo_se_mide_contra_el_total_con_iva_y_no_contra_el_monto(): void
    {
        $quote = $this->cotizacion(['needs_invoice' => true]);

        $this->pago($quote, 10000);

        $this->assertSame('Aceptado', $quote->fresh()->status);
        $this->assertEqualsWithDelta(1600.0, $this->saldo($quote), 0.01);
    }

    public function test_el_pago_completo_registra_las_fechas_de_cobro(): void
    {
        $quote = $this->cotizacion(['needs_invoice' => true]);

        $this->pago($quote, 11600, '2026-03-10');

        $quote->refresh();

        $this->assertSame('Pagado', $quote->status);
        $this->assertNotNull($quote->paid_at);
        $this->assertSame('2026-03-10', $quote->paid_at->toDateString());
        $this->assertNotNull($quote->accepted_at);
    }

    public function test_un_pago_con_centavos_de_mas_cierra_el_saldo(): void
    {
        $quote = $this->cotizacion(['needs_invoice' => true]);

        $this->pago($quote, 11600.01);

        $this->assertSame('Pagado', $quote->fresh()->status);
        $this->assertEqualsWithDelta(-0.01, $this->saldo($quote), 0.01);
    }

    public function test_borrar_el_pago_que_cubria_el_total_regresa_a_aceptado(): void
    {
        $quote = $this->cotizacion(['needs_invoice' => true]);
        $payment = $this->pago($quote, 11600);

        $this->assertSame('Pagado', $quote->fresh()->status);

        $payment->delete();

        $quote->refresh();

        $this->assertSame('Aceptado', $quote->status);
        $this->assertNull($quote->paid_at);
        $this->assertEqualsWithDelta(11600.0, $this->saldo($quote), 0.01);
    }

    public function test_la_retencion_de_isr_se_resta_del_total_a_cobrar(): void
    {
        $quote = $this->cotizacion([
            'needs_invoice' => true,
            'aplica_retencion' => true,
            'isr_retention' => 125,
        ]); // 11,600 − 125 = 11,475

        $this->pago($quote, 11475);

        $this->assertSame('Pagado', $quote->fresh()->status);
    }

    public function test_el_descuento_porcentual_se_aplica_antes_del_iva(): void
    {
        $quote = $this->cotizacion([
            'needs_invoice' => true,
            'percentage_discount' => 10,
        ]); // 10,000 − 10% = 9,000; con IVA = 10,440

        $this->assertEqualsWithDelta(10440.0, $this->saldo($quote), 0.01);
    }

    public function test_una_cotizacion_rechazada_no_se_marca_pagada(): void
    {
        $quote = $this->cotizacion(['status' => 'Rechazado', 'needs_invoice' => true]);

        $this->pago($quote, 11600);

        $this->assertSame('Rechazado', $quote->fresh()->status);
    }

    public function test_pagar_desde_pendiente_convierte_al_prospecto_en_cliente(): void
    {
        $quote = $this->cotizacion(['status' => 'Pendiente']);
        $quote->client->update(['status' => 'Prospecto']);

        $this->pago($quote, 10000);

        $this->assertSame('Pagado', $quote->fresh()->status);
        $this->assertSame('Cliente', $quote->client->fresh()->status);
    }

    public function test_un_pago_sin_cotizacion_no_altera_ninguna_cotizacion(): void
    {
        $quote = $this->cotizacion(['needs_invoice' => true]);

        ClientPayment::create([
            'client_id' => $quote->client_id,
            'quote_id' => null,
            'amount' => 500,
            'payment_date' => '2026-03-10',
        ]);

        $this->assertSame('Aceptado', $quote->fresh()->status);
        $this->assertEqualsWithDelta(11600.0, $this->saldo($quote), 0.01);
    }
}
