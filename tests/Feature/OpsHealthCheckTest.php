<?php

namespace Tests\Feature;

use App\Mail\OpsAlert;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;

class OpsHealthCheckTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('local');
        Cache::flush();

        config([
            'backup.disk' => 'local',
            'backup.path' => 'backups',
            'ops.email' => 'ops@dtw.test',
            'ops.jobs_max_age_minutes' => 30,
            'ops.jobs_backlog_threshold' => 100,
            'ops.backup_max_age_hours' => 36,
            'ops.heartbeat_max_age_minutes' => 15,
        ]);
    }

    public function test_pasa_cuando_la_operacion_esta_sana(): void
    {
        Mail::fake();
        $this->heartbeatReciente();
        $this->respaldoReciente();

        $this->artisan('ops:health')->assertExitCode(0);

        Mail::assertNothingQueued();
    }

    public function test_alerta_cuando_no_hay_respaldo_ni_latido_del_scheduler(): void
    {
        Mail::fake();

        $this->artisan('ops:health')
            ->expectsOutputToContain('No hay respaldos')
            ->expectsOutputToContain('Sin latido registrado')
            ->assertExitCode(1);

        Mail::assertQueued(OpsAlert::class, fn (OpsAlert $mail) => $mail->hasTo('ops@dtw.test'));
    }

    public function test_alerta_cuando_el_scheduler_dejo_de_correr(): void
    {
        Mail::fake();
        $this->respaldoReciente();
        Cache::forever('ops:last_run', now()->subHour()->toIso8601String());

        $this->artisan('ops:health')
            ->expectsOutputToContain('El scheduler dejó de correr')
            ->assertExitCode(1);

        Mail::assertQueued(OpsAlert::class);
    }

    public function test_alerta_cuando_hay_jobs_fallidos_recientes(): void
    {
        Mail::fake();
        $this->heartbeatReciente();
        $this->respaldoReciente();

        DB::table('failed_jobs')->insert([
            'uuid' => (string) Str::uuid(),
            'connection' => 'database',
            'queue' => 'default',
            'payload' => '{}',
            'exception' => 'RuntimeException: boom',
            'failed_at' => now(),
        ]);

        $this->artisan('ops:health')
            ->expectsOutputToContain('1 job(s) fallidos')
            ->assertExitCode(1);

        Mail::assertQueued(OpsAlert::class);
    }

    public function test_alerta_cuando_la_cola_tiene_jobs_atorados(): void
    {
        Mail::fake();
        $this->heartbeatReciente();
        $this->respaldoReciente();

        DB::table('jobs')->insert([
            'queue' => 'default',
            'payload' => '{}',
            'attempts' => 0,
            'reserved_at' => null,
            'available_at' => now()->subHours(2)->timestamp,
            'created_at' => now()->subHours(2)->timestamp,
        ]);

        $this->artisan('ops:health')
            ->expectsOutputToContain('revisa el worker')
            ->assertExitCode(1);

        Mail::assertQueued(OpsAlert::class);
    }

    public function test_la_alerta_de_operacion_se_renderiza_con_sus_detalles(): void
    {
        $html = (new OpsAlert(
            alertTitle: 'Respaldo fallido',
            summary: 'El respaldo no se pudo completar.',
            details: [['label' => 'Error', 'value' => 'Disco lleno']],
            severity: 'critical',
        ))->render();

        $this->assertStringContainsString('Respaldo fallido', $html);
        $this->assertStringContainsString('El respaldo no se pudo completar.', $html);
        $this->assertStringContainsString('Disco lleno', $html);
    }

    private function heartbeatReciente(): void
    {
        Cache::forever('ops:last_run', now()->toIso8601String());
    }

    private function respaldoReciente(): void
    {
        Storage::disk('local')->put(
            'backups/db-mysql-'.now()->format('Y-m-d_His').'.sql.gz',
            'respaldo',
        );
    }
}
