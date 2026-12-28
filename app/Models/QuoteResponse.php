<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Mensaje o decisión dentro del hilo de una cotización.
 *
 * El cliente escribe desde el link público (sin cuenta) y el equipo desde el
 * panel. Aceptar o rechazar también deja un renglón aquí, con el total y los
 * conceptos tal como estaban en ese momento.
 */
class QuoteResponse extends Model
{
    protected $fillable = [
        'quote_id',
        'type',
        'author',
        'user_id',
        'author_name',
        'author_email',
        'body',
        'subtotal',
        'items_snapshot',
        'signature',
        'ip_address',
        'user_agent',
        'device_info',
    ];

    protected $casts = [
        'subtotal' => 'float',
        'items_snapshot' => 'array',
        'device_info' => 'array',
    ];

    public function quote(): BelongsTo
    {
        return $this->belongsTo(Quote::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
