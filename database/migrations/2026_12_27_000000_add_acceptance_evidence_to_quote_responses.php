<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Evidencia de la aceptación del cliente: firma digital opcional y datos del
 * dispositivo desde el que aceptó (tipo, sistema, navegador, modelo, pantalla).
 *
 * La IP y el User-Agent ya vivían en `quote_responses`; `device_info` guarda
 * la lectura legible que arma el navegador al confirmar la aceptación.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('quote_responses', function (Blueprint $table) {
            $table->longText('signature')->nullable()->after('items_snapshot');
            $table->json('device_info')->nullable()->after('user_agent');
        });
    }

    public function down(): void
    {
        Schema::table('quote_responses', function (Blueprint $table) {
            $table->dropColumn(['signature', 'device_info']);
        });
    }
};
