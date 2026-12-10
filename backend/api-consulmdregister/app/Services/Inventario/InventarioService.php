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
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Única puerta de escritura del inventario.
 *
 * La existencia se lleva por lote (medicamento + origen + lote + caducidad). Cada operación corre en
 * una transacción: el folio y todos los lotes del medicamento/origen se bloquean (SELECT ... FOR UPDATE)
 * antes de escribir, así dos usuarios no pueden entregar las mismas últimas piezas. Los movimientos
 * nunca se editan ni se borran; un error se corrige cancelando la operación.
 */
class InventarioService
{
    /**
     * Entrada de medicamento donado. Lote y caducidad son obligatorios; el valor de referencia se
     * calcula con el costo del catálogo (no se captura).
     *
     * @param  array<int, array{medicamento_id: int, unidad_captura: string, cantidad: int, lote: string, fecha_caducidad: string}>  $renglones
     * @param  array{donante_id: int, documento_referencia?: ?string, fecha_recepcion?: ?string, observaciones?: ?string, ip_address?: ?string, dispositivo?: ?string}  $datos
     */
    public function registrarEntradaDonativo(User $usuario, array $renglones, array $datos): InventarioOperacion
    {
        if (empty($datos['donante_id'])) {
            throw new OperacionInvalidaException('La entrada de donativo requiere el donante.');
        }

        return DB::transaction(function () use ($usuario, $renglones, $datos) {
            $operacion = $this->crearOperacion(TipoOperacion::ENTRADA_DONATIVO, Origen::DONADO, $usuario, $datos);
            $hoy = $this->hoy();

            foreach ($this->ordenarPorMedicamento($renglones) as $renglon) {
                $medicamento = Medicamento::findOrFail($renglon['medicamento_id']);
                $unidad = UnidadCaptura::from($renglon['unidad_captura']);
                $cantidad = (int) $renglon['cantidad'];
                $piezas = $this->aPiezas($medicamento, $unidad, $cantidad);
                $lote = $this->normalizarLote($renglon['lote']);
                $caducidad = Carbon::parse($renglon['fecha_caducidad'])->toDateString();

                if ($caducidad < $hoy) {
                    throw new OperacionInvalidaException("El lote {$lote} de {$medicamento->nombre} está caducado ({$caducidad}); no se puede ingresar.");
                }

                $lotes = $this->bloquearLotes($medicamento->id, Origen::DONADO);
                $existencia = $lotes->first(fn ($e) => $e->lote === $lote && $e->fecha_caducidad->toDateString() === $caducidad);
                if (!$existencia) {
                    $existencia = $this->crearLote($medicamento->id, Origen::DONADO, $lote, $caducidad);
                    $lotes->push($existencia);
                }

                $costo = $medicamento->costo_referencia;
                $this->aplicarMovimiento($operacion, $medicamento, $existencia, $lotes, TipoMovimiento::ENTRADA, $piezas, [
                    'unidad_captura' => $unidad,
                    'cantidad_capturada' => $cantidad,
                    'piezas_por_unidad' => $medicamento->piezas_por_unidad ?? 1,
                    'costo_referencia_unitario' => $costo,
                    'valor_referencia' => $this->valorReferencia($costo, $piezas, $medicamento->piezas_por_unidad),
                ]);
            }

            return $operacion->load('movimientos.medicamento', 'donante');
        });
    }

    /**
     * Salida de medicamento donado. Con receta, el paciente sale de la receta; sin receta, el paciente
     * o beneficiario es obligatorio. Los controlados exigen receta. Sin lote indicado, se toma primero
     * el lote vigente que caduca antes (FEFO); los lotes caducados nunca salen.
     *
     * @param  array<int, array{medicamento_id: int, cantidad: int, unidad_captura?: ?string, existencia_id?: ?int, receta_item_id?: ?string}>  $renglones
     * @param  array{consulta_id?: ?int, receta_medica_id?: ?int, paciente_id?: ?int, observaciones?: ?string, ip_address?: ?string, dispositivo?: ?string}  $datos
     */
    public function registrarSalidaDonativo(User $usuario, array $renglones, array $datos = []): InventarioOperacion
    {
        return DB::transaction(function () use ($usuario, $renglones, $datos) {
            [$datos, $receta] = $this->resolverVinculoClinico($datos);

            if (empty($datos['paciente_id'])) {
                throw new OperacionInvalidaException('Indique el paciente o beneficiario: es obligatorio en una salida sin receta.');
            }

            $operacion = $this->crearOperacion(TipoOperacion::SALIDA_DONATIVO, Origen::DONADO, $usuario, $datos);

            foreach ($this->ordenarPorMedicamento($renglones) as $renglon) {
                // Se permite entregar la existencia de un medicamento dado de baja del catálogo
                $medicamento = Medicamento::withTrashed()->findOrFail($renglon['medicamento_id']);
                $unidad = UnidadCaptura::from($renglon['unidad_captura'] ?? UnidadCaptura::PIEZA->value);
                $cantidad = (int) $renglon['cantidad'];

                if (!in_array($unidad->value, config('inventario.unidades_salida', ['PIEZA']), true)) {
                    throw new OperacionInvalidaException('La salida solo se registra en piezas.');
                }
                if ($medicamento->controlado && !$receta) {
                    throw new OperacionInvalidaException("{$medicamento->nombre} es un medicamento controlado: solo se entrega con receta.");
                }

                [$itemId, $itemNombre, $esEquivalente] = $this->renglonReceta($receta, $renglon['receta_item_id'] ?? null, $medicamento);
                $piezas = $this->aPiezas($medicamento, $unidad, $cantidad);
                $lotes = $this->bloquearLotes($medicamento->id, Origen::DONADO);
                $partes = $this->asignarLotes($medicamento, $lotes, $piezas, $renglon['existencia_id'] ?? null);
                $costo = $medicamento->costo_referencia;

                foreach ($partes as [$existencia, $piezasLote]) {
                    // Si la salida se reparte entre lotes, cada renglón queda en piezas
                    $unaParte = count($partes) === 1;
                    $this->aplicarMovimiento($operacion, $medicamento, $existencia, $lotes, TipoMovimiento::SALIDA, -$piezasLote, [
                        'unidad_captura' => $unaParte ? $unidad : UnidadCaptura::PIEZA,
                        'cantidad_capturada' => $unaParte ? $cantidad : $piezasLote,
                        'piezas_por_unidad' => $medicamento->piezas_por_unidad ?? 1,
                        'costo_referencia_unitario' => $costo,
                        'valor_referencia' => $this->valorReferencia($costo, $piezasLote, $medicamento->piezas_por_unidad),
                        'receta_item_id' => $itemId,
                        'receta_item_nombre' => $itemNombre,
                        'es_equivalente' => $esEquivalente,
                    ]);
                }
            }

            return $operacion->load('movimientos.medicamento');
        });
    }

    /**
     * Anula una operación generando movimientos inversos, en el mismo lote, ligados a los originales.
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
                'donante_id' => $original->donante_id,
                'consulta_id' => $original->consulta_id,
                'receta_medica_id' => $original->receta_medica_id,
                'paciente_id' => $original->paciente_id,
                'observaciones' => $motivo,
                'ip_address' => $datos['ip_address'] ?? null,
                'dispositivo' => $datos['dispositivo'] ?? null,
            ], $original);

            $movimientos = $original->movimientos()->with('medicamento')->orderBy('medicamento_id')->orderBy('id')->get();
            foreach ($movimientos as $movimiento) {
                $lotes = $this->bloquearLotes($movimiento->medicamento_id, $original->origen);
                $existencia = $lotes->firstWhere('id', $movimiento->existencia_id);

                // Revertir una entrada exige que sus piezas sigan en el lote
                if ($existencia->cantidad_piezas - $movimiento->cantidad_piezas < 0) {
                    throw new ExistenciaInsuficienteException(
                        $movimiento->medicamento,
                        $original->origen,
                        $existencia->cantidad_piezas,
                        $movimiento->cantidad_piezas,
                        "No se puede cancelar {$original->folio}: ya salieron piezas del lote {$existencia->lote} de {$movimiento->medicamento->nombre} (quedan {$existencia->cantidad_piezas} de {$movimiento->cantidad_piezas}).",
                    );
                }

                $this->aplicarMovimiento($cancelacion, $movimiento->medicamento, $existencia, $lotes, TipoMovimiento::CANCELACION, -$movimiento->cantidad_piezas, [
                    'unidad_captura' => $movimiento->unidad_captura,
                    'cantidad_capturada' => $movimiento->cantidad_capturada,
                    'piezas_por_unidad' => $movimiento->piezas_por_unidad,
                    'costo_referencia_unitario' => $movimiento->costo_referencia_unitario,
                    'valor_referencia' => $movimiento->valor_referencia,
                    'receta_item_id' => $movimiento->receta_item_id,
                    'receta_item_nombre' => $movimiento->receta_item_nombre,
                    'es_equivalente' => $movimiento->es_equivalente,
                    'movimiento_cancelado_id' => $movimiento->id,
                ]);
            }

            $original->update(['estatus' => EstatusOperacion::CANCELADA]);

            return $cancelacion->load('movimientos.medicamento', 'operacionCancelada');
        });
    }

    /**
     * Escribe un renglón de la bitácora y actualiza el saldo del lote. $lotes son todos los lotes
     * bloqueados del medicamento/origen (incluye $existencia) y dan la existencia total antes y después.
     */
    private function aplicarMovimiento(InventarioOperacion $operacion, Medicamento $medicamento, InventarioExistencia $existencia, Collection $lotes, TipoMovimiento $tipo, int $deltaPiezas, array $detalle): InventarioMovimiento
    {
        $totalAnterior = (int) $lotes->sum('cantidad_piezas');
        $loteAnterior = $existencia->cantidad_piezas;
        $loteNueva = $loteAnterior + $deltaPiezas;

        if ($loteNueva < 0) {
            throw new ExistenciaInsuficienteException($medicamento, $operacion->origen, $loteAnterior, -$deltaPiezas);
        }

        $movimiento = InventarioMovimiento::create($detalle + [
            'operacion_id' => $operacion->id,
            'medicamento_id' => $medicamento->id,
            'existencia_id' => $existencia->id,
            'origen' => $operacion->origen,
            'tipo_movimiento' => $tipo,
            'lote' => $existencia->lote,
            'fecha_caducidad' => $existencia->fecha_caducidad->toDateString(),
            'cantidad_piezas' => $deltaPiezas,
            'existencia_anterior' => $totalAnterior,
            'existencia_nueva' => $totalAnterior + $deltaPiezas,
            'existencia_lote_anterior' => $loteAnterior,
            'existencia_lote_nueva' => $loteNueva,
            'user_id' => $operacion->user_id,
        ]);

        // Misma instancia que está en $lotes: el siguiente cálculo del total ya la ve actualizada
        $existencia->update(['cantidad_piezas' => $loteNueva]);

        return $movimiento;
    }

    /**
     * Reparte las piezas entre los lotes vigentes, primero el que caduca antes (FEFO), o toma solo el
     * lote indicado. Devuelve [[InventarioExistencia, piezas], ...].
     */
    private function asignarLotes(Medicamento $medicamento, Collection $lotes, int $piezas, ?int $existenciaId): array
    {
        $hoy = $this->hoy();
        $vigente = fn ($lote) => $lote->fecha_caducidad->toDateString() >= $hoy;

        if ($existenciaId) {
            $elegido = $lotes->firstWhere('id', $existenciaId);
            if (!$elegido) {
                throw new OperacionInvalidaException("El lote indicado no corresponde a {$medicamento->nombre} donado.");
            }
            if (!$vigente($elegido)) {
                throw new OperacionInvalidaException("El lote {$elegido->lote} de {$medicamento->nombre} está caducado; no se puede entregar.");
            }
            $candidatos = collect([$elegido]);
        } else {
            // bloquearLotes ya los ordena por caducidad
            $candidatos = $lotes->filter(fn ($lote) => $lote->cantidad_piezas > 0 && $vigente($lote));
        }

        $resto = $piezas;
        $partes = [];
        foreach ($candidatos as $lote) {
            if ($resto <= 0) {
                break;
            }
            $toma = min($resto, $lote->cantidad_piezas);
            if ($toma > 0) {
                $partes[] = [$lote, $toma];
                $resto -= $toma;
            }
        }

        if ($resto > 0) {
            throw new ExistenciaInsuficienteException($medicamento, Origen::DONADO, $piezas - $resto, $piezas);
        }

        return $partes;
    }

    // Todos los lotes del medicamento/origen, bloqueados y ordenados por caducidad (FEFO)
    private function bloquearLotes(int $medicamentoId, Origen $origen): Collection
    {
        return InventarioExistencia::query()
            ->where('medicamento_id', $medicamentoId)
            ->where('origen', $origen)
            ->orderBy('fecha_caducidad')
            ->orderBy('id')
            ->lockForUpdate()
            ->get();
    }

    private function crearLote(int $medicamentoId, Origen $origen, string $lote, string $caducidad): InventarioExistencia
    {
        $existencia = InventarioExistencia::query()->createOrFirst(
            ['medicamento_id' => $medicamentoId, 'origen' => $origen, 'lote' => $lote, 'fecha_caducidad' => $caducidad],
            ['cantidad_piezas' => 0],
        );

        return InventarioExistencia::whereKey($existencia->id)->lockForUpdate()->firstOrFail();
    }

    private function crearOperacion(TipoOperacion $tipo, Origen $origen, User $usuario, array $datos, ?InventarioOperacion $cancelada = null): InventarioOperacion
    {
        return InventarioOperacion::create([
            'uuid' => (string) Str::uuid(),
            'folio' => $this->siguienteFolio($tipo),
            'tipo_operacion' => $tipo,
            'origen' => $origen,
            'estatus' => EstatusOperacion::APLICADA,
            'donante_id' => $datos['donante_id'] ?? null,
            'documento_referencia' => $datos['documento_referencia'] ?? null,
            'fecha_recepcion' => $datos['fecha_recepcion'] ?? null,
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
     * y rechaza vínculos que no coinciden. Devuelve [datos, receta|null].
     */
    private function resolverVinculoClinico(array $datos): array
    {
        $recetaId = $datos['receta_medica_id'] ?? null;
        $consultaId = $datos['consulta_id'] ?? null;
        $pacienteId = $datos['paciente_id'] ?? null;
        $receta = null;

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

        return [array_merge($datos, [
            'receta_medica_id' => $recetaId,
            'consulta_id' => $consultaId,
            'paciente_id' => $pacienteId,
        ]), $receta];
    }

    /**
     * Liga el renglón de salida con el medicamento recetado. Un renglón recetado fuera de catálogo
     * (id UUID) o un medicamento distinto al recetado se marca como equivalente. Los controlados deben
     * corresponder a un renglón de la receta. Devuelve [receta_item_id, nombre recetado, es_equivalente].
     */
    private function renglonReceta(?RecetaMedica $receta, ?string $itemId, Medicamento $medicamento): array
    {
        if (!$receta) {
            if ($itemId !== null && $itemId !== '') {
                throw new OperacionInvalidaException('Un renglón de receta solo se indica en una salida con receta.');
            }

            return [null, null, false];
        }

        if ($itemId === null || $itemId === '') {
            if ($medicamento->controlado) {
                throw new OperacionInvalidaException("{$medicamento->nombre} es controlado: indique el renglón de la receta que lo prescribe.");
            }

            return [null, null, false];
        }

        $item = collect($receta->medicamentos ?? [])->first(fn ($m) => is_array($m) && (string) ($m['id'] ?? '') === $itemId);
        if (!$item) {
            throw new OperacionInvalidaException("El renglón {$itemId} no existe en la receta {$receta->folio_receta}.");
        }

        $mismoDelCatalogo = ctype_digit($itemId) && (int) $itemId === (int) $medicamento->id;

        return [$itemId, Str::limit((string) ($item['nombre'] ?? ''), 255, ''), !$mismoDelCatalogo];
    }

    /**
     * Ordena por medicamento para que las transacciones simultáneas bloqueen los lotes
     * siempre en el mismo orden (evita deadlocks).
     */
    private function ordenarPorMedicamento(array $renglones): array
    {
        return collect($renglones)->sortBy('medicamento_id')->values()->all();
    }

    private function aPiezas(Medicamento $medicamento, UnidadCaptura $unidad, int $cantidad): int
    {
        if ($unidad === UnidadCaptura::PIEZA) {
            return $cantidad;
        }
        if (!$medicamento->piezas_por_unidad) {
            throw new OperacionInvalidaException("Capture primero las piezas por presentación de {$medicamento->nombre} en el catálogo.");
        }

        return $cantidad * $medicamento->piezas_por_unidad;
    }

    // Mayúsculas y sin espacios extra: la comparación en MySQL no distingue mayúsculas
    private function normalizarLote(string $lote): string
    {
        return Str::upper(trim(preg_replace('/\s+/', ' ', $lote)));
    }

    private function hoy(): string
    {
        return Carbon::now(config('inventario.zona_horaria'))->toDateString();
    }

    // Valor estimado de las piezas a partir del costo de referencia por presentación
    private function valorReferencia(float|string|null $costoPorUnidad, int $piezas, ?int $piezasPorUnidad): ?float
    {
        if ($costoPorUnidad === null || !$piezasPorUnidad) {
            return null;
        }

        return round((float) $costoPorUnidad * $piezas / $piezasPorUnidad, 2);
    }
}
