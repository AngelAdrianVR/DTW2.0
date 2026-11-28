<?php

namespace Tests\Feature;

use App\Models\Client;
use App\Models\ClientPayment;
use App\Models\Quote;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * F1 · Control de acceso: registro cerrado, roles y permisos.
 */
class AccessControlTest extends TestCase
{
    use RefreshDatabase;

    public function test_el_registro_publico_esta_cerrado(): void
    {
        $this->get('/register')->assertNotFound();

        $this->post('/register', [
            'name' => 'Intruso',
            'email' => 'intruso@example.com',
            'password' => 'password',
            'password_confirmation' => 'password',
        ])->assertNotFound();

        $this->assertDatabaseCount('users', 0);
    }

    public function test_un_invitado_no_entra_a_la_gestion_de_usuarios(): void
    {
        $this->get('/users')->assertRedirect('/login');
    }

    public function test_un_operador_no_puede_gestionar_usuarios(): void
    {
        $operator = User::factory()->operator()->create();

        $this->actingAs($operator)->get('/users')->assertForbidden();
        $this->actingAs($operator)->get('/users/create')->assertForbidden();
        $this->actingAs($operator)->post('/users', [
            'name' => 'Cuenta nueva',
            'email' => 'nueva@example.com',
            'password' => 'password',
            'password_confirmation' => 'password',
            'role' => User::ROLE_ADMIN,
        ])->assertForbidden();

        $this->assertDatabaseMissing('users', ['email' => 'nueva@example.com']);
    }

    public function test_un_operador_no_entra_al_back_office_del_sitio_publico(): void
    {
        $operator = User::factory()->operator()->create();

        $this->actingAs($operator)->get('/admin/web-contents')->assertForbidden();
        $this->actingAs($operator)->get('/admin/events')->assertForbidden();
        $this->actingAs($operator)->get('/admin/visits')->assertForbidden();
        $this->actingAs($operator)->get('/admin/audit')->assertForbidden();
        $this->actingAs($operator)->put('/admin/splash-theme', ['theme' => 'day-of-the-dead'])->assertForbidden();
    }

    public function test_un_operador_puede_hacer_el_trabajo_del_dia_a_dia(): void
    {
        $operator = User::factory()->operator()->create();

        $this->actingAs($operator)->get('/clients')->assertOk();
        $this->actingAs($operator)->get('/quotes')->assertOk();

        $this->actingAs($operator)->post('/clients', [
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
        ])->assertRedirect(route('clients.index'));

        $this->assertDatabaseHas('clients', ['name' => 'Ferretería del Norte']);
    }

    public function test_un_operador_no_borra_clientes_cotizaciones_ni_pagos(): void
    {
        $operator = User::factory()->operator()->create();
        $client = Client::create(['name' => 'Cliente con historial', 'status' => 'Cliente']);
        $quote = Quote::create([
            'client_id' => $client->id,
            'title' => 'Sitio web',
            'amount' => 10000,
            'quote_code' => 'COT-TEST-0001',
        ]);
        $payment = ClientPayment::create([
            'client_id' => $client->id,
            'quote_id' => $quote->id,
            'amount' => 1000,
            'payment_date' => now()->toDateString(),
        ]);

        $this->actingAs($operator)->delete('/clients/'.$client->id)->assertForbidden();
        $this->actingAs($operator)->delete('/quotes/'.$quote->id)->assertForbidden();
        $this->actingAs($operator)->delete('/client-payments/'.$payment->id)->assertForbidden();

        $this->assertDatabaseHas('clients', ['id' => $client->id]);
        $this->assertDatabaseHas('quotes', ['id' => $quote->id]);
        $this->assertDatabaseHas('client_payments', ['id' => $payment->id]);
    }

    public function test_un_administrador_si_puede_borrar(): void
    {
        $admin = User::factory()->create();
        $client = Client::create(['name' => 'Cliente temporal', 'status' => 'Prospecto']);

        $this->actingAs($admin)
            ->delete('/clients/'.$client->id)
            ->assertRedirect(route('clients.index'));

        $this->assertDatabaseMissing('clients', ['id' => $client->id]);
    }

    public function test_un_administrador_crea_operadores_y_administradores(): void
    {
        $admin = User::factory()->create();

        $this->actingAs($admin)->post('/users', [
            'name' => 'Operador Uno',
            'email' => 'operador@example.com',
            'password' => 'password',
            'password_confirmation' => 'password',
            'role' => User::ROLE_OPERADOR,
        ])->assertRedirect(route('users.index'));

        $this->assertDatabaseHas('users', [
            'email' => 'operador@example.com',
            'role' => User::ROLE_OPERADOR,
        ]);
    }

    public function test_el_rol_es_obligatorio_al_crear_una_cuenta(): void
    {
        $admin = User::factory()->create();

        $this->actingAs($admin)->post('/users', [
            'name' => 'Sin rol',
            'email' => 'sinrol@example.com',
            'password' => 'password',
            'password_confirmation' => 'password',
        ])->assertSessionHasErrors('role');

        $this->assertDatabaseMissing('users', ['email' => 'sinrol@example.com']);
    }

    public function test_el_ultimo_administrador_no_puede_quedarse_sin_rol_ni_borrarse(): void
    {
        $admin = User::factory()->create();

        $this->actingAs($admin)->put('/users/'.$admin->id, [
            'name' => $admin->name,
            'email' => $admin->email,
            'role' => User::ROLE_OPERADOR,
        ])->assertSessionHasErrors('role');

        $this->assertSame(User::ROLE_ADMIN, $admin->fresh()->role);

        $this->actingAs($admin)
            ->delete('/users/'.$admin->id)
            ->assertSessionHas('error');

        $this->assertDatabaseHas('users', ['id' => $admin->id]);
    }
}
