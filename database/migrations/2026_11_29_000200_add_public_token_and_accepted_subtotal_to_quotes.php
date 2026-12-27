<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Link público de la cotización y total aceptado.
 *
 * - `public_token`: cadena opaca que se usa en la URL que se comparte por
 *   WhatsApp. No se firma ni caduca: se revoca regenerando el token.
 * - `accepted_subtotal`: suma de los conceptos que el cliente marcó (o que el
 *   admin marcó por él). Es la base para cobrar; `amount` sigue siendo lo
 *   cotizado. Si es NULL se cobra `amount` (cotizaciones antiguas y montos
 *   globales).
 * - `viewed_at` / `views_count`: seguimiento de si el cliente abrió el link.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('quotes', function (Blueprint $table) {
            $table->string('public_token', 64)->nullable()->unique()->after('quote_code');
            $table->decimal('accepted_subtotal', 14, 2)->nullable()->after('amount');
            $table->timestamp('viewed_at')->nullable()->after('accepted_at');
            $table->unsignedInteger('views_count')->default(0)->after('viewed_at');
        });

        // Las cotizaciones existentes también deben tener link público.
        DB::table('quotes')
            ->select('id')
            ->whereNull('public_token')
            ->orderBy('id')
            ->chunkById(200, function ($quotes) {
                foreach ($quotes as $quote) {
                    DB::table('quotes')
                        ->where('id', $quote->id)
                        ->update(['public_token' => Str::random(48)]);
                }
            });
    }

    public function down(): void
    {
        Schema::table('quotes', function (Blueprint $table) {
            $table->dropUnique(['public_token']);
            $table->dropColumn(['public_token', 'accepted_subtotal', 'viewed_at', 'views_count']);
        });
    }
};
