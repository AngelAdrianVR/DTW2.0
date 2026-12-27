<?php

namespace Tests\Feature;

use App\Models\ActivityLog;
use App\Models\Quote;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ActivityLogPruneTest extends TestCase
{
    use RefreshDatabase;

    private function bitacoraDeHace(int $dias): ActivityLog
    {
        return ActivityLog::create([
            'action' => ActivityLog::ACTION_UPDATED,
            'auditable_type' => Quote::class,
            'auditable_id' => 1,
            'description' => 'Registro de prueba',
            'created_at' => now()->subDays($dias),
        ]);
    }

    public function test_borra_solo_lo_mas_viejo_que_la_retencion(): void
    {
        $viejo = $this->bitacoraDeHace(400);
        $reciente = $this->bitacoraDeHace(10);

        $this->artisan('activity:prune')->assertExitCode(0);

        $this->assertDatabaseMissing('activity_logs', ['id' => $viejo->id]);
        $this->assertDatabaseHas('activity_logs', ['id' => $reciente->id]);
    }

    public function test_dry_run_no_borra_nada(): void
    {
        $viejo = $this->bitacoraDeHace(400);

        $this->artisan('activity:prune', ['--dry-run' => true])
            ->expectsOutputToContain('Se borrarían 1 registro')
            ->assertExitCode(0);

        $this->assertDatabaseHas('activity_logs', ['id' => $viejo->id]);
    }

    public function test_respeta_el_piso_minimo_de_retencion(): void
    {
        $reciente = $this->bitacoraDeHace(10);

        $this->artisan('activity:prune', ['--days' => 1])
            ->expectsOutputToContain('mínimo 30 días')
            ->assertExitCode(0);

        $this->assertDatabaseHas('activity_logs', ['id' => $reciente->id]);
    }

    public function test_acepta_una_retencion_personalizada(): void
    {
        $deDosMeses = $this->bitacoraDeHace(60);
        $deUnaSemana = $this->bitacoraDeHace(7);

        $this->artisan('activity:prune', ['--days' => 45])->assertExitCode(0);

        $this->assertDatabaseMissing('activity_logs', ['id' => $deDosMeses->id]);
        $this->assertDatabaseHas('activity_logs', ['id' => $deUnaSemana->id]);
    }
}
