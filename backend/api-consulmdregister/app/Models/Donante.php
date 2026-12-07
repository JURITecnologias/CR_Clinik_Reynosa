<?php

namespace App\Models;

use App\Enums\Inventario\TipoDonante;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

class Donante extends Model
{
    use SoftDeletes;

    protected $table = 'donantes';

    protected $fillable = [
        'uuid',
        'tipo',
        'nombre',
        'rfc',
        'telefono',
        'contacto',
        'notas',
        'es_activo',
    ];

    protected $casts = [
        'tipo' => TipoDonante::class,
        'es_activo' => 'boolean',
    ];

    public function entradas()
    {
        return $this->hasMany(InventarioOperacion::class, 'donante_id');
    }
}
