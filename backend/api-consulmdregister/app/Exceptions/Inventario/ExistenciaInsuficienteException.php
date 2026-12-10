<?php

namespace App\Exceptions\Inventario;

use App\Enums\Inventario\Origen;
use App\Models\Medicamento;
use RuntimeException;

class ExistenciaInsuficienteException extends RuntimeException
{
    public function __construct(
        public readonly Medicamento $medicamento,
        public readonly Origen $origen,
        public readonly int $disponible,
        public readonly int $solicitado,
        ?string $mensaje = null,
    ) {
        parent::__construct($mensaje ?? "Existencia insuficiente de {$medicamento->nombre} ({$origen->value}): disponible {$disponible}, solicitado {$solicitado} piezas.");
    }

    // Es un rechazo de regla de negocio, no un error del sistema: no se escribe en el log
    public function report(): void
    {
    }

    public function render()
    {
        return response()->json([
            'error' => 'Existencia insuficiente',
            'mensaje' => $this->getMessage(),
            'medicamento_id' => $this->medicamento->id,
            'origen' => $this->origen->value,
            'disponible_piezas' => $this->disponible,
            'solicitado_piezas' => $this->solicitado,
        ], 409);
    }
}
