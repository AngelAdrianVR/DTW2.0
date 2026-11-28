<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Concepto (servicio) de una cotización.
 *
 * `unit_price` nulo significa "incluido": el concepto se lista pero no suma.
 * `is_selected` marca los conceptos que forman el total aceptado; el cliente
 * los elige en el link público y el admin puede ajustarlos después.
 */
class QuoteItem extends Model
{
    protected $fillable = [
        'quote_id',
        'name',
        'description',
        'quantity',
        'unit_price',
        'is_required',
        'is_selected',
        'sort_order',
    ];

    protected $casts = [
        'quantity' => 'float',
        'unit_price' => 'float',
        'is_required' => 'boolean',
        'is_selected' => 'boolean',
        'sort_order' => 'integer',
    ];

    protected $appends = ['subtotal'];

    /**
     * Importe del renglón. Un concepto incluido (sin precio) suma cero.
     */
    public function getSubtotalAttribute(): float
    {
        if ($this->unit_price === null) {
            return 0.0;
        }

        return round((float) $this->quantity * (float) $this->unit_price, 2);
    }

    public function quote(): BelongsTo
    {
        return $this->belongsTo(Quote::class);
    }
}
