<?php

namespace Tests\Feature;

use App\Mail\HostingRenewalsDigest;
use App\Models\Client;
use App\Models\HostingClient;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/**
 * F2-3 · Aviso diario de renovaciones de hosting.
 *
 * Lo que se vigila: que avise de lo vencido y de lo que vence en la ventana,
 * que no avise de lo que no se cobra (externos, suspendidos, cancelados), que
 * `--dry-run` no mande correo y que el contador del dashboard coincida con lo
 * que reporta el comando.
 */
class HostingRenewalsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config(['ops.email' => 'ops@dtw.test']);
    }

    private function cliente(string $nombre): Client
    {
        return Client::create([
            'name' => $nombre,
            'status' => 'Cliente',
            'regimen_fiscal' => 'persona_moral',
        ]);
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function hosting(Client $client, array $overrides = []): HostingClient
    {
        return HostingClient::create(array_merge([
            'client_id' => $client->id,
            'hosting_type' => 'Interno',
            'service_provider' => 'Hostinger',
            'start_date' => now()->subYear()->toDateString(),
            'next_payment_date' => now()->addDays(3)->toDateString(),
            'payment_amount' => 1200,
            'billing_cycle' => 'Mensual',
            'status' => 'Activo',
        ], $overrides));
    }

    public function test_avisa_de_un_hosting_vencido_y_uno_por_vencer(): void
    {
        Mail::fake();

        $this->hosting($this->cliente('Ferretería del Norte'), [
            'next_payment_date' => now()->subDays(3)->toDateString(),
        ]);
        $this->hosting($this->cliente('Panadería La Espiga'), [
            'next_payment_date' => now()->addDays(2)->toDateString(),
        ]);
        $this->hosting($this->cliente('Farmacia Central'), [
            'next_payment_date' => now()->addDays(40)->toDateString(),
        ]);

        $this->artisan('hosting:renewals')
            ->expectsOutputToContain('1 vencido(s) y 1 por vencer')
            ->assertExitCode(0);

        Mail::assertQueued(HostingRenewalsDigest::class, function (HostingRenewalsDigest $mail): bool {
            return count($mail->overdue) === 1
                && count($mail->upcoming) === 1
                && $mail->overdue[0]['client'] === 'Ferretería del Norte'
                && $mail->overdue[0]['days'] === 3
                && $mail->hasTo('ops@dtw.test');
        });
    }

    public function test_no_manda_correo_cuando_no_hay_nada_que_avisar(): void
    {
        Mail::fake();

        $this->hosting($this->cliente('Farmacia Central'), [
            'next_payment_date' => now()->addDays(40)->toDateString(),
        ]);

        $this->artisan('hosting:renewals')
            ->expectsOutputToContain('no se envía correo')
            ->assertExitCode(0);

        Mail::assertNothingQueued();
    }

    public function test_ignora_hostings_externos_suspendidos_o_cancelados(): void
    {
        Mail::fake();

        $vencido = now()->subDays(10)->toDateString();

        $this->hosting($this->cliente('Cliente externo'), [
            'hosting_type' => 'Externo',
            'next_payment_date' => $vencido,
        ]);
        $this->hosting($this->cliente('Cliente suspendido'), [
            'status' => 'Suspendido',
            'next_payment_date' => $vencido,
        ]);
        $this->hosting($this->cliente('Cliente cancelado'), [
            'status' => 'Cancelado',
            'next_payment_date' => $vencido,
        ]);

        $this->artisan('hosting:renewals')
            ->expectsOutputToContain('0 vencido(s) y 0 por vencer')
            ->assertExitCode(0);

        Mail::assertNothingQueued();
    }

    public function test_dry_run_lista_sin_enviar_correo(): void
    {
        Mail::fake();

        $this->hosting($this->cliente('Ferretería del Norte'), [
            'next_payment_date' => now()->subDay()->toDateString(),
        ]);

        $this->artisan('hosting:renewals', ['--dry-run' => true])
            ->expectsOutputToContain('Dry-run: no se envía correo')
            ->assertExitCode(0);

        Mail::assertNothingQueued();
    }

    public function test_la_ventana_de_dias_se_puede_ajustar(): void
    {
        Mail::fake();

        $this->hosting($this->cliente('Panadería La Espiga'), [
            'next_payment_date' => now()->addDays(20)->toDateString(),
        ]);

        // Fuera de la ventana por defecto de 7 días.
        $this->artisan('hosting:renewals', ['--days' => 7])->assertExitCode(0);
        Mail::assertNothingQueued();

        // Con una ventana de 30 días sí entra en el aviso.
        $this->artisan('hosting:renewals', ['--days' => 30])->assertExitCode(0);
        Mail::assertQueued(HostingRenewalsDigest::class, function (HostingRenewalsDigest $mail): bool {
            return count($mail->upcoming) === 1 && $mail->days === 30;
        });
    }

    public function test_la_ventana_por_defecto_sale_de_la_configuracion(): void
    {
        Mail::fake();

        // Con la ventana por defecto (7) este hosting todavía no entra; con 10 sí.
        config(['ops.hosting_renewals_days' => 10]);

        $this->hosting($this->cliente('Panadería La Espiga'), [
            'next_payment_date' => now()->addDays(9)->toDateString(),
        ]);

        $this->artisan('hosting:renewals')->assertExitCode(0);

        Mail::assertQueued(HostingRenewalsDigest::class, function (HostingRenewalsDigest $mail): bool {
            return count($mail->upcoming) === 1 && $mail->days === 10;
        });
    }

    public function test_el_correo_se_renderiza_con_el_detalle(): void
    {
        $html = (new HostingRenewalsDigest(
            overdue: [[
                'id' => 1,
                'client' => 'Ferretería del Norte',
                'service_provider' => 'Hostinger',
                'date' => '01/11/2026',
                'days' => 3,
                'status_label' => 'Vencido hace 3 día(s)',
                'amount' => 1200.0,
            ]],
            upcoming: [],
            days: 7,
        ))->render();

        $this->assertStringContainsString('Ferretería del Norte', $html);
        $this->assertStringContainsString('Hostinger', $html);
        $this->assertStringContainsString('Vencido hace 3 día(s)', $html);
        $this->assertStringContainsString('1,200.00', $html);
        $this->assertStringContainsString('Vencidos', $html);
    }

    public function test_el_dashboard_muestra_los_contadores_de_renovaciones(): void
    {
        // El dashboard de DTW usa funciones de fecha de MySQL (MONTH, YEAR),
        // así que sólo se puede recorrer en la corrida contra MySQL.
        if (DB::connection()->getDriverName() !== 'mysql') {
            $this->markTestSkipped('El dashboard usa MONTH(), que sólo existe en MySQL.');
        }

        $user = User::factory()->create();

        $this->hosting($this->cliente('Ferretería del Norte'), [
            'next_payment_date' => now()->subDays(2)->toDateString(),
        ]);
        $this->hosting($this->cliente('Panadería La Espiga'), [
            'next_payment_date' => now()->addDays(2)->toDateString(),
        ]);
        $this->hosting($this->cliente('Farmacia Central'), [
            'next_payment_date' => now()->addDays(45)->toDateString(),
        ]);

        $this->actingAs($user)->get('/dashboard')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('kpis.hostings.renewals.overdue', 1)
                ->where('kpis.hostings.renewals.due_soon', 1)
                ->where('kpis.hostings.renewals.days', 7));
    }
}
