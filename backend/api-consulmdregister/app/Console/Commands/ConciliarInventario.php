<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

// Compara inventario_existencias contra la suma de la bitácora. Una diferencia indica que
// alguien modificó las tablas sin pasar por InventarioService.
class ConciliarInventario extends Command
{
    protected $signature = 'inventario:conciliar';

    protected $description = 'Recalcula las existencias desde la bitácora de movimientos y reporta diferencias';

    public function handle(): int
    {
        // Cada lote contra la suma de sus movimientos; incluye lotes sin ningún movimiento que los respalde
        $filas = DB::table('inventario_existencias as ex')
            ->leftJoin('inventario_movimientos as mov', 'mov.existencia_id', '=', 'ex.id')
            ->groupBy('ex.id', 'ex.medicamento_id', 'ex.origen', 'ex.lote', 'ex.cantidad_piezas')
            ->havingRaw('COALESCE(SUM(mov.cantidad_piezas), 0) <> ex.cantidad_piezas')
            ->selectRaw('ex.medicamento_id, ex.origen, ex.lote, COALESCE(SUM(mov.cantidad_piezas), 0) AS bitacora, ex.cantidad_piezas AS existencia')
            ->get();

        if ($filas->isEmpty()) {
            $this->info('Existencias conciliadas: coinciden con la bitácora.');

            return self::SUCCESS;
        }

        $this->error("Se encontraron {$filas->count()} diferencias entre existencias y bitácora:");
        $this->table(
            ['medicamento_id', 'origen', 'lote', 'bitácora (piezas)', 'existencia (piezas)'],
            $filas->map(fn ($f) => [$f->medicamento_id, $f->origen, $f->lote, $f->bitacora, $f->existencia])->all(),
        );

        return self::FAILURE;
    }
}
