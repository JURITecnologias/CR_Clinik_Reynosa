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
        // Encabezado de cada entrada / salida / cancelación de inventario. No se borra ni se edita.
        Schema::create('inventario_operaciones', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->string('folio', 20)->unique();
            $table->enum('tipo_operacion', ['ENTRADA_DONATIVO', 'SALIDA_DONATIVO', 'CANCELACION']);
            $table->enum('origen', ['DONADO', 'COMPRADO']);
            $table->enum('estatus', ['APLICADA', 'CANCELADA'])->default('APLICADA');
            // Entradas de donativo: quién dona, documento con que se recibió y fecha de recepción
            $table->foreignId('donante_id')->nullable()->constrained('donantes')->restrictOnDelete();
            $table->string('documento_referencia', 100)->nullable();
            $table->date('fecha_recepcion')->nullable();
            $table->foreignId('consulta_id')->nullable()->constrained('consultas')->restrictOnDelete();
            $table->foreignId('receta_medica_id')->nullable()->constrained('receta_medica')->restrictOnDelete();
            $table->foreignId('paciente_id')->nullable()->constrained('pacientes')->restrictOnDelete();
            $table->foreignId('operacion_cancelada_id')->nullable()->constrained('inventario_operaciones')->restrictOnDelete();
            $table->text('observaciones')->nullable();
            $table->foreignId('user_id')->constrained('users')->restrictOnDelete();
            $table->string('ip_address', 45)->nullable();
            $table->string('dispositivo')->nullable();
            $table->timestamps();

            $table->index(['origen', 'tipo_operacion', 'created_at']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('inventario_operaciones');
    }
};
