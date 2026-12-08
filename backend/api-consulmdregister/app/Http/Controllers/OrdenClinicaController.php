<?php

namespace App\Http\Controllers;

use App\Models\Consulta;
use App\Models\OrdenClinica;
use App\Models\MovimientoConsumo;
use App\Models\OrdenClinicaConsumo;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

class OrdenClinicaController extends Controller
{
    private \App\Services\InventarioService $InventarioService;

    public function __construct(\App\Services\InventarioService $inventarioService)
    {
        $this->InventarioService = $inventarioService;
    }

    // Listar órdenes clínicas con paginación y búsqueda
    public function index(Request $request)
    {
        try {
            $perPage = (int) $request->query('per_page', 15);
            if ($perPage <= 0) {
                $perPage = 15;
            }

            $query = OrdenClinica::with(['paciente', 'consulta', 'doctor', 'usuario']);

            if ($request->filled('search')) {
                $search = trim((string) $request->query('search'));
                $query->where(function ($q) use ($search) {
                    $q->where('folio_orden', 'like', "%$search%")
                        ->orWhere('uuid', 'like', "%$search%")
                        ->orWhere('estado', 'like', "%$search%")
                        ->orWhereHas('paciente', function ($pacienteQuery) use ($search) {
                            $pacienteQuery->where(DB::raw("CONCAT(nombre, ' ', apellido)"), 'like', "%$search%");
                        })
                        ->orWhereHas('doctor', function ($doctorQuery) use ($search) {
                            $doctorQuery->where('nombre_completo', 'like', "%$search%");
                        });
                });
            }

            if ($request->filled('paciente_id') && is_numeric($request->query('paciente_id'))) {
                $query->where('paciente_id', (int) $request->query('paciente_id'));
            }
            if ($request->filled('doctor_id') && is_numeric($request->query('doctor_id'))) {
                $query->where('doctor_id', (int) $request->query('doctor_id'));
            }
            if ($request->filled('consulta_id') && is_numeric($request->query('consulta_id'))) {
                $query->where('consulta_id', (int) $request->query('consulta_id'));
            }

            $allowedOrderColumns = ['created_at', 'fecha_orden', 'folio_orden', 'estado'];
            $order = (string) $request->query('order', 'created_at');
            if (!in_array($order, $allowedOrderColumns, true)) {
                $order = 'created_at';
            }

            $orderDirection = strtolower((string) $request->query('direction', 'desc'));
            if (!in_array($orderDirection, ['asc', 'desc'], true)) {
                $orderDirection = 'desc';
            }

            $result = $query->orderBy($order, $orderDirection)->paginate($perPage);
            $result->getCollection()->transform(function ($item) {
                if ($item->doctor) {
                    unset($item->doctor->firma);
                    unset($item->doctor->universidad);
                    unset($item->doctor->cedula_profesional);
                    unset($item->doctor->especialista_en);
                    unset($item->doctor->fecha_nacimiento);
                    unset($item->doctor->experiencia);
                    unset($item->doctor->telefono_personal);
                    unset($item->doctor->telefono);
                    unset($item->doctor->telefono_emergencias);
                    unset($item->doctor->direccion);
                    unset($item->doctor->created_at);
                    unset($item->doctor->updated_at);
                    unset($item->doctor->deleted_at);
                }
                return $item;
            });

            return $result;
        } catch (\Throwable $e) {
            return response()->json([
                'message' => 'Error al listar órdenes clínicas',
                'error' => $e->getMessage(),
            ], 500);
        }
    }

    // Crear una nueva orden clínica (idempotente por consulta)
    public function store(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'paciente_id' => 'required|exists:pacientes,id',
            'consulta_id' => 'required|exists:consultas,id',
            'estado' => 'in:pendiente,en_proceso,cancelada,completada',
            'servicios_solicitados' => 'required|array|min:1',
            'doctor_id' => 'required|exists:informacion_doctor,id',
            'fecha_orden' => 'required|date',
            'observaciones' => 'nullable|string',
            'user_id' => 'required|exists:users,id',
            'atencion_usuario_id' => 'nullable|exists:users,id',
        ]);
        if ($validator->fails()) {
            return response()->json(['errors' => $validator->errors()], 422);
        }

        $data = $validator->validated();
        $servicios = $this->filtrarServiciosEnfermeria($data['servicios_solicitados']);

        if (count($servicios) === 0) {
            return response()->json([
                'message' => 'La orden clínica requiere al menos un servicio de enfermería.',
                'errors' => ['servicios_solicitados' => ['La orden clínica requiere al menos un servicio de enfermería.']],
            ], 422);
        }

        try {
            [$orden, $creada] = DB::transaction(function () use ($data, $servicios) {
                // Serializa las solicitudes concurrentes de la misma consulta.
                Consulta::whereKey($data['consulta_id'])->lockForUpdate()->firstOrFail();

                $ordenActiva = OrdenClinica::where('consulta_id', $data['consulta_id'])
                    ->whereIn('estado', ['pendiente', 'en_proceso'])
                    ->orderBy('id')
                    ->lockForUpdate()
                    ->first();

                // Si no hay una orden activa, reutilizar la más reciente (aunque esté cerrada)
                // para no crear otra orden al reimprimir una consulta ya terminada.
                $ordenExistente = $ordenActiva;
                if (!$ordenExistente) {
                    $ordenExistente = OrdenClinica::where('consulta_id', $data['consulta_id'])
                        ->orderByDesc('id')
                        ->lockForUpdate()
                        ->first();
                }

                $payload = [
                    'paciente_id' => $data['paciente_id'],
                    'consulta_id' => $data['consulta_id'],
                    'doctor_id' => $data['doctor_id'],
                    'estado' => $data['estado'] ?? 'pendiente',
                    'servicios_solicitados' => $servicios,
                    'fecha_orden' => $data['fecha_orden'],
                    'observaciones' => $data['observaciones'] ?? null,
                    'user_id' => $data['user_id'],
                    'atencion_usuario_id' => $data['atencion_usuario_id'] ?? null,
                ];

                if ($ordenExistente) {
                    // No reabrir ni modificar una orden ya cerrada desde una reimpresión.
                    if (!in_array($ordenExistente->estado, ['pendiente', 'en_proceso'], true)) {
                        return [$ordenExistente, false];
                    }

                    // No retroceder de en_proceso a pendiente ni borrar a la enfermera asignada.
                    if (($data['estado'] ?? null) === 'pendiente' && $ordenExistente->estado === 'en_proceso') {
                        $payload['estado'] = 'en_proceso';
                    }
                    if (!array_key_exists('atencion_usuario_id', $data)) {
                        unset($payload['atencion_usuario_id']);
                    }

                    $ordenExistente->update($payload);
                    return [$ordenExistente, false];
                }

                $config = DB::table('configuracion_sistema')
                    ->where('variable', 'folio_orden_clinica')
                    ->lockForUpdate()
                    ->first();

                $folio = ($config && is_numeric($config->valor)) ? (int) $config->valor : 1;

                $payload['folio_orden'] = $folio;
                $payload['uuid'] = (string) \Illuminate\Support\Str::uuid();

                $nuevaOrden = OrdenClinica::create($payload);

                if ($config) {
                    DB::table('configuracion_sistema')
                        ->where('variable', 'folio_orden_clinica')
                        ->update(['valor' => $folio + 1]);
                } else {
                    DB::table('configuracion_sistema')->insert([
                        'variable' => 'folio_orden_clinica',
                        'valor' => (string) ($folio + 1),
                        'descripcion' => 'Folio de la orden clínica',
                        'tipo' => 'integer',
                        'created_at' => now(),
                        'updated_at' => now(),
                    ]);
                }

                return [$nuevaOrden, true];
            });
        } catch (\Throwable $e) {
            return response()->json([
                'message' => 'Error al crear la orden clínica',
                'error' => $e->getMessage(),
            ], 500);
        }

        $response = $orden->load(['paciente', 'consulta', 'doctor', 'usuario', 'consumos']);

        if ($response->doctor) {
            unset($response->doctor->firma);
        }

        return response()->json($response, $creada ? 201 : 200);
    }

    // Mostrar una orden clínica específica
    public function show($id)
    {
        $orden = OrdenClinica::with(['paciente', 'consulta', 'doctor', 'usuario', 'consumos','consumos.consumible','consumos.kit.kit','consumos.kit.kit.consumibles'])->findOrFail($id);
        if ($orden->doctor) {
            unset($orden->doctor->firma);
            unset($orden->doctor->universidad);
            unset($orden->doctor->cedula_profesional);
            unset($orden->doctor->especialista_en);
            unset($orden->doctor->fecha_nacimiento);
            unset($orden->doctor->experiencia);
            unset($orden->doctor->telefono_personal);
            unset($orden->doctor->telefono);
            unset($orden->doctor->telefono_emergencias);
            unset($orden->doctor->direccion);
            unset($orden->doctor->created_at);
            unset($orden->doctor->updated_at);
            unset($orden->doctor->deleted_at);

        }
        return response()->json($orden);
    }

    // Actualizar una orden clínica
    public function update(Request $request, $id)
    {
        $orden = OrdenClinica::findOrFail($id);
        $validator = Validator::make($request->all(), [
            'folio_orden' => 'sometimes|required|integer|unique:ordenes_clinicas,folio_orden,' . $id,
            'estado' => 'sometimes|in:pendiente,en_proceso,cancelada,completada',
            'servicios_solicitados' => 'sometimes|required|array',
            'doctor_id' => 'sometimes|required|exists:informacion_doctor,id',
            'fecha_orden' => 'sometimes|required|date',
            'observaciones' => 'nullable|string',
            'user_id' => 'sometimes|required|exists:users,id',
            'atencion_usuario_id' => 'nullable|exists:users,id',
        ]);
        if ($validator->fails()) {
            return response()->json(['errors' => $validator->errors()], 422);
        }

        $data = $validator->validated();
        if (array_key_exists('servicios_solicitados', $data)) {
            $servicios = $this->filtrarServiciosEnfermeria($data['servicios_solicitados']);
            if (count($servicios) === 0) {
                return response()->json([
                    'message' => 'La orden clínica requiere al menos un servicio de enfermería.',
                    'errors' => ['servicios_solicitados' => ['La orden clínica requiere al menos un servicio de enfermería.']],
                ], 422);
            }
            $data['servicios_solicitados'] = $servicios;
        }

        // No retroceder una orden que ya está siendo atendida.
        if (($data['estado'] ?? null) === 'pendiente' && $orden->estado === 'en_proceso') {
            $data['estado'] = 'en_proceso';
        }

        $orden->update($data);
        return response()->json($orden->load(['paciente', 'consulta', 'doctor', 'usuario', 'consumos']));
    }

    // Eliminar (soft delete) una orden clínica
    public function destroy($id)
    {
        $orden = OrdenClinica::findOrFail($id);
        $orden->delete();
        return response()->json(['message' => 'Orden clínica eliminada']);
    }

    public function updateEstado(Request $request, $id)
    {
        $orden = OrdenClinica::findOrFail($id);
        $validator = Validator::make($request->all(), [
            'estado' => 'required|in:pendiente,en_proceso,cancelada,completada',
            'atencion_usuario_id' => 'nullable|exists:users,id',
        ]);
        if ($validator->fails()) {
            return response()->json(['errors' => $validator->errors()], 422);
        }
        $orden->update($validator->validated());
        return response()->json($orden);
    }

    private function normalizarCategoriaServicio($categoria): string
    {
        $categoria = is_string($categoria) ? $categoria : '';
        $categoria = trim($categoria);
        $categoria = strtolower($categoria);

        return str_replace(['á', 'é', 'í', 'ó', 'ú'], ['a', 'e', 'i', 'o', 'u'], $categoria);
    }

    private function filtrarServiciosEnfermeria(array $servicios): array
    {
        $resultado = [];
        foreach ($servicios as $servicio) {
            if (is_array($servicio) && $this->esServicioEnfermeria($servicio)) {
                $resultado[] = $servicio;
            }
        }

        return $resultado;
    }

    private function esServicioEnfermeria(array $servicio): bool
    {
        // Si viene un ID del catálogo, manda la categoría real del catálogo.
        if (!empty($servicio['id']) && is_numeric($servicio['id'])) {
            $catalogo = DB::table('servicios_medicos')->where('id', (int) $servicio['id'])->first();
            if ($catalogo) {
                return $this->normalizarCategoriaServicio($catalogo->categoria) === 'enfermeria';
            }
        }

        if ($this->normalizarCategoriaServicio($servicio['categoria'] ?? '') === 'enfermeria') {
            return true;
        }

        $nombre = trim((string) ($servicio['nombre'] ?? ''));
        if ($nombre !== '') {
            $catalogo = DB::table('servicios_medicos')->where('nombre', $nombre)->first();
            if ($catalogo) {
                return $this->normalizarCategoriaServicio($catalogo->categoria) === 'enfermeria';
            }
        }

        return false;
    }

    // Descuenta del inventario los consumibles de la orden (individuales y kits desglosados).
    // Todo o nada, y una sola vez por orden.
    public function aplicarSalidaConsumibles(Request $request, $id)
    {
        return DB::transaction(function () use ($request, $id) {
            // Bloquea la orden para que dos solicitudes simultáneas no la apliquen dos veces
            $orden = OrdenClinica::whereKey($id)->lockForUpdate()->firstOrFail();

            $yaAplicada = MovimientoConsumo::where('referencia_tipo', 'orden_clinica')->where('referencia_id', $orden->id)->exists();
            if ($yaAplicada) {
                return response()->json(['message' => 'La salida de consumibles de esta orden ya estaba aplicada.', 'ya_aplicada' => true]);
            }

            // Cantidad total por consumible: individuales + cada consumible de los kits por su cantidad
            $porConsumible = [];
            $consumibles_orden = OrdenClinicaConsumo::with(['kit.kit.consumibles'])->where('orden_clinica_id', $orden->id)->get();
            foreach ($consumibles_orden as $consumo) {
                if ($consumo->consumible_id) {
                    $porConsumible[$consumo->consumible_id] = ($porConsumible[$consumo->consumible_id] ?? 0) + $consumo->cantidad;
                } elseif ($consumo->kit_id && $consumo->kit && $consumo->kit->kit) {
                    foreach ($consumo->kit->kit->consumibles as $consumible_kit) {
                        $porConsumible[$consumible_kit->id] = ($porConsumible[$consumible_kit->id] ?? 0) + $consumible_kit->pivot->cantidad * $consumo->cantidad;
                    }
                }
            }

            // Siempre en el mismo orden para que órdenes simultáneas no se bloqueen entre sí
            ksort($porConsumible);
            foreach ($porConsumible as $consumibleId => $cantidad) {
                if ($cantidad <= 0) {
                    continue;
                }
                $this->InventarioService->registrarMovimiento($consumibleId, 'salida', $cantidad, [
                    'motivo' => 'Salida por consumo en orden clínica folio ' . $orden->folio_orden,
                    'referencia_tipo' => 'orden_clinica',
                    'referencia_id' => $orden->id,
                    'user_id' => $request->authenticated_user->id,
                ]);
            }

            return response()->json(['message' => 'Salida de consumibles aplicada en inventario para la orden clínica', 'ya_aplicada' => false]);
        });
    }
}
