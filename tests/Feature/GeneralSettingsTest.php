<?php

namespace Tests\Feature;

use App\Models\SiteSetting;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/**
 * Configuraciones generales del back-office: por ahora, el interruptor de la
 * firma digital opcional en la aceptación de cotizaciones.
 */
class GeneralSettingsTest extends TestCase
{
    use RefreshDatabase;

    public function test_admin_puede_desactivar_y_volver_a_activar_la_firma(): void
    {
        $admin = User::factory()->create();

        $this->actingAs($admin)
            ->get('/admin/settings')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Admin/Settings/Index')
                ->where('quoteSignatureEnabled', true));

        $this->actingAs($admin)
            ->put('/admin/settings/quote-signature', ['enabled' => false])
            ->assertRedirect()
            ->assertSessionHas('flash');

        $this->assertFalse(SiteSetting::quoteSignatureEnabled());

        $this->actingAs($admin)
            ->put('/admin/settings/quote-signature', ['enabled' => true])
            ->assertRedirect();

        $this->assertTrue(SiteSetting::quoteSignatureEnabled());
    }

    public function test_un_operador_no_puede_cambiar_las_configuraciones_generales(): void
    {
        $operator = User::factory()->operator()->create();

        $this->actingAs($operator)->get('/admin/settings')->assertForbidden();
        $this->actingAs($operator)
            ->put('/admin/settings/quote-signature', ['enabled' => false])
            ->assertForbidden();

        $this->assertTrue(SiteSetting::quoteSignatureEnabled());
    }

    public function test_un_invitado_no_puede_cambiar_las_configuraciones_generales(): void
    {
        $this->put('/admin/settings/quote-signature', ['enabled' => false])
            ->assertRedirect('/login');

        $this->assertTrue(SiteSetting::quoteSignatureEnabled());
    }
}
