# MariaDB local de desarrollo para tareas-intellihelp.
# Uso:  powershell -ExecutionPolicy Bypass -File bin\mariadb-dev.ps1 [setup|start|stop|status]
#   setup  (por defecto) descarga si falta, inicializa si falta y levanta.
#   start  levanta el servidor (si ya está andando, no hace nada).
#   stop   lo apaga.
#   status muestra si responde y la versión.
# Se puede correr las veces que haga falta: no repite la descarga ni la inicialización.
# Queda en 127.0.0.1:3307, usuario root sin clave, fuera del repo.
param([string]$Accion = 'setup')
$ErrorActionPreference = 'Stop'

$Version = '10.11.20'
$Raiz    = 'C:\Users\bsierra\mariadb-dev'
$Zip     = Join-Path $Raiz "mariadb-$Version-winx64.zip"
$Base    = Join-Path $Raiz "mariadb-$Version-winx64"
$Datos   = Join-Path $Raiz 'data'
$Puerto  = 3307
$Url     = "https://archive.mariadb.org/mariadb-$Version/winx64-packages/mariadb-$Version-winx64.zip"
$Bin     = Join-Path $Base 'bin'

function Escucha { try { $c = New-Object Net.Sockets.TcpClient; $c.Connect('127.0.0.1', $Puerto); $c.Close(); $true } catch { $false } }

function Instalar {
    New-Item -ItemType Directory -Force -Path $Raiz | Out-Null
    if (-not (Test-Path (Join-Path $Bin 'mariadbd.exe'))) {
        if (-not (Test-Path $Zip)) {
            Write-Host "Descargando MariaDB $Version ..."
            Invoke-WebRequest -Uri $Url -OutFile $Zip
        }
        Write-Host 'Descomprimiendo ...'
        Expand-Archive -Path $Zip -DestinationPath $Raiz -Force
    }
    if (-not (Test-Path (Join-Path $Datos 'mysql'))) {
        Write-Host 'Inicializando el datadir ...'
        & (Join-Path $Bin 'mariadb-install-db.exe') "--datadir=$Datos" | Out-Null
    }
}

function Levantar {
    if (Escucha) { Write-Host "MariaDB ya está escuchando en $Puerto."; return }
    Write-Host "Levantando MariaDB en 127.0.0.1:$Puerto ..."
    Start-Process -FilePath (Join-Path $Bin 'mariadbd.exe') -WindowStyle Hidden -ArgumentList @(
        "--datadir=$Datos", "--port=$Puerto", '--bind-address=127.0.0.1',
        '--character-set-server=utf8mb4', '--collation-server=utf8mb4_unicode_ci', '--console')
    for ($i = 0; $i -lt 60 -and -not (Escucha); $i++) { Start-Sleep -Milliseconds 500 }
    if (-not (Escucha)) { throw 'MariaDB no levantó a tiempo.' }
    Write-Host 'Listo.'
}

function Apagar {
    if (-not (Escucha)) { Write-Host 'MariaDB no está andando.'; return }
    & (Join-Path $Bin 'mariadb-admin.exe') -P $Puerto -h 127.0.0.1 -u root shutdown
    Write-Host 'Apagada.'
}

switch ($Accion) {
    'setup'  { Instalar; Levantar; & (Join-Path $Bin 'mariadb.exe') -P $Puerto -h 127.0.0.1 -u root -e 'select version()' }
    'start'  { Instalar; Levantar }
    'stop'   { Apagar }
    'status' { if (Escucha) { & (Join-Path $Bin 'mariadb.exe') -P $Puerto -h 127.0.0.1 -u root -e 'select version()' } else { Write-Host 'Apagada.' } }
    default  { Write-Host 'Acción desconocida. Usá: setup | start | stop | status' }
}
