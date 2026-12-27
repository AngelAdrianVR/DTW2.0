<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Roles del back-office.
 *
 * `admin`     → todo (usuarios, sitio público, borrados, montos).
 * `operador`  → trabajo diario (clientes, cotizaciones, proyectos, tareas, pagos).
 *
 * Hasta esta migración todos los usuarios tenían permisos de administrador
 * (no existían roles), así que se conservan como `admin` para no dejar a nadie
 * fuera de su propio sistema. El alta de usuarios nuevos decide el rol.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->string('role', 20)->default('operador')->index();
        });

        DB::table('users')->update(['role' => 'admin']);
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropIndex(['role']);
            $table->dropColumn('role');
        });
    }
};
