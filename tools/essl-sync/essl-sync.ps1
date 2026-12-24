<#
.SYNOPSIS
    Sends eTimeTrackLite punch logs to OrangeHRM.
.DESCRIPTION
    Reads punches from the eTimeTrackLite MS Access database (read-only) and POSTs them to the
    OrangeHRM device-import endpoint. Punches are picked by when eTimeTrackLite downloaded them from
    the device (DownloadDate), not when they were made, so a punch downloaded hours or days late is
    still sent. Each run re-sends an overlap window (overlapHours); OrangeHRM ignores punches it
    already has. The sync watermark (state.json) only advances after OrangeHRM accepts every batch.

    Run with 32-bit PowerShell: the Access drivers eTimeTrackLite installs are 32-bit.
.PARAMETER Inspect
    Print the database tables, plus the newest rows of the DeviceLogs table and of Employees,
    then exit. Sends nothing to OrangeHRM.
.PARAMETER ListEmployees
    Write employees.csv (eTimeTrackLite's employee codes, device codes and names) and
    device-users.csv (each device UserId punching in the last two months) next to the script,
    then exit. Sends nothing to OrangeHRM. The files hold employee names: delete them after use.
.NOTES
    Employee codes: the device knows each person by a device user number (DeviceLogs.UserId), which is often not
    their Employee Id. eTimeTrackLite's Employees table links the two (EmployeeCodeInDevice -> EmployeeCode), and
    EmployeeCode is the Employee Id in OrangeHRM's PIM. Each punch is sent with the EmployeeCode of its device
    number; a device number eTimeTrackLite doesn't know, or knows for two different employee codes, is sent as is
    (OrangeHRM then lists it as unknown).
#>
param(
    [string]$ConfigPath = (Join-Path $PSScriptRoot 'config.json'),
    [switch]$Inspect,
    [switch]$ListEmployees,
    # yyyy-MM-dd: send the punches downloaded from that date to now as device presence only (no attendance
    # record is touched), without reading or writing state.json
    [string]$BackfillPresenceFrom,
    # Read and log as usual, send nothing to OrangeHRM and leave state.json alone
    [switch]$NoSend
)

$ErrorActionPreference = 'Stop'
$BatchSize = 500
$skippedRows = 0
$mappedRows = 0
$unmappedCodes = @{}
$Invariant = [System.Globalization.CultureInfo]::InvariantCulture
$config = Get-Content $ConfigPath -Raw | ConvertFrom-Json
$statePath = Join-Path $PSScriptRoot 'state.json'
$logPath = Join-Path $PSScriptRoot 'essl-sync.log'

function Write-Log([string]$message) {
    $line = '{0} {1}' -f (Get-Date).ToString('yyyy-MM-dd HH:mm:ss', $Invariant), $message
    Add-Content -Path $logPath -Value $line
    Write-Output $line
}

function Open-Database {
    $errors = @()
    foreach ($provider in 'Microsoft.ACE.OLEDB.12.0', 'Microsoft.Jet.OLEDB.4.0') {
        # Shared modes only: eTimeTrackLite keeps reading and writing while this connection is open.
        # Some drivers reject the read-only flag, so fall back to the default mode, which is also shared.
        # The script only runs SELECTs either way.
        foreach ($mode in 'Mode=Read|Share Deny None;', 'Mode=Share Deny None;', '') {
            $connection = New-Object System.Data.OleDb.OleDbConnection(
                "Provider=$provider;Data Source=$($config.dbPath);$mode"
            )
            try {
                $connection.Open()
                return $connection
            } catch {
                $errors += "$provider [$mode]: $($_.Exception.Message)"
            }
        }
    }
    throw "Cannot open $($config.dbPath) (are you in 32-bit PowerShell?) $($errors -join ' | ')"
}

function Get-TableNames($connection) {
    $connection.GetSchema('Tables') |
        Where-Object { $_.TABLE_TYPE -eq 'TABLE' } |
        ForEach-Object { $_.TABLE_NAME }
}

# eTimeTrackLite keeps one punch table per month: DeviceLogs_<month>_<year>, e.g. DeviceLogs_12_2026.
# A plain DeviceLogs table also exists and is usually empty; it is read too in case punches wait there.
# A punch read twice does no harm: OrangeHRM only keeps the first and last of the day.
# A punch is stored by the month it was made, but picked by when it was downloaded, so the month
# before $from is read too: a punch made on the 30th may be downloaded on the 1st.
function Get-LogTables($connection, [datetime]$from, [datetime]$to) {
    $existing = Get-TableNames $connection
    $tables = @()
    if ($existing -contains 'DeviceLogs') {
        $tables += 'DeviceLogs'
    }
    $month = (Get-Date -Year $from.Year -Month $from.Month -Day 1).Date.AddMonths(-1)
    while ($month -le $to) {
        $name = 'DeviceLogs_{0}_{1}' -f $month.Month, $month.Year
        if ($existing -contains $name) {
            $tables += $name
        }
        $month = $month.AddMonths(1)
    }
    return $tables
}

# A device number as a lookup key: trimmed, and without leading zeros when it is all digits ('0213' and '213' are one)
function Get-CodeKey([string]$code) {
    $code = $code.Trim()
    if ($code -match '^[0-9]+$') {
        $code = $code.TrimStart('0')
        if ($code -eq '') {
            $code = '0'
        }
    }
    return $code
}

# Device number (key) -> EmployeeCode, from eTimeTrackLite's Employees table. A device number given to two
# different employee codes is left out: its punches go as the device number. Rows of deleted employees
# (EmployeeCode starting with del_) are ignored.
function Get-EmployeeCodeMap($connection) {
    $map = @{}
    $tables = Get-TableNames $connection
    if ($tables -notcontains 'Employees') {
        # Out-Host: whatever a function outputs becomes its result, which must be the map alone
        Write-Log 'No Employees table: punches are sent with the device numbers' | Out-Host
        return ,$map
    }
    $command = $connection.CreateCommand()
    $command.CommandText = 'SELECT TOP 1 * FROM [Employees]'
    $sample = New-Object System.Data.DataTable
    $sample.Load($command.ExecuteReader())
    $columns = $sample.Columns | ForEach-Object { $_.ColumnName }
    if (($columns -notcontains 'EmployeeCode') -or ($columns -notcontains 'EmployeeCodeInDevice')) {
        Write-Log 'Employees has no EmployeeCode / EmployeeCodeInDevice: punches are sent with the device numbers' | Out-Host
        return ,$map
    }
    $command.CommandText = 'SELECT [EmployeeCode], [EmployeeCodeInDevice] FROM [Employees]'
    $reader = $command.ExecuteReader()
    $clashes = @{}
    try {
        while ($reader.Read()) {
            if ($reader['EmployeeCode'] -is [System.DBNull] -or $reader['EmployeeCodeInDevice'] -is [System.DBNull]) {
                continue
            }
            $employeeCode = ([string]$reader['EmployeeCode']).Trim()
            $key = Get-CodeKey ([string]$reader['EmployeeCodeInDevice'])
            if ($employeeCode -eq '' -or $key -eq '') {
                continue
            }
            # eTimeTrackLite keeps deleted employees as del_<code>: they must not clash with the live entry
            if ($employeeCode.StartsWith('del_', [System.StringComparison]::OrdinalIgnoreCase)) {
                continue
            }
            if ($map.ContainsKey($key) -and $map[$key] -ne $employeeCode) {
                $clashes[$key] = $true
            } else {
                $map[$key] = $employeeCode
            }
        }
    } finally {
        $reader.Close()
    }
    foreach ($key in $clashes.Keys) {
        $map.Remove($key)
    }
    if ($clashes.Count -gt 0) {
        Write-Log ('Device numbers given to more than one employee code, sent as is: {0}' -f (($clashes.Keys | Sort-Object) -join ', ')) | Out-Host
    }
    return ,$map
}

function Read-Punches($connection, [datetime]$from, [datetime]$to, $codeMap) {
    $punches = New-Object System.Collections.Generic.List[object]
    foreach ($table in (Get-LogTables $connection $from $to)) {
        $command = $connection.CreateCommand()
        $command.CommandText = "SELECT [UserId], [LogDate] FROM [$table] WHERE [DownloadDate] >= ? AND [DownloadDate] < ?"
        $fromParam = $command.Parameters.Add('@from', [System.Data.OleDb.OleDbType]::Date)
        $fromParam.Value = $from
        $toParam = $command.Parameters.Add('@to', [System.Data.OleDb.OleDbType]::Date)
        $toParam.Value = $to
        $reader = $command.ExecuteReader()
        try {
            while ($reader.Read()) {
                $deviceCode = ([string]$reader['UserId']).Trim()
                $key = Get-CodeKey $deviceCode
                if ($codeMap.ContainsKey($key)) {
                    $empCode = $codeMap[$key]
                    $script:mappedRows++
                } else {
                    $empCode = $deviceCode
                    $script:unmappedCodes[$deviceCode] = $true
                }
                # OrangeHRM refuses a whole batch for one blank or over-long code (HTTP 422): leave such rows out
                if ($empCode -eq '' -or $empCode.Length -gt 50 -or $reader['LogDate'] -is [System.DBNull]) {
                    $script:skippedRows++
                    continue
                }
                $punches.Add([ordered]@{
                    empCode   = $empCode
                    timestamp = ([datetime]$reader['LogDate']).ToString("yyyy-MM-dd'T'HH:mm:ss", $Invariant)
                })
            }
        } finally {
            $reader.Close()
        }
    }
    return ,$punches
}

function Show-Sample($connection, [string]$table, [string]$orderBy) {
    $command = $connection.CreateCommand()
    $command.CommandText = "SELECT COUNT(*) FROM [$table]"
    $count = $command.ExecuteScalar()
    $command.CommandText = "SELECT TOP 10 * FROM [$table]"
    if ($orderBy) {
        $command.CommandText += " ORDER BY $orderBy"
    }
    $rows = New-Object System.Data.DataTable
    $rows.Load($command.ExecuteReader())
    "--- $table ($count rows) ---"
    $rows | Format-Table -AutoSize | Out-String -Width 300
}

function Show-Inspection($connection) {
    $tables = Get-TableNames $connection
    "Tables: $($tables -join ', ')"
    $logTables = Get-LogTables $connection (Get-Date).AddMonths(-1) (Get-Date)
    if ($logTables) {
        foreach ($table in $logTables) {
            Show-Sample $connection $table '[LogDate] DESC'
        }
    } else {
        'No DeviceLogs table, nor DeviceLogs_<month>_<year> for this or last month'
    }
    if ($tables -contains 'Employees') {
        Show-Sample $connection 'Employees' '[EmployeeId] DESC'
    }
}

function Export-Employees($connection) {
    $command = $connection.CreateCommand()
    $command.CommandText = 'SELECT TOP 1 * FROM [Employees]'
    $sample = New-Object System.Data.DataTable
    $sample.Load($command.ExecuteReader())
    $columns = $sample.Columns | ForEach-Object { $_.ColumnName }
    "Employees columns: $($columns -join ', ')"
    # Only the columns needed to match codes: the table also holds personal details
    $wanted = 'EmployeeId', 'EmployeeCode', 'EmployeeCodeInDevice', 'EmployeeName', 'Status', 'DOJ', 'DOC', 'RecordStatus'
    $selected = $wanted | Where-Object { $columns -contains $_ }
    $command.CommandText = "SELECT [$($selected -join '], [')] FROM [Employees]"
    $employees = New-Object System.Data.DataTable
    $employees.Load($command.ExecuteReader())
    $employeesPath = Join-Path $PSScriptRoot 'employees.csv'
    $employees | Select-Object $selected | Export-Csv -Path $employeesPath -NoTypeInformation -Encoding UTF8
    "Wrote $($employees.Rows.Count) employees ($($selected -join ', ')) to $employeesPath"

    $users = @{}
    foreach ($table in (Get-LogTables $connection (Get-Date).AddMonths(-1) (Get-Date))) {
        $command.CommandText = "SELECT [UserId], COUNT(*) AS Punches, MAX([LogDate]) AS LastPunch FROM [$table] GROUP BY [UserId]"
        $reader = $command.ExecuteReader()
        try {
            while ($reader.Read()) {
                $userId = ([string]$reader['UserId']).Trim()
                $last = [datetime]$reader['LastPunch']
                if (-not $users.ContainsKey($userId)) {
                    $users[$userId] = [pscustomobject]@{ UserId = $userId; Punches = 0; LastPunch = $last }
                }
                $users[$userId].Punches += [int]$reader['Punches']
                if ($last -gt $users[$userId].LastPunch) {
                    $users[$userId].LastPunch = $last
                }
            }
        } finally {
            $reader.Close()
        }
    }
    $usersPath = Join-Path $PSScriptRoot 'device-users.csv'
    $users.Values | Sort-Object UserId |
        Select-Object UserId, Punches, @{ n = 'LastPunch'; e = { $_.LastPunch.ToString('yyyy-MM-dd HH:mm', $Invariant) } } |
        Export-Csv -Path $usersPath -NoTypeInformation -Encoding UTF8
    "Wrote $($users.Count) device users to $usersPath"
}

# The response body of a failed request: OrangeHRM puts the reason there (e.g. which parameter is invalid)
function Get-ErrorBody($errorRecord) {
    if ($errorRecord.ErrorDetails -and $errorRecord.ErrorDetails.Message) {
        return $errorRecord.ErrorDetails.Message
    }
    $response = $errorRecord.Exception.Response
    if ($response) {
        try {
            $reader = New-Object System.IO.StreamReader($response.GetResponseStream())
            return $reader.ReadToEnd()
        } catch {
            return ''
        }
    }
    return ''
}

function Get-AccessToken {
    $response = Invoke-RestMethod -Method Post -Uri "$($config.baseUrl)/oauth2/token" -Body @{
        grant_type    = 'client_credentials'
        client_id     = $config.clientId
        client_secret = $config.clientSecret
    }
    return $response.access_token
}

function New-ImportBody($batch, [bool]$presenceOnly) {
    $body = @{ timezone = $config.timezone; punches = $batch }
    if ($presenceOnly) {
        $body.presenceOnly = $true
    }
    return ($body | ConvertTo-Json -Depth 4 -Compress)
}

function Send-Punches([string]$token, $punches, [bool]$presenceOnly = $false) {
    $headers = @{ Authorization = "Bearer $token" }
    for ($i = 0; $i -lt $punches.Count; $i += $BatchSize) {
        $batch = $punches.GetRange($i, [Math]::Min($BatchSize, $punches.Count - $i))
        $body = New-ImportBody $batch $presenceOnly
        $result = Invoke-RestMethod -Method Post -Uri "$($config.baseUrl)/api/v2/attendance/device-import" `
            -Headers $headers -ContentType 'application/json; charset=utf-8' `
            -Body ([System.Text.Encoding]::UTF8.GetBytes($body))
        Write-Log ('Sent {0} punches: {1}' -f $batch.Count, ($result | ConvertTo-Json -Depth 5 -Compress))
    }
}

# One GET to a Semac (Chiyu) door controller with basic auth. Redirects are not followed: the export answers
# 302 with the file name, and a followed redirect may drop the Authorization header.
function Invoke-SemacGet($device, [string]$path) {
    $request = [System.Net.HttpWebRequest]::Create(($device.url.TrimEnd('/') + '/' + $path))
    $request.AllowAutoRedirect = $false
    $request.Timeout = 60000
    $pair = [System.Text.Encoding]::ASCII.GetBytes(('{0}:{1}' -f $device.user, $device.password))
    $request.Headers['Authorization'] = 'Basic ' + [Convert]::ToBase64String($pair)
    $response = $request.GetResponse()
    try {
        $reader = New-Object System.IO.StreamReader($response.GetResponseStream(), [System.Text.Encoding]::UTF8)
        return [pscustomobject]@{
            Status   = [int]$response.StatusCode
            Location = $response.Headers['Location']
            Body     = $reader.ReadToEnd()
        }
    } finally {
        $response.Close()
    }
}

# Punches made from $from to $to (dates, both included) as exported by the device's Access Log page
# (all users, all events, text export): "No.,User id,User name,Card No,Date,Time,IN/OUT,Door".
# The device's IN/OUT is ignored: OrangeHRM works out punch in and out from the times.
function Read-SemacPunches($device, [datetime]$from, [datetime]$to) {
    $query = 'redirect=UserLog.htm&failure=fail.htm&type=search_user_log&type=0&sel=1&u_id='
    $query += '&even=0' * 5
    foreach ($day in @($from, $to)) {
        $query += '&year={0}&mon={1:00}&day={2:00}' -f ($day.Year - 2000), $day.Month, $day.Day
    }
    $query += '&card=0' * 8
    $query += '&fun_t=1&e_t=0'
    $export = Invoke-SemacGet $device ('if.cgi?' + $query)
    if ($export.Status -ne 302 -or -not $export.Location -or $export.Location -notmatch '\.txt$') {
        throw ('{0}: export did not answer with a file (HTTP {1}, Location "{2}")' -f $device.name, $export.Status, $export.Location)
    }
    $file = Invoke-SemacGet $device ($export.Location.TrimStart('/'))
    if ($file.Status -ne 200) {
        throw ('{0}: could not download {1} (HTTP {2})' -f $device.name, $export.Location, $file.Status)
    }
    $ignore = @{}
    foreach ($id in @($device.ignoreUserIds)) {
        if ($id) { $ignore[[string]$id] = $true }
    }
    $punches = New-Object System.Collections.Generic.List[object]
    $rows = 0
    foreach ($row in ($file.Body | ConvertFrom-Csv)) {
        $rows++
        $empCode = ([string]$row.'User id').Trim()
        if ($ignore.ContainsKey($empCode)) {
            continue
        }
        $time = [datetime]::MinValue
        $parsed = [datetime]::TryParseExact(('{0} {1}' -f $row.Date, $row.Time).Trim(), 'MM/dd/yyyy HH:mm:ss',
            $Invariant, [System.Globalization.DateTimeStyles]::None, [ref]$time)
        if ($empCode -eq '' -or $empCode.Length -gt 50 -or -not $parsed) {
            $script:skippedRows++
            continue
        }
        $punches.Add([ordered]@{
            empCode   = $empCode
            timestamp = $time.ToString("yyyy-MM-dd'T'HH:mm:ss", $Invariant)
        })
    }
    Write-Log ('{0}: {1} rows exported for {2:yyyy-MM-dd} to {3:yyyy-MM-dd}, {4} punches to send' -f $device.name, $rows, $from, $to, $punches.Count) | Out-Host
    return ,$punches
}

$failed = $false
# Windows PowerShell 5.1 may default to TLS 1.0, which cloud hosts refuse
[Net.ServicePointManager]::SecurityProtocol = [Net.SecurityProtocolType]::Tls12
$runStart = Get-Date
try {
    $connection = Open-Database
    try {
        if ($Inspect) {
            Show-Inspection $connection
            exit 0
        }
        if ($ListEmployees) {
            Export-Employees $connection
            exit 0
        }
        if ($BackfillPresenceFrom) {
            $from = [datetime]::ParseExact($BackfillPresenceFrom, 'yyyy-MM-dd', $Invariant)
        } elseif (Test-Path $statePath) {
            $lastSync = [datetime]::Parse((Get-Content $statePath -Raw | ConvertFrom-Json).lastSyncedAt, $Invariant)
        } else {
            $lastSync = $runStart.Date
        }
        if (-not $BackfillPresenceFrom) {
            $from = $lastSync.AddHours(-[double]$config.overlapHours)
        }
        $punches = Read-Punches $connection $from $runStart (Get-EmployeeCodeMap $connection)
    } finally {
        $connection.Close()
    }

    Write-Log ('Read {0} punches downloaded from {1:yyyy-MM-dd HH:mm} to {2:yyyy-MM-dd HH:mm}' -f $punches.Count, $from, $runStart)
    if ($punches.Count -gt 0) {
        Write-Log ('{0} punches sent with their employee code; device numbers not in eTimeTrackLite''s employee list, sent as is: {1}' -f $mappedRows, ((@($unmappedCodes.Keys) | Sort-Object) -join ', '))
    }
    if ($skippedRows -gt 0) {
        Write-Log ('Left out {0} rows with a blank or over-long UserId, or no LogDate' -f $skippedRows)
    }
    if ($NoSend) {
        Write-Log 'NoSend: nothing sent to OrangeHRM; state.json left as it was'
    } else {
        if ($punches.Count -gt 0) {
            Send-Punches (Get-AccessToken) $punches ([bool]$BackfillPresenceFrom)
        }
        if ($BackfillPresenceFrom) {
            Write-Log 'Presence back-fill done; state.json left as it was'
        } else {
            @{ lastSyncedAt = $runStart.ToString('o') } | ConvertTo-Json | Set-Content -Path $statePath
        }
    }
} catch {
    $body = Get-ErrorBody $_
    if ($body) {
        Write-Log "FAILED: $_ Response: $body"
    } else {
        Write-Log "FAILED: $_"
    }
    $failed = $true
}

# Semac door controllers (e.g. Indore), config "semacDevices": each run re-sends yesterday and today, and
# OrangeHRM ignores punches it already has, so no watermark is kept. A device that fails doesn't stop the
# others or the eSSL sync above.
foreach ($device in @($config.semacDevices)) {
    if (-not $device) {
        continue
    }
    try {
        if ($BackfillPresenceFrom) {
            $from = [datetime]::ParseExact($BackfillPresenceFrom, 'yyyy-MM-dd', $Invariant)
        } else {
            $from = $runStart.Date.AddDays(-1)
        }
        $punches = Read-SemacPunches $device $from $runStart.Date
        if ($NoSend) {
            Write-Log ('{0}: NoSend, first punches: {1}' -f $device.name, (($punches | Select-Object -First 3) | ConvertTo-Json -Compress))
        } elseif ($punches.Count -gt 0) {
            Send-Punches (Get-AccessToken) $punches ([bool]$BackfillPresenceFrom)
        }
    } catch {
        $body = Get-ErrorBody $_
        if ($body) {
            Write-Log "FAILED ($($device.name)): $_ Response: $body"
        } else {
            Write-Log "FAILED ($($device.name)): $_"
        }
        $failed = $true
    }
}
if ($failed) {
    exit 1
}
exit 0
