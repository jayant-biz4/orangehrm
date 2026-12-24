<#
.SYNOPSIS
    Sends attendance punches from the office devices to OrangeHRM, location by location.
.DESCRIPTION
    config.json lists locations; each has one or more sources:
    - etimetracklite: reads punches from the eTimeTrackLite MS Access database (read-only). Punches are picked by
      when eTimeTrackLite downloaded them from the device (DownloadDate), not when they were made, so a punch
      downloaded hours or days late is still sent. Each run re-sends an overlap window (overlapHours). The
      watermark (state-<location>.json) only advances after OrangeHRM accepts every batch.
    - semac: Semac (Chiyu) door controllers, read through their web server; each run sends yesterday and today.
    All punches go to OrangeHRM's device-import endpoint, which ignores punches it already has. A source that
    fails is logged and doesn't stop the others.

    Secrets (OrangeHRM client secret, device passwords) are not in config.json: store each once with
    -SetSecret <name> (as Administrator) and name it in config.json (clientSecretSecret, passwordSecret).

    Run with 32-bit PowerShell: the Access drivers eTimeTrackLite installs are 32-bit.
.PARAMETER Inspect
    Print the database tables, plus the newest rows of the DeviceLogs table and of Employees,
    then exit. Sends nothing to OrangeHRM.
.PARAMETER NoSend
    Read and log every source as usual, send nothing to OrangeHRM and leave the watermarks alone.
.PARAMETER SetSecret
    Prompt for a secret's value and store it, encrypted for this machine, in the registry under that name.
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
    # -Inspect / -ListEmployees: the location whose eTimeTrackLite database to read (default: the first that has one)
    [string]$Location,
    # Store a secret (OrangeHRM client secret, device password) under this name, then exit: prompts for the value,
    # keeps it encrypted for this machine in the registry. Run as Administrator.
    [string]$SetSecret,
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
$legacyStatePath = Join-Path $PSScriptRoot 'state.json'
$logPath = Join-Path $PSScriptRoot 'essl-sync.log'
$SecretKeyPath = 'SOFTWARE\OrangeHRM\EsslSync'
$SecretEntropy = [System.Text.Encoding]::UTF8.GetBytes('OrangeHRM essl-sync')
$accessToken = $null

function Write-Log([string]$message) {
    $line = '{0} {1}' -f (Get-Date).ToString('yyyy-MM-dd HH:mm:ss', $Invariant), $message
    Add-Content -Path $logPath -Value $line
    Write-Output $line
}

# Secrets live outside config.json: in HKLM\SOFTWARE\OrangeHRM\EsslSync (64-bit view, whichever PowerShell
# reads it), each value encrypted with DPAPI for this machine, the key readable by SYSTEM and Administrators only.
# A copied config.json, or a registry export taken to another machine, gives nothing away.
# Off Windows (testing only) a secret is read from the file <ESSL_SYNC_SECRET_DIR>/<name>.
function Open-SecretKey([bool]$writable) {
    $base = [Microsoft.Win32.RegistryKey]::OpenBaseKey([Microsoft.Win32.RegistryHive]::LocalMachine,
        [Microsoft.Win32.RegistryView]::Registry64)
    if ($writable) {
        # Full control on the handle: setting the key's ACL needs WRITE_DAC, which a plain writable handle lacks
        $base.CreateSubKey($SecretKeyPath).Close()
        return $base.OpenSubKey($SecretKeyPath, [Microsoft.Win32.RegistryKeyPermissionCheck]::ReadWriteSubTree,
            [System.Security.AccessControl.RegistryRights]::FullControl)
    }
    return $base.OpenSubKey($SecretKeyPath)
}

function Set-Secret([string]$name) {
    Add-Type -AssemblyName System.Security
    $secure = Read-Host -AsSecureString "Value for secret '$name'"
    $bstr = [System.Runtime.InteropServices.Marshal]::SecureStringToBSTR($secure)
    try {
        $plain = [System.Runtime.InteropServices.Marshal]::PtrToStringBSTR($bstr)
    } finally {
        [System.Runtime.InteropServices.Marshal]::ZeroFreeBSTR($bstr)
    }
    if (-not $plain) {
        throw 'Empty value: nothing stored'
    }
    $protected = [System.Security.Cryptography.ProtectedData]::Protect(
        [System.Text.Encoding]::UTF8.GetBytes($plain), $SecretEntropy,
        [System.Security.Cryptography.DataProtectionScope]::LocalMachine)
    $plain = $null
    $key = Open-SecretKey $true
    try {
        $acl = New-Object System.Security.AccessControl.RegistrySecurity
        $acl.SetAccessRuleProtection($true, $false)
        foreach ($sid in 'S-1-5-18', 'S-1-5-32-544') {
            $acl.AddAccessRule((New-Object System.Security.AccessControl.RegistryAccessRule(
                (New-Object System.Security.Principal.SecurityIdentifier($sid)), 'FullControl',
                'ContainerInherit', 'None', 'Allow')))
        }
        $key.SetAccessControl($acl)
        $key.SetValue($name, [Convert]::ToBase64String($protected))
    } finally {
        $key.Close()
    }
    "Stored secret '$name' (readable by SYSTEM and Administrators on this machine only)"
}

function Get-Secret([string]$name) {
    if ($env:OS -ne 'Windows_NT') {
        $path = Join-Path $env:ESSL_SYNC_SECRET_DIR $name
        return (Get-Content -Path $path -Raw).Trim()
    }
    Add-Type -AssemblyName System.Security
    $key = Open-SecretKey $false
    $value = $null
    if ($key) {
        try {
            $value = $key.GetValue($name)
        } finally {
            $key.Close()
        }
    }
    if (-not $value) {
        throw "Secret '$name' not found: store it with .\essl-sync.ps1 -SetSecret $name (as Administrator)"
    }
    $bytes = [System.Security.Cryptography.ProtectedData]::Unprotect(
        [Convert]::FromBase64String($value), $SecretEntropy,
        [System.Security.Cryptography.DataProtectionScope]::LocalMachine)
    return [System.Text.Encoding]::UTF8.GetString($bytes)
}

# A secret given in config.json: by name (<field>Secret, preferred) or, from older configs, as plain text
function Resolve-Secret($section, [string]$field) {
    $nameField = $field + 'Secret'
    if ($section.$nameField) {
        return Get-Secret $section.$nameField
    }
    if ($section.$field) {
        Write-Log "Warning: '$field' is plain text in config.json; store it with -SetSecret and use '$nameField'" | Out-Host
        return $section.$field
    }
    throw "config.json: '$nameField' missing"
}

# config.json, location by location:
#   { "orangehrm": { "baseUrl", "clientId", "clientSecretSecret", "timezone" },
#     "locations": [ { "name": "Pune", "timezone" (optional),
#                      "etimetracklite": { "dbPath", "overlapHours" },
#                      "semac": [ { "name", "url", "user", "passwordSecret", "ignoreUserIds" } ] } ] }
# The older flat file (baseUrl, clientId, clientSecret, dbPath, timezone, overlapHours) still works: it is read as
# one location, "Pune", with an eTimeTrackLite database.
function Read-Config([string]$path) {
    $raw = Get-Content $path -Raw | ConvertFrom-Json
    if ($null -ne $raw.PSObject.Properties['locations']) {
        if (@($raw.locations).Count -eq 0) {
            throw 'config.json: "locations" is empty'
        }
        return $raw
    }
    return [pscustomobject]@{
        orangehrm = [pscustomobject]@{
            baseUrl = $raw.baseUrl; clientId = $raw.clientId
            clientSecret = $raw.clientSecret; clientSecretSecret = $raw.clientSecretSecret; timezone = $raw.timezone
        }
        locations = @([pscustomobject]@{
            name = 'Pune'
            etimetracklite = [pscustomobject]@{ dbPath = $raw.dbPath; overlapHours = $raw.overlapHours }
        })
    }
}

function Get-LocationTimezone($location) {
    if ($location.timezone) {
        return $location.timezone
    }
    return $config.orangehrm.timezone
}

# eTimeTrackLite watermark, one file per location. The first run after the move to locations picks up the old
# state.json.
function Get-StatePath($location) {
    return Join-Path $PSScriptRoot ('state-{0}.json' -f ($location.name -replace '[^A-Za-z0-9_-]', '_'))
}

function Open-Database([string]$dbPath) {
    $errors = @()
    foreach ($provider in 'Microsoft.ACE.OLEDB.12.0', 'Microsoft.Jet.OLEDB.4.0') {
        # Shared modes only: eTimeTrackLite keeps reading and writing while this connection is open.
        # Some drivers reject the read-only flag, so fall back to the default mode, which is also shared.
        # The script only runs SELECTs either way.
        foreach ($mode in 'Mode=Read|Share Deny None;', 'Mode=Share Deny None;', '') {
            $connection = New-Object System.Data.OleDb.OleDbConnection(
                "Provider=$provider;Data Source=$dbPath;$mode"
            )
            try {
                $connection.Open()
                return $connection
            } catch {
                $errors += "$provider [$mode]: $($_.Exception.Message)"
            }
        }
    }
    throw "Cannot open $dbPath (are you in 32-bit PowerShell?) $($errors -join ' | ')"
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

# One token per run, fetched when the first punches are to be sent
function Get-AccessToken {
    if (-not $script:accessToken) {
        $response = Invoke-RestMethod -Method Post -Uri "$($config.orangehrm.baseUrl)/oauth2/token" -Body @{
            grant_type    = 'client_credentials'
            client_id     = $config.orangehrm.clientId
            client_secret = (Resolve-Secret $config.orangehrm 'clientSecret')
        }
        $script:accessToken = $response.access_token
    }
    return $script:accessToken
}

function New-ImportBody($batch, [string]$timezone, [bool]$presenceOnly) {
    $body = @{ timezone = $timezone; punches = $batch }
    if ($presenceOnly) {
        $body.presenceOnly = $true
    }
    return ($body | ConvertTo-Json -Depth 4 -Compress)
}

function Send-Punches($punches, [string]$timezone, [bool]$presenceOnly, [string]$label) {
    $headers = @{ Authorization = "Bearer $(Get-AccessToken)" }
    for ($i = 0; $i -lt $punches.Count; $i += $BatchSize) {
        $batch = $punches.GetRange($i, [Math]::Min($BatchSize, $punches.Count - $i))
        $body = New-ImportBody $batch $timezone $presenceOnly
        $result = Invoke-RestMethod -Method Post -Uri "$($config.orangehrm.baseUrl)/api/v2/attendance/device-import" `
            -Headers $headers -ContentType 'application/json; charset=utf-8' `
            -Body ([System.Text.Encoding]::UTF8.GetBytes($body))
        Write-Log ('{0}: sent {1} punches: {2}' -f $label, $batch.Count, ($result | ConvertTo-Json -Depth 5 -Compress))
    }
}

# One GET to a Semac (Chiyu) door controller with basic auth. Redirects are not followed: the export answers
# 302 with the file name, and a followed redirect may drop the Authorization header.
function Invoke-SemacGet($device, [string]$password, [string]$path) {
    $request = [System.Net.HttpWebRequest]::Create(($device.url.TrimEnd('/') + '/' + $path))
    $request.AllowAutoRedirect = $false
    $request.Timeout = 60000
    $request.ReadWriteTimeout = 60000
    $pair = [System.Text.Encoding]::ASCII.GetBytes(('{0}:{1}' -f $device.user, $password))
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
function Read-SemacPunches($device, [string]$label, [datetime]$from, [datetime]$to) {
    $password = Resolve-Secret $device 'password'
    $query = 'redirect=UserLog.htm&failure=fail.htm&type=search_user_log&type=0&sel=1&u_id='
    $query += '&even=0' * 5
    foreach ($day in @($from, $to)) {
        $query += '&year={0}&mon={1:00}&day={2:00}' -f ($day.Year - 2000), $day.Month, $day.Day
    }
    $query += '&card=0' * 8
    $query += '&fun_t=1&e_t=0'
    $export = Invoke-SemacGet $device $password ('if.cgi?' + $query)
    if ($export.Status -ne 302 -or -not $export.Location -or $export.Location -notmatch '\.txt$') {
        throw ('export did not answer with a file (HTTP {0}, Location "{1}")' -f $export.Status, $export.Location)
    }
    $file = Invoke-SemacGet $device $password ($export.Location.TrimStart('/'))
    if ($file.Status -ne 200) {
        throw ('could not download {0} (HTTP {1})' -f $export.Location, $file.Status)
    }
    $ignore = @{}
    foreach ($id in @($device.ignoreUserIds)) {
        if ($id) { $ignore[(Get-CodeKey ([string]$id))] = $true }
    }
    $punches = New-Object System.Collections.Generic.List[object]
    $rows = 0
    foreach ($row in ($file.Body | ConvertFrom-Csv)) {
        $rows++
        $empCode = ([string]$row.'User id').Trim()
        if ($ignore.ContainsKey((Get-CodeKey $empCode))) {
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
    Write-Log ('{0}: {1} rows exported for {2:yyyy-MM-dd} to {3:yyyy-MM-dd}, {4} punches to send' -f $label, $rows, $from, $to, $punches.Count) | Out-Host
    return ,$punches
}

if ($SetSecret) {
    Set-Secret $SetSecret
    exit 0
}

$config = Read-Config $ConfigPath
$failed = $false
# Windows PowerShell 5.1 may default to TLS 1.0, which cloud hosts refuse
[Net.ServicePointManager]::SecurityProtocol = [Net.SecurityProtocolType]::Tls12
$runStart = Get-Date
$backfillFrom = $null
if ($BackfillPresenceFrom) {
    $backfillFrom = [datetime]::ParseExact($BackfillPresenceFrom, 'yyyy-MM-dd', $Invariant)
}

if ($Inspect -or $ListEmployees) {
    $loc = @($config.locations | Where-Object {
        $_.etimetracklite -and (-not $Location -or $_.name -eq $Location)
    })[0]
    if (-not $loc) {
        throw 'No location with an eTimeTrackLite database in config.json'
    }
    $connection = Open-Database $loc.etimetracklite.dbPath
    try {
        if ($Inspect) {
            Show-Inspection $connection
        } else {
            Export-Employees $connection
        }
    } finally {
        $connection.Close()
    }
    exit 0
}

# eTimeTrackLite: punches downloaded since the location's last successful sync, less an overlap window
function Sync-Etimetracklite($loc) {
    $source = $loc.etimetracklite
    $label = "$($loc.name) eTimeTrackLite"
    $statePath = Get-StatePath $loc
    $script:skippedRows = 0
    $script:mappedRows = 0
    $script:unmappedCodes = @{}
    if ($backfillFrom) {
        $from = $backfillFrom
    } else {
        if (Test-Path $statePath) {
            $lastSync = [datetime]::Parse((Get-Content $statePath -Raw | ConvertFrom-Json).lastSyncedAt, $Invariant)
        } elseif (Test-Path $legacyStatePath) {
            $lastSync = [datetime]::Parse((Get-Content $legacyStatePath -Raw | ConvertFrom-Json).lastSyncedAt, $Invariant)
        } else {
            $lastSync = $runStart.Date
        }
        $from = $lastSync.AddHours(-[double]$source.overlapHours)
    }
    $connection = Open-Database $source.dbPath
    try {
        $punches = Read-Punches $connection $from $runStart (Get-EmployeeCodeMap $connection)
    } finally {
        $connection.Close()
    }
    Write-Log ('{0}: read {1} punches downloaded from {2:yyyy-MM-dd HH:mm} to {3:yyyy-MM-dd HH:mm}' -f $label, $punches.Count, $from, $runStart)
    if ($punches.Count -gt 0) {
        Write-Log ('{0}: {1} punches sent with their employee code; device numbers not in eTimeTrackLite''s employee list, sent as is: {2}' -f $label, $mappedRows, ((@($unmappedCodes.Keys) | Sort-Object) -join ', '))
    }
    if ($skippedRows -gt 0) {
        Write-Log ('{0}: left out {1} rows with a blank or over-long UserId, or no LogDate' -f $label, $skippedRows)
    }
    if ($NoSend) {
        Write-Log "${label}: NoSend, nothing sent; state left as it was"
        return
    }
    if ($punches.Count -gt 0) {
        Send-Punches $punches (Get-LocationTimezone $loc) ([bool]$backfillFrom) $label
    }
    if ($backfillFrom) {
        Write-Log "${label}: presence back-fill done; state left as it was"
    } else {
        @{ lastSyncedAt = $runStart.ToString('o') } | ConvertTo-Json | Set-Content -Path $statePath
        # The old single state.json is only read once: retire it so no other location falls back to it
        if (Test-Path $legacyStatePath) {
            Move-Item -Path $legacyStatePath -Destination "$legacyStatePath.migrated" -Force
            Write-Log "${label}: state.json moved to state.json.migrated; the watermark is now in $(Split-Path $statePath -Leaf)"
        }
    }
}

# Semac door controllers: each run re-sends the last `days` days (default 7, today included); OrangeHRM ignores
# punches it already has, so no watermark is kept
function Sync-Semac($loc, $device) {
    $label = "$($loc.name) $($device.name)"
    $script:skippedRows = 0
    if ($backfillFrom) {
        $from = $backfillFrom
    } else {
        # Re-sending is harmless, so a few days are sent each time: a PC or device down for a day or two loses nothing
        $days = 7
        if ($device.days) {
            $days = [int]$device.days
        }
        $from = $runStart.Date.AddDays(-($days - 1))
    }
    $punches = Read-SemacPunches $device $label $from $runStart.Date
    if ($skippedRows -gt 0) {
        Write-Log ('{0}: left out {1} rows with a blank or over-long User id, or an unreadable date' -f $label, $skippedRows)
    }
    if ($NoSend) {
        Write-Log ('{0}: NoSend, first punches: {1}' -f $label, (($punches | Select-Object -First 3) | ConvertTo-Json -Compress))
    } elseif ($punches.Count -gt 0) {
        Send-Punches $punches (Get-LocationTimezone $loc) ([bool]$backfillFrom) $label
    }
}

# Every source on its own: one that fails is logged and doesn't stop the others; the run then exits 1
foreach ($loc in @($config.locations)) {
    $jobs = @()
    if ($loc.etimetracklite) {
        $jobs += [pscustomobject]@{ Name = 'eTimeTrackLite'; Device = $null }
    }
    foreach ($device in @($loc.semac)) {
        if ($device) {
            $jobs += [pscustomobject]@{ Name = $device.name; Device = $device }
        }
    }
    foreach ($job in $jobs) {
        try {
            if ($job.Device) {
                Sync-Semac $loc $job.Device
            } else {
                Sync-Etimetracklite $loc
            }
        } catch {
            $body = Get-ErrorBody $_
            $message = "FAILED ($($loc.name) $($job.Name)): $_"
            if ($body) {
                $message += " Response: $body"
            }
            Write-Log $message
            $failed = $true
        }
    }
}
if ($failed) {
    exit 1
}
exit 0
