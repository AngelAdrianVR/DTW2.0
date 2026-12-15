<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Actividad (checklist) dentro de una tarea.
 *
 * Sustituye la descripción libre: una tarea suele ser varias cosas pequeñas
 * que se van tachando. El orden lo guarda `sort_order` y lo respeta la
 * relación `Task::activities()`.
 */
class TaskActivity extends Model
{
    protected $fillable = [
        'task_id',
        'title',
        'is_done',
        'sort_order',
    ];

    protected $casts = [
        'is_done' => 'boolean',
        'sort_order' => 'integer',
    ];

    public function task(): BelongsTo
    {
        return $this->belongsTo(Task::class);
    }
}
