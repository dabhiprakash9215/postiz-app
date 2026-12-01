param(
    [switch]$Rebuild
)

$ErrorActionPreference = 'Stop'
$root = $PSScriptRoot
$laravelBackend = Join-Path $root 'apps\laravel-backend'
$laravelOrchestrator = Join-Path $root 'apps\laravel-orchestrator'
$reactFrontend = Join-Path $root 'apps\react-frontend'
$logDirectory = Join-Path $laravelBackend 'storage\logs'

foreach ($required in @(
    (Join-Path $laravelBackend '.env'),
    (Join-Path $laravelBackend 'vendor\autoload.php'),
    (Join-Path $laravelOrchestrator '.env'),
    (Join-Path $laravelOrchestrator 'vendor\autoload.php'),
    (Join-Path $reactFrontend 'package.json')
)) {
    if (-not (Test-Path -LiteralPath $required -PathType Leaf)) {
        throw "Missing required file: $required"
    }
}

$php = if (Test-Path -LiteralPath 'D:\xampp\php\php.exe') {
    'D:\xampp\php\php.exe'
} else {
    (Get-Command php.exe -ErrorAction Stop).Source
}
$npm = (Get-Command npm.cmd -ErrorAction Stop).Source

New-Item -ItemType Directory -Path $logDirectory -Force | Out-Null

function Wait-Http($Name, $Url, $Process = $null, $LogBase = '') {
    $deadline = (Get-Date).AddMinutes(2)
    do {
        if ($Process -and $Process.HasExited) {
            throw "$Name exited during startup. Check $LogBase.err.log and $LogBase.out.log."
        }
        try {
            $response = Invoke-WebRequest -Uri $Url -UseBasicParsing -TimeoutSec 5
            if ($response.StatusCode -eq 200) {
                return
            }
        } catch {
            Start-Sleep -Seconds 1
        }
    } while ((Get-Date) -lt $deadline)

    throw "$Name did not pass HTTP check at $Url."
}

& "$root\start-services.ps1"

Write-Host 'Applying Laravel migrations...'
Push-Location $laravelBackend
try {
    & $php artisan migrate --force
    if ($LASTEXITCODE -ne 0) {
        throw "Laravel migration failed with exit code $LASTEXITCODE."
    }
} finally {
    Pop-Location
}

if ($Rebuild) {
    Write-Host 'Building React frontend...'
    Push-Location $reactFrontend
    try {
        & $npm run build
        if ($LASTEXITCODE -ne 0) {
            throw "Frontend build failed with exit code $LASTEXITCODE."
        }
    } finally {
        Pop-Location
    }
}

$backendProc = $null
if (-not (Get-NetTCPConnection -LocalPort 8000 -State Listen -ErrorAction SilentlyContinue)) {
    $backendLog = Join-Path $logDirectory 'laravel-backend'
    $backendProc = Start-Process -FilePath $php -WorkingDirectory $laravelBackend -ArgumentList 'artisan', 'serve', '--host=127.0.0.1', '--port=8000' -RedirectStandardOutput "$backendLog.out.log" -RedirectStandardError "$backendLog.err.log" -WindowStyle Hidden -PassThru
    Write-Host 'Starting Laravel backend on port 8000...'
} else {
    Write-Host 'Laravel backend is already listening on port 8000.'
}
Wait-Http 'laravel-backend' 'http://127.0.0.1:8000/api/health' $backendProc (Join-Path $logDirectory 'laravel-backend')

$orchestratorRunning = Get-CimInstance Win32_Process -Filter "Name = 'powershell.exe' OR Name = 'pwsh.exe'" |
    Where-Object { $_.CommandLine -and $_.CommandLine -like "*$laravelOrchestrator*schedule:run*" }
if (-not $orchestratorRunning) {
    $orchLog = Join-Path $logDirectory 'laravel-orchestrator'
    $loopScript = "Set-Location '$laravelOrchestrator'; while (`$true) { & '$php' artisan schedule:run; Start-Sleep -Seconds 60 }"
    Start-Process -FilePath 'powershell.exe' -ArgumentList '-NoProfile', '-WindowStyle', 'Hidden', '-Command', $loopScript -RedirectStandardOutput "$orchLog.out.log" -RedirectStandardError "$orchLog.err.log" | Out-Null
    Write-Host 'Starting Laravel orchestrator cron loop (60s)...'
} else {
    Write-Host 'Laravel orchestrator cron loop is already running.'
}

$frontendProc = $null
if (-not (Get-NetTCPConnection -LocalPort 4200 -State Listen -ErrorAction SilentlyContinue)) {
    $frontendLog = Join-Path $logDirectory 'react-frontend'
    $frontendProc = Start-Process -FilePath $npm -WorkingDirectory $reactFrontend -ArgumentList 'run', 'dev', '--', '--host', '127.0.0.1', '--port', '4200' -RedirectStandardOutput "$frontendLog.out.log" -RedirectStandardError "$frontendLog.err.log" -WindowStyle Hidden -PassThru
    Write-Host 'Starting React frontend on port 4200...'
} else {
    Write-Host 'React frontend is already listening on port 4200.'
}
Wait-Http 'react-frontend' 'http://127.0.0.1:4200/auth/login' $frontendProc (Join-Path $logDirectory 'react-frontend')

Write-Host 'Postiz (Laravel + React) is ready.' -ForegroundColor Green
Write-Host '  Frontend:      http://localhost:4200'
Write-Host '  Laravel API:   http://localhost:8000/api/health'
Write-Host '  Orchestrator:  apps/laravel-orchestrator (60s schedule:run loop)'
