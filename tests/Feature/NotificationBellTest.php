<?php

namespace Tests\Feature;

use App\Models\Client;
use App\Models\Quote;
use App\Models\QuoteItem;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Campana de notificaciones del panel.
 *
 * Se vigila lo que el usuario ve: que aceptar, rechazar, comentar o abrir el
 * link deje un aviso para quien lleva la cotización, que el feed cuente los no
 * leídos, que se puedan marcar y borrar, y que nadie vea los avisos de otra
 * cuenta.
 */
class NotificationBellTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private Client $client;

    protected function setUp(): void
    {
        parent::setUp();

        $this->admin = User::factory()->create();
        $this->client = Client::create([
            'name' => 'Ferretería del Norte',
            'status' => 'Prospecto',
            'regimen_fiscal' => 'persona_moral',
        ]);
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function cotizacion(array $attributes = []): Quote
    {
        $quote = Quote::create(array_merge([
            'client_id' => $this->client->id,
            'user_id' => $this->admin->id,
            'title' => 'Sitio web',
            'amount' => 12000,
            'quote_code' => 'COT-NOTI-'.Str::upper(Str::random(6)),
            'status' => 'Enviado',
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

    public function test_aceptar_la_cotizacion_deja_un_aviso_en_la_campana(): void
    {
        $quote = $this->cotizacion();

        $this->post(route('quotes.public.accept', $quote->public_token), [
            'items' => $quote->items->pluck('id')->all(),
        ])->assertRedirect();

        $this->assertSame(1, $this->admin->notifications()->count());

        $data = $this->admin->notifications()->first()->data;

        $this->assertSame('accepted', $data['kind']);
        $this->assertSame($quote->id, $data['quote_id']);
        $this->assertSame('Ferretería del Norte', $data['client']);
        $this->assertStringContainsString($quote->quote_code, $data['message']);
        $this->assertSame(route('quotes.show', $quote->id), $data['url']);
    }

    public function test_un_comentario_del_cliente_avisa_con_el_texto(): void
    {
        $quote = $this->cotizacion();

        $this->post(route('quotes.public.comment', $quote->public_token), [
            'name' => 'Ana',
            'body' => '¿Pueden quitar el hosting del paquete?',
        ])->assertRedirect();

        $data = $this->admin->notifications()->first()->data;

        $this->assertSame('comment', $data['kind']);
        $this->assertStringContainsString('¿Pueden quitar el hosting del paquete?', $data['message']);
    }

    public function test_rechazar_avisa_con_el_motivo(): void
    {
        $quote = $this->cotizacion();

        $this->post(route('quotes.public.reject', $quote->public_token), [
            'comment' => 'Se salió del presupuesto',
        ])->assertRedirect();

        $data = $this->admin->notifications()->first()->data;

        $this->assertSame('rejected', $data['kind']);
        $this->assertStringContainsString('Se salió del presupuesto', $data['message']);
    }

    public function test_abrir_el_link_avisa_la_primera_vez(): void
    {
        $quote = $this->cotizacion();

        $this->get(route('quotes.public.show', $quote->public_token))->assertOk();

        $this->assertSame(1, $this->admin->notifications()->count());
        $this->assertSame('viewed', $this->admin->notifications()->first()->data['kind']);
    }

    public function test_una_cotizacion_ya_vista_no_vuelve_a_avisar(): void
    {
        // Alguien la abrió antes (otra sesión, otro día): no debe sonar de nuevo.
        $quote = $this->cotizacion(['viewed_at' => now()->subDay(), 'views_count' => 4]);

        $this->get(route('quotes.public.show', $quote->public_token))->assertOk();

        $this->assertSame(0, $this->admin->notifications()->count());
    }

    public function test_el_aviso_llega_al_dueno_y_a_los_administradores(): void
    {
        $owner = User::factory()->operator()->create();
        $quote = $this->cotizacion(['user_id' => $owner->id]);

        $this->post(route('quotes.public.comment', $quote->public_token), [
            'body' => 'Una duda sobre el alcance',
        ])->assertRedirect();

        $this->assertSame(1, $owner->notifications()->count());
        $this->assertSame(1, $this->admin->notifications()->count());
    }

    public function test_el_feed_lista_los_avisos_y_cuenta_los_sin_leer(): void
    {
        $quote = $this->cotizacion();

        $this->get(route('quotes.public.show', $quote->public_token))->assertOk();

        // Un respiro para que el comentario sea más reciente que la vista: el
        // feed ordena por fecha y aquí se revisa el orden.
        $this->travel(5)->seconds();

        $this->post(route('quotes.public.comment', $quote->public_token), [
            'body' => '¿Incluye mantenimiento?',
        ])->assertRedirect();

        $this->actingAs($this->admin)
            ->get(route('notifications.feed'))
            ->assertOk()
            ->assertJsonPath('unread', 2)
            ->assertJsonPath('items.0.kind', 'comment')
            ->assertJsonPath('items.0.read', false)
            ->assertJsonCount(2, 'items');
    }

    public function test_se_puede_marcar_un_aviso_como_leido(): void
    {
        $quote = $this->cotizacion();
        $this->get(route('quotes.public.show', $quote->public_token))->assertOk();

        $notification = $this->admin->notifications()->first();

        $this->actingAs($this->admin)
            ->patch(route('notifications.read', $notification->id))
            ->assertOk()
            ->assertJsonPath('unread', 0);

        $this->assertNotNull($notification->fresh()->read_at);
    }

    public function test_se_pueden_marcar_todas_como_leidas(): void
    {
        $quote = $this->cotizacion();
        $this->get(route('quotes.public.show', $quote->public_token))->assertOk();
        $this->post(route('quotes.public.comment', $quote->public_token), ['body' => 'Hola'])->assertRedirect();

        $this->actingAs($this->admin)
            ->post(route('notifications.read-all'))
            ->assertOk()
            ->assertJsonPath('unread', 0);

        $this->assertSame(0, $this->admin->unreadNotifications()->count());
    }

    public function test_se_puede_borrar_un_aviso_y_vaciar_todos(): void
    {
        $quote = $this->cotizacion();
        $this->get(route('quotes.public.show', $quote->public_token))->assertOk();
        $this->post(route('quotes.public.comment', $quote->public_token), ['body' => 'Hola'])->assertRedirect();

        $this->assertSame(2, $this->admin->notifications()->count());

        $first = $this->admin->notifications()->first();

        $this->actingAs($this->admin)
            ->delete(route('notifications.destroy', $first->id))
            ->assertOk();

        $this->assertSame(1, $this->admin->notifications()->count());

        $this->actingAs($this->admin)
            ->delete(route('notifications.clear'))
            ->assertOk()
            ->assertJsonPath('unread', 0);

        $this->assertSame(0, $this->admin->notifications()->count());
    }

    public function test_nadie_puede_tocar_los_avisos_de_otra_cuenta(): void
    {
        $quote = $this->cotizacion();
        $this->get(route('quotes.public.show', $quote->public_token))->assertOk();

        $otro = User::factory()->operator()->create();
        $notification = $this->admin->notifications()->first();

        $this->actingAs($otro)
            ->patch(route('notifications.read', $notification->id))
            ->assertNotFound();

        $this->actingAs($otro)
            ->delete(route('notifications.destroy', $notification->id))
            ->assertNotFound();

        $this->assertNull($notification->fresh()->read_at);
    }

    public function test_el_invitado_no_entra_a_la_campana(): void
    {
        $this->get(route('notifications.feed'))->assertRedirect(route('login'));
    }
}
