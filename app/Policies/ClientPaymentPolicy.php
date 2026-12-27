<?php

namespace App\Policies;

use App\Models\ClientPayment;
use App\Models\User;

class ClientPaymentPolicy extends BasePolicy
{
    /**
     * Operador: registra pagos (trabajo diario). Editar o eliminar un pago ya
     * registrado mueve el saldo de la cotización, así que es solo para
     * administradores.
     */
    public function viewAny(User $user): bool
    {
        return true;
    }

    public function view(User $user, ClientPayment $payment): bool
    {
        return true;
    }

    public function create(User $user): bool
    {
        return true;
    }

    public function update(User $user, ClientPayment $payment): bool
    {
        return false;
    }

    public function delete(User $user, ClientPayment $payment): bool
    {
        return false;
    }
}
