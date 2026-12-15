<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Interruptor para ocultar cantidad y precio unitario en el documento.
 *
 * Por defecto queda encendido: las cotizaciones anteriores siguen imprimiendo
 * el desglose tal como lo hacían.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('quotes', function (Blueprint $table) {
            $table->boolean('show_item_quantities')
                ->default(true)
                ->after('show_tax_breakdown')
                ->comment('Imprime cantidad y precio unitario de los conceptos');
        });
    }

    public function down(): void
    {
        Schema::table('quotes', function (Blueprint $table) {
            $table->dropColumn('show_item_quantities');
        });
    }
};
