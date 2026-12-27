<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Bitácora de abonos por entrega.
     *
     * Antes solo existía `amount_paid` (un acumulado suelto en el movimiento),
     * así que al hacer dos abonos se perdía el detalle. Aquí cada abono queda
     * como un renglón con su fecha, monto, forma de pago y nota; el acumulado
     * `tpsp_inventory_movements.amount_paid` se mantiene sincronizado para los
     * reportes que ya lo usan.
     */
    public function up(): void
    {
        Schema::create('tpsp_delivery_payments', function (Blueprint $table) {
            $table->id();

            $table->foreignId('tpsp_inventory_movement_id')
                ->comment('Movimiento de venta (entrega) al que pertenece el abono')
                ->constrained('tpsp_inventory_movements')
                ->cascadeOnDelete();

            $table->decimal('amount', 10, 2)->comment('Monto del abono');
            $table->date('payment_date');
            $table->string('method')->nullable()->comment('Efectivo, Transferencia, Tarjeta...');
            $table->text('notes')->nullable();

            $table->timestamps();
        });
    }

    /**
     * Revierte la migración.
     */
    public function down(): void
    {
        Schema::dropIfExists('tpsp_delivery_payments');
    }
};
