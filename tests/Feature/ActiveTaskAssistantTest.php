<?php

namespace Tests\Feature;

use App\Models\Project;
use App\Models\Task;
use App\Models\TaskActivity;
use App\Models\TimeLog;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Asistente de tareas (dock flotante + drawer de AppLayout).
 *
 * Se vigila lo que el usuario ve y hace desde cualquier módulo: que el
 * endpoint sólo devuelva sus tareas «En proceso» con el detalle completo, que
 * el reloj en vivo reciba la hora de inicio de la sesión abierta y que los
 * cambios de estado/actividades respondan JSON sin romper el flujo de Inertia
 * del kanban (que sigue esperando redirects).
 */
class ActiveTaskAssistantTest extends TestCase
{
    use RefreshDatabase;

    public function test_el_asistente_devuelve_solo_las_tareas_en_proceso_del_usuario(): void
    {
        $user = User::factory()->create();
        $otroUsuario = User::factory()->create();
        $project = Project::create(['name' => 'Sitio web']);

        $enProceso = Task::create([
            'project_id' => $project->id,
            'assigned_to' => $user->id,
            'title' => 'Landing page',
            'description' => 'Descripción con <b>html</b> histórico',
            'status' => 'En proceso',
            'is_high_priority' => true,
            'total_invested_minutes' => 45,
        ]);

        TaskActivity::create([
            'task_id' => $enProceso->id,
            'title' => 'Maquetar portada',
            'is_done' => false,
            'sort_order' => 0,
        ]);

        TimeLog::create([
            'task_id' => $enProceso->id,
            'user_id' => $user->id,
            'start_time' => now()->subMinutes(30),
        ]);

        // No deben aparecer: pendientes del usuario ni tareas en proceso ajenas.
        Task::create([
            'project_id' => $project->id,
            'assigned_to' => $user->id,
            'title' => 'Blog',
            'status' => 'Pendiente',
        ]);

        Task::create([
            'project_id' => $project->id,
            'assigned_to' => $otroUsuario->id,
            'title' => 'Tarea de otra cuenta',
            'status' => 'En proceso',
        ]);

        $this->actingAs($user)
            ->getJson(route('tasks.active'))
            ->assertOk()
            ->assertJsonCount(1, 'tasks')
            ->assertJsonPath('tasks.0.id', $enProceso->id)
            ->assertJsonPath('tasks.0.title', 'Landing page')
            ->assertJsonPath('tasks.0.description', 'Descripción con html histórico')
            ->assertJsonPath('tasks.0.project.name', 'Sitio web')
            ->assertJsonPath('tasks.0.is_high_priority', true)
            ->assertJsonPath('tasks.0.total_invested_minutes', 45)
            ->assertJsonPath('tasks.0.activities.0.title', 'Maquetar portada')
            ->assertJsonPath('tasks.0.active_started_at', fn ($value) => $value !== null);

        // Sin sesión no se expone nada.
        auth()->logout();

        $this->get(route('tasks.active'))->assertRedirect();
    }

    public function test_completar_desde_el_asistente_responde_json_y_cierra_la_sesion(): void
    {
        $user = User::factory()->create();
        $project = Project::create(['name' => 'Sitio web']);
        $task = Task::create([
            'project_id' => $project->id,
            'assigned_to' => $user->id,
            'title' => 'Landing page',
            'status' => 'En proceso',
        ]);

        $timeLog = TimeLog::create([
            'task_id' => $task->id,
            'user_id' => $user->id,
            'start_time' => now()->subMinutes(30),
        ]);

        $this->actingAs($user)
            ->patchJson(route('tasks.updateStatus', $task), ['status' => 'Completada'])
            ->assertOk()
            ->assertJsonPath('task.id', $task->id)
            ->assertJsonPath('task.status', 'Completada')
            ->assertJsonPath('task.end_date', now()->toDateString());

        $task->refresh();

        $this->assertSame('Completada', $task->status);
        $this->assertNotNull($task->end_date);
        $this->assertSame(30, $task->total_invested_minutes);
        $this->assertNotNull($timeLog->fresh()->end_time);
        $this->assertSame(30, $timeLog->fresh()->duration_minutes);
    }

    public function test_marcar_una_actividad_desde_el_asistente_responde_json(): void
    {
        $user = User::factory()->create();
        $project = Project::create(['name' => 'Sitio web']);
        $task = Task::create([
            'project_id' => $project->id,
            'assigned_to' => $user->id,
            'title' => 'Landing page',
            'status' => 'En proceso',
        ]);
        $activity = TaskActivity::create([
            'task_id' => $task->id,
            'title' => 'Maquetar portada',
            'is_done' => false,
            'sort_order' => 0,
        ]);

        $this->actingAs($user)
            ->patchJson(route('tasks.activities.toggle', ['task' => $task, 'activity' => $activity]))
            ->assertOk()
            ->assertJsonPath('activity.id', $activity->id)
            ->assertJsonPath('activity.is_done', true);

        $this->assertTrue($activity->fresh()->is_done);

        // El kanban de Project/Show sigue usando Inertia y espera redirect.
        $this->actingAs($user)
            ->patch(route('tasks.activities.toggle', ['task' => $task, 'activity' => $activity]))
            ->assertRedirect();

        $this->assertFalse($activity->fresh()->is_done);
    }

    public function test_el_kanban_sigue_recibiendo_redirect_al_cambiar_el_estado(): void
    {
        $user = User::factory()->create();
        $project = Project::create(['name' => 'Sitio web']);
        $task = Task::create([
            'project_id' => $project->id,
            'assigned_to' => $user->id,
            'title' => 'Landing page',
            'status' => 'Pendiente',
        ]);

        $this->actingAs($user)
            ->patch(route('tasks.updateStatus', $task), ['status' => 'En proceso'])
            ->assertRedirect();

        $this->assertSame('En proceso', $task->fresh()->status);
    }
}
