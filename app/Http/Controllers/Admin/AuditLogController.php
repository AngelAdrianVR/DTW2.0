<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\ActivityLog;
use App\Models\Client;
use App\Models\ClientPayment;
use App\Models\Event;
use App\Models\EventRegistration;
use App\Models\HostingClient;
use App\Models\HostingPayment;
use App\Models\Project;
use App\Models\Quote;
use App\Models\Task;
use App\Models\tpspInventoryMovement;
use App\Models\User;
use App\Models\WebContent;
use Illuminate\Http\Request;
use Inertia\Inertia;

/**
 * Bitácora de la operación: quién creó, cambió o borró clientes, montos,
 * proyectos, cuentas, hostings, inventario y contenido público. Solo accesible
 * para administradores (middleware `admin`).
 */
class AuditLogController extends Controller
{
    /**
     * Filtros por módulo expuestos en la vista (clave => modelo).
     *
     * @var array<string, class-string>
     */
    private const MODEL_FILTERS = [
        'client' => Client::class,
        'quote' => Quote::class,
        'payment' => ClientPayment::class,
        'project' => Project::class,
        'task' => Task::class,
        'user' => User::class,
        // F2-8: hostings, inventario y contenido público.
        'hosting' => HostingClient::class,
        'hosting_payment' => HostingPayment::class,
        'inventory' => tpspInventoryMovement::class,
        'event' => Event::class,
        'event_registration' => EventRegistration::class,
        'web_content' => WebContent::class,
    ];

    public function index(Request $request)
    {
        $model = array_key_exists((string) $request->query('model'), self::MODEL_FILTERS)
            ? (string) $request->query('model')
            : null;

        $action = array_key_exists((string) $request->query('action'), ActivityLog::ACTIONS)
            ? (string) $request->query('action')
            : null;

        $userId = $request->query('user');
        $search = trim((string) $request->query('search'));

        $logs = ActivityLog::query()
            ->with('user:id,name,profile_photo_path')
            ->when($model, fn ($query) => $query->where('auditable_type', self::MODEL_FILTERS[$model]))
            ->when($action, fn ($query) => $query->where('action', $action))
            ->when($userId, fn ($query) => $query->where('user_id', (int) $userId))
            ->when($search !== '', function ($query) use ($search) {
                $query->where(function ($inner) use ($search) {
                    $inner->where('description', 'like', "%{$search}%")
                        ->orWhere('ip_address', 'like', "%{$search}%");
                });
            })
            ->latest('id')
            ->paginate(25)
            ->withQueryString()
            ->through(fn (ActivityLog $log) => [
                'id' => $log->id,
                'action' => $log->action,
                'action_label' => $log->action_label,
                'model' => $log->model_label,
                'model_key' => array_search($log->auditable_type, self::MODEL_FILTERS, true) ?: null,
                'auditable_id' => $log->auditable_id,
                'description' => $log->description,
                'summary' => $log->change_summary,
                'ip_address' => $log->ip_address,
                'created_at' => $log->created_at?->toIso8601String(),
                'user' => $log->user ? [
                    'id' => $log->user->id,
                    'name' => $log->user->name,
                    'profile_photo_url' => $log->user->profile_photo_url,
                ] : null,
            ]);

        return Inertia::render('Admin/Audit/Index', [
            'logs' => $logs,
            'filters' => [
                'model' => $model,
                'action' => $action,
                'user' => $userId,
                'search' => $search,
            ],
            'options' => [
                'models' => [
                    'client' => 'Clientes',
                    'quote' => 'Cotizaciones',
                    'payment' => 'Pagos',
                    'project' => 'Proyectos',
                    'task' => 'Tareas',
                    'user' => 'Usuarios',
                    'hosting' => 'Hostings',
                    'hosting_payment' => 'Pagos de hosting',
                    'inventory' => 'Inventario',
                    'event' => 'Eventos',
                    'event_registration' => 'Registros a eventos',
                    'web_content' => 'Contenido web',
                ],
                'actions' => ActivityLog::ACTIONS,
                'users' => User::query()->orderBy('name')->get(['id', 'name']),
            ],
        ]);
    }
}
