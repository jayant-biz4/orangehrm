# Registers essl-sync.ps1 as a Windows scheduled task:
# Every day, every 15 minutes from 08:00 to 23:15, as SYSTEM, in 32-bit PowerShell.
# Weekends too, so weekend punches show the same day; until 23:15, before WFO's nightly evaluation at 23:30.
# Run once, in PowerShell as Administrator, from this folder.
$script = Join-Path $PSScriptRoot 'essl-sync.ps1'
$action = New-ScheduledTaskAction `
    -Execute "$env:SystemRoot\SysWOW64\WindowsPowerShell\v1.0\powershell.exe" `
    -Argument "-NoProfile -ExecutionPolicy Bypass -File `"$script`""

$trigger = New-ScheduledTaskTrigger -Daily -At 08:00
# A daily trigger can't repeat by itself; borrow the repetition of a one-time trigger.
# 15h 16m so the 23:15 run is included.
$trigger.Repetition = (New-ScheduledTaskTrigger -Once -At 08:00 `
    -RepetitionInterval (New-TimeSpan -Minutes 15) `
    -RepetitionDuration (New-TimeSpan -Hours 15 -Minutes 16)).Repetition

$settings = New-ScheduledTaskSettingsSet -MultipleInstances IgnoreNew -StartWhenAvailable `
    -ExecutionTimeLimit (New-TimeSpan -Minutes 10)

Register-ScheduledTask -TaskName 'OrangeHRM eSSL sync' -Action $action -Trigger $trigger `
    -Settings $settings -User 'NT AUTHORITY\SYSTEM' -RunLevel Highest -Force
