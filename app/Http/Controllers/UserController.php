<?php

namespace App\Http\Controllers;

use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules;
use Inertia\Inertia;

class UserController extends Controller
{
    public function index(Request $request)
    {
        $this->authorize('viewAny', User::class);

        $users = User::query()
            ->when($request->input('search'), function ($query, $search) {
                $query->where('name', 'like', "%{$search}%")
                    ->orWhere('email', 'like', "%{$search}%");
            })
            ->latest()
            ->paginate(10)
            ->withQueryString();

        return Inertia::render('User/Index', [
            'users' => $users,
            'filters' => $request->only('search'),
        ]);
    }

    /**
     * Muestra el formulario para crear un nuevo usuario.
     */
    public function create()
    {
        $this->authorize('create', User::class);

        return Inertia::render('User/Create', [
            'roles' => User::ROLES,
        ]);
    }

    /**
     * Almacena un nuevo usuario en la base de datos.
     */
    public function store(Request $request)
    {
        $this->authorize('create', User::class);

        $request->validate([
            'name' => 'required|string|max:255',
            'email' => 'required|string|email|max:255|unique:'.User::class,
            'password' => ['required', 'confirmed', Rules\Password::defaults()],
            'role' => ['required', Rule::in(array_keys(User::ROLES))],
        ]);

        User::create([
            'name' => $request->name,
            'email' => $request->email,
            'password' => Hash::make($request->password),
            'role' => $request->role,
        ]);

        return redirect()->route('users.index')->with('success', 'Usuario creado correctamente.');
    }

    /**
     * Muestra el formulario para editar un usuario existente.
     */
    public function edit(User $user)
    {
        $this->authorize('update', $user);

        return Inertia::render('User/Edit', [
            'user' => $user,
            'roles' => User::ROLES,
            'isLastAdmin' => $this->isLastAdmin($user),
        ]);
    }

    /**
     * Actualiza un usuario existente en la base de datos.
     */
    public function update(Request $request, User $user)
    {
        $this->authorize('update', $user);

        $request->validate([
            'name' => 'required|string|max:255',
            'email' => [
                'required',
                'string',
                'email',
                'max:255',
                Rule::unique(User::class)->ignore($user->id),
            ],
            'role' => ['required', Rule::in(array_keys(User::ROLES))],
        ]);

        // Nunca dejar el sistema sin administradores.
        if ($user->isAdmin() && $request->role !== User::ROLE_ADMIN && $this->isLastAdmin($user)) {
            return redirect()->back()->withErrors([
                'role' => 'No puedes quitar el rol de administrador al último administrador.',
            ]);
        }

        $user->update($request->only('name', 'email', 'role'));

        return redirect()->route('users.index')->with('success', 'Usuario actualizado correctamente.');
    }

    /**
     * Elimina una cuenta. No permite borrarse a sí mismo ni quedarse sin
     * administradores.
     */
    public function destroy(Request $request, User $user)
    {
        $this->authorize('delete', $user);

        if ($request->user()->is($user)) {
            return redirect()->back()->with('error', 'No puedes eliminar tu propia cuenta.');
        }

        if ($this->isLastAdmin($user)) {
            return redirect()->back()->with('error', 'No puedes eliminar al último administrador.');
        }

        $user->delete();

        return redirect()->route('users.index')->with('success', 'Usuario eliminado correctamente.');
    }

    private function isLastAdmin(User $user): bool
    {
        return $user->isAdmin() && User::where('role', User::ROLE_ADMIN)->count() <= 1;
    }

    public function show(User $user)
    {
        $this->authorize('view', $user);

        // Cargar relaciones necesarias para evitar N+1 queries
        $user->load([
            'assignedTasks' => function ($query) {
                $query->with('project:id,name')->latest();
            },
            'projects' => function ($query) {
                $query->with('client:id,name')->latest();
            },
            'quotes' => function ($query) {
                $query->with('client:id,name')->latest();
            },
            'timeLogs', // Necesario para calcular el tiempo total invertido
        ]);

        // Calcular estadísticas
        $completedTasksCount = $user->assignedTasks->where('status', 'Completada')->count();
        $totalMinutes = $user->timeLogs->sum('duration_minutes');

        // Formatear el tiempo total a HH:MM
        $hours = floor($totalMinutes / 60);
        $minutes = $totalMinutes % 60;
        $totalTimeInvested = sprintf('%02d:%02d', $hours, $minutes);

        return Inertia::render('User/Show', [
            'user' => $user,
            'stats' => [
                'completedTasksCount' => $completedTasksCount,
                'totalTimeInvested' => $totalTimeInvested,
                'quotesCount' => $user->quotes->count(),
                'projectsCount' => $user->projects->count(),
            ],
        ]);
    }
}
