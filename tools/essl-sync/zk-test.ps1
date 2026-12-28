<#
  zk-test.ps1 - read-only test: reads the attendance log straight from one eSSL (ZKTeco) device over TCP 4370
  and prints what it finds. Sends only: connect, read sizes, read attendance log, exit. Writes nothing to the
  device, sends nothing to OrangeHRM.

  Usage (eTimeTrackLite's auto-download closed first: the device takes one connection at a time):
    powershell -NoProfile -ExecutionPolicy Bypass -File .\zk-test.ps1 -Ip 192.168.1.202
    powershell -NoProfile -ExecutionPolicy Bypass -File .\zk-test.ps1 -Ip 192.168.1.202 -Days 3 -Show 30
    powershell -NoProfile -ExecutionPolicy Bypass -File .\zk-test.ps1 -Ip 192.168.1.201 -Protocol udp
#>
param(
    [Parameter(Mandatory = $true)][string]$Ip,
    [int]$Port = 4370,
    [uint32]$CommKey = 0,
    [ValidateSet('tcp', 'udp')][string]$Protocol = 'tcp',
    [int]$Days = 2,
    [int]$Show = 20
)
$ErrorActionPreference = 'Stop'

$ZkCmd = @{
    Connect = 1000; Exit = 1001; Auth = 1102; AckOk = 2000; AckError = 2001; AckUnauth = 2005
    PrepareData = 1500; Data = 1501; FreeData = 1502; PrepareBuffer = 1503; ReadBuffer = 1504
    GetFreeSizes = 50; AttLogRrq = 13
}
# Largest buffer read asked for at once: over TCP and over UDP (pyzk's sizes)
$ZkMaxChunk = @{ tcp = 0xFFC0; udp = 16KB }

function Get-ZkChecksum([byte[]]$packet) {
    $sum = 0
    for ($i = 0; $i + 1 -lt $packet.Length; $i += 2) {
        $sum += [BitConverter]::ToUInt16($packet, $i)
        if ($sum -gt 65535) { $sum -= 65535 }
    }
    if ($packet.Length % 2) { $sum += $packet[$packet.Length - 1] }
    while ($sum -gt 65535) { $sum -= 65535 }
    $checksum = 65534 - $sum
    if ($checksum -lt 0) { $checksum += 65535 }
    return $checksum
}

function Read-ZkExact($stream, [int]$count) {
    $buffer = New-Object byte[] $count
    $read = 0
    while ($read -lt $count) {
        $n = $stream.Read($buffer, $read, $count - $read)
        if ($n -le 0) {
            throw 'device closed the connection'
        }
        $read += $n
    }
    return ,$buffer
}

function Send-ZkPacket($session, [int]$command, [byte[]]$data) {
    if (-not $data) { $data = [byte[]]@() }
    # As the devices (and pyzk) expect: the checksum is taken over the previous reply id, the packet carries
    # the next one. A packet with any other checksum is dropped without an answer.
    $body = New-Object byte[] (8 + $data.Length)
    [BitConverter]::GetBytes([uint16]$command).CopyTo($body, 0)
    [BitConverter]::GetBytes([uint16]$session.Id).CopyTo($body, 4)
    [BitConverter]::GetBytes([uint16]$session.Reply).CopyTo($body, 6)
    $data.CopyTo($body, 8)
    [BitConverter]::GetBytes([uint16](Get-ZkChecksum $body)).CopyTo($body, 2)
    $session.Reply = ($session.Reply + 1) % 65535
    [BitConverter]::GetBytes([uint16]$session.Reply).CopyTo($body, 6)
    if ($session.Udp) {
        # UDP: one datagram per packet, without the TCP header
        [void]$session.Udp.Send($body, $body.Length)
        return
    }
    $packet = New-Object byte[] (8 + $body.Length)
    ([byte[]](0x50, 0x50, 0x82, 0x7D)).CopyTo($packet, 0)
    [BitConverter]::GetBytes([uint32]$body.Length).CopyTo($packet, 4)
    $body.CopyTo($packet, 8)
    $session.Stream.Write($packet, 0, $packet.Length)
}

function Receive-ZkPacket($session) {
    if ($session.Udp) {
        $remote = New-Object System.Net.IPEndPoint ([System.Net.IPAddress]::Any, 0)
        try {
            $body = $session.Udp.Receive([ref]$remote)
        } catch {
            throw 'no answer from the device (UDP)'
        }
        if ($body.Length -lt 8) {
            throw "unexpected reply length $($body.Length)"
        }
        return ConvertFrom-ZkBody $body
    }
    $header = Read-ZkExact $session.Stream 8
    if ($header[0] -ne 0x50 -or $header[1] -ne 0x50 -or $header[2] -ne 0x82 -or $header[3] -ne 0x7D) {
        throw 'unexpected reply (not a ZK TCP packet)'
    }
    $length = [BitConverter]::ToUInt32($header, 4)
    if ($length -lt 8 -or $length -gt 16MB) {
        throw "unexpected reply length $length"
    }
    return ConvertFrom-ZkBody (Read-ZkExact $session.Stream ([int]$length))
}

function ConvertFrom-ZkBody([byte[]]$body) {
    $data = New-Object byte[] ($body.Length - 8)
    [Array]::Copy($body, 8, $data, 0, $data.Length)
    return [pscustomobject]@{
        Command = [BitConverter]::ToUInt16($body, 0)
        Session = [BitConverter]::ToUInt16($body, 4)
        Reply   = [BitConverter]::ToUInt16($body, 6)
        Data    = $data
    }
}

function Invoke-ZkCommand($session, [int]$command, [byte[]]$data) {
    Send-ZkPacket $session $command $data
    $reply = Receive-ZkPacket $session
    $session.Reply = $reply.Reply
    return $reply
}

# The data of one buffered read: sent whole (Data), or announced (PrepareData) then sent in Data packets and
# closed with AckOk
function Receive-ZkData($session, $first) {
    if ($first.Command -eq $ZkCmd.Data) {
        return ,$first.Data
    }
    if ($first.Command -ne $ZkCmd.PrepareData) {
        throw "unexpected reply $($first.Command) to a data read"
    }
    $size = [BitConverter]::ToUInt32($first.Data, 0)
    $collected = New-Object System.IO.MemoryStream
    while ($collected.Length -lt $size) {
        $packet = Receive-ZkPacket $session
        if ($packet.Command -ne $ZkCmd.Data) {
            throw "unexpected reply $($packet.Command) while receiving data"
        }
        $collected.Write($packet.Data, 0, $packet.Data.Length)
    }
    $done = Receive-ZkPacket $session
    if ($done.Command -ne $ZkCmd.AckOk) {
        throw "unexpected reply $($done.Command) after data"
    }
    return ,$collected.ToArray()
}

# The Comm Key as the device wants it after an unauthorised connect: the key's bits reversed, plus the session id,
# scrambled with "ZKSO" and a tick count (pyzk's make_commkey, from the vendor's commpro.c MakeKey)
function Get-ZkCommKey([uint32]$key, [int]$sessionId) {
    [uint64]$k = 0
    for ($i = 0; $i -lt 32; $i++) {
        $k = $k -shl 1
        if ($key -band ([uint32]1 -shl $i)) { $k = $k -bor 1 }
    }
    $k = ($k + $sessionId) -band 0xFFFFFFFF
    $b = [BitConverter]::GetBytes([uint32]$k)
    $b = [byte[]]@(($b[0] -bxor 0x5A), ($b[1] -bxor 0x4B), ($b[2] -bxor 0x53), ($b[3] -bxor 0x4F))
    $b = [byte[]]@($b[2], $b[3], $b[0], $b[1])
    $ticks = 50
    return ,([byte[]]@(($b[0] -bxor $ticks), ($b[1] -bxor $ticks), $ticks, ($b[3] -bxor $ticks)))
}

# A device timestamp: seconds packed as ((((year-2000)*12 + month-1)*31 + day-1)*24 + hour)*60 + minute)*60 + second
function ConvertFrom-ZkTime([uint32]$t) {
    $second = $t % 60; $t = [math]::Floor($t / 60)
    $minute = $t % 60; $t = [math]::Floor($t / 60)
    $hour = $t % 24; $t = [math]::Floor($t / 24)
    $day = $t % 31 + 1; $t = [math]::Floor($t / 31)
    $month = $t % 12 + 1; $t = [math]::Floor($t / 12)
    return New-Object datetime ([int]$t + 2000), ([int]$month), ([int]$day), ([int]$hour), ([int]$minute), ([int]$second)
}

# Every punch stored on the device: @{ UserId; Time }. Read-only.
function Read-ZkAttendance($device) {
    $port = 4370
    if ($device.port) { $port = [int]$device.port }
    # Older devices answer only over UDP: "protocol": "udp" on the device entry
    $protocol = 'tcp'
    if ($device.protocol) { $protocol = ([string]$device.protocol).ToLowerInvariant() }
    if ($protocol -eq 'udp') {
        $client = New-Object System.Net.Sockets.UdpClient
        $client.Client.ReceiveTimeout = 10000
        $client.Connect($device.ip, $port)
        $session = [pscustomobject]@{ Udp = $client; Stream = $null; Id = 0; Reply = 65534 }
    } elseif ($protocol -eq 'tcp') {
        $client = New-Object System.Net.Sockets.TcpClient
        $connect = $client.BeginConnect($device.ip, $port, $null, $null)
        if (-not $connect.AsyncWaitHandle.WaitOne(10000)) {
            $client.Close()
            throw "no answer from $($device.ip):$port over TCP (if the device answers only UDP, set protocol udp)"
        }
        $client.EndConnect($connect)
        $client.ReceiveTimeout = 60000
        $client.SendTimeout = 60000
        $session = [pscustomobject]@{ Udp = $null; Stream = $client.GetStream(); Id = 0; Reply = 65534 }
    } else {
        throw "unknown protocol '$protocol' (tcp or udp)"
    }
    try {
        $reply = Invoke-ZkCommand $session $ZkCmd.Connect $null
        $session.Id = $reply.Session
        if ($reply.Command -eq $ZkCmd.AckUnauth) {
            # Asked even when the device's Comm Key is 0
            $commKey = 0
            if ($device.commKey) { $commKey = [uint32]$device.commKey }
            $reply = Invoke-ZkCommand $session $ZkCmd.Auth (Get-ZkCommKey $commKey $session.Id)
            if ($reply.Command -eq $ZkCmd.AckUnauth) {
                throw 'the device refused the Comm Key (set commKey in config.json to the one on the device)'
            }
        }
        if ($reply.Command -ne $ZkCmd.AckOk) {
            throw "connect refused ($($reply.Command))"
        }

        $sizes = Invoke-ZkCommand $session $ZkCmd.GetFreeSizes $null
        if ($sizes.Command -ne $ZkCmd.AckOk -or $sizes.Data.Length -lt 36) {
            throw "could not read the record count ($($sizes.Command))"
        }
        $records = [BitConverter]::ToInt32($sizes.Data, 32)
        if ($records -le 0) {
            return @()
        }

        # Prepare the attendance log in the device's buffer: <b h i i> = 1, ATTLOG_RRQ, 0, 0
        $request = New-Object byte[] 11
        $request[0] = 1
        [BitConverter]::GetBytes([int16]$ZkCmd.AttLogRrq).CopyTo($request, 1)
        $reply = Invoke-ZkCommand $session $ZkCmd.PrepareBuffer $request
        if ($reply.Command -eq $ZkCmd.Data) {
            $buffer = $reply.Data
        } elseif ($reply.Command -eq $ZkCmd.AckOk) {
            $total = [BitConverter]::ToUInt32($reply.Data, 1)
            $all = New-Object System.IO.MemoryStream
            $maxChunk = $ZkMaxChunk[$protocol]
            for ($start = 0; $start -lt $total; $start += $maxChunk) {
                $chunk = [Math]::Min($maxChunk, $total - $start)
                $range = New-Object byte[] 8
                [BitConverter]::GetBytes([int32]$start).CopyTo($range, 0)
                [BitConverter]::GetBytes([int32]$chunk).CopyTo($range, 4)
                Send-ZkPacket $session $ZkCmd.ReadBuffer $range
                $first = Receive-ZkPacket $session
                $session.Reply = $first.Reply
                $part = Receive-ZkData $session $first
                $all.Write($part, 0, $part.Length)
            }
            $buffer = $all.ToArray()
            [void](Invoke-ZkCommand $session $ZkCmd.FreeData $null)
        } else {
            throw "could not read the attendance log ($($reply.Command))"
        }

        $size = [BitConverter]::ToUInt32($buffer, 0)
        $recordSize = [int]($size / $records)
        $punches = New-Object System.Collections.Generic.List[object]
        for ($offset = 4; $offset + $recordSize -le 4 + $size; $offset += $recordSize) {
            if ($recordSize -eq 40) {
                # <H 24s B 4s B 8s>: internal uid, user id (text), status, time, punch, reserved
                $userId = [System.Text.Encoding]::ASCII.GetString($buffer, $offset + 2, 24).Split([char]0)[0]
                $time = [BitConverter]::ToUInt32($buffer, $offset + 27)
            } elseif ($recordSize -eq 16) {
                # <I 4s B B 2s I>: user id (number), time, status, punch, reserved, work code
                $userId = [string][BitConverter]::ToUInt32($buffer, $offset)
                $time = [BitConverter]::ToUInt32($buffer, $offset + 4)
            } else {
                throw "unsupported attendance record size $recordSize (records $records, bytes $size)"
            }
            $punches.Add([pscustomobject]@{ UserId = $userId.Trim(); Time = (ConvertFrom-ZkTime $time) })
        }
        return ,$punches
    } finally {
        try { Send-ZkPacket $session $ZkCmd.Exit $null } catch { }
        $client.Close()
    }
}

# Same as the sync script's, plus a trace line per command so a stall shows where it stopped
function Invoke-ZkCommand($session, [int]$command, [byte[]]$data) {
    Write-Host ('  -> command {0}' -f $command)
    Send-ZkPacket $session $command $data
    $reply = Receive-ZkPacket $session
    $session.Reply = $reply.Reply
    Write-Host ('  <- reply {0} (session {1}, {2} data bytes)' -f $reply.Command, $reply.Session, $reply.Data.Length)
    return $reply
}

Write-Host "Reading $Ip`:$Port over $Protocol ..."
$started = Get-Date
try {
    $punches = Read-ZkAttendance ([pscustomobject]@{ ip = $Ip; port = $Port; commKey = $CommKey; protocol = $Protocol })
} catch {
    Write-Host "FAILED: $($_.Exception.Message)" -ForegroundColor Red
    exit 1
}
$from = (Get-Date).Date.AddDays(1 - $Days)
$sorted = @($punches | Sort-Object Time)
$recent = @($sorted | Where-Object { $_.Time -ge $from })
Write-Host ('OK in {0:N1} s: {1} punches on the device, oldest {2}, newest {3}' -f ((Get-Date) - $started).TotalSeconds,
    $sorted.Count, ($sorted | Select-Object -First 1).Time, ($sorted | Select-Object -Last 1).Time) -ForegroundColor Green
Write-Host ('{0} punches since {1:yyyy-MM-dd}, {2} users; last {3}:' -f $recent.Count, $from, @($recent.UserId | Sort-Object -Unique).Count, $Show)
$recent | Select-Object -Last $Show | ForEach-Object { '  {0,-10} {1:yyyy-MM-dd HH:mm:ss}' -f $_.UserId, $_.Time }
