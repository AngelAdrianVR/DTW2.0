<?php

namespace App\Policies;

use App\Models\Task;
use App\Models\User;

/**
 * Las tareas son el trabajo diario del equipo: el operador también puede
 * crearlas, reasignarlas, cronometrarlas y eliminarlas.
 */
class TaskPolicy extends BasePolicy
{
    public function viewAny(User $user): bool
    {
        return true;
    }

    public function view(User $user, Task $task): bool
    {
        return true;
    }

    public function create(User $user): bool
    {
        return true;
    }

    public function update(User $user, Task $task): bool
    {
        return true;
    }

    public function delete(User $user, Task $task): bool
    {
        return true;
    }
}
