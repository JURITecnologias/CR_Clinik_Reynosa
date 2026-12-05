# Pruebas de aceptación — órdenes clínicas (normal y emergencia)

**Estado:** aprobado (2026-12-05)
**Rama de referencia:** `fix/revision-ordenes-clinicas-emergencia`
**Documento relacionado:** [`../plans/ordenes-clinicas-emergencia-analisis.md`](../plans/ordenes-clinicas-emergencia-analisis.md)

Esta carpeta concentra las pruebas que deben ejecutarse antes de aceptar cualquier cambio en el flujo de órdenes clínicas, receta médica, consulta normal o consulta de emergencia.

## Contenido

| Archivo | Uso |
| --- | --- |
| [`backend.md`](backend.md) | Pruebas de API y base de datos (invariantes, validaciones, concurrencia, folios). |
| [`frontend.md`](frontend.md) | Pruebas de navegador de los flujos de doctor y enfermera. |
| [`fixtures/aceptacion-seed.sql`](fixtures/aceptacion-seed.sql) | Datos sintéticos para ejecutar las pruebas. |
| [`fixtures/aceptacion.http`](fixtures/aceptacion.http) | Colección opcional de peticiones HTTP para pruebas manuales. |

> Documentos aprobados el 2026-12-05. Se indexan en QMD según [`../tools/markdown-approval-and-indexing.md`](../tools/markdown-approval-and-indexing.md).

## Reglas de seguridad

- Ejecutar **solo** sobre una base desechable, local o de staging. Nunca sobre la base de producción.
- No copiar pacientes reales, credenciales, tokens ni llaves privadas a este documento ni a los fixtures.
- Los usuarios de prueba salen de `UsersTableSeeder`; la contraseña se lee del seeder y se exporta en la sesión local, no se escribe en el repositorio.
- Registrar evidencia sin datos sensibles: estados HTTP, cuerpos de error, resultados SQL agregados, capturas del navegador.

## Precondiciones

**Preferencia de entorno:** usar **Docker** (Opción A). Si Docker no está disponible en la máquina, usar **Laragon/PHP local** (Opción B).

1. Estar en la rama `fix/revision-ordenes-clinicas-emergencia` o en la rama que se va a aceptar.
2. Tener migraciones y seeds aplicados en una base desechable.
3. Haber cargado `fixtures/aceptacion-seed.sql`.
4. Tener la API y el frontend accesibles.

### Opción A — Docker (preferida, recomendada para concurrencia)

```powershell
docker compose up --build -d
docker compose ps
```

- Frontend: `http://localhost:8090/login.php` (o el puerto configurado en `CLINIK_HTTP_PORT`).
- API: `http://localhost:8090/bkend/public/api`.
- La imagen debe haberse construido desde la rama actual; si no, ejecutar `docker compose up --build -d`.

> **Llave de receta en Docker:** la imagen no incluye `backend/api-consulmdregister/storage/app/keys/private.pem` por seguridad. Para las pruebas que generan receta (F1, F4, F8), inyectar una llave de prueba después de construir:
>
> ```powershell
> docker compose exec -T app sh -c 'mkdir -p storage/app/keys'
> docker compose cp backend/api-consulmdregister/storage/app/keys/private.pem app:/var/www/html/backend/api-consulmdregister/storage/app/keys/private.pem
> docker compose cp backend/api-consulmdregister/storage/app/keys/public.pem app:/var/www/html/backend/api-consulmdregister/storage/app/keys/public.pem
> ```
>
> Usar una llave local/de prueba, nunca la de producción. Si se reconstruye la imagen, hay que volver a inyectarla.

### Opción B — Laragon / PHP local (alternativa si Docker no está disponible)

```powershell
# API
$env:DB_DATABASE='crclinik_aceptacion'
php artisan migrate --force
php artisan db:seed --force
php artisan serve --host=127.0.0.1 --port=8000

# Frontend (desde front/)
php -S 127.0.0.1:8001 -t .
```

- API: `http://127.0.0.1:8000/api`.
- Frontend: `http://127.0.0.1:8001/login.php`.
- `php artisan serve` es de un solo hilo: **no sirve** para probar concurrencia real. Para las pruebas de concurrencia usar Docker (Apache con varios workers) o Apache/Nginx.

## Orden de ejecución

1. Preparar la base y cargar los fixtures.
2. Ejecutar [`backend.md`](backend.md).
3. Ejecutar [`frontend.md`](frontend.md).
4. Registrar el resultado en la tabla de aceptación.
5. Guardar evidencia en el ticket o en la carpeta de evidencias del equipo (no en `agent/`).

## Datos de prueba

El fixture crea, sin datos reales:

- Un perfil de doctor para el usuario sembrado `doctor@example.com`.
- Un segundo doctor para probar el selector.
- Un paciente con historial médico.
- Un paciente sin historial médico (regresión de `renderConsultaPaciente`).
- Horarios activos para ambos doctores.
- Un consumible de prueba para el paso 4 de emergencia.

IDs esperados: el fixture imprime al final `doctor_id`, `doctor2_id`, `paciente_id`, `paciente_sin_historial_id` y `consumible_id`. Anotarlos para usarlos en las pruebas.

Validación del fixture: se ejecutó dos veces seguidas sobre una base recién migrada (`crclinik_acceptance2`) y no duplicó filas; los IDs se mantuvieron estables.

## Variables de entorno sugeridas

```powershell
$env:CLINIK_API = 'http://127.0.0.1:8000/api'          # Laragon
# $env:CLINIK_API = 'http://localhost:8090/bkend/public/api'  # Docker
$env:CLINIK_TEST_PASSWORD = '<contraseña del seeder>'  # solo en la sesión local
```

## Criterio de aceptación global

Un cambio se acepta cuando:

- Todas las pruebas B (backend) y F (frontend) aplicables pasan.
- No hay errores 500 inesperados.
- No se crean órdenes duplicadas nuevas.
- La enfermera ve la orden correcta.
- La receta y el PDF siguen funcionando.
- El aviso falso de “receta no encontrada” ya no aparece.

## Tabla de registro — ejecución 2026-12-05

| Prueba | Resultado | Evidencia | Ejecutó | Fecha |
| --- | --- | --- | --- | --- |
| B1 | PASS | PUT/GET 200; 2 servicios persistidos; consulta 1. | Agente | 2026-12-05 |
| B2 | PASS | POST 201/200; misma orden id 1; 1 activa. | Agente | 2026-12-05 |
| B3 | PASS | Mixta 200 con 1 servicio de enfermería; solo no enfermería 422; sin orden nueva. | Agente | 2026-12-05 |
| B4 | PASS | Sin `doctor_id` → 422. | Agente | 2026-12-05 |
| B5 | PASS | Enfermera: GET 200, 1 fila. | Agente | 2026-12-05 |
| B6 | PASS | Dos POST concurrentes: 200 + 201; 1 activa. | Agente | 2026-12-05 |
| B7 | PASS | Normal `consulta`; emergencia `emergencia`. | Agente | 2026-12-05 |
| B8 | PASS | Receta inexistente → 404 esperado. | Agente | 2026-12-05 |
| B9 | PASS | 422 con `telefono_doctor` y `diagnostico` (body UTF-8 sin BOM). | Agente | 2026-12-05 |
| B10 | N/A | Sin endpoint `/finalizar`; la sincronización de emergencia se valida en F5. | Agente | 2026-12-05 |
| B11 | PASS | Órdenes antes=2, después=2; orígenes nulos=0. | Agente | 2026-12-05 |
| B12 | PASS | Folios duplicados=0. | Agente | 2026-12-05 |
| F1 | PASS | Consulta 5 → estatus `enfermeria`, orden folio 3, receta; enfermera ve folio 3. | Agente | 2026-12-05 |
| F2 | PASS | “Toma de Signos” resolvió a “Toma de Signos Vitales” (id 33); orden folio 4. | Agente | 2026-12-05 |
| F3 | PASS | “Rayos X” → estatus `completada`, sin orden, sin aviso. | Agente | 2026-12-05 |
| F4 | PASS | Reimpresión: 1 activa, misma orden 3; reintento tras rate limit. | Agente | 2026-12-05 |
| F5 | PASS | Emergencia 10: orden folio 5 con 2 servicios de enfermería y 1 consumible; reintento tras rate limit. | Agente | 2026-12-05 |
| F6 | PASS | Emergencia 11 solo “Rayos X”: sin orden, sin aviso. | Agente | 2026-12-05 |
| F7 | PASS | Consulta 8 sin receta: sin alerta falsa ni error de consola. | Agente | 2026-12-05 |
| F8 | PASS | Diagnóstico vacío → 422 con mensaje claro; consulta abierta, sin orden. | Agente | 2026-12-05 |
| F9 | PASS | Paciente sin historial: campos y signos cargados; género `N/A`; sin `TypeError`. | Agente | 2026-12-05 |
| F10 | PASS | Doctor preselecciona id 1 y puede cambiar a id 2; enfermera sin `doctor_info` queda en id 1. | Agente | 2026-12-05 |

## Resultado global

- **21 PASS, 1 N/A, 0 FAIL.**
- Entorno: Docker Compose, app en `http://localhost:8090`, base `crclinik` limpia, `DatabaseSeeder` y `aceptacion-seed.sql`.
- Evidencia adicional: B6 y F5 ejecutados sobre Apache multi-worker; F1 verificado también en el listado de enfermería.

## Notas de la ejecución

- La API aplica un límite de 60 solicitudes por minuto. Los escenarios pesados (F4, F5) requirieron esperar ~65 segundos y reintentar; no es un fallo funcional.
- El fixture ahora asigna `telefono` y `telefono_personal` al doctor; sin eso, la receta falla con `telefono_doctor` requerido. F8 provoca el 422 dejando `diagnostico` vacío.
- B9 se reejecutó con un cuerpo UTF-8 sin BOM. El primer intento del script agregó BOM y el backend no pudo parsear el JSON; se corrigió la prueba, no la aplicación.
- La consulta de emergencia conserva estatus `abierta` después de “Guardar”; la orden se crea/actualiza correctamente, que es el criterio de la prueba.

## Validación adicional en producción — 2026-12-05

- URL: `https://crclinik.juritecnologias.com`
- Deployment: run `47561061772`, entorno **prod**, rama `fix/revision-ordenes-clinicas-emergencia`.
- Migración `tipo_consulta_origen` aplicada (confirmado por el usuario).
- Paciente sintético: **PACIENTE PRUEBA ACEPTACION** (id 15). No se usaron pacientes reales.
- Doctor: `MarcoCantu` (user 6, `doctor_info` 2). Enfermera: `enfermeraIA` (user 11).
- Servicios usados: `Curaciones` (13), `Toma de Tension Arterial` (14), `Rayos X` (7). Consumible: `Gasa 10X10 CM` (4).
- Registros creados para la prueba: consultas **64-74**; órdenes **24-28**. Quedan identificados con “PRUEBA ACEPTACION”.

| Bloque | Resultado | Evidencia |
| --- | --- | --- |
| Backend B1-B12 | **11 PASS + B10 N/A** | Consulta 64; orden 24 idempotente; concurrencia 200+201 con 1 activa; origen `consulta`/`emergencia`; 404/422 de receta; folios 24-25 únicos. |
| Frontend F1-F10 | **10 PASS** | F1 consulta 68/orden 26; F2 consulta 69/orden 27; F3 consulta 70 sin orden; F4 reimpresión de 26; F5 consulta 73/orden 28 + consumible; F6 consulta 74 sin orden; F7/F8 consulta 71; F9 consulta 72; F10 selector. |
| **Total producción** | **21 PASS, 1 N/A, 0 FAIL** | Misma matriz que Docker, sobre la URL pública. |

### Observaciones de producción

- El límite de 60 req/min obligó a esperar ~65 s y reintentar F3 y F10; no es un fallo funcional.
- `GET /api/pacientes/buscar?nombre=...` respondió 404 en el primer deploy porque la ruta era capturada por `/pacientes/{id}`. **Quedó resuelto tras el redeploy** `47563914824`: la misma petición ahora responde 200.
- El workflow de deploy escribe `APP_DEBUG=true` en producción; debería ser `false`.
- El deploy se hizo desde la rama, pero el PR #35 sigue abierto. Si se vuelve a desplegar `main` sin mergear, se revierte el fix.

### Re-ejecución post-merge — deploy 47563914824

- Deployment: run `47563914824`, entorno **prod**, head `9c22202` (merge de `main` `3a3169d` + fix de órdenes).
- Resultado: **21 PASS, 1 N/A (B10), 0 FAIL**.
- Registros nuevos: consultas **75-85**; órdenes **29-33**. Siguen identificados con “PRUEBA ACEPTACION”.
- Evidencia clave: B1 consulta 75/orden 29; B6 concurrencia 200+201 con 1 activa; B7 emergencia 77; B9 422 con `telefono_doctor` + `diagnostico`; F1 consulta 79/orden 31; F2 consulta 80/orden 32; F3 consulta 81 sin orden; F4 reimpresión de 31; F5 consulta 84/orden 33 + consumible 18; F6 consulta 85 sin orden; F7/F8 consulta 82; F9 consulta 83; F10 selector.
- Reintentos por rate limit: F3 y F10 (enfermera). No son fallos funcionales.

## Firma de aceptación

- Ejecutado por: agente OpenCode.
- Fecha de ejecución: 2026-12-05.
- Entornos: Docker Compose (`cr_clinik_reynosa-app-1`, `cr_clinik_reynosa-db-1`) y producción (`https://crclinik.juritecnologias.com`).
- Aprobado por: **Marco A. Cantu Gea**
- Fecha de aprobación: **2026-12-05**
- Firma: **/s/ Marco A. Cantu Gea** — registrada por instrucción expresa del usuario en la conversación del 2026-12-05.
- Observaciones: Matriz B/F ejecutada sin fallos funcionales; **21 PASS, 1 N/A (B10), 0 FAIL** en Docker, **21 PASS, 1 N/A, 0 FAIL** en el primer deploy de producción y **21 PASS, 1 N/A, 0 FAIL** en la re-ejecución post-merge (`47563914824`). Los reintentos de F3/F4/F5/F10 fueron por el límite de 60 req/min de la API.

## Limpieza

- Docker: `docker compose down -v` elimina el volumen local de la base. Usar solo si se acepta perder los datos de prueba.
- Laragon: eliminar la base `crclinik_aceptacion` y volver a crearla.
- No borrar ni modificar bases ajenas a la prueba.

## Mantenimiento

- Los documentos ya están aprobados e indexados.
- Si se agregan o corrigen resultados, actualizar esta tabla y refrescar QMD después de la revisión.
- Mantener los fixtures sin datos reales y los registros de prueba claramente identificados.
- Para nuevos flujos, agregar el caso B/F correspondiente y actualizar la matriz.
