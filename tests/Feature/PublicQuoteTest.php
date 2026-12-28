<?php

namespace Tests\Feature;

use App\Models\Client;
use App\Models\Quote;
use App\Models\QuoteItem;
use App\Models\SiteSetting;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/**
 * Link público de la cotización (el que se comparte por WhatsApp).
 *
 * No hay sesión ni contraseña: el token es la credencial. Aquí se verifica que
 * el cliente pueda ver, aceptar servicios sueltos, rechazar y comentar, y que
 * una cotización vencida o ya cerrada no se pueda aceptar.
 */
class PublicQuoteTest extends TestCase
{
    use RefreshDatabase;

    private Client $client;

    protected function setUp(): void
    {
        parent::setUp();

        $this->client = Client::create([
            'name' => 'Ferretería del Norte',
            'status' => 'Prospecto',
            'regimen_fiscal' => 'persona_moral',
        ]);
    }

    private function cotizacion(array $attributes = []): Quote
    {
        $quote = Quote::create(array_merge([
            'client_id' => $this->client->id,
            'title' => 'Sitio web',
            'amount' => 12000,
            'quote_code' => 'COT-TEST-'.Str::upper(Str::random(6)),
            'status' => 'Pendiente',
            'valid_until' => now()->addDays(10)->toDateString(),
            'needs_invoice' => false,
            'aplica_retencion' => false,
        ], $attributes));

        foreach ([['Sitio web', 10000], ['Hosting anual', 2000]] as $index => [$name, $price]) {
            QuoteItem::create([
                'quote_id' => $quote->id,
                'name' => $name,
                'quantity' => 1,
                'unit_price' => $price,
                'is_selected' => true,
                'sort_order' => $index + 1,
            ]);
        }

        return $quote->fresh('items');
    }

    public function test_abrir_el_link_marca_la_cotizacion_como_vista_y_enviada(): void
    {
        $quote = $this->cotizacion();

        $this->get('/cotizacion/'.$quote->public_token)->assertOk();

        $quote->refresh();

        $this->assertSame('Enviado', $quote->status);
        $this->assertEquals(1, $quote->views_count);
        $this->assertNotNull($quote->viewed_at);
        $this->assertNotNull($quote->sent_at);
    }

    public function test_un_token_invalido_no_encuentra_la_cotizacion(): void
    {
        $this->get('/cotizacion/token-que-no-existe')->assertNotFound();
    }

    public function test_el_cliente_acepta_solo_algunos_servicios(): void
    {
        $quote = $this->cotizacion();
        $sitio = $quote->items->firstWhere('name', 'Sitio web');

        $this->post('/cotizacion/'.$quote->public_token.'/aceptar', [
            'name' => 'Laura Méndez',
            'email' => 'laura@ferreteria.mx',
            'items' => [$sitio->id],
        ])->assertRedirect(route('quotes.public.show', $quote->public_token));

        $quote->refresh();

        $this->assertSame('Aceptado', $quote->status);
        $this->assertNotNull($quote->accepted_at);
        $this->assertEqualsWithDelta(10000.0, $quote->accepted_subtotal, 0.01);
        $this->assertEqualsWithDelta(10000.0, $quote->final_amount, 0.01);

        $this->assertDatabaseHas('quote_responses', [
            'quote_id' => $quote->id,
            'type' => 'accepted',
            'author' => 'client',
            'subtotal' => 10000.0,
        ]);

        $response = $quote->responses()->firstOrFail();
        $this->assertCount(2, $response->items_snapshot);
        $this->assertFalse((bool) $quote->items->firstWhere('name', 'Hosting anual')->fresh()->is_selected);
    }

    /**
     * Cotización con una capacitación sin costo incluida en «Sitio web».
     */
    private function cotizacionConIncluido(): Quote
    {
        $quote = $this->cotizacion();
        $sitio = $quote->items->firstWhere('name', 'Sitio web');

        QuoteItem::create([
            'quote_id' => $quote->id,
            'name' => 'Capacitación',
            'quantity' => 1,
            'unit_price' => null,
            'included_in_item_id' => $sitio->id,
            'is_selected' => false,
            'sort_order' => 3,
        ]);

        return $quote->fresh('items.includedInItem');
    }

    public function test_aceptar_un_servicio_incluido_arrastra_al_que_lo_incluye(): void
    {
        $quote = $this->cotizacionConIncluido();
        $capacitacion = $quote->items->firstWhere('name', 'Capacitación');

        $this->post('/cotizacion/'.$quote->public_token.'/aceptar', [
            'items' => [$capacitacion->id],
        ])->assertRedirect(route('quotes.public.show', $quote->public_token));

        $quote->refresh();

        $this->assertTrue((bool) $quote->items->firstWhere('name', 'Sitio web')->fresh()->is_selected);
        $this->assertTrue((bool) $capacitacion->fresh()->is_selected);
        $this->assertEqualsWithDelta(10000.0, $quote->accepted_subtotal, 0.01);

        // El snapshot de la aceptación conserva en qué servicio va incluido.
        $snapshot = collect($quote->responses()->firstOrFail()->items_snapshot);

        $this->assertSame('Sitio web', $snapshot->firstWhere('name', 'Capacitación')['included_in_name']);
    }

    public function test_el_link_publico_indica_en_que_servicio_va_incluido_cada_concepto(): void
    {
        $quote = $this->cotizacionConIncluido();
        $sitioId = $quote->items->firstWhere('name', 'Sitio web')->id;

        $this->get('/cotizacion/'.$quote->public_token)
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Quote/Public/Show')
                ->where('quote.items', function ($items) use ($sitioId) {
                    $capacitacion = collect($items)->firstWhere('name', 'Capacitación');

                    return (int) $capacitacion['included_in_item_id'] === $sitioId
                        && $capacitacion['included_in_name'] === 'Sitio web';
                }));
    }

    public function test_aceptar_sin_marcar_servicios_avisa_al_cliente(): void
    {
        $quote = $this->cotizacion();

        $this->post('/cotizacion/'.$quote->public_token.'/aceptar', [
            'name' => 'Laura Méndez',
            'items' => [],
        ])->assertSessionHasErrors('items');

        $this->assertSame('Pendiente', $quote->fresh()->status);
    }

    public function test_una_cotizacion_vencida_ya_no_se_puede_aceptar(): void
    {
        $quote = $this->cotizacion(['valid_until' => now()->subDays(2)->toDateString()]);

        $this->post('/cotizacion/'.$quote->public_token.'/aceptar', [
            'name' => 'Laura Méndez',
            'items' => $quote->items->pluck('id')->all(),
        ])->assertSessionHas('flash.type', 'error');

        $this->assertSame('Pendiente', $quote->fresh()->status);
    }

    public function test_el_cliente_puede_rechazar_y_deja_su_motivo(): void
    {
        $quote = $this->cotizacion(['status' => 'Enviado']);

        $this->post('/cotizacion/'.$quote->public_token.'/rechazar', [
            'name' => 'Laura Méndez',
            'comment' => 'Se salió del presupuesto de este trimestre.',
        ])->assertSessionHas('flash.type', 'success');

        $quote->refresh();

        $this->assertSame('Rechazado', $quote->status);
        $this->assertNotNull($quote->rejected_at);
        $this->assertDatabaseHas('quote_responses', [
            'quote_id' => $quote->id,
            'type' => 'rejected',
            'body' => 'Se salió del presupuesto de este trimestre.',
        ]);
    }

    public function test_el_cliente_puede_comentar_sin_cambiar_el_estado(): void
    {
        $quote = $this->cotizacion(['status' => 'Enviado']);

        $this->post('/cotizacion/'.$quote->public_token.'/comentarios', [
            'name' => 'Laura Méndez',
            'body' => '¿El hosting incluye correo?',
        ])->assertSessionHas('flash.type', 'success');

        $this->assertSame('Enviado', $quote->fresh()->status);
        $this->assertDatabaseHas('quote_responses', [
            'quote_id' => $quote->id,
            'type' => 'comment',
            'author' => 'client',
        ]);
    }

    /**
     * Aceptar no exige datos de contacto: el comentario es opcional y, si el
     * cliente no firma, el hilo se queda con el cliente de la cotización.
     */
    public function test_aceptar_sin_nombre_ni_correo_es_suficiente(): void
    {
        $quote = $this->cotizacion();

        $this->post('/cotizacion/'.$quote->public_token.'/aceptar', [
            'items' => $quote->items->pluck('id')->all(),
            'comment' => 'Empezamos en enero.',
        ])->assertRedirect(route('quotes.public.show', $quote->public_token))
            ->assertSessionHas('flash.type', 'success');

        $this->assertSame('Aceptado', $quote->fresh()->status);

        $response = $quote->responses()->firstOrFail();

        $this->assertSame('Ferretería del Norte', $response->author_name);
        $this->assertNull($response->author_email);
        $this->assertSame('Empezamos en enero.', $response->body);
    }

    public function test_el_cliente_puede_comentar_sin_dejar_su_nombre(): void
    {
        $quote = $this->cotizacion(['status' => 'Enviado']);

        $this->post('/cotizacion/'.$quote->public_token.'/comentarios', [
            'body' => '¿El hosting incluye correo?',
        ])->assertSessionHas('flash.type', 'success');

        $response = $quote->responses()->firstOrFail();

        $this->assertSame('Ferretería del Norte', $response->author_name);
        $this->assertSame('¿El hosting incluye correo?', $response->body);
    }

    public function test_el_rechazo_tampoco_exige_nombre(): void
    {
        $quote = $this->cotizacion(['status' => 'Enviado']);

        $this->post('/cotizacion/'.$quote->public_token.'/rechazar', [
            'comment' => 'Por ahora no.',
        ])->assertSessionHas('flash.type', 'success');

        $this->assertSame('Rechazado', $quote->fresh()->status);
    }

    public function test_una_cotizacion_pagada_no_se_puede_aceptar_de_nuevo(): void
    {
        $quote = $this->cotizacion(['status' => 'Pagado']);

        $this->post('/cotizacion/'.$quote->public_token.'/aceptar', [
            'name' => 'Laura Méndez',
            'items' => $quote->items->pluck('id')->all(),
        ])->assertSessionHas('flash.type', 'error');

        $this->assertSame('Pagado', $quote->fresh()->status);
    }

    public function test_aceptar_guarda_la_hora_el_dispositivo_la_ip_y_la_firma(): void
    {
        $this->travelTo(Carbon::parse('2026-12-27 15:30:00'));

        $quote = $this->cotizacion();
        $signature = 'data:image/png;base64,'.base64_encode('firma-de-prueba');

        $this->withHeaders(['User-Agent' => 'Mozilla/5.0 (Linux; Android 14; Pixel 8) AppleWebKit/537.36'])
            ->post('/cotizacion/'.$quote->public_token.'/aceptar', [
                'name' => 'Laura Méndez',
                'items' => $quote->items->pluck('id')->all(),
                'signature' => $signature,
                'device' => [
                    'type' => 'Móvil',
                    'os' => 'Android 14',
                    'browser' => 'Chrome 131',
                    'model' => 'Pixel 8',
                    'platform' => 'Android',
                    'screen' => '412×915 @2.6x',
                    'language' => 'es-MX',
                    'timezone' => 'America/Mexico_City',
                    'campo-arbitrario' => 'se descarta',
                ],
            ])->assertRedirect(route('quotes.public.show', $quote->public_token));

        $quote->refresh();

        $this->assertTrue($quote->accepted_at->equalTo(now()));

        $response = $quote->responses()->firstOrFail();

        $this->assertSame($signature, $response->signature);
        $this->assertSame('127.0.0.1', $response->ip_address);
        $this->assertStringContainsString('Pixel 8', (string) $response->user_agent);
        $this->assertSame('Móvil', $response->device_info['type']);
        $this->assertSame('Pixel 8', $response->device_info['model']);
        $this->assertSame('America/Mexico_City', $response->device_info['timezone']);
        $this->assertArrayNotHasKey('campo-arbitrario', $response->device_info);

        // La página pública muestra la firma, pero no expone la IP ni el
        // detalle del dispositivo: eso es evidencia interna del panel.
        $this->get('/cotizacion/'.$quote->public_token)
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('signatureEnabled', true)
                ->where('quote.responses.0', function ($payload) use ($signature) {
                    $payload = $payload instanceof \Illuminate\Support\Collection
                        ? $payload->all()
                        : (array) $payload;

                    return ($payload['signature'] ?? null) === $signature
                        && ! array_key_exists('ip_address', $payload)
                        && ! array_key_exists('user_agent', $payload)
                        && ! array_key_exists('device_info', $payload);
                }));
    }

    public function test_la_firma_se_ignora_cuando_esta_desactivada_en_configuraciones(): void
    {
        SiteSetting::put(SiteSetting::QUOTE_SIGNATURE_KEY, '0');

        $quote = $this->cotizacion();

        $this->post('/cotizacion/'.$quote->public_token.'/aceptar', [
            'items' => $quote->items->pluck('id')->all(),
            'signature' => 'data:image/png;base64,'.base64_encode('firma-de-prueba'),
        ])->assertRedirect(route('quotes.public.show', $quote->public_token));

        $this->assertNull($quote->responses()->firstOrFail()->signature);

        $this->get('/cotizacion/'.$quote->public_token)
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('signatureEnabled', false));
    }

    public function test_una_firma_con_formato_invalido_se_rechaza(): void
    {
        $quote = $this->cotizacion();

        $this->post('/cotizacion/'.$quote->public_token.'/aceptar', [
            'items' => $quote->items->pluck('id')->all(),
            'signature' => 'no-es-una-imagen',
        ])->assertSessionHasErrors('signature');

        $this->assertSame('Pendiente', $quote->fresh()->status);
    }
}
