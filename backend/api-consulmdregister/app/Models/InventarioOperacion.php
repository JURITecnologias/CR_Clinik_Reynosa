<?php

namespace App\Models;

use App\Enums\Inventario\EstatusOperacion;
use App\Enums\Inventario\Origen;
use App\Enums\Inventario\TipoOperacion;
use Illuminate\Database\Eloquent\Model;

// Solo se crea desde App\Services\Inventario\InventarioService
class InventarioOperacion extends Model
{
    protected $table = 'inventario_operaciones';

    protected $fillable = [
        'uuid',
        'folio',
        'tipo_operacion',
        'origen',
        'estatus',
        'consulta_id',
        'receta_medica_id',
        'paciente_id',
        'operacion_cancelada_id',
        'observaciones',
        'user_id',
        'ip_address',
        'dispositivo',
    ];

    protected $casts = [
        'tipo_operacion' => TipoOperacion::class,
        'origen' => Origen::class,
        'estatus' => EstatusOperacion::class,
    ];

    public function movimientos()
    {
        return $this->hasMany(InventarioMovimiento::class, 'operacion_id');
    }

    public function usuario()
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    public function consulta()
    {
        return $this->belongsTo(Consulta::class, 'consulta_id');
    }

    public function receta()
    {
        return $this->belongsTo(RecetaMedica::class, 'receta_medica_id');
    }

    public function paciente()
    {
        return $this->belongsTo(Paciente::class, 'paciente_id');
    }

    public function operacionCancelada()
    {
        return $this->belongsTo(InventarioOperacion::class, 'operacion_cancelada_id');
    }

    public function cancelacion()
    {
        return $this->hasOne(InventarioOperacion::class, 'operacion_cancelada_id');
    }
}
