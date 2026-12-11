# Registers essl-sync.ps1 as a Windows scheduled task:
# Monday to Friday, every 15 minutes from 08:00 to 22:00, as SYSTEM, in 32-bit PowerShell.
# Run once, in PowerShell as Administrator, from this folder.
$script = Join-Path $PSScriptRoot 'essl-sync.ps1'
$action = New-ScheduledTaskAction `
    -Execute "$env:SystemRoot\SysWOW64\WindowsPowerShell\v1.0\powershell.exe" `
    -Argument "-NoProfile -ExecutionPolicy Bypass -File `"$script`""

$trigger = New-ScheduledTaskTrigger -Weekly -DaysOfWeek Monday, Tuesday, Wednesday, Thursday, Friday -At 08:00
# A weekly trigger can't repeat by itself; borrow the repetition of a one-time trigger.
# 14h 1m so the 22:00 run is included.
$trigger.Repetition = (New-ScheduledTaskTrigger -Once -At 08:00 `
    -RepetitionInterval (New-TimeSpan -Minutes 15) `
    -RepetitionDuration (New-TimeSpan -Hours 14 -Minutes 1)).Repetition

$settings = New-ScheduledTaskSettingsSet -MultipleInstances IgnoreNew -StartWhenAvailable `
    -ExecutionTimeLimit (New-TimeSpan -Minutes 10)

Register-ScheduledTask -TaskName 'OrangeHRM eSSL sync' -Action $action -Trigger $trigger `
    -Settings $settings -User 'NT AUTHORITY\SYSTEM' -RunLevel Highest -Force
