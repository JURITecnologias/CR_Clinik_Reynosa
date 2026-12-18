#requires -Version 5.1
<#
.SYNOPSIS
    Script de pruebas del módulo de inventario (donativos + consumibles) de la rama
    integracion/inventario.

.DESCRIPTION
    Corre, en un MySQL desechable dentro de Docker:
      1. Toda la suite PHPUnit (incluye IntegracionInventarioTest y HallazgosInventarioTest).
      2. Prueba de migración: si movimientos_consumos ya tiene registros, la migración
         2026_03_15 NO debe borrar la tabla; si está vacía, la recrea con el esquema nuevo.
      3. php -l a los PHP tocados por la rama y node --check a los JS.
      4. Revisión estática de las pantallas (ids, scripts, enlaces del sidebar).
      5. Verificación de que no haya rutas duplicadas.

    No toca ninguna base real: crea crclinik_test y crclinik_mig_test en el MySQL
    del contenedor. Al terminar borra crclinik_mig_test.

.EXAMPLE
    pwsh agent/tests/inventario/run-inventario-tests.ps1
    powershell -ExecutionPolicy Bypass -File agent/tests/inventario/run-inventario-tests.ps1

.EXAMPLE
    # Reutilizar el stack y la imagen ya construidos
    ./run-inventario-tests.ps1 -Project crclinik-inv-test -Image cr_clinik_reynosa-app:latest
#>
[CmdletBinding()]
param(
    [string]$Project = 'crclinik-inv-test',
    [string]$Image = 'cr_clinik_reynosa-app:latest',
    [string]$DbName = 'crclinik_test',
    [string]$DbUser = 'crclinik',
    [string]$DbPassword = 'clinik_local_only',
    [string]$DbRootPassword = 'clinik_root_local_only',
    [string]$Filter = '',
    [switch]$Rebuild,
    [switch]$SkipFrontend,
    [switch]$SkipMigrationCheck
)

$ErrorActionPreference = 'Stop'
try { [Console]::OutputEncoding = [System.Text.Encoding]::UTF8 } catch { }

$AppKey = 'base64:BwcHBwcHBwcHBwcHBwcHBwcHBwcHBwcHBwcHBwcHBwc=' # clave fija solo para pruebas
$script:Fallos = 0
$script:Red = "$Project" + '_default'

function Write-Paso($texto) { Write-Host "`n=== $texto ===" -ForegroundColor Cyan }
function Write-Ok($texto) { Write-Host "  OK    $texto" -ForegroundColor Green }
function Write-Fallo($texto) { Write-Host "  FALLO $texto" -ForegroundColor Red; $script:Fallos++ }
function Write-Aviso($texto) { Write-Host "  aviso $texto" -ForegroundColor Yellow }

function Invoke-Docker {
    param([string[]]$Argumentos, [switch]$PermitirFallo)
    & docker @Argumentos
    if (-not $PermitirFallo -and $LASTEXITCODE -ne 0) {
        throw "Docker falló (exit $LASTEXITCODE): docker $($Argumentos -join ' ')"
    }
}

function Invoke-Sql {
    param([string]$Base, [string]$Sql)
    $mysqlArgs = @('compose', '-p', $Project, 'exec', '-T', '-e', "MYSQL_PWD=$DbRootPassword", 'db', 'mysql', '-uroot', '-N', '-B')
    if ($Base) { $mysqlArgs += $Base }
    $mysqlArgs += @('-e', $Sql)
    $salida = & docker @mysqlArgs 2>&1
    if ($LASTEXITCODE -ne 0) { throw "MySQL falló: $salida" }
    return ($salida | Out-String).Trim()
}

function Invoke-Artisan {
    param([string]$Base, [string[]]$ArtisanArgs)
    $dockerArgs = @(
        'run', '--rm', '--network', $script:Red,
        '-v', "$Backend`:/app", '-w', '/app',
        '--entrypoint', 'php',
        '-e', 'APP_ENV=testing',
        '-e', "APP_KEY=$AppKey",
        '-e', 'DB_CONNECTION=mysql',
        '-e', 'DB_HOST=db',
        '-e', 'DB_PORT=3306',
        '-e', "DB_DATABASE=$Base",
        '-e', "DB_USERNAME=$DbUser",
        '-e', "DB_PASSWORD=$DbPassword",
        $Image
    ) + $ArtisanArgs
    $salida = & docker @dockerArgs
    if ($salida) { $salida | Write-Host }
    return $LASTEXITCODE
}

# ---------- Rutas ----------
$Root = (Resolve-Path (Join-Path $PSScriptRoot '..\..\..')).Path
$Backend = Join-Path $Root 'backend\api-consulmdregister'
$Front = Join-Path $Root 'front'

if (-not (Test-Path (Join-Path $Backend 'artisan'))) {
    throw "No encuentro el backend en $Backend. Ejecuta el script desde el repo integracion/inventario."
}

Write-Host "Repo:    $Root"
Write-Host "Backend: $Backend"

# ---------- Docker ----------
Write-Paso 'Docker y MySQL de pruebas'
& docker version --format '{{.Server.Version}}' | Out-Null
if ($LASTEXITCODE -ne 0) { throw 'Docker no está corriendo.' }
Write-Ok 'Docker disponible'

if ($Rebuild) {
    Write-Host '  Construyendo imagen (puede tardar varios minutos)...'
    Invoke-Docker @('compose', '-p', $Project, 'build', 'app')
}

$existeImagen = (& docker image inspect $Image 2>$null)
if ($LASTEXITCODE -ne 0) {
    Write-Aviso "No existe la imagen $Image; se construye con docker compose."
    Invoke-Docker @('compose', '-p', $Project, 'build', 'app')
    $Image = "$Project" + '-app'
    Write-Ok "Imagen construida: $Image"
}

Invoke-Docker @('compose', '-p', $Project, 'up', '-d', 'db') | Out-Null

Write-Host '  Esperando MySQL...'
$vivo = $false
for ($i = 0; $i -lt 40; $i++) {
    $ping = & docker compose -p $Project exec -T -e "MYSQL_PWD=$DbRootPassword" db mysqladmin ping -uroot --silent 2>&1
    if (($ping | Out-String) -match 'alive') { $vivo = $true; break }
    Start-Sleep -Seconds 3
}
if (-not $vivo) { throw 'MySQL no arrancó en 120 s.' }
Write-Ok 'MySQL saludable'

$MigDb = 'crclinik_mig_test'
Invoke-Sql '' "CREATE DATABASE IF NOT EXISTS $DbName; GRANT ALL ON $DbName.* TO '$DbUser'@'%'; FLUSH PRIVILEGES;" | Out-Null
Invoke-Sql '' "CREATE DATABASE IF NOT EXISTS $MigDb; GRANT ALL ON $MigDb.* TO '$DbUser'@'%'; FLUSH PRIVILEGES;" | Out-Null
Write-Ok "Bases $DbName y $MigDb listas"

# ---------- Dependencias PHP ----------
if (-not (Test-Path (Join-Path $Backend 'vendor\autoload.php'))) {
    Write-Paso 'Instalando dependencias PHP (composer install)'
    & docker run --rm --network $script:Red -v "$Backend`:/app" -w /app --entrypoint composer $Image install --no-interaction --prefer-dist --no-progress
    if ($LASTEXITCODE -ne 0) { throw 'composer install falló.' }
    Write-Ok 'vendor instalado'
}

# ---------- Suite PHPUnit ----------
Write-Paso 'Suite PHPUnit (donativos, consumibles, integración y hallazgos)'
$testArgs = @('artisan', 'test')
if ($Filter) { $testArgs += @('--filter', $Filter) }
$codigo = Invoke-Artisan $DbName $testArgs
if ($codigo -eq 0) {
    Write-Ok 'Suite PHPUnit en verde'
} else {
    Write-Fallo "PHPUnit terminó con código $codigo"
}

# ---------- Migración sobre tabla existente ----------
if (-not $SkipMigrationCheck) {
    Write-Paso 'Migración 2026_03_15 sobre una tabla movimientos_consumos con registros'

    $codigo = Invoke-Artisan $MigDb @('artisan', 'migrate', '--force')
    if ($codigo -ne 0) {
        Write-Fallo 'No se pudieron correr las migraciones base en la base de pruebas.'
    } else {
        $migracion = '2026_03_15_000000_create_movimientos_consumos_table'
        $esquemaViejo = @'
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
  created_at timestamp NULL,
  updated_at timestamp NULL,
  deleted_at timestamp NULL
);
INSERT INTO movimientos_consumos (consumible_id, tipo_movimiento, cantidad, cantidad_anterior, cantidad_nueva, user_id, motivo, created_at, updated_at)
VALUES (1, 'entrada', 5, 0, 5, 1, 'fila previa a la migración', NOW(), NOW());
DELETE FROM migrations WHERE migration = '2026_03_15_000000_create_movimientos_consumos_table';
'@
        Invoke-Sql $MigDb "DROP TABLE IF EXISTS movimientos_consumos; $esquemaViejo" | Out-Null

        $codigo = Invoke-Artisan $MigDb @('artisan', 'migrate', '--force', '--path=database/migrations/2026_03_15_000000_create_movimientos_consumos_table.php')
        $filas = Invoke-Sql $MigDb 'SELECT COUNT(*) FROM movimientos_consumos;'
        $tipo = Invoke-Sql $MigDb "SELECT COLUMN_TYPE FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = '$MigDb' AND TABLE_NAME = 'movimientos_consumos' AND COLUMN_NAME = 'tipo_movimiento';"

        if ($codigo -ne 0) {
            Write-Fallo 'La migración falló sobre una tabla con registros.'
        } elseif ($filas -ne '1') {
            Write-Fallo "Se perdieron los registros de movimientos_consumos (quedan $filas, se esperaba 1)."
        } elseif ($tipo -notmatch 'devolucion') {
            Write-Fallo 'La migración recreó la tabla con el esquema nuevo y perdió el historial.'
        } else {
            Write-Ok 'Se conservó la tabla y su registro (esquema anterior intacto).'
        }

        # Tabla vacía: debe recrearse con el esquema nuevo
        Invoke-Sql $MigDb "DROP TABLE IF EXISTS movimientos_consumos; DELETE FROM migrations WHERE migration = '$migracion';" | Out-Null
        $codigo = Invoke-Artisan $MigDb @('artisan', 'migrate', '--force', '--path=database/migrations/2026_03_15_000000_create_movimientos_consumos_table.php')
        $tipoNuevo = Invoke-Sql $MigDb "SELECT COLUMN_TYPE FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = '$MigDb' AND TABLE_NAME = 'movimientos_consumos' AND COLUMN_NAME = 'tipo_movimiento';"

        if ($codigo -ne 0) {
            Write-Fallo 'La migración falló sobre una tabla vacía.'
        } elseif ($tipoNuevo -match 'devolucion') {
            Write-Fallo 'La tabla vacía no se recreó con el esquema nuevo.'
        } else {
            Write-Ok 'Tabla vacía recreada con el esquema nuevo (entrada/salida/ajuste).'
        }

        Invoke-Sql '' "DROP DATABASE IF EXISTS $MigDb;" | Out-Null
    }
}

# ---------- Sintaxis PHP / JS ----------
if (-not $SkipFrontend) {
    Write-Paso 'Sintaxis de PHP y JavaScript'

    $cambiados = @()
    try {
        $cambiados = & git -C $Root diff --name-only 'origin/main...HEAD' 2>$null
        if ($LASTEXITCODE -ne 0 -or -not $cambiados) {
            $cambiados = & git -C $Root diff --name-only 'main...HEAD' 2>$null
        }
    } catch {
        $cambiados = @()
    }
    if (-not $cambiados) {
        Write-Aviso 'No pude comparar contra main; se revisan las carpetas nuevas del módulo.'
        $cambiados = @(Get-ChildItem (Join-Path $Backend 'app\Services\Inventario'), (Join-Path $Backend 'app\Http\Controllers\Inventario') -Recurse -Filter *.php -ErrorAction SilentlyContinue | ForEach-Object { $_.FullName })
        $cambiados += Get-ChildItem (Join-Path $Front 'assets\js\app') -Filter '*.js' | Where-Object { $_.Name -match 'inventario|donativ|donantes' } | ForEach-Object { $_.FullName }
        $cambiados += Get-ChildItem (Join-Path $Front 'src') -Filter '*.php' | Where-Object { $_.Name -match 'inventario|donativ|donantes|movimiento-consumo' } | ForEach-Object { $_.FullName }
    }

    $php = @($cambiados | Where-Object { $_ -like '*.php' } | ForEach-Object { $_.Replace('\', '/') })
    if ($php.Count -gt 0) {
        $lista = ($php | ForEach-Object { "'/src/$_'" }) -join ' '
        $bashScript = "for f in $lista; do php -l `"`$f`" >/dev/null || exit 1; done"
        & docker run --rm -v "$Root`:/src" -w /src --entrypoint bash $Image -lc $bashScript
        if ($LASTEXITCODE -eq 0) { Write-Ok "$($php.Count) archivo(s) PHP sin errores de sintaxis" }
        else { Write-Fallo 'Hay errores de sintaxis PHP.' }
    }

    $js = @($cambiados | Where-Object { $_ -like '*.js' } | ForEach-Object { $_.Replace('\', '/') })
    if ($js.Count -gt 0) {
        if (Get-Command node -ErrorAction SilentlyContinue) {
            $jsFallos = 0
            foreach ($archivo in $js) {
                & node --check (Join-Path $Root $archivo) 2>$null
                if ($LASTEXITCODE -ne 0) { $jsFallos++; Write-Fallo "Sintaxis JS: $archivo" }
            }
            if ($jsFallos -eq 0) { Write-Ok "$($js.Count) archivo(s) JS sin errores de sintaxis" }
        } else {
            Write-Aviso 'Node no está instalado; se omite la revisión de sintaxis JS.'
        }
    }

    Write-Paso 'Pantallas: ids, scripts y enlaces del menú'
    if (Get-Command node -ErrorAction SilentlyContinue) {
        & node (Join-Path $PSScriptRoot 'check-frontend-inventario.js') $Root
        if ($LASTEXITCODE -ne 0) { Write-Fallo 'La revisión estática del frontend encontró problemas.' }
        else { Write-Ok 'Pantallas de inventario consistentes' }
    } else {
        Write-Aviso 'Node no está instalado; se omite la revisión estática de pantallas.'
    }
}

# ---------- Rutas ----------
Write-Paso 'Rutas: duplicados y presencia del módulo'
$rutasJson = & docker run --rm --network $script:Red -v "$Backend`:/app" -w /app --entrypoint php `
    -e 'APP_ENV=testing' -e "APP_KEY=$AppKey" -e 'DB_CONNECTION=mysql' -e 'DB_HOST=db' -e 'DB_PORT=3306' `
    -e "DB_DATABASE=$DbName" -e "DB_USERNAME=$DbUser" -e "DB_PASSWORD=$DbPassword" `
    $Image artisan route:list --json 2>$null
if ($LASTEXITCODE -eq 0) {
    try {
        $rutas = ($rutasJson | Out-String) | ConvertFrom-Json
        $duplicadas = $rutas | Group-Object { "$($_.method)|$($_.uri)" } | Where-Object { $_.Count -gt 1 }
        if ($duplicadas) {
            foreach ($d in $duplicadas) { Write-Fallo "Ruta duplicada: $($d.Name)" }
        } else {
            Write-Ok "$($rutas.Count) rutas sin duplicados"
        }

        $esperadas = @(
            'api/inventario/donativos/entradas',
            'api/inventario/donativos/salidas',
            'api/inventario/existencias',
            'api/inventario/operaciones',
            'api/inventario/movimientos',
            'api/inventario/lotes',
            'api/inventario/recetas',
            'api/inventario/donantes',
            'api/inventario/codigos/{codigo}',
            'api/inventario/codigos/{id}',
            'api/inventario/medicamentos/{medicamentoId}/codigos',
            'api/inventario/medicamentos/{medicamentoId}/presentacion',
            'api/ordenes-clinicas/{id}/consumibles/aplicar',
            'api/consumibles/{consumible_uuid}/movimientos'
        )
        foreach ($uri in $esperadas) {
            if (-not ($rutas | Where-Object { $_.uri -eq $uri })) { Write-Fallo "Falta la ruta $uri" }
        }
        if (($rutas | Where-Object { $_.uri -eq 'api/consumibles/{consumible_uuid}/movimientos' -and $_.method -match 'GET' }).Count -gt 1) {
            Write-Fallo 'La ruta GET de movimientos por consumible está duplicada.'
        }
        Write-Ok 'Rutas del inventario presentes'
    } catch {
        Write-Fallo "No pude interpretar route:list --json: $_"
    }
} else {
    Write-Fallo 'route:list falló.'
}

# ---------- Resumen ----------
Write-Paso 'Resumen'
if ($script:Fallos -eq 0) {
    Write-Host '  Todo en verde.' -ForegroundColor Green
    $salida = 0
} else {
    Write-Host "  $($script:Fallos) problema(s) encontrado(s). Revisa la salida anterior." -ForegroundColor Red
    $salida = 1
}

Write-Host "`nPara apagar la base de pruebas: docker compose -p $Project down -v"
exit $salida
