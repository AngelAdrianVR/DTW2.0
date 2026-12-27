<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Moneda de la cotización.
 *
 * En modo «por conceptos» todos los servicios comparten una sola moneda
 * (MXN o USD): el formulario la elige de una vez para no capturar moneda por
 * renglón. Las cotizaciones con monto global se guardan siempre en pesos.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('quotes', function (Blueprint $table) {
            $table->string('currency', 3)
                ->default('MXN')
                ->after('amount_usd')
                ->comment('MXN o USD: moneda en la que se cotizan los conceptos');
        });
    }

    public function down(): void
    {
        Schema::table('quotes', function (Blueprint $table) {
            $table->dropColumn('currency');
        });
    }
};
