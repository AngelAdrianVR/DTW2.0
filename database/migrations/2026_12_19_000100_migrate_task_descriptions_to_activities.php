<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;

/**
 * Las tareas anteriores guardaban su detalle en `tasks.description`; ahora el
 * detalle vive en `task_activities` (checklist). Esta migración convierte cada
 * descripción histórica en actividades una sola vez, delegando en el comando
 * `tasks:descriptions-to-activities`, que es idempotente y se puede volver a
 * correr tras restaurar un respaldo anterior a este cambio. La descripción
 * original no se borra: queda como respaldo.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! DB::connection()->pretending()) {
            Artisan::call('tasks:descriptions-to-activities');
        }
    }

    public function down(): void
    {
        // No se revierte a propósito: la descripción original sigue intacta en
        // `tasks`, así que las actividades generadas se pueden distinguir por
        // título si alguna vez hace falta quitarlas a mano.
    }
};
