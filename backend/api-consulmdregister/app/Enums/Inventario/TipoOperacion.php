<?php

namespace App\Enums\Inventario;

// Fase 2 agrega COMPRA, VENTA, CONSUMO_ENFERMERIA y AJUSTE (con su migración del enum en BD).
enum TipoOperacion: string
{
    case ENTRADA_DONATIVO = 'ENTRADA_DONATIVO';
    case SALIDA_DONATIVO = 'SALIDA_DONATIVO';
    case CANCELACION = 'CANCELACION';

    public function prefijoFolio(): string
    {
        return match ($this) {
            self::ENTRADA_DONATIVO => 'ED',
            self::SALIDA_DONATIVO => 'SD',
            self::CANCELACION => 'CA',
        };
    }
}
