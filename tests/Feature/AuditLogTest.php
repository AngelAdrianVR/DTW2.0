<?php

namespace Tests\Feature;

use App\Models\ActivityLog;
use App\Models\Client;
use App\Models\Quote;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/**
 * F1 · Bitácora: quién creó, cambió o borró datos sensibles.
 */
class AuditLogTest extends TestCase
{
    use RefreshDatabase;

    public function test_crear_un_cliente_queda_en_la_bitacora_con_el_usuario(): void
    {
        $admin = User::factory()->create();

        $this->actingAs($admin)->post('/clients', [
            'name' => 'Ferretería del Norte',
            'tax_id' => null,
            'address' => null,
            'status' => 'Cliente',
            'source' => null,
            'regimen_fiscal' => 'persona_moral',
            'contacts' => [[
                'name' => 'Ana Torres',
                'email' => 'ana@example.com',
                'phone' => '3312345678',
                'position' => 'Dueña',
            ]],
        ]);

        $log = ActivityLog::query()
            ->where('auditable_type', Client::class)
            ->where('action', ActivityLog::ACTION_CREATED)
            ->firstOrFail();

        $this->assertSame($admin->id, $log->user_id);
        $this->assertStringContainsString('Ferretería del Norte', (string) $log->description);
        $this->assertSame('Ferretería del Norte', $log->changes['name']);
        $this->assertSame('Cliente', $log->model_label);
    }

    public function test_cambiar_el_monto_de_una_cotizacion_guarda_el_antes_y_el_despues(): void
    {
        $admin = User::factory()->create();
        $quote = Quote::create([
            'title' => 'Sitio web',
            'amount' => 10000,
            'quote_code' => 'COT-TEST-0002',
            'status' => 'Pendiente',
        ]);

        $this->actingAs($admin);

        $quote->update(['amount' => 12500]);

        $log = ActivityLog::query()
            ->where('auditable_type', Quote::class)
            ->where('action', ActivityLog::ACTION_UPDATED)
            ->latest('id')
            ->firstOrFail();

        $this->assertEquals(10000, (float) $log->changes['amount']['old']);
        $this->assertEquals(12500, (float) $log->changes['amount']['new']);

        $summary = implode(' | ', $log->change_summary);

        $this->assertStringContainsString('amount:', $summary);
        $this->assertStringContainsString('12500', $summary);
    }

    public function test_borrar_un_cliente_queda_registrado(): void
    {
        $admin = User::factory()->create();
        $client = Client::create(['name' => 'Cliente a borrar', 'status' => 'Prospecto']);

        $this->actingAs($admin)->delete('/clients/'.$client->id);

        $log = ActivityLog::query()
            ->where('auditable_type', Client::class)
            ->where('action', ActivityLog::ACTION_DELETED)
            ->firstOrFail();

        $this->assertSame($client->id, (int) $log->auditable_id);
        $this->assertSame($admin->id, $log->user_id);
    }

    public function test_las_contrasenas_nunca_se_guardan_en_la_bitacora(): void
    {
        $admin = User::factory()->create();

        $this->actingAs($admin)->post('/users', [
            'name' => 'Operador Dos',
            'email' => 'operador2@example.com',
            'password' => 'super-secreta',
            'password_confirmation' => 'super-secreta',
            'role' => User::ROLE_OPERADOR,
        ]);

        $nuevo = User::where('email', 'operador2@example.com')->firstOrFail();

        $log = ActivityLog::query()
            ->where('auditable_type', User::class)
            ->where('auditable_id', $nuevo->id)
            ->where('action', ActivityLog::ACTION_CREATED)
            ->firstOrFail();

        $this->assertArrayNotHasKey('password', $log->changes);
        $this->assertArrayNotHasKey('remember_token', $log->changes);
        $this->assertStringNotContainsString('super-secreta', (string) json_encode($log->changes));
    }

    public function test_la_bitacora_se_puede_consultar_y_filtrar_desde_el_panel(): void
    {
        $admin = User::factory()->create();
        Client::create(['name' => 'Cliente registrado', 'status' => 'Cliente']);
        Quote::create(['title' => 'Cotización registrada', 'amount' => 500, 'quote_code' => 'COT-TEST-0003']);

        $response = $this->actingAs($admin)->get('/admin/audit?model=quote');

        $response->assertOk();
        $response->assertInertia(fn (Assert $page) => $page
            ->component('Admin/Audit/Index')
            ->has('logs.data', 1)
            ->where('logs.data.0.model', 'Cotización')
            ->where('logs.data.0.action', ActivityLog::ACTION_CREATED)
            ->where('filters.model', 'quote')
            ->has('options.models')
            ->has('options.actions')
        );
    }
}
