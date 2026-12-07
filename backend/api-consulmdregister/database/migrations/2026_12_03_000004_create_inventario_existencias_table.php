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
        // Saldo por medicamento y origen. Solo lo actualiza InventarioService, en la misma
        // transacción que el movimiento; `php artisan inventario:conciliar` lo verifica contra la bitácora.
        Schema::create('inventario_existencias', function (Blueprint $table) {
            $table->id();
            $table->foreignId('medicamento_id')->constrained('medicamentos')->restrictOnDelete();
            $table->enum('origen', ['DONADO', 'COMPRADO']);
            $table->unsignedInteger('cantidad_piezas')->default(0);
            $table->foreignId('ultimo_movimiento_id')->nullable()->constrained('inventario_movimientos')->nullOnDelete();
            $table->timestamps();

            $table->unique(['medicamento_id', 'origen']);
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
