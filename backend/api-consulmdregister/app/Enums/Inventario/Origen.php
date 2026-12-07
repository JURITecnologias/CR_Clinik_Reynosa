<?php

namespace App\Enums\Inventario;

// De dónde viene la existencia. Nunca se mezclan en una misma operación ni en un mismo saldo.
enum Origen: string
{
    case DONADO = 'DONADO';
    case COMPRADO = 'COMPRADO';
}
