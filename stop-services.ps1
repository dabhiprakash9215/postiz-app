$ErrorActionPreference = 'Stop'
$root = $PSScriptRoot

Write-Host 'Stopping Postiz backend, orchestrator, and frontend...'
$appEntries = @(
    "$root\apps\backend\dist\apps\backend\src\main.js"
    "$root\apps\orchestrator\dist\apps\orchestrator\src\main.js"
    "$root\node_modules\next\dist\bin\next"
)
$nodeProcesses = Get-CimInstance Win32_Process -Filter "Name = 'node.exe'"
foreach ($process in $nodeProcesses) {
    $command = $process.CommandLine
    $matchesEntry = $appEntries | Where-Object { $command -and $command.Contains($_) }
    if ($matchesEntry -or ($command -like "*$root\node_modules\@nestjs\cli\bin\nest.js*" -and $command -like '*start --watch*')) {
        if (Get-Process -Id $process.ProcessId -ErrorAction SilentlyContinue) {
            & taskkill.exe /PID $process.ProcessId /T /F
            if ($LASTEXITCODE -ne 0 -and (Get-Process -Id $process.ProcessId -ErrorAction SilentlyContinue)) {
                throw "Could not stop Postiz process $($process.ProcessId)."
            }
        }
    }
}

Write-Host 'Stopping local Redis and Temporal...'
Get-CimInstance Win32_Process -Filter "Name = 'redis-server.exe' OR Name = 'temporal.exe'" |
    Where-Object {
        $_.ExecutablePath -in @('D:\services\redis\redis-server.exe', 'D:\services\temporal\temporal.exe')
    } |
    ForEach-Object { Stop-Process -Id $_.ProcessId }

$pgCtl = 'D:\services\pgsql\bin\pg_ctl.exe'
$pgData = 'D:\services\pgsql\data'
if ((Test-Path -LiteralPath $pgCtl) -and (Test-Path -LiteralPath "$pgData\postmaster.pid")) {
    Write-Host 'Stopping local PostgreSQL...'
    & $pgCtl stop -D $pgData -m fast
    if ($LASTEXITCODE -ne 0) {
        throw "PostgreSQL failed to stop, exit code $LASTEXITCODE."
    }
}

Write-Host 'Postiz services stopped.'
