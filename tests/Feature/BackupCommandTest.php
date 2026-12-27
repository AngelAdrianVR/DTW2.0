<?php

namespace Tests\Feature;

use App\Mail\OpsAlert;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class BackupCommandTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('local');
        config([
            'backup.disk' => 'local',
            'backup.path' => 'backups',
            'backup.keep_days' => 30,
            'backup.keep_monthly' => 6,
            'backup.mysqldump' => null,
            'backup.notify_email' => 'ops@dtw.test',
        ]);
    }

    public function test_genera_un_respaldo_comprimido_con_estructura_y_datos(): void
    {
        User::factory()->create(['name' => "Ana O'Brien"]);

        $this->artisan('db:backup')->assertExitCode(0);

        $files = Storage::disk('local')->files('backups');

        $this->assertCount(1, $files);
        $this->assertMatchesRegularExpression(
            '/^backups\/db-.+-\d{4}-\d{2}-\d{2}_\d{6}\.sql\.gz$/',
            $files[0],
        );

        $sql = gzdecode(Storage::disk('local')->get($files[0]));

        $this->assertIsString($sql);
        $this->assertStringContainsString('CREATE TABLE', $sql);
        $this->assertStringContainsString('users', $sql);

        // Cada motor escapa las comillas simples a su manera.
        $escapedName = DB::connection()->getDriverName() === 'sqlite'
            ? "Ana O''Brien"
            : "Ana O\\'Brien";

        $this->assertStringContainsString($escapedName, $sql);
    }

    public function test_rota_los_respaldos_antiguos_y_conserva_uno_por_mes(): void
    {
        foreach (['2020-01-01', '2020-02-01', '2020-03-01', '2020-04-01'] as $fecha) {
            Storage::disk('local')->put("backups/db-mysql-{$fecha}_030000.sql.gz", 'antiguo');
        }

        $this->artisan('db:backup', ['--keep' => 30, '--keep-monthly' => 2])->assertExitCode(0);

        $nombres = collect(Storage::disk('local')->files('backups'))->map(fn (string $path) => basename($path));

        $this->assertCount(3, $nombres);
        $this->assertTrue($nombres->contains(fn (string $nombre) => str_contains($nombre, '2020-04-01')));
        $this->assertTrue($nombres->contains(fn (string $nombre) => str_contains($nombre, '2020-03-01')));
        $this->assertFalse($nombres->contains(fn (string $nombre) => str_contains($nombre, '2020-02-01')));
        $this->assertFalse($nombres->contains(fn (string $nombre) => str_contains($nombre, '2020-01-01')));
    }

    public function test_no_borra_respaldos_con_no_prune(): void
    {
        Storage::disk('local')->put('backups/db-mysql-2019-01-01_030000.sql.gz', 'antiguo');

        $this->artisan('db:backup', ['--no-prune' => true])->assertExitCode(0);

        $this->assertTrue(Storage::disk('local')->exists('backups/db-mysql-2019-01-01_030000.sql.gz'));
    }

    public function test_el_respaldo_se_puede_restaurar_en_una_base_limpia(): void
    {
        if (DB::connection()->getDriverName() !== 'sqlite') {
            $this->markTestSkipped('La restauración se verifica sobre SQLite: el dump no carga en el mismo motor que lo generó.');
        }

        User::factory()->create(['name' => "Ana O'Brien"]);

        $this->artisan('db:backup')->assertExitCode(0);

        $path = Storage::disk('local')->files('backups')[0];
        $sql = gzdecode(Storage::disk('local')->get($path));
        $this->assertIsString($sql);

        $restored = tempnam(sys_get_temp_dir(), 'dtw-restore-');

        config([
            'database.connections.restore' => [
                'driver' => 'sqlite',
                'database' => $restored,
                'prefix' => '',
                'foreign_key_constraints' => false,
            ],
        ]);

        try {
            $connection = DB::connection('restore');
            $connection->getPdo()->exec($sql);

            $this->assertSame(1, $connection->table('users')->count());
            $this->assertSame("Ana O'Brien", $connection->table('users')->value('name'));
        } finally {
            DB::purge('restore');

            if (is_string($restored) && is_file($restored)) {
                @unlink($restored);
            }
        }
    }

    public function test_avisa_por_correo_cuando_el_respaldo_falla(): void
    {
        Mail::fake();
        config(['backup.disk' => 'disco-que-no-existe']);

        $this->artisan('db:backup')->assertExitCode(1);

        Mail::assertQueued(OpsAlert::class, fn (OpsAlert $mail) => $mail->hasTo('ops@dtw.test'));
    }
}
