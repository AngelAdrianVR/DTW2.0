<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Conceptos (servicios) cotizados.
 *
 * Cada renglón es un servicio con precio unitario y cantidad. Un renglón sin
 * precio (`unit_price` nulo) se muestra como "incluido": aparece en la
 * cotización pero no suma al total (ej. capacitación de cortesía).
 *
 * `is_selected` es la decisión del cliente: qué servicios aceptó del listado.
 * El total aceptado de la cotización se calcula sumando solo los marcados, por
 * eso el admin también puede marcarlos/desmarcarlos al editar.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('quote_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('quote_id')->constrained('quotes')->cascadeOnDelete();

            $table->string('name')->comment('Nombre del servicio cotizado');
            $table->text('description')->nullable()->comment('Detalle corto del alcance del servicio');

            $table->decimal('quantity', 10, 2)->default(1);
            $table->decimal('unit_price', 12, 2)->nullable()->comment('NULL = incluido sin costo, no suma al total');

            $table->boolean('is_required')->default(false)->comment('El cliente no puede desmarcarlo');
            $table->boolean('is_selected')->default(true)->comment('Incluido en el total aceptado');
            $table->unsignedSmallInteger('sort_order')->default(0);

            $table->timestamps();

            $table->index(['quote_id', 'sort_order']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('quote_items');
    }
};
