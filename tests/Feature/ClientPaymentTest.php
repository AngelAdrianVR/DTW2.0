<?php

namespace Tests\Feature;

use App\Models\Client;
use App\Models\ClientPayment;
use App\Models\Quote;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * F2-10 · Registrar, editar y borrar pagos desde la app.
 *
 * Cada operación pasa por ClientPaymentObserver, que vuelve a calcular el saldo
 * de la cotización. Un operador puede registrar pagos, pero editar o borrar uno
 * ya registrado mueve dinero: solo administradores.
 */
class ClientPaymentTest extends TestCase
{
    use RefreshDatabase;

    private Client $client;

    private Quote $quote;

    protected function setUp(): void
    {
        parent::setUp();

        $this->client = Client::create([
            'name' => 'Ferretería del Norte',
            'status' => 'Cliente',
            'regimen_fiscal' => 'persona_moral',
        ]);

        $this->quote = Quote::create([
            'client_id' => $this->client->id,
            'title' => 'Sitio web',
            'amount' => 10000,
            'quote_code' => 'COT-TEST-'.Str::upper(Str::random(6)),
            'status' => 'Aceptado',
        ]);
    }

    private function datos(array $override = []): array
    {
        return array_merge([
            'client_id' => $this->client->id,
            'quote_id' => $this->quote->id,
            'amount' => 4000,
            'payment_date' => '2026-03-10',
            'notes' => 'Anticipo',
        ], $override);
    }

    public function test_registrar_un_pago_parcial_lo_guarda_y_deja_saldo(): void
    {
        $admin = User::factory()->create();

        $this->actingAs($admin)
            ->post('/client-payments', $this->datos())
            ->assertRedirect();

        $this->assertDatabaseHas('client_payments', [
            'quote_id' => $this->quote->id,
            'amount' => 4000,
        ]);

        $this->assertSame('Aceptado', $this->quote->fresh()->status);
        $this->assertEqualsWithDelta(6000.0, $this->quote->fresh()->balance, 0.01);
    }

    public function test_un_pago_en_cero_se_rechaza(): void
    {
        $admin = User::factory()->create();

        $this->actingAs($admin)
            ->post('/client-payments', $this->datos(['amount' => 0]))
            ->assertSessionHasErrors('amount');

        $this->assertDatabaseCount('client_payments', 0);
    }

    public function test_el_pago_puede_llevar_comprobante(): void
    {
        Storage::fake('public');
        $admin = User::factory()->create();

        $this->actingAs($admin)->post('/client-payments', $this->datos([
            'receipt' => UploadedFile::fake()->create('recibo.pdf', 40, 'application/pdf'),
        ]))->assertRedirect();

        $payment = ClientPayment::firstOrFail();

        $this->assertNotNull($payment->receipt);
        Storage::disk('public')->assertExists($payment->receipt);
    }

    public function test_editar_un_pago_recalcula_la_cotizacion(): void
    {
        $admin = User::factory()->create();
        $payment = ClientPayment::create($this->datos(['amount' => 10000]));

        $this->assertSame('Pagado', $this->quote->fresh()->status);

        $this->actingAs($admin)
            ->put('/client-payments/'.$payment->id, [
                'amount' => 2500,
                'payment_date' => '2026-03-12',
                'notes' => 'Corrección',
            ])
            ->assertRedirect();

        $quote = $this->quote->fresh();

        $this->assertSame('Aceptado', $quote->status);
        $this->assertNull($quote->paid_at);
        $this->assertEqualsWithDelta(7500.0, $quote->balance, 0.01);
    }

    public function test_borrar_un_pago_regresa_la_cotizacion_a_aceptado(): void
    {
        $admin = User::factory()->create();
        $payment = ClientPayment::create($this->datos(['amount' => 10000]));

        $this->actingAs($admin)
            ->delete('/client-payments/'.$payment->id)
            ->assertRedirect();

        $this->assertDatabaseMissing('client_payments', ['id' => $payment->id]);
        $this->assertSame('Aceptado', $this->quote->fresh()->status);
        $this->assertNull($this->quote->fresh()->paid_at);
    }

    public function test_el_operador_registra_pagos_pero_no_los_edita_ni_borra(): void
    {
        $operator = User::factory()->operator()->create();

        $this->actingAs($operator)
            ->post('/client-payments', $this->datos())
            ->assertRedirect();

        $payment = ClientPayment::firstOrFail();

        $this->actingAs($operator)
            ->put('/client-payments/'.$payment->id, [
                'amount' => 1,
                'payment_date' => '2026-03-12',
            ])
            ->assertForbidden();

        $this->actingAs($operator)
            ->delete('/client-payments/'.$payment->id)
            ->assertForbidden();

        $this->assertSame(4000.0, (float) $payment->fresh()->amount);
    }
}
