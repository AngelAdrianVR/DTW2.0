<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * «Incluido en»: un concepto sin costo puede apuntar al servicio que ya lo
 * incluye dentro de la misma cotización.
 *
 * No lleva foreign key física a propósito: `QuoteTotalsService::syncItems()`
 * recrea todos los conceptos en cada guardado (así que no quedan huérfanos) y
 * la migración corre igual en MySQL y en el SQLite de las pruebas.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('quote_items', function (Blueprint $table) {
            $table->unsignedBigInteger('included_in_item_id')
                ->nullable()
                ->after('unit_price')
                ->comment('Concepto con precio que incluye a este (misma cotización)');

            $table->index('included_in_item_id');
        });
    }

    public function down(): void
    {
        Schema::table('quote_items', function (Blueprint $table) {
            $table->dropIndex(['included_in_item_id']);
        });

        Schema::table('quote_items', function (Blueprint $table) {
            $table->dropColumn('included_in_item_id');
        });
    }
};
