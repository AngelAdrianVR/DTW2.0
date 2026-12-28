<?php

namespace Tests\Feature;

use App\Models\Client;
use App\Models\Project;
use App\Models\Quote;
use App\Models\QuoteItem;
use App\Models\QuoteResponse;
use App\Models\Task;
use App\Models\TaskActivity;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/**
 * La vista del proyecto muestra la cotización que lo originó (servicios,
 * conversación y fechas) y las tareas se trabajan como checklists de
 * actividades en lugar de una descripción libre.
 */
class ProjectTaskActivitiesTest extends TestCase
{
    use RefreshDatabase;

    public function test_el_detalle_del_proyecto_incluye_servicios_y_conversacion_de_la_cotizacion(): void
    {
        $user = User::factory()->create();
        $client = Client::create([
            'name' => 'Ferretería del Norte',
            'status' => 'Cliente',
            'regimen_fiscal' => 'persona_moral',
        ]);

        $quote = Quote::create([
            'client_id' => $client->id,
            'user_id' => $user->id,
            'title' => 'Sitio web corporativo',
            'description' => 'Alcances de la cotización',
            'amount' => 10000,
            'accepted_subtotal' => 10000,
            'work_days' => 15,
            'status' => 'Aceptado',
            'accepted_at' => now(),
        ]);

        QuoteItem::create([
            'quote_id' => $quote->id,
            'name' => 'Sitio web',
            'quantity' => 1,
            'unit_price' => 10000,
            'is_required' => false,
            'is_selected' => true,
            'sort_order' => 0,
        ]);

        QuoteItem::create([
            'quote_id' => $quote->id,
            'name' => 'Capacitación',
            'quantity' => 1,
            'unit_price' => null,
            'is_required' => false,
            'is_selected' => true,
            'sort_order' => 1,
        ]);

        QuoteResponse::create([
            'quote_id' => $quote->id,
            'type' => 'comment',
            'author' => 'client',
            'author_name' => 'Ana',
            'body' => '¿Incluye hosting?',
        ]);

        QuoteResponse::create([
            'quote_id' => $quote->id,
            'type' => 'accepted',
            'author' => 'client',
            'author_name' => 'Ana',
            'subtotal' => 10000,
        ]);

        $project = Project::create([
            'client_id' => $client->id,
            'quote_id' => $quote->id,
            'name' => 'Sitio web corporativo',
        ]);

        $this->actingAs($user)
            ->get("/projects/{$project->id}")
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Project/Show')
                ->where('project.quote.id', $quote->id)
                ->where('project.quote.work_days', 15)
                ->where('project.quote.accepted_subtotal', 10000)
                ->where('project.quote.items.0.name', 'Sitio web')
                ->where('project.quote.items.1.name', 'Capacitación')
                ->where('project.quote.responses', function ($responses) {
                    // El hilo viaja completo (del más reciente al más antiguo).
                    return collect($responses)->pluck('type')->all() === ['accepted', 'comment'];
                }));
    }

    public function test_las_actividades_se_guardan_al_crear_una_tarea(): void
    {
        $user = User::factory()->create();
        $project = Project::create(['name' => 'Sitio web']);

        $this->actingAs($user)
            ->post(route('tasks.store'), [
                'project_id' => $project->id,
                'title' => 'Landing page',
                'assigned_to' => $user->id,
                'is_high_priority' => false,
                'activities' => [
                    ['title' => 'Maquetar portada', 'is_done' => false],
                    ['title' => 'Conectar formulario', 'is_done' => true],
                    ['title' => '   ', 'is_done' => false],
                ],
            ])
            ->assertRedirect();

        $task = Task::where('title', 'Landing page')->firstOrFail();
        $activities = $task->activities()->get();

        $this->assertCount(2, $activities);
        $this->assertSame(['Maquetar portada', 'Conectar formulario'], $activities->pluck('title')->all());
        $this->assertSame([false, true], $activities->pluck('is_done')->all());
        $this->assertSame([0, 1], $activities->pluck('sort_order')->all());
    }

    public function test_al_actualizar_la_tarea_se_sincronizan_las_actividades(): void
    {
        $user = User::factory()->create();
        $project = Project::create(['name' => 'Sitio web']);
        $task = Task::create([
            'project_id' => $project->id,
            'assigned_to' => $user->id,
            'title' => 'Landing page',
            'description' => 'Descripción histórica',
        ]);

        $conservada = TaskActivity::create([
            'task_id' => $task->id,
            'title' => 'Maquetar portada',
            'is_done' => false,
            'sort_order' => 0,
        ]);
        $eliminada = TaskActivity::create([
            'task_id' => $task->id,
            'title' => 'Revisar textos',
            'is_done' => false,
            'sort_order' => 1,
        ]);

        $this->actingAs($user)
            ->put(route('tasks.update', $task), [
                'title' => 'Landing page',
                'assigned_to' => $user->id,
                'is_high_priority' => false,
                'activities' => [
                    ['id' => $conservada->id, 'title' => 'Maquetar portada', 'is_done' => true],
                    ['title' => 'Conectar formulario', 'is_done' => false],
                ],
            ])
            ->assertRedirect();

        $task->refresh();
        $activities = $task->activities()->get();

        $this->assertSame('Descripción histórica', $task->description);
        $this->assertCount(2, $activities);
        $this->assertSame($conservada->id, $activities[0]->id);
        $this->assertSame(['Maquetar portada', 'Conectar formulario'], $activities->pluck('title')->all());
        $this->assertSame([true, false], $activities->pluck('is_done')->all());
        $this->assertSame([0, 1], $activities->pluck('sort_order')->all());
        $this->assertNull(TaskActivity::find($eliminada->id));
    }

    public function test_una_actividad_se_puede_marcar_sin_abrir_el_modal(): void
    {
        $user = User::factory()->create();
        $project = Project::create(['name' => 'Sitio web']);
        $task = Task::create([
            'project_id' => $project->id,
            'assigned_to' => $user->id,
            'title' => 'Landing page',
        ]);
        $activity = TaskActivity::create([
            'task_id' => $task->id,
            'title' => 'Maquetar portada',
            'is_done' => false,
            'sort_order' => 0,
        ]);

        $this->actingAs($user)
            ->patch(route('tasks.activities.toggle', ['task' => $task, 'activity' => $activity]))
            ->assertRedirect();

        $this->assertTrue($activity->fresh()->is_done);

        $this->actingAs($user)
            ->patch(route('tasks.activities.toggle', ['task' => $task, 'activity' => $activity]))
            ->assertRedirect();

        $this->assertFalse($activity->fresh()->is_done);
    }

    public function test_no_se_puede_marcar_una_actividad_de_otra_tarea(): void
    {
        $user = User::factory()->create();
        $project = Project::create(['name' => 'Sitio web']);
        $task = Task::create([
            'project_id' => $project->id,
            'assigned_to' => $user->id,
            'title' => 'Landing page',
        ]);
        $otraTarea = Task::create([
            'project_id' => $project->id,
            'assigned_to' => $user->id,
            'title' => 'Blog',
        ]);
        $activity = TaskActivity::create([
            'task_id' => $otraTarea->id,
            'title' => 'Instalar tema',
            'is_done' => false,
            'sort_order' => 0,
        ]);

        $this->actingAs($user)
            ->patch(route('tasks.activities.toggle', ['task' => $task, 'activity' => $activity]))
            ->assertNotFound();

        $this->assertFalse($activity->fresh()->is_done);
    }
}
