<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Catálogo de cuentas bancarias que se imprimen en las cotizaciones.
 *
 * Es un catálogo compartido por el equipo: la cotización guarda sólo la
 * referencia (`bank_account_id`) y aquí se administran el banco, beneficiario,
 * número de cuenta y CLABE. Así se corrige una cuenta una sola vez y todas las
 * cotizaciones que la usan muestran el dato actualizado.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('bank_accounts', function (Blueprint $table) {
            $table->id();

            $table->string('bank_name')->comment('Banco donde está la cuenta');
            $table->string('account_holder')->comment('Nombre del beneficiario');
            $table->string('account_number', 50)->nullable()->comment('Número de cuenta (opcional si hay CLABE)');
            $table->string('clabe', 18)->nullable()->comment('CLABE interbancaria de 18 dígitos');

            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('bank_accounts');
    }
};
