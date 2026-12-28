<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * La campana avisaba «Abrieron tu cotización» la primera vez que alguien
 * estrenaba el link público. Ese aviso ya no se manda (ver QuoteNotifier), pero
 * los que quedaron guardados siguen apareciendo en la campana y confunden: el
 * equipo abre el link para revisar y parece que fue el cliente.
 *
 * Se borran los avisos históricos de tipo `viewed`. La migración es idempotente:
 * si ya no hay ninguno, no hace nada. Se filtra en PHP (no con `data->kind`)
 * para que funcione igual en MySQL y en SQLite de las pruebas.
 */
return new class extends Migration
{
    public function up(): void
    {
        $ids = DB::table('notifications')
            ->select(['id', 'data'])
            ->orderBy('id')
            ->get()
            ->filter(function (object $row): bool {
                $data = json_decode((string) ($row->data ?? ''), true);

                return is_array($data) && ($data['kind'] ?? null) === 'viewed';
            })
            ->pluck('id')
            ->all();

        foreach (array_chunk($ids, 500) as $chunk) {
            DB::table('notifications')->whereIn('id', $chunk)->delete();
        }
    }

    public function down(): void
    {
        // No se revierte: son avisos históricos que ya no se generan y sólo
        // estorbaban en la campana.
    }
};
