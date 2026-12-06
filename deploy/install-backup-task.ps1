<#
.SYNOPSIS
    Schedules the MEL System nightly backup (deploy\backup.php) on this server.
    Run once, in PowerShell as Administrator:
        powershell -ExecutionPolicy Bypass -File C:\xampp\htdocs\mel_system\deploy\install-backup-task.ps1 [-At 01:30]

    The task runs as SYSTEM, daily at -At, for up to 4 hours. Output is appended to
    C:\ProgramData\MEL-Sync\backup.log. Results also show on Admin > Backups, and super admins
    are emailed if a backup fails (when email notifications are set up).

    Before the first run:
      - If the web app uses its least-privilege database account, the administrator account must be
        in C:\ProgramData\MEL-Sync\db-admin.ini (create_app_db_user.php --write-config does this).
      - Set BACKUP_DIR (and ideally BACKUP_COPY_DIR, a folder on another server) in config.local.php.
      - Run one backup by hand and store the printed backup key OFF the server.
#>
param([string]$At = '01:30', [string]$AppPath = 'C:\xampp\htdocs\mel_system', [string]$PhpExe = 'C:\xampp\php\php.exe')

$principal = New-Object Security.Principal.WindowsPrincipal([Security.Principal.WindowsIdentity]::GetCurrent())
if (-not $principal.IsInRole([Security.Principal.WindowsBuiltInRole]::Administrator)) {
    Write-Error 'Run this in PowerShell as Administrator.'; exit 1
}
if (-not (Test-Path $PhpExe)) { Write-Error "PHP not found at $PhpExe"; exit 1 }

$logDir = Join-Path $env:ProgramData 'MEL-Sync'
New-Item -ItemType Directory -Force $logDir | Out-Null
$log = Join-Path $logDir 'backup.log'
$script = Join-Path $AppPath 'deploy\backup.php'
# cmd /c so the PHP output (and errors) are appended to the log file.
$cmd = "/c `"`"$PhpExe`" `"$script`" >> `"$log`" 2>&1`""

$taskName = 'MEL System - Nightly backup'
$action = New-ScheduledTaskAction -Execute 'cmd.exe' -Argument $cmd -WorkingDirectory $AppPath
$trigger = New-ScheduledTaskTrigger -Daily -At $At
$settings = New-ScheduledTaskSettingsSet -MultipleInstances IgnoreNew -ExecutionTimeLimit (New-TimeSpan -Hours 4) -StartWhenAvailable
$system = New-ScheduledTaskPrincipal -UserId 'SYSTEM' -LogonType ServiceAccount -RunLevel Highest
Register-ScheduledTask -TaskName $taskName -Action $action -Trigger $trigger -Settings $settings -Principal $system -Force | Out-Null
Write-Host "Scheduled task '$taskName' runs daily at $At (log: $log)."
Write-Host "Run it now:  Start-ScheduledTask '$taskName'"
