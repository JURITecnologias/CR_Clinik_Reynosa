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
        $diferencias = DB::table('inventario_movimientos as mov')
            ->selectRaw('mov.medicamento_id, mov.origen, SUM(mov.cantidad_piezas) AS bitacora, COALESCE(MAX(ex.cantidad_piezas), 0) AS existencia')
            ->leftJoin('inventario_existencias as ex', function ($join) {
                $join->on('ex.medicamento_id', '=', 'mov.medicamento_id')->on('ex.origen', '=', 'mov.origen');
            })
            ->groupBy('mov.medicamento_id', 'mov.origen')
            ->havingRaw('SUM(mov.cantidad_piezas) <> COALESCE(MAX(ex.cantidad_piezas), 0)')
            ->get();

        // Saldos sin ningún movimiento que los respalde
        $huerfanas = DB::table('inventario_existencias as ex')
            ->whereNotExists(function ($q) {
                $q->from('inventario_movimientos as mov')
                    ->whereColumn('mov.medicamento_id', 'ex.medicamento_id')
                    ->whereColumn('mov.origen', 'ex.origen');
            })
            ->where('ex.cantidad_piezas', '<>', 0)
            ->selectRaw('ex.medicamento_id, ex.origen, 0 AS bitacora, ex.cantidad_piezas AS existencia')
            ->get();

        $filas = $diferencias->concat($huerfanas);

        if ($filas->isEmpty()) {
            $this->info('Existencias conciliadas: coinciden con la bitácora.');

            return self::SUCCESS;
        }

        $this->error("Se encontraron {$filas->count()} diferencias entre existencias y bitácora:");
        $this->table(
            ['medicamento_id', 'origen', 'bitácora (piezas)', 'existencia (piezas)'],
            $filas->map(fn ($f) => [$f->medicamento_id, $f->origen, $f->bitacora, $f->existencia])->all(),
        );

        return self::FAILURE;
    }
}
