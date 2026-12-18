#requires -Version 5.1
<#
.SYNOPSIS
    Pruebas de aceptacion del Feedback Test 01 de inventario:
    presentacion/costo de referencia, codigos de barras y manuales.

.DESCRIPTION
    Backend (BT01-BT05): ejecuta la API real del stack Docker con curl.exe
    sobre una base desechable y comprueba permisos, validaciones, unicidad,
    captura de presentacion, entradas/salidas, busqueda por codigo y manuales.

    Frontend (FT01-FT06): prepara datos sinteticos y ejecuta
    frontend-barras-test01.js en Chrome headless (CDP): captura de datos desde
    Existencias/Entrada, escaneo en Entrada/Salida (con y sin receta),
    asociacion de codigo desconocido, catalogo de codigos de barras, menu de
    Manuales y cache-busting ?v= de scripts.

    Requiere el stack levantado y migrado, por ejemplo:

        $env:CLINIK_HTTP_PORT='8090'
        docker compose -p crclinik-acc up --build -d
        docker compose -p crclinik-acc exec app php artisan migrate --force
        docker compose -p crclinik-acc exec app php artisan db:seed --force
        powershell -ExecutionPolicy Bypass -File agent/tests/inventario/aceptacion-test01.ps1

    No usar contra produccion. Solo base local/de pruebas.

.EXAMPLE
    powershell -ExecutionPolicy Bypass -File agent/tests/inventario/aceptacion-test01.ps1 -SkipFrontend
#>
[CmdletBinding()]
param(
    [string]$ApiBase = 'http://localhost:8090/bkend/public/api',
    [string]$FrontBase = 'http://localhost:8090',
    [string]$Project = 'crclinik-acc',
    [string]$DbName = 'crclinik',
    [string]$DbRootPassword = 'clinik_root_local_only',
    [string]$Password = 'Passw0rd!',
    [string]$Node = 'node',
    [switch]$SkipFrontend,
    [switch]$SkipReset
)

$ErrorActionPreference = 'Continue'
try { [Console]::OutputEncoding = [System.Text.Encoding]::UTF8 } catch { }

$Root = (Resolve-Path (Join-Path $PSScriptRoot '..\..\..')).Path
$Fixtures = Join-Path $Root 'agent\tests\fixtures\inventario-aceptacion-seed.sql'
$FrontendScript = Join-Path $PSScriptRoot 'frontend-barras-test01.js'
$LogDir = Join-Path $env:TEMP 'inventario-test01'
New-Item -ItemType Directory -Force -Path $LogDir | Out-Null
$LogFile = Join-Path $LogDir ('aceptacion-test01-' + (Get-Date -Format 'yyyyMMdd-HHmmss') + '.log')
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

function Write-Paso($texto) { Write-Host "`n=== $texto ===" -ForegroundColor Cyan }
function Write-Ok($texto) { Write-Host "  OK    $texto" -ForegroundColor Green }
function Write-Fallo($texto) { Write-Host "  FALLO $texto" -ForegroundColor Red }

function Sql {
    param([string]$Consulta, [string]$Base = $DbName)
    $salida = & docker compose -p $Project exec -T -e "MYSQL_PWD=$DbRootPassword" db mysql -uroot -N -B $Base -e $Consulta 2>&1
    if ($LASTEXITCODE -ne 0) { throw "MySQL fallo: $salida" }
    return (($salida | Out-String).Trim())
}

function Sql-Multi {
    param([string]$Consulta, [string]$Base = $DbName)
    $salida = & docker compose -p $Project exec -T -e "MYSQL_PWD=$DbRootPassword" db mysql -uroot -B $Base -e $Consulta 2>&1
    if ($LASTEXITCODE -ne 0) { throw "MySQL fallo: $salida" }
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
        Log '         (limite de 60 req/min alcanzado, esperando 65 s...)'
        Start-Sleep -Seconds 65
        return Api -Metodo $Metodo -Ruta $Ruta -Token $Token -Cuerpo $Cuerpo -Intento ($Intento + 1)
    }

    $json = $null
    if ($textoRespuesta) { try { $json = $textoRespuesta | ConvertFrom-Json } catch { } }
    return [pscustomobject]@{ Status = $estado; Body = $json; Raw = $textoRespuesta }
}

function Http-Get {
    param([string]$Url)
    try {
        $r = Invoke-WebRequest -Uri $Url -UseBasicParsing -TimeoutSec 30
        return [pscustomobject]@{ Status = [int]$r.StatusCode; Content = $r.Content; Error = '' }
    } catch {
        $status = 0
        if ($_.Exception.Response) { try { $status = [int]$_.Exception.Response.StatusCode } catch { } }
        return [pscustomobject]@{ Status = $status; Content = ''; Error = $_.Exception.Message }
    }
}

function Login($email) {
    $r = Api 'POST' '/login' '' @{ email = $email; password = $Password }
    if ($r.Status -ne 200) { throw "Login de $email fallo: $($r.Status) $($r.Raw)" }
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
    Add-Content -Path $LogFile -Value "$Id`t$estado`t$Nombre`t$Evidencia" -Encoding UTF8
    if (-not $ok) {
        foreach ($f in $script:FallasCaso) {
            Write-Host "         -> $f" -ForegroundColor Red
            Add-Content -Path $LogFile -Value "    FALLA: $f" -Encoding UTF8
        }
    } elseif ($Evidencia) {
        Write-Host "         $Evidencia" -ForegroundColor DarkGray
    }
}

# ---------- Espera del stack ----------
Log '== Aceptacion Feedback Test 01 (barras, presentacion, manuales) =='
Log "API: $ApiBase"
Log "Frontend: $FrontBase"
$listo = $false
for ($i = 0; $i -lt 30; $i++) {
    $r = Api 'GET' '/inventario/existencias'
    if ($r.Status -eq 401 -or $r.Status -eq 200) { $listo = $true; break }
    Start-Sleep -Seconds 3
}
if (-not $listo) { throw "La API no responde en $ApiBase. Levanta el stack con docker compose." }
Log 'API en linea.'

$web = Http-Get "$FrontBase/login.php"
if ($web.Status -ne 200) { throw "El frontend no responde en $FrontBase/login.php ($($web.Status))." }
Log 'Frontend en linea.'

# ---------- Fixture ----------
Log 'Cargando fixture de inventario...'
& docker compose -p $Project cp $Fixtures db:/tmp/inventario-aceptacion-seed.sql 2>$null | Out-Null
if ($LASTEXITCODE -ne 0) { throw 'No se pudo copiar el fixture al contenedor de MySQL.' }
$salidaFixture = & docker compose -p $Project exec -T -e "MYSQL_PWD=$DbRootPassword" db sh -c 'mysql -uroot --default-character-set=utf8mb4 -N -B crclinik < /tmp/inventario-aceptacion-seed.sql' 2>&1
if ($LASTEXITCODE -ne 0) { throw "El fixture fallo: $salidaFixture" }
$fila = (($salidaFixture | Out-String).Trim() -split "`r?`n") | Where-Object { $_ -match "`t" } | Select-Object -Last 1
$ids = $fila -split "`t"
if ($ids.Count -lt 15) { throw "Salida inesperada del fixture: $fila" }
$CajaUserId = [int]$ids[0]; $AdminUserId = [int]$ids[1]; $DonanteId = [int]$ids[2]
$MedParacetamol = [int]$ids[3]; $MedAmoxicilina = [int]$ids[4]; $MedClonazepam = [int]$ids[5]; $MedSinPiezas = [int]$ids[6]
$ConGasas = [int]$ids[7]; $ConJeringa = [int]$ids[8]; $ConAlcohol = [int]$ids[9]
$KitId = [int]$ids[10]; $PacienteId = [int]$ids[11]; $ConsultaId = [int]$ids[12]; $RecetaId = [int]$ids[13]; $OrdenId = [int]$ids[14]
Log "IDs: caja=$CajaUserId admin=$AdminUserId donante=$DonanteId paracetamol=$MedParacetamol amoxicilina=$MedAmoxicilina sinPiezas=$MedSinPiezas paciente=$PacienteId receta=$RecetaId"

$resetSql = @"
DELETE FROM medicamento_codigos_barras;
DELETE FROM inventario_movimientos WHERE movimiento_cancelado_id IS NOT NULL;
DELETE FROM inventario_movimientos;
DELETE FROM inventario_existencias;
DELETE FROM inventario_operaciones WHERE operacion_cancelada_id IS NOT NULL;
DELETE FROM inventario_operaciones;
UPDATE configuracion_sistema SET valor='1' WHERE variable IN
  ('folio_inventario_entrada_donativo','folio_inventario_salida_donativo','folio_inventario_cancelacion');
UPDATE medicamentos SET piezas_por_unidad=10, costo_referencia=35.50, controlado=0 WHERE id=$MedParacetamol;
UPDATE medicamentos SET piezas_por_unidad=12, costo_referencia=NULL, controlado=0 WHERE id=$MedAmoxicilina;
UPDATE medicamentos SET piezas_por_unidad=30, costo_referencia=210.00, controlado=1 WHERE id=$MedClonazepam;
UPDATE medicamentos SET piezas_por_unidad=NULL, costo_referencia=NULL, controlado=0 WHERE id=$MedSinPiezas;
"@
if (-not $SkipReset) {
    Log 'Limpiando estado del modulo...'
    Sql-Multi $resetSql
}

# ---------- Tokens ----------
$TCaja = Login 'caja@example.com'
$TAdmin = Login 'admin@example.com'
$TEnf = Login 'enfermera@example.com'
$TDoctor = Login 'doctor@example.com'
Log 'Sesiones iniciadas (Caja, Admon, Enfermera, Doctor).'

# ===========================================================================
# BT01 - Autenticacion y permisos de codigos/presentacion
# ===========================================================================
Caso-Inicio
$r = Api 'GET' '/inventario/codigos/7501234567890'
Assert-That ($r.Status -eq 401) "Sin token debe responder 401 (recibio $($r.Status))."

$r = Api 'POST' "/inventario/medicamentos/$MedParacetamol/codigos" $TEnf @{ codigo = '7500000000101' }
Assert-That ($r.Status -eq 403) "Enfermera no debe asociar codigos (recibio $($r.Status))."
$r = Api 'POST' "/inventario/medicamentos/$MedParacetamol/codigos" $TDoctor @{ codigo = '7500000000101' }
Assert-That ($r.Status -eq 403) "Doctor no debe asociar codigos (recibio $($r.Status))."
$r = Api 'POST' "/inventario/medicamentos/$MedParacetamol/codigos" $TCaja @{ codigo = '7500000000099' }
Assert-That ($r.Status -eq 201) "Caja debe asociar codigos (recibio $($r.Status): $($r.Raw))."
$codigoTempId = if ($r.Body) { $r.Body.id } else { 0 }
$r = Api 'DELETE' "/inventario/codigos/$codigoTempId" $TCaja
Assert-That ($r.Status -eq 403) "Caja no debe eliminar codigos (recibio $($r.Status))."
$r = Api 'GET' '/inventario/codigos/7500000000099' $TCaja
Assert-That ($r.Status -eq 200 -and $r.Body.id -eq $MedParacetamol) "Caja debe consultar el codigo por GET (recibio $($r.Status))."
$r = Api 'DELETE' "/inventario/codigos/$codigoTempId" $TAdmin
Assert-That ($r.Status -eq 200) "Admon debe eliminar codigos (recibio $($r.Status))."
$r = Api 'GET' '/inventario/codigos/7500000000099' $TCaja
Assert-That ($r.Status -eq 404) "Codigo eliminado debe responder 404 (recibio $($r.Status))."
$r = Api 'PATCH' "/inventario/medicamentos/$MedSinPiezas/presentacion" $TEnf @{ piezas_por_unidad = 5 }
Assert-That ($r.Status -eq 403) "Enfermera no debe capturar presentacion (recibio $($r.Status))."
$r = Api 'PATCH' "/inventario/medicamentos/$MedSinPiezas/presentacion" $TDoctor @{ piezas_por_unidad = 5 }
Assert-That ($r.Status -eq 403) "Doctor no debe capturar presentacion (recibio $($r.Status))."
Caso-Fin 'BT01' 'Permisos de codigos de barras y presentacion' "401 sin token; 403 Doctor/Enfermera; Caja asocia (201) pero no borra (403); Admon borra (200/404)."

# ===========================================================================
# BT02 - Codigos de barras: catalogo, busqueda y unicidad
# ===========================================================================
Caso-Inicio
$r = Api 'POST' "/inventario/medicamentos/$MedParacetamol/codigos" $TCaja @{ codigo = " 7501234567890`n" }
Assert-That ($r.Status -eq 201) "Codigo nuevo debe responder 201 (recibio $($r.Status): $($r.Raw))."
Assert-That ($r.Body.codigo -eq '7501234567890') "El codigo debe recortarse (recibio '$($r.Body.codigo)')."
Assert-That ($r.Body.user_id -eq $CajaUserId) "Debe guardar quien lo asocio ($CajaUserId, recibio $($r.Body.user_id))."
$r2 = Api 'POST' "/inventario/medicamentos/$MedParacetamol/codigos" $TCaja @{ codigo = '7509876543210' }
Assert-That ($r2.Status -eq 201) "Segundo codigo del mismo medicamento debe responder 201 (recibio $($r2.Status))."
$r3 = Api 'POST' "/inventario/medicamentos/$MedParacetamol/codigos" $TCaja @{ codigo = '7501234567890' }
Assert-That ($r3.Status -eq 200) "Repetir el mismo codigo debe responder 200 sin duplicar (recibio $($r3.Status))."
$cuenta = [int](Sql "SELECT COUNT(*) FROM medicamento_codigos_barras WHERE medicamento_id=$MedParacetamol;")
Assert-That ($cuenta -eq 2) "Deben quedar 2 codigos del paracetamol (quedan $cuenta)."

$r = Api 'POST' "/inventario/medicamentos/$MedAmoxicilina/codigos" $TCaja @{ codigo = '7501234567890' }
Assert-That ($r.Status -eq 409) "Codigo de otro medicamento debe responder 409 (recibio $($r.Status))."
Assert-That ($r.Body.medicamento_id -eq $MedParacetamol) "409 debe informar el medicamento dueno (recibio $($r.Body.medicamento_id))."
$r = Api 'POST' "/inventario/medicamentos/$MedAmoxicilina/codigos" $TCaja @{ codigo = '75 01' }
Assert-That ($r.Status -eq 422) "Codigo con espacios debe responder 422 (recibio $($r.Status))."
$r = Api 'POST' "/inventario/medicamentos/$MedAmoxicilina/codigos" $TCaja @{ codigo = '123' }
Assert-That ($r.Status -eq 422) "Codigo demasiado corto debe responder 422 (recibio $($r.Status))."

$r = Api 'GET' '/inventario/codigos/7509876543210' $TEnf
Assert-That ($r.Status -eq 200 -and $r.Body.id -eq $MedParacetamol) "Enfermera debe resolver el codigo al medicamento (recibio $($r.Status))."
Assert-That (@($r.Body.codigos_barras).Count -eq 2) "El medicamento debe devolver sus 2 codigos (recibio $(@($r.Body.codigos_barras).Count))."
$r = Api 'GET' '/inventario/codigos/0000000000000' $TCaja
Assert-That ($r.Status -eq 404) "Codigo no registrado debe responder 404 (recibio $($r.Status))."
$r = Api 'GET' "/inventario/medicamentos/$MedParacetamol/codigos" $TCaja
Assert-That ($r.Status -eq 200 -and @($r.Body).Count -eq 2) "Listado de codigos del medicamento debe tener 2 (recibio $($r.Status) / $(@($r.Body).Count))."

$r = Api 'GET' '/medicamentos/buscar?query=7509876543210' $TCaja
Assert-That ($r.Status -eq 200 -and @($r.Body | Where-Object { $_.id -eq $MedParacetamol }).Count -eq 1) "Buscar medicamentos debe encontrar por codigo exacto."
$r = Api 'GET' '/medicamentos?nombre=7509876543210' $TAdmin
Assert-That ($r.Status -eq 200 -and $r.Body.data[0].id -eq $MedParacetamol) "Listado de medicamentos debe filtrar por codigo exacto (recibio $($r.Status))."
$r = Api 'GET' "/medicamentos/$MedParacetamol" $TAdmin
Assert-That ($r.Status -eq 200 -and @($r.Body.codigos_barras).Count -eq 2) "Detalle del medicamento debe incluir codigos_barras."

$indiceUnico = [int](Sql "SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA='$DbName' AND TABLE_NAME='medicamento_codigos_barras' AND NON_UNIQUE=0 AND COLUMN_NAME='codigo';")
Assert-That ($indiceUnico -ge 1) 'La columna codigo debe tener indice unico.'
$duplicadosCod = [int](Sql 'SELECT COUNT(*) FROM (SELECT codigo FROM medicamento_codigos_barras GROUP BY codigo HAVING COUNT(*)>1) d;')
Assert-That ($duplicadosCod -eq 0) "No debe haber codigos duplicados (recibio $duplicadosCod)."
Caso-Fin 'BT02' 'Codigos: multiples por medicamento, unicidad y busquedas' "2 codigos en paracetamol; 409 cruzado; 422 invalido/3 caracteres; 404 desconocido; busquedas y detalle los encuentran."

# ===========================================================================
# BT03 - Presentacion/costo: Caja completa vacios, Admon modifica capturados
# ===========================================================================
Caso-Inicio
$r = Api 'GET' "/medicamentos/$MedSinPiezas" $TAdmin
Assert-That ($r.Status -eq 200 -and $null -eq $r.Body.piezas_por_unidad -and $null -eq $r.Body.costo_referencia) 'El medicamento sin piezas debe iniciar vacio.'

$r = Api 'POST' '/inventario/donativos/entradas' $TCaja @{
    donante_id = $DonanteId
    renglones = @(@{ medicamento_id = $MedSinPiezas; unidad_captura = 'UOM'; cantidad = 1; lote = 'BT03-SIN'; fecha_caducidad = '2027-12-31' })
}
Assert-That ($r.Status -eq 422) "Sin piezas por presentacion no debe aceptar cajas (recibio $($r.Status))."

$r = Api 'PATCH' "/inventario/medicamentos/$MedSinPiezas/presentacion" $TCaja @{}
Assert-That ($r.Status -eq 422) "PATCH vacio debe responder 422 (recibio $($r.Status))."
$r = Api 'PATCH' "/inventario/medicamentos/$MedSinPiezas/presentacion" $TCaja @{ piezas_por_unidad = 0 }
Assert-That ($r.Status -eq 422) "Piezas 0 deben responder 422 (recibio $($r.Status))."
$r = Api 'PATCH' "/inventario/medicamentos/$MedSinPiezas/presentacion" $TCaja @{ piezas_por_unidad = 10; costo_referencia = 52 }
Assert-That ($r.Status -eq 200) "Caja debe capturar datos vacios (recibio $($r.Status): $($r.Raw))."
Assert-That ($r.Body.piezas_por_unidad -eq 10 -and [decimal]$r.Body.costo_referencia -eq 52) "Debe guardar 10 piezas y costo 52 (recibio $($r.Body.piezas_por_unidad) / $($r.Body.costo_referencia))."
$r = Api 'PATCH' "/inventario/medicamentos/$MedSinPiezas/presentacion" $TCaja @{ piezas_por_unidad = 20 }
Assert-That ($r.Status -eq 403) "Caja no debe cambiar piezas ya capturadas (recibio $($r.Status))."
$r = Api 'PATCH' "/inventario/medicamentos/$MedSinPiezas/presentacion" $TCaja @{ piezas_por_unidad = 10 }
Assert-That ($r.Status -eq 200) "Caja puede reenviar el mismo valor (recibio $($r.Status))."
$r = Api 'PATCH' "/inventario/medicamentos/$MedSinPiezas/presentacion" $TAdmin @{ costo_referencia = 60 }
Assert-That ($r.Status -eq 200 -and [decimal]$r.Body.costo_referencia -eq 60) "Admon debe poder cambiar costo capturado (recibio $($r.Status) / $($r.Body.costo_referencia))."
$r = Api 'PATCH' "/inventario/medicamentos/$MedSinPiezas/presentacion" $TCaja @{ costo_referencia = 70 }
Assert-That ($r.Status -eq 403) "Caja no debe cambiar costo ya capturado (recibio $($r.Status))."

# Captura parcial: amoxicilina tiene piezas pero costo vacio
$r = Api 'GET' "/medicamentos/$MedAmoxicilina" $TCaja
Assert-That ($r.Body.piezas_por_unidad -eq 12 -and $null -eq $r.Body.costo_referencia) 'Amoxicilina debe tener piezas y costo vacio para la prueba parcial.'
$r = Api 'PATCH' "/inventario/medicamentos/$MedAmoxicilina/presentacion" $TCaja @{ costo_referencia = 30 }
Assert-That ($r.Status -eq 200 -and [decimal]$r.Body.costo_referencia -eq 30) "Caja debe completar solo el costo vacio (recibio $($r.Status))."
$r = Api 'PATCH' "/inventario/medicamentos/$MedAmoxicilina/presentacion" $TCaja @{ costo_referencia = 31 }
Assert-That ($r.Status -eq 403) "Caja no debe modificar el costo ya capturado (recibio $($r.Status))."
$r = Api 'PATCH' "/inventario/medicamentos/$MedAmoxicilina/presentacion" $TAdmin @{ costo_referencia = 31 }
Assert-That ($r.Status -eq 200 -and [decimal]$r.Body.costo_referencia -eq 31) "Admon debe modificar el costo de amoxicilina (recibio $($r.Status))."

$r = Api 'POST' '/inventario/donativos/entradas' $TCaja @{
    donante_id = $DonanteId
    documento_referencia = 'BT03-ED-01'
    renglones = @(@{ medicamento_id = $MedSinPiezas; unidad_captura = 'UOM'; cantidad = 2; lote = 'BT03-LOTE'; fecha_caducidad = '2027-12-31' })
}
Assert-That ($r.Status -eq 201) "Entrada en cajas tras capturar presentacion debe responder 201 (recibio $($r.Status): $($r.Raw))."
$mov = @($r.Body.movimientos)[0]
Assert-That ($mov.cantidad_piezas -eq 20) "2 cajas x 10 piezas = 20 (recibio $($mov.cantidad_piezas))."
Assert-That ([decimal]$mov.valor_referencia -eq 120) "2 cajas x 60 de costo = 120 de valor (recibio $($mov.valor_referencia))."
Assert-That ($r.Body.user_id -eq $CajaUserId) "Responsable debe ser Caja (recibio $($r.Body.user_id))."

$r = Api 'POST' '/inventario/donativos/salidas' $TCaja @{
    paciente_id = $PacienteId
    renglones = @(@{ medicamento_id = $MedSinPiezas; cantidad = 5 })
}
Assert-That ($r.Status -eq 201) "Salida usando existencia capturada debe responder 201 (recibio $($r.Status))."
$stock = [int](Sql "SELECT SUM(cantidad_piezas) FROM inventario_existencias WHERE medicamento_id=$MedSinPiezas;")
Assert-That ($stock -eq 15) "Deben quedar 15 piezas (recibio $stock)."
Caso-Fin 'BT03' 'Captura de presentacion/costo y uso en entradas/salidas' "Caja completa vacios (10/52), Admon cambia (60); entrada 2 cajas=20 pzas, valor 120; salida 5 deja 15."

# ===========================================================================
# BT04 - Busqueda de existencias y movimientos por codigo
# ===========================================================================
Caso-Inicio
$r = Api 'POST' '/inventario/donativos/entradas' $TCaja @{
    donante_id = $DonanteId
    renglones = @(@{ medicamento_id = $MedParacetamol; unidad_captura = 'PIEZA'; cantidad = 10; lote = 'BT04-PARA'; fecha_caducidad = '2027-12-31' })
}
Assert-That ($r.Status -eq 201) "Entrada de paracetamol debe responder 201 (recibio $($r.Status))."
$r = Api 'GET' '/inventario/existencias?buscar=7501234567890' $TCaja
Assert-That ($r.Status -eq 200) "Busqueda de existencias por codigo debe responder 200 (recibio $($r.Status))."
$fila = @($r.Body.data) | Where-Object { $_.medicamento_id -eq $MedParacetamol } | Select-Object -First 1
Assert-That ($null -ne $fila -and $fila.disponible_piezas -ge 10) "Existencias debe encontrar paracetamol por codigo (disponible $($fila.disponible_piezas))."
Caso-Fin 'BT04' 'Busqueda de existencias por codigo de barras' "GET /inventario/existencias?buscar=7501234567890 devuelve paracetamol con disponible >= 10."

# ===========================================================================
# BT05 - Manuales de usuario y cache-busting de scripts
# ===========================================================================
Caso-Inicio
$manual = Http-Get "$FrontBase/manual/manual-donativos.html"
Assert-That ($manual.Status -eq 200) "Manual de donativos debe responder 200 (recibio $($manual.Status))."
Assert-That ($manual.Content -match 'id="entrada"' -and $manual.Content -match 'id="salida"' -and $manual.Content -match 'id="codigos"') 'El manual debe incluir las secciones de entrada, salida y codigos.'
Assert-That ($manual.Content -match 'Medicamento donado') 'El manual debe ser el archivo de donativos.'
$indice = Http-Get "$FrontBase/manual/index.html"
Assert-That ($indice.Status -eq 200 -and $indice.Content -match 'manual-consultas\.html' -and $indice.Content -match 'manual-donativos\.html') 'El indice de manuales debe listar consultas y donativos.'
$login = Http-Get "$FrontBase/login.php"
Assert-That ($login.Status -eq 200) "Login debe responder 200 (recibio $($login.Status))."
Assert-That ($login.Content -match 'assets/js/app/login\.js\?v=\d+') 'Los scripts de la app deben llevar ?v=<mtime> (login.js).'
Assert-That ($login.Content -match 'assets/js/app/config\.js\?v=\d+') 'Los scripts de la app deben llevar ?v=<mtime> (config.js).'
Caso-Fin 'BT05' 'Manuales y cache-busting' "manual-donativos 200 con secciones; index lista ambos; login.php carga scripts con ?v=."

# ===========================================================================
# Preparar datos para frontend
# ===========================================================================
if (-not $SkipFrontend) {
    Write-Paso 'Preparando datos para pruebas de navegador'
    $prepSql = @"
DELETE FROM medicamento_codigos_barras;
DELETE FROM inventario_movimientos WHERE movimiento_cancelado_id IS NOT NULL;
DELETE FROM inventario_movimientos;
DELETE FROM inventario_existencias;
DELETE FROM inventario_operaciones WHERE operacion_cancelada_id IS NOT NULL;
DELETE FROM inventario_operaciones;
UPDATE configuracion_sistema SET valor='1' WHERE variable IN
  ('folio_inventario_entrada_donativo','folio_inventario_salida_donativo','folio_inventario_cancelacion');
UPDATE medicamentos SET piezas_por_unidad=10, costo_referencia=35.50, controlado=0 WHERE id=$MedParacetamol;
UPDATE medicamentos SET piezas_por_unidad=12, costo_referencia=NULL, controlado=0 WHERE id=$MedAmoxicilina;
UPDATE medicamentos SET piezas_por_unidad=NULL, costo_referencia=NULL, controlado=0 WHERE id=$MedSinPiezas;
INSERT INTO medicamento_codigos_barras (medicamento_id, codigo, user_id, created_at, updated_at) VALUES
  ($MedParacetamol, '7501000000001', $CajaUserId, NOW(), NOW()),
  ($MedAmoxicilina, '7501000000002', $CajaUserId, NOW(), NOW()),
  ($MedSinPiezas, '7501000000003', $CajaUserId, NOW(), NOW());
"@
    Sql-Multi $prepSql

    # Stock inicial para pruebas de salida y de costo en Existencias
    $r = Api 'POST' '/inventario/donativos/entradas' $TCaja @{
        donante_id = $DonanteId
        renglones = @(@{ medicamento_id = $MedParacetamol; unidad_captura = 'PIEZA'; cantidad = 20; lote = 'BT01-PARA'; fecha_caducidad = '2027-12-31' })
    }
    if ($r.Status -ne 201) { throw "No se pudo preparar stock de paracetamol: $($r.Status) $($r.Raw)" }
    $r = Api 'POST' '/inventario/donativos/entradas' $TCaja @{
        donante_id = $DonanteId
        renglones = @(@{ medicamento_id = $MedAmoxicilina; unidad_captura = 'PIEZA'; cantidad = 12; lote = 'BT01-AMOX'; fecha_caducidad = '2027-12-31' })
    }
    if ($r.Status -ne 201) { throw "No se pudo preparar stock de amoxicilina: $($r.Status) $($r.Raw)" }
    Write-Ok 'Datos de navegador listos (codigos, presentacion vacia y stock inicial).'

    # Evitar arrastrar el limite de 60 req/min de la fase backend
    & docker compose -p $Project exec -T app php artisan cache:clear 2>&1 | Out-Null
    Start-Sleep -Milliseconds 500

    $env:T01_BASE = $FrontBase
    $env:T01_API = $ApiBase
    $env:T01_PASSWORD = $Password
    $env:T01_PROJECT = $Project
    $env:T01_DB = $DbName
    $env:T01_DB_ROOT_PASSWORD = $DbRootPassword
    $env:T01_IDS = (@{
        donante = $DonanteId
        paciente = $PacienteId
        receta = $RecetaId
        paracetamol = $MedParacetamol
        amoxicilina = $MedAmoxicilina
        sin_piezas = $MedSinPiezas
        caja_user = $CajaUserId
        admin_user = $AdminUserId
    } | ConvertTo-Json -Compress)

    Write-Paso 'Pruebas de navegador (Chrome headless / CDP)'
    if (-not (Test-Path $FrontendScript)) { throw "No encuentro $FrontendScript" }
    & $Node $FrontendScript
    $nodeCode = $LASTEXITCODE
    if ($nodeCode -ne 0) {
        Write-Fallo "Las pruebas de navegador terminaron con codigo $nodeCode"
    } else {
        Write-Host '  Pruebas de navegador en verde.' -ForegroundColor Green
    }
}

# ===========================================================================
# Resumen
# ===========================================================================
$total = $script:Resultados.Count
$pass = @($script:Resultados | Where-Object { $_.Estado -eq 'PASS' }).Count
$fail = @($script:Resultados | Where-Object { $_.Estado -eq 'FAIL' }).Count
Log ''
Log "== Backend: $pass PASS, $fail FAIL de $total casos =="
if ($script:EsperasRateLimit -gt 0) { Log "   (rate limit esperado $($script:EsperasRateLimit) vez/veces)" }
Log "Evidencia: $LogFile"
if ($fail -gt 0 -or ($null -ne $nodeCode -and $nodeCode -ne 0)) { exit 1 } else { exit 0 }
