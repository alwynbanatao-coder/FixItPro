# FixItPro — Windows Task Scheduler Registration Script
# Staged in DISABLED state per Stage C2 pre-activation restrictions.
#
# Task Name: FixItPro_Backup_Worker_Identity_OCR
# Frequency: Every 5 minutes
# Command:   C:\xampp\htdocs\Skilledworkers2-backup-20261122\cron\run_worker_identity_ocr.cmd
# State:     DISABLED (Requires explicit owner authorization to enable)

$taskName = "FixItPro_Backup_Worker_Identity_OCR"
$xmlPath = Join-Path $PSScriptRoot "FixItPro_Worker_Identity_OCR.xml"

Write-Host "Registering scheduled task '$taskName' from '$xmlPath'..." -ForegroundColor Cyan

if (-not (Test-Path $xmlPath)) {
    Write-Error "Task definition XML missing at $xmlPath"
    exit 1
}

# Create task using XML definition
$proc = Start-Process -FilePath "schtasks.exe" -ArgumentList "/Create", "/TN", "`"$taskName`"", "/XML", "`"$xmlPath`"", "/F" -Wait -PassThru -NoNewWindow
if ($proc.ExitCode -ne 0) {
    Write-Error "Failed to register scheduled task. Exit code: $($proc.ExitCode)"
    exit $proc.ExitCode
}

# Enforce DISABLED state
$procDisable = Start-Process -FilePath "schtasks.exe" -ArgumentList "/Change", "/TN", "`"$taskName`"", "/DISABLE" -Wait -PassThru -NoNewWindow

# Verify task state
Write-Host "`nVerifying scheduled task state:" -ForegroundColor Cyan
& schtasks.exe /Query /TN "$taskName" /FO LIST

Write-Host "`nTask staged successfully in DISABLED state." -ForegroundColor Green
Write-Host "To enable when authorized, run: schtasks /Change /TN `"$taskName`" /ENABLE" -ForegroundColor Yellow

