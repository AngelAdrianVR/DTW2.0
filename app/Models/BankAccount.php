<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Cuenta bancaria que se imprime en las cotizaciones.
 *
 * El catálogo es compartido: varias cotizaciones pueden apuntar a la misma
 * cuenta y, si se corrige aquí, todas muestran el dato actualizado.
 */
class BankAccount extends Model
{
    protected $fillable = [
        'bank_name',
        'account_holder',
        'account_number',
        'clabe',
    ];

    public function quotes(): HasMany
    {
        return $this->hasMany(Quote::class);
    }
}
