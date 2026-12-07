<?php

namespace App\Http\Controllers\Inventario;

use App\Enums\Inventario\UnidadCaptura;
use App\Http\Controllers\Controller;
use App\Services\Inventario\InventarioService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

class DonativoController extends Controller
{
    public function __construct(private InventarioService $inventario)
    {
    }

    // Registrar una entrada de medicamento donado (uno o varios renglones)
    public function storeEntrada(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'renglones' => 'required|array|min:1|max:100',
            'renglones.*.medicamento_id' => ['required', 'integer', Rule::exists('medicamentos', 'id')->whereNull('deleted_at')],
            'renglones.*.unidad_captura' => ['required', Rule::enum(UnidadCaptura::class)],
            'renglones.*.cantidad' => 'required|integer|min:1|max:1000000',
            'renglones.*.costo_referencia_unitario' => 'nullable|numeric|min:0|max:99999999',
            'observaciones' => 'nullable|string|max:1000',
        ]);

        if ($validator->fails()) {
            return response()->json(['errors' => $validator->errors()], 422);
        }

        $data = $validator->validated();

        // El responsable es el usuario autenticado; cualquier user_id del cuerpo se ignora
        $operacion = $this->inventario->registrarEntradaDonativo($request->authenticated_user, $data['renglones'], [
            'observaciones' => $data['observaciones'] ?? null,
            'ip_address' => $request->ip(),
            'dispositivo' => $request->header('Device-Name'),
        ]);

        return response()->json($operacion, 201);
    }

    // Registrar una salida de medicamento donado, con o sin consulta/receta
    public function storeSalida(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'renglones' => 'required|array|min:1|max:100',
            // Se permite entregar existencia de un medicamento dado de baja del catálogo
            'renglones.*.medicamento_id' => 'required|integer|exists:medicamentos,id',
            'renglones.*.unidad_captura' => ['required', Rule::enum(UnidadCaptura::class)],
            'renglones.*.cantidad' => 'required|integer|min:1|max:1000000',
            'consulta_id' => ['nullable', 'integer', Rule::exists('consultas', 'id')->whereNull('deleted_at')],
            'receta_medica_id' => ['nullable', 'integer', Rule::exists('receta_medica', 'id')->whereNull('deleted_at')],
            'paciente_id' => ['nullable', 'integer', Rule::exists('pacientes', 'id')->whereNull('deleted_at')],
            'observaciones' => 'nullable|string|max:1000',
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
