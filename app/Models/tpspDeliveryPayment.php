<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Un abono individual sobre una entrega (movimiento de tipo Venta).
 */
class tpspDeliveryPayment extends Model
{
    /**
     * La tabla asociada con el modelo.
     *
     * @var string
     */
    protected $table = 'tpsp_delivery_payments';

    /**
     * Evita la asignación masiva.
     *
     * @var array
     */
    protected $guarded = [];

    /**
     * Casts para montos y fechas.
     */
    protected $casts = [
        'amount' => 'decimal:2',
        'payment_date' => 'date',
    ];

    /**
     * Entrega (venta) a la que pertenece el abono.
     */
    public function movement()
    {
        return $this->belongsTo(tpspInventoryMovement::class, 'tpsp_inventory_movement_id');
    }
}
