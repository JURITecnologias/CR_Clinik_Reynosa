<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        // Saldo por lote: un renglón por medicamento + origen + lote + caducidad. La existencia de un
        // medicamento es la suma de sus lotes. Solo lo actualiza InventarioService, en la misma
        // transacción que el movimiento; `php artisan inventario:conciliar` lo verifica contra la bitácora.
        Schema::create('inventario_existencias', function (Blueprint $table) {
            $table->id();
            $table->foreignId('medicamento_id')->constrained('medicamentos')->restrictOnDelete();
            $table->enum('origen', ['DONADO', 'COMPRADO']);
            $table->string('lote', 50);
            $table->date('fecha_caducidad');
            $table->unsignedInteger('cantidad_piezas')->default(0);
            $table->timestamps();

            // También es el índice que usa el bloqueo por medicamento/origen
            $table->unique(['medicamento_id', 'origen', 'lote', 'fecha_caducidad'], 'inv_existencias_lote_unique');
            $table->index(['origen', 'fecha_caducidad']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('inventario_existencias');
    }
};
