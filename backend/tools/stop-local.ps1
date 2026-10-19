# Stops the processes started by run-local.ps1 (only this project's Java processes; it never touches a
# system PostgreSQL service).
Get-CimInstance Win32_Process -Filter "Name = 'java.exe'" |
    Where-Object { $_.CommandLine -match 'com\.mid\.varagh\.server\.tools\.DevPostgres|VaraghServerApplication|spring-boot:run' } |
    ForEach-Object { Write-Host "Stopping $($_.ProcessId)"; Stop-Process -Id $_.ProcessId -Force }

# The embedded PostgreSQL's own process can outlive its launcher; stop whatever listens on the dev port 54330.
Get-NetTCPConnection -State Listen -LocalPort 54330 -ErrorAction SilentlyContinue |
    ForEach-Object { Write-Host "Stopping database process $($_.OwningProcess)"; Stop-Process -Id $_.OwningProcess -Force }
