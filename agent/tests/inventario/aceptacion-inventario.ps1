#requires -Version 5.1
<#
.SYNOPSIS
    Pruebas de aceptación del módulo de inventario (donativos + consumibles)
    contra una instancia real (Docker + Apache multi-worker).

.DESCRIPTION
    Ejecuta la matriz BI1-BI20 definiendo casos de negocio, permisos,
    concurrencia y migración. Requiere que el stack esté levantado y migrado:

        $env:CLINIK_HTTP_PORT='8090'
        docker compose -p crclinik-acc up --build -d
        docker compose -p crclinik-acc exec app php artisan migrate --force
        docker compose -p crclinik-acc exec app php artisan db:seed --force

    El script carga agent/tests/fixtures/inventario-aceptacion-seed.sql,
    limpia el estado del módulo y ejecuta las pruebas por HTTP con curl.exe.
    No usar contra producción.

.EXAMPLE
    powershell -ExecutionPolicy Bypass -File agent/tests/inventario/aceptacion-inventario.ps1
#>
[CmdletBinding()]
param(
    [string]$ApiBase = 'http://localhost:8090/bkend/public/api',
    [string]$Project = 'crclinik-acc',
    [string]$DbName = 'crclinik',
    [string]$DbRootPassword = 'clinik_root_local_only',
    [string]$Password = 'Passw0rd!',
    [switch]$SkipReset
)

$ErrorActionPreference = 'Continue'
try { [Console]::OutputEncoding = [System.Text.Encoding]::UTF8 } catch { }

$Backend = (Resolve-Path (Join-Path $PSScriptRoot '..\..\..')).Path
$Fixtures = Join-Path $Backend 'agent\tests\fixtures\inventario-aceptacion-seed.sql'
$LogDir = Join-Path $env:TEMP 'inventario-aceptacion'
New-Item -ItemType Directory -Force -Path $LogDir | Out-Null
$LogFile = Join-Path $LogDir ('aceptacion-' + (Get-Date -Format 'yyyyMMdd-HHmmss') + '.log')
$Tmp = Join-Path $LogDir 'curl'
New-Item -ItemType Directory -Force -Path $Tmp | Out-Null

$script:Resultados = New-Object System.Collections.ArrayList
$script:FallasCaso = @()
$script:EsperasRateLimit = 0
$script:ContadorPeticion = 0

function Log($texto) {
    Write-Host $texto
    Add-Content -Path $LogFile -Value $texto -Encoding UTF8
}

function Sql {
    param([string]$Consulta, [string]$Base = $DbName)
    $salida = & docker compose -p $Project exec -T -e "MYSQL_PWD=$DbRootPassword" db mysql -uroot -N -B $Base -e $Consulta 2>&1
    if ($LASTEXITCODE -ne 0) { throw "MySQL falló: $salida" }
    return (($salida | Out-String).Trim())
}

function Sql-Multi {
    param([string]$Consulta, [string]$Base = $DbName)
    $salida = & docker compose -p $Project exec -T -e "MYSQL_PWD=$DbRootPassword" db mysql -uroot -B $Base -e $Consulta 2>&1
    if ($LASTEXITCODE -ne 0) { throw "MySQL falló al ejecutar el bloque solicitado: $salida" }
}

function Api {
    param(
        [string]$Metodo,
        [string]$Ruta,
        [string]$Token = '',
        $Cuerpo = $null,
        [int]$Intento = 1
    )
    $script:ContadorPeticion++
    $id = [guid]::NewGuid().ToString('N')
    $respuesta = Join-Path $Tmp "$id.body"
    $args = @('-s', '-o', $respuesta, '-w', '%{http_code}', '-X', $Metodo, "$ApiBase$Ruta",
        '-H', 'Accept: application/json', '--max-time', '60')
    if ($Token) { $args += @('-H', "Authorization: Basic $Token") }
    if ($null -ne $Cuerpo) {
        $archivo = Join-Path $Tmp "$id.json"
        [System.IO.File]::WriteAllText($archivo, ($Cuerpo | ConvertTo-Json -Depth 10 -Compress), (New-Object System.Text.UTF8Encoding($false)))
        $args += @('-H', 'Content-Type: application/json', '--data-binary', "@$archivo")
    }
    $estadoTexto = (& curl.exe @args) | Out-String
    $estado = 0
    [void][int]::TryParse($estadoTexto.Trim(), [ref]$estado)
    $textoRespuesta = ''
    if (Test-Path $respuesta) { $textoRespuesta = [System.IO.File]::ReadAllText($respuesta, [System.Text.Encoding]::UTF8) }
    Remove-Item $respuesta -ErrorAction SilentlyContinue

    if ($estado -eq 429 -and $Intento -le 2) {
        $script:EsperasRateLimit++
        Log "         (límite de 60 req/min alcanzado, esperando 65 s...)"
        Start-Sleep -Seconds 65
        return Api -Metodo $Metodo -Ruta $Ruta -Token $Token -Cuerpo $Cuerpo -Intento ($Intento + 1)
    }

    $json = $null
    if ($textoRespuesta) { try { $json = $textoRespuesta | ConvertFrom-Json } catch { } }
    return [pscustomobject]@{ Status = $estado; Body = $json; Raw = $textoRespuesta }
}

function Login($email) {
    $r = Api 'POST' '/login' '' @{ email = $email; password = $Password }
    if ($r.Status -ne 200) { throw "Login de $email falló: $($r.Status) $($r.Raw)" }
    return $r.Body.token
}

function Caso-Inicio {
    $script:FallasCaso = @()
}

function Assert-That {
    param($Condicion, [string]$Mensaje)
    if (-not $Condicion) { $script:FallasCaso += $Mensaje }
}

function Caso-Fin {
    param([string]$Id, [string]$Nombre, [string]$Evidencia)
    $ok = ($script:FallasCaso.Count -eq 0)
    $estado = if ($ok) { 'PASS' } else { 'FAIL' }
    [void]$script:Resultados.Add([pscustomobject]@{ Id = $Id; Nombre = $Nombre; Estado = $estado; Evidencia = $Evidencia; Fallas = ($script:FallasCaso -join ' | ') })
    $color = if ($ok) { 'Green' } else { 'Red' }
    Write-Host ("  {0,-5} {1,-4} {2}" -f $Id, $estado, $Nombre) -ForegroundColor $color
    $linea = "$Id`t$estado`t$Nombre`t$Evidencia"
    Add-Content -Path $LogFile -Value $linea -Encoding UTF8
    if (-not $ok) {
        foreach ($f in $script:FallasCaso) { Write-Host "         -> $f" -ForegroundColor Red; Add-Content -Path $LogFile -Value "    FALLA: $f" -Encoding UTF8 }
    } elseif ($Evidencia) {
        Write-Host "         $Evidencia" -ForegroundColor DarkGray
    }
}

# ---------- Espera del stack ----------
Log "== Aceptación de inventario =="
Log "API: $ApiBase"
$listo = $false
for ($i = 0; $i -lt 30; $i++) {
    $r = Api 'GET' '/inventario/existencias'
    if ($r.Status -eq 401 -or $r.Status -eq 200) { $listo = $true; break }
    Start-Sleep -Seconds 3
}
if (-not $listo) { throw "La API no responde en $ApiBase. Levanta el stack con docker compose." }
Log "API en línea."

# ---------- Fixture ----------
Log "Cargando fixture de inventario..."
& docker compose -p $Project cp $Fixtures db:/tmp/inventario-aceptacion-seed.sql 2>$null | Out-Null
if ($LASTEXITCODE -ne 0) { throw 'No se pudo copiar el fixture al contenedor de MySQL.' }
$salidaFixture = & docker compose -p $Project exec -T -e "MYSQL_PWD=$DbRootPassword" db sh -c 'mysql -uroot --default-character-set=utf8mb4 -N -B crclinik < /tmp/inventario-aceptacion-seed.sql' 2>&1
if ($LASTEXITCODE -ne 0) { throw "El fixture falló: $salidaFixture" }
$fila = (($salidaFixture | Out-String).Trim() -split "`r?`n") | Select-Object -Last 1
$ids = $fila -split "`t"
if ($ids.Count -lt 15) { throw "Salida inesperada del fixture: $fila" }
$CajaUserId = [int]$ids[0]; $AdminUserId = [int]$ids[1]; $DonanteId = [int]$ids[2]
$MedParacetamol = [int]$ids[3]; $MedAmoxicilina = [int]$ids[4]; $MedClonazepam = [int]$ids[5]; $MedSinPiezas = [int]$ids[6]
$ConGasas = [int]$ids[7]; $ConJeringa = [int]$ids[8]; $ConAlcohol = [int]$ids[9]
$KitId = [int]$ids[10]; $PacienteId = [int]$ids[11]; $ConsultaId = [int]$ids[12]; $RecetaId = [int]$ids[13]; $OrdenId = [int]$ids[14]
Log "IDs: paciente=$PacienteId consulta=$ConsultaId receta=$RecetaId orden=$OrdenId donante=$DonanteId"

if (-not $SkipReset) {
    Log "Limpiando estado del módulo..."
    Sql-Multi @"
DELETE FROM inventario_movimientos WHERE movimiento_cancelado_id IS NOT NULL;
DELETE FROM inventario_movimientos;
DELETE FROM inventario_existencias;
DELETE FROM inventario_operaciones WHERE operacion_cancelada_id IS NOT NULL;
DELETE FROM inventario_operaciones;
DELETE FROM movimientos_consumos;
UPDATE configuracion_sistema SET valor='1' WHERE variable IN
  ('folio_inventario_entrada_donativo','folio_inventario_salida_donativo','folio_inventario_cancelacion');
UPDATE consumibles SET stock_actual = CASE codigo_interno
  WHEN 'ACE-GASA-01' THEN 100 WHEN 'ACE-JER-01' THEN 60 WHEN 'ACE-ALC-01' THEN 25
  ELSE stock_actual END;
DELETE FROM donantes WHERE nombre LIKE 'DONANTE ACEPTACION %' AND nombre <> 'DONANTE ACEPTACION INVENTARIO';
UPDATE ordenes_clinicas SET estado='pendiente' WHERE id=$OrdenId;
DELETE FROM movimientos_consumos WHERE referencia_tipo='orden_clinica' AND referencia_id=$OrdenId;
"@
}

# ---------- Tokens ----------
$TCaja = Login 'caja@example.com'
$TAdmin = Login 'admin@example.com'
$TEnf = Login 'enfermera@example.com'
$TDoctor = Login 'doctor@example.com'
Log "Sesiones iniciadas (Caja, Admon, Enfermera, Doctor)."

# ===========================================================================
# BI1 — Autenticación y matriz de roles
# ===========================================================================
Caso-Inicio
$r = Api 'GET' '/inventario/existencias'
Assert-That ($r.Status -eq 401) 'Sin token debe responder 401.'
foreach ($par in @(@('Doctor', $TDoctor), @('Enfermera', $TEnf), @('Caja', $TCaja), @('Admon', $TAdmin))) {
    $x = Api 'GET' '/inventario/existencias' $par[1]
    Assert-That ($x.Status -eq 200) "$($par[0]) debe poder consultar existencias (recibió $($x.Status))."
}
$r = Api 'POST' '/inventario/donativos/entradas' $TDoctor @{ donante_id = $DonanteId; renglones = @() }
Assert-That ($r.Status -eq 403) "Doctor no debe registrar entradas (recibió $($r.Status))."
$r = Api 'POST' '/inventario/donativos/entradas' $TEnf @{ donante_id = $DonanteId; renglones = @() }
Assert-That ($r.Status -eq 403) "Enfermera no debe registrar entradas (recibió $($r.Status))."
$r = Api 'POST' '/inventario/operaciones/1/cancelar' $TCaja @{ motivo = 'Prueba de permisos' }
Assert-That ($r.Status -eq 403 -or $r.Status -eq 404) "Caja no debe cancelar operaciones (recibió $($r.Status))."
Caso-Fin 'BI01' 'Autenticación y matriz de roles' '401 sin token; lectura 200 para 4 roles; escritura 403 Doctor/Enfermera/Caja.'

# ===========================================================================
# BI2 — Catálogo: piezas por presentación y costo de referencia
# ===========================================================================
Caso-Inicio
$r = Api 'GET' '/medicamentos/buscar?query=PARACETAMOL%20500%20MG%20ACEPTACION' $TAdmin
Assert-That ($r.Status -eq 200) "Búsqueda de medicamentos debe responder 200 (recibió $($r.Status))."
$med = @($r.Body) | Where-Object { $_.id -eq $MedParacetamol } | Select-Object -First 1
Assert-That ($med.piezas_por_unidad -eq 10) 'piezas_por_unidad debe ser 10.'
Assert-That ([decimal]$med.costo_referencia -eq 35.5) 'costo_referencia debe ser 35.50.'
$r = Api 'PUT' "/medicamentos/$MedAmoxicilina" $TAdmin @{ piezas_por_unidad = 12; costo_referencia = 96.25 }
Assert-That ($r.Status -eq 200) "Actualizar el catálogo debe responder 200 (recibió $($r.Status))."
Caso-Fin 'BI02' 'Catálogo con piezas por presentación y costo' "Paracetamol ppu=$($med.piezas_por_unidad) costo=$($med.costo_referencia); amoxicilina actualizada a 96.25."

# ===========================================================================
# BI3 — Entrada de donativo en cajas (UOM)
# ===========================================================================
Caso-Inicio
$r = Api 'POST' '/inventario/donativos/entradas' $TCaja @{
    donante_id = $DonanteId
    documento_referencia = 'ACE-CD-001'
    fecha_recepcion = (Get-Date).ToString('yyyy-MM-dd')
    observaciones = 'Entrada de aceptación BI3'
    renglones = @(@{ medicamento_id = $MedParacetamol; unidad_captura = 'UOM'; cantidad = 3; lote = ' lote-a1 '; fecha_caducidad = '2027-06-30' })
}
Assert-That ($r.Status -eq 201) "Entrada debe responder 201 (recibió $($r.Status): $($r.Raw))."
Assert-That ($r.Body.folio -eq 'ED-000001') "Folio debe ser ED-000001 (recibió $($r.Body.folio))."
Assert-That ($r.Body.user_id -eq $CajaUserId) "Responsable debe ser Caja ($CajaUserId), recibió $($r.Body.user_id)."
Assert-That ($r.Body.fecha_recepcion -eq (Get-Date).ToString('yyyy-MM-dd')) 'fecha_recepcion debe ser hoy.'
$mov = @($r.Body.movimientos)[0]
Assert-That ($mov.cantidad_piezas -eq 30) "3 cajas x 10 deben ser 30 piezas (recibió $($mov.cantidad_piezas))."
Assert-That ($mov.lote -eq 'LOTE-A1') "El lote debe normalizarse a mayúsculas (recibió $($mov.lote))."
Caso-Fin 'BI03' 'Entrada UOM -> piezas, folio y responsable' "folio ED-000001, 30 piezas, lote LOTE-A1, user_id=$CajaUserId."

# ===========================================================================
# BI4 — Acumulación por lote y valor de referencia
# ===========================================================================
Caso-Inicio
$r = Api 'POST' '/inventario/donativos/entradas' $TCaja @{
    donante_id = $DonanteId
    renglones = @(@{ medicamento_id = $MedParacetamol; unidad_captura = 'PIEZA'; cantidad = 5; lote = 'LOTE-A1'; fecha_caducidad = '2027-06-30' })
}
Assert-That ($r.Status -eq 201) "Segunda entrada debe responder 201 (recibió $($r.Status))."
Assert-That ($r.Body.folio -eq 'ED-000002') "Folio consecutivo ED-000002 (recibió $($r.Body.folio))."
$mov = @($r.Body.movimientos)[0]
Assert-That ($mov.existencia_lote_anterior -eq 30 -and $mov.existencia_lote_nueva -eq 35) "El lote debe pasar de 30 a 35 (recibió $($mov.existencia_lote_anterior) -> $($mov.existencia_lote_nueva))."
Assert-That ([decimal]$mov.valor_referencia -eq 17.75) "Valor de 5 piezas = 17.75 (recibió $($mov.valor_referencia))."
Caso-Fin 'BI04' 'Acumulación por lote y valor de referencia' 'LOTE-A1 30 -> 35; valor 17.75; ED-000002.'

# ===========================================================================
# BI5 — Entrada caducada / renglón inválido: todo o nada
# ===========================================================================
Caso-Inicio
$antes = [int](Sql 'SELECT COUNT(*) FROM inventario_operaciones;')
$r = Api 'POST' '/inventario/donativos/entradas' $TCaja @{
    donante_id = $DonanteId
    renglones = @(
        @{ medicamento_id = $MedAmoxicilina; unidad_captura = 'PIEZA'; cantidad = 4; lote = 'OK-B1'; fecha_caducidad = '2027-05-31' },
        @{ medicamento_id = $MedParacetamol; unidad_captura = 'PIEZA'; cantidad = 4; lote = 'VIEJO'; fecha_caducidad = '2020-01-01' }
    )
}
Assert-That ($r.Status -eq 422) "Renglón caducado debe responder 422 (recibió $($r.Status))."
$despues = [int](Sql 'SELECT COUNT(*) FROM inventario_operaciones;')
Assert-That ($antes -eq $despues) 'No debe registrarse ninguna operación.'
$lotes = [int](Sql "SELECT COUNT(*) FROM inventario_existencias WHERE lote IN ('OK-B1','VIEJO');")
Assert-That ($lotes -eq 0) 'No debe quedar ningún lote de la entrada rechazada.'
$r = Api 'POST' '/inventario/donativos/entradas' $TCaja @{
    donante_id = $DonanteId
    renglones = @(@{ medicamento_id = $MedAmoxicilina; unidad_captura = 'PIEZA'; cantidad = 5; lote = 'OK-B1'; fecha_caducidad = '2027-05-31' })
}
Assert-That ($r.Body.folio -eq 'ED-000003') "El fallo no debe consumir folio (recibió $($r.Body.folio))."
Caso-Fin 'BI05' 'Entrada todo o nada y sin consumir folio' "422, sin operaciones ni lotes; siguiente folio ED-000003."

# ===========================================================================
# BI6 — Existencias, lotes y kardex
# ===========================================================================
Caso-Inicio
$r = Api 'GET' '/inventario/existencias?buscar=PARACETAMOL%20500%20MG%20ACEPTACION' $TCaja
Assert-That ($r.Status -eq 200) "Existencias debe responder 200 (recibió $($r.Status))."
$fila = @($r.Body.data) | Where-Object { $_.medicamento_id -eq $MedParacetamol } | Select-Object -First 1
Assert-That ($fila.disponible_piezas -eq 35) "Disponible esperado 35 (recibió $($fila.disponible_piezas))."
Assert-That ($fila.unidades_completas -eq 3 -and $fila.piezas_sueltas -eq 5) "Desglose 3 cajas + 5 piezas (recibió $($fila.unidades_completas)+$($fila.piezas_sueltas))."
$r = Api 'GET' "/inventario/existencias/$MedParacetamol" $TCaja
$donado = @($r.Body.existencias) | Where-Object { $_.origen -eq 'DONADO' } | Select-Object -First 1
Assert-That ($donado.lotes.Count -eq 1 -and $donado.lotes[0].lote -eq 'LOTE-A1') 'Debe existir un solo lote LOTE-A1.'
$r = Api 'GET' "/inventario/movimientos?medicamento_id=$MedParacetamol&origen=DONADO" $TCaja
Assert-That ($r.Body.data.Count -eq 2) "Kardex debe tener 2 movimientos (recibió $($r.Body.data.Count))."
Caso-Fin 'BI06' 'Existencias, lotes y kardex' "35 piezas (3+5), lote LOTE-A1, 2 movimientos."

# ===========================================================================
# BI7 — Salida sin receta con FEFO
# ===========================================================================
Caso-Inicio
$r = Api 'POST' '/inventario/donativos/entradas' $TCaja @{
    donante_id = $DonanteId
    renglones = @(@{ medicamento_id = $MedParacetamol; unidad_captura = 'PIEZA'; cantidad = 10; lote = 'LOTE-B1'; fecha_caducidad = '2027-01-31' })
}
Assert-That ($r.Status -eq 201) 'Entrada del lote pronto debe responder 201.'
$r = Api 'POST' '/inventario/donativos/salidas' $TCaja @{
    paciente_id = $PacienteId
    observaciones = 'Salida de aceptación BI7'
    renglones = @(@{ medicamento_id = $MedParacetamol; cantidad = 12 })
}
Assert-That ($r.Status -eq 201) "Salida debe responder 201 (recibió $($r.Status): $($r.Raw))."
Assert-That ($r.Body.folio -eq 'SD-000001') "Folio SD-000001 (recibió $($r.Body.folio))."
$movs = @($r.Body.movimientos)
Assert-That ($movs.Count -eq 2) "Debe repartirse en 2 lotes (recibió $($movs.Count))."
$primero = $movs | Where-Object { $_.lote -eq 'LOTE-B1' } | Select-Object -First 1
$segundo = $movs | Where-Object { $_.lote -eq 'LOTE-A1' } | Select-Object -First 1
Assert-That ($primero.cantidad_piezas -eq -10) 'Debe tomar 10 del lote que caduca antes.'
Assert-That ($segundo.cantidad_piezas -eq -2) 'Debe tomar 2 del siguiente lote.'
$stock = [int](Sql "SELECT cantidad_piezas FROM inventario_existencias WHERE medicamento_id=$MedParacetamol AND lote='LOTE-A1';")
Assert-That ($stock -eq 33) "LOTE-A1 debe quedar en 33 (recibió $stock)."
Caso-Fin 'BI07' 'Salida sin receta, FEFO y folio' 'SD-000001; 10 del lote B1 + 2 del A1; A1 queda 33.'

# ===========================================================================
# BI8 — Salida con receta: controlado y equivalente
# ===========================================================================
Caso-Inicio
$r = Api 'POST' '/inventario/donativos/entradas' $TCaja @{
    donante_id = $DonanteId
    renglones = @(
        @{ medicamento_id = $MedClonazepam; unidad_captura = 'PIEZA'; cantidad = 30; lote = 'CLON-1'; fecha_caducidad = '2027-09-30' },
        @{ medicamento_id = $MedAmoxicilina; unidad_captura = 'PIEZA'; cantidad = 24; lote = 'AMOX-1'; fecha_caducidad = '2027-09-30' }
    )
}
Assert-That ($r.Status -eq 201) "Entrada de controlado y amoxicilina debe responder 201 (recibió $($r.Status))."
$r = Api 'POST' '/inventario/donativos/salidas' $TCaja @{
    receta_medica_id = $RecetaId
    renglones = @(@{ medicamento_id = $MedClonazepam; cantidad = 10 })
}
Assert-That ($r.Status -eq 422) "Controlado sin renglón de receta debe responder 422 (recibió $($r.Status))."
$r = Api 'POST' '/inventario/donativos/salidas' $TCaja @{
    receta_medica_id = $RecetaId
    renglones = @(@{ medicamento_id = $MedClonazepam; cantidad = 10; receta_item_id = [string]$MedClonazepam })
}
Assert-That ($r.Status -eq 201) "Controlado con receta debe responder 201 (recibió $($r.Status))."
Assert-That (@($r.Body.movimientos)[0].es_equivalente -eq $false) 'El controlado del catálogo no es equivalente.'
$r = Api 'POST' '/inventario/donativos/salidas' $TCaja @{
    receta_medica_id = $RecetaId
    renglones = @(@{ medicamento_id = $MedAmoxicilina; cantidad = 12; receta_item_id = 'f98f0e3c-6f4d-4400-8042-fe18023b9bd8' })
}
Assert-That ($r.Status -eq 201) "Equivalente de texto libre debe responder 201 (recibió $($r.Status))."
$mov = @($r.Body.movimientos)[0]
Assert-That ($mov.es_equivalente -eq $true) 'Debe marcarse como equivalente.'
Assert-That ($mov.receta_item_id -eq 'f98f0e3c-6f4d-4400-8042-fe18023b9bd8') "receta_item_id esperado (recibió $($mov.receta_item_id))."
Assert-That (@($r.Body.paciente_id)[0] -eq $PacienteId) 'El paciente debe salir de la receta.'
Caso-Fin 'BI08' 'Salida con receta: controlado y equivalente' 'Controlado sin renglón 422; con receta 201; equivalente texto libre marcado.'

# ===========================================================================
# BI9 — Existencia insuficiente
# ===========================================================================
Caso-Inicio
$antes = [int](Sql "SELECT cantidad_piezas FROM inventario_existencias WHERE medicamento_id=$MedParacetamol AND lote='LOTE-A1';")
$r = Api 'POST' '/inventario/donativos/salidas' $TCaja @{
    paciente_id = $PacienteId
    renglones = @(@{ medicamento_id = $MedParacetamol; cantidad = 999 })
}
Assert-That ($r.Status -eq 409) "Sin existencia debe responder 409 (recibió $($r.Status))."
Assert-That ($r.Body.solicitado_piezas -eq 999) 'La respuesta debe informar las piezas solicitadas.'
$despues = [int](Sql "SELECT cantidad_piezas FROM inventario_existencias WHERE medicamento_id=$MedParacetamol AND lote='LOTE-A1';")
Assert-That ($antes -eq $despues) 'El stock no debe cambiar.'
Caso-Fin 'BI09' 'Salida sin existencia suficiente' "409 con disponible=$($r.Body.disponible_piezas); stock intacto ($antes)."

# ===========================================================================
# BI10 — Cancelaciones y reversa
# ===========================================================================
Caso-Inicio
$r = Api 'POST' '/inventario/donativos/entradas' $TCaja @{
    donante_id = $DonanteId
    renglones = @(@{ medicamento_id = $MedSinPiezas; unidad_captura = 'PIEZA'; cantidad = 3; lote = 'CANCEL-1'; fecha_caducidad = '2027-12-31' })
}
Assert-That ($r.Status -eq 201) 'Entrada para cancelar debe responder 201.'
$opCancel = $r.Body.id
$r = Api 'POST' "/inventario/operaciones/$opCancel/cancelar" $TCaja @{ motivo = 'Intento de Caja' }
Assert-That ($r.Status -eq 403) "Caja no debe cancelar (recibió $($r.Status))."
$r = Api 'POST' "/inventario/operaciones/$opCancel/cancelar" $TAdmin @{ motivo = 'Cancelación de aceptación' }
Assert-That ($r.Status -eq 201) "Admon debe cancelar (recibió $($r.Status): $($r.Raw))."
Assert-That ($r.Body.folio -eq 'CA-000001') "Folio de cancelación CA-000001 (recibió $($r.Body.folio))."
Assert-That (@($r.Body.movimientos)[0].cantidad_piezas -eq -3) 'La reversa debe restar las piezas.'
$stock = [int](Sql "SELECT cantidad_piezas FROM inventario_existencias WHERE lote='CANCEL-1';")
Assert-That ($stock -eq 0) "El lote debe quedar en 0 (recibió $stock)."
$r = Api 'POST' "/inventario/operaciones/$opCancel/cancelar" $TAdmin @{ motivo = 'Otra vez' }
Assert-That ($r.Status -eq 422) "Cancelar dos veces debe responder 422 (recibió $($r.Status))."
# Cancelar una entrada cuyas piezas ya salieron debe rechazarse
$r = Api 'POST' '/inventario/donativos/salidas' $TCaja @{
    paciente_id = $PacienteId
    renglones = @(@{ medicamento_id = $MedAmoxicilina; cantidad = 4 })
}
Assert-That ($r.Status -eq 201) 'Salida previa a la cancelación debe responder 201.'
$salidaAmox = $r.Body.id
$r = Api 'POST' "/inventario/operaciones/$salidaAmox/cancelar" $TAdmin @{ motivo = 'Paciente no recogió' }
Assert-That ($r.Status -eq 201) "Cancelar una salida debe responder 201 (recibió $($r.Status))."
$stock = [int](Sql "SELECT SUM(cantidad_piezas) FROM inventario_existencias WHERE medicamento_id=$MedAmoxicilina;")
Assert-That ($stock -eq 17) "La salida cancelada debe devolver las piezas (stock $stock)."
Caso-Fin 'BI10' 'Cancelaciones: permisos, reversa e idempotencia' 'Caja 403; Admon CA-000001; segunda 422; salida cancelada devuelve piezas.'

# ===========================================================================
# BI11 — Donantes: catálogo y permisos
# ===========================================================================
Caso-Inicio
$r = Api 'POST' '/inventario/donantes' $TCaja @{ tipo = 'PERSONA'; nombre = 'DONANTE ACEPTACION TEMPORAL'; telefono = '8990000000' }
Assert-That ($r.Status -eq 201) "Caja debe crear donantes (recibió $($r.Status))."
$donTemp = $r.Body.id
$r = Api 'PUT' "/inventario/donantes/$donTemp" $TCaja @{ tipo = 'INSTITUCION'; nombre = 'DONANTE ACEPTACION TEMPORAL'; es_activo = $false }
Assert-That ($r.Status -eq 200 -and $r.Body.es_activo -eq $false) 'Caja debe poder actualizar el donante.'
$r = Api 'DELETE' "/inventario/donantes/$donTemp" $TCaja
Assert-That ($r.Status -eq 403) "Caja no debe eliminar donantes (recibió $($r.Status))."
$r = Api 'DELETE' "/inventario/donantes/$donTemp" $TAdmin
Assert-That ($r.Status -eq 200) "Admon debe eliminar donantes (recibió $($r.Status))."
$r = Api 'POST' '/inventario/donantes' $TCaja @{ tipo = 'OTRO'; nombre = 'X' }
Assert-That ($r.Status -eq 422) "Tipo inválido debe responder 422 (recibió $($r.Status))."
$r = Api 'GET' '/inventario/donantes?buscar=DONANTE%20ACEPTACION%20INVENTARIO' $TCaja
Assert-That ($r.Body.data.Count -ge 1 -and $r.Body.data[0].entradas_count -ge 1) 'El donante del fixture debe tener entradas contadas.'
Caso-Fin 'BI11' 'Donantes: CRUD y permisos' 'Caja crea/edita (201/200) pero no elimina (403); Admon elimina; tipo inválido 422.'

# ===========================================================================
# BI12 — Reporte mensual y zona horaria
# ===========================================================================
Caso-Inicio
$hoy = Get-Date
$anio = $hoy.Year; $mes = $hoy.Month
$r = Api 'GET' "/reports/donativos/mensual?anio=$anio&mes=$mes" $TAdmin
Assert-That ($r.Status -eq 200) "Reporte debe responder 200 (recibió $($r.Status))."
Assert-That ($r.Body.zona_horaria -eq 'America/Mexico_City') "Zona esperada America/Mexico_City (recibió $($r.Body.zona_horaria))."
Assert-That ($r.Body.totales.entradas_piezas -ge 77) "Debe sumar las entradas del mes (recibió $($r.Body.totales.entradas_piezas))."
Assert-That ($r.Body.donantes.Count -ge 1) 'Debe listar al donante con entradas aplicadas.'
$piezasAntes = [int]$r.Body.totales.entradas_piezas
# Mover una operación al día 1 a las 03:00 UTC (mes anterior en México) y verificar frontera
$primeraFecha = (Get-Date -Year $anio -Month $mes -Day 1).Date
$mesAnterior = $primeraFecha.AddMonths(-1)
$idOp = [int](Sql "SELECT id FROM inventario_operaciones WHERE tipo_operacion='ENTRADA_DONATIVO' AND estatus='APLICADA' ORDER BY id DESC LIMIT 1;")
$piezasOp = [int](Sql "SELECT SUM(cantidad_piezas) FROM inventario_movimientos WHERE operacion_id=$idOp;")
Sql-Multi "UPDATE inventario_operaciones SET created_at='$($primeraFecha.ToString('yyyy-MM-dd')) 03:00:00' WHERE id=$idOp;
UPDATE inventario_movimientos SET created_at='$($primeraFecha.ToString('yyyy-MM-dd')) 03:00:00' WHERE operacion_id=$idOp;"
$r = Api 'GET' "/reports/donativos/mensual?anio=$($mesAnterior.Year)&mes=$($mesAnterior.Month)" $TAdmin
Assert-That ($r.Status -eq 200) 'Reporte del mes anterior debe responder 200.'
$piezasMesAnterior = [int]$r.Body.totales.entradas_piezas
$r = Api 'GET' "/reports/donativos/mensual?anio=$anio&mes=$mes" $TAdmin
$piezasMesActual = [int]$r.Body.totales.entradas_piezas
Assert-That ($piezasMesAnterior -eq $piezasOp) "La operación de las 03:00 UTC del día 1 debe contar en el mes anterior (esperado $piezasOp, recibió $piezasMesAnterior)."
Assert-That ($piezasMesActual -eq ($piezasAntes - $piezasOp)) "Y no debe contar en el mes actual (esperado $($piezasAntes - $piezasOp), recibió $piezasMesActual)."
Caso-Fin 'BI12' 'Reporte mensual y frontera de zona horaria' "zona=America/Mexico_City; piezas mes anterior=$piezasMesAnterior, mes actual=$piezasMesActual."

# ===========================================================================
# BI13 — Consumibles: movimientos, stock y fecha local
# ===========================================================================
Caso-Inicio
$r = Api 'POST' "/consumibles/$([guid]::NewGuid())/movimientos" $TAdmin @{ tipo_movimiento = 'entrada'; cantidad = 1 }
Assert-That ($r.Status -eq 404) "Consumible inexistente debe responder 404 (recibió $($r.Status))."
$uuidGasas = (Sql "SELECT uuid FROM consumibles WHERE id=$ConGasas;")
$r = Api 'POST' "/consumibles/$uuidGasas/movimientos" $TAdmin @{ tipo_movimiento = 'salida'; cantidad = 999 }
Assert-That ($r.Status -eq 422) "Salida mayor al stock debe responder 422 (recibió $($r.Status))."
$r = Api 'POST' "/consumibles/$uuidGasas/movimientos" $TAdmin @{ tipo_movimiento = 'ajuste'; cantidad = 40; motivo = 'Ajuste de aceptación' }
Assert-That ($r.Status -eq 201 -and $r.Body.cantidad_nueva -eq 40) 'El ajuste debe fijar el stock en 40.'
Assert-That ($r.Body.user_id -eq $AdminUserId) 'El responsable debe ser el usuario autenticado.'
$fechaBd = Sql "SELECT DATE_FORMAT(created_at, '%Y-%m-%d %H:%i:%s') FROM movimientos_consumos WHERE id=$($r.Body.id);"
$delta = [math]::Abs(((Get-Date $fechaBd) - (Get-Date $r.Body.created_at)).TotalHours)
Assert-That ($delta -ge 5.5 -and $delta -le 6.5) "created_at debe serializarse en hora de México (BD=$fechaBd API=$($r.Body.created_at))."
$r = Api 'GET' '/movimientos-consumos?per_page=5' $TAdmin
Assert-That ($r.Status -eq 200 -and $r.Body.data.Count -ge 1) 'El listado global de movimientos debe responder 200.'
$r = Api 'GET' "/consumibles/$uuidGasas/movimientos" $TCaja
Assert-That ($r.Status -eq 200) 'Caja debe poder leer los movimientos del consumible.'
$r = Api 'POST' "/consumibles/$uuidGasas/movimientos" $TCaja @{ tipo_movimiento = 'entrada'; cantidad = 1 }
Assert-That ($r.Status -eq 403) "Caja no debe capturar movimientos de consumibles (recibió $($r.Status))."
Caso-Fin 'BI13' 'Consumibles: stock, responsable, fecha y permisos' "ajuste a 40 por admin $AdminUserId; fecha México verificada; Caja lectura 200 / escritura 403."

# ===========================================================================
# BI14 — Aplicar consumibles de la orden (una sola vez, con kit)
# ===========================================================================
Caso-Inicio
$gasasAntes = [int](Sql "SELECT stock_actual FROM consumibles WHERE id=$ConGasas;")
$jerAntes = [int](Sql "SELECT stock_actual FROM consumibles WHERE id=$ConJeringa;")
$r = Api 'PATCH' "/ordenes-clinicas/$OrdenId/consumibles/aplicar" $TEnf
Assert-That ($r.Status -eq 200) "Aplicar debe responder 200 (recibió $($r.Status): $($r.Raw))."
Assert-That ($r.Body.ya_aplicada -eq $false) 'La primera aplicación debe ser nueva (ya_aplicada=false).'
$gasasDespues = [int](Sql "SELECT stock_actual FROM consumibles WHERE id=$ConGasas;")
$jerDespues = [int](Sql "SELECT stock_actual FROM consumibles WHERE id=$ConJeringa;")
Assert-That (($gasasAntes - $gasasDespues) -eq 5) "Gasas: 2 sueltas + kit 1x3 = 5 (recibió $($gasasAntes - $gasasDespues))."
Assert-That (($jerAntes - $jerDespues) -eq 1) "Jeringas: kit 1x1 = 1 (recibió $($jerAntes - $jerDespues))."
$r = Api 'PATCH' "/ordenes-clinicas/$OrdenId/consumibles/aplicar" $TEnf
Assert-That ($r.Status -eq 200 -and $r.Body.ya_aplicada -eq $true) 'La segunda aplicación debe reportar ya_aplicada=true.'
$gasasFinal = [int](Sql "SELECT stock_actual FROM consumibles WHERE id=$ConGasas;")
Assert-That ($gasasFinal -eq $gasasDespues) 'La segunda llamada no debe descontar de nuevo.'
$movsOrden = [int](Sql "SELECT COUNT(*) FROM movimientos_consumos WHERE referencia_tipo='orden_clinica' AND referencia_id=$OrdenId;")
Assert-That ($movsOrden -eq 2) "Deben existir 2 movimientos de la orden (recibió $movsOrden)."
Caso-Fin 'BI14' 'Aplicar consumibles de la orden: kit, idempotencia' "Gasas -5, jeringas -1, segunda llamada ya_aplicada=true, 2 movimientos."

# ===========================================================================
# BI15 — Aplicar consumibles: todo o nada
# ===========================================================================
Caso-Inicio
$nuevaOrden = [int](Sql @"
INSERT INTO ordenes_clinicas (uuid, paciente_id, consulta_id, folio_orden, estado, servicios_solicitados, doctor_id, fecha_orden, observaciones, user_id, created_at, updated_at)
VALUES (UUID(), $PacienteId, $ConsultaId, 900002, 'pendiente', JSON_ARRAY(), $((Sql "SELECT doctor_id FROM ordenes_clinicas WHERE id=$OrdenId;")), CURDATE(), 'ORDEN ACEPTACION FALLA STOCK', $AdminUserId, NOW(), NOW());
SELECT LAST_INSERT_ID();
"@)
Sql-Multi "INSERT INTO ordenes_clinicas_consumos (orden_clinica_id, consumible_id, kit_id, cantidad, user_id, created_at, updated_at)
VALUES ($nuevaOrden, $ConGasas, NULL, 500, $AdminUserId, NOW(), NOW());"
$antes = [int](Sql "SELECT stock_actual FROM consumibles WHERE id=$ConGasas;")
$r = Api 'PATCH' "/ordenes-clinicas/$nuevaOrden/consumibles/aplicar" $TEnf
Assert-That ($r.Status -eq 422) "Sin stock suficiente debe responder 422 (recibió $($r.Status))."
$despues = [int](Sql "SELECT stock_actual FROM consumibles WHERE id=$ConGasas;")
Assert-That ($antes -eq $despues) 'No debe descontarse nada.'
$movs = [int](Sql "SELECT COUNT(*) FROM movimientos_consumos WHERE referencia_tipo='orden_clinica' AND referencia_id=$nuevaOrden;")
Assert-That ($movs -eq 0) 'No debe haber movimientos de la orden fallida.'
Sql-Multi "DELETE FROM ordenes_clinicas_consumos WHERE orden_clinica_id=$nuevaOrden; DELETE FROM ordenes_clinicas WHERE id=$nuevaOrden;"
Caso-Fin 'BI15' 'Aplicar consumibles: todo o nada' 'Orden con 500 gasas -> 422, stock intacto, 0 movimientos.'

# ===========================================================================
# BI16 — Concurrencia: dos salidas de donativo
# ===========================================================================
Caso-Inicio
$r = Api 'POST' '/inventario/donativos/entradas' $TCaja @{
    donante_id = $DonanteId
    renglones = @(@{ medicamento_id = $MedSinPiezas; unidad_captura = 'PIEZA'; cantidad = 10; lote = 'CONC-1'; fecha_caducidad = '2027-12-31' })
}
Assert-That ($r.Status -eq 201) 'Entrada para concurrencia debe responder 201.'
$cuerpo = @{ paciente_id = $PacienteId; renglones = @(@{ medicamento_id = $MedSinPiezas; cantidad = 6 }) } | ConvertTo-Json -Depth 5 -Compress
$inicio = [DateTime]::UtcNow.AddSeconds(4)
$jobs = 1..2 | ForEach-Object {
    Start-Job -ScriptBlock {
        param($api, $token, $body, $inicio)
        while ([DateTime]::UtcNow -lt $inicio) { Start-Sleep -Milliseconds 25 }
        $f = [System.IO.Path]::GetTempFileName()
        [System.IO.File]::WriteAllText($f, $body, (New-Object System.Text.UTF8Encoding($false)))
        $out = & curl.exe -s -o NUL -w '%{http_code}' -X POST "$api/inventario/donativos/salidas" -H 'Accept: application/json' -H "Authorization: Basic $token" -H 'Content-Type: application/json' --data-binary "@$f"
        Remove-Item $f -ErrorAction SilentlyContinue
        return $out
    } -ArgumentList $ApiBase, $TCaja, $cuerpo, $inicio
}
$jobs | Wait-Job | Out-Null
$estados = @($jobs | Receive-Job | ForEach-Object { [int]($_ | Out-String).Trim() })
$jobs | Remove-Job
$ok = @($estados | Where-Object { $_ -eq 201 })
$conflicto = @($estados | Where-Object { $_ -eq 409 })
Assert-That ($ok.Count -eq 1 -and $conflicto.Count -eq 1) "Debe haber un 201 y un 409 (recibió $($estados -join ','))."
$stock = [int](Sql "SELECT cantidad_piezas FROM inventario_existencias WHERE lote='CONC-1';")
Assert-That ($stock -eq 4) "Deben quedar 4 piezas (recibió $stock)."
Assert-That ($stock -ge 0) 'El stock nunca debe quedar negativo.'
Caso-Fin 'BI16' 'Concurrencia: dos salidas del mismo lote' "Estados $($estados -join '/'); stock final $stock (sin sobreventa)."

# ===========================================================================
# BI17 — Concurrencia: dos salidas de consumible
# ===========================================================================
Caso-Inicio
$uuidAlcohol = (Sql "SELECT uuid FROM consumibles WHERE id=$ConAlcohol;")
$r = Api 'POST' "/consumibles/$uuidAlcohol/movimientos" $TAdmin @{ tipo_movimiento = 'ajuste'; cantidad = 10 }
Assert-That ($r.Status -eq 201) 'Ajuste inicial del alcohol debe responder 201.'
$cuerpo = @{ tipo_movimiento = 'salida'; cantidad = 7; motivo = 'Concurrencia de aceptación' } | ConvertTo-Json -Compress
$inicio = [DateTime]::UtcNow.AddSeconds(4)
$jobs = 1..2 | ForEach-Object {
    Start-Job -ScriptBlock {
        param($api, $token, $uuid, $body, $inicio)
        while ([DateTime]::UtcNow -lt $inicio) { Start-Sleep -Milliseconds 25 }
        $f = [System.IO.Path]::GetTempFileName()
        [System.IO.File]::WriteAllText($f, $body, (New-Object System.Text.UTF8Encoding($false)))
        $out = & curl.exe -s -o NUL -w '%{http_code}' -X POST "$api/consumibles/$uuid/movimientos" -H 'Accept: application/json' -H "Authorization: Basic $token" -H 'Content-Type: application/json' --data-binary "@$f"
        Remove-Item $f -ErrorAction SilentlyContinue
        return $out
    } -ArgumentList $ApiBase, $TAdmin, $uuidAlcohol, $cuerpo, $inicio
}
$jobs | Wait-Job | Out-Null
$estados = @($jobs | Receive-Job | ForEach-Object { [int]($_ | Out-String).Trim() })
$jobs | Remove-Job
$ok = @($estados | Where-Object { $_ -eq 201 })
$rechazo = @($estados | Where-Object { $_ -eq 422 })
Assert-That ($ok.Count -eq 1 -and $rechazo.Count -eq 1) "Debe haber un 201 y un 422 (recibió $($estados -join ','))."
$stock = [int](Sql "SELECT stock_actual FROM consumibles WHERE id=$ConAlcohol;")
Assert-That ($stock -eq 3) "Deben quedar 3 (recibió $stock)."
Caso-Fin 'BI17' 'Concurrencia: dos salidas del mismo consumible' "Estados $($estados -join '/'); stock final $stock."

# ===========================================================================
# BI18 — Concurrencia: aplicar la orden dos veces a la vez
# ===========================================================================
Caso-Inicio
$nuevaOrden = [int](Sql @"
INSERT INTO ordenes_clinicas (uuid, paciente_id, consulta_id, folio_orden, estado, servicios_solicitados, doctor_id, fecha_orden, observaciones, user_id, created_at, updated_at)
VALUES (UUID(), $PacienteId, $ConsultaId, 900003, 'pendiente', JSON_ARRAY(), $((Sql "SELECT doctor_id FROM ordenes_clinicas WHERE id=$OrdenId;")), CURDATE(), 'ORDEN ACEPTACION CONCURRENCIA', $AdminUserId, NOW(), NOW());
SELECT LAST_INSERT_ID();
"@)
Sql-Multi "INSERT INTO ordenes_clinicas_consumos (orden_clinica_id, consumible_id, kit_id, cantidad, user_id, created_at, updated_at)
VALUES ($nuevaOrden, $ConGasas, NULL, 5, $AdminUserId, NOW(), NOW());"
$antes = [int](Sql "SELECT stock_actual FROM consumibles WHERE id=$ConGasas;")
$inicio = [DateTime]::UtcNow.AddSeconds(4)
$jobs = 1..2 | ForEach-Object {
    Start-Job -ScriptBlock {
        param($api, $token, $orden, $inicio)
        while ([DateTime]::UtcNow -lt $inicio) { Start-Sleep -Milliseconds 25 }
        $f = [System.IO.Path]::GetTempFileName()
        $out = & curl.exe -s -o $f -w '%{http_code}' -X PATCH "$api/ordenes-clinicas/$orden/consumibles/aplicar" -H 'Accept: application/json' -H "Authorization: Basic $token"
        $body = if (Test-Path $f) { [System.IO.File]::ReadAllText($f) } else { '' }
        Remove-Item $f -ErrorAction SilentlyContinue
        return "$out|$body"
    } -ArgumentList $ApiBase, $TEnf, $nuevaOrden, $inicio
}
$jobs | Wait-Job | Out-Null
$respuestas = @($jobs | Receive-Job | ForEach-Object { ($_ | Out-String).Trim() })
$jobs | Remove-Job
$nuevas = @($respuestas | Where-Object { $_ -match '\\"ya_aplicada\\":false' -or $_ -match '"ya_aplicada":false' })
$yaAplicadas = @($respuestas | Where-Object { $_ -match '"ya_aplicada":true' })
$despues = [int](Sql "SELECT stock_actual FROM consumibles WHERE id=$ConGasas;")
$movs = [int](Sql "SELECT COUNT(*) FROM movimientos_consumos WHERE referencia_tipo='orden_clinica' AND referencia_id=$nuevaOrden;")
Assert-That ($respuestas.Count -eq 2) 'Deben llegar dos respuestas.'
Assert-That ($nuevas.Count -eq 1 -and $yaAplicadas.Count -eq 1) "Una respuesta nueva y una ya_aplicada (recibió: $($respuestas -join ' / '))."
Assert-That (($antes - $despues) -eq 5) "Solo debe descontarse una vez (antes $antes, después $despues)."
Assert-That ($movs -eq 1) "Debe haber 1 movimiento (recibió $movs)."
Sql-Multi "DELETE FROM ordenes_clinicas_consumos WHERE orden_clinica_id=$nuevaOrden; DELETE FROM ordenes_clinicas WHERE id=$nuevaOrden;"
Caso-Fin 'BI18' 'Concurrencia: aplicar consumibles de la orden' "Una aplicación nueva, una ya_aplicada; descuento único de 5; 1 movimiento."

# ===========================================================================
# BI19 — Migración conserva el historial de movimientos_consumos
# ===========================================================================
Caso-Inicio
$migDb = 'crclinik_acceptance_mig_test'
Sql-Multi "DROP DATABASE IF EXISTS $migDb; CREATE DATABASE $migDb; GRANT ALL ON $migDb.* TO 'crclinik'@'%';"
$migracion = '2026_03_15_000000_create_movimientos_consumos_table'
& docker compose -p $Project exec -T -e "DB_DATABASE=$migDb" app php artisan migrate --force 2>&1 | Out-Null
$codigo = $LASTEXITCODE
Assert-That ($codigo -eq 0) 'Las migraciones base deben correr en la base de prueba.'
$esquemaViejo = @'
DROP TABLE IF EXISTS movimientos_consumos;
CREATE TABLE movimientos_consumos (
  id bigint unsigned NOT NULL AUTO_INCREMENT PRIMARY KEY,
  consumible_id bigint unsigned NOT NULL,
  tipo_movimiento enum('entrada','salida','ajuste','devolucion','consumo') NOT NULL DEFAULT 'consumo',
  cantidad int NOT NULL DEFAULT 0,
  cantidad_anterior int NOT NULL DEFAULT 0,
  cantidad_nueva int NOT NULL DEFAULT 0,
  referencia_id bigint unsigned NULL,
  referencia_tipo varchar(255) NULL,
  costo_unitario double NOT NULL DEFAULT 0,
  precio_unitario double NOT NULL DEFAULT 0,
  motivo varchar(255) NULL,
  user_id bigint unsigned NOT NULL,
  created_at timestamp NULL, updated_at timestamp NULL, deleted_at timestamp NULL
);
INSERT INTO movimientos_consumos (consumible_id, tipo_movimiento, cantidad, cantidad_anterior, cantidad_nueva, user_id, motivo, created_at, updated_at)
VALUES (1,'entrada',5,0,5,1,'fila previa a la migración',NOW(),NOW());
DELETE FROM migrations WHERE migration = '2026_03_15_000000_create_movimientos_consumos_table';
'@
Sql-Multi $esquemaViejo $migDb
& docker compose -p $Project exec -T -e "DB_DATABASE=$migDb" app php artisan migrate --force --path=database/migrations/2026_03_15_000000_create_movimientos_consumos_table.php 2>&1 | Out-Null
$filas = [int](Sql 'SELECT COUNT(*) FROM movimientos_consumos;' $migDb)
Assert-That ($filas -eq 1) "El registro previo debe conservarse (quedan $filas)."
$tipo = Sql "SELECT COLUMN_TYPE FROM information_schema.COLUMNS WHERE TABLE_SCHEMA='$migDb' AND TABLE_NAME='movimientos_consumos' AND COLUMN_NAME='tipo_movimiento';"
Assert-That ($tipo -match 'devolucion') 'La migración no debe recrear la tabla si tiene registros.'
Sql-Multi "DROP TABLE movimientos_consumos; DELETE FROM migrations WHERE migration='$migracion';" $migDb
& docker compose -p $Project exec -T -e "DB_DATABASE=$migDb" app php artisan migrate --force --path=database/migrations/2026_03_15_000000_create_movimientos_consumos_table.php 2>&1 | Out-Null
$tipoNuevo = Sql "SELECT COLUMN_TYPE FROM information_schema.COLUMNS WHERE TABLE_SCHEMA='$migDb' AND TABLE_NAME='movimientos_consumos' AND COLUMN_NAME='tipo_movimiento';"
Assert-That ($tipoNuevo -notmatch 'devolucion') 'La tabla vacía debe recrearse con el esquema nuevo.'
Sql-Multi "DROP DATABASE IF EXISTS $migDb;"
Caso-Fin 'BI19' 'Migración sobre historial existente' 'Con 1 fila: se conserva (enum anterior). Vacía: se recrea (entrada/salida/ajuste).'

# ===========================================================================
# BI20 — Folios únicos y consecutivos
# ===========================================================================
Caso-Inicio
$duplicados = [int](Sql 'SELECT COUNT(*) FROM (SELECT folio FROM inventario_operaciones GROUP BY folio HAVING COUNT(*) > 1) d;')
Assert-That ($duplicados -eq 0) "No debe haber folios duplicados (recibió $duplicados)."
$formatos = Sql "SELECT SUM(folio REGEXP '^(ED|SD|CA)-[0-9]{6}$'), COUNT(*) FROM inventario_operaciones;"
$partes = $formatos -split "`t"
Assert-That ($partes[0] -eq $partes[1]) "Todos los folios deben tener formato ED/SD/CA-000000 (recibió $($partes[0]) de $($partes[1]))."
$movSinResponsable = [int](Sql 'SELECT COUNT(*) FROM inventario_movimientos WHERE user_id IS NULL OR user_id = 0;')
Assert-That ($movSinResponsable -eq 0) 'Todos los movimientos deben tener responsable.'
Caso-Fin 'BI20' 'Folios únicos y responsables' "0 duplicados; $($partes[1]) folios con formato válido; 0 movimientos sin user_id."

# ===========================================================================
# Resumen
# ===========================================================================
$total = $script:Resultados.Count
$pass = @($script:Resultados | Where-Object { $_.Estado -eq 'PASS' }).Count
$fail = @($script:Resultados | Where-Object { $_.Estado -eq 'FAIL' }).Count
Log ''
Log "== Resultado: $pass PASS, $fail FAIL de $total casos =="
if ($script:EsperasRateLimit -gt 0) { Log "   (rate limit esperado $($script:EsperasRateLimit) vez/veces)" }
Log "Evidencia: $LogFile"
if ($fail -gt 0) { exit 1 } else { exit 0 }
