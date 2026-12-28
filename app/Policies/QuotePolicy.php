<?php

namespace App\Policies;

use App\Models\Quote;
use App\Models\User;

class QuotePolicy extends BasePolicy
{
    /**
     * Operador: crea, edita y mueve cotizaciones (incluido su estado); cada
     * cambio de monto queda en la bitácora. Borrar es solo para administradores.
     */
    public function viewAny(User $user): bool
    {
        return true;
    }

    public function view(User $user, Quote $quote): bool
    {
        return true;
    }

    public function create(User $user): bool
    {
        return true;
    }

    public function update(User $user, Quote $quote): bool
    {
        return true;
    }

    public function delete(User $user, Quote $quote): bool
    {
        return false;
    }

    public function restore(User $user, Quote $quote): bool
    {
        return false;
    }

    public function forceDelete(User $user, Quote $quote): bool
    {
        return false;
    }
}
