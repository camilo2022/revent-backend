<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     * Quién cargó el presupuesto y cada cambio quedan en la auditoría.
     */
    public function up(): void
    {
        Schema::create('store_budgets', function (Blueprint $table) {
            $table->id();
            $table->foreignId('store_id')->constrained('stores')->cascadeOnUpdate()->restrictOnDelete();
            $table->char('period', 7)->comment('Mes del presupuesto: AAAA-MM');
            $table->unsignedBigInteger('value')->comment('Presupuesto total del mes en pesos');
            $table->json('settings')->comment('days: porcentaje del total que corresponde a cada día {"2027-01-01": 3.25}');
            $table->timestamps();

            // Una tienda no puede tener dos presupuestos del mismo mes
            $table->unique(['store_id', 'period']);
            $table->index('period');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('store_budgets');
    }
};
