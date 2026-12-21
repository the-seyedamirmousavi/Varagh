# Starts the Varagh server for local development / testing with a real phone on the same network.
#   .\serve-local.ps1            -> http://0.0.0.0:8080
# PHP's built-in web server is for development only; production uses nginx + php-fpm (see README.md).
# The upload limits below must also be raised in php.ini of the production PHP (see README.md).
param([int]$Port = 8080, [string]$Address = "0.0.0.0")
$here = Split-Path -Parent $MyInvocation.MyCommand.Path
Set-Location $here
$ErrorActionPreference = 'Stop'
if (-not (Test-Path vendor/autoload.php)) {
    composer install
    if ($LASTEXITCODE -ne 0) { exit $LASTEXITCODE }
}
if (-not (Test-Path .env)) {
    Copy-Item .env.example .env
    php artisan key:generate
    if ($LASTEXITCODE -ne 0) { exit $LASTEXITCODE }
}
if (-not (Test-Path database\database.sqlite)) { New-Item -ItemType File database\database.sqlite | Out-Null }
php artisan migrate --force
if ($LASTEXITCODE -ne 0) { exit $LASTEXITCODE }
# The router script serves files relative to the working directory, which must be public/.
Set-Location public
php -d upload_max_filesize=1100M -d post_max_size=1200M -d memory_limit=512M -d max_execution_time=0 `
    -S "${Address}:${Port}" ..\vendor\laravel\framework\src\Illuminate\Foundation\resources\server.php
