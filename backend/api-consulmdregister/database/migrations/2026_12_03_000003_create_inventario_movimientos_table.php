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
        // Bitácora (kardex) inmutable: un renglón por medicamento y operación, siempre en piezas.
        Schema::create('inventario_movimientos', function (Blueprint $table) {
            $table->id();
            $table->foreignId('operacion_id')->constrained('inventario_operaciones')->restrictOnDelete();
            $table->foreignId('medicamento_id')->constrained('medicamentos')->restrictOnDelete();
            $table->enum('origen', ['DONADO', 'COMPRADO']);
            $table->enum('tipo_movimiento', ['ENTRADA', 'SALIDA', 'CANCELACION']);
            $table->enum('unidad_captura', ['UOM', 'PIEZA']);
            $table->unsignedInteger('cantidad_capturada');
            $table->unsignedInteger('piezas_por_unidad');
            // Con signo: positiva entra, negativa sale
            $table->integer('cantidad_piezas');
            $table->unsignedInteger('existencia_anterior');
            $table->unsignedInteger('existencia_nueva');
            // Valor estimado del donativo; nunca se suma a ingresos ni utilidad
            $table->decimal('costo_referencia_unitario', 10, 2)->nullable();
            $table->decimal('valor_referencia', 12, 2)->nullable();
            // Reservados para COMPRADO (Fase 2); vacíos en DONADO
            $table->decimal('costo_unitario', 10, 2)->nullable();
            $table->decimal('precio_unitario', 10, 2)->nullable();
            $table->foreignId('movimiento_cancelado_id')->nullable()->constrained('inventario_movimientos')->restrictOnDelete();
            $table->foreignId('user_id')->constrained('users')->restrictOnDelete();
            $table->timestamps();

            $table->index(['medicamento_id', 'origen', 'id']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('inventario_movimientos');
    }
};
