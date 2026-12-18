<?php

namespace App\Enums\Inventario;

enum TipoMovimiento: string
{
    case ENTRADA = 'ENTRADA';
    case SALIDA = 'SALIDA';
    // Movimiento inverso que anula otro movimiento
    case CANCELACION = 'CANCELACION';
}
