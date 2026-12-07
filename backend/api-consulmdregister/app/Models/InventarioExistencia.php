<?php

namespace App\Models;

use App\Enums\Inventario\Origen;
use Illuminate\Database\Eloquent\Model;

// Saldo por medicamento y origen; solo lo actualiza App\Services\Inventario\InventarioService
class InventarioExistencia extends Model
{
    protected $table = 'inventario_existencias';

    protected $fillable = [
        'medicamento_id',
        'origen',
        'cantidad_piezas',
        'ultimo_movimiento_id',
    ];

    protected $casts = [
        'origen' => Origen::class,
        'cantidad_piezas' => 'integer',
    ];

    public function medicamento()
    {
        return $this->belongsTo(Medicamento::class, 'medicamento_id')->withTrashed();
    }
}
