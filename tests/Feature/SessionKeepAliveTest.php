<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class SessionKeepAliveTest extends TestCase
{
    use RefreshDatabase;

    public function test_guests_are_redirected_to_login(): void
    {
        $this->get(route('session.keep-alive'))->assertRedirect(route('login'));
    }

    public function test_authenticated_users_get_a_no_content_response(): void
    {
        $user = User::factory()->create();

        $response = $this->actingAs($user)->get(route('session.keep-alive'));

        $response->assertNoContent();
        $this->assertAuthenticatedAs($user);
    }

    public function test_session_lifetime_is_extended_to_avoid_idle_expiry(): void
    {
        // Al menos 30 días (en minutos) para que la inactividad no cierre la sesión.
        $this->assertGreaterThanOrEqual(60 * 24 * 30, (int) config('session.lifetime'));
    }
}
