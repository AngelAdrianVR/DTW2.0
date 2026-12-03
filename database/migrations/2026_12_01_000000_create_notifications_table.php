<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Notificaciones del panel: la campana que vive junto al modo oscuro.
 *
 * Tabla estándar de Laravel. Cada renglón es un aviso para un usuario
 * (`notifiable`), con el contenido ya listo para pintarse en `data` (JSON) y
 * `read_at` para saber si ya se vio. No hay vista aparte: la campana lista los
 * últimos avisos y al darles clic llevan a la cotización.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('notifications', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('type');
            $table->morphs('notifiable');
            $table->text('data');
            $table->timestamp('read_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('notifications');
    }
};
