# fogwinpe.ps1 - the FOG WinPE script for WIM capture and deploy (#3029 phase 2).
#
# What starts it: a WIM task boots WinPE through wimboot. iPXE injects three
# files into X:\Windows\System32: this script, winpeshl.ini (which runs
# wpeinit, then this script), and fog.ini from service/winpe/config.php:
#
#     [fog]
#     web=https://<server>/fog/      the FOG web address, as FOS gets web=
#     pin=<base64 SHA-256 SPKI>      the server's TLS pin, as FOS gets fogpin=
#     protocol=1                     the script protocol of the server
#     ip=<address>                   the address iPXE fetched fog.ini from
#     fogmac=<MAC>                   the MAC of the host of the task (#4563)
#     fogtaskid=<number>             the ID of the task (#4563)
#     fogtoken=<64 hex>              the boot token of the task, only for a
#                                    computer with no host record (#3576), in
#                                    place of the two lines before it
#
# With fogmac= and fogtaskid=, each request has that MAC only, and the script
# stops when the server answers for another task. The MACs of the network cards
# can be of another host, the owner of a shared adapter. A start from the
# network with neither them nor fogtoken= starts no task.
#
# With fogtoken=, the script has no host to ask for. It posts the token with
# its MACs to service/winpe/taskinfo.php in place of hostgetkey.php and
# hostinfo.php, and sends the token with each later request about the task.
#
# The second way it starts: the FOG agent stages the same media and files on
# the local disk and boots WinPE with no PXE (#3388). Its fog.ini holds the
# keys web, pin, protocol and ip, fogmac and fogtaskid from the agent's poll,
# and boot=local. An older agent writes neither fogmac nor fogtaskid. The script
# then asks with the MACs of its network cards. No boot menu ran, so
# the script does not send taskinfo=1 to hostinfo.php, which then chooses the
# storage node itself.
# A failure before the check-in restarts the machine (the task can be gone);
# every other failure leaves a command prompt open.
#
# What it does: what FOS does for a unicast task, with the same endpoints and
# the same tokens. status/hostgetkey.php, then service/hostinfo.php (the
# report token, and the read token or the upload token), then the
# service/Pre_Stage1.php check-in. A deploy reads image.json and image.wim
# from the node over HTTPS, checks every hash, partitions with diskpart,
# applies with dism and writes boot files with bcdboot. A deploy with
# diskselect= asks for the target disk at the computer (#3575). A deploy with
# wimrecovery=1 also makes a recovery partition with WinRE (#3578). A deploy with
# wimfaststartupoff=1 turns Fast Startup off in the new Windows (#3790). A capture checks
# for BitLocker and hibernation, captures the Windows volume with dism and
# uploads image.wim and image.json. With wimrecovery=1 it takes winre.wim from
# the recovery partition when the Windows volume has none (#3676). Then the
# Post_Stage3.php (deploy) or Post_Stage2.php (capture) checkout, and a reboot
# or a shutdown.
#
# Trust: every request is HTTPS and is pinned by SPKI SHA-256, the master by
# fog.ini's pin and the node by the pin hostinfo.php sends. The script holds
# no credential of its own. Tokens travel in POST bodies or the
# Authorization header, never in a URL, and are never logged or written
# outside X: (RAM).
#
# Windows PowerShell 5.1 inside WinPE (the media needs WinPE-WMI, -NetFX,
# -Scripting, -PowerShell and -StorageWMI). WinPE has no curl.exe, so HTTP
# is .NET HttpWebRequest. The pure functions (no Windows call) are tested on
# pwsh by tests/winpe/fogwinpe.Tests.ps1, which dot-sources this file: when
# dot-sourced, the script defines its functions and runs nothing.
#
# Keep this file ASCII: Windows PowerShell 5.1 reads a file with no BOM as
# the ANSI code page.

$ErrorActionPreference = 'Stop'
$ProgressPreference = 'SilentlyContinue'

# The script protocol this file speaks. fog.ini names the server's.
$script:FogProtocol = '1'
# ContentEndpoint::NAME_PATTERN: the names an image folder may hold.
$script:FogNamePattern = '\A[A-Za-z0-9][A-Za-z0-9._-]{0,127}\z'
# FosTlsPin::PIN_PATTERN: the base64 of a SHA-256.
$script:FogPinPattern = '\A[A-Za-z0-9+/]{43}=\z'
# WinpeConfig::postedToken(): the boot token in fog.ini.
$script:FogTokenPattern = '\A[0-9a-f]{64}\z'
# WinpeConfig::postedTask(): the MAC and the task ID in fog.ini.
$script:FogMacPattern = '\A[0-9a-f]{2}(:[0-9a-f]{2}){5}\z'
$script:FogTaskPattern = '\A[1-9][0-9]{0,9}\z'
# ContentEndpoint::MAX_PIECE: the most bytes one upload put carries.
$script:FogPiece = 33554432
$script:MiB = [long]1048576
$script:GiB = [long]1073741824
# Microsoft's recommended layouts, without a recovery partition, in MiB.
$script:FogEspMiB = 260
$script:FogMsrMiB = 16
$script:FogBiosSystemMiB = 100
# The recovery partition (#3578), in MiB. Microsoft's numbers: at least 990,
# with 250 free. 20 more are for NTFS itself.
$script:FogRecoveryMinMiB = 990
$script:FogRecoveryFreeMiB = 250
$script:FogRecoveryNtfsMiB = 20
# The least staging partition of a deploy that makes a recovery partition.
$script:FogRecoveryStagingMiB = 2048

# ---------------------------------------------------------------- pure parts

<#
.SYNOPSIS
The [fog] section of fog.ini as a hashtable of lowercase keys.
#>
function ConvertFrom-FogIni {
    param([string]$Text)
    $out = @{}
    $section = ''
    foreach ($raw in ([string]$Text -split "`r?`n")) {
        $line = $raw.Trim()
        if ('' -eq $line -or $line.StartsWith(';') -or $line.StartsWith('#')) {
            continue
        }
        if ($line -match '^\[(.+)\]$') {
            $section = $Matches[1].Trim().ToLowerInvariant()
            continue
        }
        if ('fog' -ne $section) {
            continue
        }
        if ($line -match '^([A-Za-z]+)\s*=\s*(.*)$') {
            $out[$Matches[1].ToLowerInvariant()] = $Matches[2].Trim()
        }
    }
    return $out
}

<#
.SYNOPSIS
Why fog.ini cannot be used, or '' when it can.
.DESCRIPTION
The TLS pin guard. WIM has no NFS fallback and this script wipes a disk, so
it talks to the server only over https with a pin: an https address with an
empty or malformed pin stops the script before its first request.
#>
function Get-FogConfigRefusal {
    param([hashtable]$Ini)
    if ($null -eq $Ini -or $Ini.Count -lt 1) {
        return 'fog.ini is missing or has no [fog] section.'
    }
    $proto = [string]$Ini['protocol']
    if ($script:FogProtocol -ne $proto) {
        return "fog.ini names protocol '$proto'; this script speaks protocol $script:FogProtocol."
    }
    $web = [string]$Ini['web']
    if ($web -notmatch '\Ahttps://[^/\s]+/') {
        return "fog.ini has no https web address ('$web'); WIM imaging needs https."
    }
    if ([string]$Ini['pin'] -notmatch $script:FogPinPattern) {
        return "fog.ini has no TLS pin for $web; the script does not talk to the server without one."
    }
    return ''
}

<#
.SYNOPSIS
The base URL to connect to for fog.ini's web address, and the Host header.
.DESCRIPTION
WinPE cannot resolve a name that iPXE could (a single-label name such as
"fogserver" is never sent to DNS by Windows without a suffix). The script
then connects to the address iPXE fetched fog.ini from (fog.ini ip=) and
sends the name as the Host header. The pin, not the name, authenticates
the server, so the address changes nothing in the trust.
CanResolve is a scriptblock: param([string]$name) -> bool.
Returns @{ Base; HostHeader; Error }.
#>
function Get-FogWebTarget {
    param([string]$Web, [string]$Ip, [scriptblock]$CanResolve)
    $u = [Uri]$Web
    $name = $u.DnsSafeHost
    $parsed = $null
    if ([Net.IPAddress]::TryParse($name, [ref]$parsed)) {
        return @{ Base = $Web; HostHeader = ''; Error = '' }
    }
    if (& $CanResolve $name) {
        return @{ Base = $Web; HostHeader = ''; Error = '' }
    }
    $addr = $null
    if (-not $Ip -or -not [Net.IPAddress]::TryParse($Ip, [ref]$addr)) {
        return @{
            Base = ''
            HostHeader = ''
            Error = "WinPE cannot resolve $name, and fog.ini gives no address for it."
        }
    }
    $hostPart = $addr.ToString()
    if ($addr.AddressFamily -eq [Net.Sockets.AddressFamily]::InterNetworkV6) {
        $hostPart = "[$hostPart]"
    }
    $port = ''
    if (-not $u.IsDefaultPort) {
        $port = ':' + $u.Port
    }
    return @{
        Base = $u.Scheme + '://' + $hostPart + $port + $u.PathAndQuery
        HostHeader = $u.Authority
        Error = ''
    }
}

<#
.SYNOPSIS
The values of a service/hostinfo.php reply.
.DESCRIPTION
hostinfo.php prints one statement per value:
    [[ -z $name ]] && export name='value'
with the value as escapeshellarg() writes it: single quotes, a ' inside
written as '\'', and a newline kept inside the quotes. This reads the same
statements FOS's hostInfoStatements() accepts: the two names must match,
the value must be one quoted token, and the statement must end the line. A
line inside another value's quotes is part of that value. A statement that
does not finish (a cut reply) ends the parse; nothing after it is read.
Shell semantics: the first non-empty value of a name wins.
#>
function ConvertFrom-FogHostInfo {
    param([string]$Text)
    # Case-sensitive, as shell names are.
    $out = New-Object System.Collections.Hashtable ([StringComparer]::Ordinal)
    $t = [string]$Text
    $n = $t.Length
    $re = [regex]'\G\[\[ -z \$([A-Za-z_][A-Za-z0-9_]*) \]\] && export ([A-Za-z_][A-Za-z0-9_]*)='
    $i = 0
    while ($i -lt $n) {
        $m = $re.Match($t, $i)
        $eol = $t.IndexOf("`n", $i)
        if (-not $m.Success -or $m.Groups[1].Value -cne $m.Groups[2].Value) {
            if ($eol -lt 0) { break }
            $i = $eol + 1
            continue
        }
        $name = $m.Groups[1].Value
        $p = $m.Index + $m.Length
        if ($p -ge $n -or "'" -ne $t[$p]) {
            if ($eol -lt 0) { break }
            $i = $eol + 1
            continue
        }
        $sb = New-Object System.Text.StringBuilder
        $done = $false
        $broken = $false
        while (-not $done) {
            $j = $t.IndexOf("'", $p + 1)
            if ($j -lt 0) {
                $broken = $true
                break
            }
            [void]$sb.Append($t.Substring($p + 1, $j - $p - 1))
            $q = $j + 1
            if ($q + 2 -lt $n -and '\' -eq $t[$q] -and "'" -eq $t[$q + 1] -and "'" -eq $t[$q + 2]) {
                [void]$sb.Append("'")
                $p = $q + 2
                continue
            }
            $done = $true
            $p = $q
        }
        if ($broken) {
            break
        }
        # The statement must end here: a newline (CRLF too) or the end.
        $rest = $p
        if ($rest -lt $n -and "`r" -eq $t[$rest]) { $rest++ }
        if ($rest -lt $n -and "`n" -ne $t[$rest]) {
            $eol = $t.IndexOf("`n", $p)
            if ($eol -lt 0) { break }
            $i = $eol + 1
            continue
        }
        $value = $sb.ToString()
        if (-not $out.ContainsKey($name) -or '' -eq $out[$name]) {
            $out[$name] = $value
        }
        $i = $rest + 1
    }
    return $out
}

<#
.SYNOPSIS
Reads one DER element header: @(tag, content start, content length).
#>
function Read-FogDerHeader {
    param([byte[]]$Bytes, [int]$At)
    if ($At + 2 -gt $Bytes.Length) {
        throw 'The certificate ends inside a DER header.'
    }
    $tag = [int]$Bytes[$At]
    $len = [long]$Bytes[$At + 1]
    $p = $At + 2
    if ($len -band 0x80) {
        $count = [int]($len -band 0x7f)
        if ($count -lt 1 -or $count -gt 4 -or $p + $count -gt $Bytes.Length) {
            throw 'The certificate has a DER length the script does not read.'
        }
        $len = 0
        for ($k = 0; $k -lt $count; $k++) {
            $len = ($len * 256) + [long]$Bytes[$p + $k]
        }
        $p += $count
    }
    if ($p + $len -gt $Bytes.Length) {
        throw 'The certificate ends inside a DER element.'
    }
    return @($tag, $p, [int]$len)
}

<#
.SYNOPSIS
The FOG TLS pin of a DER certificate: the base64 SHA-256 of its
SubjectPublicKeyInfo, the value FosTlsPin computes and curl --pinnedpubkey
takes.
.DESCRIPTION
.NET Framework 4.8 has no ExportSubjectPublicKeyInfo, so this walks the
DER: Certificate -> TBSCertificate -> [0] version (when present), serial,
signature algorithm, issuer, validity, subject -> SubjectPublicKeyInfo.
#>
function Get-FogSpkiPin {
    param([byte[]]$Certificate)
    if ($null -eq $Certificate -or $Certificate.Length -lt 16) {
        throw 'No certificate to pin.'
    }
    $cert = Read-FogDerHeader $Certificate 0
    if (0x30 -ne $cert[0]) { throw 'The certificate is not a DER SEQUENCE.' }
    $tbs = Read-FogDerHeader $Certificate $cert[1]
    if (0x30 -ne $tbs[0]) { throw 'The certificate has no TBSCertificate.' }
    $i = $tbs[1]
    $first = Read-FogDerHeader $Certificate $i
    $skip = 5
    if (0xA0 -eq $first[0]) { $skip = 6 }
    for ($k = 0; $k -lt $skip; $k++) {
        $h = Read-FogDerHeader $Certificate $i
        $i = $h[1] + $h[2]
    }
    $spki = Read-FogDerHeader $Certificate $i
    if (0x30 -ne $spki[0]) { throw 'The certificate has no SubjectPublicKeyInfo.' }
    $len = $spki[1] + $spki[2] - $i
    $der = New-Object byte[] $len
    [Array]::Copy($Certificate, $i, $der, 0, $len)
    $sha = [Security.Cryptography.SHA256]::Create()
    try {
        return [Convert]::ToBase64String($sha.ComputeHash($der))
    } finally {
        $sha.Dispose()
    }
}

<#
.SYNOPSIS
Whether a served certificate has the expected pin. An empty or malformed
expected pin never matches.
#>
function Test-FogPin {
    param([string]$Expected, [byte[]]$Certificate)
    if ($Expected -notmatch $script:FogPinPattern) {
        return $false
    }
    try {
        return $Expected -ceq (Get-FogSpkiPin $Certificate)
    } catch {
        return $false
    }
}

<#
.SYNOPSIS
A disk serial or WWN, lowercased and trimmed, without a 0x, naa. or eui.
prefix, so Windows' UniqueId and FOS's lsblk WWN compare equal.
#>
function ConvertTo-FogDiskSpec {
    param([string]$Value)
    $v = ([string]$Value).Trim().ToLowerInvariant()
    foreach ($prefix in '0x', 'naa.', 'eui.', 'wwn-') {
        if ($v.StartsWith($prefix)) {
            $v = $v.Substring($prefix.Length)
        }
    }
    return $v
}

<#
.SYNOPSIS
Whether a disk is removable: BusType decides, because IsRemovable is not
reliable in WinPE.
#>
function Test-FogRemovableDisk {
    param($Disk)
    return @('USB', 'SD', 'MMC') -contains [string]$Disk.BusType
}

<#
.SYNOPSIS
The disks a task may use, by Number: with a size, not read-only, not the
WinPE boot disk. Wrap the call in @(): one disk or none is not an array.
#>
function Get-FogDiskPool {
    param([object[]]$Disks)
    return @($Disks | Where-Object {
            $null -ne $_ -and [long]$_.Size -gt 0 -and -not $_.IsReadOnly -and -not $_.IsBoot
        } | Sort-Object { [int]$_.Number })
}

<#
.SYNOPSIS
The disk a deploy writes, or why there is none (FOS getHardDisk(), mapped
to Get-Disk). Returns @{ Disk; Error }.
.DESCRIPTION
The pool: Get-FogDiskPool.
Host Primary Disk (fdrive) names a serial or a WWN, matched against
SerialNumber and UniqueId; a Linux device path cannot be mapped to a
Windows disk, so it stops, as does a spec that matches no disk or more
than one. With no fdrive: the first internal disk by Number, then the
first removable disk only when there is no internal one (FOS parity, #778).
#>
function Select-FogDisk {
    param([object[]]$Disks, [string]$Fdrive)
    $none = @{ Disk = $null; Error = '' }
    $pool = @(Get-FogDiskPool $Disks)
    $spec = ([string]$Fdrive).Trim()
    if ('' -ne $spec) {
        if ($spec -match '(^|,)\s*/dev/') {
            $none.Error = "Host Primary Disk names a Linux device ($spec); set a serial or WWN for a WIM deploy."
            return $none
        }
        $specs = @($spec -split ',' | ForEach-Object { $_.Trim() } | Where-Object { '' -ne $_ })
        if ($specs.Count -ne 1) {
            $none.Error = "Host Primary Disk names more than one disk ($spec); a WIM deploy writes one disk."
            return $none
        }
        $want = ConvertTo-FogDiskSpec $specs[0]
        $hits = @($pool | Where-Object {
                $want -eq (ConvertTo-FogDiskSpec $_.SerialNumber) -or $want -eq (ConvertTo-FogDiskSpec $_.UniqueId)
            })
        if ($hits.Count -lt 1) {
            $none.Error = "Host Primary Disk $spec matches no disk in this machine."
            return $none
        }
        if ($hits.Count -gt 1) {
            $none.Error = "Host Primary Disk $spec matches $($hits.Count) disks; the script does not guess."
            return $none
        }
        return @{ Disk = $hits[0]; Error = '' }
    }
    $internal = @($pool | Where-Object { -not (Test-FogRemovableDisk $_) })
    if ($internal.Count -gt 0) {
        return @{ Disk = $internal[0]; Error = '' }
    }
    $removable = @($pool | Where-Object { Test-FogRemovableDisk $_ })
    if ($removable.Count -gt 0) {
        return @{ Disk = $removable[0]; Error = '' }
    }
    $none.Error = 'No disk to image was found (no disk with a size that is not read-only).'
    return $none
}

<#
.SYNOPSIS
Whether the disk read again just before diskpart clean is the disk that
was chosen: the same number, size, UniqueId and serial.
#>
function Test-FogSameDisk {
    param($Before, $After)
    if ($null -eq $Before -or $null -eq $After) {
        return $false
    }
    foreach ($p in 'Number', 'Size', 'UniqueId', 'SerialNumber') {
        if ([string]$Before.$p -cne [string]$After.$p) {
            return $false
        }
    }
    return $true
}

<#
.SYNOPSIS
Whether a deploy asks for the target disk at the computer (#3575). Mode is
hostinfo.php's diskselect: 1 always asks; multi asks only with no Host
Primary Disk and two or more disks. Any other value never asks.
#>
function Test-FogAskDisk {
    param([string]$Mode, [object[]]$Pool, [string]$Fdrive)
    if ($Mode -ceq '1') {
        return $true
    }
    return $Mode -ceq 'multi' -and '' -eq $Fdrive.Trim() -and @($Pool).Count -ge 2
}

<#
.SYNOPSIS
Asks which disk of the pool a deploy writes, with the rules of FOS
selectTargetDisk(). Returns @{ Disk; Error }.
.DESCRIPTION
Pool comes from Get-FogDiskPool. Read is a script block that takes a prompt
and returns one line, or $null on a timeout; it throws when there is no
console. The menu numbers run from 1 and are not Windows disk numbers. Every
way out but a valid choice gives an Error, because nobody confirmed the
erase.
#>
function Select-FogDiskByMenu {
    param([object[]]$Pool, [scriptblock]$Read, [string]$ImageName)
    $menu = @($Pool | Where-Object { $null -ne $_ -and -not (Test-FogRemovableDisk $_) }) +
        @($Pool | Where-Object { Test-FogRemovableDisk $_ })
    if ($menu.Count -lt 1) {
        return Select-FogDisk @() ''
    }
    # The WinPE console font may have no other characters. -creplace: without
    # case, the range also covers characters such as the Kelvin sign.
    $printable = { param([string]$text) $text.Trim() -creplace '[^ -~]', '?' }
    Write-Host "Choose the disk for image $(& $printable $ImageName):"
    for ($i = 0; $i -lt $menu.Count; $i++) {
        $d = $menu[$i]
        $size = ([double]$d.Size / $script:GiB).ToString('0.0', [Globalization.CultureInfo]::InvariantCulture)
        $serial = & $printable $d.SerialNumber
        if ('' -eq $serial) { $serial = & $printable $d.UniqueId }
        if ('' -eq $serial) { $serial = '-' }
        $label = ([string]$d.BusType).Trim().ToUpperInvariant()
        if ('USB' -eq $label) {
            $label = 'External USB'
        } elseif (Test-FogRemovableDisk $d) {
            $label = 'Removable'
        } elseif ('' -eq $label) {
            $label = '-'
        }
        Write-Host "  $($i + 1)) Disk $($d.Number)  $size GiB  $(& $printable $d.FriendlyName)  S/N $serial  [$label]"
    }
    Write-Host 'WARNING: Everything on the selected disk will be erased.'
    $noInput = @{ Disk = $null; Error = 'The target disk menu has no keyboard input. No disk was changed.' }
    for ($try = 1; ; $try++) {
        try {
            $line = & $Read 'Type the number of the disk, or c to cancel (5 minute timeout): '
        } catch {
            return $noInput
        }
        if ($null -eq $line) {
            return @{ Disk = $null; Error = 'No target disk was selected in 5 minutes. No disk was changed.' }
        }
        $answer = ([string]$line).Trim()
        if ('c' -eq $answer) {
            return @{ Disk = $null; Error = 'The target disk selection was canceled. No disk was changed.' }
        }
        if ($answer -match '\A[1-9][0-9]{0,2}\z' -and [int]$answer -le $menu.Count) {
            break
        }
        if ($try -ge 3) {
            return @{ Disk = $null; Error = 'Three wrong answers at the target disk menu. No disk was changed.' }
        }
        Write-Host "Invalid selection: '$answer'"
    }
    $disk = $menu[[int]$answer - 1]
    if (Test-FogRemovableDisk $disk) {
        try {
            $line = & $Read 'This is an external/removable disk. Type yes to deploy to it: '
        } catch {
            return $noInput
        }
        if (([string]$line).Trim() -cne 'yes') {
            return @{ Disk = $null; Error = 'The deploy to the external disk was not confirmed. No disk was changed.' }
        }
    }
    return @{ Disk = $disk; Error = '' }
}

<#
.SYNOPSIS
A whole JSON number as [long], or $null.
#>
function ConvertTo-FogWhole {
    param($Value)
    if ($null -eq $Value -or $Value -is [bool] -or $Value -is [string]) {
        return $null
    }
    try {
        $d = [decimal]$Value
    } catch {
        return $null
    }
    if ($d -ne [decimal]::Truncate($d) -or $d -lt 0 -or $d -gt [decimal][long]::MaxValue) {
        return $null
    }
    return [long]$d
}

<#
.SYNOPSIS
The image.json of a WIM image, checked. Returns @{ Image; Error }.
.DESCRIPTION
format 1: wim_bytes (the size of image.wim) and applied_bytes (the size
dism /Get-WimInfo gives for index 1), both whole and above 0. A missing,
unreadable or incomplete file stops a deploy before the disk is touched.
#>
function ConvertFrom-FogImageJson {
    param([string]$Text)
    $bad = @{ Image = $null; Error = 'image.json is missing or unreadable; the disk was not changed.' }
    try {
        $o = $Text | ConvertFrom-Json
    } catch {
        return $bad
    }
    if ($null -eq $o -or $o -isnot [psobject]) {
        return $bad
    }
    $names = @($o.PSObject.Properties | ForEach-Object { $_.Name })
    foreach ($key in 'format', 'wim_bytes', 'applied_bytes') {
        if ($names -notcontains $key) {
            return $bad
        }
    }
    $format = ConvertTo-FogWhole $o.format
    $wim = ConvertTo-FogWhole $o.wim_bytes
    $applied = ConvertTo-FogWhole $o.applied_bytes
    if (1 -ne $format) {
        $bad.Error = "image.json format '$($o.format)' is not one this script reads; the disk was not changed."
        return $bad
    }
    if ($null -eq $wim -or $wim -lt 1 -or $null -eq $applied -or $applied -lt 1) {
        $bad.Error = 'image.json has no usable wim_bytes or applied_bytes; the disk was not changed.'
        return $bad
    }
    return @{ Image = @{ WimBytes = $wim; AppliedBytes = $applied }; Error = '' }
}

<#
.SYNOPSIS
The image.json text of a capture.
#>
function New-FogImageJson {
    param(
        [long]$WimBytes,
        [long]$AppliedBytes,
        [long]$UsedBytes,
        [string]$Firmware,
        [string]$Edition,
        [string]$Version
    )
    $o = [ordered]@{
        format = 1
        wim_bytes = $WimBytes
        applied_bytes = $AppliedBytes
        used_bytes = $UsedBytes
        source_firmware = $Firmware
        edition = $Edition
        version = $Version
        script_protocol = [int]$script:FogProtocol
    }
    return ($o | ConvertTo-Json -Compress)
}

<#
.SYNOPSIS
The partition sizes of a deploy, or why the image does not fit. Returns
@{ StagingMiB; NeedBytes; Error }.
.DESCRIPTION
The size check, made before diskpart clean. The disk must hold the system
partitions (ESP and MSR on UEFI, the system partition on BIOS), the
applied image, a staging partition of the WIM size plus 1 GiB, and 1 GiB
for alignment and the GPT backup. A disk of exactly that size fits.
The recovery partition takes its space from the staging partition, so
-Recovery raises that one to at least 2048 MiB (#3578).
#>
function Get-FogDeployPlan {
    param([string]$Firmware, [long]$DiskBytes, [hashtable]$Image, [switch]$Recovery)
    $fail = @{ StagingMiB = 0; NeedBytes = 0; Error = '' }
    if ($null -eq $Image -or [long]$Image.WimBytes -lt 1 -or [long]$Image.AppliedBytes -lt 1) {
        $fail.Error = 'image.json has no usable sizes; the disk was not changed.'
        return $fail
    }
    switch ($Firmware) {
        'UEFI' { $system = [long]($script:FogEspMiB + $script:FogMsrMiB) * $script:MiB }
        'BIOS' { $system = [long]$script:FogBiosSystemMiB * $script:MiB }
        default {
            $fail.Error = "Unknown firmware '$Firmware'; the disk was not changed."
            return $fail
        }
    }
    $stagingMiB = [long][math]::Ceiling(([double]$Image.WimBytes + $script:GiB) / $script:MiB)
    if ($Recovery -and $stagingMiB -lt $script:FogRecoveryStagingMiB) {
        $stagingMiB = [long]$script:FogRecoveryStagingMiB
    }
    $need = $system + [long]$Image.AppliedBytes + ($stagingMiB * $script:MiB) + $script:GiB
    if ($DiskBytes -lt $need) {
        $fail.NeedBytes = $need
        $fail.Error = "The disk is too small for this image: it has $DiskBytes bytes and the image needs $need. The disk was not changed."
        return $fail
    }
    return @{ StagingMiB = $stagingMiB; NeedBytes = $need; Error = '' }
}

<#
.SYNOPSIS
The diskpart script that lays out a deploy disk: GPT for UEFI, MBR for
BIOS, letters S (system), W (Windows) and T (staging, at the end).
#>
function New-FogDiskpartScript {
    param([int]$DiskNumber, [string]$Firmware, [long]$StagingMiB)
    if ($DiskNumber -lt 0 -or $StagingMiB -lt 1) {
        throw 'New-FogDiskpartScript needs a disk number and a staging size.'
    }
    $lines = @("select disk $DiskNumber", 'clean')
    switch ($Firmware) {
        'UEFI' {
            $lines += @(
                'convert gpt'
                "create partition efi size=$script:FogEspMiB"
                'format quick fs=fat32 label="System"'
                'assign letter=S'
                "create partition msr size=$script:FogMsrMiB"
            )
        }
        'BIOS' {
            $lines += @(
                'convert mbr'
                "create partition primary size=$script:FogBiosSystemMiB"
                'format quick fs=ntfs label="System"'
                'assign letter=S'
                'active'
            )
        }
        default { throw "Unknown firmware '$Firmware'." }
    }
    $lines += @(
        'create partition primary'
        "shrink minimum=$StagingMiB"
        'format quick fs=ntfs label="Windows"'
        'assign letter=W'
        'create partition primary'
        'format quick fs=ntfs label="FOG staging"'
        'assign letter=T'
        'exit'
    )
    return ($lines -join "`r`n") + "`r`n"
}

<#
.SYNOPSIS
The diskpart script that removes the staging partition and gives its space
to the Windows partition.
#>
function New-FogDiskpartFinish {
    return (@('select volume=T', 'delete volume', 'select volume=W', 'extend', 'exit') -join "`r`n") + "`r`n"
}

<#
.SYNOPSIS
The size of the recovery partition for a winre.wim of this size, in MiB.
#>
function Get-FogRecoveryMiB {
    param([long]$WinreBytes)
    $mib = [long][math]::Ceiling([double]$WinreBytes / $script:MiB) + $script:FogRecoveryFreeMiB + $script:FogRecoveryNtfsMiB
    return [long][math]::Max([long]$script:FogRecoveryMinMiB, $mib)
}

<#
.SYNOPSIS
The diskpart script that replaces the staging partition with a larger
Windows partition and a recovery partition directly after it (#3578).
Windows only grows. The letter R comes last, so a script that fails never
gave R to the new partition.
#>
function New-FogRecoveryCreate {
    param([int]$DiskNumber, [long]$StagingMiB, [long]$RecoveryMiB)
    if ($DiskNumber -lt 0 -or $RecoveryMiB -lt 1 -or $RecoveryMiB -ge $StagingMiB) {
        throw 'New-FogRecoveryCreate needs a disk number and a recovery size below the staging size.'
    }
    return (@(
            'select volume=T'
            'delete volume'
            'select volume=W'
            "extend size=$($StagingMiB - $RecoveryMiB)"
            "select disk $DiskNumber"
            'create partition primary'
            'format quick fs=ntfs label="Recovery"'
            'assign letter=R'
            'exit'
        ) -join "`r`n") + "`r`n"
}

<#
.SYNOPSIS
The diskpart script that marks the recovery partition as one and takes its
drive letter away. The type ID and the attributes (required, no drive
letter) are Microsoft's.
#>
function New-FogRecoveryMark {
    param([string]$Firmware)
    switch ($Firmware) {
        'UEFI' { $type = @('set id=de94bba4-06d1-4d40-a16a-bfd50179d6ac', 'gpt attributes=0x8000000000000001') }
        'BIOS' { $type = @('set id=27') }
        default { throw "Unknown firmware '$Firmware'." }
    }
    return ((@('select volume=R') + $type + @('remove', 'exit')) -join "`r`n") + "`r`n"
}

<#
.SYNOPSIS
The three diskpart scripts that take a recovery partition back: delete the
staging partition, delete the recovery partition, extend Windows.
.DESCRIPTION
Three runs, because diskpart ends a script at its first error: a select
that fails must never let a later line act on another volume, and must not
keep the next run from its work.
#>
function New-FogRecoveryUndo {
    return @(
        @('select volume=T', 'delete volume', 'exit'),
        @('select volume=R', 'delete partition override', 'exit'),
        @('select volume=W', 'extend', 'exit')
    ) | ForEach-Object { ($_ -join "`r`n") + "`r`n" }
}

<#
.SYNOPSIS
Whether a text (the output of reagentc, or ReAgent.xml) names the folder of
the recovery partition.
#>
function Test-FogRecoveryPath {
    param([string]$Text)
    return ([string]$Text).IndexOf('\Recovery\WindowsRE', [StringComparison]::OrdinalIgnoreCase) -ge 0
}

<#
.SYNOPSIS
The percent of a DISM progress line ("[==== 45.0% ====]"), or $null.
#>
function ConvertFrom-FogDismProgress {
    param([string]$Line)
    if ([string]$Line -match '\[[=\s]*(\d{1,3}(?:[.,]\d+)?)%[=\s]*\]') {
        $v = [double]::Parse($Matches[1].Replace(',', '.'), [Globalization.CultureInfo]::InvariantCulture)
        if ($v -ge 0 -and $v -le 100) {
            return $v
        }
    }
    return $null
}

<#
.SYNOPSIS
The size, edition and version of a dism /Get-WimInfo /Index:1 output.
Returns @{ Bytes; Edition; Version } with Bytes 0 when there is no size.
dism prints <undefined> for a value it does not know, for example the edition
of a hibernated Windows. That is an empty value here.
#>
function ConvertFrom-FogWimInfo {
    param([string[]]$Lines)
    $out = @{ Bytes = [long]0; Edition = ''; Version = '' }
    foreach ($l in $Lines) {
        if ($l -match '^\s*Size\s*:\s*([0-9][0-9.,\s\u00a0]*)\s*bytes') {
            $digits = $Matches[1] -replace '[^0-9]', ''
            if ('' -ne $digits -and $digits.Length -le 18) {
                $out.Bytes = [long]$digits
            }
        } elseif ($l -match '^\s*Edition\s*:\s*(.+?)\s*$') {
            $out.Edition = $Matches[1]
        } elseif ($l -match '^\s*Version\s*:\s*(.+?)\s*$') {
            $out.Version = $Matches[1]
        }
    }
    foreach ($k in 'Edition', 'Version') {
        if ('<undefined>' -eq $out[$k]) { $out[$k] = '' }
    }
    return $out
}

<#
.SYNOPSIS
Whether the first bytes of hiberfil.sys hold a hibernation image: hibr,
HIBR, wake or WAKE (a hibernation or a Fast Startup shutdown).
#>
function Test-FogHibernated {
    param([byte[]]$Head)
    if ($null -eq $Head -or $Head.Length -lt 4) {
        return $false
    }
    $sig = [Text.Encoding]::ASCII.GetString($Head, 0, 4)
    return @('hibr', 'HIBR', 'wake', 'WAKE') -ccontains $sig
}

<#
.SYNOPSIS
Whether a first sector carries the BitLocker signature -FVE-FS- (FOS
isBitlockedPartition() greps the first 512 bytes, any case).
#>
function Test-FogBitLocker {
    param([byte[]]$Sector)
    if ($null -eq $Sector -or $Sector.Length -lt 8) {
        return $false
    }
    $text = [Text.Encoding]::ASCII.GetString($Sector, 0, [math]::Min(512, $Sector.Length))
    return $text.IndexOf('-FVE-FS-', [StringComparison]::OrdinalIgnoreCase) -ge 0
}

<#
.SYNOPSIS
Why a capture must not run, or '' (the capture safety guard). Returns
@{ Error; DeleteHiberfil }.
.DESCRIPTION
Volumes: every partition of the source disk, @{ Name; Head }, Head the
first sector or $null when it could not be read. Hiber: @{ Exists; Head }
for <windows>:\hiberfil.sys. Fails closed: a sector or a hiberfil.sys that
exists and cannot be read stops the capture. bitlockerbypass=1 skips the
BitLocker test, as for FOS. ignorepg=1 deletes a hibernation file instead
of refusing (FOS FOG_CAPTUREIGNOREPAGEHIBER).
#>
function Get-FogCaptureRefusal {
    param([object[]]$Volumes, [hashtable]$Hiber, [bool]$BypassBitLocker, [bool]$IgnorePg)
    $out = @{ Error = ''; DeleteHiberfil = $false }
    if (-not $BypassBitLocker) {
        foreach ($v in @($Volumes)) {
            if ($null -eq $v.Head) {
                $out.Error = "Could not read the first sector of $($v.Name); the capture stops."
                return $out
            }
            if (Test-FogBitLocker $v.Head) {
                $out.Error = "Found a BitLocker signature on $($v.Name). Disable BitLocker before capturing an image."
                return $out
            }
        }
    }
    if ($null -eq $Hiber) {
        $out.Error = 'Could not check hiberfil.sys; the capture stops.'
        return $out
    }
    if ($Hiber.Exists) {
        if ($null -eq $Hiber.Head) {
            $out.Error = 'hiberfil.sys exists but could not be read; the capture stops.'
            return $out
        }
        if (Test-FogHibernated $Hiber.Head) {
            if ($IgnorePg) {
                $out.DeleteHiberfil = $true
                return $out
            }
            $out.Error = 'Windows is hibernated or shut down with Fast Startup; shut it down with "shutdown /s /t 0" and capture again.'
            return $out
        }
    }
    return $out
}

<#
.SYNOPSIS
Why files that are only in the cloud stop the capture, or ''. Paths is
the output of `dir /s /b /a:o`: files with the Offline attribute, such
as OneDrive Files On-Demand placeholders. DISM captures them, but
/Apply-Image fails on them (0x80070001) after the target disk is wiped.
#>
function Get-FogOfflineRefusal {
    param([string[]]$Paths)
    $files = @($Paths | Where-Object { $_ -match '\A[A-Za-z]:\\' })
    if (0 -eq $files.Count) {
        return ''
    }
    return "$($files.Count) files on the Windows volume are only in the cloud (OneDrive Files On-Demand or another offline store), such as $($files[0]). DISM captures them, but a deploy cannot apply them. In Windows, make them local (Always keep on this device) or remove them, and capture again."
}

<#
.SYNOPSIS
Why the Windows volume has no room for the capture, or ''. The WIM is
written on that volume, so it needs free space of 70 % of the used bytes.
#>
function Get-FogCaptureSpaceRefusal {
    param([long]$FreeBytes, [long]$UsedBytes)
    $need = [long][math]::Ceiling([double]$UsedBytes * 0.7)
    if ($FreeBytes -lt $need) {
        # Rounded so that the text never shows enough room: free down, need up.
        $gib = { param([double]$Value) $Value.ToString('0.0', [Globalization.CultureInfo]::InvariantCulture) }
        $free = & $gib ([math]::Floor($FreeBytes / $script:GiB * 10) / 10)
        $needs = & $gib ([math]::Ceiling($need / $script:GiB * 10) / 10)
        $used = & $gib ([math]::Round($UsedBytes / $script:GiB, 1))
        return "The Windows volume has $free GiB free, and the capture needs $needs GiB (70 % of the $used GiB used) for a temporary copy. Free some space in Windows and capture again, or use an image with the Partclone engine, which needs no local copy."
    }
    return ''
}

<#
.SYNOPSIS
The DISM /Compress level of the capture: none, fast or max. Value is the
hostinfo wimcompress. A missing value (an older server) or any other text
is max, the level every capture used before the setting (#3384).
#>
function Get-FogWimCompress {
    param([string]$Value)
    if (@('none', 'fast', 'max') -ccontains $Value) {
        return $Value
    }
    return 'max'
}

<#
.SYNOPSIS
The index that a deploy applies. Value is the hostinfo wimindex. A missing
value (an older server) is 1, the index of a capture. 0 means that the
value is not an index, and the deploy must stop (#3574).
#>
function Get-FogWimIndex {
    param([string]$Value)
    if ('' -eq $Value) {
        return 1
    }
    if ($Value -match '\A[1-9][0-9]{0,3}\z') {
        return [int]$Value
    }
    return 0
}

<#
.SYNOPSIS
The applied size of an imported WIM file. Value is the hostinfo
wimappliedbytes. 0, also for a missing value, means a FOG capture, which
has its size in image.json. -1 means that the value is not a size, and the
deploy must stop (#3574).
#>
function Get-FogImportedBytes {
    param([string]$Value)
    if ('' -eq $Value -or '0' -eq $Value) {
        return [long]0
    }
    if ($Value -match '\A[1-9][0-9]{0,17}\z') {
        return [long]$Value
    }
    return [long]-1
}

<#
.SYNOPSIS
The DISM /ConfigFile text that leaves the capture's own folders out, and
the folder where the FOG agent stages WinPE (#3388). It also names the files
of DISM's own default list, because a custom list can replace that list: the
hibernation and page files would add gigabytes to the image.
-ReAgent also leaves ReAgent.xml out, for a capture that took winre.wim from
the recovery partition (#3676): the file names that partition of the source
disk. Windows makes a new one.
#>
function New-FogDismExclusion {
    param([switch]$ReAgent)
    $more = ''
    if ($ReAgent) { $more = "\Windows\System32\Recovery\ReAgent.xml`r`n" }
    $default = "\`$ntfs.log`r`n\hiberfil.sys`r`n\pagefile.sys`r`n\swapfile.sys`r`n\System Volume Information`r`n\RECYCLER`r`n\Windows\CSC`r`n"
    return "[ExclusionList]`r`n$default\fog-capture`r`n\fog-scratch`r`n\Program Files\FOG\agent\winpe`r`n$more"
}

<#
.SYNOPSIS
Bytes as lowercase hex.
#>
function ConvertTo-FogHex {
    param([byte[]]$Bytes)
    return (($Bytes | ForEach-Object { $_.ToString('x2') }) -join '')
}

<#
.SYNOPSIS
The SHA-256 of bytes, as lowercase hex.
#>
function Get-FogSha256Hex {
    param([byte[]]$Bytes)
    $sha = [Security.Cryptography.SHA256]::Create()
    try {
        return ConvertTo-FogHex $sha.ComputeHash($Bytes)
    } finally {
        $sha.Dispose()
    }
}

<#
.SYNOPSIS
The content manifest, checked (the integrity guard). Returns
@{ Files; Error } with Files a hashtable of name -> @{ Size; Sha256 }.
.DESCRIPTION
The SHA-256 of the body must equal fogcontentmanifest from hostinfo.php,
so a node cannot serve other files or hashes. Every name must be one the
upload endpoint accepts (ContentEndpoint::NAME_PATTERN, not .part), every
size whole and every hash 64 hex. A FOG capture holds image.wim and
image.json. An imported file (Imported) needs image.wim only (#3574). Any
miss stops the deploy before the disk is touched.
#>
function Test-FogManifest {
    param([byte[]]$Body, [string]$ExpectedSha256, [bool]$Imported = $false)
    $fail = @{ Files = $null; Error = '' }
    if ([string]$ExpectedSha256 -notmatch '\A[0-9a-fA-F]{64}\z') {
        $fail.Error = 'The server gave no manifest hash; the disk was not changed.'
        return $fail
    }
    if ($null -eq $Body -or (Get-FogSha256Hex $Body) -ne $ExpectedSha256.ToLowerInvariant()) {
        $fail.Error = 'The image manifest does not match the hash the server gave; the disk was not changed.'
        return $fail
    }
    try {
        $o = [Text.Encoding]::UTF8.GetString($Body) | ConvertFrom-Json
    } catch {
        $fail.Error = 'The image manifest is not JSON; the disk was not changed.'
        return $fail
    }
    $files = @{}
    foreach ($f in @($o.files)) {
        $name = [string]$f.path
        $size = ConvertTo-FogWhole $f.size
        $sha = [string]$f.sha256
        if ($name -notmatch $script:FogNamePattern -or $name.EndsWith('.part') -or $null -eq $size -or $sha -cnotmatch '\A[0-9a-f]{64}\z') {
            $fail.Error = "The image manifest names a file the script does not read ('$name'); the disk was not changed."
            return $fail
        }
        if ($files.ContainsKey($name)) {
            $fail.Error = "The image manifest names $name twice; the disk was not changed."
            return $fail
        }
        $files[$name] = @{ Size = $size; Sha256 = $sha }
    }
    $needs = @('image.wim')
    if (-not $Imported) { $needs += 'image.json' }
    foreach ($need in $needs) {
        if (-not $files.ContainsKey($need)) {
            $fail.Error = "The image has no $need; it is not a WIM image. The disk was not changed."
            return $fail
        }
    }
    return @{ Files = $files; Error = '' }
}

<#
.SYNOPSIS
Why a downloaded file may not be used, or ''. Its size and SHA-256 must
be the manifest's; the deploy checks this before dism touches the file.
#>
function Get-FogFileRefusal {
    param([string]$Name, [hashtable]$Want, [long]$Bytes, [string]$Sha256)
    if ($null -eq $Want -or $Bytes -ne [long]$Want.Size) {
        return "$Name has $Bytes bytes, not the manifest's size; the image is not used."
    }
    if ($Sha256 -cne [string]$Want.Sha256) {
        return "$Name does not match the manifest hash; the image is not used."
    }
    return ''
}

<#
.SYNOPSIS
What a commit that timed out did, from two zero-length puts (probes).
.DESCRIPTION
A commit hashes the whole file; a large WIM can pass the web server's
proxy timeout (504) while PHP finishes the commit. A retried commit then
answers 409 whether the commit is still hashing or is done, so the script
asks the upload endpoint with two zero-length puts:
  - at the full size: 200 means the .part is there, whole and unlocked,
    so no commit ran: commit again ('recommit');
  - at 0, only after a 409 at the full size: 200 means the .part is gone
    ('gone'). The commit either renamed it or found a size or SHA-256
    mismatch and deleted it; the endpoint answers both the same way, so
    the caller uploads the file again. 409 means the .part is still there
    and locked, so the commit is still hashing ('wait').
Anything else is 'unknown', and the task fails.
#>
function Get-FogCommitVerdict {
    param([int]$AtSize, [int]$AtZero)
    if (200 -eq $AtSize) { return 'recommit' }
    if (409 -ne $AtSize) { return 'unknown' }
    if (200 -eq $AtZero) { return 'gone' }
    if (409 -eq $AtZero) { return 'wait' }
    return 'unknown'
}

<#
.SYNOPSIS
The numbers of a progress report, held inside the limits of the server:
@{ Done; Total; Elapsed; Rate; Remaining; Percent }. Rate is bytes for each
second.
#>
function Get-FogProgressNumbers {
    param([long]$Done, [long]$Total, [long]$ElapsedSeconds)
    if ($Total -lt 0) { $Total = 0 }
    if ($Done -lt 0) { $Done = 0 }
    if ($Done -gt $Total) { $Done = $Total }
    if ($ElapsedSeconds -lt 0) { $ElapsedSeconds = 0 }
    if ($ElapsedSeconds -gt 2592000) { $ElapsedSeconds = 2592000 }
    $rate = [long]0
    if ($ElapsedSeconds -gt 0) {
        $rate = [long][math]::Floor([double]$Done / $ElapsedSeconds)
    }
    $remaining = [long]0
    if ($rate -gt 0) {
        $remaining = [long][math]::Min(2592000, [math]::Ceiling([double]($Total - $Done) / $rate))
    }
    $percent = [double]0
    if ($Total -gt 0) {
        $percent = [math]::Round(100.0 * $Done / $Total, 2)
    }
    return @{ Done = $Done; Total = $Total; Elapsed = $ElapsedSeconds; Rate = $rate; Remaining = $remaining; Percent = $percent }
}

<#
.SYNOPSIS
The JSON body of POST /fos/v1/task/progress (FosProgress::parse()).
#>
function New-FogProgressBody {
    param(
        [string]$Mac,
        [string]$Token,
        [long]$Done,
        [long]$Total,
        [long]$ElapsedSeconds,
        [long]$PartitionBytes = 0
    )
    $n = Get-FogProgressNumbers $Done $Total $ElapsedSeconds
    $o = [ordered]@{
        mac = $Mac
        fogreporttoken = $Token
        bytes_done = $n.Done
        bytes_total = $n.Total
        rate_bps = $n.Rate
        elapsed_s = $n.Elapsed
        remaining_s = $n.Remaining
        percent = $n.Percent
    }
    if ($PartitionBytes -gt 0) {
        $o.partition_bytes = $PartitionBytes
    }
    return ($o | ConvertTo-Json -Compress)
}

<#
.SYNOPSIS
A size as FOGBase::formatByteSize() writes it.
#>
function Format-FogSize {
    param([long]$Bytes)
    $units = 'B', 'KiB', 'MiB', 'GiB', 'TiB', 'PiB', 'EiB'
    $power = 0
    if ($Bytes -gt 0) {
        $power = [int][math]::Min([math]::Floor([math]::Log($Bytes, 1024)), $units.Count - 1)
    }
    # Round() takes half to even, as PHP does. The format alone rounds half up.
    $size = [math]::Round($Bytes / [math]::Pow(1024, $power), 2)
    return [string]::Format([Globalization.CultureInfo]::InvariantCulture, '{0:0.00} {1}', $size, $units[$power])
}

<#
.SYNOPSIS
The status text of service/progress.php: rate@elapsed@remaining@copied@
total@percent. The rate is MiB for each minute. This endpoint takes the boot
token of a computer with no host record; /fos/v1/task/progress does not.
#>
function New-FogProgressStatus {
    param([long]$Done, [long]$Total, [long]$ElapsedSeconds)
    $n = Get-FogProgressNumbers $Done $Total $ElapsedSeconds
    $times = foreach ($s in $n.Elapsed, $n.Remaining) {
        '{0:00}:{1:00}:{2:00}' -f [math]::Floor($s / 3600), ([math]::Floor($s / 60) % 60), ($s % 60)
    }
    $invariant = [Globalization.CultureInfo]::InvariantCulture
    return @(
        ($n.Rate * 60 / $script:MiB).ToString('0.00', $invariant) + 'MiB'
        $times
        Format-FogSize $n.Done
        Format-FogSize $n.Total
        $n.Percent.ToString('0.00', $invariant)
    ) -join '@'
}

<#
.SYNOPSIS
reboot or shutdown: the X-FOG-Shutdown header of the checkout when the
server sent one (0 or 1), else the task's shutdown=1.
#>
function Get-FogEndAction {
    param([string]$Header, [string]$TaskShutdown)
    if ('1' -eq $Header) { return 'shutdown' }
    if ('0' -eq $Header) { return 'reboot' }
    if ('1' -eq $TaskShutdown) { return 'shutdown' }
    return 'reboot'
}

<#
.SYNOPSIS
A form body: each value URL-encoded.
#>
function ConvertTo-FogForm {
    param([System.Collections.IDictionary]$Fields)
    $parts = foreach ($k in $Fields.Keys) {
        [Uri]::EscapeDataString([string]$k) + '=' + [Uri]::EscapeDataString([string]$Fields[$k])
    }
    return ($parts -join '&')
}

<#
.SYNOPSIS
The form fields of the hostinfo.php request.
.DESCRIPTION
taskinfo=1 tells hostinfo.php that the boot menu already chose the storage
node. A locally staged WinPE (fog.ini boot=local, that exact value) never
passed the boot menu, so it leaves the field out and hostinfo.php chooses.
content=1 and contentup=1 both: the server mints the read token only for a
deploy and the upload token only for a capture.
#>
function New-FogTaskInfoFields {
    param([string]$Macs, [string]$HostKey, [string]$Boot)
    $fields = [ordered]@{
        mac = $Macs
        hosttoken = $HostKey
    }
    if ('local' -cne $Boot) {
        $fields['taskinfo'] = '1'
    }
    $fields['report'] = '1'
    $fields['content'] = '1'
    $fields['contentup'] = '1'
    $fields['engine'] = 'wim'
    $fields['winpever'] = $script:FogProtocol
    return $fields
}

<#
.SYNOPSIS
What a failed task does with the machine: 'reboot' or 'stay'.
.DESCRIPTION
A locally staged WinPE (fog.ini boot=local) can start with no task any more,
for example after a cancel. Before the check-in nothing was written to a
disk, so it reboots: the Boot Manager entry is one-time, the machine returns
to Windows, and the agent then tries PXE. After the check-in, and for every
PXE boot, the machine stays at a command prompt for the technician.
#>
function Get-FogFailAction {
    param([string]$Boot, [bool]$CheckedIn)
    if ('local' -ceq $Boot -and -not $CheckedIn) {
        return 'reboot'
    }
    return 'stay'
}

<#
.SYNOPSIS
Why hostinfo.php's reply offers no HTTPS transfer for this task, or ''.
Asked before the check-in, so a refused transport starts nothing.
#>
function Get-FogOfferRefusal {
    param([string]$Type, [System.Collections.IDictionary]$Info)
    $keys = 'fogcontenturl', 'fogcontentpin', 'fogcontenttoken', 'fogcontentmanifest', 'imgid'
    $why = 'The server offered no HTTPS content for this task; the disk was not changed.'
    if ('up' -eq $Type) {
        $keys = 'fogcontentupurl', 'fogcontentuppin', 'fogcontentuptoken'
        $why = 'The server offered no HTTPS upload for this capture; nothing was captured.'
    }
    foreach ($k in $keys) {
        if ('' -eq [string]$Info[$k]) {
            return $why
        }
    }
    return ''
}

<#
What a person does after a stop that names no task. A locally staged WinPE
restarts to Windows by itself, and the FOG agent does the rest, so it asks for
nothing.
#>
function Get-FogRestartHint {
    param([string]$Boot)
    if ('local' -ceq $Boot) {
        return ''
    }
    return ' Restart this computer from the network.'
}

<#
.SYNOPSIS
Why fog.ini does not say whose task this is, or '' when it does (#4563).
.DESCRIPTION
With the MACs of its network cards alone, the script could get the task of
another host. A boot token needs no host. An older FOG agent writes a fog.ini
that names no host, so a locally staged WinPE with neither key is let through.
#>
function Get-FogHostRefusal {
    param([hashtable]$Ini)
    $mac = [string]$Ini['fogmac']
    $task = [string]$Ini['fogtaskid']
    if ('' -ne [string]$Ini['fogtoken'] -or
        ('local' -ceq [string]$Ini['boot'] -and '' -eq $mac -and '' -eq $task)) {
        return ''
    }
    if ($mac -cnotmatch $script:FogMacPattern -or $task -cnotmatch $script:FogTaskPattern) {
        return 'The FOG server did not say which host this task is for, so no task was started and the disk was not changed.' + (Get-FogRestartHint ([string]$Ini['boot']))
    }
    return ''
}

# ------------------------------------------------------------ Windows parts

$script:FogLog = 'X:\fogwinpe.log'
$script:FogWeb = $null
$script:FogPin = ''
$script:FogBoot = ''
# fog.ini's fogtoken, '' for a registered host. Never log it.
$script:FogBootToken = ''
$script:FogCheckedIn = $false
$script:FogInfo = @{}
$script:FogExpectedPin = ''
$script:FogPinSeen = ''
$script:FogRewrite = $null
# fog.ini's fogmac, or the MACs of the network cards when it has none.
$script:FogMacs = ''
# fog.ini's fogtaskid, then the one of the server's answer. '' until one of
# them names the task.
$script:FogTaskID = ''
$script:FogDiskChanged = $false
$script:FogStarted = [DateTime]::UtcNow
$script:FogLastProgress = [DateTime]::MinValue

function Write-FogLog {
    param([string]$Text)
    $line = (Get-Date -Format 'HH:mm:ss') + ' ' + $Text
    Write-Host $line
    try { Add-Content -LiteralPath $script:FogLog -Value $line } catch { }
}

# The pin check. Runs inside the TLS handshake of each request. One request
# at a time, and KeepAlive is off, so $script:FogExpectedPin is the pin of
# the request being made, and every connection is checked.
$script:FogPinCallback = [Net.Security.RemoteCertificateValidationCallback] {
    param($source, $certificate, $chain, $errors)
    if ($null -eq $certificate) {
        return $false
    }
    $raw = $certificate.GetRawCertData()
    try { $script:FogPinSeen = Get-FogSpkiPin $raw } catch { $script:FogPinSeen = '(unreadable)' }
    return (Test-FogPin $script:FogExpectedPin $raw)
}

<#
.SYNOPSIS
A pinned HttpWebRequest. A URL on the master's address is sent to fog.ini's
ip= when WinPE cannot resolve the name (Get-FogWebTarget).
#>
function New-FogRequest {
    param([string]$Url, [string]$Method, [string]$Pin, [int]$TimeoutSec)
    if ($Pin -notmatch $script:FogPinPattern) {
        throw "No TLS pin for $Url; the script does not send an unpinned request."
    }
    $hostHeader = ''
    if ($null -ne $script:FogRewrite -and $Url.StartsWith($script:FogRewrite.From)) {
        $Url = $script:FogRewrite.To + $Url.Substring($script:FogRewrite.From.Length)
        $hostHeader = $script:FogRewrite.HostHeader
    }
    if ($Url -notmatch '\Ahttps://') {
        throw "Refusing a request that is not https: $Url"
    }
    $req = [Net.HttpWebRequest][Net.WebRequest]::Create($Url)
    $req.Method = $Method
    $req.KeepAlive = $false
    $req.AllowAutoRedirect = $false
    $req.UserAgent = 'FOG-WinPE/' + $script:FogProtocol
    $req.Timeout = $TimeoutSec * 1000
    $req.ReadWriteTimeout = $TimeoutSec * 1000
    $req.ServerCertificateValidationCallback = $script:FogPinCallback
    if ('' -ne $hostHeader) {
        $req.Host = $hostHeader
    }
    $script:FogExpectedPin = $Pin
    $script:FogPinSeen = ''
    return $req
}

<#
.SYNOPSIS
Throws the pin message when the last handshake served another key.
#>
function Assert-FogPinSeen {
    param([Net.HttpWebRequest]$Request)
    if ('' -ne $script:FogPinSeen -and $script:FogPinSeen -cne $script:FogExpectedPin) {
        throw "The TLS key of $($Request.RequestUri.Host) does not match the pin (served $script:FogPinSeen)."
    }
}

<#
.SYNOPSIS
Sends a request and reads the answer: @{ Status; Body; Shutdown; Task }. An HTTP
error status is an answer, not an exception. A transport failure throws,
naming a pin mismatch when that was the cause.
#>
function Get-FogAnswer {
    param([Net.HttpWebRequest]$Request, [byte[]]$Body = $null, [int]$Count = -1)
    try {
        if ($null -ne $Body) {
            if ($Count -lt 0) { $Count = $Body.Length }
            $Request.ContentLength = $Count
            $s = $Request.GetRequestStream()
            try {
                if ($Count -gt 0) { $s.Write($Body, 0, $Count) }
            } finally {
                $s.Close()
            }
        }
        $resp = $Request.GetResponse()
    } catch [Net.WebException] {
        $resp = $_.Exception.Response
        if ($null -eq $resp) {
            Assert-FogPinSeen $Request
            throw "Could not reach $($Request.RequestUri.Host): $($_.Exception.Message)"
        }
    }
    try {
        $reader = New-Object IO.StreamReader($resp.GetResponseStream(), [Text.Encoding]::UTF8)
        $text = $reader.ReadToEnd()
        $reader.Close()
        return @{
            Status = [int]$resp.StatusCode
            Body = $text
            Shutdown = [string]$resp.Headers['X-FOG-Shutdown']
            Task = [string]$resp.Headers['X-FOG-Task']
        }
    } finally {
        $resp.Close()
    }
}

<#
.SYNOPSIS
Runs a request up to $Tries times (three by default), with a backoff, while it throws (a
transport failure). An HTTP answer is returned as it is.
#>
function Invoke-FogRetry {
    param([scriptblock]$Do, [string]$What, [int]$Tries = 3)
    for ($try = 1; ; $try++) {
        try {
            return (& $Do)
        } catch {
            if ($try -ge $Tries) { throw }
            Write-FogLog "  $What failed ($($_.Exception.Message)); retrying"
            Start-Sleep -Seconds (5 * [math]::Pow(2, $try - 1))
        }
    }
}

<#
.SYNOPSIS
POSTs a form to the master and returns the answer. Retries a transport
failure up to three times with a backoff; an HTTP answer is returned.
#>
function Invoke-FogForm {
    param([string]$Path, [System.Collections.IDictionary]$Fields, [int]$TimeoutSec = 60, [int]$Tries = 3)
    $body = [Text.Encoding]::UTF8.GetBytes((ConvertTo-FogForm $Fields))
    return Invoke-FogRetry {
        $req = New-FogRequest ($script:FogWeb + $Path) 'POST' $script:FogPin $TimeoutSec
        $req.ContentType = 'application/x-www-form-urlencoded'
        Get-FogAnswer $req $body
    } $Path $Tries
}

<#
.SYNOPSIS
Adds the boot token to the fields of a request about the task, when there is
one. The server then finds the task by it, and never a task of a host that
has this MAC.
#>
function Add-FogBootToken {
    param([System.Collections.IDictionary]$Fields)
    if ('' -ne $script:FogBootToken) {
        $Fields['fogtoken'] = $script:FogBootToken
    }
}

<#
.SYNOPSIS
Posts a report to taskerror.php. It names the task that this script started
with, so the server does not take it for a newer task of the host (#4563).
#>
function Send-FogReport {
    param([string]$Type, [string]$Text)
    $f = [ordered]@{ mac = $script:FogMacs; type = $Type; script = 'fogwinpe'; text = $Text }
    Add-FogBootToken $f
    if ($script:FogInfo -and $script:FogInfo['fogreporttoken']) {
        $f['fogreporttoken'] = $script:FogInfo['fogreporttoken']
    }
    if ('' -ne $script:FogTaskID) {
        $f['taskid'] = $script:FogTaskID
    }
    return Invoke-FogForm 'service/taskerror.php' $f 30 2
}

<#
.SYNOPSIS
Reports a failure to the server (taskerror.php), shows it, and opens
cmd.exe for the technician. A locally staged WinPE that has not checked in
reboots after 30 seconds instead (Get-FogFailAction). Never returns.
-NoReport sends nothing, so a refused task stays as it is.
#>
function Stop-FogTask {
    param([string]$Message, [switch]$NoReport)
    $text = $Message
    if ($script:FogDiskChanged) {
        $text += ' The disk was changed; its old content is gone.'
    }
    Write-FogLog ''
    Write-FogLog "FAILED: $text"
    $action = Get-FogFailAction $script:FogBoot $script:FogCheckedIn
    if (-not $NoReport -and '' -ne $script:FogMacs -and $null -ne $script:FogWeb) {
        try {
            # An error ends the task. Before a reboot the task must stay, for
            # the PXE attempt, so it is only a warning.
            $type = 'error'
            if ('reboot' -eq $action) { $type = 'warning' }
            [void](Send-FogReport $type $text)
        } catch {
            Write-FogLog "  Could not report the failure to the server: $($_.Exception.Message)"
        }
    }
    Write-Host ''
    if ('reboot' -eq $action) {
        Write-FogLog 'Nothing was written to a disk; restarting in 30 seconds.'
        Start-Sleep -Seconds 30
        & wpeutil.exe reboot
        exit 1
    }
    Write-Host 'The task failed. A command prompt is open; X:\fogwinpe.log has the full log.'
    Write-Host 'Type exit to restart the machine.'
    # Same window: a new one opens on top of the reason above.
    Start-Process -FilePath "$env:SystemRoot\System32\cmd.exe" -Wait -NoNewWindow
    exit 1
}

<#
.SYNOPSIS
Logs a warning and reports it to the server (taskerror.php), which writes it
to the log of the task and leaves the task running. Never stops the task.
#>
function Send-FogWarning {
    param([string]$Text)
    Write-FogLog "Warning: $Text"
    try {
        $a = Send-FogReport 'warning' $Text
        if (200 -ne $a.Status) {
            Write-FogLog "  The server refused the warning: HTTP $($a.Status)"
        }
    } catch {
        Write-FogLog "  Could not report the warning to the server: $($_.Exception.Message)"
    }
}

<#
.SYNOPSIS
Posts progress, at most every 3 seconds unless forced: as JSON, or with a boot
token as the status text of service/progress.php. A refused or failed post is
logged, never fatal.
#>
function Send-FogProgress {
    param([long]$Done, [long]$Total, [long]$PartitionBytes = 0, [switch]$Force)
    $now = [DateTime]::UtcNow
    if (-not $Force -and ($now - $script:FogLastProgress).TotalSeconds -lt 3) {
        return
    }
    $script:FogLastProgress = $now
    $elapsed = [long]($now - $script:FogStarted).TotalSeconds
    if ('' -ne $script:FogBootToken) {
        try {
            $status = [Text.Encoding]::ASCII.GetBytes((New-FogProgressStatus $Done $Total $elapsed))
            # Every MAC: the task has only one of them.
            $f = [ordered]@{ mac = $script:FogMacs; status = [Convert]::ToBase64String($status) }
            Add-FogBootToken $f
            $a = Invoke-FogForm 'service/progress.php' $f 20 1
            # It answers a refusal with HTTP 200 and a text.
            $why = Get-FogRefusalText $a.Body
            if (200 -ne $a.Status -or '' -ne $why) {
                Write-FogLog "  progress refused: HTTP $($a.Status) $why"
            }
        } catch {
            Write-FogLog "  progress not sent: $($_.Exception.Message)"
        }
        return
    }
    $token = [string]$script:FogInfo['fogreporttoken']
    if ('' -eq $token) {
        return
    }
    $mac = ($script:FogMacs -split '\|')[0]
    $json = New-FogProgressBody $mac $token $Done $Total $elapsed $PartitionBytes
    try {
        $req = New-FogRequest ($script:FogWeb + 'fos/v1/task/progress') 'POST' $script:FogPin 20
        $req.ContentType = 'application/json'
        $a = Get-FogAnswer $req ([Text.Encoding]::UTF8.GetBytes($json))
        if (200 -ne $a.Status) {
            Write-FogLog "  progress refused: HTTP $($a.Status)"
        }
    } catch {
        Write-FogLog "  progress not sent: $($_.Exception.Message)"
    }
}

function Get-FogMacList {
    $macs = @(Get-CimInstance Win32_NetworkAdapterConfiguration -Filter 'IPEnabled=TRUE' |
            Where-Object { $_.MACAddress } |
            ForEach-Object { $_.MACAddress.ToLowerInvariant().Replace('-', ':') })
    return (($macs | Select-Object -Unique) -join '|')
}

function Wait-FogNetwork {
    for ($i = 0; $i -lt 60; $i++) {
        $up = @(Get-CimInstance Win32_NetworkAdapterConfiguration -Filter 'IPEnabled=TRUE' |
                Where-Object { @($_.IPAddress | Where-Object { $_ -and $_ -notmatch '^(169\.254\.|fe80:)' }).Count -gt 0 })
        if ($up.Count -gt 0) {
            return
        }
        Start-Sleep -Seconds 2
    }
    Stop-FogTask 'WinPE got no network address. Add the network driver of this machine to the WinPE media.'
}

<#
.SYNOPSIS
The body of a refusal for a message or the log: trimmed, at most 300 characters.
#>
function Get-FogRefusalText {
    param([string]$Body)
    $why = $Body.Trim()
    if ($why.Length -gt 300) { $why = $why.Substring(0, 300) }
    return $why
}

<#
.SYNOPSIS
hostgetkey.php, then hostinfo.php: the task's values and its tokens. With a
boot token, winpe/taskinfo.php alone.
#>
function Add-FogTaskHardware {
    param([System.Collections.IDictionary]$Fields)
    if ($null -eq $script:FogTaskHardware) {
        $system = $null
        try {
            $system = Get-CimInstance Win32_ComputerSystemProduct -ErrorAction Stop
        } catch {
            # The WMI component is optional in WinPE. A bound task still
            # requires the server to accept the resulting hardware fields.
        }
        $script:FogTaskHardware = [ordered]@{
            waiting_uuid = [string]$system.UUID
            waiting_serial = [string]$system.IdentifyingNumber
        }
    }
    foreach ($field in $script:FogTaskHardware.Keys) {
        if ($script:FogTaskHardware[$field]) {
            $Fields[$field] = $script:FogTaskHardware[$field]
        }
    }
}

function Get-FogTaskInfo {
    if ('' -ne $script:FogBootToken) {
        # A lost answer is asked for again: until the check-in, the server
        # replaces the read token that it gave before.
        $f = [ordered]@{ mac = $script:FogMacs }
        Add-FogBootToken $f
        $a = Invoke-FogForm 'service/winpe/taskinfo.php' $f 120
        $info = ConvertFrom-FogHostInfo $a.Body
        if (200 -eq $a.Status -and '' -ne [string]$info['type']) {
            return $info
        }
        Stop-FogTask "The server refused this task: $(Get-FogRefusalText $a.Body)" -NoReport
    }
    for ($try = 1; $try -le 3; $try++) {
        $keyFields = [ordered]@{ mac = $script:FogMacs }
        Add-FogTaskHardware $keyFields
        $key = Invoke-FogForm 'status/hostgetkey.php' $keyFields
        $hostKey = ([string]$key.Body).Trim()
        if ($hostKey -notmatch '\A[0-9a-f]{128}\z') {
            Write-FogLog "  hostgetkey.php: $hostKey"
            if ($try -lt 3) {
                Start-Sleep -Seconds (20 * $try)
                continue
            }
            Stop-FogTask "The server gave no host key: $hostKey"
        }
        $fields = New-FogTaskInfoFields $script:FogMacs $hostKey $script:FogBoot
        Add-FogTaskHardware $fields
        $a = Invoke-FogForm 'service/hostinfo.php' $fields 120 1
        $info = ConvertFrom-FogHostInfo $a.Body
        if ($info.Count -gt 0 -and $info.ContainsKey('type')) {
            return $info
        }
        Stop-FogTask "The server refused this task: $(Get-FogRefusalText $a.Body)"
    }
}

function Invoke-FogCheckIn {
    param([string]$Type)
    $f = [ordered]@{ mac = $script:FogMacs; type = $Type; engine = 'wim'; winpever = $script:FogProtocol }
    Add-FogTaskHardware $f
    Add-FogBootToken $f
    # The task this script has the tokens for. The server refuses another one.
    $f['taskid'] = [string]$script:FogInfo['fogtaskid']
    $last = ''
    $gone = 0
    while ($true) {
        # It waits through a transport failure, as the checkout does.
        try {
            $a = Invoke-FogForm 'service/Pre_Stage1.php' $f 60 3
            $body = ([string]$a.Body).Trim()
            if ('##@GO' -eq $body) {
                Write-FogLog 'Checked in.'
                return
            }
            if ($body -ne $last) {
                Write-FogLog "Check-in: $body"
                $last = $body
            }
            # A locally staged WinPE whose task is gone restarts to
            # Windows. Two answers in a row, because one failed query on the
            # server also looks like no task. An answer with an error status
            # says nothing about the task (#4563). A PXE boot stops, and the
            # person starts again at the boot menu. It sends no report: its
            # task has ended already.
            if ('none' -ceq $a.Task -and 200 -eq $a.Status) { $gone++ } else { $gone = 0 }
            if ($gone -ge 2) {
                if ('local' -ceq $script:FogBoot) {
                    Stop-FogTask 'The task this WinPE started with is no longer active; nothing was written to a disk.'
                }
                Stop-FogTask 'This task is no longer active; nothing was written to a disk.' -NoReport
            }
        } catch {
            Write-FogLog "Check-in: $($_.Exception.Message)"
        }
        Start-Sleep -Seconds 10
    }
}

function Invoke-FogCheckOut {
    param([string]$Type)
    $path = 'service/Post_Stage3.php'
    if ('up' -eq $Type) { $path = 'service/Post_Stage2.php' }
    $f = [ordered]@{ mac = $script:FogMacs; type = $Type; engine = 'wim'; winpever = $script:FogProtocol }
    Add-FogBootToken $f
    # As at the check-in: the server then never completes a newer task.
    $f['taskid'] = [string]$script:FogInfo['fogtaskid']
    $last = ''
    $gone = 0
    while ($true) {
        try {
            $a = Invoke-FogForm $path $f 300 3
            $body = ([string]$a.Body).Trim()
            if ('##' -eq $body) {
                Write-FogLog 'Task complete.'
                return $a.Shutdown
            }
            if ($body -ne $last) {
                Write-FogLog "Checkout: $body"
                $last = $body
            }
            # A canceled task never answers ##. Six answers in a row, because
            # a failed query on the server also looks like no task. This is
            # for each boot type: the answer is about the task that this WinPE
            # names, and a newer one does not change it. An error status counts as at the check-in.
            if ('none' -ceq $a.Task -and 200 -eq $a.Status) { $gone++ } else { $gone = 0 }
            if ($gone -ge 6) {
                Stop-FogTask 'This task is no longer active. FOG may not have recorded its result.' -NoReport
            }
        } catch {
            Write-FogLog "Checkout: $($_.Exception.Message)"
        }
        Start-Sleep -Seconds 10
    }
}

function Wait-FogDebug {
    if ('yes' -eq [string]$script:FogInfo['isdebug']) {
        Write-Host ''
        Write-Host 'Debug task: a command prompt is open before the first disk write.'
        Write-Host 'Type exit to continue the task. Do not close the window: that ends the script.'
        Start-Process -FilePath "$env:SystemRoot\System32\cmd.exe" -Wait -NoNewWindow
    }
}

function Get-FogFirmware {
    & wpeutil.exe UpdateBootInfo | Out-Null
    $t = (Get-ItemProperty HKLM:\System\CurrentControlSet\Control -Name PEFirmwareType).PEFirmwareType
    if (2 -eq $t) { return 'UEFI' }
    if (1 -eq $t) { return 'BIOS' }
    Stop-FogTask "WinPE reports an unknown firmware type ($t)."
}

<#
.SYNOPSIS
Reads one sector of a disk at a byte offset, or $null.
#>
function Read-FogSector {
    param([int]$DiskNumber, [long]$Offset, [int]$Length)
    $fs = $null
    try {
        $fs = New-Object IO.FileStream("\\.\PhysicalDrive$DiskNumber", [IO.FileMode]::Open, [IO.FileAccess]::Read, [IO.FileShare]::ReadWrite)
        [void]$fs.Seek($Offset, [IO.SeekOrigin]::Begin)
        $buf = New-Object byte[] $Length
        $got = 0
        while ($got -lt $Length) {
            $r = $fs.Read($buf, $got, $Length - $got)
            if ($r -le 0) { return $null }
            $got += $r
        }
        return , $buf
    } catch {
        return $null
    } finally {
        if ($null -ne $fs) { $fs.Dispose() }
    }
}

# Opens a file with the backup privilege, as a backup program does. C# 5: the
# csc.exe of .NET Framework reads no later syntax. AdjustTokenPrivileges
# returns true when it did not enable the privilege; only the last error tells.
$script:FogBackupSource = @'
using System;
using System.ComponentModel;
using System.IO;
using System.Runtime.InteropServices;
using Microsoft.Win32.SafeHandles;

public static class FogBackupFile
{
    [StructLayout(LayoutKind.Sequential)]
    private struct Luid
    {
        public uint Low;
        public int High;
    }

    [StructLayout(LayoutKind.Sequential)]
    private struct TokenPrivileges
    {
        public uint Count;
        public Luid Id;
        public uint Attributes;
    }

    [DllImport("kernel32.dll", ExactSpelling = true)]
    private static extern IntPtr GetCurrentProcess();

    [DllImport("kernel32.dll", ExactSpelling = true, SetLastError = true)]
    [return: MarshalAs(UnmanagedType.Bool)]
    private static extern bool CloseHandle(IntPtr handle);

    [DllImport("advapi32.dll", ExactSpelling = true, SetLastError = true)]
    [return: MarshalAs(UnmanagedType.Bool)]
    private static extern bool OpenProcessToken(IntPtr process, uint access, out IntPtr token);

    [DllImport("advapi32.dll", ExactSpelling = true, SetLastError = true, CharSet = CharSet.Unicode)]
    [return: MarshalAs(UnmanagedType.Bool)]
    private static extern bool LookupPrivilegeValueW(string system, string name, out Luid id);

    [DllImport("advapi32.dll", ExactSpelling = true, SetLastError = true)]
    [return: MarshalAs(UnmanagedType.Bool)]
    private static extern bool AdjustTokenPrivileges(IntPtr token, [MarshalAs(UnmanagedType.Bool)] bool disableAll,
        ref TokenPrivileges state, uint length, IntPtr previous, IntPtr previousLength);

    [DllImport("kernel32.dll", ExactSpelling = true, SetLastError = true, CharSet = CharSet.Unicode)]
    private static extern SafeFileHandle CreateFileW(string name, uint access, uint share, IntPtr security,
        uint disposition, uint flags, IntPtr template);

    private static IOException Failure(string call, int error)
    {
        return new IOException(call + ": " + new Win32Exception(error).Message + " (error " + error + ")");
    }

    private static void EnableBackupPrivilege()
    {
        IntPtr token;
        // TOKEN_ADJUST_PRIVILEGES and TOKEN_QUERY.
        if (!OpenProcessToken(GetCurrentProcess(), 0x28, out token))
        {
            throw Failure("OpenProcessToken", Marshal.GetLastWin32Error());
        }
        try
        {
            TokenPrivileges state = new TokenPrivileges();
            state.Count = 1;
            // SE_PRIVILEGE_ENABLED.
            state.Attributes = 2;
            if (!LookupPrivilegeValueW(null, "SeBackupPrivilege", out state.Id))
            {
                throw Failure("LookupPrivilegeValue", Marshal.GetLastWin32Error());
            }
            bool done = AdjustTokenPrivileges(token, false, ref state, 0, IntPtr.Zero, IntPtr.Zero);
            int error = Marshal.GetLastWin32Error();
            // ERROR_NOT_ALL_ASSIGNED comes with a true result.
            if (!done || error != 0)
            {
                throw Failure("AdjustTokenPrivileges", error);
            }
        }
        finally
        {
            CloseHandle(token);
        }
    }

    public static FileStream OpenRead(string path)
    {
        EnableBackupPrivilege();
        // GENERIC_READ; share read, write and delete; OPEN_EXISTING;
        // FILE_FLAG_BACKUP_SEMANTICS.
        SafeFileHandle handle = CreateFileW(path, 0x80000000, 7, IntPtr.Zero, 3, 0x02000000, IntPtr.Zero);
        int error = Marshal.GetLastWin32Error();
        if (handle.IsInvalid)
        {
            handle.Dispose();
            throw Failure("CreateFile", error);
        }
        try
        {
            return new FileStream(handle, FileAccess.Read);
        }
        catch
        {
            handle.Dispose();
            throw;
        }
    }
}
'@

<#
.SYNOPSIS
Opens a file for reading with the backup privilege, or throws the Windows
error. The C# is compiled here, so only a run that needs it pays for it.
#>
function Open-FogBackupFile {
    param([string]$Path)
    if ($null -eq ('FogBackupFile' -as [type])) {
        Add-Type -TypeDefinition $script:FogBackupSource
    }
    return [FogBackupFile]::OpenRead($Path)
}

<#
.SYNOPSIS
The first bytes of a file, or $null when they cannot be read.
.DESCRIPTION
The access list of hiberfil.sys gives SYSTEM no read right on Windows 11, so
an open that fails is tried again as a backup program does it. The file, its
access list and its owner are never changed.
#>
function Read-FogFileHead {
    param([string]$Path, [int]$Length)
    $fs = $null
    try {
        try {
            $fs = New-Object IO.FileStream($Path, [IO.FileMode]::Open, [IO.FileAccess]::Read, [IO.FileShare]::ReadWrite)
        } catch {
            Write-FogLog "  $Path did not open ($($_.Exception.GetBaseException().Message)); trying with the backup privilege."
            $fs = Open-FogBackupFile $Path
        }
        $buf = New-Object byte[] $Length
        $got = $fs.Read($buf, 0, $Length)
        # Too few bytes answer nothing, so the capture stops.
        if ($got -lt $Length) { throw "only $got of $Length bytes" }
        return , $buf
    } catch {
        Write-FogLog "  Could not read ${Path}: $($_.Exception.GetBaseException().Message)"
        return $null
    } finally {
        if ($null -ne $fs) { $fs.Dispose() }
    }
}

<#
.SYNOPSIS
Runs a native program and returns its output lines, stderr included.
PowerShell 5.1 turns a native stderr line into a terminating error under
Stop, so the call runs under Continue; the caller reads $LASTEXITCODE.
#>
function Invoke-FogNative {
    param([string]$Exe, [string[]]$Arguments)
    $ErrorActionPreference = 'Continue'
    return @(& $Exe @Arguments 2>&1 | ForEach-Object { [string]$_ })
}

<#
.SYNOPSIS
Runs diskpart with a script and logs its output. Returns @{ Exit; Out }.
#>
function Invoke-FogDiskpartRun {
    param([string]$Script)
    # PowerShell 5.1 turns a native stderr line into a terminating error
    # under Stop; Continue keeps it a line, and the exit code decides.
    $ErrorActionPreference = 'Continue'
    $file = 'X:\fog-diskpart.txt'
    [IO.File]::WriteAllText($file, $Script, [Text.Encoding]::ASCII)
    $out = @(& diskpart.exe /s $file 2>&1 | ForEach-Object { [string]$_ })
    $rc = $LASTEXITCODE
    $out | ForEach-Object { Add-Content -LiteralPath $script:FogLog -Value "  diskpart: $_" }
    return @{ Exit = $rc; Out = $out }
}

<#
.SYNOPSIS
Runs diskpart with a script; stops the task on a non-zero exit.
#>
function Invoke-FogDiskpart {
    param([string]$Script, [string]$What)
    $run = Invoke-FogDiskpartRun $Script
    if (0 -ne $run.Exit) {
        $tail = (@($run.Out) | Select-Object -Last 5) -join ' / '
        Stop-FogTask "diskpart failed to $What (exit $($run.Exit)): $tail"
    }
}

<#
.SYNOPSIS
Runs dism.exe, posting progress from its percent lines. Stops the task on
a non-zero exit with the last lines of dism.log.
#>
function Invoke-FogDism {
    param([string[]]$Arguments, [long]$Total, [long]$PartitionBytes = 0, [string]$What)
    # As in Invoke-FogDiskpart: a stderr line must not end the task.
    $ErrorActionPreference = 'Continue'
    Write-FogLog "  dism $($Arguments -join ' ')"
    & dism.exe @Arguments 2>&1 | ForEach-Object {
        $line = [string]$_
        $pct = ConvertFrom-FogDismProgress $line
        if ($null -ne $pct) {
            Send-FogProgress ([long]($Total * $pct / 100)) $Total $PartitionBytes
        } elseif ($line -match '\S') {
            Add-Content -LiteralPath $script:FogLog -Value "  dism: $line"
        }
    }
    $rc = $LASTEXITCODE
    if (0 -ne $rc) {
        $log = 'X:\Windows\Logs\DISM\dism.log'
        $tail = ''
        if (Test-Path -LiteralPath $log) {
            $tail = (Get-Content -LiteralPath $log -Tail 20) -join "`n"
        }
        Stop-FogTask "dism failed to $What (exit $rc). $log ends with:`n$tail"
    }
}

<#
.SYNOPSIS
The URL of one file of the image on the node.
#>
function Get-FogContentFileUrl {
    param([string]$Name)
    return $script:FogInfo['fogcontenturl'] + '?op=file&imageid=' + [Uri]::EscapeDataString($script:FogInfo['imgid']) + '&path=' + [Uri]::EscapeDataString($Name)
}

<#
.SYNOPSIS
The size of the whole file that an answer to a one-byte request names: the
total of Content-Range in a 206, Content-Length in a 200. -1 means that the
answer does not say (#3574).
#>
function Get-FogAnswerFileSize {
    param([int]$Code, [string]$ContentRange, [long]$ContentLength)
    if (206 -eq $Code -and $ContentRange -match '\A\s*bytes\s+[0-9]+-[0-9]+/([0-9]{1,18})\s*\z') {
        return [long]$Matches[1]
    }
    if (200 -eq $Code -and $ContentLength -ge 0) {
        return $ContentLength
    }
    return [long]-1
}

<#
.SYNOPSIS
Stops the task when the node cannot send a file, or has it with another size
than the manifest. It reads one byte.
.DESCRIPTION
The deploy calls it just before it clears the disk. The manifest says that
the node has the file, not that its web server can read it now, nor that it
is still the same file (#3574). An answer with no size does not stop the
deploy: Save-FogContentFile checks the size and the SHA-256 after the
download.
#>
function Assert-FogContentFile {
    param([string]$Name, [long]$Size)
    $url = Get-FogContentFileUrl $Name
    for ($try = 1; ; $try++) {
        $code = 0
        $read = $false
        $total = [long]-1
        $why = 'the answer was empty'
        $req = New-FogRequest $url 'GET' ([string]$script:FogInfo['fogcontentpin']) 60
        $req.Headers['Authorization'] = 'Bearer ' + $script:FogInfo['fogcontenttoken']
        $req.AddRange(0, 0)
        try {
            $resp = $req.GetResponse()
            $code = [int]$resp.StatusCode
            $read = $resp.GetResponseStream().ReadByte() -ge 0
            try {
                $total = Get-FogAnswerFileSize $code ([string]$resp.Headers['Content-Range']) $resp.ContentLength
            } catch {
                $total = [long]-1
            }
        } catch [Net.WebException] {
            $why = $_.Exception.Message
            if ($null -ne $_.Exception.Response) {
                $code = [int]$_.Exception.Response.StatusCode
            }
        } catch {
            $why = $_.Exception.Message
        } finally {
            # Not Close(): that reads the rest of a 200 answer, the whole file.
            $req.Abort()
        }
        if (0 -ne $code -and @(200, 206) -notcontains $code) {
            Stop-FogTask "The storage node cannot send $Name (HTTP $code). The disk was not changed."
        }
        if ($read) {
            if ($total -lt 0) {
                Write-FogLog "  The storage node did not say the size of $Name; it is checked after the download."
            } elseif ($total -ne $Size) {
                Stop-FogTask "$Name on the storage node has $total bytes, and the manifest says $Size. The disk was not changed."
            }
            return
        }
        try { Assert-FogPinSeen $req } catch { Stop-FogTask "$($_.Exception.Message) The disk was not changed." }
        if ($try -ge 3) {
            Stop-FogTask "Could not read $Name from the storage node. The disk was not changed."
        }
        Write-FogLog "  $Name check failed ($why); retrying"
        Start-Sleep -Seconds (5 * $try)
    }
}

<#
.SYNOPSIS
GETs one file from the node into Path, checking its size and SHA-256
against the manifest as it arrives. Resumes with Range after a failure
when the server sends Accept-Ranges: bytes, else starts the file again.
#>
function Save-FogContentFile {
    param([string]$Name, [hashtable]$Want, [string]$Path, [switch]$Progress)
    $url = Get-FogContentFileUrl $Name
    $pin = [string]$script:FogInfo['fogcontentpin']
    $size = [long]$Want.Size
    $sha = [Security.Cryptography.SHA256]::Create()
    $out = New-Object IO.FileStream($Path, [IO.FileMode]::Create, [IO.FileAccess]::Write, [IO.FileShare]::None)
    $done = [long]0
    $ranges = $false
    $buf = New-Object byte[] 1048576
    try {
        for ($try = 1; ; $try++) {
            if ($try -gt 4) {
                Stop-FogTask "Could not download $Name from the storage node."
            }
            try {
                $req = New-FogRequest $url 'GET' $pin 300
                $req.Headers['Authorization'] = 'Bearer ' + $script:FogInfo['fogcontenttoken']
                if ($done -gt 0 -and $ranges) {
                    $req.AddRange($done)
                } elseif ($done -gt 0) {
                    $sha.Dispose()
                    $sha = [Security.Cryptography.SHA256]::Create()
                    $out.SetLength(0)
                    $done = 0
                }
                try {
                    $resp = $req.GetResponse()
                } catch [Net.WebException] {
                    $r = $_.Exception.Response
                    if ($null -ne $r) {
                        $code = [int]$r.StatusCode
                        $r.Close()
                        Stop-FogTask "The storage node refused $Name (HTTP $code)."
                    }
                    Assert-FogPinSeen $req
                    throw
                }
                try {
                    $code = [int]$resp.StatusCode
                    if ($done -gt 0 -and 206 -ne $code) {
                        # The node ignored the range: start the file again.
                        $sha.Dispose()
                        $sha = [Security.Cryptography.SHA256]::Create()
                        $out.SetLength(0)
                        $done = 0
                    }
                    $ranges = 'bytes' -eq [string]$resp.Headers['Accept-Ranges']
                    $in = $resp.GetResponseStream()
                    while (($n = $in.Read($buf, 0, $buf.Length)) -gt 0) {
                        if ($done + $n -gt $size) {
                            Stop-FogTask "$Name is larger than the manifest says; the image is not used."
                        }
                        $out.Write($buf, 0, $n)
                        [void]$sha.TransformBlock($buf, 0, $n, $null, 0)
                        $done += $n
                        if ($Progress) { Send-FogProgress $done $size }
                    }
                } finally {
                    $resp.Close()
                }
                if ($done -eq $size) { break }
                Write-FogLog "  $Name ended at $done of $size bytes; retrying"
            } catch {
                if ($_.Exception.Message -like '*does not match the pin*') {
                    Stop-FogTask $_.Exception.Message
                }
                Write-FogLog "  $Name download failed at $done bytes ($($_.Exception.Message)); retrying"
                Start-Sleep -Seconds (5 * $try)
            }
        }
        [void]$sha.TransformFinalBlock($buf, 0, 0)
        $why = Get-FogFileRefusal $Name $Want $done (ConvertTo-FogHex $sha.Hash)
        if ('' -ne $why) { Stop-FogTask $why }
    } finally {
        $out.Dispose()
        $sha.Dispose()
    }
}

function Get-FogManifestFiles {
    param([bool]$Imported = $false)
    $url = $script:FogInfo['fogcontenturl'] + '?op=manifest&imageid=' + [Uri]::EscapeDataString($script:FogInfo['imgid'])
    # The raw bytes, not Get-FogAnswer's text: their SHA-256 is checked.
    for ($try = 1; ; $try++) {
        $req = New-FogRequest $url 'GET' $script:FogInfo['fogcontentpin'] 60
        $req.Headers['Authorization'] = 'Bearer ' + $script:FogInfo['fogcontenttoken']
        try {
            $resp = $req.GetResponse()
            break
        } catch [Net.WebException] {
            $r = $_.Exception.Response
            if ($null -ne $r) {
                $code = [int]$r.StatusCode
                $r.Close()
                Stop-FogTask "The storage node refused the image manifest (HTTP $code); the disk was not changed."
            }
            try { Assert-FogPinSeen $req } catch { Stop-FogTask "$($_.Exception.Message) The disk was not changed." }
            if ($try -ge 3) {
                Stop-FogTask "Could not read the image manifest: $($_.Exception.Message) The disk was not changed."
            }
            Write-FogLog "  manifest failed ($($_.Exception.Message)); retrying"
            Start-Sleep -Seconds (5 * [math]::Pow(2, $try - 1))
        }
    }
    try {
        $ms = New-Object IO.MemoryStream
        $resp.GetResponseStream().CopyTo($ms)
        $body = $ms.ToArray()
    } finally {
        $resp.Close()
    }
    $m = Test-FogManifest $body ([string]$script:FogInfo['fogcontentmanifest']) $Imported
    if ('' -ne $m.Error) { Stop-FogTask $m.Error }
    return $m.Files
}

# ----------------------------------------------------------------- deploy

<#
.SYNOPSIS
Writes a prompt and reads one line from the keyboard, or $null after
Seconds. Throws when there is no console.
#>
function Read-FogLine {
    param([string]$Prompt, [int]$Seconds)
    Write-Host $Prompt -NoNewline
    # An earlier key press must not answer this prompt.
    while ([Console]::KeyAvailable) {
        [void][Console]::ReadKey($true)
    }
    $line = ''
    # A Stopwatch, not the clock: WinPE can set the clock at any time.
    $watch = [Diagnostics.Stopwatch]::StartNew()
    while ($watch.Elapsed.TotalSeconds -lt $Seconds) {
        if (-not [Console]::KeyAvailable) {
            Start-Sleep -Milliseconds 50
            continue
        }
        $key = [Console]::ReadKey($true)
        if ([ConsoleKey]::Enter -eq $key.Key) {
            Write-Host ''
            return $line
        }
        if ([ConsoleKey]::Backspace -eq $key.Key) {
            if ($line.Length -gt 0) {
                $line = $line.Substring(0, $line.Length - 1)
                Write-Host "`b `b" -NoNewline
            }
        } elseif (-not [char]::IsControl($key.KeyChar)) {
            $line += $key.KeyChar
            Write-Host $key.KeyChar -NoNewline
        }
    }
    Write-Host ''
    return $null
}

<#
.SYNOPSIS
The disk this deploy writes: the person at the computer chooses it when the
task asks for that, else Select-FogDisk does. Returns @{ Disk; Error }.
#>
function Get-FogDeployDisk {
    $disks = @(Get-Disk)
    $pool = @(Get-FogDiskPool $disks)
    $fdrive = [string]$script:FogInfo['fdrive']
    if (Test-FogAskDisk ([string]$script:FogInfo['diskselect']) $pool $fdrive) {
        return Select-FogDiskByMenu $pool { param([string]$prompt) Read-FogLine $prompt 300 } ([string]$script:FogInfo['imagename'])
    }
    return Select-FogDisk $disks $fdrive
}

<#
.SYNOPSIS
The size of a file, or 0 when it is missing. winre.wim is a hidden system
file, so -Force.
#>
function Get-FogFileSize {
    param([string]$Path)
    $item = Get-Item -LiteralPath $Path -Force -ErrorAction SilentlyContinue
    if ($item -isnot [IO.FileInfo]) { return [long]0 }
    return [long]$item.Length
}

<#
.SYNOPSIS
Whether WinPE uses a drive letter. Not Test-Path: it can answer false for a
letter whose volume cannot be read.
#>
function Test-FogDriveLetter {
    param([string]$Letter)
    return @([IO.DriveInfo]::GetDrives() | Where-Object { "${Letter}:\" -eq $_.Name }).Count -gt 0
}

<#
.SYNOPSIS
Copies winre.wim to the recovery partition. A copy, not a move: a failed
step then leaves Windows as the image had it.
.DESCRIPTION
A new NTFS volume lets every user change its files. \Recovery first gets
full access for Administrators and SYSTEM only, with no inherited entry, and
all that goes into it inherits this. By SID, because Windows translates the
account names.
#>
function Copy-FogRecoveryFile {
    $null = New-Item -ItemType Directory -Force -Path 'R:\Recovery'
    $out = Invoke-FogNative icacls.exe @('R:\Recovery', '/inheritance:r', '/grant:r', '*S-1-5-32-544:(OI)(CI)F', '*S-1-5-18:(OI)(CI)F')
    if (0 -ne $LASTEXITCODE) {
        throw "icacls failed (exit $LASTEXITCODE): $($out -join ' / ')"
    }
    $null = New-Item -ItemType Directory -Force -Path 'R:\Recovery\WindowsRE'
    Copy-Item -LiteralPath 'W:\Windows\System32\Recovery\winre.wim' -Destination 'R:\Recovery\WindowsRE\winre.wim' -Force
}

<#
.SYNOPSIS
Runs one step of Add-FogRecovery. An exception is logged, and the step then
gives $Failed.
#>
function Invoke-FogRecoveryStep {
    param([scriptblock]$Do, $Failed)
    try {
        return (& $Do)
    } catch {
        Write-FogLog "  recovery partition: $($_.Exception.Message)"
        return $Failed
    }
}

<#
.SYNOPSIS
Takes back what a failed step of Add-FogRecovery did. Every script runs,
whatever the one before it did. Returns the sentence that the warning gets
when Windows did not get the space back, or ''.
.DESCRIPTION
-NoLetter: the create script failed, so R was never given to the new
partition and can be another volume. No script may then select it.
#>
function Undo-FogRecovery {
    param([switch]$NoLetter)
    $scripts = @(New-FogRecoveryUndo)
    if ($NoLetter) { $scripts = @($scripts[0], $scripts[2]) }
    $exit = -1
    foreach ($text in $scripts) {
        $exit = Invoke-FogRecoveryStep { (Invoke-FogDiskpartRun $text).Exit } -1
        Write-FogLog "  undo: $(($text -split "`r`n")[0..1] -join ', '): diskpart exit $exit"
    }
    if (0 -ne $exit) { return ' Some disk space was not given back to Windows.' }
    return ''
}

<#
.SYNOPSIS
The last step of a deploy with the recovery partition option (#3578): the
staging partition becomes more Windows and a recovery partition with WinRE.
.DESCRIPTION
Windows is installed when this runs, so a failed step gives a warning and
the deploy finishes. Before the create script, a failure ends in the plain
finish. From there to reagentc /setreimage, it is undone. After that Windows
points at the partition, so it stays.
Not checked: the word "Enabled". /info may show Disabled here, and the words
are translated. The exit code of reagentc /enable is the check.
#>
function Add-FogRecovery {
    param([int]$DiskNumber, [string]$Firmware, [long]$StagingMiB)
    $reagentc = 'W:\Windows\System32\reagentc.exe'
    $why = ''
    $bytes = [long](Invoke-FogRecoveryStep { Get-FogFileSize 'W:\Windows\System32\Recovery\winre.wim' } 0)
    $recoveryMiB = Get-FogRecoveryMiB $bytes
    if ($bytes -lt 1) {
        $why = 'No recovery partition was made: the image has no winre.wim in \Windows\System32\Recovery. Windows is installed.'
    } elseif (Invoke-FogRecoveryStep { Test-FogDriveLetter 'R' } $true) {
        $why = 'No recovery partition was made: drive letter R: is in use in WinPE. Windows is installed.'
    } elseif ($recoveryMiB -ge $StagingMiB) {
        $why = 'No recovery partition was made: winre.wim is too large for the reserved space. Windows is installed.'
    }
    if ('' -ne $why) {
        Invoke-FogDiskpart (New-FogDiskpartFinish) 'remove the staging partition'
        Send-FogWarning $why
        return
    }
    Write-FogLog "Making the recovery partition ($recoveryMiB MiB)."
    $exit = Invoke-FogRecoveryStep { (Invoke-FogDiskpartRun (New-FogRecoveryCreate $DiskNumber $StagingMiB $recoveryMiB)).Exit } -1
    if (0 -ne $exit) {
        $left = Undo-FogRecovery -NoLetter
        Send-FogWarning "No recovery partition was made: diskpart failed (exit $exit). Windows is installed.$left"
        return
    }
    $copied = Invoke-FogRecoveryStep {
        Copy-FogRecoveryFile
        $bytes -eq (Get-FogFileSize 'R:\Recovery\WindowsRE\winre.wim')
    } $false
    if (-not $copied) {
        $left = Undo-FogRecovery
        Send-FogWarning "No recovery partition was made: winre.wim could not be copied. Windows is installed.$left"
        return
    }
    $exit = Invoke-FogRecoveryStep {
        $out = Invoke-FogNative $reagentc @('/setreimage', '/path', 'R:\Recovery\WindowsRE', '/target', 'W:\Windows')
        $rc = $LASTEXITCODE
        Write-FogLog "  reagentc /setreimage: $($out -join ' / ')"
        $rc
    } -1
    if (0 -ne $exit) {
        $left = Undo-FogRecovery
        Send-FogWarning "No recovery partition was made: reagentc failed (exit $exit). Windows is installed.$left"
        return
    }
    $known = Invoke-FogRecoveryStep {
        $out = (Invoke-FogNative $reagentc @('/info', '/target', 'W:\Windows')) -join "`n"
        $rc = $LASTEXITCODE
        Write-FogLog "  reagentc /info: $out"
        0 -eq $rc -and ((Test-FogRecoveryPath $out) -or
            (Test-FogRecoveryPath ([IO.File]::ReadAllText('W:\Windows\System32\Recovery\ReAgent.xml'))))
    } $false
    if (-not $known) {
        Send-FogWarning 'The recovery partition was made, but FOG could not confirm that Windows uses it. Run reagentc /info in Windows.'
    }
    # An image without sysprep has no setup phase that enables WinRE. From
    # WinPE, reagentc enables it for the loader entry that bcdboot wrote.
    $exit = Invoke-FogRecoveryStep {
        $store = 'S:\EFI\Microsoft\Boot\BCD'
        if ('BIOS' -eq $Firmware) { $store = 'S:\Boot\BCD' }
        # /v shows each identifier as a GUID; the first one is the entry's own.
        $out = (Invoke-FogNative bcdedit.exe @('/store', $store, '/enum', '{default}', '/v')) -join "`n"
        $guid = [regex]::Match($out, '\{[0-9a-fA-F]{8}(-[0-9a-fA-F]{4}){3}-[0-9a-fA-F]{12}\}').Value
        if ('' -eq $guid) { throw "no loader entry in ${store}: $out" }
        $out = Invoke-FogNative $reagentc @('/enable', '/osguid', $guid)
        $rc = $LASTEXITCODE
        Write-FogLog "  reagentc /enable /osguid ${guid}: $($out -join ' / ')"
        $rc
    } -1
    if (0 -ne $exit) {
        Send-FogWarning "The recovery partition was made, but Windows RE was not enabled (exit $exit). Run reagentc /enable as administrator in Windows."
    }
    $exit = Invoke-FogRecoveryStep { (Invoke-FogDiskpartRun (New-FogRecoveryMark $Firmware)).Exit } -1
    if (0 -ne $exit) {
        Send-FogWarning "The recovery partition was made, but it could not be hidden (diskpart exit $exit)."
    }
}

<#
.SYNOPSIS
Runs $Do with the Power key of the current control set of the Windows on this
drive.
.DESCRIPTION
Loads the SYSTEM registry hive first, and unloads it on every path.
The key has no root in front: FOGSRC\ControlSet001\Control\Session Manager\Power.
Throws when the hive does not load, names no current control set or does not
unload. Windows can hold a change to a loaded hive in memory, so a failed
unload is a failure too.
An error in $Do goes to the caller as it is.
#>
function Invoke-FogSystemHive {
    param([string]$Letter, [scriptblock]$Do)
    $out = Invoke-FogNative reg.exe @('load', 'HKLM\FOGSRC', "${Letter}:\Windows\System32\config\SYSTEM")
    if (0 -ne $LASTEXITCODE) {
        throw "reg load failed (exit $LASTEXITCODE): $($out -join ' / ')"
    }
    try {
        $set = [int](Get-ItemProperty HKLM:\FOGSRC\Select -Name Current).Current
        if ($set -lt 1) { throw 'the registry names no current control set' }
        & $Do ('FOGSRC\ControlSet{0:d3}\Control\Session Manager\Power' -f $set)
    } finally {
        # A key that PowerShell still has open keeps the hive loaded.
        [GC]::Collect()
        [GC]::WaitForPendingFinalizers()
        $out = Invoke-FogNative reg.exe @('unload', 'HKLM\FOGSRC')
        $why = ''
        if (0 -ne $LASTEXITCODE) {
            $why = "reg unload failed (exit $LASTEXITCODE): $($out -join ' / ')"
            # Logged here too: after an error in $Do, the throw below does not run.
            Write-FogLog "  $why"
        }
    }
    if ('' -ne $why) { throw $why }
}

<#
.SYNOPSIS
Turns Fast Startup off in the deployed Windows (#3790). A failure is a
warning: Windows is installed, so the deploy goes on.
#>
function Disable-FogFastStartup {
    param([string]$Letter)
    try {
        Invoke-FogSystemHive $Letter {
            param([string]$Key)
            Set-FogRegistryDword $Key 'HiberbootEnabled' 0
        }
        Write-FogLog 'Fast Startup is turned off in the deployed Windows.'
    } catch {
        Send-FogWarning "Fast Startup was not turned off in the deployed Windows: $($_.Exception.GetBaseException().Message)"
    }
}

function Invoke-FogDeploy {
    # Exactly 1. An older server sends no key, and the option is then off.
    $recovery = '1' -ceq [string]$script:FogInfo['wimrecovery']
    $fastStartupOff = '1' -ceq [string]$script:FogInfo['wimfaststartupoff']
    $index = Get-FogWimIndex ([string]$script:FogInfo['wimindex'])
    $imported = Get-FogImportedBytes ([string]$script:FogInfo['wimappliedbytes'])
    if (0 -eq $index -or -1 -eq $imported) {
        Stop-FogTask 'The server sent WIM values that the script does not read; the disk was not changed.'
    }
    $files = Get-FogManifestFiles ($imported -gt 0)
    if ($imported -gt 0) {
        # An image.json here is from an old capture, not from this file.
        $image = @{ WimBytes = [long]$files['image.wim'].Size; AppliedBytes = $imported }
    } else {
        # A capture has one index.
        $index = 1
        Save-FogContentFile 'image.json' $files['image.json'] 'X:\fog-image.json'
        $parsed = ConvertFrom-FogImageJson ([IO.File]::ReadAllText('X:\fog-image.json'))
        if ('' -ne $parsed.Error) { Stop-FogTask $parsed.Error }
        $image = $parsed.Image
        if ([long]$files['image.wim'].Size -ne $image.WimBytes) {
            Stop-FogTask 'image.json and the manifest disagree on the size of image.wim; the disk was not changed.'
        }
    }
    $firmware = Get-FogFirmware
    $pick = Get-FogDeployDisk
    if ('' -ne $pick.Error) { Stop-FogTask $pick.Error }
    $disk = $pick.Disk
    Write-FogLog "Target: disk $($disk.Number) $($disk.FriendlyName), $($disk.Size) bytes, $($disk.BusType), $firmware"
    $plan = Get-FogDeployPlan $firmware ([long]$disk.Size) $image -Recovery:$recovery
    if ('' -ne $plan.Error) { Stop-FogTask $plan.Error }
    foreach ($letter in 'S', 'T', 'W') {
        if (Test-Path -LiteralPath "${letter}:\") {
            Stop-FogTask "Drive letter ${letter}: is in use in WinPE; the deploy needs S:, T: and W:. The disk was not changed."
        }
    }
    Wait-FogDebug
    Assert-FogContentFile 'image.wim' ([long]$files['image.wim'].Size)
    # Re-read the disk just before clean: a disk that appeared or changed
    # since the choice stops the deploy.
    $again = $null
    try { $again = Get-Disk -Number $disk.Number } catch { $again = $null }
    if (-not (Test-FogSameDisk $disk $again)) {
        Stop-FogTask "Disk $($disk.Number) changed after it was chosen; the disk was not changed."
    }
    $script:FogDiskChanged = $true
    Write-FogLog "Partitioning disk $($disk.Number) ($firmware)."
    Invoke-FogDiskpart (New-FogDiskpartScript ([int]$disk.Number) $firmware $plan.StagingMiB) 'partition the disk'
    Write-FogLog 'Downloading image.wim.'
    Save-FogContentFile 'image.wim' $files['image.wim'] 'T:\image.wim' -Progress
    Send-FogProgress $image.WimBytes $image.WimBytes -Force
    Write-FogLog 'Applying image.wim.'
    $script:FogStarted = [DateTime]::UtcNow
    Invoke-FogDism @('/Apply-Image', '/ImageFile:T:\image.wim', "/Index:$index", '/ApplyDir:W:\') $image.AppliedBytes 0 'apply the image'
    Send-FogProgress $image.AppliedBytes $image.AppliedBytes -Force
    Write-FogLog 'Writing the boot files.'
    $out = Invoke-FogNative bcdboot.exe @('W:\Windows', '/s', 'S:', '/f', $firmware)
    if (0 -ne $LASTEXITCODE) {
        Stop-FogTask "bcdboot failed (exit $LASTEXITCODE): $($out -join ' ')"
    }
    if ($recovery) {
        Add-FogRecovery ([int]$disk.Number) $firmware $plan.StagingMiB
    } else {
        Invoke-FogDiskpart (New-FogDiskpartFinish) 'remove the staging partition'
    }
    # Last, so a hive that does not unload cannot disturb diskpart or reagentc.
    if ($fastStartupOff) { Disable-FogFastStartup 'W' }
}

# ---------------------------------------------------------------- capture

function Send-FogPut {
    param([string]$Name, [long]$Offset, [byte[]]$Buffer, [int]$Count)
    $url = $script:FogInfo['fogcontentupurl'] + '?op=put&path=' + [Uri]::EscapeDataString($Name) + "&offset=$Offset"
    $req = New-FogRequest $url 'PUT' $script:FogInfo['fogcontentuppin'] 300
    $req.Headers['Authorization'] = 'Bearer ' + $script:FogInfo['fogcontentuptoken']
    $req.ContentType = 'application/octet-stream'
    return (Get-FogAnswer $req $Buffer $Count).Status
}

function Send-FogUploadOp {
    param([string]$Query, [int]$TimeoutSec)
    $req = New-FogRequest ($script:FogInfo['fogcontentupurl'] + '?' + $Query) 'POST' $script:FogInfo['fogcontentuppin'] $TimeoutSec
    $req.Headers['Authorization'] = 'Bearer ' + $script:FogInfo['fogcontentuptoken']
    return (Get-FogAnswer $req ([byte[]]@()))
}

<#
.SYNOPSIS
Puts one file in pieces of 32 MiB at their offsets, and returns its size
and SHA-256. A put that fails is retried; a zero-length put at the next
offset tells whether the failed one landed.
#>
function Send-FogUploadParts {
    param([string]$Path, [string]$Name, [long]$PartitionBytes)
    $size = (Get-Item -LiteralPath $Path).Length
    $sha = [Security.Cryptography.SHA256]::Create()
    $in = New-Object IO.FileStream($Path, [IO.FileMode]::Open, [IO.FileAccess]::Read, [IO.FileShare]::Read)
    $buf = New-Object byte[] $script:FogPiece
    $offset = [long]0
    try {
        while ($offset -lt $size) {
            $count = 0
            while ($count -lt $buf.Length) {
                $r = $in.Read($buf, $count, $buf.Length - $count)
                if ($r -le 0) { break }
                $count += $r
            }
            for ($try = 1; ; $try++) {
                $code = 0
                try { $code = Send-FogPut $Name $offset $buf $count } catch { Write-FogLog "  put at $offset failed: $($_.Exception.Message)" }
                if (200 -eq $code) { break }
                $landed = 0
                try { $landed = Send-FogPut $Name ($offset + $count) $buf 0 } catch { $landed = 0 }
                if (200 -eq $landed) { break }
                if ($try -ge 4) {
                    Stop-FogTask "Upload of $Name failed at byte $offset (HTTP $code)."
                }
                Start-Sleep -Seconds (5 * $try)
            }
            [void]$sha.TransformBlock($buf, 0, $count, $null, 0)
            $offset += $count
            Send-FogProgress $offset $size $PartitionBytes
        }
        [void]$sha.TransformFinalBlock($buf, 0, 0)
        return @{ Size = $size; Hex = (ConvertTo-FogHex $sha.Hash) }
    } finally {
        $in.Dispose()
        $sha.Dispose()
    }
}

<#
.SYNOPSIS
Uploads one file and commits it with its size and SHA-256. A commit that
times out is verified, not failed (Get-FogCommitVerdict). When the .part
is gone and the node cannot say whether the commit renamed it, the file is
uploaded and committed again: a second rename of the same bytes is
harmless, and a capture never checks out without its file.
#>
function Send-FogUploadFile {
    param([string]$Path, [string]$Name, [long]$PartitionBytes)
    for ($pass = 1; $pass -le 2; $pass++) {
        if ('gone' -eq (Send-FogUploadPass $Path $Name $PartitionBytes)) {
            Write-FogLog "  the node cannot say whether the commit of $Name finished; uploading it again"
            continue
        }
        return
    }
    Stop-FogTask "Could not confirm the commit of $Name."
}

<#
.SYNOPSIS
One upload of a file and its commit. Returns 'done' or 'gone'; any other
outcome stops the task.
#>
function Send-FogUploadPass {
    param([string]$Path, [string]$Name, [long]$PartitionBytes)
    $sent = Send-FogUploadParts $Path $Name $PartitionBytes
    $size = $sent.Size
    $buf = New-Object byte[] 1
    $commit = 'op=commit&path=' + [Uri]::EscapeDataString($Name) + "&size=$size&sha256=$($sent.Hex)"
    for ($round = 1; $round -le 3; $round++) {
        $a = $null
        try { $a = Send-FogUploadOp $commit 900 } catch { Write-FogLog "  commit of ${Name}: $($_.Exception.Message)" }
        if ($null -ne $a -and 200 -eq $a.Status) {
            return 'done'
        }
        if ($null -ne $a -and 409 -eq $a.Status -and $a.Body -like '*mismatch*') {
            Stop-FogTask "The storage node found $Name damaged after the upload (size or SHA-256 mismatch)."
        }
        if ($null -ne $a -and @(409, 502, 504) -notcontains $a.Status) {
            Stop-FogTask "The storage node refused the commit of $Name (HTTP $($a.Status))."
        }
        # The commit timed out or met a lock: verify, do not fail.
        Write-FogLog "  commit of $Name did not answer; checking whether it finished"
        $verdict = 'wait'
        for ($i = 0; $i -lt 160 -and 'wait' -eq $verdict; $i++) {
            Start-Sleep -Seconds 15
            $atSize = 0
            $atZero = 0
            try { $atSize = Send-FogPut $Name $size $buf 0 } catch { $atSize = 0 }
            if (409 -eq $atSize) {
                try { $atZero = Send-FogPut $Name 0 $buf 0 } catch { $atZero = 0 }
            }
            $verdict = Get-FogCommitVerdict $atSize $atZero
        }
        if ('gone' -eq $verdict) {
            return 'gone'
        }
        if ('recommit' -ne $verdict) {
            Stop-FogTask "Could not tell whether the commit of $Name finished ($verdict)."
        }
    }
    Stop-FogTask "The commit of $Name did not finish."
}

<#
.SYNOPSIS
The recovery partitions of the source disk that hold a winre.wim, one
@{ Number; Path; Bytes } for each (#3676).
.DESCRIPTION
Only reads. The path is the volume path, so the partition gets no drive
letter, and the file is opened as a backup program does it: it is a hidden
system file, and Windows PowerShell 5.1 does not read every \\?\ path. A
partition that cannot be read, such as a locked BitLocker volume, does not
count.
#>
function Get-FogRecoveryWinre {
    param([object[]]$Parts)
    foreach ($p in $Parts) {
        # The recovery type of a GPT disk, then of an MBR disk.
        if ('de94bba4-06d1-4d40-a16a-bfd50179d6ac' -ne ([string]$p.GptType).Trim('{', '}') -and 0x27 -ne $p.MbrType) { continue }
        $in = $null
        try {
            $volume = @($p.AccessPaths | Where-Object { ([string]$_).StartsWith('\\?\Volume{', [StringComparison]::OrdinalIgnoreCase) })
            if (0 -eq $volume.Count) { throw 'it has no volume path' }
            $path = $volume[0].TrimEnd('\') + '\Recovery\WindowsRE\winre.wim'
            $in = Open-FogBackupFile $path
            if ($in.Length -lt 1) { throw 'winre.wim is empty' }
            @{ Number = $p.PartitionNumber; Path = $path; Bytes = [long]$in.Length }
        } catch {
            Write-FogLog "  No winre.wim from recovery partition $($p.PartitionNumber): $($_.Exception.GetBaseException().Message)"
        } finally {
            if ($null -ne $in) { $in.Dispose() }
        }
    }
}

<#
.SYNOPSIS
Copies winre.wim from the recovery partition to the Windows volume (#3676).
Returns whether the copy is there. A failure is a warning, never fatal.
.DESCRIPTION
The copy gets its name last. A power cut can then leave a whole winre.wim or
none, and the next capture can trust the one it finds. PartFile must be in the
folder of To: a file keeps the access list of the folder it was made in, and
the deployed computers get this one.
#>
function Copy-FogWinreFromRecovery {
    param([hashtable]$From, [string]$PartFile, [string]$To)
    Write-FogLog "Taking winre.wim from the recovery partition (partition $($From.Number))."
    $in = $null
    $out = $null
    try {
        try {
            $in = Open-FogBackupFile $From.Path
            $out = New-Object IO.FileStream($PartFile, [IO.FileMode]::Create, [IO.FileAccess]::Write, [IO.FileShare]::None)
            $in.CopyTo($out, 1048576)
            $out.Flush($true)
        } finally {
            if ($null -ne $in) { $in.Dispose() }
            if ($null -ne $out) { $out.Dispose() }
        }
        $got = Get-FogFileSize $PartFile
        if ($got -ne $From.Bytes) { throw "the copy has $got of $($From.Bytes) bytes" }
        [IO.File]::Move($PartFile, $To)
        return $true
    } catch {
        $why = $_.Exception.GetBaseException().Message
        try { [IO.File]::Delete($PartFile) } catch { Write-FogLog "  Could not remove ${PartFile}: $($_.Exception.GetBaseException().Message)" }
        Send-FogWarning "winre.wim could not be copied from the recovery partition ($why), so a deploy of this image makes no recovery partition."
        return $false
    }
}

function Invoke-FogCapture {
    $firmware = Get-FogFirmware
    $pick = Select-FogDisk @(Get-Disk) ([string]$script:FogInfo['fdrive'])
    if ('' -ne $pick.Error) { Stop-FogTask $pick.Error }
    $disk = $pick.Disk
    $parts = @(Get-Partition -DiskNumber $disk.Number)
    $windows = @($parts | Where-Object {
            $_.DriveLetter -and (Test-Path -LiteralPath "$($_.DriveLetter):\Windows\System32\config\SYSTEM")
        })
    if ($windows.Count -ne 1) {
        Stop-FogTask "Found $($windows.Count) Windows volumes on disk $($disk.Number); a capture needs exactly one."
    }
    $letter = [string]$windows[0].DriveLetter
    Write-FogLog "Source: disk $($disk.Number) $($disk.FriendlyName), Windows on ${letter}:"
    $winrePath = "${letter}:\Windows\System32\Recovery\winre.wim"
    # The winre.wim that this capture takes from the recovery partition, or $null.
    $winre = $null
    if ('1' -ceq [string]$script:FogInfo['wimrecovery'] -and (Get-FogFileSize $winrePath) -lt 1) {
        $found = @(Get-FogRecoveryWinre $parts)
        if (1 -eq $found.Count) {
            $winre = $found[0]
        } else {
            $several = ''
            if ($found.Count -gt 1) { $several = " $($found.Count) recovery partitions of the disk have one, and FOG cannot tell which one is right." }
            Send-FogWarning "This Windows volume has no winre.wim, so a deploy of this image makes no recovery partition.$several"
        }
    }
    # The capture safety guard: every partition's first sector, and the
    # hibernation file.
    $sector = [int]$disk.LogicalSectorSize
    if ($sector -lt 512) { $sector = 512 }
    $volumes = foreach ($p in $parts) {
        @{ Name = "disk $($disk.Number) partition $($p.PartitionNumber)"; Head = (Read-FogSector ([int]$disk.Number) ([long]$p.Offset) $sector) }
    }
    $hiberPath = "${letter}:\hiberfil.sys"
    $hiber = @{ Exists = (Test-Path -LiteralPath $hiberPath); Head = $null }
    if ($hiber.Exists) { $hiber.Head = Read-FogFileHead $hiberPath 4 }
    $safety = Get-FogCaptureRefusal @($volumes) $hiber ('1' -eq [string]$script:FogInfo['bitlockerbypass']) ('1' -eq [string]$script:FogInfo['ignorepg'])
    if ('' -ne $safety.Error) { Stop-FogTask $safety.Error }
    # With the option on, a deploy turns it off, so the copies do not carry it (#3790).
    if ('1' -cne [string]$script:FogInfo['wimfaststartupoff']) { Test-FogFastStartup $letter }
    Write-FogLog "Looking for files that are only in the cloud on ${letter}:."
    # Separate arguments: PowerShell can double a backslash at the end of an
    # argument that it puts in quotes.
    $found = Invoke-FogNative cmd.exe @('/c', 'dir', '/s', '/b', '/a:o', "${letter}:\")
    # The other lines are messages of dir. File Not Found: nothing matches.
    $found | Where-Object { $_ -notmatch '\A([A-Za-z]:\\|\s*\z|File Not Found\s*\z)' } |
        Select-Object -First 20 | ForEach-Object { Write-FogLog "  dir: $_" }
    $offline = Get-FogOfflineRefusal $found
    if ('' -ne $offline) { Stop-FogTask $offline }
    # A capture that failed leaves its WIM here while cmd.exe waits for the
    # technician. These folders are the script's own, and so is the part of a
    # winre.wim that a power cut left. Remove them before the space check, so
    # a second run neither counts nor collides with them.
    $cap = "${letter}:\fog-capture"
    $scratch = "${letter}:\fog-scratch"
    $partFile = "$winrePath.fog"
    Remove-Item -LiteralPath $cap, $scratch, $partFile -Recurse -Force -ErrorAction SilentlyContinue
    $vol = Get-Volume -DriveLetter $letter
    $used = [long]$vol.Size - [long]$vol.SizeRemaining
    $space = Get-FogCaptureSpaceRefusal ([long]$vol.SizeRemaining) $used
    if ('' -ne $space) { Stop-FogTask $space }
    if ($null -ne $winre -and '' -ne (Get-FogCaptureSpaceRefusal ([long]$vol.SizeRemaining - $winre.Bytes) ($used + $winre.Bytes))) {
        Send-FogWarning "The Windows volume has no room for a copy of winre.wim ($($winre.Bytes) bytes) from the recovery partition, so a deploy of this image makes no recovery partition."
        $winre = $null
    }
    Wait-FogDebug
    if ($safety.DeleteHiberfil) {
        Write-FogLog 'Deleting hiberfil.sys (FOG_CAPTUREIGNOREPAGEHIBER).'
        # Windows gives this file the delete right only. Remove-Item -Force
        # changes its attributes first, which needs one more right.
        [IO.File]::Delete($hiberPath)
    }
    # Whether the winre.wim on the Windows volume is the copy of this capture.
    $copied = $false
    try {
        New-Item -ItemType Directory -Force -Path $cap, $scratch | Out-Null
        if ($null -ne $winre) {
            $copied = Copy-FogWinreFromRecovery $winre $partFile $winrePath
            if ($copied) { $used += $winre.Bytes }
        }
        [IO.File]::WriteAllText('X:\fog-excl.ini', (New-FogDismExclusion -ReAgent:$copied), [Text.Encoding]::Unicode)
        $name = ([string]$script:FogInfo['imagename']) -replace '[^A-Za-z0-9 ._-]', '_'
        if ('' -eq $name.Trim()) { $name = 'FOG image' }
        Send-FogProgress 0 $used $used -Force
        Write-FogLog "Capturing ${letter}: ($used bytes used)."
        Invoke-FogDism @('/Capture-Image', "/ImageFile:$cap\image.wim", "/CaptureDir:${letter}:\", "/Name:$name", "/Compress:$(Get-FogWimCompress $script:FogInfo['wimcompress'])", '/CheckIntegrity', '/ConfigFile:X:\fog-excl.ini', "/ScratchDir:$scratch") $used $used 'capture the image'
        $info = ConvertFrom-FogWimInfo (Invoke-FogNative dism.exe @('/Get-WimInfo', "/WimFile:$cap\image.wim", '/Index:1'))
        if ($info.Bytes -lt 1) {
            Stop-FogTask 'dism /Get-WimInfo gave no size for the captured image.'
        }
        $wimBytes = (Get-Item -LiteralPath "$cap\image.wim").Length
        $json = New-FogImageJson $wimBytes $info.Bytes $used $firmware $info.Edition $info.Version
        [IO.File]::WriteAllText("$cap\image.json", $json, (New-Object Text.UTF8Encoding($false)))
        $script:FogStarted = [DateTime]::UtcNow
        $a = Invoke-FogRetry { Send-FogUploadOp 'op=reset' 120 } 'op=reset'
        if (200 -ne $a.Status) {
            Stop-FogTask "The storage node refused to empty the capture folder (HTTP $($a.Status))."
        }
        Write-FogLog "Uploading image.wim ($wimBytes bytes)."
        Send-FogUploadFile "$cap\image.wim" 'image.wim' $used
        Send-FogUploadFile "$cap\image.json" 'image.json' $used
        Send-FogProgress $wimBytes $wimBytes $used -Force
    } finally {
        if ($copied) {
            try { [IO.File]::Delete($winrePath) } catch { Write-FogLog "  Could not remove ${winrePath}: $($_.Exception.GetBaseException().Message)" }
        }
        Remove-Item -LiteralPath $cap, $scratch, $partFile -Recurse -Force -ErrorAction SilentlyContinue
    }
}

<#
.SYNOPSIS
Warns when the source has Fast Startup on, so the deployed copy does not
carry it unknowingly. Never stops the capture.
#>
function Test-FogFastStartup {
    param([string]$Letter)
    try {
        Invoke-FogSystemHive $Letter {
            param([string]$Key)
            $v = (Get-ItemProperty "HKLM:\$Key" -Name HiberbootEnabled -ErrorAction SilentlyContinue).HiberbootEnabled
            if (1 -eq $v) {
                Write-FogLog 'Warning: Fast Startup (HiberbootEnabled) is on in this Windows; the deployed copies carry it.'
            }
        }
    } catch {
        Write-FogLog "  The Fast Startup check failed: $($_.Exception.GetBaseException().Message)"
    }
}

# ------------------------------------------------------------------- main

<#
.SYNOPSIS
Writes one DWORD under HKLM, and makes the keys that are missing.
#>
function Set-FogRegistryDword {
    param([string]$Key, [string]$Name, [int]$Value)
    [Microsoft.Win32.Registry]::SetValue("HKEY_LOCAL_MACHINE\$Key", $Name, $Value, [Microsoft.Win32.RegistryValueKind]::DWord)
}

<#
.SYNOPSIS
Stops the download of Microsoft's root certificate list, which Windows does
inside a request to FOG; some first requests took 15 seconds. WinPE runs from
RAM, so the value is gone at the next boot. A failure is logged, never fatal.
#>
function Disable-FogRootUpdate {
    # Trust does not change: $script:FogPinCallback checks the pin of every request, and the root store decides nothing.
    try {
        Set-FogRegistryDword 'SOFTWARE\Policies\Microsoft\SystemCertificates\AuthRoot' 'DisableRootAutoUpdate' 1
    } catch {
        Write-FogLog "  Could not turn off the root certificate update: $($_.Exception.GetBaseException().Message)"
    }
}

function Invoke-FogMain {
    $null = New-Item -ItemType File -Force -Path $script:FogLog
    Write-FogLog "FOG WinPE script, protocol $script:FogProtocol, PowerShell $($PSVersionTable.PSVersion)"
    $iniPath = "$env:SystemRoot\System32\fog.ini"
    $ini = @{}
    if (Test-Path -LiteralPath $iniPath) {
        $ini = ConvertFrom-FogIni ([IO.File]::ReadAllText($iniPath))
    }
    # Before any check that can stop the script: Stop-FogTask reads it.
    $script:FogBoot = [string]$ini['boot']
    if ($null -eq (Get-Command Get-Disk -ErrorAction SilentlyContinue)) {
        Stop-FogTask 'This WinPE media has no PowerShell storage cmdlets; add WinPE-StorageWMI.'
    }
    $why = Get-FogConfigRefusal $ini
    if ('' -ne $why) {
        Stop-FogTask $why
    }
    $token = [string]$ini['fogtoken']
    if ('' -ne $token -and $token -cnotmatch $script:FogTokenPattern) {
        Stop-FogTask 'fog.ini has a task token that the script cannot read; the disk was not changed.'
    }
    $script:FogBootToken = $token
    # Before the first request, so nothing is reported for a host that is not known.
    $why = Get-FogHostRefusal $ini
    if ('' -ne $why) {
        Stop-FogTask $why
    }
    $script:FogPin = [string]$ini['pin']
    [Net.ServicePointManager]::SecurityProtocol = [Net.SecurityProtocolType]::Tls12
    Disable-FogRootUpdate
    Wait-FogNetwork
    $script:FogMacs = Get-FogMacList
    if ('' -eq $token -and '' -ne [string]$ini['fogmac']) {
        $script:FogMacs = [string]$ini['fogmac']
        $script:FogTaskID = [string]$ini['fogtaskid']
    }
    $resolve = {
        param([string]$name)
        try { return @([Net.Dns]::GetHostAddresses($name)).Count -gt 0 } catch { return $false }
    }
    $target = Get-FogWebTarget ([string]$ini['web']) ([string]$ini['ip']) $resolve
    if ('' -ne $target.Error) {
        Stop-FogTask $target.Error
    }
    $script:FogWeb = [string]$ini['web']
    if ('' -ne $target.HostHeader) {
        $script:FogRewrite = @{ From = $script:FogWeb; To = $target.Base; HostHeader = $target.HostHeader }
        Write-FogLog "  $($target.HostHeader) does not resolve in WinPE; using $($target.Base)"
    }
    Write-FogLog "Server: $script:FogWeb  MACs: $script:FogMacs"
    try {
        $v = Invoke-FogRetry { Get-FogAnswer (New-FogRequest ($script:FogWeb + 'service/getversion.php') 'GET' $script:FogPin 30) } 'getversion.php'
        Write-FogLog "FOG version: $(([string]$v.Body).Trim())"
    } catch {
        Stop-FogTask "Could not reach the FOG server: $($_.Exception.Message)"
    }
    $script:FogInfo = Get-FogTaskInfo
    # The task of the reply decides the image and the disk. One task has one
    # host, and hostinfo.php refuses WinPE a task of another engine.
    if ('' -ne $script:FogTaskID -and $script:FogTaskID -cne [string]$script:FogInfo['fogtaskid']) {
        Stop-FogTask ('The server did not confirm the task that this computer started with; the disk was not changed.' + (Get-FogRestartHint ([string]$ini['boot']))) -NoReport
    }
    $script:FogTaskID = [string]$script:FogInfo['fogtaskid']
    $type = [string]$script:FogInfo['type']
    if (@('down', 'up') -notcontains $type) {
        Stop-FogTask "This script runs WIM deploy and capture tasks only (type '$type')."
    }
    $who = "host $($script:FogInfo['hostname'])"
    if ('' -ne $script:FogBootToken) {
        if ('up' -eq $type) {
            Stop-FogTask 'This computer can only deploy.'
        }
        $who = 'an unregistered computer'
    }
    Write-FogLog "Task: $(@{down = 'deploy'; up = 'capture'}[$type]) of image $($script:FogInfo['imagename']) for $who"
    $why = Get-FogOfferRefusal $type $script:FogInfo
    if ('' -ne $why) {
        Stop-FogTask $why
    }
    Invoke-FogCheckIn $type
    $script:FogCheckedIn = $true
    $script:FogStarted = [DateTime]::UtcNow
    if ('down' -eq $type) {
        Invoke-FogDeploy
    } else {
        Invoke-FogCapture
    }
    $header = Invoke-FogCheckOut $type
    $action = Get-FogEndAction $header ([string]$script:FogInfo['shutdown'])
    Write-FogLog "Done; $action."
    Start-Sleep -Seconds 5
    & wpeutil.exe $action
}

# Dot-sourced (the tests): define the functions and run nothing.
if ('.' -ne $MyInvocation.InvocationName) {
    try {
        Invoke-FogMain
    } catch {
        Stop-FogTask "Unexpected error: $($_.Exception.Message)"
    }
}
