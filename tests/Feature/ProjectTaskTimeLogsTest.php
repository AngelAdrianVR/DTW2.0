<?php

namespace Tests\Feature;

use App\Models\Project;
use App\Models\Task;
use App\Models\TimeLog;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class ProjectTaskTimeLogsTest extends TestCase
{
    use RefreshDatabase;

    public function test_los_tiempos_registrados_se_listan_del_mas_reciente_al_mas_antiguo(): void
    {
        $user = User::factory()->create();
        $project = Project::create(['name' => 'Sitio web']);
        $task = Task::create([
            'project_id' => $project->id,
            'assigned_to' => $user->id,
            'title' => 'Maquetación',
        ]);

        $antiguo = TimeLog::create([
            'task_id' => $task->id,
            'user_id' => $user->id,
            'start_time' => now()->subDays(2),
            'end_time' => now()->subDays(2)->addHour(),
            'duration_minutes' => 60,
        ]);
        $reciente = TimeLog::create([
            'task_id' => $task->id,
            'user_id' => $user->id,
            'start_time' => now()->subHour(),
            'end_time' => now(),
            'duration_minutes' => 60,
        ]);

        $this->actingAs($user)
            ->get("/projects/{$project->id}")
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Project/Show')
                ->where('project.tasks.0.time_logs', function ($logs) use ($antiguo, $reciente) {
                    $ids = collect($logs)->pluck('id')->all();

                    return $ids === [$reciente->id, $antiguo->id];
                }));
    }
}
