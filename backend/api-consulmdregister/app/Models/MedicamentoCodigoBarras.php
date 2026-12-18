<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class MedicamentoCodigoBarras extends Model
{
    protected $table = 'medicamento_codigos_barras';

    protected $fillable = [
        'medicamento_id',
        'codigo',
        'user_id',
    ];

    public function medicamento()
    {
        return $this->belongsTo(Medicamento::class, 'medicamento_id');
    }

    public function usuario()
    {
        return $this->belongsTo(User::class, 'user_id');
    }
}
