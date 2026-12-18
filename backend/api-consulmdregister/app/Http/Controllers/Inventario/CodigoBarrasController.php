<?php

namespace App\Http\Controllers\Inventario;

use App\Http\Controllers\Controller;
use App\Models\Medicamento;
use App\Models\MedicamentoCodigoBarras;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;

class CodigoBarrasController extends Controller
{
    // Medicamento de un código escaneado
    public function buscar($codigo)
    {
        $registro = MedicamentoCodigoBarras::where('codigo', $this->normalizar($codigo))->first();
        $medicamento = $registro ? Medicamento::with('codigosBarras:id,medicamento_id,codigo')->find($registro->medicamento_id) : null;

        if (!$medicamento) {
            return response()->json(['error' => 'Código de barras no registrado'], 404);
        }

        return response()->json($medicamento);
    }

    // Códigos de un medicamento
    public function index($medicamentoId)
    {
        $medicamento = Medicamento::find($medicamentoId);

        if (!$medicamento) {
            return response()->json(['error' => 'Medicamento no encontrado'], 404);
        }

        return response()->json($medicamento->codigosBarras()->with('usuario:id,name')->orderBy('id')->get());
    }

    // Asociar un código a un medicamento (desde el catálogo o al escanear en una entrada)
    public function store(Request $request, $medicamentoId)
    {
        $medicamento = Medicamento::find($medicamentoId);

        if (!$medicamento) {
            return response()->json(['error' => 'Medicamento no encontrado'], 404);
        }

        $request->merge(['codigo' => $this->normalizar((string) $request->input('codigo'))]);
        $validator = Validator::make($request->all(), [
            'codigo' => ['required', 'string', 'min:4', 'max:64', 'regex:/^[A-Za-z0-9\-]+$/'],
        ], [
            'codigo.regex' => 'El código solo puede tener letras, números y guiones.',
        ]);

        if ($validator->fails()) {
            return response()->json(['errors' => $validator->errors()], 422);
        }

        $codigo = $validator->validated()['codigo'];
        $existente = MedicamentoCodigoBarras::with('medicamento:id,nombre')->where('codigo', $codigo)->first();

        if ($existente) {
            if ((int) $existente->medicamento_id === (int) $medicamento->id) {
                return response()->json($existente);
            }

            return response()->json([
                'error' => "El código {$codigo} ya pertenece a " . ($existente->medicamento->nombre ?? 'otro medicamento') . '.',
                'medicamento_id' => $existente->medicamento_id,
            ], 409);
        }

        $registro = MedicamentoCodigoBarras::create([
            'medicamento_id' => $medicamento->id,
            'codigo' => $codigo,
            'user_id' => $request->authenticated_user->id,
        ]);

        return response()->json($registro, 201);
    }

    // Quitar un código (administración)
    public function destroy($id)
    {
        $registro = MedicamentoCodigoBarras::find($id);

        if (!$registro) {
            return response()->json(['error' => 'Código no encontrado'], 404);
        }

        $registro->delete();

        return response()->json(['message' => 'Código eliminado']);
    }

    // Los lectores pueden enviar espacios o saltos de línea al final
    private function normalizar(string $codigo): string
    {
        return trim($codigo);
    }
}
