<?php

namespace App\Services;

use App\Exceptions\Inventario\OperacionInvalidaException;
use App\Models\Consumible;
use App\Models\MovimientoConsumo;
use Illuminate\Support\Facades\DB;

class InventarioService
{
    /**
     * Registrar movimiento de inventario (entrada, salida, ajuste)
     *
     * @param Consumible|int $consumible  modelo o id del consumible
     * @param string $tipo ('entrada'|'salida'|'ajuste')
     * @param int $cantidad
     * @param array $options (motivo, referencia_tipo, referencia_id, user_id)
     * @return MovimientoConsumo
     * @throws OperacionInvalidaException
     */
    public function registrarMovimiento(Consumible|int $consumible, string $tipo, int $cantidad, array $options = [])
    {
        // El responsable es obligatorio: debe ser el usuario autenticado que hace la operación
        if (empty($options['user_id'])) {
            throw new OperacionInvalidaException('El movimiento requiere el usuario responsable.');
        }

        return DB::transaction(function () use ($consumible, $tipo, $cantidad, $options) {
            // Bloquea el consumible: dos movimientos simultáneos no pueden partir del mismo stock
            $id = $consumible instanceof Consumible ? $consumible->id : $consumible;
            $consumible = Consumible::whereKey($id)->lockForUpdate()->firstOrFail();

            $cantidadAnterior = $consumible->stock_actual;
            $cantidadNueva = $cantidadAnterior;

            if ($tipo === 'entrada') {
                $cantidadNueva += $cantidad;
            } elseif ($tipo === 'salida') {
                if ($cantidad > $cantidadAnterior) {
                    throw new OperacionInvalidaException("No hay suficiente stock de {$consumible->nombre}: disponible {$cantidadAnterior}, solicitado {$cantidad}.");
                }
                $cantidadNueva -= $cantidad;
            } elseif ($tipo === 'ajuste') {
                $cantidadNueva = $cantidad;
            } else {
                throw new OperacionInvalidaException('Tipo de movimiento inválido.');
            }

            // Actualizar stock actual
            $consumible->stock_actual = $cantidadNueva;
            $consumible->save();

            // Registrar movimiento
            $movimiento = MovimientoConsumo::create([
                'consumible_id' => $consumible->id,
                'tipo_movimiento' => $tipo,
                'cantidad' => $cantidad,
                'cantidad_anterior' => $cantidadAnterior,
                'cantidad_nueva' => $cantidadNueva,
                'precio_unitario' => $consumible->precio_unitario_promedio,
                'costo_unitario' => $consumible->costo_unitario_promedio,
                'motivo' => $options['motivo'] ?? null,
                'referencia_tipo' => $options['referencia_tipo'] ?? null,
                'referencia_id' => $options['referencia_id'] ?? null,
                'user_id' => $options['user_id'],
            ]);

            return $movimiento;
        });
    }
}
