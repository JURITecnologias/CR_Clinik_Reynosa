<?php

namespace App\Models;

use App\Enums\Inventario\Origen;
use Illuminate\Database\Eloquent\Model;

// Saldo de un lote (medicamento + origen + lote + caducidad); solo lo actualiza App\Services\Inventario\InventarioService
class InventarioExistencia extends Model
{
    protected $table = 'inventario_existencias';

    protected $fillable = [
        'medicamento_id',
        'origen',
        'lote',
        'fecha_caducidad',
        'cantidad_piezas',
    ];

    protected $casts = [
        'origen' => Origen::class,
        'fecha_caducidad' => 'date:Y-m-d',
        'cantidad_piezas' => 'integer',
    ];

    public function medicamento()
    {
        return $this->belongsTo(Medicamento::class, 'medicamento_id')->withTrashed();
    }
}
