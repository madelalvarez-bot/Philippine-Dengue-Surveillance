# ============================================================================
# run_etl.ps1
# Rebuilds all 3 databases (raw -> staging -> dw) from scratch in XAMPP MySQL
# ============================================================================
$ErrorActionPreference = "Stop"
$mysql = "C:\xampp\mysql\bin\mysql.exe"
$root  = Split-Path -Parent $MyInvocation.MyCommand.Path

if (-not (Test-Path $mysql)) {
    throw "MySQL CLI not found at $mysql. Make sure XAMPP is installed."
}

$scripts = @(
    "sql\01_raw_schema.sql",
    "sql\02_staging_schema.sql",
    "sql\03_dw_schema.sql",
    "sql\04_load_raw.sql",
    "sql\05_transform_staging.sql",
    "sql\06_load_dw.sql"
)

foreach ($s in $scripts) {
    $full = Join-Path $root $s
    Write-Host "Running $s..." -ForegroundColor Cyan
    if ($s -eq "sql\04_load_raw.sql") {
        Get-Content $full -Raw | & $mysql --local-infile=1 -u root
    } else {
        Get-Content $full -Raw | & $mysql -u root
    }
    if ($LASTEXITCODE -ne 0) {
        throw "Failed executing $s (exit code $LASTEXITCODE)"
    }
}

Write-Host "`nETL pipeline completed successfully!" -ForegroundColor Green
