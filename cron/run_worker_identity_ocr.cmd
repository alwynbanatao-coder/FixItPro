@echo off
setlocal

:: FixItPro - Production Worker Identity OCR Scheduled Task Wrapper
:: Sets the authorization guard in local process scope and invokes the production runner.

cd /d "C:\xampp\htdocs\Skilledworkers2-backup-20261122"

set FIXITPRO_BACKUP_OCR_ACTIVATED=1
set LOG_DIR=C:\xampp\logs\fixitpro_backup
if not exist "%LOG_DIR%" mkdir "%LOG_DIR%"
set LOG_FILE=%LOG_DIR%\ocr_scheduler.log

echo [%date% %time%] Starting FixItPro Backup OCR Batch >> "%LOG_FILE%"

"C:\xampp\php\php.exe" "C:\xampp\htdocs\Skilledworkers2-backup-20261122\cron\worker_identity_ocr.php" --production >> "%LOG_FILE%" 2>&1
set EXIT_CODE=%ERRORLEVEL%

echo [%date% %time%] Completed with exit code %EXIT_CODE% >> "%LOG_FILE%"

endlocal & exit /b %EXIT_CODE%
