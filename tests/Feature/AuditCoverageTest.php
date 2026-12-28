<?php

namespace Tests\Feature;

use App\Models\ActivityLog;
use App\Models\Client;
use App\Models\Event;
use App\Models\EventRegistration;
use App\Models\HostingClient;
use App\Models\HostingPayment;
use App\Models\tpspInventoryMovement;
use App\Models\tpspProduct;
use App\Models\User;
use App\Models\WebContent;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/**
 * F2-8 · La bitácora también cubre hostings, inventario y contenido público.
 *
 * Lo que se vigila: que el alta y la edición de esas áreas queden registradas
 * con usuario y detalle, que las credenciales de hosting nunca se guarden y
 * que el panel de auditoría pueda filtrarlas.
 */
class AuditCoverageTest extends TestCase
{
    use RefreshDatabase;

    private function admin(): User
    {
        return User::factory()->create();
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function hosting(array $overrides = []): HostingClient
    {
        $client = Client::create([
            'name' => 'Ferretería del Norte',
            'status' => 'Cliente',
            'regimen_fiscal' => 'persona_moral',
        ]);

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

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function evento(array $overrides = []): Event
    {
        return Event::create(array_merge([
            'slug' => 'reto-abierto',
            'spanish_title' => 'Reto de automatización 2026',
            'custom_field_label_es' => '¿Qué problema resuelve tu negocio?',
            'registration_starts_at' => now()->subDay(),
            'registration_ends_at' => now()->addMonth(),
            'is_published' => true,
        ], $overrides));
    }

    private function ultimoLog(string $tipo, ?string $accion = null): ActivityLog
    {
        return ActivityLog::query()
            ->where('auditable_type', $tipo)
            ->when($accion, fn ($query) => $query->where('action', $accion))
            ->latest('id')
            ->firstOrFail();
    }

    public function test_crear_un_hosting_queda_en_la_bitacora_sin_guardar_las_credenciales(): void
    {
        $admin = $this->admin();
        $this->actingAs($admin);

        $this->hosting([
            'support_credentials' => [['user' => 'dtw-root', 'password' => 'super-secreta-123']],
        ]);

        $log = $this->ultimoLog(HostingClient::class, ActivityLog::ACTION_CREATED);

        $this->assertSame($admin->id, $log->user_id);
        $this->assertSame('Hosting', $log->model_label);
        $this->assertStringContainsString('Hostinger', (string) $log->description);
        $this->assertArrayNotHasKey('support_credentials', $log->changes);
        $this->assertArrayNotHasKey('support_password', $log->changes);
        $this->assertStringNotContainsString('super-secreta-123', (string) json_encode($log->changes));
    }

    public function test_cambiar_el_proximo_pago_guarda_el_antes_y_el_despues(): void
    {
        $this->actingAs($this->admin());

        $hosting = $this->hosting();
        $hosting->update(['payment_amount' => 1500]);

        $log = $this->ultimoLog(HostingClient::class, ActivityLog::ACTION_UPDATED);

        $this->assertEqualsWithDelta(1200.0, (float) $log->changes['payment_amount']['old'], 0.001);
        $this->assertEqualsWithDelta(1500.0, (float) $log->changes['payment_amount']['new'], 0.001);
    }

    public function test_registrar_un_pago_de_hosting_deja_el_monto_en_el_detalle(): void
    {
        $this->actingAs($this->admin());

        $hosting = $this->hosting();

        HostingPayment::create([
            'hosting_client_id' => $hosting->id,
            'amount' => 1200,
            'payment_date' => now()->toDateString(),
        ]);

        $log = $this->ultimoLog(HostingPayment::class, ActivityLog::ACTION_CREATED);

        $this->assertSame('Pago de hosting', $log->model_label);
        $this->assertStringContainsString('$1,200.00', (string) $log->description);
        $this->assertEqualsWithDelta(1200.0, (float) $log->changes['amount'], 0.001);
    }

    public function test_mover_inventario_queda_en_la_bitacora_con_tipo_y_cantidad(): void
    {
        $this->actingAs($this->admin());

        $producto = tpspProduct::create([
            'name' => 'Bálsamo Pedico',
            'category' => 'Material',
            'unit_of_measure' => 'Pieza',
            'stock' => 10,
        ]);

        tpspInventoryMovement::create([
            'product_id' => $producto->id,
            'quantity' => -3,
            'type' => 'Venta',
            'reference_type' => tpspProduct::class,
            'reference_id' => $producto->id,
        ]);

        $log = $this->ultimoLog(tpspInventoryMovement::class, ActivityLog::ACTION_CREATED);

        $this->assertSame('Inventario', $log->model_label);
        $this->assertStringContainsString('Venta ×-3', (string) $log->description);
        $this->assertSame(-3, (int) $log->changes['quantity']);
    }

    public function test_publicar_un_evento_queda_en_la_bitacora(): void
    {
        $this->actingAs($this->admin());

        $evento = $this->evento(['is_published' => false]);
        $evento->update(['is_published' => true]);

        $log = $this->ultimoLog(Event::class, ActivityLog::ACTION_UPDATED);

        $this->assertSame('Evento', $log->model_label);
        $this->assertStringContainsString('Reto de automatización 2026', (string) $log->description);
        $this->assertFalse((bool) $log->changes['is_published']['old']);
        $this->assertTrue((bool) $log->changes['is_published']['new']);
    }

    public function test_un_registro_al_evento_desde_el_sitio_queda_sin_usuario(): void
    {
        Mail::fake();

        $evento = $this->evento();

        $this->post('/eventos/'.$evento->slug.'/registro', [
            'name' => 'Ana Torres',
            'business_name' => 'Ferretería del Norte',
            'phone' => '3312345678',
            'custom_answer' => 'Automatizar el inventario',
        ])->assertSessionHasNoErrors();

        $log = $this->ultimoLog(EventRegistration::class, ActivityLog::ACTION_CREATED);

        $this->assertNull($log->user_id);
        $this->assertSame('Registro a evento', $log->model_label);
        $this->assertStringContainsString('Ana Torres', (string) $log->description);
        $this->assertSame('Ana Torres', $log->changes['name']);
        // La fila de la bitácora ya guarda IP y user-agent: no se duplican.
        $this->assertArrayNotHasKey('ip_address', $log->changes);
        $this->assertArrayNotHasKey('user_agent', $log->changes);
    }

    public function test_editar_el_contenido_del_sitio_queda_en_la_bitacora(): void
    {
        $this->actingAs($this->admin());

        WebContent::create([
            'type' => 'portfolio',
            'spanish_title' => 'Sistema de inventario',
            'english_title' => 'Inventory system',
        ]);

        $log = $this->ultimoLog(WebContent::class, ActivityLog::ACTION_CREATED);

        $this->assertSame('Contenido web', $log->model_label);
        $this->assertStringContainsString('Sistema de inventario', (string) $log->description);
    }

    public function test_cambiar_solo_las_credenciales_deja_constancia_sin_el_valor(): void
    {
        $this->actingAs($this->admin());

        $hosting = $this->hosting();
        ActivityLog::query()->delete();

        $hosting->update([
            'support_credentials' => [['user' => 'dtw-root', 'password' => 'nueva-clave-456']],
        ]);

        $log = ActivityLog::query()
            ->where('auditable_type', HostingClient::class)
            ->firstOrFail();

        $this->assertSame(ActivityLog::ACTION_UPDATED, $log->action);
        $this->assertArrayHasKey('support_credentials', $log->changes);
        $this->assertSame('••••', $log->changes['support_credentials']['new']);
        $this->assertStringNotContainsString('nueva-clave-456', (string) json_encode($log->changes));
    }

    public function test_entrar_al_sistema_no_escribe_en_la_bitacora(): void
    {
        $user = User::factory()->create(['password' => bcrypt('password')]);
        ActivityLog::query()->delete();

        $this->post('/login', ['email' => $user->email, 'password' => 'password']);

        $this->assertAuthenticatedAs($user);
        // `last_login_at` se ignora: iniciar sesión no es un cambio auditable.
        $this->assertSame(0, ActivityLog::query()->count());
    }

    public function test_el_panel_de_auditoria_filtra_por_los_modulos_nuevos(): void
    {
        $this->actingAs($this->admin());

        $this->hosting();
        Client::create(['name' => 'Cliente sin hosting', 'status' => 'Cliente']);

        $response = $this->get('/admin/audit?model=hosting');

        $response->assertOk();
        $response->assertInertia(fn (Assert $page) => $page
            ->component('Admin/Audit/Index')
            ->has('logs.data', 1)
            ->where('logs.data.0.model', 'Hosting')
            ->where('logs.data.0.model_key', 'hosting')
            ->where('options.models.hosting', 'Hostings')
            ->where('options.models.hosting_payment', 'Pagos de hosting')
            ->where('options.models.inventory', 'Inventario')
            ->where('options.models.event_registration', 'Registros a eventos')
            ->where('options.models.web_content', 'Contenido web')
        );
    }
}
