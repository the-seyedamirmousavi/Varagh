# Starts the local development stack: an embedded PostgreSQL (port 54330, data in backend/local-data/pg)
# and the Varagh server (port 8080). Development only: sandbox payments on, throwaway secrets.
#
#   powershell -ExecutionPolicy Bypass -File backend/tools/run-local.ps1
#
# Stop with:  powershell -File backend/tools/stop-local.ps1
# Logs: backend/local-data/pg.log and server.log. Admin login: admin@varagh.local / local-admin-password-1
$ErrorActionPreference = 'Stop'
$backend = Split-Path -Parent $PSScriptRoot
Set-Location $backend
$env:JAVA_HOME = if ($env:JAVA_HOME) { $env:JAVA_HOME } else { 'C:\Program Files\Android\Android Studio\jbr' }
$java = Join-Path $env:JAVA_HOME 'bin\java.exe'
New-Item -ItemType Directory -Force local-data | Out-Null

if (-not (Test-Path target\classes) -or -not (Test-Path target\cp.txt)) {
    & .\mvnw.cmd -q -DskipTests test-compile dependency:build-classpath "-Dmdep.outputFile=target/cp.txt" "-Dmdep.includeScope=test"
}

function Test-Port($port) { (Test-NetConnection -ComputerName localhost -Port $port -WarningAction SilentlyContinue -InformationLevel Quiet) }

if (-not (Test-Port 54330)) {
    $cp = "target\test-classes;target\classes;" + (Get-Content target\cp.txt -Raw).Trim()
    Start-Process -FilePath $java -ArgumentList @('-cp', $cp, 'com.mid.varagh.server.tools.DevPostgres', '54330', 'local-data/pg') `
        -RedirectStandardOutput local-data\pg.log -RedirectStandardError local-data\pg.err -WindowStyle Hidden
    while (-not (Select-String -Path local-data\pg.log -Pattern 'READY' -Quiet -ErrorAction SilentlyContinue)) { Start-Sleep -Seconds 2 }
}

$env:VARAGH_DB_URL = 'jdbc:postgresql://localhost:54330/postgres'
$env:VARAGH_DB_USER = 'postgres'
$env:VARAGH_DB_PASSWORD = ''
$env:VARAGH_STORAGE_ROOT = (Join-Path $backend 'local-data\storage')
$env:VARAGH_JWT_SECRET = 'local-dev-only-secret-change-me-0123456789abcdef'
$env:VARAGH_BCRYPT_STRENGTH = '10'
$env:VARAGH_ADMIN_EMAIL = 'admin@varagh.local'
$env:VARAGH_ADMIN_PASSWORD = 'local-admin-password-1'
$env:VARAGH_PAYMENT_SANDBOX_ENABLED = 'true'
$env:VARAGH_PAYMENT_SANDBOX_SECRET = 'local-sandbox-secret'

if (-not (Test-Port 8080)) {
    Start-Process -FilePath (Join-Path $backend 'mvnw.cmd') -ArgumentList @('-q', 'spring-boot:run') `
        -RedirectStandardOutput local-data\server.log -RedirectStandardError local-data\server.err -WindowStyle Hidden
}
Write-Host 'Waiting for the server...'
for ($i = 0; $i -lt 90; $i++) {
    try { if ((Invoke-RestMethod http://localhost:8080/actuator/health).status -eq 'UP') { Write-Host 'Server is UP on http://localhost:8080'; exit 0 } } catch { }
    Start-Sleep -Seconds 2
}
Write-Error 'The server did not become healthy; see local-data\server.log'
