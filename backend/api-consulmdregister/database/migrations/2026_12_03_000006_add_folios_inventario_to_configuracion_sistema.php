<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    private array $folios = [
        'folio_inventario_entrada_donativo' => 'Siguiente folio de inventario (ENTRADA_DONATIVO)',
        'folio_inventario_salida_donativo' => 'Siguiente folio de inventario (SALIDA_DONATIVO)',
        'folio_inventario_cancelacion' => 'Siguiente folio de inventario (CANCELACION)',
    ];

    /**
     * Run the migrations.
     */
    public function up(): void
    {
        // Se crean aquí (y no en un seeder) para que InventarioService siempre encuentre la fila que bloquea
        foreach ($this->folios as $variable => $descripcion) {
            if (DB::table('configuracion_sistema')->where('variable', $variable)->exists()) {
                continue;
            }
            DB::table('configuracion_sistema')->insert([
                'variable' => $variable,
                'valor' => '1',
                'descripcion' => $descripcion,
                'tipo' => 'integer',
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        DB::table('configuracion_sistema')->whereIn('variable', array_keys($this->folios))->delete();
    }
};
