# Postiz Background Services Launcher (PostgreSQL, Redis, Temporal)
$ErrorActionPreference = "Stop"

$logDir = "D:\services\logs"
if (-not (Test-Path $logDir)) {
    New-Item -ItemType Directory -Path $logDir -Force | Out-Null
}

# 1. PostgreSQL (Port 5432)
$pgListening = Get-NetTCPConnection -LocalPort 5432 -State Listen -ErrorAction SilentlyContinue
if (-not $pgListening) {
    Write-Host "Starting PostgreSQL on port 5432..."
    & "D:\services\pgsql\bin\pg_ctl.exe" start -D "D:\services\pgsql\data" -l "$logDir\postgres.log" | Out-Null
    if ($LASTEXITCODE -ne 0) {
        throw "PostgreSQL failed to start. See $logDir\postgres.log."
    }
} else {
    Write-Host "PostgreSQL is already running on port 5432."
}

# 2. Redis (Port 6379)
$redisListening = Get-NetTCPConnection -LocalPort 6379 -State Listen -ErrorAction SilentlyContinue
if (-not $redisListening) {
    Write-Host "Starting Redis on port 6379..."
    Start-Process -FilePath "D:\services\redis\redis-server.exe" -ArgumentList "--bind", "127.0.0.1", "--port", "6379" -RedirectStandardOutput "$logDir\redis.out.log" -RedirectStandardError "$logDir\redis.err.log" -WindowStyle Hidden
} else {
    Write-Host "Redis is already running on port 6379."
}

# 3. Temporal Server + UI (Ports 7233, 8233)
$temporalListening = Get-NetTCPConnection -LocalPort 7233 -State Listen -ErrorAction SilentlyContinue
if (-not $temporalListening) {
    Write-Host "Starting Temporal Server on port 7233 (UI on port 8233)..."
    Start-Process -FilePath "D:\services\temporal\temporal.exe" -ArgumentList "server", "start-dev", "--ip", "127.0.0.1", "--port", "7233", "--ui-port", "8233", "--db-filename", "D:\services\temporal\temporal.db", "--log-format", "pretty" -RedirectStandardOutput "$logDir\temporal.out.log" -RedirectStandardError "$logDir\temporal.err.log" -WindowStyle Hidden
} else {
    Write-Host "Temporal is already running on port 7233."
}

# Wait for the infrastructure listeners before starting the apps.
for ($i = 0; $i -lt 30; $i++) {
    $ports = (Get-NetTCPConnection -LocalPort 5432, 6379, 7233, 8233 -State Listen -ErrorAction SilentlyContinue | Select-Object -ExpandProperty LocalPort -Unique)
    if (($ports -contains 5432) -and ($ports -contains 6379) -and ($ports -contains 7233)) {
        break
    }
    Start-Sleep -Seconds 1
}

$missing = 5432, 6379, 7233 | Where-Object { $_ -notin $ports }
if ($missing) {
    throw "Infrastructure failed to start on port(s) $($missing -join ', '). See $logDir."
}

Write-Host "`nActive infrastructure ports:"
Get-NetTCPConnection -LocalPort 5432, 6379, 7233, 8233 -State Listen -ErrorAction SilentlyContinue |
    Select-Object LocalAddress, LocalPort, OwningProcess |
    Sort-Object LocalPort |
    Format-Table -AutoSize
