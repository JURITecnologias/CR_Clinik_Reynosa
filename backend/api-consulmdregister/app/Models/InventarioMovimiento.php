<?php

namespace App\Models;

use App\Enums\Inventario\Origen;
use App\Enums\Inventario\TipoMovimiento;
use App\Enums\Inventario\UnidadCaptura;
use Illuminate\Database\Eloquent\Model;

// Renglón de la bitácora; solo se crea desde App\Services\Inventario\InventarioService
class InventarioMovimiento extends Model
{
    protected $table = 'inventario_movimientos';

    protected $fillable = [
        'operacion_id',
        'medicamento_id',
        'existencia_id',
        'origen',
        'tipo_movimiento',
        'lote',
        'fecha_caducidad',
        'unidad_captura',
        'cantidad_capturada',
        'piezas_por_unidad',
        'cantidad_piezas',
        'existencia_anterior',
        'existencia_nueva',
        'existencia_lote_anterior',
        'existencia_lote_nueva',
        'costo_referencia_unitario',
        'valor_referencia',
        'costo_unitario',
        'precio_unitario',
        'receta_item_id',
        'receta_item_nombre',
        'es_equivalente',
        'movimiento_cancelado_id',
        'user_id',
    ];

    protected $casts = [
        'origen' => Origen::class,
        'tipo_movimiento' => TipoMovimiento::class,
        'unidad_captura' => UnidadCaptura::class,
        'fecha_caducidad' => 'date:Y-m-d',
        'cantidad_capturada' => 'integer',
        'piezas_por_unidad' => 'integer',
        'cantidad_piezas' => 'integer',
        'existencia_anterior' => 'integer',
        'existencia_nueva' => 'integer',
        'existencia_lote_anterior' => 'integer',
        'existencia_lote_nueva' => 'integer',
        'es_equivalente' => 'boolean',
        'costo_referencia_unitario' => 'decimal:2',
        'valor_referencia' => 'decimal:2',
        'costo_unitario' => 'decimal:2',
        'precio_unitario' => 'decimal:2',
    ];

    public function operacion()
    {
        return $this->belongsTo(InventarioOperacion::class, 'operacion_id');
    }

    public function medicamento()
    {
        return $this->belongsTo(Medicamento::class, 'medicamento_id')->withTrashed();
    }

    public function existencia()
    {
        return $this->belongsTo(InventarioExistencia::class, 'existencia_id');
    }

    public function usuario()
    {
        return $this->belongsTo(User::class, 'user_id');
    }
}
