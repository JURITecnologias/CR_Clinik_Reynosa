<?php

namespace App\Http\Controllers\Inventario;

use App\Enums\Inventario\EstatusOperacion;
use App\Enums\Inventario\TipoDonante;
use App\Enums\Inventario\TipoOperacion;
use App\Http\Controllers\Controller;
use App\Models\Donante;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Support\Str;

class DonanteController extends Controller
{
    // Listar donantes con lo que han aportado (solo entradas aplicadas)
    public function index(Request $request)
    {
        $perPage = (int) $request->query('per_page', 15);
        if ($perPage <= 0) {
            $perPage = 15;
        }

        $entradas = fn ($q) => $q->where('tipo_operacion', TipoOperacion::ENTRADA_DONATIVO->value)
            ->where('estatus', EstatusOperacion::APLICADA->value);

        $query = Donante::query()
            ->withCount(['entradas' => $entradas])
            ->withMax(['entradas as ultima_entrada' => $entradas], 'created_at')
            ->addSelect(['valor_referencia_total' => DB::table('inventario_movimientos as mov')
                ->join('inventario_operaciones as op', 'op.id', '=', 'mov.operacion_id')
                ->whereColumn('op.donante_id', 'donantes.id')
                ->where('op.tipo_operacion', TipoOperacion::ENTRADA_DONATIVO->value)
                ->where('op.estatus', EstatusOperacion::APLICADA->value)
                ->selectRaw('COALESCE(SUM(mov.valor_referencia), 0)')])
            ->orderBy('nombre');

        if ($tipo = TipoDonante::tryFrom((string) $request->query('tipo'))) {
            $query->where('tipo', $tipo->value);
        }
        if ($request->filled('buscar')) {
            $buscar = trim((string) $request->query('buscar'));
            $query->where(function ($q) use ($buscar) {
                $q->where('nombre', 'like', "%$buscar%")
                    ->orWhere('rfc', 'like', "%$buscar%");
            });
        }
        if ($request->boolean('solo_activos', false)) {
            $query->where('es_activo', true);
        }

        return $query->paginate($perPage);
    }

    // Mostrar un donante
    public function show($id)
    {
        $donante = Donante::find($id);

        if (!$donante) {
            return response()->json(['error' => 'Donante no encontrado'], 404);
        }

        return response()->json($donante);
    }

    // Registrar un donante (también desde la pantalla de entrada)
    public function store(Request $request)
    {
        $validator = Validator::make($request->all(), $this->reglas());

        if ($validator->fails()) {
            return response()->json(['errors' => $validator->errors()], 422);
        }

        $donante = Donante::create($validator->validated() + ['uuid' => (string) Str::uuid()]);

        return response()->json($donante, 201);
    }

    // Actualizar un donante
    public function update(Request $request, $id)
    {
        $donante = Donante::find($id);

        if (!$donante) {
            return response()->json(['error' => 'Donante no encontrado'], 404);
        }

        $validator = Validator::make($request->all(), $this->reglas(true));

        if ($validator->fails()) {
            return response()->json(['errors' => $validator->errors()], 422);
        }

        $donante->update($validator->validated());

        return response()->json($donante);
    }

    // Eliminar (soft delete); las entradas ya registradas conservan su donante
    public function destroy($id)
    {
        $donante = Donante::find($id);

        if (!$donante) {
            return response()->json(['error' => 'Donante no encontrado'], 404);
        }

        $donante->delete();

        return response()->json(['message' => 'Donante eliminado']);
    }

    private function reglas(bool $parcial = false): array
    {
        // 'sometimes|required' dentro de un arreglo se interpreta como un solo
        // nombre de regla (validateSometimes|required) y provoca un 500 en update.
        $tipo = $parcial
            ? ['sometimes', 'required', Rule::enum(TipoDonante::class)]
            : ['required', Rule::enum(TipoDonante::class)];
        $nombre = $parcial
            ? ['sometimes', 'required', 'string', 'max:255']
            : ['required', 'string', 'max:255'];

        return [
            'tipo' => $tipo,
            'nombre' => $nombre,
            'rfc' => 'nullable|string|max:20',
            'telefono' => 'nullable|string|max:30',
            'contacto' => 'nullable|string|max:255',
            'notas' => 'nullable|string|max:2000',
            'es_activo' => 'boolean',
        ];
    }
}
