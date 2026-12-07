<?php

namespace App\Http\Controllers\Inventario;

use App\Enums\Inventario\EstatusOperacion;
use App\Enums\Inventario\Origen;
use App\Enums\Inventario\TipoOperacion;
use App\Http\Controllers\Controller;
use App\Models\InventarioExistencia;
use App\Models\InventarioMovimiento;
use App\Models\InventarioOperacion;
use App\Models\Medicamento;
use App\Services\Inventario\InventarioService;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;

class InventarioController extends Controller
{
    // Existencias por origen (DONADO por defecto), con búsqueda por nombre
    public function existencias(Request $request)
    {
        $perPage = (int) $request->query('per_page', 15);
        if ($perPage <= 0) {
            $perPage = 15;
        }

        $origen = Origen::tryFrom((string) $request->query('origen', Origen::DONADO->value)) ?? Origen::DONADO;

        $query = InventarioExistencia::query()
            ->join('medicamentos', 'medicamentos.id', '=', 'inventario_existencias.medicamento_id')
            ->where('inventario_existencias.origen', $origen->value)
            ->select('inventario_existencias.*')
            ->with('medicamento:id,nombre,nombre_generico,presentacion,concentracion,unidad,piezas_por_unidad,costo_referencia,controlado,deleted_at')
            ->orderBy('medicamentos.nombre');

        // Por defecto solo lo que tiene existencia; ?con_existencia=0 incluye saldos en cero
        if ($request->boolean('con_existencia', true)) {
            $query->where('inventario_existencias.cantidad_piezas', '>', 0);
        }

        if ($request->filled('buscar')) {
            $buscar = trim((string) $request->query('buscar'));
            $query->where(function ($q) use ($buscar) {
                $q->where('medicamentos.nombre', 'like', "%$buscar%")
                    ->orWhere('medicamentos.nombre_generico', 'like', "%$buscar%");
            });
        }

        $result = $query->paginate($perPage);
        $result->getCollection()->transform(fn ($existencia) => $this->formatoExistencia($existencia->medicamento, $existencia->origen, $existencia->cantidad_piezas));

        return $result;
    }

    // Existencia de un medicamento en ambos orígenes
    public function existenciaMedicamento($medicamentoId)
    {
        $medicamento = Medicamento::withTrashed()->find($medicamentoId);

        if (!$medicamento) {
            return response()->json(['error' => 'Medicamento no encontrado'], 404);
        }

        $saldos = InventarioExistencia::where('medicamento_id', $medicamento->id)->get()->keyBy(fn ($e) => $e->origen->value);

        return response()->json([
            'medicamento' => $medicamento,
            'existencias' => collect(Origen::cases())->map(fn ($origen) => $this->formatoExistencia(
                $medicamento,
                $origen,
                $saldos->get($origen->value)?->cantidad_piezas ?? 0,
            ))->values(),
        ]);
    }

    // Lista de operaciones (entradas, salidas, cancelaciones)
    public function operaciones(Request $request)
    {
        $perPage = (int) $request->query('per_page', 15);
        if ($perPage <= 0) {
            $perPage = 15;
        }

        $validator = Validator::make($request->all(), [
            'desde' => 'nullable|date_format:Y-m-d',
            'hasta' => 'nullable|date_format:Y-m-d',
        ]);

        if ($validator->fails()) {
            return response()->json(['errors' => $validator->errors()], 422);
        }

        $query = InventarioOperacion::query()
            ->with(['usuario:id,name', 'paciente:id,nombre,apellido', 'operacionCancelada:id,folio'])
            ->withCount('movimientos')
            ->withSum('movimientos as piezas_total', 'cantidad_piezas')
            ->withSum('movimientos as valor_referencia_total', 'valor_referencia');

        if ($origen = Origen::tryFrom((string) $request->query('origen'))) {
            $query->where('origen', $origen->value);
        }
        if ($tipo = TipoOperacion::tryFrom((string) $request->query('tipo'))) {
            $query->where('tipo_operacion', $tipo->value);
        }
        if ($estatus = EstatusOperacion::tryFrom((string) $request->query('estatus'))) {
            $query->where('estatus', $estatus->value);
        }
        if ($request->filled('folio')) {
            $query->where('folio', 'like', '%' . trim((string) $request->query('folio')) . '%');
        }
        if ($request->filled('desde')) {
            $query->where('created_at', '>=', $this->inicioDelDia($request->query('desde')));
        }
        if ($request->filled('hasta')) {
            $query->where('created_at', '<', $this->inicioDelDia($request->query('hasta'))->addDay());
        }

        return $query->orderByDesc('id')->paginate($perPage);
    }

    // Detalle de una operación con sus renglones
    public function operacion($id)
    {
        $operacion = InventarioOperacion::with([
            'movimientos.medicamento:id,nombre,presentacion,piezas_por_unidad',
            'usuario:id,name,email',
            'paciente:id,nombre,apellido',
            'consulta:id,paciente_id,fecha_consulta',
            'receta:id,folio_receta,consulta_id',
            'operacionCancelada:id,folio,tipo_operacion',
            'cancelacion.usuario:id,name',
        ])->find($id);

        if (!$operacion) {
            return response()->json(['error' => 'Operación no encontrada'], 404);
        }

        return response()->json($operacion);
    }

    // Kardex: movimientos de la bitácora, del más reciente al más antiguo
    public function movimientos(Request $request)
    {
        $perPage = (int) $request->query('per_page', 25);
        if ($perPage <= 0) {
            $perPage = 25;
        }

        $validator = Validator::make($request->all(), [
            'desde' => 'nullable|date_format:Y-m-d',
            'hasta' => 'nullable|date_format:Y-m-d',
        ]);

        if ($validator->fails()) {
            return response()->json(['errors' => $validator->errors()], 422);
        }

        $query = InventarioMovimiento::query()
            ->with(['operacion:id,folio,tipo_operacion,estatus', 'usuario:id,name', 'medicamento:id,nombre,presentacion,piezas_por_unidad']);

        if ($request->filled('medicamento_id') && is_numeric($request->query('medicamento_id'))) {
            $query->where('medicamento_id', (int) $request->query('medicamento_id'));
        }
        if ($origen = Origen::tryFrom((string) $request->query('origen'))) {
            $query->where('origen', $origen->value);
        }
        if ($request->filled('desde')) {
            $query->where('created_at', '>=', $this->inicioDelDia($request->query('desde')));
        }
        if ($request->filled('hasta')) {
            $query->where('created_at', '<', $this->inicioDelDia($request->query('hasta'))->addDay());
        }

        return $query->orderByDesc('id')->paginate($perPage);
    }

    // Cancelar una operación aplicada (genera movimientos inversos)
    public function cancelar(Request $request, $id, InventarioService $inventario)
    {
        $operacion = InventarioOperacion::find($id);

        if (!$operacion) {
            return response()->json(['error' => 'Operación no encontrada'], 404);
        }

        $validator = Validator::make($request->all(), [
            'motivo' => 'required|string|min:5|max:1000',
        ]);

        if ($validator->fails()) {
            return response()->json(['errors' => $validator->errors()], 422);
        }

        $cancelacion = $inventario->cancelarOperacion($request->authenticated_user, $operacion, $validator->validated()['motivo'], [
            'ip_address' => $request->ip(),
            'dispositivo' => $request->header('Device-Name'),
        ]);

        return response()->json($cancelacion, 201);
    }

    // Reporte mensual de donativos: piezas y valor de referencia (no es ingreso ni utilidad)
    public function reporteMensualDonativos(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'anio' => 'required|integer|min:2020|max:2100',
            'mes' => 'required|integer|min:1|max:12',
        ]);

        if ($validator->fails()) {
            return response()->json(['errors' => $validator->errors()], 422);
        }

        $zona = config('inventario.zona_horaria_reportes');
        $inicio = Carbon::create((int) $request->query('anio'), (int) $request->query('mes'), 1, 0, 0, 0, $zona);
        $fin = $inicio->copy()->addMonth();

        // Solo operaciones aplicadas: una operación cancelada no cuenta en ningún mes
        $filas = InventarioMovimiento::query()
            ->join('inventario_operaciones as op', 'op.id', '=', 'inventario_movimientos.operacion_id')
            ->join('medicamentos as m', 'm.id', '=', 'inventario_movimientos.medicamento_id')
            ->where('op.origen', Origen::DONADO->value)
            ->where('op.estatus', EstatusOperacion::APLICADA->value)
            ->whereIn('op.tipo_operacion', [TipoOperacion::ENTRADA_DONATIVO->value, TipoOperacion::SALIDA_DONATIVO->value])
            ->where('op.created_at', '>=', $inicio->copy()->utc())
            ->where('op.created_at', '<', $fin->copy()->utc())
            ->groupBy('inventario_movimientos.medicamento_id', 'm.nombre', 'm.presentacion', 'm.piezas_por_unidad')
            ->orderBy('m.nombre')
            ->selectRaw("
                inventario_movimientos.medicamento_id,
                m.nombre,
                m.presentacion,
                m.piezas_por_unidad,
                SUM(CASE WHEN op.tipo_operacion = 'ENTRADA_DONATIVO' THEN inventario_movimientos.cantidad_piezas ELSE 0 END) AS entradas_piezas,
                SUM(CASE WHEN op.tipo_operacion = 'ENTRADA_DONATIVO' THEN COALESCE(inventario_movimientos.valor_referencia, 0) ELSE 0 END) AS entradas_valor_referencia,
                SUM(CASE WHEN op.tipo_operacion = 'SALIDA_DONATIVO' THEN -inventario_movimientos.cantidad_piezas ELSE 0 END) AS salidas_piezas,
                SUM(CASE WHEN op.tipo_operacion = 'SALIDA_DONATIVO' THEN COALESCE(inventario_movimientos.valor_referencia, 0) ELSE 0 END) AS salidas_valor_referencia
            ")
            ->get()
            ->map(fn ($fila) => [
                'medicamento_id' => (int) $fila->medicamento_id,
                'nombre' => $fila->nombre,
                'presentacion' => $fila->presentacion,
                'piezas_por_unidad' => (int) $fila->piezas_por_unidad,
                'entradas_piezas' => (int) $fila->entradas_piezas,
                'entradas_valor_referencia' => round((float) $fila->entradas_valor_referencia, 2),
                'salidas_piezas' => (int) $fila->salidas_piezas,
                'salidas_valor_referencia' => round((float) $fila->salidas_valor_referencia, 2),
            ]);

        return response()->json([
            'anio' => (int) $request->query('anio'),
            'mes' => (int) $request->query('mes'),
            'origen' => Origen::DONADO->value,
            'zona_horaria' => $zona,
            'nota' => 'Valor de referencia estimado de donativos; no forma parte de ingresos ni utilidad.',
            'totales' => [
                'entradas_piezas' => $filas->sum('entradas_piezas'),
                'entradas_valor_referencia' => round($filas->sum('entradas_valor_referencia'), 2),
                'salidas_piezas' => $filas->sum('salidas_piezas'),
                'salidas_valor_referencia' => round($filas->sum('salidas_valor_referencia'), 2),
            ],
            'medicamentos' => $filas->values(),
        ]);
    }

    private function formatoExistencia(Medicamento $medicamento, Origen $origen, int $piezas): array
    {
        $piezasPorUnidad = max(1, (int) $medicamento->piezas_por_unidad);

        return [
            'medicamento_id' => $medicamento->id,
            'medicamento' => $medicamento,
            'origen' => $origen->value,
            'cantidad_piezas' => $piezas,
            // Para mostrar "3 cajas + 4 piezas"
            'unidades_completas' => intdiv($piezas, $piezasPorUnidad),
            'piezas_sueltas' => $piezas % $piezasPorUnidad,
            'piezas_por_unidad' => $piezasPorUnidad,
        ];
    }

    // Fecha 'Y-m-d' del filtro, interpretada en la hora local de la clínica y convertida a UTC
    private function inicioDelDia(string $fecha): Carbon
    {
        return Carbon::parse($fecha, config('inventario.zona_horaria_reportes'))->startOfDay()->utc();
    }
}
