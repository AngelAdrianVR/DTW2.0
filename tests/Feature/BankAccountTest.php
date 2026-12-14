<?php

namespace Tests\Feature;

use App\Models\BankAccount;
use App\Models\Client;
use App\Models\Quote;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/**
 * Catálogo de cuentas bancarias: se administra desde la cotización y cada
 * cotización imprime la cuenta que se eligió.
 */
class BankAccountTest extends TestCase
{
    use RefreshDatabase;

    private function admin(): User
    {
        return User::factory()->create();
    }

    private function accountData(array $override = []): array
    {
        return array_merge([
            'bank_name' => 'BBVA México',
            'account_holder' => 'DTW Desarrollo de Tecnologías Web',
            'account_number' => '0123456789',
            'clabe' => '012180001234567895',
        ], $override);
    }

    public function test_un_invitado_no_puede_administrar_cuentas_bancarias(): void
    {
        $this->get('/bank-accounts')->assertRedirect('/login');
        $this->post('/bank-accounts', $this->accountData())->assertRedirect('/login');
    }

    public function test_crear_editar_y_eliminar_una_cuenta_bancaria(): void
    {
        $admin = $this->admin();

        $created = $this->actingAs($admin)
            ->postJson('/bank-accounts', $this->accountData())
            ->assertCreated()
            ->assertJsonPath('bank_name', 'BBVA México')
            ->json();

        $this->assertDatabaseHas('bank_accounts', [
            'id' => $created['id'],
            'clabe' => '012180001234567895',
        ]);

        $this->actingAs($admin)
            ->putJson('/bank-accounts/'.$created['id'], $this->accountData([
                'bank_name' => 'BBVA México Empresas',
            ]))
            ->assertOk()
            ->assertJsonPath('bank_name', 'BBVA México Empresas');

        $this->actingAs($admin)
            ->deleteJson('/bank-accounts/'.$created['id'])
            ->assertOk();

        $this->assertDatabaseMissing('bank_accounts', ['id' => $created['id']]);
    }

    public function test_una_cuenta_necesita_numero_o_clabe(): void
    {
        $this->actingAs($this->admin())
            ->postJson('/bank-accounts', $this->accountData([
                'account_number' => null,
                'clabe' => null,
            ]))
            ->assertStatus(422)
            ->assertJsonValidationErrors('account_number');
    }

    public function test_el_formulario_de_cotizacion_recibe_las_cuentas_bancarias(): void
    {
        $this->actingAs($this->admin())
            ->get('/quotes/create')
            ->assertInertia(fn (Assert $page) => $page
                ->component('Quote/Create')
                ->has('bankAccounts', 1)
                ->where('bankAccounts.0.bank_name', 'NU México'));
    }

    public function test_la_cotizacion_guarda_y_expone_la_cuenta_elegida(): void
    {
        $admin = $this->admin();

        $account = BankAccount::create($this->accountData());

        $client = Client::create([
            'name' => 'Ferretería del Norte',
            'status' => 'Cliente',
            'regimen_fiscal' => 'persona_moral',
        ]);

        $this->actingAs($admin)->post('/quotes', [
            'client_id' => $client->id,
            'title' => 'Sitio web',
            'description' => 'Alcances generales',
            'amount' => 15000,
            'valid_until' => '2026-12-31',
            'payment_type' => 'Pago en una sola exhibición',
            'work_days' => 20,
            'percentage_discount' => 0,
            'show_process' => false,
            'show_benefits' => false,
            'show_bank_info' => true,
            'bank_account_id' => $account->id,
            'show_tax_breakdown' => false,
            'needs_invoice' => false,
            'pricing_mode' => 'global',
            'items' => [],
        ])->assertRedirect();

        $quote = Quote::query()->latest('id')->firstOrFail();

        $this->assertSame($account->id, $quote->bank_account_id);

        $this->actingAs($admin)
            ->get(route('quotes.show', $quote))
            ->assertInertia(fn (Assert $page) => $page
                ->component('Quote/Show')
                ->where('quote.bank_account.id', $account->id)
                ->where('quote.bank_account.bank_name', 'BBVA México'));
    }
}
