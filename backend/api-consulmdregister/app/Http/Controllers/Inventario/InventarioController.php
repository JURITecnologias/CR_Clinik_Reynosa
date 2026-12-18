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
use App\Models\RecetaMedica;
use App\Services\Inventario\InventarioService;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

class InventarioController extends Controller
{
    // Existencias por medicamento (suma de sus lotes), origen DONADO por defecto
    public function existencias(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'estado' => 'nullable|in:por-caducar,caducado',
        ]);

        if ($validator->fails()) {
            return response()->json(['errors' => $validator->errors()], 422);
        }

        $perPage = (int) $request->query('per_page', 15);
        if ($perPage <= 0) {
            $perPage = 15;
        }

        $origen = Origen::tryFrom((string) $request->query('origen', Origen::DONADO->value)) ?? Origen::DONADO;
        $hoy = $this->hoy();
        $limite = $this->limitePorCaducar();

        $query = DB::table('inventario_existencias as e')
            ->join('medicamentos as m', 'm.id', '=', 'e.medicamento_id')
            ->where('e.origen', $origen->value)
            ->groupBy('e.medicamento_id', 'm.nombre', 'm.presentacion', 'm.piezas_por_unidad', 'm.costo_referencia', 'm.controlado', 'm.deleted_at')
            ->selectRaw("
                e.medicamento_id,
                m.nombre,
                m.presentacion,
                m.piezas_por_unidad,
                m.costo_referencia,
                m.controlado,
                m.deleted_at,
                SUM(CASE WHEN e.fecha_caducidad >= ? THEN e.cantidad_piezas ELSE 0 END) AS disponible_piezas,
                SUM(CASE WHEN e.fecha_caducidad < ? THEN e.cantidad_piezas ELSE 0 END) AS caducado_piezas,
                SUM(CASE WHEN e.cantidad_piezas > 0 THEN 1 ELSE 0 END) AS lotes,
                MIN(CASE WHEN e.fecha_caducidad >= ? AND e.cantidad_piezas > 0 THEN e.fecha_caducidad END) AS proxima_caducidad
            ", [$hoy, $hoy, $hoy])
            ->orderBy('m.nombre');

        // Por defecto solo lo que tiene piezas; ?con_existencia=0 incluye saldos en cero
        if ($request->boolean('con_existencia', true)) {
            $query->havingRaw('SUM(e.cantidad_piezas) > 0');
        }
        if ($request->query('estado') === 'por-caducar') {
            $query->havingRaw('MIN(CASE WHEN e.fecha_caducidad >= ? AND e.cantidad_piezas > 0 THEN e.fecha_caducidad END) <= ?', [$hoy, $limite]);
        }
        if ($request->query('estado') === 'caducado') {
            $query->havingRaw('SUM(CASE WHEN e.fecha_caducidad < ? THEN e.cantidad_piezas ELSE 0 END) > 0', [$hoy]);
        }
        if ($request->filled('buscar')) {
            $buscar = trim((string) $request->query('buscar'));
            $query->where(function ($q) use ($buscar) {
                $q->where('m.nombre', 'like', "%$buscar%")
                    ->orWhere('m.nombre_generico', 'like', "%$buscar%")
                    ->orWhereExists(function ($c) use ($buscar) {
                        $c->from('medicamento_codigos_barras as cb')
                            ->whereColumn('cb.medicamento_id', 'e.medicamento_id')
                            ->where('cb.codigo', $buscar);
                    });
            });
        }

        $result = $query->paginate($perPage);
        $result->getCollection()->transform(function ($fila) use ($origen, $limite) {
            $disponible = (int) $fila->disponible_piezas;

            return [
                'medicamento_id' => (int) $fila->medicamento_id,
                'medicamento' => [
                    'id' => (int) $fila->medicamento_id,
                    'nombre' => $fila->nombre,
                    'presentacion' => $fila->presentacion,
                    'piezas_por_unidad' => $fila->piezas_por_unidad !== null ? (int) $fila->piezas_por_unidad : null,
                    'costo_referencia' => $fila->costo_referencia,
                    'controlado' => (bool) $fila->controlado,
                    'dado_de_baja' => $fila->deleted_at !== null,
                ],
                'origen' => $origen->value,
                'disponible_piezas' => $disponible,
                'caducado_piezas' => (int) $fila->caducado_piezas,
                'lotes' => (int) $fila->lotes,
                'proxima_caducidad' => $fila->proxima_caducidad,
                'por_caducar' => $fila->proxima_caducidad !== null && $fila->proxima_caducidad <= $limite,
            ] + $this->desglose($disponible, $fila->piezas_por_unidad) + [
                'valor_referencia' => $this->valor($fila->costo_referencia, $disponible, $fila->piezas_por_unidad),
            ];
        });

        return $result;
    }

    // Existencia de un medicamento por origen, con el detalle de sus lotes
    public function existenciaMedicamento($medicamentoId)
    {
        $medicamento = Medicamento::withTrashed()->find($medicamentoId);

        if (!$medicamento) {
            return response()->json(['error' => 'Medicamento no encontrado'], 404);
        }

        $lotes = InventarioExistencia::where('medicamento_id', $medicamento->id)
            ->orderBy('fecha_caducidad')->orderBy('id')->get()
            ->groupBy(fn ($e) => $e->origen->value);

        return response()->json([
            'medicamento' => $medicamento,
            'existencias' => collect(Origen::cases())->map(function ($origen) use ($lotes, $medicamento) {
                $delOrigen = $lotes->get($origen->value, collect());
                $detalle = $delOrigen->map(fn ($lote) => $this->formatoLote($lote))->values();
                $disponible = $detalle->where('estado', '!=', 'caducado')->sum('cantidad_piezas');

                return [
                    'origen' => $origen->value,
                    'disponible_piezas' => $disponible,
                    'caducado_piezas' => $detalle->where('estado', 'caducado')->sum('cantidad_piezas'),
                    'lotes' => $detalle->where('cantidad_piezas', '>', 0)->values(),
                ] + $this->desglose($disponible, $medicamento->piezas_por_unidad);
            })->values(),
        ]);
    }

    // Lotes con existencia; ?estado=por-caducar|caducado para alertas
    public function lotes(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'estado' => 'nullable|in:vigente,por-caducar,caducado',
            'medicamento_id' => 'nullable|integer',
        ]);

        if ($validator->fails()) {
            return response()->json(['errors' => $validator->errors()], 422);
        }

        $perPage = (int) $request->query('per_page', 25);
        if ($perPage <= 0) {
            $perPage = 25;
        }

        $origen = Origen::tryFrom((string) $request->query('origen', Origen::DONADO->value)) ?? Origen::DONADO;
        $hoy = $this->hoy();
        $limite = $this->limitePorCaducar();

        $query = InventarioExistencia::query()
            ->with('medicamento:id,nombre,presentacion,piezas_por_unidad,controlado,deleted_at')
            ->where('origen', $origen->value)
            ->where('cantidad_piezas', '>', 0)
            ->orderBy('fecha_caducidad')
            ->orderBy('id');

        if ($request->filled('medicamento_id')) {
            $query->where('medicamento_id', (int) $request->query('medicamento_id'));
        }
        match ($request->query('estado')) {
            'caducado' => $query->where('fecha_caducidad', '<', $hoy),
            'por-caducar' => $query->whereBetween('fecha_caducidad', [$hoy, $limite]),
            'vigente' => $query->where('fecha_caducidad', '>=', $hoy),
            default => null,
        };

        $result = $query->paginate($perPage);
        $result->getCollection()->transform(fn ($lote) => $this->formatoLote($lote) + ['medicamento' => $lote->medicamento]);

        return $result;
    }

    // Captura de piezas por presentación y costo de referencia desde las pantallas de inventario.
    // Caja solo completa datos vacíos; cambiar un valor ya capturado es de administración.
    public function actualizarPresentacion(Request $request, $medicamentoId)
    {
        $medicamento = Medicamento::find($medicamentoId);

        if (!$medicamento) {
            return response()->json(['error' => 'Medicamento no encontrado'], 404);
        }

        $validator = Validator::make($request->all(), [
            'piezas_por_unidad' => 'nullable|integer|min:1|max:100000|required_without:costo_referencia',
            'costo_referencia' => 'nullable|numeric|min:0|max:99999999|required_without:piezas_por_unidad',
        ]);

        if ($validator->fails()) {
            return response()->json(['errors' => $validator->errors()], 422);
        }

        $cambios = array_filter($validator->validated(), fn ($valor) => $valor !== null);
        $esAdministracion = $request->authenticated_user->roles()->whereIn('name', config('inventario.roles.catalogo'))->exists();

        if (!$esAdministracion) {
            foreach (array_keys($cambios) as $campo) {
                $actual = $medicamento->{$campo};
                if ($actual !== null && (float) $actual !== (float) $cambios[$campo]) {
                    return response()->json([
                        'error' => 'Este dato ya está capturado en el catálogo; solo administración puede cambiarlo.',
                    ], 403);
                }
            }
        }

        $medicamento->update($cambios);

        return response()->json($medicamento);
    }

    // Recetas recientes de un paciente, con lo ya entregado de cada renglón (salidas aplicadas)
    public function recetasPaciente(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'paciente_id' => 'required|integer|exists:pacientes,id',
        ]);

        if ($validator->fails()) {
            return response()->json(['errors' => $validator->errors()], 422);
        }

        $recetas = RecetaMedica::where('paciente_id', (int) $request->query('paciente_id'))
            ->orderByDesc('fecha_emision')
            ->limit(20)
            ->get(['id', 'uuid', 'folio_receta', 'fecha_emision', 'consulta_id', 'nombre_doctor', 'medicamentos']);

        $entregado = InventarioMovimiento::query()
            ->join('inventario_operaciones as op', 'op.id', '=', 'inventario_movimientos.operacion_id')
            ->whereIn('op.receta_medica_id', $recetas->pluck('id'))
            ->where('op.tipo_operacion', TipoOperacion::SALIDA_DONATIVO->value)
            ->where('op.estatus', EstatusOperacion::APLICADA->value)
            ->whereNotNull('inventario_movimientos.receta_item_id')
            ->groupBy('op.receta_medica_id', 'inventario_movimientos.receta_item_id')
            ->selectRaw('op.receta_medica_id, inventario_movimientos.receta_item_id, SUM(-inventario_movimientos.cantidad_piezas) AS piezas')
            ->get()
            ->groupBy('receta_medica_id');

        $idsCatalogo = $recetas->flatMap(fn ($r) => collect($r->medicamentos ?? [])->pluck('id'))
            ->filter(fn ($id) => ctype_digit((string) $id))->map(fn ($id) => (int) $id)->unique();
        $catalogo = Medicamento::whereIn('id', $idsCatalogo)->get(['id', 'nombre', 'piezas_por_unidad', 'controlado'])->keyBy('id');

        return response()->json($recetas->map(function ($receta) use ($entregado, $catalogo) {
            $porRenglon = $entregado->get($receta->id, collect())->keyBy('receta_item_id');

            return [
                'id' => $receta->id,
                'uuid' => $receta->uuid,
                'folio_receta' => $receta->folio_receta,
                'fecha_emision' => $receta->fecha_emision?->toDateTimeString(),
                'consulta_id' => $receta->consulta_id,
                'nombre_doctor' => $receta->nombre_doctor,
                'medicamentos' => collect($receta->medicamentos ?? [])->filter(fn ($m) => is_array($m))->map(function ($m) use ($porRenglon, $catalogo) {
                    $id = (string) ($m['id'] ?? '');
                    $medicamento = ctype_digit($id) ? $catalogo->get((int) $id) : null;

                    return $m + [
                        // Recetado desde el catálogo (id numérico existente) o escrito a mano (UUID)
                        'en_catalogo' => $medicamento !== null,
                        'medicamento' => $medicamento,
                        'entregado_piezas' => (int) ($porRenglon->get($id)?->piezas ?? 0),
                    ];
                })->values(),
            ];
        }));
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
            ->with(['usuario:id,name', 'paciente:id,nombre,apellido', 'donante:id,nombre,tipo', 'operacionCancelada:id,folio'])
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
        if ($request->filled('donante_id') && is_numeric($request->query('donante_id'))) {
            $query->where('donante_id', (int) $request->query('donante_id'));
        }
        if ($request->filled('paciente_id') && is_numeric($request->query('paciente_id'))) {
            $query->where('paciente_id', (int) $request->query('paciente_id'));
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
            'movimientos.medicamento:id,nombre,presentacion,piezas_por_unidad,controlado',
            'usuario:id,name,email',
            'donante:id,nombre,tipo,contacto',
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
        if ($request->filled('existencia_id') && is_numeric($request->query('existencia_id'))) {
            $query->where('existencia_id', (int) $request->query('existencia_id'));
        }
        if ($request->filled('lote')) {
            $query->where('lote', trim((string) $request->query('lote')));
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

        $zona = config('inventario.zona_horaria');
        $inicio = Carbon::create((int) $request->query('anio'), (int) $request->query('mes'), 1, 0, 0, 0, $zona);
        $fin = $inicio->copy()->addMonth();

        // Solo operaciones aplicadas: una operación cancelada no cuenta en ningún mes
        $base = fn () => InventarioMovimiento::query()
            ->join('inventario_operaciones as op', 'op.id', '=', 'inventario_movimientos.operacion_id')
            ->where('op.origen', Origen::DONADO->value)
            ->where('op.estatus', EstatusOperacion::APLICADA->value)
            ->whereIn('op.tipo_operacion', [TipoOperacion::ENTRADA_DONATIVO->value, TipoOperacion::SALIDA_DONATIVO->value])
            ->where('op.created_at', '>=', $inicio->copy()->setTimezone(config('app.timezone')))
            ->where('op.created_at', '<', $fin->copy()->setTimezone(config('app.timezone')));

        $medicamentos = $base()
            ->join('medicamentos as m', 'm.id', '=', 'inventario_movimientos.medicamento_id')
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
                'piezas_por_unidad' => $fila->piezas_por_unidad !== null ? (int) $fila->piezas_por_unidad : null,
                'entradas_piezas' => (int) $fila->entradas_piezas,
                'entradas_valor_referencia' => round((float) $fila->entradas_valor_referencia, 2),
                'salidas_piezas' => (int) $fila->salidas_piezas,
                'salidas_valor_referencia' => round((float) $fila->salidas_valor_referencia, 2),
            ]);

        $donantes = $base()
            ->join('donantes as d', 'd.id', '=', 'op.donante_id')
            ->where('op.tipo_operacion', TipoOperacion::ENTRADA_DONATIVO->value)
            ->groupBy('op.donante_id', 'd.nombre', 'd.tipo')
            ->orderBy('d.nombre')
            ->selectRaw('
                op.donante_id,
                d.nombre,
                d.tipo,
                COUNT(DISTINCT op.id) AS entradas,
                SUM(inventario_movimientos.cantidad_piezas) AS piezas,
                SUM(COALESCE(inventario_movimientos.valor_referencia, 0)) AS valor_referencia
            ')
            ->get()
            ->map(fn ($fila) => [
                'donante_id' => (int) $fila->donante_id,
                'nombre' => $fila->nombre,
                'tipo' => $fila->tipo,
                'entradas' => (int) $fila->entradas,
                'piezas' => (int) $fila->piezas,
                'valor_referencia' => round((float) $fila->valor_referencia, 2),
            ]);

        return response()->json([
            'anio' => (int) $request->query('anio'),
            'mes' => (int) $request->query('mes'),
            'origen' => Origen::DONADO->value,
            'zona_horaria' => $zona,
            'nota' => 'Valor de referencia estimado de donativos; no forma parte de ingresos ni utilidad.',
            'totales' => [
                'entradas_piezas' => $medicamentos->sum('entradas_piezas'),
                'entradas_valor_referencia' => round($medicamentos->sum('entradas_valor_referencia'), 2),
                'salidas_piezas' => $medicamentos->sum('salidas_piezas'),
                'salidas_valor_referencia' => round($medicamentos->sum('salidas_valor_referencia'), 2),
            ],
            'medicamentos' => $medicamentos->values(),
            'donantes' => $donantes->values(),
        ]);
    }

    private function formatoLote(InventarioExistencia $lote): array
    {
        $caducidad = $lote->fecha_caducidad->toDateString();
        $estado = $caducidad < $this->hoy() ? 'caducado' : ($caducidad <= $this->limitePorCaducar() ? 'por-caducar' : 'vigente');

        return [
            'existencia_id' => $lote->id,
            'medicamento_id' => $lote->medicamento_id,
            'origen' => $lote->origen->value,
            'lote' => $lote->lote,
            'fecha_caducidad' => $caducidad,
            'dias_para_caducar' => (int) Carbon::parse($this->hoy())->diffInDays(Carbon::parse($caducidad), false),
            'estado' => $estado,
            'cantidad_piezas' => $lote->cantidad_piezas,
        ];
    }

    // Para mostrar "3 cajas + 4 piezas"; sin piezas por presentación solo se informan piezas
    private function desglose(int $piezas, $piezasPorUnidad): array
    {
        $piezasPorUnidad = (int) $piezasPorUnidad;
        if ($piezasPorUnidad <= 1) {
            return ['unidades_completas' => null, 'piezas_sueltas' => $piezas, 'piezas_por_unidad' => $piezasPorUnidad ?: null];
        }

        return [
            'unidades_completas' => intdiv($piezas, $piezasPorUnidad),
            'piezas_sueltas' => $piezas % $piezasPorUnidad,
            'piezas_por_unidad' => $piezasPorUnidad,
        ];
    }

    private function valor($costoPorUnidad, int $piezas, $piezasPorUnidad): ?float
    {
        if ($costoPorUnidad === null || !(int) $piezasPorUnidad) {
            return null;
        }

        return round((float) $costoPorUnidad * $piezas / (int) $piezasPorUnidad, 2);
    }

    private function hoy(): string
    {
        return Carbon::now(config('inventario.zona_horaria'))->toDateString();
    }

    private function limitePorCaducar(): string
    {
        return Carbon::now(config('inventario.zona_horaria'))->addDays((int) config('inventario.dias_por_caducar', 90))->toDateString();
    }

    // Fecha 'Y-m-d' del filtro, interpretada en la hora local de la clínica y convertida a la zona en que se guardan las fechas
    private function inicioDelDia(string $fecha): Carbon
    {
        return Carbon::parse($fecha, config('inventario.zona_horaria'))->startOfDay()->setTimezone(config('app.timezone'));
    }
}
