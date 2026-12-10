<?php

namespace App\Http\Controllers\Inventario;

use App\Enums\Inventario\UnidadCaptura;
use App\Http\Controllers\Controller;
use App\Services\Inventario\InventarioService;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

class DonativoController extends Controller
{
    public function __construct(private InventarioService $inventario)
    {
    }

    // Registrar una entrada de medicamento donado (uno o varios renglones, cada uno con lote y caducidad)
    public function storeEntrada(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'donante_id' => ['required', 'integer', Rule::exists('donantes', 'id')->whereNull('deleted_at')],
            'documento_referencia' => 'nullable|string|max:100',
            'fecha_recepcion' => 'nullable|date_format:Y-m-d',
            'observaciones' => 'nullable|string|max:1000',
            'renglones' => 'required|array|min:1|max:100',
            'renglones.*.medicamento_id' => ['required', 'integer', Rule::exists('medicamentos', 'id')->whereNull('deleted_at')],
            'renglones.*.unidad_captura' => ['required', Rule::enum(UnidadCaptura::class)],
            'renglones.*.cantidad' => 'required|integer|min:1|max:1000000',
            'renglones.*.lote' => 'required|string|max:50',
            'renglones.*.fecha_caducidad' => 'required|date_format:Y-m-d',
        ]);

        if ($validator->fails()) {
            return response()->json(['errors' => $validator->errors()], 422);
        }

        $data = $validator->validated();

        // El responsable es el usuario autenticado; cualquier user_id del cuerpo se ignora.
        // El costo de referencia sale del catálogo: no se acepta capturado.
        $operacion = $this->inventario->registrarEntradaDonativo($request->authenticated_user, $data['renglones'], [
            'donante_id' => $data['donante_id'],
            'documento_referencia' => $data['documento_referencia'] ?? null,
            'fecha_recepcion' => $data['fecha_recepcion'] ?? Carbon::now(config('inventario.zona_horaria'))->toDateString(),
            'observaciones' => $data['observaciones'] ?? null,
            'ip_address' => $request->ip(),
            'dispositivo' => $request->header('Device-Name'),
        ]);

        return response()->json($operacion, 201);
    }

    // Registrar una salida de medicamento donado, con receta o con paciente/beneficiario
    public function storeSalida(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'consulta_id' => ['nullable', 'integer', Rule::exists('consultas', 'id')->whereNull('deleted_at')],
            'receta_medica_id' => ['nullable', 'integer', Rule::exists('receta_medica', 'id')->whereNull('deleted_at')],
            'paciente_id' => ['nullable', 'integer', Rule::exists('pacientes', 'id')->whereNull('deleted_at')],
            'observaciones' => 'nullable|string|max:1000',
            'renglones' => 'required|array|min:1|max:100',
            // Se permite entregar existencia de un medicamento dado de baja del catálogo
            'renglones.*.medicamento_id' => 'required|integer|exists:medicamentos,id',
            'renglones.*.cantidad' => 'required|integer|min:1|max:1000000',
            'renglones.*.unidad_captura' => ['nullable', Rule::enum(UnidadCaptura::class)],
            // Lote elegido por la caja; sin él se aplica FEFO
            'renglones.*.existencia_id' => 'nullable|integer|exists:inventario_existencias,id',
            // id del medicamento en el JSON de la receta (numérico de catálogo o UUID de texto libre)
            'renglones.*.receta_item_id' => 'nullable|string|max:64',
        ]);

        if ($validator->fails()) {
            return response()->json(['errors' => $validator->errors()], 422);
        }

        $data = $validator->validated();

        $operacion = $this->inventario->registrarSalidaDonativo($request->authenticated_user, $data['renglones'], [
            'consulta_id' => $data['consulta_id'] ?? null,
            'receta_medica_id' => $data['receta_medica_id'] ?? null,
            'paciente_id' => $data['paciente_id'] ?? null,
            'observaciones' => $data['observaciones'] ?? null,
            'ip_address' => $request->ip(),
            'dispositivo' => $request->header('Device-Name'),
        ]);

        return response()->json($operacion, 201);
    }
}
