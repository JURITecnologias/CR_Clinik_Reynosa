$ErrorActionPreference = 'Stop'

$root = Split-Path -Parent $MyInvocation.MyCommand.Path
$templatePath = Join-Path $root 'template.html'
$imgDir = Join-Path $root 'img'
$frontManualDir = Join-Path (Split-Path -Parent (Split-Path -Parent $root)) 'front\manual'
New-Item -ItemType Directory -Force -Path $frontManualDir | Out-Null
$outPath = Join-Path $frontManualDir 'manual-donativos.html'

$html = [IO.File]::ReadAllText($templatePath, [Text.Encoding]::UTF8)

Get-ChildItem -LiteralPath $imgDir -Filter *.jpg | ForEach-Object {
    $base64 = [Convert]::ToBase64String([IO.File]::ReadAllBytes($_.FullName))
    $html = $html.Replace("{{$($_.Name)}}", "data:image/jpeg;base64,$base64")
}

$remaining = [regex]::Matches($html, '\{\{[^}]+\}\}').Count
if ($remaining -gt 0) {
    throw "Quedaron $remaining marcadores de imagen sin reemplazar. Revisa template.html e img/."
}

[IO.File]::WriteAllText($outPath, $html, (New-Object Text.UTF8Encoding($false)))
Write-Host "Manual generado para despliegue: $outPath"
