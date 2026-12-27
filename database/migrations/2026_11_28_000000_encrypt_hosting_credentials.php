<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * F2-2 · Credenciales de hosting fuera del alcance de un respaldo.
 *
 * El texto cifrado de Laravel es base64 de un sobre JSON: ocupa bastante más
 * que 255 caracteres y no es JSON válido, así que las dos columnas pasan a
 * TEXT antes de re-cifrar lo que ya estaba guardado en claro.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('hosting_clients', function (Blueprint $table) {
            $table->text('support_password')->nullable()->change();
            $table->text('support_credentials')->nullable()->change();
        });

        // Una sola implementación del cifrado: la del comando, que es
        // idempotente y se puede volver a correr tras restaurar un respaldo
        // anterior a esta migración. Con `migrate --pretend` no se toca nada.
        if (! DB::connection()->pretending()) {
            Artisan::call('hosting:encrypt-credentials');
        }
    }

    public function down(): void
    {
        // No se revierte a propósito: volver a texto plano no es una mejora y
        // el valor cifrado no cabe en el VARCHAR(255) anterior. Para volver
        // atrás hay que restaurar el respaldo previo a esta migración.
    }
};
