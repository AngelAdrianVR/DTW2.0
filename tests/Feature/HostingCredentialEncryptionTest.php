<?php

namespace Tests\Feature;

use App\Models\Client;
use App\Models\HostingClient;
use App\Models\User;
use Illuminate\Encryption\Encrypter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/**
 * F2-2 · Las credenciales de soporte de los hostings se guardan cifradas y se
 * leen descifradas.
 *
 * Lo que se vigila aquí es que MySQL (y cualquier respaldo) sólo vea texto
 * cifrado, que la pantalla siga mostrando la contraseña real y que la pasada
 * de conversión (`hosting:encrypt-credentials`) no doble-cifre nada.
 */
class HostingCredentialEncryptionTest extends TestCase
{
    use RefreshDatabase;

    private function cliente(): Client
    {
        return Client::create([
            'name' => 'Ferretería del Norte',
            'status' => 'Cliente',
            'regimen_fiscal' => 'persona_moral',
        ]);
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function payload(Client $client, array $overrides = []): array
    {
        return array_merge([
            'client_id' => $client->id,
            'hosting_type' => 'Interno',
            'service_provider' => 'Hostinger',
            'start_date' => '2026-01-05',
            'payment_amount' => 1200,
            'billing_cycle' => 'Mensual',
            'status' => 'Activo',
            'support_credentials' => [
                ['user' => 'soporte@dtw.com.mx', 'password' => 'Clave-Secreta-123', 'notes' => 'Panel principal'],
            ],
        ], $overrides);
    }

    /**
     * Inserta un registro como lo dejó la versión anterior: credenciales en
     * claro, sin pasar por el modelo (que ya cifraría).
     */
    private function filaEnClaro(Client $client, string $credenciales, ?string $contrasena = null): int
    {
        return DB::table('hosting_clients')->insertGetId([
            'client_id' => $client->id,
            'hosting_type' => 'Interno',
            'service_provider' => 'Hostinger',
            'support_password' => $contrasena,
            'support_credentials' => $credenciales,
            'start_date' => '2026-01-05',
            'payment_amount' => 1200,
            'billing_cycle' => 'Mensual',
            'status' => 'Activo',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    public function test_guarda_las_credenciales_cifradas_y_las_devuelve_en_claro(): void
    {
        $client = $this->cliente();

        $this->actingAs(User::factory()->create())
            ->post('/hosting-clients', $this->payload($client))
            ->assertSessionHas('success');

        $crudo = (string) DB::table('hosting_clients')->value('support_credentials');

        $this->assertStringNotContainsString('Clave-Secreta-123', $crudo, 'La contraseña quedó legible en la base.');
        $this->assertStringContainsString('Clave-Secreta-123', Crypt::decryptString($crudo));

        $hosting = HostingClient::firstOrFail();
        $this->assertSame('soporte@dtw.com.mx', $hosting->support_credentials[0]['user']);
        $this->assertSame('Clave-Secreta-123', $hosting->support_credentials[0]['password']);
    }

    public function test_el_formulario_de_edicion_recibe_la_contrasena_descifrada(): void
    {
        $hosting = HostingClient::create($this->payload($this->cliente()));

        $this->actingAs(User::factory()->create())
            ->get('/hosting-clients/'.$hosting->id.'/edit')
            ->assertInertia(fn (Assert $page) => $page
                ->component('HostingClient/Edit')
                ->where('hostingClient.support_credentials.0.password', 'Clave-Secreta-123'));
    }

    public function test_el_listado_no_manda_las_credenciales_al_navegador(): void
    {
        HostingClient::create($this->payload($this->cliente()));

        $this->actingAs(User::factory()->create())
            ->get('/hosting-clients')
            ->assertInertia(fn (Assert $page) => $page
                ->component('HostingClient/Index')
                ->has('hostingClients', 1)
                ->missing('hostingClients.0.support_credentials'));
    }

    public function test_las_columnas_son_texto_para_que_quepa_el_cifrado(): void
    {
        // Un VARCHAR(255) truncaría el sobre cifrado y la contraseña se
        // perdería en silencio.
        $this->assertSame('text', Schema::getColumnType('hosting_clients', 'support_credentials'));
        $this->assertSame('text', Schema::getColumnType('hosting_clients', 'support_password'));
    }

    public function test_el_comando_cifra_lo_que_estaba_en_claro(): void
    {
        $json = json_encode([['user' => 'admin', 'password' => 'Legacy-123', 'notes' => '']]);
        $id = $this->filaEnClaro($this->cliente(), $json, 'Legacy-Soporte');

        $this->artisan('hosting:encrypt-credentials')
            ->expectsOutputToContain('Se cifraron 2 credencial')
            ->assertExitCode(0);

        $fila = DB::table('hosting_clients')->find($id);

        $this->assertStringNotContainsString('Legacy-123', (string) $fila->support_credentials);
        $this->assertSame($json, Crypt::decryptString($fila->support_credentials));
        $this->assertSame('Legacy-Soporte', Crypt::decryptString($fila->support_password));

        $hosting = HostingClient::findOrFail($id);
        $this->assertSame('Legacy-123', $hosting->support_credentials[0]['password']);
        $this->assertSame('Legacy-Soporte', $hosting->support_password);
        $this->assertArrayNotHasKey('support_password', $hosting->toArray());
    }

    public function test_correr_el_comando_dos_veces_no_doble_cifra(): void
    {
        HostingClient::create($this->payload($this->cliente()));

        $antes = (string) DB::table('hosting_clients')->value('support_credentials');

        $this->artisan('hosting:encrypt-credentials')
            ->expectsOutputToContain('Se cifraron 0 credencial')
            ->assertExitCode(0);

        $this->assertSame($antes, (string) DB::table('hosting_clients')->value('support_credentials'));
        $this->assertSame('Clave-Secreta-123', HostingClient::firstOrFail()->support_credentials[0]['password']);
    }

    public function test_dry_run_no_escribe_nada(): void
    {
        $json = json_encode([['user' => 'admin', 'password' => 'Legacy-123', 'notes' => '']]);
        $id = $this->filaEnClaro($this->cliente(), $json, 'Legacy-Soporte');

        $this->artisan('hosting:encrypt-credentials', ['--dry-run' => true])
            ->expectsOutputToContain('Se cifrarían 2 credencial')
            ->assertExitCode(0);

        $fila = DB::table('hosting_clients')->find($id);

        $this->assertSame($json, $fila->support_credentials);
        $this->assertSame('Legacy-Soporte', $fila->support_password);
    }

    public function test_un_renglon_vacio_no_deja_las_credenciales_como_objeto(): void
    {
        $client = $this->cliente();

        $this->actingAs(User::factory()->create())
            ->post('/hosting-clients', $this->payload($client, [
                'support_credentials' => [
                    ['user' => '', 'password' => '', 'notes' => ''],
                    ['user' => 'soporte@dtw.com.mx', 'password' => 'Clave-Secreta-123', 'notes' => ''],
                ],
            ]))
            ->assertSessionHas('success');

        $credenciales = HostingClient::firstOrFail()->support_credentials;

        $this->assertCount(1, $credenciales);
        $this->assertSame(0, array_key_first($credenciales));
        $this->assertSame('soporte@dtw.com.mx', $credenciales[0]['user']);
    }

    /**
     * El 500 de producción: la ficha manda el modelo completo a Inertia y, si
     * el renglón quedó en texto plano (migración de F2-2 sin correr, respaldo
     * restaurado), el cast `encrypted:array` lanzaba "The payload is invalid.".
     * Ahora la pantalla abre y la reparación es del comando.
     */
    public function test_la_ficha_abre_aunque_quedaran_credenciales_en_claro(): void
    {
        $json = json_encode([['user' => 'admin', 'password' => 'Legacy-123', 'notes' => '']]);
        $id = $this->filaEnClaro($this->cliente(), $json, 'Legacy-Soporte');

        $this->actingAs(User::factory()->create())
            ->get('/hosting-clients/'.$id)
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('HostingClient/Show')
                ->where('hostingClient.support_credentials.0.user', 'admin')
                ->where('hostingClient.support_credentials.0.password', 'Legacy-123')
                ->missing('hostingClient.support_password'));

        // Leer no repara nada: el texto plano sigue en la base hasta que se
        // corre el comando.
        $this->assertSame($json, DB::table('hosting_clients')->find($id)->support_credentials);
    }

    public function test_la_ficha_abre_cuando_el_valor_quedo_como_cadena_vacia(): void
    {
        $id = $this->filaEnClaro($this->cliente(), '');

        $this->actingAs(User::factory()->create())
            ->get('/hosting-clients/'.$id)
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('HostingClient/Show')
                ->where('hostingClient.support_credentials', null));
    }

    public function test_cambiar_el_estado_de_un_renglon_en_claro_no_falla(): void
    {
        $json = json_encode([['user' => 'admin', 'password' => 'Legacy-123', 'notes' => '']]);
        $id = $this->filaEnClaro($this->cliente(), $json);

        $this->actingAs(User::factory()->create())
            ->patch('/hosting-clients/'.$id.'/status', ['status' => 'Suspendido'])
            ->assertSessionHas('success');

        $this->assertSame('Suspendido', HostingClient::findOrFail($id)->status);
    }

    public function test_el_comando_limpia_los_campos_que_quedaron_con_cadena_vacia(): void
    {
        $id = $this->filaEnClaro($this->cliente(), '');

        $this->artisan('hosting:encrypt-credentials')
            ->expectsOutputToContain('Se limpiaron 1 campo')
            ->assertExitCode(0);

        $this->assertNull(DB::table('hosting_clients')->find($id)->support_credentials);
        $this->assertNull(HostingClient::findOrFail($id)->support_credentials);
    }

    /**
     * Un sobre cifrado con otra APP_KEY no se puede descifrar aquí: volver a
     * cifrarlo dejaría el dato doblemente cifrado y la contraseña original
     * quedaría fuera de alcance. Se avisa y se deja intacto.
     */
    public function test_el_comando_no_toca_lo_cifrado_con_otra_llave_y_lo_avisa(): void
    {
        $ajena = new Encrypter(random_bytes(32), 'AES-256-CBC');
        $payload = $ajena->encryptString(json_encode([
            ['user' => 'admin', 'password' => 'Otra-123', 'notes' => ''],
        ]));
        $id = $this->filaEnClaro($this->cliente(), $payload);

        $this->artisan('hosting:encrypt-credentials')
            ->expectsOutputToContain('no se descifran con la APP_KEY actual')
            ->expectsOutputToContain('hosting_clients#'.$id.'.support_credentials')
            ->assertExitCode(0);

        $this->assertSame($payload, DB::table('hosting_clients')->find($id)->support_credentials);
    }
}
