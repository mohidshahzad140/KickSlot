# Drops and recreates the dev database kickslot, then loads schema + seed + demo bookings.
$mysql = 'C:\xampp\mysql\bin\mysql.exe'
$root = Split-Path -Parent $PSScriptRoot
& $mysql -u root -e 'DROP DATABASE IF EXISTS kickslot; CREATE DATABASE kickslot CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;'
if ($LASTEXITCODE -ne 0) { exit 1 }
foreach ($f in 'schema.sql', 'seed.sql', 'demo-bookings.sql') {
    $path = Join-Path $root "sql\$f"
    & $mysql -u root --default-character-set=utf8mb4 kickslot -e "source $($path -replace '\\','/')"
    if ($LASTEXITCODE -ne 0) { exit 1 }
}
Write-Host 'kickslot dev DB reset.'
