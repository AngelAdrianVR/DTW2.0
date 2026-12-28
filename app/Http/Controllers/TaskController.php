<?php

namespace App\Http\Controllers;

use App\Models\Project;
use App\Models\Task;
use App\Models\TaskActivity;
use App\Models\TimeLog;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

class TaskController extends Controller
{
    /**
     * Helper para automatizar el estado del proyecto basado en sus tareas.
     */
    private function updateProjectAutomatedStatus(Project $project)
    {
        $totalTasks = $project->tasks()->count();

        if ($totalTasks === 0) {
            return;
        }

        $completedTasks = $project->tasks()->where('status', 'Completada')->count();
        $inProgressTasks = $project->tasks()->where('status', 'En proceso')->count();

        if ($completedTasks === $totalTasks) {
            $newStatus = 'Completado';
        } elseif ($inProgressTasks > 0) {
            $newStatus = 'En proceso';
        } else {
            $newStatus = 'Pendiente';
        }

        if ($project->status !== $newStatus) {
            $project->update(['status' => $newStatus]);
        }
    }

    public function store(Request $request)
    {
        $this->authorize('create', Task::class);

        $validated = $request->validate([
            'project_id' => 'required|exists:projects,id',
            'title' => 'required|string|max:255',
            'description' => 'nullable|string',
            'assigned_to' => 'required|exists:users,id',
            'start_date' => 'nullable|date',
            'end_date' => 'nullable|date',
            'is_high_priority' => 'boolean',
            'activities' => 'nullable|array',
            'activities.*.title' => 'nullable|string|max:255',
            'activities.*.is_done' => 'boolean',
        ]);

        $task = Task::create($validated + ['status' => 'Pendiente']);

        $this->syncActivities($task, $validated['activities'] ?? []);

        $task->project->members()->syncWithoutDetaching([$validated['assigned_to']]);
        $this->updateProjectAutomatedStatus($task->project);

        return redirect()->back()->with('success', 'Tarea creada correctamente.');
    }

    public function update(Request $request, Task $task)
    {
        $this->authorize('update', $task);

        $validated = $request->validate([
            'title' => 'required|string|max:255',
            'description' => 'nullable|string',
            'assigned_to' => 'required|exists:users,id',
            'start_date' => 'nullable|date',
            'end_date' => 'nullable|date',
            'is_high_priority' => 'boolean',
            'activities' => 'nullable|array',
            'activities.*.id' => 'nullable|integer',
            'activities.*.title' => 'nullable|string|max:255',
            'activities.*.is_done' => 'boolean',
            'time_logs' => 'nullable|array',
            'time_logs.*.id' => 'required|exists:time_logs,id',
            // FIX: Se permite que los minutos sean nulos, vital para guardar tareas que están "En proceso"
            'time_logs.*.duration_minutes' => 'nullable|integer|min:0',
        ]);

        $task->update([
            'title' => $validated['title'],
            // El formulario ya no edita la descripción: se conserva la histórica
            // si no viene en la petición.
            'description' => array_key_exists('description', $validated)
                ? $validated['description']
                : $task->description,
            'assigned_to' => $validated['assigned_to'],
            'start_date' => $validated['start_date'] ?? null,
            'end_date' => $validated['end_date'] ?? null,
            'is_high_priority' => $validated['is_high_priority'] ?? false,
        ]);

        if (array_key_exists('activities', $validated)) {
            $this->syncActivities($task, $validated['activities'] ?? []);
        }

        $task->project->members()->syncWithoutDetaching([$validated['assigned_to']]);

        if (isset($validated['time_logs'])) {
            foreach ($validated['time_logs'] as $logData) {
                // FIX: Omitimos los registros de tiempo que no tienen minutos (los que están en proceso activo)
                if (! isset($logData['duration_minutes'])) {
                    continue;
                }

                $timeLog = TimeLog::find($logData['id']);
                if ($timeLog && $timeLog->duration_minutes !== $logData['duration_minutes']) {
                    $difference = $logData['duration_minutes'] - $timeLog->duration_minutes;
                    $timeLog->update(['duration_minutes' => $logData['duration_minutes']]);

                    $task->increment('total_invested_minutes', $difference);
                    $task->project->increment('total_invested_minutes', $difference);
                }
            }
        }

        return redirect()->back()->with('success', 'Tarea y tiempos actualizados.');
    }

    public function destroy(Task $task)
    {
        $this->authorize('delete', $task);

        $project = $task->project;
        $investedMinutes = $task->total_invested_minutes;

        $task->timeLogs()->delete();
        $task->delete();

        if ($investedMinutes > 0) {
            $project->decrement('total_invested_minutes', $investedMinutes);
        }

        $this->updateProjectAutomatedStatus($project);

        return redirect()->back()->with('success', 'Tarea eliminada exitosamente.');
    }

    /**
     * Guarda el checklist de la tarea: actualiza las existentes (si el id
     * pertenece a la tarea), crea las nuevas y elimina las que se quitaron.
     * Los renglones sin título se ignoran.
     *
     * @param  array<int, array<string, mixed>>  $activities
     */
    private function syncActivities(Task $task, array $activities): void
    {
        $existing = $task->activities()->get()->keyBy('id');
        $keptIds = [];

        foreach (array_values($activities) as $position => $activity) {
            $title = trim((string) ($activity['title'] ?? ''));

            if ($title === '') {
                continue;
            }

            $data = [
                'title' => $title,
                'is_done' => (bool) ($activity['is_done'] ?? false),
                'sort_order' => $position,
            ];

            $current = isset($activity['id']) ? $existing->get((int) $activity['id']) : null;

            if ($current) {
                $current->update($data);
                $keptIds[] = $current->id;
            } else {
                $created = $task->activities()->create($data);
                $keptIds[] = $created->id;
            }
        }

        $existing->except($keptIds)->each->delete();
    }

    /**
     * Marca o desmarca una actividad sin abrir el modal (checklist de la tarjeta).
     */
    public function toggleActivity(Request $request, Task $task, TaskActivity $activity)
    {
        $this->authorize('update', $task);

        abort_if($activity->task_id !== $task->id, 404);

        $activity->update(['is_done' => ! $activity->is_done]);

        // El asistente global (dock + drawer de AppLayout) consulta con axios y
        // espera JSON; el kanban de Project/Show sigue usando Inertia y espera
        // el redirect de siempre.
        if ($request->expectsJson()) {
            return response()->json([
                'activity' => [
                    'id' => $activity->id,
                    'title' => $activity->title,
                    'is_done' => (bool) $activity->is_done,
                ],
            ]);
        }

        return redirect()->back();
    }

    /**
     * Tareas «En proceso» del usuario autenticado.
     *
     * Alimenta el asistente flotante que vive en AppLayout y acompaña al
     * usuario en todos los módulos. Se consulta con axios, por eso responde
     * JSON en lugar de renderizar una vista.
     */
    public function active(Request $request)
    {
        $tasks = $request->user()
            ->assignedTasks()
            ->where('status', 'En proceso')
            ->with([
                'project:id,name,client_id',
                'project.client:id,name',
                'assignee:id,name,profile_photo_path',
                'activities',
                // Sólo el time log abierto: de ahí sale la hora de inicio de la
                // sesión en curso para el reloj en vivo.
                'timeLogs' => fn ($query) => $query->whereNull('end_time')->latest('start_time')->limit(1),
            ])
            ->latest('updated_at')
            ->get();

        return response()->json([
            'tasks' => $tasks->map(function (Task $task) {
                $openLog = $task->timeLogs->first();

                return [
                    'id' => $task->id,
                    'title' => $task->title,
                    'description' => $this->plainText($task->description),
                    'status' => $task->status,
                    'is_high_priority' => (bool) $task->is_high_priority,
                    'start_date' => $task->start_date?->toDateString(),
                    'end_date' => $task->end_date?->toDateString(),
                    'total_invested_minutes' => (int) $task->total_invested_minutes,
                    'total_hours_invested' => $task->total_hours_invested,
                    'active_started_at' => $openLog?->start_time?->toIso8601String(),
                    'project' => $task->project ? [
                        'id' => $task->project->id,
                        'name' => $task->project->name,
                        'client_name' => $task->project->client?->name,
                    ] : null,
                    'assignee' => $task->assignee ? [
                        'id' => $task->assignee->id,
                        'name' => $task->assignee->name,
                        'profile_photo_url' => $task->assignee->profile_photo_url,
                    ] : null,
                    'activities' => $task->activities->map(fn (TaskActivity $activity) => [
                        'id' => $activity->id,
                        'title' => $activity->title,
                        'is_done' => (bool) $activity->is_done,
                    ])->values(),
                ];
            })->values(),
        ]);
    }

    /**
     * La descripción histórica puede venir como JSON de Quill o como HTML.
     * El asistente la muestra como texto plano para no romper su diseño.
     */
    private function plainText(?string $text): string
    {
        if (! $text) {
            return '';
        }

        $decoded = json_decode($text, true);
        if (is_array($decoded) && isset($decoded['ops'])) {
            $text = collect($decoded['ops'])
                ->pluck('insert')
                ->filter(fn ($insert) => is_string($insert))
                ->implode('');
        }

        $text = html_entity_decode(strip_tags($text), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $text = trim(preg_replace('/\s+/u', ' ', $text));

        return Str::limit($text, 420);
    }

    public function updateStatus(Request $request, Task $task)
    {
        $this->authorize('update', $task);

        $validated = $request->validate([
            'status' => 'required|string|in:Pendiente,En proceso,Completada',
        ]);

        $oldStatus = $task->status;
        $newStatus = $validated['status'];

        if ($oldStatus === $newStatus) {
            return $request->expectsJson()
                ? response()->json(['message' => 'La tarea ya tiene ese estado.'])
                : redirect()->back();
        }

        $task->load('project');

        DB::beginTransaction();
        try {
            if ($newStatus === 'En proceso' && $oldStatus !== 'En proceso') {
                if (! $task->start_date) {
                    $task->update(['start_date' => Carbon::today()]);
                }

                TimeLog::create([
                    'task_id' => $task->id,
                    'user_id' => Auth::id(),
                    'start_time' => Carbon::now(),
                ]);
            }

            if ($oldStatus === 'En proceso' && $newStatus !== 'En proceso') {
                $timeLog = TimeLog::where('task_id', $task->id)
                    ->whereNull('end_time')
                    ->latest('start_time')
                    ->first();

                if ($timeLog) {
                    $startTime = Carbon::parse($timeLog->start_time);
                    $endTime = Carbon::now();

                    $durationInSeconds = $endTime->diffInSeconds($startTime, true);
                    $durationInMinutes = max(0, (int) round($durationInSeconds / 60));

                    DB::table('time_logs')->where('id', $timeLog->id)->update([
                        'end_time' => $endTime,
                        'duration_minutes' => $durationInMinutes,
                        'updated_at' => Carbon::now(),
                    ]);

                    if ($durationInMinutes > 0) {
                        $task->update([
                            'total_invested_minutes' => DB::raw("total_invested_minutes + $durationInMinutes"),
                        ]);
                        $task->project->increment('total_invested_minutes', $durationInMinutes);
                        $task->refresh();
                    }
                }
            }

            if ($newStatus === 'Completada' && $oldStatus !== 'Completada') {
                if (! $task->end_date) {
                    $task->update(['end_date' => Carbon::today()]);
                }
            }

            $task->update(['status' => $newStatus]);
            $this->updateProjectAutomatedStatus($task->project);

            DB::commit();

        } catch (\Exception $e) {
            DB::rollBack();
            Log::error('Error updating task status: '.$e->getMessage());

            if ($request->expectsJson()) {
                return response()->json(['message' => 'Error al actualizar la tarea.'], 500);
            }

            return redirect()->back()->with('error', 'Error al actualizar la tarea.');
        }

        // El asistente global cambia el estado con axios y espera JSON; el
        // kanban (drag & drop) sigue usando Inertia y espera el redirect.
        if ($request->expectsJson()) {
            $task->refresh();

            return response()->json([
                'message' => $newStatus === 'Completada' ? 'Tarea completada.' : 'Estado actualizado.',
                'task' => [
                    'id' => $task->id,
                    'status' => $task->status,
                    'start_date' => $task->start_date?->toDateString(),
                    'end_date' => $task->end_date?->toDateString(),
                    'total_invested_minutes' => (int) $task->total_invested_minutes,
                    'total_hours_invested' => $task->total_hours_invested,
                ],
            ]);
        }

        return redirect()->back();
    }
}
