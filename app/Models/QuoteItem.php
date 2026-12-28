<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Concepto (servicio) de una cotización.
 *
 * `unit_price` nulo significa "incluido": el concepto se lista pero no suma.
 * `included_in_item_id` dice en cuál otro concepto de la misma cotización va
 * incluido (ej. «Capacitación» dentro de «Sitio web»); es opcional y sólo
 * aplica a conceptos sin precio.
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
        'included_in_item_id',
        'is_required',
        'is_selected',
        'sort_order',
    ];

    protected $casts = [
        'quantity' => 'float',
        'unit_price' => 'float',
        'included_in_item_id' => 'integer',
        'is_required' => 'boolean',
        'is_selected' => 'boolean',
        'sort_order' => 'integer',
    ];

    protected $appends = ['subtotal', 'included_in_name'];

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

    /**
     * Nombre del servicio que incluye a este concepto (null = «Incluido»
     * genérico).
     */
    public function getIncludedInNameAttribute(): ?string
    {
        $parent = $this->includedInItem;

        return $parent && trim((string) $parent->name) !== '' ? $parent->name : null;
    }

    public function quote(): BelongsTo
    {
        return $this->belongsTo(Quote::class);
    }

    public function includedInItem(): BelongsTo
    {
        return $this->belongsTo(QuoteItem::class, 'included_in_item_id');
    }
}
