# fogwinpe.Run.ps1 - one run of the real Invoke-FogMain and Stop-FogTask of
# the FOG WinPE script, with the Windows calls and the server stubbed (#3388).
#
# Run by tests/winpe/fogwinpe.Tests.ps1, one process for each run, because
# Stop-FogTask ends the process. Each stubbed call appends one line to -Out.
#
#   -Boot      the fog.ini boot= value, '' for a PXE boot
#   -Type      the task type hostinfo.php names: down or up
#   -CheckIn   the Pre_Stage1.php answers, in order: go, none (no active
#              task, with X-FOG-Task: none), wait (no header) or fail (HTTP
#              406 with X-FOG-Task: none, a failed read on the server)
#   -NoDisk    WinPE has no storage cmdlets
#   -NoContent hostinfo.php offers no HTTPS transfer
#   -ShowInfo  also note the taskinfo value of the hostinfo.php request
#   -ShowStart also note each registry write and the getversion.php request,
#              the first request of a run
#   -NoRegistry  each registry write fails
#   -BootToken   the fog.ini fogtoken= value (#3576)
#   -TaskInfo    the winpe/taskinfo.php or hostinfo.php answer: ok, refuse (403)
#              or notype (200 with a text)
#   -ShowFields  note each form with its fields, in the order they are sent. A
#              fogtoken that is the one of fog.ini shows as <boot token>, and
#              a progress status as its text.
#   -HostMac, -HostTask  the fog.ini fogmac= and fogtaskid= values (#4563).
#              The default is the ones that the boot menu gives: none for a
#              local boot and with a boot token
#   -NoHost    fog.ini names no host and no task
#   -Owner     hostinfo.php: the task that waits for the owner of the shared
#              adapter 02:00:00:00:00:01, wim (task 8) or partclone (refused).
#              The network card of this computer has that MAC
#   -ReplyTask the fogtaskid of the hostinfo.php answer
#   -Finish    the transfer ends well, and the script checks out. A deploy also
#              sends one progress report and one warning
#   -CheckOut  the Post_Stage2.php or Post_Stage3.php answers with -Finish, in
#              order: done (##), or none, wait or fail as with -CheckIn
#
# FOGWINPE_SCRIPT names the script.

param(
    [string]$Out,
    [string]$Root,
    [string]$Boot = '',
    [string]$Type = 'down',
    [string]$CheckIn = 'go',
    [switch]$NoDisk,
    [switch]$NoContent,
    [switch]$ShowInfo,
    [switch]$ShowStart,
    [switch]$NoRegistry,
    [string]$BootToken = '',
    [string]$TaskInfo = 'ok',
    [switch]$ShowFields,
    [switch]$Finish,
    [string]$CheckOut = 'done',
    [string]$HostMac = '02:00:00:00:00:0a',
    [string]$HostTask = '9',
    [switch]$NoHost,
    [string]$Owner = '',
    [string]$ReplyTask = '9'
)

$ErrorActionPreference = 'Stop'
. $env:FOGWINPE_SCRIPT

$script:FogLog = Join-Path $Root 'fogwinpe.log'
$env:SystemRoot = Join-Path $Root 'win'
$ini = "[fog]`r`nweb=https://192.0.2.10/fog/`r`npin=$('A' * 43)=`r`nprotocol=$script:FogProtocol`r`n"
if ('' -ne $Boot) { $ini += "boot=$Boot`r`n" }
if ('' -ne $BootToken) { $ini += "fogtoken=$BootToken`r`n" }
$named = $PSBoundParameters.ContainsKey('HostMac') -or $PSBoundParameters.ContainsKey('HostTask')
if (-not $NoHost -and ($named -or ('' -eq $Boot -and '' -eq $BootToken))) {
    if ('' -ne $HostMac) { $ini += "fogmac=$HostMac`r`n" }
    if ('' -ne $HostTask) { $ini += "fogtaskid=$HostTask`r`n" }
}
# The script's path has backslashes. Test-Path reads them as separators; on
# Linux [IO.File] reads them as part of the name. So the file is in both.
$null = New-Item -ItemType Directory -Force -Path (Join-Path $env:SystemRoot 'System32')
[IO.File]::WriteAllText((Join-Path (Join-Path $env:SystemRoot 'System32') 'fog.ini'), $ini)
[IO.File]::WriteAllText("$env:SystemRoot\System32\fog.ini", $ini)

$script:Answers = @($CheckIn -split ',')
$script:CheckIns = 0
$script:CheckOutAnswers = @($CheckOut -split ',')
$script:CheckOuts = 0

function Note { param([string]$Text) Add-Content -LiteralPath $Out -Value $Text }

if (-not $NoDisk) {
    function Get-Disk { }
}
function Wait-FogNetwork { }
function Get-FogMacList { return '02:00:00:00:00:01' }
function New-FogRequest {
    param([string]$Url)
    if ($ShowStart) { Note "request $($Url -replace '\A.*/', '')" }
    return [pscustomobject]@{ Url = $Url; ContentType = '' }
}
function Set-FogRegistryDword {
    param([string]$Key, [string]$Name, [int]$Value)
    if ($ShowStart) { Note "registry $Key $Name=$Value" }
    if ($NoRegistry) { throw 'the registry write failed' }
}
function Get-FogAnswer {
    param($Request, [byte[]]$Body = $null)
    if ($ShowFields -and $null -ne $Body) {
        $json = [Text.Encoding]::UTF8.GetString($Body) | ConvertFrom-Json
        Note "json $($Request.Url -replace '\A.*/fog/', '') $(@($json.PSObject.Properties.Name) -join ',')"
    }
    return @{ Status = 200; Body = 'test' }
}
function Start-Sleep { param($Seconds) }
# A new window would cover the reason of the stop, so the prompt must share this one.
function Start-Process {
    param([string]$FilePath, [switch]$Wait, [switch]$NoNewWindow)
    if ($Wait -and $NoNewWindow) { Note 'cmd.exe' } else { Note 'cmd.exe in a new window' }
}
function wpeutil.exe { Note "wpeutil $args" }
# hostinfo.php's or taskinfo.php's reply, read by the real Get-FogTaskInfo.
function Get-InfoReply {
    param([switch]$Hostless)
    $info = [ordered]@{ type = $Type; imagename = 'i'; imgid = '1'; fogtaskid = $ReplyTask }
    $keys = 'fogcontenturl', 'fogcontentpin', 'fogcontenttoken', 'fogcontentmanifest'
    if (-not $Hostless) {
        $info['hostname'] = 'h'
        $info['fogreporttoken'] = 'r'
        $keys += 'fogcontentupurl', 'fogcontentuppin', 'fogcontentuptoken'
    }
    if (-not $NoContent) {
        foreach ($k in $keys) { $info[$k] = 'x' }
    }
    return (@($info.Keys | ForEach-Object { "[[ -z `$$_ ]] && export $_='$($info[$_])'" }) -join "`n") + "`n"
}
# The answers of the check-in and the checkout other than the good one.
function Get-NoTaskReply {
    param([string]$Answer)
    if ('fail' -eq $Answer) { return @{ Status = 406; Body = 'A failed read'; Task = 'none' } }
    $task = ''
    if ('none' -eq $Answer) { $task = 'none' }
    return @{ Status = 200; Body = 'No Active Task found for Host'; Task = $task }
}
function Invoke-FogForm {
    param([string]$Path, [System.Collections.IDictionary]$Fields)
    if ($ShowFields) {
        $shown = foreach ($k in $Fields.Keys) {
            $v = [string]$Fields[$k]
            if ('fogtoken' -ceq $k -and '' -ne $BootToken -and $v -ceq $BootToken) { $v = '<boot token>' }
            if ('status' -ceq $k) {
                # The rate and the times depend on the clock.
                $v = [Text.Encoding]::ASCII.GetString([Convert]::FromBase64String($v)) `
                    -replace '\A\d+\.\d\dMiB@\d\d:\d\d:\d\d@\d\d:\d\d:\d\d@', 'rate@time@time@'
            }
            "$k=$v"
        }
        Note "form $Path $($shown -join '&')"
    }
    if ('service/winpe/taskinfo.php' -eq $Path -or 'service/hostinfo.php' -eq $Path) {
        if ('refuse' -eq $TaskInfo) { return @{ Status = 403; Body = 'The refusal of the server.'; Task = '' } }
        if ('notype' -eq $TaskInfo) { return @{ Status = 200; Body = 'No type here.'; Task = '' } }
    }
    if ('service/winpe/taskinfo.php' -eq $Path) {
        return @{ Status = 200; Body = Get-InfoReply -Hostless; Task = '' }
    }
    if ('service/progress.php' -eq $Path) {
        return @{ Status = 200; Body = ''; Task = '' }
    }
    if ('service/taskerror.php' -eq $Path) {
        if (-not $ShowFields) { Note "report $($Fields['type'])" }
        return @{ Status = 200; Body = '##'; Task = '' }
    }
    if ('status/hostgetkey.php' -eq $Path) {
        return @{ Status = 200; Body = 'a' * 128; Task = '' }
    }
    if ('service/hostinfo.php' -eq $Path) {
        if ($ShowInfo) { Note "hostinfo taskinfo=$($Fields['taskinfo'])" }
        # The server finds the host by the MACs that the script posts.
        if ('' -ne $Owner -and [string]$Fields['mac'] -match '02:00:00:00:00:01') {
            if ('partclone' -eq $Owner) { return @{ Status = 200; Body = 'This image runs in FOS.'; Task = '' } }
            $ReplyTask = '8'
        }
        return @{ Status = 200; Body = Get-InfoReply; Task = '' }
    }
    $id = ''
    if ($Fields.Contains('taskid')) { $id = " taskid=$($Fields['taskid'])" }
    if (-not $ShowFields) { Note "post $Path$id" }
    $checkOutPath = @{ down = 'service/Post_Stage3.php'; up = 'service/Post_Stage2.php' }[$Type]
    if ($Finish -and $checkOutPath -eq $Path) {
        if ($script:CheckOuts -ge $script:CheckOutAnswers.Count) {
            Note 'the checkout loop did not end'
            exit 3
        }
        $answer = $script:CheckOutAnswers[$script:CheckOuts]
        $script:CheckOuts++
        if ('done' -eq $answer) {
            return @{ Status = 200; Body = '##'; Shutdown = ''; Task = '' }
        }
        return Get-NoTaskReply $answer
    }
    if ('service/Pre_Stage1.php' -ne $Path) {
        throw "the run posted $Path"
    }
    if ($script:CheckIns -ge $script:Answers.Count) {
        Note 'the check-in loop did not end'
        exit 3
    }
    $answer = $script:Answers[$script:CheckIns]
    $script:CheckIns++
    if ('go' -eq $answer) {
        return @{ Status = 200; Body = '##@GO'; Task = '' }
    }
    return Get-NoTaskReply $answer
}
# The transfer itself is not run: it fails at once, after the check-in, or
# with -Finish it ends well.
function Invoke-FogDeploy {
    Note "deploy checkedin=$script:FogCheckedIn"
    if (-not $Finish) { Stop-FogTask 'stopped in the deploy' }
    # As the real one, from diskpart on.
    $script:FogDiskChanged = $true
    Send-FogProgress 536870912 1073741824 0 -Force
    Send-FogWarning 'a warning'
}
function Invoke-FogCapture {
    Note "capture checkedin=$script:FogCheckedIn"
    if (-not $Finish) { Stop-FogTask 'stopped in the capture' }
}

Invoke-FogMain
