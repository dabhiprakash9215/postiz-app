# Postiz Background Services Launcher (MySQL for Laravel Backend + Orchestrator)
$ErrorActionPreference = "Stop"

$mysqlListening = Get-NetTCPConnection -LocalPort 3306 -State Listen -ErrorAction SilentlyContinue
if (-not $mysqlListening) {
    $mysqld = "D:\xampp\mysql\bin\mysqld.exe"
    if (-not (Test-Path -LiteralPath $mysqld -PathType Leaf)) {
        throw "MySQL is not listening on port 3306 and $mysqld was not found."
    }
    Write-Host "Starting XAMPP MySQL on port 3306..."
    Start-Process -FilePath $mysqld -ArgumentList "--defaults-file=D:\xampp\mysql\bin\my.ini", "--standalone" -WindowStyle Hidden
    for ($i = 0; $i -lt 30; $i++) {
        if (Get-NetTCPConnection -LocalPort 3306 -State Listen -ErrorAction SilentlyContinue) {
            break
        }
        Start-Sleep -Seconds 1
    }
    if (-not (Get-NetTCPConnection -LocalPort 3306 -State Listen -ErrorAction SilentlyContinue)) {
        throw "MySQL failed to start on port 3306."
    }
} else {
    Write-Host "MySQL is already running on port 3306."
}

Write-Host "`nActive infrastructure ports:"
Get-NetTCPConnection -LocalPort 3306 -State Listen -ErrorAction SilentlyContinue |
    Select-Object LocalAddress, LocalPort, OwningProcess |
    Sort-Object LocalPort |
    Format-Table -AutoSize
