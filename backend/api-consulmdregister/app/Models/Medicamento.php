<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

class Medicamento extends Model
{
    use SoftDeletes;

    protected $table = 'medicamentos';

    protected $fillable = [
        'nombre',
        'nombre_generico',
        'presentacion',
        'via_administracion',
        'concentracion',
        'unidad',
        'piezas_por_unidad',
        'costo_referencia',
        'controlado',
        'descripcion',
    ];

    protected $casts = [
        'controlado' => 'boolean',
        'piezas_por_unidad' => 'integer',
        'costo_referencia' => 'decimal:2',
    ];

    public function existencias()
    {
        return $this->hasMany(InventarioExistencia::class, 'medicamento_id');
    }

    public function codigosBarras()
    {
        return $this->hasMany(MedicamentoCodigoBarras::class, 'medicamento_id');
    }
}