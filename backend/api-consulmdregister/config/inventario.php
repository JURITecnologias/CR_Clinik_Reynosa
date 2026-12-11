<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Roles del módulo de inventario
    |--------------------------------------------------------------------------
    |
    | CAJA y ADMON registran entradas y salidas (confirmado 04/12/2026).
    | Quién cancela está pendiente de confirmar; por ahora solo administración.
    | Los nombres deben coincidir con la tabla `roles`.
    |
    */

    'roles' => [
        'consultar' => ['Main Admin', 'Admon', 'Doctor', 'Enfermera', 'Caja'],
        'registrar' => ['Main Admin', 'Admon', 'Caja'],
        'cancelar' => ['Main Admin', 'Admon'],
        // Pueden cambiar piezas por presentación o costo de referencia ya capturados.
        // Los demás roles que registran (Caja) solo pueden capturarlos si están vacíos.
        'catalogo' => ['Main Admin', 'Admon'],
    ],

    /*
    |--------------------------------------------------------------------------
    | Unidades permitidas en la salida
    |--------------------------------------------------------------------------
    |
    | "Salida en piezas por ahora" (04/12/2026). Agregar 'UOM' para permitir
    | entregar presentaciones completas.
    |
    */

    'unidades_salida' => ['PIEZA'],

    /*
    |--------------------------------------------------------------------------
    | Caducidad
    |--------------------------------------------------------------------------
    |
    | Un lote con fecha de caducidad anterior a hoy no puede entrar ni salir.
    | "Por caducar" marca los lotes que vencen dentro de estos días.
    |
    */

    'dias_por_caducar' => (int) env('INVENTARIO_DIAS_POR_CADUCAR', 90),

    /*
    |--------------------------------------------------------------------------
    | Zona horaria de la clínica
    |--------------------------------------------------------------------------
    |
    | La aplicación guarda fechas en UTC. "Hoy" (para caducidades), los filtros
    | por fecha y el reporte mensual usan la hora local de la clínica.
    |
    */

    'zona_horaria' => env('INVENTARIO_ZONA_HORARIA', 'America/Mexico_City'),

];
