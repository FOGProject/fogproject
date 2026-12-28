# fogwinpe.Capture.ps1 - one run of the real Invoke-FogCapture of the FOG
# WinPE script, with the Windows calls and the server stubbed (#3676, #3790).
#
# Run by tests/winpe/fogwinpe.Tests.ps1, one process for each run, because
# Stop-FogTask ends the process. Each stubbed call appends one line to -Out.
#
#   -Recovery  the wimrecovery value; missing means that the server sends none
#   -Windows   the size of winre.wim on the Windows volume, -1 for no file
#   -Parts     the recovery partitions of the disk, in order, from number 4 on:
#              gpt or mbr (with a winre.wim of 1000 bytes), nofile, empty,
#              locked (its files do not open), nopath (no volume path), gone
#              (the second open fails)
#   -Free      the free bytes of the Windows volume, which has 10000 used
#   -Fail      the step that fails, '' for none:
#              short (the copy has another size), move (the name is taken
#              before the copy gets it), dism (Stop-FogTask), upload (an
#              exception)
#   -FastStartup  the wimfaststartupoff value, as -Recovery
#   -ControlSet, -Hiberboot, and more values of -Fail: see fogwinpe.Hive.ps1
#   -ShowHive  also note the reg.exe calls
#   -Dir       the lines that dir prints, with | between them. Also note the
#              cmd.exe call and each log line
#
# The files are real: on Linux 'C:\Windows\...' is a plain file name in -Root.
# FOGWINPE_SCRIPT names the script.

param(
    [string]$Out,
    [string]$Root,
    [string]$Recovery = '1',
    [int]$Windows = -1,
    [string]$Parts = 'gpt',
    [long]$Free = 20000,
    [string]$Fail = '',
    [string]$FastStartup = 'missing',
    [int]$ControlSet = 1,
    [string]$Hiberboot = '0',
    [switch]$ShowHive,
    [string]$Dir = ''
)

$ErrorActionPreference = 'Stop'
. $env:FOGWINPE_SCRIPT

[Environment]::CurrentDirectory = $Root
$script:FogLog = Join-Path $Root 'fogwinpe.log'
$script:FogInfo = @{ imagename = 'win11'; wimcompress = 'fast' }
if ('missing' -ne $Recovery) { $script:FogInfo['wimrecovery'] = $Recovery }
if ('missing' -ne $FastStartup) { $script:FogInfo['wimfaststartupoff'] = $FastStartup }

# The stubs read the parameters as $script:, because the functions under test
# have variables of the same names ($out, $parts, $windows).
function Note {
    param([string]$Text)
    if ($Text -like 'reg.exe *' -and -not $script:ShowHive) { return }
    Add-Content -LiteralPath $script:Out -Value $Text
}
. (Join-Path $PSScriptRoot 'fogwinpe.Hive.ps1')

$folder = 'C:\Windows\System32\Recovery'
$winre = "$folder\winre.wim"
# In the same folder, so the copy gets the access list of that folder.
$partCopy = "$winre.fog"
[IO.File]::WriteAllText("$folder\ReAgent.xml", '<WindowsRE/>')
if ($Windows -ge 0) { [IO.File]::WriteAllBytes($winre, (New-Object byte[] $Windows)) }

$sourceBytes = New-Object byte[] 1000
(New-Object Random 3676).NextBytes($sourceBytes)
$disk = @([pscustomobject]@{ PartitionNumber = 3; DriveLetter = [char]'C'; Offset = 1; GptType = '{ebd0a0a2-b9e5-4433-87c0-68b6b72699c7}'; MbrType = $null; AccessPaths = @('C:\', '\\?\Volume{3}\') })
$number = 4
foreach ($kind in @($Parts -split ',' | Where-Object { $_ })) {
    $p = [pscustomobject]@{
        PartitionNumber = $number; DriveLetter = [char]0; Offset = 1; GptType = '{de94bba4-06d1-4d40-a16a-bfd50179d6ac}'
        MbrType = $null; AccessPaths = @("\\?\Volume{$number}\")
    }
    if ('mbr' -eq $kind) { $p.GptType = $null; $p.MbrType = [uint16]39 }
    if ('nopath' -eq $kind) { $p.AccessPaths = $null }
    $size = @{ nofile = -1; empty = 0 }[$kind]
    if ($null -eq $size) { $size = 1000 }
    if ($size -ge 0) {
        $bytes = New-Object byte[] $size
        [Array]::Copy($sourceBytes, $bytes, $size)
        [IO.File]::WriteAllBytes("\\?\Volume{$number}\Recovery\WindowsRE\winre.wim", $bytes)
    }
    $disk += $p
    $number++
}
# A Windows volume that has a file at that path is no recovery partition.
[IO.File]::WriteAllBytes('\\?\Volume{3}\Recovery\WindowsRE\winre.wim', $sourceBytes)

$script:Opens = 0
function Open-FogBackupFile {
    param([string]$Path)
    $script:Opens++
    $kind = ($script:Parts -split ',')[[int]($Path -replace '\A.*Volume\{(\d+)\}.*\z', '$1') - 4]
    if ('locked' -eq $kind -or ('gone' -eq $kind -and $script:Opens -gt 1)) { throw [IO.IOException]'CreateFile: This drive is locked by BitLocker Drive Encryption.' }
    # Read access only, so a write to the partition fails the run.
    return New-Object IO.FileStream($Path, [IO.FileMode]::Open, [IO.FileAccess]::Read, [IO.FileShare]::ReadWrite)
}
function Get-FogFileSize {
    param([string]$Path)
    if ($script:partCopy -ceq $Path) {
        if ('move' -eq $script:Fail) { [IO.File]::WriteAllText($script:winre, 'x') }
        if ('short' -eq $script:Fail) { return [long]999 }
    }
    if (-not [IO.File]::Exists($Path)) { return [long]0 }
    return [long](New-Object IO.FileInfo($Path)).Length
}
function Get-FogFirmware { return 'UEFI' }
function Get-Disk {
    return [pscustomobject]@{
        Number = 0; Size = 512110190592; BusType = 'NVMe'; SerialNumber = 'S0'; UniqueId = ''
        IsReadOnly = $false; IsBoot = $false; FriendlyName = 'disk0'; LogicalSectorSize = 512
    }
}
function Get-Partition { return $script:disk }
function Get-Volume { return [pscustomobject]@{ Size = 10000 + $script:Free; SizeRemaining = $script:Free } }
function Test-Path { param([string]$LiteralPath) return $LiteralPath -like '*\config\SYSTEM' }
function Read-FogSector { return , (New-Object byte[] 512) }
function New-Item { }
function Remove-Item { param($LiteralPath) Note "remove $($LiteralPath -join ', ')" }
function Send-FogProgress { }
function Get-Item { return [pscustomobject]@{ Length = 5000 } }
function Get-State {
    $text = 'none'
    if ([IO.File]::Exists($script:winre)) {
        $bytes = [IO.File]::ReadAllBytes($script:winre)
        $text = "$($bytes.Length) bytes"
        if ([Convert]::ToBase64String($bytes) -ceq [Convert]::ToBase64String($script:sourceBytes)) { $text += ' of the source' }
    }
    if ([IO.File]::Exists($script:partCopy)) { $text += ', and a part' }
    return $text
}
function Stop-FogTask { param([string]$Message) Note "stop $Message"; exit 1 }
function Send-FogWarning { param([string]$Text) Note "warning $Text" }
function Write-FogLog { param([string]$Text) if ('' -ne $script:Dir -or $Text -match 'winre|Fast Startup|reg unload') { Note "log $Text" } }
function Invoke-FogDism {
    param([string[]]$Arguments, [long]$Total)
    $more = ''
    if ([IO.File]::ReadAllText('X:\fog-excl.ini').Contains("\Windows\System32\Recovery\ReAgent.xml`r`n")) { $more = ', no ReAgent.xml' }
    Note "dism $($Arguments[0]) of $Total$more, winre.wim: $(Get-State)"
    if ('dism' -eq $script:Fail) { Stop-FogTask 'dism failed' }
}
function Invoke-FogNative {
    param([string]$Exe, [string[]]$Arguments)
    if ('reg.exe' -eq $Exe) { return Invoke-FakeReg $Arguments }
    if ('cmd.exe' -eq $Exe -and '' -ne $script:Dir) {
        Note "cmd.exe $($Arguments -join ' ')"
        $lines = $script:Dir -split '\|'
        # dir writes its messages to stderr.
        if (($Arguments -join ' ').Contains('2>nul')) { $lines = $lines -match '\A[A-Z]:\\' }
        return $lines
    }
    if ('dism.exe' -eq $Exe) { return @('Size : 9,000 bytes', 'Version : 10.0.26100', 'Edition : <undefined>') }
}
function Invoke-FogRetry { return @{ Status = 200 } }
function Send-FogUploadFile {
    param([string]$Path, [string]$Name)
    if ('upload' -eq $script:Fail) { throw 'the upload failed' }
    if ('image.json' -eq $Name) { Note "json $(([IO.File]::ReadAllText($Path) | ConvertFrom-Json).used_bytes) used" }
}

try {
    try {
        Invoke-FogCapture
        Note 'end'
    } catch {
        Note "threw $($_.Exception.Message)"
    }
} finally {
    # Also after the exit of Stop-FogTask.
    Note "after: winre.wim: $(Get-State), ReAgent.xml: $([IO.File]::Exists("$folder\ReAgent.xml"))"
}
