<?php

namespace App\Enums\Inventario;

enum UnidadCaptura: string
{
    // Unidad completa sin abrir (caja, frasco); se convierte con medicamentos.piezas_por_unidad
    case UOM = 'UOM';
    // Piezas sueltas, ej. medicamento que llega abierto
    case PIEZA = 'PIEZA';
}
