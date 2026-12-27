<?php

namespace Tests\Feature;

use App\Models\Project;
use App\Models\Task;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Las tareas anteriores guardaban su detalle en `tasks.description`; el comando
 * `tasks:descriptions-to-activities` (que corre en la migración
 * `2026_12_19_000100`) convierte esas descripciones en actividades sin perder
 * el texto ni duplicarlas si se vuelve a ejecutar.
 */
class TaskDescriptionMigrationTest extends TestCase
{
    use RefreshDatabase;

    public function test_convierte_texto_plano_en_actividades_y_quita_vinetas(): void
    {
        $task = $this->crearTarea('Pendiente', "Video tutorial inicial:\n- Registrar ventas\n• Transferir productos\n\n1. Reportes / caja");

        $this->artisan('tasks:descriptions-to-activities')->assertSuccessful();

        $activities = $task->activities()->get();

        $this->assertSame(
            ['Video tutorial inicial:', 'Registrar ventas', 'Transferir productos', 'Reportes / caja'],
            $activities->pluck('title')->all(),
        );
        $this->assertSame([0, 1, 2, 3], $activities->pluck('sort_order')->all());
        $this->assertSame([false, false, false, false], $activities->pluck('is_done')->all());
        // La descripción original queda como respaldo.
        $this->assertStringContainsString('Registrar ventas', $task->fresh()->description);
    }

    public function test_convierte_html_pegado_del_editor_en_actividades_separadas(): void
    {
        $task = $this->crearTarea(
            'Completada',
            'Agregar cuenta a depositar<div>Agregar apartado para subir comprobante</div><div>• Mensaje pago autorizado<br></div>',
        );

        $this->artisan('tasks:descriptions-to-activities')->assertSuccessful();

        $activities = $task->activities()->get();

        $this->assertSame(
            ['Agregar cuenta a depositar', 'Agregar apartado para subir comprobante', 'Mensaje pago autorizado'],
            $activities->pluck('title')->all(),
        );
        // Una tarea "Completada" deja sus actividades marcadas.
        $this->assertSame([true, true, true], $activities->pluck('is_done')->all());
    }

    public function test_es_idempotente_y_respeta_las_actividades_existentes(): void
    {
        $task = $this->crearTarea('En proceso', "Maquetar portada\nConectar formulario");
        $existente = $task->activities()->create([
            'title' => 'Maquetar portada',
            'is_done' => true,
            'sort_order' => 0,
        ]);

        $this->artisan('tasks:descriptions-to-activities')->assertSuccessful();
        $this->artisan('tasks:descriptions-to-activities')->assertSuccessful();

        $activities = $task->activities()->get();

        // No se duplica "Maquetar portada" ni se toca su estado; la nueva va después.
        $this->assertSame(['Maquetar portada', 'Conectar formulario'], $activities->pluck('title')->all());
        $this->assertSame($existente->id, $activities[0]->id);
        $this->assertTrue($activities[0]->is_done);
        $this->assertSame(1, $activities[1]->sort_order);
    }

    public function test_parte_las_lineas_largas_en_varias_actividades(): void
    {
        $linea = str_repeat('palabra ', 60).'fin';
        $task = $this->crearTarea('Pendiente', $linea);

        $this->artisan('tasks:descriptions-to-activities')->assertSuccessful();

        $activities = $task->activities()->get();

        $this->assertGreaterThan(1, $activities->count());
        $this->assertTrue($activities->every(fn ($activity) => mb_strlen($activity->title) <= 255));
        $this->assertSame(trim($linea), $activities->pluck('title')->implode(' '));
    }

    public function test_ignora_descripciones_vacias(): void
    {
        $task = $this->crearTarea('Pendiente', "  <div><br></div>  ");

        $this->artisan('tasks:descriptions-to-activities')->assertSuccessful();

        $this->assertCount(0, $task->activities()->get());
    }

    private function crearTarea(string $status, string $description): Task
    {
        $project = Project::create(['name' => 'Sitio web']);

        return Task::create([
            'project_id' => $project->id,
            'title' => 'Tarea heredada',
            'description' => $description,
            'status' => $status,
        ]);
    }
}
