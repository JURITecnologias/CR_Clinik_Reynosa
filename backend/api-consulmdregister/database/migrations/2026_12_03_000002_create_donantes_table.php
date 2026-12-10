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
        // Quién dona: persona, empresa o institución. Cada entrada de donativo queda ligada a uno.
        Schema::create('donantes', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->enum('tipo', ['PERSONA', 'EMPRESA', 'INSTITUCION']);
            $table->string('nombre');
            $table->string('rfc', 20)->nullable();
            $table->string('telefono', 30)->nullable();
            $table->string('contacto')->nullable();
            $table->text('notas')->nullable();
            $table->boolean('es_activo')->default(true);
            $table->timestamps();
            $table->softDeletes();

            $table->index('nombre');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('donantes');
    }
};
