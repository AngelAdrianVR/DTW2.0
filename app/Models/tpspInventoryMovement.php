<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class tpspInventoryMovement extends Model
{
    /**
     * La tabla asociada con el modelo.
     *
     * @var string
     */
    protected $table = 'tpsp_inventory_movements';

    /**
     * Evita la asignación masiva.
     *
     * @var array
     */
    protected $guarded = [];

    /**
     * Casts para los campos enum, fechas y decimales.
     */
    protected $casts = [
        'type' => 'string',
        'amount_paid' => 'decimal:2', // Asegura que se maneje como un número decimal con 2 decimales
        'payment_date' => 'date',     // Asegura que se maneje como un objeto de fecha (Carbon)
    ];

    /**
     * Obtiene el producto asociado al movimiento.
     */
    public function product()
    {
        return $this->belongsTo(tpspProduct::class, 'product_id');
    }

    /**
     * Obtiene el modelo (Orden de Producción, Compra, etc.) que originó el movimiento.
     */
    public function reference()
    {
        return $this->morphTo();
    }

    /**
     * Abonos registrados sobre esta entrega (solo aplica a movimientos tipo Venta).
     */
    public function payments()
    {
        return $this->hasMany(tpspDeliveryPayment::class, 'tpsp_inventory_movement_id');
    }
}
