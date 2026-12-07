<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Roles del módulo de inventario
    |--------------------------------------------------------------------------
    |
    | Pendiente de confirmar con el cliente (rol "Caja"). Los nombres deben
    | coincidir con la tabla `roles`; un rol que aún no existe simplemente no
    | otorga acceso.
    |
    */

    'roles' => [
        'consultar' => ['Main Admin', 'Admon', 'Doctor', 'Enfermera', 'Caja'],
        'registrar' => ['Main Admin', 'Admon', 'Caja'],
        'cancelar' => ['Main Admin', 'Admon'],
    ],

    /*
    |--------------------------------------------------------------------------
    | Zona horaria de los reportes
    |--------------------------------------------------------------------------
    |
    | La aplicación guarda fechas en UTC; el reporte mensual corta los meses en
    | la hora local de la clínica (pendiente de confirmar con el cliente).
    |
    */

    'zona_horaria_reportes' => env('INVENTARIO_ZONA_HORARIA', 'America/Mexico_City'),

];
