<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Cada pago guarda la caja en la que entró el dinero. Hasta ahora se tomaba
 * la caja de la venta, pero al modificar una venta (agregar productos o
 * devolverlos) la diferencia se cobra o se devuelve en la caja abierta, que
 * puede no ser la original.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('sale_payments', function (Blueprint $table) {
            $table->foreignId('cash_register_id')
                ->nullable()
                ->after('sale_id')
                ->constrained()
                ->nullOnDelete();
        });

        DB::statement(
            'UPDATE sale_payments
             INNER JOIN sales ON sales.id = sale_payments.sale_id
             SET sale_payments.cash_register_id = sales.cash_register_id'
        );

        // Una venta puede tener el mismo medio en dos cajas distintas. El índice
        // nuevo empieza por sale_id, así la FK de sale_id no se queda sin índice.
        Schema::table('sale_payments', function (Blueprint $table) {
            $table->unique(['sale_id', 'method', 'cash_register_id'], 'sale_payments_sale_method_register_unique');
        });

        Schema::table('sale_payments', function (Blueprint $table) {
            $table->dropUnique(['sale_id', 'method']);
        });
    }

    public function down(): void
    {
        // Unifica los pagos del mismo medio antes de volver al índice anterior.
        $duplicates = DB::table('sale_payments')
            ->select('sale_id', 'method')
            ->groupBy('sale_id', 'method')
            ->havingRaw('COUNT(*) > 1')
            ->get();

        foreach ($duplicates as $duplicate) {
            $rows = DB::table('sale_payments')
                ->where('sale_id', $duplicate->sale_id)
                ->where('method', $duplicate->method)
                ->orderBy('id')
                ->get();

            DB::table('sale_payments')
                ->where('id', $rows->first()->id)
                ->update(['amount' => $rows->sum('amount')]);

            DB::table('sale_payments')
                ->whereIn('id', $rows->skip(1)->pluck('id'))
                ->delete();
        }

        Schema::table('sale_payments', function (Blueprint $table) {
            $table->unique(['sale_id', 'method']);
        });

        Schema::table('sale_payments', function (Blueprint $table) {
            $table->dropUnique('sale_payments_sale_method_register_unique');
            $table->dropConstrainedForeignId('cash_register_id');
        });
    }
};
