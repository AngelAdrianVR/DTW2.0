<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Cuenta bancaria elegida para cada cotización.
 *
 * Al borrar una cuenta, las cotizaciones que la usaban quedan sin referencia
 * (`nullOnDelete`) en lugar de desaparecer. La migración además conserva la
 * cuenta que antes estaba fija en la vista previa y la asigna a las
 * cotizaciones que ya mostraban datos bancarios.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('quotes', function (Blueprint $table) {
            $table->foreignId('bank_account_id')
                ->nullable()
                ->after('show_bank_info')
                ->constrained('bank_accounts')
                ->nullOnDelete()
                ->comment('Cuenta que se imprime cuando show_bank_info está activo');
        });

        // La cuenta que estaba escrita en QuotePreview. Se conserva como
        // primera cuenta administrable para no perder los datos de las
        // cotizaciones anteriores.
        $defaultId = DB::table('bank_accounts')->insertGetId([
            'bank_name' => 'NU México',
            'account_holder' => 'Miguel Osvaldo Vázquez Rodríguez',
            'account_number' => '00017049244',
            'clabe' => '638180000170492445',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        DB::table('quotes')
            ->where('show_bank_info', true)
            ->update(['bank_account_id' => $defaultId]);
    }

    public function down(): void
    {
        Schema::table('quotes', function (Blueprint $table) {
            $table->dropConstrainedForeignId('bank_account_id');
        });
    }
};
