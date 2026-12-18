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
        // Códigos de barras de un medicamento. Puede tener varios (mismo medicamento de distintos
        // laboratorios o presentaciones); un código pertenece a un solo medicamento.
        Schema::create('medicamento_codigos_barras', function (Blueprint $table) {
            $table->id();
            $table->foreignId('medicamento_id')->constrained('medicamentos')->restrictOnDelete();
            $table->string('codigo', 64)->unique();
            // Quién lo asoció (normalmente al escanear en una entrada)
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('medicamento_codigos_barras');
    }
};
