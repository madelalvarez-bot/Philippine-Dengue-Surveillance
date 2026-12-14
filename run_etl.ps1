# ============================================================================
# run_etl.ps1
# Rebuilds all 3 databases (raw -> staging -> dw) from scratch on ANY PC
# ============================================================================
$ErrorActionPreference = "Stop"
$mysql = "C:\xampp\mysql\bin\mysql.exe"
$root  = Split-Path -Parent $MyInvocation.MyCommand.Path
$rootSlash = $root -replace '\\', '/'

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
    $sqlText = Get-Content $full -Raw
    if ($s -eq "sql\04_load_raw.sql") {
        # Replace hardcoded author path with the current project folder on this PC
        $sqlText = $sqlText.Replace(
            "C:/Users/Welmar/Documents/Dengue/Philippine-Dengue-Surveillance",
            $rootSlash
        )
        $sqlText | & $mysql --local-infile=1 -u root
    } else {
        $sqlText | & $mysql -u root
    }
    if ($LASTEXITCODE -ne 0) {
        throw "Failed executing $s (exit code $LASTEXITCODE)"
    }
}

Write-Host "`nETL pipeline completed successfully!" -ForegroundColor Green
