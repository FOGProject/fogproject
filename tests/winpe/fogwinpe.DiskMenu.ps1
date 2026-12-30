# fogwinpe.DiskMenu.ps1 - one run of the real Invoke-FogDeploy (or
# Invoke-FogCapture) of the FOG WinPE script up to diskpart, with the Windows
# calls and the server stubbed (#3575).
#
# Run by tests/winpe/fogwinpe.Tests.ps1, one process for each run, because
# Stop-FogTask ends the process. Each stubbed call appends one line to -Out:
# "ask <seconds>" for each prompt, then "stop <text>" or "diskpart <script>".
#
# -Run names the run. Disk 0 is NVMe and disk 1 is SATA (USB in usb-no).
#   second     the person types 2: only disk 1 is partitioned
#   cancel     the person types c
#   timeout    nobody types
#   wrong3     three wrong answers
#   usb-no     the USB disk is chosen and not confirmed
#   noconsole  the real Read-FogLine, with no console: the caller pipes stdin
#   swap       disk 1 is another disk when it is read again before the clean
#   none       the task has no diskselect: nobody is asked
#   capture    a capture whose reply has diskselect=1: nobody is asked
#
# FOGWINPE_SCRIPT names the script.

param(
    [string]$Out,
    [string]$Root,
    [string]$Run
)

$ErrorActionPreference = 'Stop'
. $env:FOGWINPE_SCRIPT

# On Linux 'X:\fog-image.json' is a plain file name, in this folder.
[Environment]::CurrentDirectory = $Root
$script:FogLog = Join-Path $Root 'fogwinpe.log'
$script:FogInfo = @{ imagename = 'win11'; diskselect = '1' }
if ('none' -eq $Run) { $script:FogInfo.Remove('diskselect') }

$answers = @{
    'second' = @('2'); 'cancel' = @('c'); 'timeout' = @($null); 'wrong3' = @('0', 'x', '3')
    'usb-no' = @('2', 'y'); 'swap' = @('2')
}
$script:Answers = @($answers[$Run])
$script:Asked = 0

function Note { param([string]$Text) Add-Content -LiteralPath $Out -Value $Text }

function Get-Disk {
    param($Number)
    $bus = 'SATA'
    if ('usb-no' -eq $Run) { $bus = 'USB' }
    $serial = 'S1'
    if ('swap' -eq $Run -and $null -ne $Number) { $serial = 'OTHER' }
    $disks = @(
        [pscustomobject]@{ Number = 0; Size = 512110190592; BusType = 'NVMe'; SerialNumber = 'S0'; UniqueId = ''; IsReadOnly = $false; IsBoot = $false; FriendlyName = 'disk0' }
        [pscustomobject]@{ Number = 1; Size = 512110190592; BusType = $bus; SerialNumber = $serial; UniqueId = ''; IsReadOnly = $false; IsBoot = $false; FriendlyName = 'disk1' }
    )
    return @($disks | Where-Object { $null -eq $Number -or $Number -eq $_.Number })
}
function Get-Partition { }
function Get-FogFirmware { return 'UEFI' }
function Get-FogManifestFiles {
    return @{ 'image.json' = @{ Size = 1; Sha256 = '' }; 'image.wim' = @{ Size = 1000; Sha256 = '' } }
}
function Save-FogContentFile {
    param([string]$Name, $Want, [string]$Path)
    [IO.File]::WriteAllText($Path, '{"format":1,"wim_bytes":1000,"applied_bytes":2000}')
}
function Assert-FogContentFile { }
if ('noconsole' -ne $Run) {
    function Read-FogLine {
        param([string]$Prompt, [int]$Seconds)
        Note "ask $Seconds"
        if ($script:Asked -ge $script:Answers.Count) {
            Note 'the menu asked once too often'
            exit 3
        }
        return $script:Answers[$script:Asked++]
    }
}
function Stop-FogTask { param([string]$Message) Note "stop $Message"; exit 1 }
function Invoke-FogDiskpart {
    param([string]$Script, [string]$What)
    Note "diskpart $(($Script -split "`r`n")[0..1] -join ', '); disks named: $(([regex]::Matches($Script, 'select disk')).Count)"
    exit 0
}

if ('capture' -eq $Run) {
    Invoke-FogCapture
} else {
    Invoke-FogDeploy
}
