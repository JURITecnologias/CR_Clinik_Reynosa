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
        Schema::table('medicamentos', function (Blueprint $table) {
            // Cuántas piezas trae una unidad completa (UoM), ej. caja de 10 tabletas = 10.
            // Sin valor por defecto: mientras no se capture, no se aceptan entradas en presentaciones completas.
            $table->unsignedInteger('piezas_por_unidad')->nullable()->after('unidad');
            // Costo estimado por UoM, solo informativo para reportes de donativos
            $table->decimal('costo_referencia', 10, 2)->nullable()->after('piezas_por_unidad');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('medicamentos', function (Blueprint $table) {
            $table->dropColumn(['piezas_por_unidad', 'costo_referencia']);
        });
    }
};
