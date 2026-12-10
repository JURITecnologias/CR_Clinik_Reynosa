# Aceptación — Inventario de medicamentos donados y consumibles

**Estado:** borrador de resultados, pendiente de aprobación (no indexar en QMD todavía).
**Fecha de ejecución:** 2026-12-09.
**Rama:** `integracion/inventario` @ `e0cf9a6` (+ fix local de `DonanteController`).
**Entorno:** Docker Compose, PHP 8.4/Apache multi-worker, MySQL 8, base desechable `crclinik`.
**Datos:** fixture sintético [`../fixtures/inventario-aceptacion-seed.sql`](../fixtures/inventario-aceptacion-seed.sql). Sin pacientes reales ni credenciales de producción.

## Cómo se ejecuta

```powershell
# 1. Stack y migraciones
$env:CLINIK_HTTP_PORT = '8090'
docker compose -p crclinik-acc up --build -d
docker compose -p crclinik-acc exec -T app php artisan migrate --force
docker compose -p crclinik-acc exec -T app php artisan db:seed --force

# 2. Aceptación backend (BI01-BI20, incluye concurrencia real)
powershell -ExecutionPolicy Bypass -File agent/tests/inventario/aceptacion-inventario.ps1

# 3. Suite de regresión + migración + lint + pantallas
powershell -ExecutionPolicy Bypass -File agent/tests/inventario/run-inventario-tests.ps1
```

La matriz de navegador (F1-F9) se ejecutó manualmente con el navegador del entorno; las capturas no se guardaron en el repositorio.

## Resultado

| Bloque | Resultado |
| --- | --- |
| Backend BI01-BI20 | 20 PASS, 0 FAIL |
| Navegador F1-F9 | 9 PASS, 0 FAIL |
| PHPUnit | 50 pruebas, 273 aserciones |
| Migración con historial / vacía | PASS / PASS |
| Sintaxis PHP/JS, ids, rutas duplicadas | PASS |

Evidencia externa (fuera de `agent/`): `D:\laragon\www\_aceptacion-inventario\backend-aceptacion.log` y `suite-phpunit.log`.

## Backend

| Caso | Resultado | Evidencia |
| --- | --- | --- |
| BI01 Roles | PASS | 401 sin sesión; lectura 200 Caja/Admon/Doctor/Enfermera; escritura 403 Doctor/Enfermera/Caja |
| BI02 Catálogo | PASS | `piezas_por_unidad=10`, `costo_referencia=35.50`, actualización 200 |
| BI03 Entrada UOM | PASS | `ED-000001`, 30 piezas, lote `LOTE-A1`, responsable Caja |
| BI04 Acumulación | PASS | lote 30→35, valor 17.75, `ED-000002` |
| BI05 Todo o nada | PASS | caducado 422, sin operaciones/lotes, siguiente `ED-000003` |
| BI06 Existencias/kardex | PASS | 35 piezas (3 cajas + 5), 1 lote, 2 movimientos |
| BI07 Salida FEFO | PASS | `SD-000001`, 10+2 entre lotes |
| BI08 Con receta | PASS | controlado sin renglón 422; con receta 201; equivalente marcado |
| BI09 Sin existencia | PASS | 409, stock intacto |
| BI10 Cancelaciones | PASS | Caja 403; `CA-000001`; segunda 422; reversa de salida |
| BI11 Donantes | PASS | Caja crea/edita, no elimina; Admon elimina; tipo inválido 422 |
| BI12 Reporte/zona horaria | PASS | frontera de mes con 03:00 UTC correcta |
| BI13 Consumibles | PASS | ajuste, responsable, 422 por stock, fecha México, permisos |
| BI14 Orden + kit | PASS | −5 gasas, −1 jeringa; segunda llamada `ya_aplicada=true` |
| BI15 Todo o nada orden | PASS | 500 gasas → 422, stock intacto |
| BI16 Concurrencia donativo | PASS | dos salidas: 201/409; sin sobreventa |
| BI17 Concurrencia consumible | PASS | dos salidas: 201/422; stock final correcto |
| BI18 Concurrencia orden | PASS | una aplica, otra `ya_aplicada`; descuento único |
| BI19 Migración | PASS | conserva tabla con registros; recrea vacía |
| BI20 Folios | PASS | 0 duplicados, formatos válidos, 0 movimientos sin user_id |

## Navegador

| Escenario | Resultado | Evidencia |
| --- | --- | --- |
| F1 Login Caja / menú | PASS | Donativos completo; sin menús demo |
| F2 Existencias | PASS | tablas, lotes y desglose sin errores |
| F3 Entrada UI | PASS | `ED-000008`, 10 piezas, cajaUser |
| F4 Salida con receta UI | PASS | `SD-000006`, 3 piezas, FEFO |
| F5 Movimientos/cancelación | PASS | detalle 43→40; Caja sin botón; Admon cancela `CA-000003` |
| F6 Consumibles | PASS | alta por lote, procesar y detalle 30→32 |
| F7 Terminar orden | PASS | descuento único de 4 gasas; orden completada |
| F8 Rol Enfermera | PASS | solo lectura; sin Entrada/Salida |
| F9 Reporte/Donantes | PASS | render sin errores; edición de donante corregida |

## Fallo corregido durante la aceptación

`PUT /api/inventario/donantes/{id}` respondía 500 porque `reglas(true)` usaba `'sometimes|required'` dentro de un arreglo de reglas (`validateSometimes|required`). Se separaron las reglas y se agregó la prueba `test_actualizar_donante_no_responde_500`. Verificado por API y por el modal de donantes.

## Hallazgos abiertos

1. Kit dado de baja: sus consumibles no se descuentan y la orden puede completarse.
2. Consumible dado de baja: aplicar la orden responde 404 y bloquea a enfermería.
3. Sin stock suficiente: terminar la orden se bloquea con mensaje genérico.
4. Movimientos manuales: “Procesar” puede reenviarse dentro de la ventana de 10 s.
5. El detalle muestra “Captura Manual” para movimientos ligados a una orden.

## Archivos

- `agent/tests/inventario/aceptacion-inventario.ps1`
- `agent/tests/inventario/run-inventario-tests.ps1`
- `agent/tests/inventario/check-frontend-inventario.js`
- `agent/tests/fixtures/inventario-aceptacion-seed.sql`
- `backend/api-consulmdregister/tests/Feature/Inventario/IntegracionInventarioTest.php`
- `backend/api-consulmdregister/tests/Feature/Inventario/HallazgosInventarioTest.php`
- `backend/api-consulmdregister/tests/Feature/Inventario/DonativosTest.php` (de la rama)
- `backend/api-consulmdregister/tests/Feature/Inventario/ConsumiblesTest.php` (de la rama)
