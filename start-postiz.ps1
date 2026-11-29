param(
    [switch]$Watch,
    [switch]$Rebuild,
    [string]$NodePath
)

$ErrorActionPreference = 'Stop'
$root = $PSScriptRoot
$envFile = Join-Path $root '.env'
if (-not (Test-Path -LiteralPath $envFile -PathType Leaf)) {
    throw "Missing .env file in $root"
}

if (-not $NodePath) {
    $localNode = Join-Path $env:LOCALAPPDATA 'nvm\v20.20.2\node.exe'
    $NodePath = if (Test-Path -LiteralPath $localNode) {
        $localNode
    } else {
        (Get-Command node.exe -ErrorAction Stop).Source
    }
}
$NodePath = (Get-Command $NodePath -ErrorAction Stop).Source
$env:PATH = "$(Split-Path -Parent $NodePath);$env:PATH"
if (-not $env:NODE_OPTIONS) {
    $env:NODE_OPTIONS = '--max-old-space-size=4096'
}

function Invoke-Node {
    & $NodePath @args
    if ($LASTEXITCODE -ne 0) {
        throw "Node command failed with exit code $LASTEXITCODE."
    }
}

function Start-PostizApp($Name, $Directory, $Port, $Entry, $HealthPath) {
    $listener = Get-NetTCPConnection -LocalPort $Port -State Listen -ErrorAction SilentlyContinue
    if ($listener) {
        Write-Host "$Name already has a listener on port $Port."
    } else {
        $logBase = Join-Path $logDirectory $Name
        $process = Start-Process -FilePath $NodePath -WorkingDirectory $Directory -ArgumentList $Entry -RedirectStandardOutput "$logBase.out.log" -RedirectStandardError "$logBase.err.log" -WindowStyle Hidden -PassThru
        Write-Host "Starting $Name on port $Port. Logs are in $logDirectory."
    }

    $url = "http://localhost:$Port$HealthPath"
    $deadline = (Get-Date).AddMinutes(5)
    do {
        if ($process -and $process.HasExited) {
            throw "$Name exited during startup. See $logBase.err.log and $logBase.out.log."
        }
        try {
            $response = Invoke-WebRequest -Uri $url -UseBasicParsing -TimeoutSec 10
            if ($response.StatusCode -eq 200) {
                return
            }
        } catch {
            Start-Sleep -Seconds 2
        }
    } while ((Get-Date) -lt $deadline)

    throw "$Name did not pass its HTTP check at $url. Check port $Port and the logs in $logDirectory."
}

$logDirectory = Join-Path $root 'node_modules\.postiz-logs'
$nest = Join-Path $root 'node_modules\@nestjs\cli\bin\nest.js'
$prisma = Join-Path $root 'node_modules\prisma\build\index.js'
$next = Join-Path $root 'node_modules\next\dist\bin\next'
$dotenv = Join-Path $root 'node_modules\dotenv-cli\cli.js'
$devEnvironment = '"{0}" -e "{1}" -- "{2}"' -f $dotenv, $envFile, $NodePath
foreach ($tool in @($nest, $prisma, $next, $dotenv)) {
    if (-not (Test-Path -LiteralPath $tool -PathType Leaf)) {
        throw "Missing $tool. Install the workspace dependencies first."
    }
}
New-Item -ItemType Directory -Path $logDirectory -Force | Out-Null

& "$root\start-services.ps1"
$schema = Join-Path $root 'libraries\nestjs-libraries\src\database\prisma\schema.prisma'
Push-Location $root
try {
    Invoke-Node "--env-file=$envFile" $prisma db push --schema $schema --skip-generate
    $clientSchema = Join-Path $root 'node_modules\.prisma\client\schema.prisma'
    $clientEngine = Join-Path $root 'node_modules\.prisma\client\query_engine-windows.dll.node'
    if (
        -not (Test-Path -LiteralPath $clientEngine) -or
        -not (Test-Path -LiteralPath $clientSchema) -or
        ((Get-Content -LiteralPath $clientSchema -Raw) -replace "\r\n", "`n") -cne
        ((Get-Content -LiteralPath $schema -Raw) -replace "\r\n", "`n")
    ) {
        Invoke-Node "--env-file=$envFile" $prisma generate --schema $schema
    }
} finally {
    Pop-Location
}

foreach ($app in @(
    @{ Name = 'backend'; Port = 3000; Health = '/auth/can-register' },
    @{ Name = 'orchestrator'; Port = 3002; Health = '/health/status' }
)) {
    $name = $app.Name
    $directory = Join-Path $root "apps\$name"
    $main = Join-Path $directory "dist\apps\$name\src\main.js"
    if ($Rebuild -or (-not $Watch -and -not (Test-Path -LiteralPath $main))) {
        Push-Location $directory
        try {
            Write-Host "Building $name..."
            Invoke-Node $nest build
            if (-not (Test-Path -LiteralPath $main)) {
                throw "Build did not produce $main."
            }
        } finally {
            Pop-Location
        }
    }
    $entry = if ($Watch) {
        '{0} "{1}" start --watch --entryFile=./apps/{2}/src/main' -f $devEnvironment, $nest, $name
    } else {
        '"--env-file={0}" --experimental-require-module "{1}"' -f $envFile, $main
    }
    Start-PostizApp $name $directory $app.Port $entry $app.Health
}

Start-PostizApp 'frontend' "$root\apps\frontend" 4200 ('{0} "{1}" dev -p 4200' -f $devEnvironment, $next) '/auth'

Write-Host 'Postiz is ready.' -ForegroundColor Green
Write-Host '  Frontend:      http://localhost:4200'
Write-Host '  Backend API:   http://localhost:3000/docs'
Write-Host '  Orchestrator:  http://localhost:3002/health/status'
Write-Host '  Temporal UI:   http://localhost:8233'
