# fogwinpe.Recovery.ps1 - one run of the real Add-FogRecovery, or of the real
# Invoke-FogDeploy, of the FOG WinPE script, with the Windows calls and the
# server stubbed (#3578, #3790).
#
# Run by tests/winpe/fogwinpe.Tests.ps1, one process for each run, because
# Stop-FogTask ends the process. Each stubbed call appends one line to -Out.
#
#   -Firmware  UEFI or BIOS
#   -Bytes     the size of winre.wim in the image
#   -StagingMiB  the size of the staging partition (Add-FogRecovery runs)
#   -Fail      the step that fails, '' for none:
#              size, letter, create, acl (icacls, its exit code), copy (the
#              copy has another size),
#              setreimage, info (its exit code), path (neither the output nor
#              ReAgent.xml names the folder), xml (only ReAgent.xml names it:
#              a success), noguid (bcdedit names no loader entry), enable, mark
#   -Throw     the step of -Fail throws an exception instead
#   -UndoFails the last undo script fails
#   -FinishFails  the plain finish fails
#   -Deploy    run Invoke-FogDeploy with this wimrecovery value; missing means
#              that the server sends no such key
#   -FastStartup  the wimfaststartupoff value of that deploy, as -Deploy
#   -ControlSet, -Hiberboot, and more values of -Fail: see fogwinpe.Hive.ps1
#
# FOGWINPE_SCRIPT names the script.

param(
    [string]$Out,
    [string]$Root,
    [string]$Firmware = 'UEFI',
    [long]$Bytes = 943718400,
    [long]$StagingMiB = 6144,
    [string]$Fail = '',
    [switch]$Throw,
    [switch]$UndoFails,
    [switch]$FinishFails,
    [string]$Deploy = '',
    [string]$FastStartup = 'missing',
    [int]$ControlSet = 1,
    [string]$Hiberboot = '1'
)

$ErrorActionPreference = 'Stop'
. $env:FOGWINPE_SCRIPT

# On Linux 'X:\fog-image.json' is a plain file name, in this folder.
[Environment]::CurrentDirectory = $Root
$script:FogLog = Join-Path $Root 'fogwinpe.log'

# The stubs read the parameters as $script:, because the functions under test
# have variables of the same names ($out, $bytes, $firmware).
function Note { param([string]$Text) Add-Content -LiteralPath $script:Out -Value $Text }
# Whether this step fails now, for a stub that returns; with -Throw it throws.
function Failing {
    param([string]$Step)
    if ($Step -cne $Fail) { return $false }
    if ($Throw) { throw "$Step threw" }
    return $true
}
. (Join-Path $PSScriptRoot 'fogwinpe.Hive.ps1')

function Invoke-FogDiskpartRun {
    param([string]$Script)
    $lines = @($Script.TrimEnd() -split "`r`n")
    Note "diskpart $($lines -join ', ')"
    $exit = 0
    if ($lines -contains 'format quick fs=ntfs label="Recovery"') {
        if (Failing 'create') { $exit = 5 }
    } elseif ($lines -contains 'remove') {
        if (Failing 'mark') { $exit = 6 }
    } elseif ($FinishFails -and 'select volume=T' -eq $lines[0] -and $lines -contains 'extend') {
        $exit = 7
    } elseif ($UndoFails -and 'select volume=W' -eq $lines[0]) {
        $exit = 8
    }
    return @{ Exit = $exit; Out = @('one', 'two') }
}
function Invoke-FogNative {
    param([string]$Exe, [string[]]$Arguments)
    if ('reg.exe' -eq $Exe) { return Invoke-FakeReg $Arguments }
    Note "$Exe $($Arguments -join ' ')"
    $global:LASTEXITCODE = 0
    if ('/setreimage' -eq $Arguments[0]) {
        if (Failing 'setreimage') { $global:LASTEXITCODE = 2 }
        return @('REAGENTC.EXE: Operation Successful.')
    }
    if ('/info' -eq $Arguments[0]) {
        if (Failing 'info') { $global:LASTEXITCODE = 3 }
        $path = '\\?\GLOBALROOT\device\harddisk0\partition4\recovery\windowsre'
        if ('path' -eq $Fail -or 'xml' -eq $Fail) { $path = '' }
        return @('Windows RE status:         Disabled', "Windows RE location:       $path")
    }
    if ('icacls.exe' -eq $Exe) {
        if (Failing 'acl') { $global:LASTEXITCODE = 1337 }
        return @('processed file: R:\Recovery')
    }
    if ('bcdedit.exe' -eq $Exe) {
        # As bcdedit /v prints an entry: its own identifier first, then others.
        $id = '{11111111-2222-3333-4444-55555555aaaa}'
        if (Failing 'noguid') { return @('The boot configuration data store could not be opened.') }
        return @('Windows Boot Loader', '-------------------', "identifier              $id",
            'inherit                 {6efb52bf-1766-41db-a6b3-0ee5eff72bd7}')
    }
    if ('/enable' -eq $Arguments[0]) {
        if (Failing 'enable') { $global:LASTEXITCODE = 4 }
        return @('REAGENTC.EXE: Operation Successful.')
    }
}
function Get-FogFileSize {
    param([string]$Path)
    Note "size $Path"
    if ($Path.StartsWith('W:')) {
        if (Failing 'size') { return [long]0 }
        return $script:Bytes
    }
    if (Failing 'copy') { return $script:Bytes - 1 }
    return $script:Bytes
}
function Test-FogDriveLetter { param([string]$Letter) Note "letter $Letter"; return (Failing 'letter') }
# The two file commands of the real Copy-FogRecoveryFile: Linux has no drive R:.
function New-Item { param($ItemType, [switch]$Force, $Path) Note "folder $Path" }
function Copy-Item { param($LiteralPath, $Destination, [switch]$Force) Note "copy $LiteralPath to $Destination" }
function Send-FogWarning { param([string]$Text) Note "warning $Text" }
function Stop-FogTask { param([string]$Message) Note "stop $Message"; exit 1 }

$xml = '<WindowsRE><WinreLocation path="{0}" id="0"/></WindowsRE>'
$folder = ''
if ('xml' -eq $Fail) { $folder = '\Recovery\WindowsRE' }
[IO.File]::WriteAllText('W:\Windows\System32\Recovery\ReAgent.xml', ($xml -f $folder))

if ('' -eq $Deploy) {
    Add-FogRecovery 2 $Firmware $StagingMiB
    Note 'end'
    exit 0
}

# ----- the whole deploy, of a captured image with a WIM file of 5 GiB

$script:FogInfo = @{ imagename = 'win11' }
if ('missing' -ne $Deploy) { $script:FogInfo['wimrecovery'] = $Deploy }
if ('missing' -ne $FastStartup) { $script:FogInfo['wimfaststartupoff'] = $FastStartup }
function Get-Disk {
    param($Number)
    return [pscustomobject]@{
        Number = 0; Size = 512110190592; BusType = 'NVMe'; SerialNumber = 'S0'; UniqueId = ''
        IsReadOnly = $false; IsBoot = $false; FriendlyName = 'disk0'
    }
}
function Get-FogManifestFiles {
    Note 'manifest'
    return @{ 'image.json' = @{ Size = 1; Sha256 = '' }; 'image.wim' = @{ Size = 5368709120; Sha256 = '' } }
}
function Save-FogContentFile {
    param([string]$Name, $Want, [string]$Path, [switch]$Progress)
    Note "save $Path"
    if ('image.json' -eq $Name) {
        [IO.File]::WriteAllText($Path, '{"format":1,"wim_bytes":5368709120,"applied_bytes":12884901888}')
    }
}
function Assert-FogContentFile { param([string]$Name) Note "first byte $Name" }
function Get-FogFirmware { return $script:Firmware }
function Invoke-FogDism { param([string[]]$Arguments) Note "dism $($Arguments -join ' ')" }
function Send-FogProgress { }

Invoke-FogDeploy
Note 'end'
