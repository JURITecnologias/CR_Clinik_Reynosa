<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use App\Models\Consulta;
use App\Models\HorarioDoctor;
use App\Models\SignosVitales;
use App\Models\Paciente;
use App\Models\InformacionDoctor;
use Carbon\Carbon;
use App\Providers\NotificacionService;

use function Psy\debug;

class ConsultasController extends Controller
{
    protected $notificacionService;
    public function __construct(NotificacionService $notificacionService)
    {
        $this->notificacionService = $notificacionService;
    }

    // Listar todas las consultas activas
    public function index(Request $request)
    {
        $perPage = $request->query('per_page', 10); // Número de elementos por página, por defecto 10
        $orderBy = $request->query('order_by', 'created_at'); // Campo para ordenar, por defecto 'fecha_consulta'
        $orderDirection = $request->query('order_direction', 'asc'); // Dirección de orden, por defecto 'asc'

        return Consulta::with(['paciente', 'doctor' => function ($query) {
            $query->select('id', 'uuid', 'user_id','nombre_completo','titulo','universidad','cedula_profesional','especialista_en','fecha_nacimiento','experiencia','telefono_personal','telefono','telefono_emergencias','direccion'); // Excluir el campo de firma
            }, 'signosVitales'])
            ->orderBy($orderBy, $orderDirection)
            ->paginate($perPage);
    }

    // Buscar consultas con opción de paginado utilizando query string
    public function search(Request $request)
    {
        $query = Consulta::query();

        $filters = $request->query();

        if (!empty($filters['paciente_nombre'])) {
            $query->whereHas('paciente', function ($q) use ($filters) {
                $q->where('nombre', 'like', '%' . $filters['paciente_nombre'] . '%');
            });
        }

        if (!empty($filters['doctor_nombre'])) {
            $query->whereHas('doctor', function ($q) use ($filters) {
                $q->where('nombre', 'like', '%' . $filters['doctor_nombre'] . '%');
            });
        }

        if (!empty($filters['estatus'])) {
            $query->where('estatus', $filters['estatus']);
        }

        if (!empty($filters['fecha_inicio']) && !empty($filters['fecha_fin'])) {
            $query->whereBetween('fecha_consulta', [$filters['fecha_inicio'], $filters['fecha_fin']]);
        }

        if (!empty($filters['paciente_id'])) {
            $query->where('paciente_id', $filters['paciente_id']);
        }

        $orderBy = $filters['order_by'] ?? 'created_at'; // Campo para ordenar, por defecto 'created_at'
        $orderDirection = $filters['order_direction'] ?? 'asc'; // Dirección de orden, por defecto 'asc'

        $query->orderBy($orderBy, $orderDirection);

        $perPage = $filters['per_page'] ?? 10; // Número de elementos por página, por defecto 10
        return $query->with(['paciente', 'doctor' => function ($query) {
            $query->select('id', 'uuid', 'user_id', 'nombre_completo', 'titulo', 'universidad', 'cedula_profesional', 'especialista_en', 'fecha_nacimiento', 'experiencia', 'telefono_personal', 'telefono', 'telefono_emergencias', 'direccion');
        }, 'signosVitales'])->paginate($perPage);
    }

    // Mostrar una consulta específica
    public function show($id)
    {
        return Consulta::with([
            'paciente', 
            'doctor' => function ($query) {
            $query->select('id', 'uuid', 'user_id', 'nombre_completo', 'titulo', 'universidad', 'cedula_profesional', 'especialista_en', 'fecha_nacimiento', 'experiencia', 'telefono_personal', 'telefono', 'telefono_emergencias', 'direccion');
            }, 
            'signosVitales', 
            'paciente.historialMedico'
        ])->findOrFail($id);
    }

    // Crear una nueva consulta con signos vitales
    public function store(Request $request)
    {
        
        // Verificar que el paciente exista
        $paciente = Paciente::find($request->paciente_id);
        if (!$paciente) {
            return response()->json(['mensaje' => 'El paciente no existe'], 409);
        }

        // Verificar que el doctor exista
        $doctor = InformacionDoctor::find($request->doctor_id);
        if (!$doctor) {
            return response()->json(['mensaje' => 'El doctor no existe'], 409);
        }

        $validatedData = \Illuminate\Support\Facades\Validator::make($request->all(), [
            'fecha_consulta' => 'required|date',
            'estatus' => 'required|in:abierta,enfermeria,completada',

            // Signos vitales
            'temperatura' => 'nullable|numeric',
            'frecuencia_cardiaca' => 'nullable|integer',
            'frecuencia_respiratoria' => 'nullable|integer',
            'presion_arterial' => 'nullable|string',
            'saturacion_oxigeno' => 'nullable|integer',
            'peso' => 'nullable|numeric',
            'talla' => 'nullable|numeric',
            'motivos_consulta' => 'nullable|array',
        ]);

        if ($validatedData->fails()) {
            return response()->json(['mensaje' => 'Error en la validación de los datos', 'errores' => $validatedData->errors()], 422);
        }

        if (!$validatedData) {
            return response()->json(['mensaje' => 'Error en la validación de los datos'], 422);
        }

        $fechaBaseHorario = $request->input('create_at') ?: $request->input('fecha_consulta') ?: now();
        $horaConsulta = Carbon::parse($fechaBaseHorario)->setTimezone('America/Mexico_City')->format('H:i');
        $diaConsulta = Carbon::parse($fechaBaseHorario)->setTimezone('America/Mexico_City')->locale('es')->dayName; // ej. "miércoles"
        $diaConsulta = str_replace(
            ['á', 'é', 'í', 'ó', 'ú'], 
            ['a', 'e', 'i', 'o', 'u'], 
            $diaConsulta
        );

        $horario = HorarioDoctor::where('doctor_id', $request->doctor_id)
            ->where('dia_semana', $diaConsulta)
            ->where('activo', true)
            ->whereTime('hora_inicio', '<=', $horaConsulta)
            ->whereTime('hora_fin', '>=', $horaConsulta)
            ->first();

        $fueraDeHorario = $horario ? false : true;

        // Crear la consulta
        $consulta = Consulta::create($request->only([
            'paciente_id',
            'doctor_id',
            'fecha_consulta',
            'motivo_consulta',
            'sintomas',
            'diagnostico',
            'indicaciones',
            'medicamentos',
            'servicios_medicos',
            'estatus',
            'motivos_consulta',
        ]));
        $consulta->tipo_consulta_origen = 'consulta';
        $consulta->fuera_de_horario = $fueraDeHorario;
        $consulta->save();

        // Crear notificación de nueva consulta fuera de horario para cada rol
        if($fueraDeHorario){
            $roles = ['Main Admin', 'Admon'];
            foreach ($roles as $rol) {
                $this->notificacionService->crear([
                    'descripcion' => 'Nueva consulta creada fuera de horario',
                    'tipo' => 'critica',
                    'rol_usuario' => $rol,
                    'paciente_id' => $consulta->paciente_id,
                    'doctor_id' => $consulta->doctor_id,
                    'consulta_id' => $consulta->id,
                ]);
            }
        }

        // Crear los signos vitales asociados
        $signos = new SignosVitales($request->only([
            'temperatura',
            'frecuencia_cardiaca',
            'frecuencia_respiratoria',
            'presion_arterial',
            'saturacion_oxigeno',
            'peso',
            'talla',
            'estatura',
        ]));

        $signos->consulta_id = $consulta->id;
        $signos->save();

        return response()->json([
            'consulta' => $consulta->load(['paciente', 'doctor', 'signosVitales']),
            'mensaje' => 'Consulta registrada con signos vitales'
        ], 201);
    }

    public function storeEmergencia(Request $request)
    {
        $paciente = Paciente::find($request->paciente_id);
        if (!$paciente) {
            return response()->json(['mensaje' => 'El paciente no existe'], 409);
        }

        $doctorId = $request->input('doctor_id');
        $doctor = $doctorId ? InformacionDoctor::find($doctorId) : null;
        if (!$doctor) {
            return response()->json(['mensaje' => 'El doctor no existe'], 409);
        }

        $validatedData = \Illuminate\Support\Facades\Validator::make($request->all(), [
            'fecha_consulta' => 'required|date',
            'estatus' => 'required|in:abierta,enfermeria,completada',
            'temperatura' => 'nullable|numeric',
            'frecuencia_cardiaca' => 'nullable|integer',
            'frecuencia_respiratoria' => 'nullable|integer',
            'presion_arterial' => 'nullable|string',
            'saturacion_oxigeno' => 'nullable|integer',
            'peso' => 'nullable|numeric',
            'talla' => 'nullable|numeric',
            'motivos_consulta' => 'nullable|array',
        ]);

        if ($validatedData->fails()) {
            return response()->json(['mensaje' => 'Error en la validación de los datos', 'errores' => $validatedData->errors()], 422);
        }

        $horaConsulta = Carbon::parse($request->input('fecha_consulta', now()))->setTimezone('America/Mexico_City')->format('H:i');
        $diaConsulta = Carbon::parse($request->input('fecha_consulta', now()))->setTimezone('America/Mexico_City')->locale('es')->dayName;
        $diaConsulta = str_replace(['á', 'é', 'í', 'ó', 'ú'], ['a', 'e', 'i', 'o', 'u'], $diaConsulta);

        $horario = HorarioDoctor::where('doctor_id', $doctorId)
            ->where('dia_semana', $diaConsulta)
            ->where('activo', true)
            ->whereTime('hora_inicio', '<=', $horaConsulta)
            ->whereTime('hora_fin', '>=', $horaConsulta)
            ->first();

        $fueraDeHorario = $horario ? false : true;

        $consulta = Consulta::create($request->only([
            'paciente_id',
            'doctor_id',
            'fecha_consulta',
            'motivo_consulta',
            'sintomas',
            'diagnostico',
            'indicaciones',
            'medicamentos',
            'servicios_medicos',
            'estatus',
            'motivos_consulta',
        ]));
        $consulta->tipo_consulta_origen = 'emergencia';
        $consulta->fuera_de_horario = $fueraDeHorario;
        $consulta->save();

        $signos = new SignosVitales($request->only([
            'temperatura',
            'frecuencia_cardiaca',
            'frecuencia_respiratoria',
            'presion_arterial',
            'saturacion_oxigeno',
            'peso',
            'talla',
            'estatura',
        ]));

        $signos->consulta_id = $consulta->id;
        $signos->save();

        return response()->json([
            'consulta' => $consulta->load(['paciente', 'doctor', 'signosVitales']),
            'mensaje' => 'Consulta de emergencia registrada con éxito'
        ], 201);
    }

    public function update(Request $request, $id)
    {
        $consulta = Consulta::with('signosVitales')->find($id);
        if (!$consulta) {
            return response()->json(['mensaje' => 'Consulta no encontrada'], 404);
        }

        try {
            $validated = $request->validate([
                'estatus' => 'nullable|in:abierta,enfermeria,completada',
                'motivo_consulta' => 'nullable|string',
                'sintomas' => 'nullable|string',
                'diagnostico' => 'nullable|string',
                'indicaciones' => 'nullable|string',
                'medicamentos' => 'nullable|array',
                'servicios_medicos' => 'nullable|array',
                'temperatura' => 'nullable|numeric',
                'frecuencia_cardiaca' => 'nullable|integer',
                'frecuencia_respiratoria' => 'nullable|integer',
                'presion_arterial' => 'nullable|string',
                'saturacion_oxigeno' => 'nullable|integer',
                'peso' => 'nullable|numeric',
                'talla' => 'nullable|numeric',
                'motivos_consulta' => 'nullable|array',
            ]);

            $consulta->update($request->only([
                'motivo_consulta',
                'sintomas',
                'diagnostico',
                'indicaciones',
                'medicamentos',
                'servicios_medicos',
                'estatus',
                'motivos_consulta',
            ]));

            // Actualizar signos vitales si existen
            if ($consulta->signosVitales) {
                $consulta->signosVitales->update($request->only([
                    'temperatura',
                    'frecuencia_cardiaca',
                    'frecuencia_respiratoria',
                    'presion_arterial',
                    'saturacion_oxigeno',
                    'peso',
                    'talla',
                    'estatura',
                ]));
            }

            return response()->json([
                'consulta' => $consulta->load('signosVitales'),
                'mensaje' => 'Consulta y signos vitales actualizados correctamente'
            ], 200);
        } catch (\Illuminate\Validation\ValidationException $e) {
            return response()->json([
                'mensaje' => 'Error en la validación de los datos',
                'errores' => $e->errors()
            ], 422);
        } catch (\Exception $e) {
            return response()->json([
                'mensaje' => 'Error inesperado',
                'error' => $e->getMessage()
            ], 500);
        }
    }

    // Eliminar (soft delete)
    public function destroy($id)
    {
        $consulta = Consulta::with('signosVitales')->findOrFail($id);
        if ($consulta->signosVitales) {
            $consulta->signosVitales->delete();
        }
        $consulta->delete();

        return response()->json(['mensaje' => 'Consulta eliminada (soft delete)']);
    }

    public function restore($id)
    {
        $consulta = Consulta::withTrashed()->with('signosVitales')->findOrFail($id);

        if ($consulta->trashed()) {
            $consulta->restore();

            if ($consulta->signosVitales && $consulta->signosVitales->trashed()) {
                $consulta->signosVitales->restore();
            }

            return response()->json(['mensaje' => 'Consulta y signos vitales restaurados']);
        }

        return response()->json(['mensaje' => 'La consulta no estaba eliminada'], 400);
    }


}