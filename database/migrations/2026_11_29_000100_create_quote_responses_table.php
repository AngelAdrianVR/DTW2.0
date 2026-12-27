<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Conversación y decisiones de la cotización pública.
 *
 * Guarda cada respuesta del cliente (aceptar, rechazar o comentar) y cada
 * respuesta del equipo, para que la página pública funcione como un hilo y el
 * equipo vea desde el panel qué dijo el cliente y con qué monto aceptó.
 *
 * `items_snapshot` congela los conceptos al momento de aceptar: si después se
 * edita la cotización, queda evidencia de qué se aceptó originalmente.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('quote_responses', function (Blueprint $table) {
            $table->id();
            $table->foreignId('quote_id')->constrained('quotes')->cascadeOnDelete();

            $table->enum('type', ['comment', 'accepted', 'rejected']);
            $table->enum('author', ['client', 'team']);

            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('author_name')->nullable();
            $table->string('author_email')->nullable();

            $table->text('body')->nullable();
            $table->decimal('subtotal', 14, 2)->nullable()->comment('Total aceptado al momento de la respuesta');
            $table->json('items_snapshot')->nullable();

            $table->string('ip_address', 45)->nullable();
            $table->string('user_agent', 255)->nullable();

            $table->timestamps();

            $table->index(['quote_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('quote_responses');
    }
};
