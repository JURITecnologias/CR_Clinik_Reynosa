<?php

namespace App\Exceptions\Inventario;

use RuntimeException;

// Regla de negocio violada (ej. cancelar dos veces, receta y paciente que no coinciden)
class OperacionInvalidaException extends RuntimeException
{
    // Es un rechazo de regla de negocio, no un error del sistema: no se escribe en el log
    public function report(): void
    {
    }

    public function render()
    {
        return response()->json(['error' => $this->getMessage()], 422);
    }
}
