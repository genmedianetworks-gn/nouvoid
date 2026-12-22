<#
  Menyiapkan role dan database PostgreSQL lokal untuk apps/api.
  Membuat role `nouvoid`, database `nouvoid` dan `nouvoid_test`, lalu menulis
  password acak ke apps/api/.env (tidak di-commit). Aman dijalankan ulang.

  psql akan meminta password superuser PostgreSQL Anda. Skrip tidak menyimpannya.
#>
param(
    [string]$DbHost = '127.0.0.1',
    [int]$Port = 5432,
    [string]$SuperUser = 'postgres'
)

$ErrorActionPreference = 'Stop'
$api = Join-Path $PSScriptRoot '..\apps\api'
$envFile = Join-Path $api '.env'

$psql = (Get-Command psql -ErrorAction SilentlyContinue).Source
if (-not $psql) {
    $psql = Get-ChildItem 'C:\Program Files\PostgreSQL\*\bin\psql.exe' -ErrorAction SilentlyContinue |
        Sort-Object { [int]$_.Directory.Parent.Name } -Descending |
        Select-Object -First 1 -ExpandProperty FullName
}
if (-not $psql) { throw 'psql tidak ditemukan. Pasang PostgreSQL atau tambahkan folder bin ke PATH.' }

if (-not (Test-Path $envFile)) { Copy-Item (Join-Path $api '.env.example') $envFile }
$lines = Get-Content $envFile

$password = ($lines | Where-Object { $_ -match '^DB_PASSWORD=(.+)$' } | ForEach-Object { $Matches[1] } | Select-Object -First 1)
if (-not $password) {
    $password = -join ((48..57) + (65..90) + (97..122) | Get-Random -Count 32 | ForEach-Object { [char]$_ })
}
if ($password -notmatch '^[A-Za-z0-9]+$') { throw 'DB_PASSWORD di apps/api/.env hanya boleh huruf dan angka untuk skrip ini.' }

$sql = @"
\set ON_ERROR_STOP on
SELECT 'CREATE ROLE nouvoid LOGIN' WHERE NOT EXISTS (SELECT FROM pg_roles WHERE rolname = 'nouvoid') \gexec
ALTER ROLE nouvoid LOGIN PASSWORD '$password';
SELECT 'CREATE DATABASE nouvoid OWNER nouvoid' WHERE NOT EXISTS (SELECT FROM pg_database WHERE datname = 'nouvoid') \gexec
SELECT 'CREATE DATABASE nouvoid_test OWNER nouvoid' WHERE NOT EXISTS (SELECT FROM pg_database WHERE datname = 'nouvoid_test') \gexec
"@

$tmp = New-TemporaryFile
try {
    Set-Content -Path $tmp -Value $sql -Encoding ascii
    & $psql -h $DbHost -p $Port -U $SuperUser -d postgres -q -f $tmp.FullName
    if ($LASTEXITCODE -ne 0) { throw "psql gagal (kode $LASTEXITCODE)." }
}
finally {
    Remove-Item $tmp -Force
}

$values = @{ DB_HOST = $DbHost; DB_PORT = "$Port"; DB_PASSWORD = $password }
$lines = $lines | ForEach-Object {
    $key = ($_ -split '=', 2)[0]
    if ($values.ContainsKey($key)) { "$key=$($values[$key])" } else { $_ }
}
[IO.File]::WriteAllLines($envFile, [string[]]$lines)

Write-Host 'Selesai. Lanjutkan: cd apps/api; php artisan migrate'
