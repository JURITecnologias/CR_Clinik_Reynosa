<?php

namespace App\Http\Controllers;

use App\Models\Medicamento;
use Illuminate\Http\Request;

class MedicamentoController extends Controller
{
    //  Listar todos los medicamentos
    public function index(Request $request)
    {
        $perPage = $request->get('per_page', 15);
        $query = Medicamento::query()->whereNull('deleted_at');

        if ($request->has('nombre')) {
            $nombre = $request->get('nombre');
            // También encuentra el medicamento por su código de barras exacto
            $query->where(function ($q) use ($nombre) {
                $q->whereRaw('LOWER(nombre) LIKE ?', ['%' . strtolower($nombre) . '%'])
                  ->orWhereHas('codigosBarras', fn ($c) => $c->where('codigo', trim((string) $nombre)));
            });
        }

        return $query->paginate($perPage);
    }

    //  Mostrar un medicamento específico
    public function show($id)
    {
        $medicamento = Medicamento::query()->whereNull('deleted_at')->with('codigosBarras:id,medicamento_id,codigo')->find($id);

        if (!$medicamento) {
            return response()->json(['error' => 'Medicamento no encontrado'], 404);
        }

        return $medicamento;
    }

    // Crear un nuevo medicamento
    public function store(Request $request)
    {
        $validated = $request->validate([
            'nombre' => 'required|string|max:255',
            'nombre_generico' => 'nullable|string|max:255',
            'presentacion' => 'nullable|string|max:255',
            'via_administracion' => 'nullable|string|max:255',
            'concentracion' => 'nullable|string|max:255',
            'unidad' => 'nullable|string|max:50',
            'piezas_por_unidad' => 'nullable|integer|min:1',
            'costo_referencia' => 'nullable|numeric|min:0',
            'controlado' => 'boolean',
            'descripcion' => 'nullable|string',
        ]);

        $medicamento = Medicamento::create($validated);

        return response()->json($medicamento, 201);
    }

    //  Actualizar un medicamento existente
    public function update(Request $request, $id)
    {
        $medicamento = Medicamento::find($id);

        if (!$medicamento) {
            return response()->json(['error' => 'Medicamento no encontrado'], 404);
        }

        $validated = $request->validate([
            'nombre' => 'sometimes|required|string|max:255',
            'nombre_generico' => 'nullable|string|max:255',
            'presentacion' => 'nullable|string|max:255',
            'via_administracion' => 'nullable|string|max:255',
            'concentracion' => 'nullable|string|max:255',
            'unidad' => 'nullable|string|max:50',
            'piezas_por_unidad' => 'nullable|integer|min:1',
            'costo_referencia' => 'nullable|numeric|min:0',
            'controlado' => 'boolean',
            'descripcion' => 'nullable|string',
        ]);

        $medicamento->update($validated);

        return response()->json($medicamento);
    }

    //  Eliminar (soft delete) un medicamento
    public function destroy($id)
    {
        $medicamento = Medicamento::find($id);

        if (!$medicamento) {
            return response()->json(['error' => 'Medicamento no encontrado'], 404);
        }

        $medicamento->delete();

        return response()->json(['message' => 'Medicamento eliminado']);
    }

    // Buscar medicamentos por nombre o descripción
    public function search(Request $request)
    {
        $query = $request->get('query', '');

        if (empty($query)) {
            return response()->json(['error' => 'Debe proporcionar un término de búsqueda'], 400);
        }

        $medicamentos = Medicamento::query()
            ->whereNull('deleted_at')
            ->where(function ($q) use ($query) {
                $q->whereRaw('LOWER(nombre) LIKE ?', ['%' . strtolower($query) . '%'])
                  ->orWhereRaw('LOWER(descripcion) LIKE ?', ['%' . strtolower($query) . '%'])
                  ->orWhereRaw('LOWER(nombre_generico) LIKE ?', ['%' . strtolower($query) . '%'])
                  ->orWhereHas('codigosBarras', fn ($c) => $c->where('codigo', trim((string) $query)));
            })
            ->get();

        return response()->json($medicamentos);
    }
}