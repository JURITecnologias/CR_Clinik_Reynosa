# Pruebas de aceptación — Backend (API y base de datos)

**Estado:** aprobado (2026-12-05)
**Carpeta:** `agent/tests/`
**Documento relacionado:** [`../plans/ordenes-clinicas-emergencia-analisis.md`](../plans/ordenes-clinicas-emergencia-analisis.md)

Estas pruebas validan el contrato de la API y los invariantes de base de datos. El flujo visual completo (imprimir receta, guardar emergencia, ver el listado de enfermería) se valida en [`frontend.md`](frontend.md).

> **Nota sobre el contrato:** estas pruebas describen el comportamiento esperado después de la corrección. Si la implementación cambia el nombre de un endpoint (por ejemplo, agrega `POST /api/consultas/{id}/finalizar`), actualizar la llamada, no el resultado esperado. Las pruebas B se ejecutan sobre una base desechable y con IDs de prueba, nunca sobre producción.

---

## 1. Preparación

**Preferencia de entorno:** usar **Docker** (especialmente para las pruebas de concurrencia, porque Apache atiende varios workers). Si Docker no está disponible, usar **Laragon/PHP local**.

### 1.1 Variables

```powershell
$API = 'http://127.0.0.1:8000/api'                       # Laragon
# $API = 'http://localhost:8090/bkend/public/api'         # Docker

$env:CLINIK_TEST_PASSWORD = '<contraseña definida en UsersTableSeeder>'
```

### 1.2 Tokens

```powershell
function Get-TestToken([string]$email) {
    $body = @{ email = $email; password = $env:CLINIK_TEST_PASSWORD } | ConvertTo-Json
    (Invoke-RestMethod -Uri "$API/login" -Method POST -ContentType 'application/json' -Body $body).token
}

$DoctorToken = Get-TestToken 'doctor@example.com'
$NurseToken  = Get-TestToken 'enfermera@example.com'
$AdminToken  = Get-TestToken 'admin@example.com'

$HDoctor = @{ Authorization = "Basic $DoctorToken"; 'Content-Type' = 'application/json' }
$HNurse  = @{ Authorization = "Basic $NurseToken";  'Content-Type' = 'application/json' }
$HAdmin  = @{ Authorization = "Basic $AdminToken";  'Content-Type' = 'application/json' }
```

### 1.3 Base y fixtures

```powershell
# Docker (copiar el archivo para conservar UTF-8)
docker compose exec app php artisan migrate --force
docker compose exec app php artisan db:seed --force
docker compose cp agent/tests/fixtures/aceptacion-seed.sql db:/tmp/aceptacion-seed.sql
docker compose exec -T db sh -c 'mysql -uroot -p"$MYSQL_ROOT_PASSWORD" --default-character-set=utf8mb4 crclinik < /tmp/aceptacion-seed.sql'

# Laragon (base desechable, sin perder acentos)
$env:DB_DATABASE = 'crclinik_aceptacion'
php artisan migrate --force
php artisan db:seed --force
cmd /c "mysql --default-character-set=utf8mb4 -u root -h 127.0.0.1 crclinik_aceptacion < agent\tests\fixtures\aceptacion-seed.sql"
```

> No uses `Get-Content ... | mysql` ni `| docker compose exec` para el fixture: en PowerShell puede perder los acentos y guardar `?` en la base.

Anotar los IDs que imprime el fixture y ajustar las variables:

```powershell
$DoctorId              = 1   # doctor_id
$Doctor2Id             = 2   # doctor2_id
$DoctorUserId          = 2   # doctor_user_id
$PacienteId            = 1   # paciente_id
$PacienteSinHistorialId = 2  # paciente_sin_historial_id
$ConsumibleId          = 1   # consumible_id
```

```text
Salida esperada del fixture: doctor_id, doctor2_id, paciente_id,
paciente_sin_historial_id, consumible_id, doctor_user_id.
```

### 1.4 IDs de servicios del catálogo

Los IDs de `servicios_medicos` dependen de los seeds. Obtenerlos y ajustar las variables:

```sql
SELECT id, nombre, categoria
FROM servicios_medicos
WHERE nombre IN ('Curaciones', 'Toma de Tension Arterial', 'Rayos X')
ORDER BY nombre;
```

```powershell
# Ajustar con los IDs que devuelve la consulta anterior
$CuracionesId = 13
$RayosXId = 7
```

### 1.5 Consultas SQL de apoyo

```sql
-- Órdenes de una consulta
SELECT id, consulta_id, folio_orden, estado, doctor_id, user_id, servicios_solicitados
FROM ordenes_clinicas
WHERE consulta_id = @consulta_id
ORDER BY id;

-- Conteo de órdenes activas (debe ser 1 después de la corrección)
SELECT COUNT(*) AS activas
FROM ordenes_clinicas
WHERE consulta_id = @consulta_id
  AND estado IN ('pendiente','en_proceso');

-- Servicios persistidos en la consulta
SELECT id, estatus, servicios_medicos, tipo_consulta_origen
FROM consultas
WHERE id = @consulta_id;
```

---

## 2. Casos de prueba

### B1 — Guardar servicios en una consulta normal

**Objetivo:** la consulta persiste los servicios de enfermería y no de enfermería sin depender de `sessionStorage`.

**Precondiciones:** paciente y doctor del fixture; consulta nueva en estatus `abierta`.

**Pasos:**

```powershell
$body = @{
    paciente_id = $PacienteId
    doctor_id   = $DoctorId
    fecha_consulta = (Get-Date).ToString('o')
    motivo_consulta = 'Consulta de aceptación B1'
    diagnostico = 'Diagnóstico de aceptación'
    estatus = 'abierta'
    temperatura = 36.5
    frecuencia_cardiaca = 80
    frecuencia_respiratoria = 18
    presion_arterial = '120/80'
    saturacion_oxigeno = 98
    peso = 70
    talla = 1.70
    medicamentos = @()
    servicios_medicos = @()
    motivos_consulta = @()
} | ConvertTo-Json -Depth 5

$consulta = Invoke-RestMethod -Uri "$API/consultas" -Method POST -Headers $HDoctor -Body $body
$ConsultaId = $consulta.consulta.id

$servicios = @(
    @{ id = $CuracionesId; nombre = 'Curaciones'; categoria = 'enfermeria'; solicitud = 'Limpieza de herida' },
    @{ id = $RayosXId; nombre = 'Rayos X'; categoria = 'medico'; solicitud = 'Estudio externo' }
)

$update = @{
    servicios_medicos = $servicios
    medicamentos = @()
    estatus = 'abierta'
    motivo_consulta = 'Consulta de aceptación B1'
    diagnostico = 'Diagnóstico de aceptación'
} | ConvertTo-Json -Depth 5

Invoke-RestMethod -Uri "$API/consultas/$ConsultaId" -Method PUT -Headers $HDoctor -Body $update
```

**Esperado:**

- `GET /api/consultas/{id}` devuelve los dos servicios en `servicios_medicos`.
- En base: `consultas.servicios_medicos` contiene ambos.
- No se crea orden en este paso.

**Evidencia:** respuesta de `GET /consultas/{id}` y consulta SQL.

---

### B2 — Crear la orden y verificar idempotencia

**Objetivo:** una consulta con servicios de enfermería tiene **una sola** orden activa, aunque se envíe más de una vez.

**Pasos:**

```powershell
$ordenBody = @{
    consulta_id = $ConsultaId
    paciente_id = $PacienteId
    doctor_id   = $DoctorId
    estado      = 'pendiente'
    servicios_solicitados = @(
        @{ id = $CuracionesId; nombre = 'Curaciones'; categoria = 'enfermeria'; solicitud = 'Limpieza de herida' }
    )
    fecha_orden = (Get-Date).ToString('yyyy-MM-dd')
    observaciones = 'Orden de aceptación B2'
    user_id = $DoctorUserId
} | ConvertTo-Json -Depth 5

$orden1 = Invoke-RestMethod -Uri "$API/ordenes-clinicas" -Method POST -Headers $HDoctor -Body $ordenBody
$orden2 = Invoke-RestMethod -Uri "$API/ordenes-clinicas" -Method POST -Headers $HDoctor -Body $ordenBody
```

**Esperado (después de la corrección):**

- La primera llamada crea la orden (`201`) con `folio_orden` único.
- La segunda llamada **no** crea otra orden: actualiza la misma y devuelve la misma `id` (o `200` con la orden existente).
- SQL: `COUNT(*)` de órdenes activas para `consulta_id = $ConsultaId` es **1**.
- SQL: `servicios_solicitados` contiene solo el servicio de enfermería.

**Estado actual (bug):** la segunda llamada crea otra orden. La prueba debe fallar antes de la corrección y pasar después.

---

### B3 — Servicios que no son de enfermería

**Objetivo:** un servicio no enfermería se guarda en la consulta/receta, pero **no** entra en la orden y no genera aviso.

**Pasos:**

```powershell
$ordenMixta = @{
    consulta_id = $ConsultaId
    paciente_id = $PacienteId
    doctor_id   = $DoctorId
    estado      = 'pendiente'
    servicios_solicitados = @(
        @{ id = $CuracionesId; nombre = 'Curaciones'; categoria = 'enfermeria'; solicitud = 'Limpieza' },
        @{ id = $RayosXId; nombre = 'Rayos X'; categoria = 'medico'; solicitud = 'Externa' }
    )
    fecha_orden = (Get-Date).ToString('yyyy-MM-dd')
    observaciones = 'Orden de aceptación B3'
    user_id = $DoctorUserId
} | ConvertTo-Json -Depth 5

Invoke-RestMethod -Uri "$API/ordenes-clinicas" -Method POST -Headers $HDoctor -Body $ordenMixta
```

**Esperado:**

- La orden resultante contiene **solo** `Curaciones` (enfermería).
- Si la orden solo tiene servicios no enfermería, **no se crea** orden.
- No hay mensaje de error visible para el usuario (esto se valida en F3).

**Nota:** si el backend decide rechazar con `422`, la prueba debe registrar la decisión y el frontend no debe mostrar un aviso genérico. La opción recomendada es filtrar silenciosamente.

---

### B4 — Validación de campos obligatorios de la orden

**Objetivo:** no devolver `500` cuando falta `consulta_id` o `doctor_id`.

**Pasos:**

```powershell
$invalida = @{
    paciente_id = $PacienteId
    estado = 'pendiente'
    servicios_solicitados = @(@{ id = $CuracionesId; nombre = 'Curaciones'; categoria = 'enfermeria' })
    fecha_orden = (Get-Date).ToString('yyyy-MM-dd')
    user_id = $DoctorUserId
} | ConvertTo-Json -Depth 5

try {
    Invoke-RestMethod -Uri "$API/ordenes-clinicas" -Method POST -Headers $HDoctor -Body $invalida
} catch {
    $_.Exception.Response.StatusCode.value__
    $_.ErrorDetails.Message
}
```

**Esperado:** `422` con errores de validación para `consulta_id` y `doctor_id`. **No** `500`.

---

### B5 — La enfermera ve la orden

**Objetivo:** el listado de órdenes no se filtra por rol/usuario y la enfermera tiene acceso de lectura.

**Pasos:**

```powershell
$lista = Invoke-RestMethod -Uri "$API/ordenes-clinicas?consulta_id=$ConsultaId&per_page=20" -Headers $HNurse
$lista.data | Select-Object id, folio_orden, estado, consulta_id
```

**Esperado:**

- `200`.
- La orden de `$ConsultaId` aparece en `data`.
- `folio_orden`, `paciente`, `doctor` y `servicios_solicitados` vienen en la respuesta.

---

### B6 — Concurrencia: dos creaciones simultáneas

**Objetivo:** dos solicitudes concurrentes para la misma consulta no crean dos órdenes ni dos folios iguales.

**Importante:** ejecutar contra Docker (Apache multi-worker) o Apache/Nginx. `php artisan serve` es de un solo hilo y no reproduce la carrera.

**Pasos (PowerShell 5.1):**

```powershell
$jobs = 1..2 | ForEach-Object {
    Start-Job -ScriptBlock {
        param($uri, $token, $body)
        $h = @{ Authorization = "Basic $token"; 'Content-Type' = 'application/json' }
        try {
            $r = Invoke-WebRequest -UseBasicParsing -Uri $uri -Method POST -Headers $h -Body $body
            [pscustomobject]@{ Status = $r.StatusCode; Body = $r.Content }
        } catch {
            [pscustomobject]@{ Status = $_.Exception.Response.StatusCode.value__; Body = $_.ErrorDetails.Message }
        }
    } -ArgumentList "$API/ordenes-clinicas", $DoctorToken, $ordenBody
}

$jobs | Wait-Job | Receive-Job
$jobs | Remove-Job
```

**Esperado:**

- Ambas respuestas son `200`/`201` (o una `200` y una `201`), sin `500`.
- SQL: **una** orden activa para la consulta.
- SQL: los `folio_orden` de las órdenes creadas en la prueba son únicos.
- Si la implementación usa un `idempotency_key`, verificar que las dos solicitudes devuelvan la misma orden.

---

### B7 — Origen de la consulta (`tipo_consulta_origen`)

**Objetivo:** el backend distingue consulta normal de emergencia.

**Pasos:**

```powershell
# Normal (B1)
$normal = Invoke-RestMethod -Uri "$API/consultas/$ConsultaId" -Headers $HDoctor
$normal.tipo_consulta_origen

# Emergencia
$emergenciaBody = @{
    paciente_id = $PacienteId
    doctor_id = $DoctorId
    fecha_consulta = (Get-Date).ToString('o')
    motivo_consulta = 'Emergencia de aceptación B7'
    estatus = 'abierta'
    medicamentos = @()
    servicios_medicos = @()
    motivos_consulta = @()
} | ConvertTo-Json -Depth 5

$emergencia = Invoke-RestMethod -Uri "$API/consultas/emergencia" -Method POST -Headers $HNurse -Body $emergenciaBody
$EmergenciaId = $emergencia.consulta.id
$emergencia.consulta.tipo_consulta_origen
```

**Esperado:**

- Normal: `consulta`.
- Emergencia: `emergencia`.
- El campo se devuelve en `GET /consultas/{id}`.

---

### B8 — Receta inexistente: 404 esperado

**Objetivo:** el backend responde `404` correcto cuando la consulta no tiene receta; el frontend no debe mostrarlo como error (F7).

**Pasos:**

```powershell
try {
    Invoke-RestMethod -Uri "$API/receta-medica/consulta/$ConsultaId" -Headers $HDoctor
} catch {
    $_.Exception.Response.StatusCode.value__
    $_.ErrorDetails.Message
}
```

**Esperado:** `404` con `{"message":"Receta no encontrada"}`. No `500`.

---

### B9 — Receta con validación incompleta: 422 claro

**Objetivo:** un `POST /receta-medica` inválido devuelve `422` con `errors`, no un error genérico.

**Pasos:**

```powershell
$recetaIncompleta = @{
    paciente_id = $PacienteId
    consulta_id = $ConsultaId
    doctor_id = $DoctorId
    fecha_emision = (Get-Date).ToString('o')
    fecha_consulta = (Get-Date).ToString('o')
    nombre_doctor = 'Dr. Aceptación'
    titulo_doctor = 'Médico General'
    numero_cedula = 'ACE-DOC-001'
    # telefono_doctor ausente a propósito
    nombre_completo_paciente = 'Paciente Aceptación'
    fecha_nacimiento_paciente = '1990-05-10'
    edad_paciente = '36'
    diagnostico = ''   # vacío a propósito
    medicamentos = @()
    servicios_medicos = @()
} | ConvertTo-Json -Depth 5

try {
    Invoke-RestMethod -Uri "$API/receta-medica" -Method POST -Headers $HDoctor -Body $recetaIncompleta
} catch {
    $_.Exception.Response.StatusCode.value__
    $_.ErrorDetails.Message
}
```

**Esperado:** `422` con `errors.telefono_doctor` y `errors.diagnostico`. El frontend debe mostrar esos mensajes (F8), no “Error al actualizar la consulta”.

---

### B10 — Sincronización al guardar una emergencia

**Objetivo:** si el backend expone `POST /api/consultas/{id}/finalizar` o sincroniza automáticamente al guardar una emergencia, la orden existe después del guardado.

**Pasos (si aplica el endpoint):**

```powershell
$finalizar = @{
    servicios_medicos = @(
        @{ id = $CuracionesId; nombre = 'Curaciones'; categoria = 'enfermeria'; solicitud = 'Limpieza' }
    )
    estatus = 'enfermeria'
} | ConvertTo-Json -Depth 5

Invoke-RestMethod -Uri "$API/consultas/$EmergenciaId/finalizar" -Method POST -Headers $HNurse -Body $finalizar
```

**Esperado:**

- La consulta de emergencia queda con una orden activa.
- La orden contiene solo servicios de enfermería.
- Si no hay servicios de enfermería, no se crea orden.

**Si la implementación no agrega endpoint**, esta prueba se cubre con el flujo de navegador F5. Registrar la decisión.

---

### B11 — Históricos y despliegue

**Objetivo:** la migración de `tipo_consulta_origen` no rompe datos existentes y los duplicados históricos se conservan.

**Pasos:**

```sql
-- Antes de migrar (base de staging con datos de prueba)
SELECT COUNT(*) AS ordenes_antes FROM ordenes_clinicas;

-- Ejecutar la migración
-- php artisan migrate --force

-- Después
SELECT COUNT(*) AS ordenes_despues FROM ordenes_clinicas;
SELECT COUNT(*) AS con_origen FROM consultas WHERE tipo_consulta_origen IS NOT NULL;
```

**Esperado:**

- `ordenes_antes = ordenes_despues`.
- Todas las consultas existentes tienen `tipo_consulta_origen = 'consulta'` por default.
- No se ejecuta limpieza de duplicados.
- No se crea un índice único que falle por duplicados históricos.

---

### B12 — Folio único en creación normal

**Objetivo:** el folio se asigna de forma atómica.

**Pasos:**

1. Crear dos consultas nuevas con servicios de enfermería.
2. Crear una orden para cada una (o dos en paralelo).
3. Consultar:

```sql
SELECT folio_orden, COUNT(*) AS repeticiones
FROM ordenes_clinicas
GROUP BY folio_orden
HAVING COUNT(*) > 1;
```

**Esperado:** cero filas. Los folios son únicos y consecutivos según `configuracion_sistema.folio_orden_clinica`.

---

## 3. Limpieza de datos de prueba

En la base desechable:

```sql
-- Ajustar los IDs de la prueba
DELETE FROM ordenes_clinicas_consumos WHERE orden_clinica_id IN (SELECT id FROM ordenes_clinicas WHERE consulta_id IN (@consulta_ids));
DELETE FROM ordenes_clinicas WHERE consulta_id IN (@consulta_ids);
DELETE FROM receta_medica WHERE consulta_id IN (@consulta_ids);
DELETE FROM consultas WHERE id IN (@consulta_ids);
```

O recrear la base completa. No ejecutar limpieza en producción.

---

## 4. Resultado

Registrar en [`README.md`](README.md) la tabla de aceptación con:

- Prueba.
- Resultado (`PASS` / `FAIL` / `N/A`).
- Evidencia (comando, estado HTTP, resultado SQL, captura).
- Persona que ejecutó y fecha.
- Si falla: comportamiento observado, comportamiento esperado y archivo/línea sospechosa.
