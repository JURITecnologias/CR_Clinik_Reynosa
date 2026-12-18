<?php

namespace App\Enums\Inventario;

enum TipoDonante: string
{
    case PERSONA = 'PERSONA';
    case EMPRESA = 'EMPRESA';
    case INSTITUCION = 'INSTITUCION';
}
