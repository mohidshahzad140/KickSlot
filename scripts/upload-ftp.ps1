# Uploads deploy\site to a host over FTP, then opens the one-time installer.
# Run from the project folder after: C:\xampp\php\php.exe scripts\build-deploy.php --free
#   powershell -ExecutionPolicy Bypass -File scripts\upload-ftp.ps1
# Updates by default: the database is left alone. Add -Install only for a first install (it uploads the
# one-time installer and opens it, which REPLACES the whole database with the seed data).
# It asks for the hosting password (on InfinityFree, FTP and MySQL share it) and writes it only into the uploaded config.
param(
    [string]$FtpHost = 'ftpupload.net',
    [Parameter(Mandatory)][string]$User,
    [string]$Remote = 'htdocs',
    [Parameter(Mandatory)][string]$Site,
    [switch]$Install
)
$ErrorActionPreference = 'Stop'
$root = Split-Path -Parent $PSScriptRoot
$src = Join-Path $root 'deploy\site'
if (-not (Test-Path $src)) { throw 'deploy\site is missing. Run: C:\xampp\php\php.exe scripts\build-deploy.php --free' }

$sec = Read-Host -AsSecureString "Hosting password for $User (from the panel's FTP Details page)"
$pass = [Runtime.InteropServices.Marshal]::PtrToStringAuto([Runtime.InteropServices.Marshal]::SecureStringToBSTR($sec))

# Config with the password filled in, kept in a temp file that is deleted at the end.
$cfgPath = Join-Path $src 'config\config.php'
$tmpCfg = [IO.Path]::GetTempFileName()
$escaped = $pass.Replace('\', '\\').Replace("'", "\'")
[IO.File]::WriteAllText($tmpCfg, ([IO.File]::ReadAllText($cfgPath)).Replace('PASTE_MYSQL_PASSWORD_HERE', $escaped))

$files = Get-ChildItem -Path $src -Recurse -File -Force
if (-not $Install) { $files = @($files | Where-Object { $_.Name -notlike 'install-*.php' -and $_.Name -ne 'kickslot.sql' }) }
Write-Host "Uploading $($files.Count) files to $FtpHost/$Remote ..."
try {
    for ($i = 0; $i -lt $files.Count; $i += 30) {
        $cargs = @('-sS', '--ftp-create-dirs', '--retry', '3', '-u', "${User}:$pass")
        foreach ($f in $files[$i..([Math]::Min($i + 29, $files.Count - 1))]) {
            $rel = $f.FullName.Substring($src.Length + 1).Replace('\', '/')
            $local = if ($rel -eq 'config/config.php') { $tmpCfg } else { $f.FullName }
            $cargs += @('-T', $local, "ftp://$FtpHost/$Remote/$rel")
        }
        & curl.exe @cargs
        if ($LASTEXITCODE -ne 0) { throw "FTP upload failed (curl exit $LASTEXITCODE). Check the password and try again." }
        Write-Host ("  {0} / {1}" -f [Math]::Min($i + 30, $files.Count), $files.Count)
    }
} finally {
    Remove-Item $tmpCfg -Force -ErrorAction SilentlyContinue
}

if (-not $Install) { Write-Host "Upload done (database untouched). Site: $Site/"; exit 0 }
$installer = (Get-Content (Join-Path $root 'deploy\INSTALLER.txt') -TotalCount 1).Trim()
Write-Host "Upload done. Opening the installer: $Site/$installer"
Start-Process "$Site/$installer"
