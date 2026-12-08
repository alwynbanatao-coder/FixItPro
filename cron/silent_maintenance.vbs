Set WshShell = CreateObject("WScript.Shell") 
WScript.Quit WshShell.Run("C:\xampp\php\php.exe -f C:\xampp\htdocs\Skilledworkers2-backup-20261122\cron\expire_bookings.php", 0, True) 
