<?php

namespace App\Policies;

use App\Models\User;

/**
 * Los administradores pueden todo (el `before` corta la evaluación).
 * Cada policy decide qué puede hacer un operador.
 */
abstract class BasePolicy
{
    public function before(User $user, string $ability): ?bool
    {
        return $user->isAdmin() ? true : null;
    }
}
