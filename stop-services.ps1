$ErrorActionPreference = 'Stop'
$root = $PSScriptRoot
$laravelBackend = Join-Path $root 'apps\laravel-backend'
$laravelOrchestrator = Join-Path $root 'apps\laravel-orchestrator'
$reactFrontend = Join-Path $root 'apps\react-frontend'

Write-Host 'Stopping Postiz Laravel backend, orchestrator loop, and React frontend...'

foreach ($port in @(8000, 4200)) {
    $listeners = Get-NetTCPConnection -LocalPort $port -State Listen -ErrorAction SilentlyContinue |
        Select-Object -ExpandProperty OwningProcess -Unique
    foreach ($pidValue in $listeners) {
        if ($pidValue -and (Get-Process -Id $pidValue -ErrorAction SilentlyContinue)) {
            & taskkill.exe /PID $pidValue /T /F | Out-Null
        }
    }
}

Get-CimInstance Win32_Process -Filter "Name = 'powershell.exe' OR Name = 'pwsh.exe'" |
    Where-Object { $_.CommandLine -and $_.CommandLine -like "*$laravelOrchestrator*schedule:run*" } |
    ForEach-Object {
        if (Get-Process -Id $_.ProcessId -ErrorAction SilentlyContinue) {
            & taskkill.exe /PID $_.ProcessId /T /F | Out-Null
        }
    }

Get-CimInstance Win32_Process -Filter "Name = 'php.exe'" |
    Where-Object { $_.CommandLine -and ($_.CommandLine -like "*$laravelBackend*" -or $_.CommandLine -like '*artisan serve*8000*') } |
    ForEach-Object {
        if (Get-Process -Id $_.ProcessId -ErrorAction SilentlyContinue) {
            & taskkill.exe /PID $_.ProcessId /T /F | Out-Null
        }
    }

Get-CimInstance Win32_Process -Filter "Name = 'node.exe'" |
    Where-Object { $_.CommandLine -and $_.CommandLine -like "*$reactFrontend*" } |
    ForEach-Object {
        if (Get-Process -Id $_.ProcessId -ErrorAction SilentlyContinue) {
            & taskkill.exe /PID $_.ProcessId /T /F | Out-Null
        }
    }

Write-Host 'Postiz Laravel + React services stopped.'
