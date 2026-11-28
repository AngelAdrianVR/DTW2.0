<?php

namespace Tests\Feature;

use App\Mail\QuoteFollowUpDigest;
use App\Models\Client;
use App\Models\Quote;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * F2-4 · Seguimiento de cotizaciones enviadas.
 *
 * Lo que se vigila: que avise de las que ya pasaron `valid_until` y de las que
 * llevan demasiado tiempo en estado `Enviado`, que no las cuente dos veces, que
 * ignore lo que ya se cerró y que `--dry-run` no mande correo.
 */
class QuoteFollowUpTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config(['ops.email' => 'ops@dtw.test']);
    }

    private function cliente(string $nombre = 'Ferretería del Norte'): Client
    {
        return Client::create([
            'name' => $nombre,
            'status' => 'Prospecto',
            'regimen_fiscal' => 'persona_moral',
        ]);
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function cotizacion(Client $client, array $overrides = []): Quote
    {
        return Quote::create(array_merge([
            'client_id' => $client->id,
            'quote_code' => 'COT-'.Str::upper(Str::random(8)),
            'title' => 'Sitio web',
            'amount' => 12000,
            'status' => 'Enviado',
            'valid_until' => now()->addDays(30)->toDateString(),
            'sent_at' => now()->subDays(2),
        ], $overrides));
    }

    public function test_avisa_de_una_cotizacion_vencida(): void
    {
        Mail::fake();

        $this->cotizacion($this->cliente('Ferretería del Norte'), [
            'valid_until' => now()->subDays(4)->toDateString(),
            'sent_at' => now()->subDays(10),
        ]);

        $this->artisan('quotes:follow-up')
            ->expectsOutputToContain('1 cotización(es) enviadas ya vencieron')
            ->assertExitCode(0);

        Mail::assertQueued(QuoteFollowUpDigest::class, function (QuoteFollowUpDigest $mail): bool {
            return count($mail->expired) === 1
                && count($mail->stale) === 0
                && $mail->expired[0]['client'] === 'Ferretería del Norte'
                && $mail->expired[0]['days_expired'] === 4
                && $mail->hasTo('ops@dtw.test');
        });
    }

    public function test_avisa_de_una_cotizacion_sin_seguimiento(): void
    {
        Mail::fake();

        $this->cotizacion($this->cliente('Panadería La Espiga'), [
            'valid_until' => now()->addDays(60)->toDateString(),
            'sent_at' => now()->subDays(30),
        ]);

        $this->artisan('quotes:follow-up')
            ->expectsOutputToContain('1 llevan más de 15 día(s) sin movimiento')
            ->assertExitCode(0);

        Mail::assertQueued(QuoteFollowUpDigest::class, function (QuoteFollowUpDigest $mail): bool {
            return count($mail->expired) === 0
                && count($mail->stale) === 1
                && $mail->stale[0]['days_since_sent'] === 30;
        });
    }

    public function test_no_duplica_la_que_esta_vencida_y_abandonada(): void
    {
        Mail::fake();

        $this->cotizacion($this->cliente('Farmacia Central'), [
            'valid_until' => now()->subDay()->toDateString(),
            'sent_at' => now()->subDays(40),
        ]);

        $this->artisan('quotes:follow-up')->assertExitCode(0);

        Mail::assertQueued(QuoteFollowUpDigest::class, function (QuoteFollowUpDigest $mail): bool {
            return count($mail->expired) === 1 && count($mail->stale) === 0;
        });
    }

    public function test_no_avisa_de_cotizaciones_que_ya_se_cerraron(): void
    {
        Mail::fake();

        $client = $this->cliente();
        $viejo = ['sent_at' => now()->subDays(40), 'valid_until' => now()->subDays(20)->toDateString()];

        $this->cotizacion($client, $viejo + ['status' => 'Aceptado']);
        $this->cotizacion($client, $viejo + ['status' => 'Pagado']);
        $this->cotizacion($client, $viejo + ['status' => 'Rechazado']);
        $this->cotizacion($client, $viejo + ['status' => 'Pendiente']);

        $this->artisan('quotes:follow-up')
            ->expectsOutputToContain('no se envía correo')
            ->assertExitCode(0);

        Mail::assertNothingQueued();
    }

    public function test_dry_run_lista_sin_enviar_correo(): void
    {
        Mail::fake();

        $this->cotizacion($this->cliente(), [
            'valid_until' => now()->subDays(2)->toDateString(),
        ]);

        $this->artisan('quotes:follow-up', ['--dry-run' => true])
            ->expectsOutputToContain('Dry-run: no se envía correo')
            ->assertExitCode(0);

        Mail::assertNothingQueued();
    }

    public function test_la_ventana_de_dias_se_puede_ajustar(): void
    {
        Mail::fake();

        $this->cotizacion($this->cliente('Panadería La Espiga'), [
            'valid_until' => now()->addDays(90)->toDateString(),
            'sent_at' => now()->subDays(20),
        ]);

        // 20 días quedan dentro de la ventana de 30: todavía no es abandono.
        $this->artisan('quotes:follow-up', ['--days' => 30])->assertExitCode(0);
        Mail::assertNothingQueued();

        // Con 10 días de ventana sí se reporta.
        $this->artisan('quotes:follow-up', ['--days' => 10])->assertExitCode(0);
        Mail::assertQueued(QuoteFollowUpDigest::class, function (QuoteFollowUpDigest $mail): bool {
            return count($mail->stale) === 1 && $mail->days === 10;
        });
    }

    public function test_la_ventana_por_defecto_sale_de_la_configuracion(): void
    {
        Mail::fake();

        $this->cotizacion($this->cliente('Panadería La Espiga'), [
            'valid_until' => now()->addDays(90)->toDateString(),
            'sent_at' => now()->subDays(20),
        ]);

        // Con 25 días de ventana, 20 días de espera todavía no es abandono.
        config(['ops.quote_follow_up_days' => 25]);
        $this->artisan('quotes:follow-up')->assertExitCode(0);
        Mail::assertNothingQueued();

        // Al apretar la ventana a 10 días, la misma cotización sí se reporta.
        config(['ops.quote_follow_up_days' => 10]);
        $this->artisan('quotes:follow-up')->assertExitCode(0);

        Mail::assertQueued(QuoteFollowUpDigest::class, function (QuoteFollowUpDigest $mail): bool {
            return count($mail->stale) === 1 && $mail->days === 10;
        });
    }

    public function test_el_correo_se_renderiza_con_el_detalle(): void
    {
        $html = (new QuoteFollowUpDigest(
            expired: [[
                'id' => 1,
                'code' => 'COT-ABC123',
                'title' => 'Tienda en línea',
                'client' => 'Ferretería del Norte',
                'owner' => 'Ana Operadora',
                'amount' => 12000.0,
                'sent_at' => '01/11/2026',
                'valid_until' => '10/11/2026',
                'days_since_sent' => 20,
                'days_expired' => 4,
                'reason_label' => 'Vencida hace 4 día(s)',
            ]],
            stale: [],
            days: 15,
        ))->render();

        $this->assertStringContainsString('COT-ABC123', $html);
        $this->assertStringContainsString('Ferretería del Norte', $html);
        $this->assertStringContainsString('Tienda en línea', $html);
        $this->assertStringContainsString('Ana Operadora', $html);
        $this->assertStringContainsString('12,000.00', $html);
        $this->assertStringContainsString('Ya vencieron', $html);
    }
}
