<?php

namespace Tests\Feature;

use App\Models\SiteSetting;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/**
 * Portada de carga inicial de la raíz (`/`): el tema se elige desde el
 * back-office y se guarda en `site_settings`.
 */
class SplashThemeTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_splash_uses_the_default_theme_by_default(): void
    {
        $this->get('/')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('LandingPage/Splash')
                ->where('theme', 'default')
            );
    }

    public function test_the_admin_can_switch_to_buen_fin_and_back_to_the_default_theme(): void
    {
        $admin = User::factory()->create();

        $this->actingAs($admin)
            ->put('/admin/splash-theme', ['theme' => 'buen-fin'])
            ->assertRedirect()
            ->assertSessionHas('success');

        $this->assertSame('buen-fin', SiteSetting::splashTheme());

        $this->get('/')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('theme', 'buen-fin'));

        // La portada normal sigue disponible para cuando no hay festividad.
        $this->actingAs($admin)
            ->put('/admin/splash-theme', ['theme' => 'default'])
            ->assertRedirect();

        $this->assertSame('default', SiteSetting::splashTheme());
    }

    public function test_the_admin_can_activate_the_new_year_splash(): void
    {
        $admin = User::factory()->create();

        $this->actingAs($admin)
            ->put('/admin/splash-theme', ['theme' => 'new-year'])
            ->assertRedirect()
            ->assertSessionHas('success');

        $this->assertSame('new-year', SiteSetting::splashTheme());

        $this->get('/')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('theme', 'new-year'));
    }

    public function test_the_admin_panel_exposes_the_available_splash_themes(): void
    {
        $this->actingAs(User::factory()->create())
            ->get('/admin/web-contents')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('WebContent/Index')
                ->where('splashTheme', 'default')
                ->has('splashThemes', 8)
                ->where('splashThemes.0.value', 'default')
                ->where('splashThemes.1.value', 'halloween')
                ->where('splashThemes.2.value', 'day-of-the-dead')
                ->where('splashThemes.3.value', 'buen-fin')
                ->where('splashThemes.4.value', 'christmas')
                ->where('splashThemes.5.value', 'new-year')
                ->where('splashThemes.6.value', 'reyes-magos')
                ->where('splashThemes.7.value', 'san-valentin')
            );
    }

    public function test_the_admin_can_activate_the_three_kings_splash(): void
    {
        $admin = User::factory()->create();

        $this->actingAs($admin)
            ->put('/admin/splash-theme', ['theme' => 'reyes-magos'])
            ->assertRedirect()
            ->assertSessionHas('success');

        $this->assertSame('reyes-magos', SiteSetting::splashTheme());

        $this->get('/')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('theme', 'reyes-magos'));
    }

    public function test_the_admin_can_activate_the_valentines_splash(): void
    {
        $admin = User::factory()->create();

        $this->actingAs($admin)
            ->put('/admin/splash-theme', ['theme' => 'san-valentin'])
            ->assertRedirect()
            ->assertSessionHas('success');

        $this->assertSame('san-valentin', SiteSetting::splashTheme());

        $this->get('/')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('theme', 'san-valentin'));
    }

    public function test_the_admin_can_activate_the_christmas_splash(): void
    {
        $admin = User::factory()->create();

        $this->actingAs($admin)
            ->put('/admin/splash-theme', ['theme' => 'christmas'])
            ->assertRedirect()
            ->assertSessionHas('success');

        $this->assertSame('christmas', SiteSetting::splashTheme());

        $this->get('/')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('theme', 'christmas'));
    }

    public function test_an_unknown_splash_theme_is_rejected(): void
    {
        $this->actingAs(User::factory()->create())
            ->put('/admin/splash-theme', ['theme' => 'not-a-theme'])
            ->assertSessionHasErrors('theme');

        $this->assertNull(SiteSetting::get('splash_theme'));
    }

    public function test_guests_cannot_change_the_splash_theme(): void
    {
        $this->put('/admin/splash-theme', ['theme' => 'buen-fin'])
            ->assertRedirect('/login');

        $this->assertNull(SiteSetting::get('splash_theme'));
    }
}
