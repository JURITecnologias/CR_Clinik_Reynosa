<?php

namespace App\Services\Inventario;

use App\Enums\Inventario\EstatusOperacion;
use App\Enums\Inventario\Origen;
use App\Enums\Inventario\TipoMovimiento;
use App\Enums\Inventario\TipoOperacion;
use App\Enums\Inventario\UnidadCaptura;
use App\Exceptions\Inventario\ExistenciaInsuficienteException;
use App\Exceptions\Inventario\OperacionInvalidaException;
use App\Models\ConfiguracionSistema;
use App\Models\Consulta;
use App\Models\InventarioExistencia;
use App\Models\InventarioMovimiento;
use App\Models\InventarioOperacion;
use App\Models\Medicamento;
use App\Models\RecetaMedica;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Única puerta de escritura del inventario.
 *
 * Cada operación corre en una transacción: el folio y cada saldo de
 * inventario_existencias se bloquean (SELECT ... FOR UPDATE) antes de escribir,
 * así dos usuarios no pueden entregar las mismas últimas piezas. Los movimientos
 * nunca se editan ni se borran; un error se corrige cancelando la operación.
 */
class InventarioService
{
    /**
     * @param  array<int, array{medicamento_id: int, unidad_captura: string, cantidad: int, costo_referencia_unitario?: float|string|null}>  $renglones
     * @param  array{observaciones?: ?string, ip_address?: ?string, dispositivo?: ?string}  $datos
     */
    public function registrarEntradaDonativo(User $usuario, array $renglones, array $datos = []): InventarioOperacion
    {
        return DB::transaction(function () use ($usuario, $renglones, $datos) {
            $operacion = $this->crearOperacion(TipoOperacion::ENTRADA_DONATIVO, Origen::DONADO, $usuario, $datos);

            foreach ($this->ordenarPorMedicamento($renglones) as $renglon) {
                $medicamento = Medicamento::findOrFail($renglon['medicamento_id']);
                $unidad = UnidadCaptura::from($renglon['unidad_captura']);
                $piezas = $this->aPiezas($medicamento, $unidad, (int) $renglon['cantidad']);
                // Si no se captura, se usa el costo de referencia del catálogo
                $costo = $renglon['costo_referencia_unitario'] ?? $medicamento->costo_referencia;

                $this->aplicarMovimiento($operacion, $medicamento, TipoMovimiento::ENTRADA, $piezas, [
                    'unidad_captura' => $unidad,
                    'cantidad_capturada' => (int) $renglon['cantidad'],
                    'piezas_por_unidad' => $this->piezasPorUnidad($medicamento),
                    'costo_referencia_unitario' => $costo,
                    'valor_referencia' => $this->valorReferencia($costo, $piezas, $this->piezasPorUnidad($medicamento)),
                ]);
            }

            return $operacion->load('movimientos.medicamento');
        });
    }

    /**
     * Salida de medicamento donado, con o sin consulta/receta. Solo descuenta existencias DONADO.
     *
     * @param  array<int, array{medicamento_id: int, unidad_captura: string, cantidad: int}>  $renglones
     * @param  array{consulta_id?: ?int, receta_medica_id?: ?int, paciente_id?: ?int, observaciones?: ?string, ip_address?: ?string, dispositivo?: ?string}  $datos
     */
    public function registrarSalidaDonativo(User $usuario, array $renglones, array $datos = []): InventarioOperacion
    {
        return DB::transaction(function () use ($usuario, $renglones, $datos) {
            $datos = $this->resolverVinculoClinico($datos);
            $operacion = $this->crearOperacion(TipoOperacion::SALIDA_DONATIVO, Origen::DONADO, $usuario, $datos);

            foreach ($this->ordenarPorMedicamento($renglones) as $renglon) {
                // Se permite entregar la existencia de un medicamento dado de baja del catálogo
                $medicamento = Medicamento::withTrashed()->findOrFail($renglon['medicamento_id']);
                $unidad = UnidadCaptura::from($renglon['unidad_captura']);
                $piezas = $this->aPiezas($medicamento, $unidad, (int) $renglon['cantidad']);
                // Lo entregado se valora con el costo de referencia vigente del catálogo
                $costo = $medicamento->costo_referencia;

                $this->aplicarMovimiento($operacion, $medicamento, TipoMovimiento::SALIDA, -$piezas, [
                    'unidad_captura' => $unidad,
                    'cantidad_capturada' => (int) $renglon['cantidad'],
                    'piezas_por_unidad' => $this->piezasPorUnidad($medicamento),
                    'costo_referencia_unitario' => $costo,
                    'valor_referencia' => $this->valorReferencia($costo, $piezas, $this->piezasPorUnidad($medicamento)),
                ]);
            }

            return $operacion->load('movimientos.medicamento');
        });
    }

    /**
     * Anula una operación generando movimientos inversos ligados a los originales.
     *
     * @param  array{ip_address?: ?string, dispositivo?: ?string}  $datos
     */
    public function cancelarOperacion(User $usuario, InventarioOperacion $operacion, string $motivo, array $datos = []): InventarioOperacion
    {
        return DB::transaction(function () use ($usuario, $operacion, $motivo, $datos) {
            // Bloquea la operación original para que dos cancelaciones simultáneas no la anulen dos veces
            $original = InventarioOperacion::whereKey($operacion->id)->lockForUpdate()->firstOrFail();

            if ($original->tipo_operacion === TipoOperacion::CANCELACION) {
                throw new OperacionInvalidaException('Una cancelación no se puede cancelar.');
            }
            if ($original->estatus === EstatusOperacion::CANCELADA) {
                throw new OperacionInvalidaException("La operación {$original->folio} ya está cancelada.");
            }

            $cancelacion = $this->crearOperacion(TipoOperacion::CANCELACION, $original->origen, $usuario, [
                'consulta_id' => $original->consulta_id,
                'receta_medica_id' => $original->receta_medica_id,
                'paciente_id' => $original->paciente_id,
                'observaciones' => $motivo,
                'ip_address' => $datos['ip_address'] ?? null,
                'dispositivo' => $datos['dispositivo'] ?? null,
            ], $original);

            $movimientos = $original->movimientos()->with('medicamento')->orderBy('medicamento_id')->orderBy('id')->get();
            foreach ($movimientos as $movimiento) {
                $this->aplicarMovimiento($cancelacion, $movimiento->medicamento, TipoMovimiento::CANCELACION, -$movimiento->cantidad_piezas, [
                    'unidad_captura' => $movimiento->unidad_captura,
                    'cantidad_capturada' => $movimiento->cantidad_capturada,
                    'piezas_por_unidad' => $movimiento->piezas_por_unidad,
                    'costo_referencia_unitario' => $movimiento->costo_referencia_unitario,
                    'valor_referencia' => $movimiento->valor_referencia,
                    'movimiento_cancelado_id' => $movimiento->id,
                ]);
            }

            $original->update(['estatus' => EstatusOperacion::CANCELADA]);

            return $cancelacion->load('movimientos.medicamento', 'operacionCancelada');
        });
    }

    /**
     * Escribe un renglón de la bitácora y actualiza el saldo bloqueado del medicamento/origen.
     */
    private function aplicarMovimiento(InventarioOperacion $operacion, Medicamento $medicamento, TipoMovimiento $tipo, int $deltaPiezas, array $detalle): InventarioMovimiento
    {
        $existencia = $this->bloquearExistencia($medicamento->id, $operacion->origen);
        $anterior = $existencia->cantidad_piezas;
        $nueva = $anterior + $deltaPiezas;

        if ($nueva < 0) {
            throw new ExistenciaInsuficienteException($medicamento, $operacion->origen, $anterior, -$deltaPiezas);
        }

        $movimiento = InventarioMovimiento::create($detalle + [
            'operacion_id' => $operacion->id,
            'medicamento_id' => $medicamento->id,
            'origen' => $operacion->origen,
            'tipo_movimiento' => $tipo,
            'cantidad_piezas' => $deltaPiezas,
            'existencia_anterior' => $anterior,
            'existencia_nueva' => $nueva,
            'user_id' => $operacion->user_id,
        ]);

        $existencia->update([
            'cantidad_piezas' => $nueva,
            'ultimo_movimiento_id' => $movimiento->id,
        ]);

        return $movimiento;
    }

    private function bloquearExistencia(int $medicamentoId, Origen $origen): InventarioExistencia
    {
        $existencia = $this->buscarExistenciaBloqueada($medicamentoId, $origen);
        if ($existencia) {
            return $existencia;
        }

        // Primer movimiento de este medicamento/origen: crea el saldo en 0 (tolerando una creación simultánea)
        InventarioExistencia::query()->createOrFirst(
            ['medicamento_id' => $medicamentoId, 'origen' => $origen],
            ['cantidad_piezas' => 0],
        );

        return $this->buscarExistenciaBloqueada($medicamentoId, $origen);
    }

    private function buscarExistenciaBloqueada(int $medicamentoId, Origen $origen): ?InventarioExistencia
    {
        return InventarioExistencia::query()
            ->where('medicamento_id', $medicamentoId)
            ->where('origen', $origen)
            ->lockForUpdate()
            ->first();
    }

    private function crearOperacion(TipoOperacion $tipo, Origen $origen, User $usuario, array $datos, ?InventarioOperacion $cancelada = null): InventarioOperacion
    {
        return InventarioOperacion::create([
            'uuid' => (string) Str::uuid(),
            'folio' => $this->siguienteFolio($tipo),
            'tipo_operacion' => $tipo,
            'origen' => $origen,
            'estatus' => EstatusOperacion::APLICADA,
            'consulta_id' => $datos['consulta_id'] ?? null,
            'receta_medica_id' => $datos['receta_medica_id'] ?? null,
            'paciente_id' => $datos['paciente_id'] ?? null,
            'operacion_cancelada_id' => $cancelada?->id,
            'observaciones' => $datos['observaciones'] ?? null,
            // Responsable: siempre el usuario autenticado, nunca un user_id enviado por el front
            'user_id' => $usuario->id,
            'ip_address' => $datos['ip_address'] ?? null,
            'dispositivo' => isset($datos['dispositivo']) ? Str::limit($datos['dispositivo'], 255, '') : null,
        ]);
    }

    /**
     * Folio consecutivo por tipo de operación (ED-000001, SD-000001, CA-000001), guardado en
     * configuracion_sistema como el folio de órdenes clínicas, pero bloqueado dentro de la transacción.
     */
    private function siguienteFolio(TipoOperacion $tipo): string
    {
        $variable = 'folio_inventario_' . strtolower($tipo->value);

        $config = ConfiguracionSistema::where('variable', $variable)->lockForUpdate()->first();
        if (!$config) {
            $config = ConfiguracionSistema::create([
                'variable' => $variable,
                'valor' => '1',
                'descripcion' => "Siguiente folio de inventario ({$tipo->value})",
                'tipo' => 'integer',
            ]);
        }

        $numero = (int) $config->valor;
        $config->update(['valor' => (string) ($numero + 1)]);

        return sprintf('%s-%06d', $tipo->prefijoFolio(), $numero);
    }

    /**
     * Completa consulta y paciente a partir de la receta (o el paciente a partir de la consulta)
     * y rechaza vínculos que no coinciden.
     */
    private function resolverVinculoClinico(array $datos): array
    {
        $recetaId = $datos['receta_medica_id'] ?? null;
        $consultaId = $datos['consulta_id'] ?? null;
        $pacienteId = $datos['paciente_id'] ?? null;

        if ($recetaId) {
            $receta = RecetaMedica::findOrFail($recetaId);
            if ($consultaId && (int) $consultaId !== (int) $receta->consulta_id) {
                throw new OperacionInvalidaException('La receta no pertenece a la consulta indicada.');
            }
            $consultaId = $receta->consulta_id;
        }

        if ($consultaId) {
            $consulta = Consulta::findOrFail($consultaId);
            if ($pacienteId && (int) $pacienteId !== (int) $consulta->paciente_id) {
                throw new OperacionInvalidaException('El paciente no corresponde a la consulta o receta indicada.');
            }
            $pacienteId = $consulta->paciente_id;
        }

        return array_merge($datos, [
            'receta_medica_id' => $recetaId,
            'consulta_id' => $consultaId,
            'paciente_id' => $pacienteId,
        ]);
    }

    /**
     * Ordena por medicamento para que las transacciones simultáneas bloqueen los saldos
     * siempre en el mismo orden (evita deadlocks).
     */
    private function ordenarPorMedicamento(array $renglones): array
    {
        return collect($renglones)->sortBy('medicamento_id')->values()->all();
    }

    private function aPiezas(Medicamento $medicamento, UnidadCaptura $unidad, int $cantidad): int
    {
        return $unidad === UnidadCaptura::UOM ? $cantidad * $this->piezasPorUnidad($medicamento) : $cantidad;
    }

    private function piezasPorUnidad(Medicamento $medicamento): int
    {
        return max(1, (int) $medicamento->piezas_por_unidad);
    }

    // Valor estimado de las piezas a partir del costo de referencia por UoM
    private function valorReferencia(float|string|null $costoPorUnidad, int $piezas, int $piezasPorUnidad): ?float
    {
        if ($costoPorUnidad === null) {
            return null;
        }

        return round((float) $costoPorUnidad * $piezas / $piezasPorUnidad, 2);
    }
}
