# fogwinpe.Tests.ps1 - the pure parts of the FOG WinPE script (#3029 U4).
#
# Plain asserts, no Pester, so nothing is installed. Run by
# tests/winpe-script.test.sh, which passes:
#   FOGWINPE_SCRIPT     packages/web/service/winpe/fogwinpe.ps1
#   FOGWINPE_FIXTURES   tests/fixtures/winpe (three certificates)
#   FOGWINPE_PINS       JSON: certificate file -> FosTlsPin's pin of it
#   FOGWINPE_HOSTINFO   a reply printed with hostinfo.php's own printf
#   FOGWINPE_HOSTINFO_WANT  JSON: the values that reply was printed from
#
# The script is dot-sourced: it defines its functions and runs nothing.
# Each disk-wiping guard gets its four inputs: who asks (the script, for
# its own machine), two at once, fails open, and edge input.
#
# Exit status 0 = pass, 1 = fail.

$ErrorActionPreference = 'Stop'
$script:Fails = 0
$script:Count = 0

function Check {
    param([string]$Label, [bool]$Ok)
    $script:Count++
    if ($Ok) {
        Write-Output "ok    $Label"
    } else {
        Write-Output "FAIL  $Label"
        $script:Fails++
    }
}

$scriptPath = $env:FOGWINPE_SCRIPT
if (-not $scriptPath -or -not (Test-Path -LiteralPath $scriptPath)) {
    Write-Output "FAIL  the script is missing: $scriptPath"
    exit 1
}

# ----- the file itself

$tokens = $null
$errors = $null
[void][Management.Automation.Language.Parser]::ParseFile($scriptPath, [ref]$tokens, [ref]$errors)
Check 'the script parses with no error' (0 -eq @($errors).Count)
$bytes = [IO.File]::ReadAllBytes($scriptPath)
Check 'the script is ASCII (PowerShell 5.1 reads a BOM-less file as ANSI)' (0 -eq @($bytes | Where-Object { $_ -gt 127 }).Count)

. $scriptPath
Check 'dot-sourcing runs nothing (no task info was fetched)' ($script:FogInfo -is [hashtable] -and 0 -eq $script:FogInfo.Count)
Check 'dot-sourcing defines the main function' ($null -ne (Get-Command Invoke-FogMain -ErrorAction SilentlyContinue))

# ----- fog.ini

$ini = ConvertFrom-FogIni "[other]`r`nweb=http://x/`r`n[fog]`r`nweb=https://fog.example/fog/`r`npin=AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA=`r`n; note`r`nprotocol=1`r`nip=10.0.0.5`r`n"
Check 'fog.ini: the [fog] values, CRLF, other sections ignored' (
    'https://fog.example/fog/' -eq $ini['web'] -and '1' -eq $ini['protocol'] -and '10.0.0.5' -eq $ini['ip'] -and 4 -eq $ini.Count)

# ----- TLS pin guard: fog.ini

$good = @{ web = 'https://fog.example/fog/'; pin = 'AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA='; protocol = '1' }
Check 'pin guard: a complete fog.ini is accepted' ('' -eq (Get-FogConfigRefusal $good))
$c = $good.Clone(); $c.pin = ''
Check 'pin guard (fails open): an https address with an empty pin stops' ((Get-FogConfigRefusal $c) -like '*no TLS pin*')
$c = $good.Clone(); $c.Remove('pin')
Check 'pin guard (fails open): no pin key stops' ((Get-FogConfigRefusal $c) -like '*no TLS pin*')
$c = $good.Clone(); $c.pin = 'AAAA'
Check 'pin guard (edge): a malformed pin stops' ((Get-FogConfigRefusal $c) -like '*no TLS pin*')
$c = $good.Clone(); $c.pin = "AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA=`n"
Check 'pin guard (edge): a pin with a trailing newline stops' ((Get-FogConfigRefusal $c) -like '*no TLS pin*')
$c = $good.Clone(); $c.web = 'http://fog.example/fog/'
Check 'pin guard: a plain http address stops' ((Get-FogConfigRefusal $c) -like '*https*')
$c = $good.Clone(); $c.protocol = '2'
Check 'an unknown protocol stops' ((Get-FogConfigRefusal $c) -like '*protocol*')
Check 'no fog.ini stops' ('' -ne (Get-FogConfigRefusal @{}))
Check 'a null fog.ini stops' ('' -ne (Get-FogConfigRefusal $null))

# ----- the server address when WinPE cannot resolve its name

$no = { param($n) $false }
$yes = { param($n) $true }
$r = Get-FogWebTarget 'https://fogserver/fog/' '10.0.0.5' $yes
Check 'web target: a name that resolves is used as is' ('https://fogserver/fog/' -eq $r.Base -and '' -eq $r.HostHeader -and '' -eq $r.Error)
$r = Get-FogWebTarget 'https://fogserver/fog/' '10.0.0.5' $no
Check 'web target: a name that does not resolve goes to ip=, Host keeps the name' (
    'https://10.0.0.5/fog/' -eq $r.Base -and 'fogserver' -eq $r.HostHeader -and '' -eq $r.Error)
$r = Get-FogWebTarget 'https://fogserver:8443/apps/fog/' 'fd00::5' $no
Check 'web target: IPv6 is bracketed and the port is kept' ('https://[fd00::5]:8443/apps/fog/' -eq $r.Base -and 'fogserver:8443' -eq $r.HostHeader)
$r = Get-FogWebTarget 'https://fogserver/fog/' '' $no
Check 'web target: no name and no ip= stops' ('' -eq $r.Base -and $r.Error -like '*cannot resolve fogserver*')
$r = Get-FogWebTarget 'https://fogserver/fog/' 'not-an-ip' $no
Check 'web target: a malformed ip= stops' ('' -eq $r.Base -and '' -ne $r.Error)
$asked = $false
$r = Get-FogWebTarget 'https://10.0.0.1/fog/' '10.0.0.5' { param($n) $script:asked = $true; $false }
Check 'web target: an IP literal is never looked up or replaced' ('https://10.0.0.1/fog/' -eq $r.Base -and -not $asked)

# ----- the hostinfo.php reply

$reply = [IO.File]::ReadAllText($env:FOGWINPE_HOSTINFO)
$want = Get-Content -Raw -LiteralPath $env:FOGWINPE_HOSTINFO_WANT | ConvertFrom-Json
$got = ConvertFrom-FogHostInfo $reply
$same = $true
foreach ($p in $want.PSObject.Properties) {
    if (-not $got.ContainsKey($p.Name) -or $got[$p.Name] -cne [string]$p.Value) {
        $same = $false
        Write-Output "      $($p.Name): want $(ConvertTo-Json ([string]$p.Value)) got $(ConvertTo-Json $got[$p.Name])"
    }
}
Check "hostinfo: every value of hostinfo.php's own printf comes back ($(@($want.PSObject.Properties).Count) values, a quote and a newline among them)" ($same -and @($want.PSObject.Properties).Count -eq $got.Count)
$h = ConvertFrom-FogHostInfo ("[[ -z `$a ]] && export a='1'`n[[ -z `$b ]] && export c='2'`n[[ -z `$d ]] && export d='3'`n")
Check 'hostinfo: a statement whose two names differ is skipped' ('1' -eq $h['a'] -and -not $h.ContainsKey('c') -and '3' -eq $h['d'])
$h = ConvertFrom-FogHostInfo ("[[ -z `$a ]] && export a='1'`n[[ -z `$b ]] && export b='cut`n[[ -z `$c ]] && export c='3'`n")
Check 'hostinfo: an unfinished value ends the parse; nothing after it is read as a statement' ('1' -eq $h['a'] -and -not $h.ContainsKey('b') -and -not $h.ContainsKey('c'))
$h = ConvertFrom-FogHostInfo ("[[ -z `$a ]] && export a='1'; rm -rf /`n[[ -z `$b ]] && export b='2'`n")
Check 'hostinfo: text after the value drops the statement' (-not $h.ContainsKey('a') -and '2' -eq $h['b'])
$h = ConvertFrom-FogHostInfo ("[[ -z `$a ]] && export a=''`n[[ -z `$a ]] && export a='x'`n[[ -z `$a ]] && export a='y'`n")
Check 'hostinfo: shell semantics, the first non-empty value wins' ('x' -eq $h['a'])
$h = ConvertFrom-FogHostInfo ("[[ -z `$a ]] && export a='1'`r`n[[ -z `$A ]] && export A='2'`r`n")
Check 'hostinfo: CRLF line ends, and names are case-sensitive' ('1' -eq $h['a'] -and '2' -eq $h['A'])
$h = ConvertFrom-FogHostInfo 'Invalid tasking!'
Check 'hostinfo: a refusal text gives no values' (0 -eq $h.Count)

# ----- TLS pin guard: the SPKI pin, golden against FosTlsPin

$pins = Get-Content -Raw -LiteralPath $env:FOGWINPE_PINS | ConvertFrom-Json
$ders = @{}
foreach ($p in $pins.PSObject.Properties) {
    $pem = [IO.File]::ReadAllText((Join-Path $env:FOGWINPE_FIXTURES $p.Name))
    $b64 = ($pem -replace '-----[^-]+-----', '') -replace '\s', ''
    $der = [Convert]::FromBase64String($b64)
    $ders[$p.Name] = $der
    Check "pin: $($p.Name) gives FosTlsPin's pin" ([string]$p.Value -ceq (Get-FogSpkiPin $der))
}
Check 'pin: the golden set holds an RSA v3, an EC and a v1 (no version field) certificate' (3 -eq $ders.Count)
$rsa = $ders['rsa-v3.pem']
$ec = $ders['ec-p256.pem']
Check 'pin guard: the right pin matches' (Test-FogPin ([string]$pins.'rsa-v3.pem') $rsa)
Check 'pin guard (two at once): the master pin does not match the node key' (-not (Test-FogPin ([string]$pins.'rsa-v3.pem') $ec))
Check 'pin guard (fails open): an empty expected pin never matches' (-not (Test-FogPin '' $rsa))
Check 'pin guard (edge): a malformed expected pin never matches' (-not (Test-FogPin 'x' $rsa))
$cut = New-Object byte[] 200
[Array]::Copy($rsa, $cut, 200)
Check 'pin guard (fails open): a cut certificate never matches' (-not (Test-FogPin ([string]$pins.'rsa-v3.pem') $cut))
$threw = $false
try { [void](Get-FogSpkiPin $cut) } catch { $threw = $true }
Check 'pin: a cut certificate throws, never a pin of part of it' $threw
$threw = $false
try { [void](Get-FogSpkiPin ([byte[]]@(1, 2, 3))) } catch { $threw = $true }
Check 'pin: three bytes throw' $threw

# ----- disk guard: Select-FogDisk

function Disk {
    param([int]$Number, [long]$Size, [string]$Bus = 'SATA', [string]$Serial = '', [string]$Id = '', [bool]$ReadOnly = $false, [bool]$Boot = $false)
    [pscustomobject]@{
        Number = $Number; Size = $Size; BusType = $Bus; SerialNumber = $Serial; UniqueId = $Id
        IsReadOnly = $ReadOnly; IsBoot = $Boot; FriendlyName = "disk$Number"
    }
}
$G = 1073741824
$r = Select-FogDisk @((Disk 1 (500 * $G) 'NVMe' 'S2'), (Disk 0 (100 * $G) 'SATA' 'S1')) ''
Check 'disk (who asks): no Host Primary Disk takes the first internal disk by number' (0 -eq $r.Disk.Number -and '' -eq $r.Error)
$r = Select-FogDisk @((Disk 0 (32 * $G) 'USB' 'U1'), (Disk 1 (100 * $G) 'SATA' 'S1')) ''
Check 'disk: an internal disk wins over a USB disk with a lower number' (1 -eq $r.Disk.Number)
$r = Select-FogDisk @((Disk 0 (32 * $G) 'USB' 'U1')) ''
Check 'disk (edge): one USB disk only is used (FOS parity, #778)' (0 -eq $r.Disk.Number)
$r = Select-FogDisk @((Disk 0 0 'SATA' 'Z'), (Disk 1 (100 * $G) 'SATA' 'S1')) ''
Check 'disk (edge): a 0-byte disk is never chosen' (1 -eq $r.Disk.Number)
$r = Select-FogDisk @((Disk 0 (100 * $G) 'SATA' 'R' '' $true), (Disk 1 (100 * $G) 'SATA' 'S1')) ''
Check 'disk: a read-only disk is never chosen' (1 -eq $r.Disk.Number)
$r = Select-FogDisk @((Disk 0 (100 * $G) 'SATA' 'B' '' $false $true), (Disk 1 (100 * $G) 'SATA' 'S1')) ''
Check 'disk: the WinPE boot disk is never chosen' (1 -eq $r.Disk.Number)
$r = Select-FogDisk @() ''
Check 'disk (fails open): no disk stops' ($null -eq $r.Disk -and $r.Error -like 'No disk*')
$r = Select-FogDisk @((Disk 0 0 'SATA'), (Disk 1 (9 * $G) 'SATA' '' '' $true)) ''
Check 'disk (fails open): only 0-byte and read-only disks stops' ($null -eq $r.Disk -and '' -ne $r.Error)
$r = Select-FogDisk @((Disk 0 (100 * $G) 'SATA' 'S1')) '/dev/sda'
Check 'disk (fails open): a Linux Host Primary Disk stops' ($null -eq $r.Disk -and $r.Error -like '*Linux device*')
$r = Select-FogDisk @((Disk 0 (100 * $G) 'SATA' 'S1')) '/dev/nvme0n1'
Check 'disk: /dev/nvme0n1 stops too' ($null -eq $r.Disk -and $r.Error -like '*Linux device*')
$r = Select-FogDisk @((Disk 0 (100 * $G) 'SATA' 'S1')) 'S1,/dev/sdb'
Check 'disk: a list holding a Linux device stops' ($null -eq $r.Disk -and $r.Error -like '*Linux device*')
$r = Select-FogDisk @((Disk 0 (100 * $G) 'SATA' 'S1'), (Disk 1 (100 * $G) 'SATA' 'S2')) 'S1,S2'
Check 'disk: two specs stop (a WIM deploy writes one disk)' ($null -eq $r.Disk -and $r.Error -like '*more than one*')
$r = Select-FogDisk @((Disk 0 (100 * $G) 'SATA' 'S1'), (Disk 1 (100 * $G) 'SATA' 'WD-123   ')) 'wd-123'
Check 'disk: a serial matches trimmed and in any case' (1 -eq $r.Disk.Number)
$r = Select-FogDisk @((Disk 0 (100 * $G) 'SATA' 'S1' '5000C500A1B2C3D4'), (Disk 1 (100 * $G) 'SATA' 'S2' '5000C500FFFFFFFF')) '0x5000c500a1b2c3d4'
Check 'disk: a FOS WWN (0x...) matches the Windows UniqueId' (0 -eq $r.Disk.Number)
$r = Select-FogDisk @((Disk 0 (100 * $G) 'SATA' ''), (Disk 1 (100 * $G) 'SATA' '')) 'S9'
Check 'disk (edge): disks with no serial and a serial Host Primary Disk stop' ($null -eq $r.Disk -and $r.Error -like '*matches no disk*')
$r = Select-FogDisk @((Disk 0 (100 * $G) 'SATA' 'SAME'), (Disk 1 (100 * $G) 'SATA' 'SAME')) 'SAME'
Check 'disk (edge): two identical disks named by Host Primary Disk stop; no guess' ($null -eq $r.Disk -and $r.Error -like '*matches 2 disks*')
$r = Select-FogDisk @((Disk 1 (100 * $G) 'SATA' 'SAME'), (Disk 0 (100 * $G) 'SATA' 'SAME')) ''
Check 'disk (edge): two identical disks with no Host Primary Disk take the lower number' (0 -eq $r.Disk.Number)
$r = Select-FogDisk @((Disk 0 (100 * $G) 'SATA' 'S1' '' $true)) 'S1'
Check 'disk: Host Primary Disk never names a read-only disk' ($null -eq $r.Disk)
$r = Select-FogDisk @((Disk 0 (100 * $G) 'SATA' '' '')) ''
Check 'disk: an empty spec never matches an empty serial' ('' -eq $r.Error -and 0 -eq $r.Disk.Number)
$a = Disk 0 (100 * $G) 'SATA' 'S1' 'ID1'
Check 'disk (two at once): the same disk read again passes' (Test-FogSameDisk $a (Disk 0 (100 * $G) 'SATA' 'S1' 'ID1'))
Check 'disk (two at once): another disk under the same number stops' (-not (Test-FogSameDisk $a (Disk 0 (100 * $G) 'USB' 'U9' 'ID9')))
Check 'disk (two at once): a changed size stops' (-not (Test-FogSameDisk $a (Disk 0 (99 * $G) 'SATA' 'S1' 'ID1')))
Check 'disk (fails open): a disk that is gone stops' (-not (Test-FogSameDisk $a $null))
Check 'disk (fails open): no first read stops' (-not (Test-FogSameDisk $null $a))

# ----- disk guard: the target disk menu (#3575)

$nvme = Disk 0 (100 * $G) 'NVMe' 'S0'
$sata = Disk 1 (100 * $G) 'SATA' 'S1'
$usb = Disk 2 (32 * $G) 'USB' 'U1'
$pool = @(Get-FogDiskPool @($null, $usb, (Disk 5 0 'SATA' 'Z'), $sata, (Disk 6 $G 'SATA' 'R' '' $true), (Disk 7 $G 'SATA' 'B' '' $false $true), $nvme))
Check 'pool: null, 0-byte, read-only and WinPE boot disks are left out, the rest is by number' ('0,1,2' -eq (@($pool | ForEach-Object { $_.Number }) -join ','))
Check 'pool (edge): no disk gives an empty pool' (0 -eq @(Get-FogDiskPool @()).Count)

Check 'ask: 1 asks, also with one disk' (Test-FogAskDisk '1' @($nvme) '')
Check 'ask: 1 asks, also with a Host Primary Disk' (Test-FogAskDisk '1' @($nvme, $sata) '/dev/sda')
Check 'ask: multi asks with two disks' (Test-FogAskDisk 'multi' @($nvme, $sata) '')
Check 'ask: multi asks when the Host Primary Disk is only spaces' (Test-FogAskDisk 'multi' @($nvme, $sata) '  ')
Check 'ask: multi does not ask with one disk' (-not (Test-FogAskDisk 'multi' @($nvme) ''))
Check 'ask: multi does not ask with a Host Primary Disk' (-not (Test-FogAskDisk 'multi' @($nvme, $sata) 'S1'))
foreach ($mode in 'yes', '2', 'MULTI', '', ' ', '0', '01', 'true', $null) {
    Check "ask (who asks): '$mode' never asks" (-not (Test-FogAskDisk $mode @($nvme, $sata) ''))
}

# One menu with scripted answers. A $null answer is a timeout. Asking more
# often than there are answers throws, as a WinPE with no console does.
$script:Asked = @()
$script:Shown = @()
$script:Left = @()
function Write-Host { param($Object, [switch]$NoNewline) $script:Shown += [string]$Object }
function Menu {
    param([object[]]$Disks, [object[]]$Answers, [string]$Image = 'win11')
    $script:Asked = @()
    $script:Shown = @()
    $script:Left = New-Object Collections.Queue (, @($Answers))
    return Select-FogDiskByMenu @(Get-FogDiskPool $Disks) {
        param($Prompt)
        $script:Asked += $Prompt
        if ($script:Left.Count -lt 1) { throw 'no console' }
        return $script:Left.Dequeue()
    } $Image
}
$number = 'Type the number of the disk, or c to cancel (5 minute timeout): '
$confirm = 'This is an external/removable disk. Type yes to deploy to it: '
$noTime = 'No target disk was selected in 5 minutes. No disk was changed.'
$canceled = 'The target disk selection was canceled. No disk was changed.'
$three = 'Three wrong answers at the target disk menu. No disk was changed.'
$notYes = 'The deploy to the external disk was not confirmed. No disk was changed.'
$noKeys = 'The target disk menu has no keyboard input. No disk was changed.'
function Stopped { param($Result, [string]$Text) return $null -eq $Result.Disk -and $Text -ceq $Result.Error }

$r = Menu @($sata, $nvme) @('2')
Check 'menu: the number picks the disk, with one prompt' (1 -eq $r.Disk.Number -and '' -eq $r.Error -and $number -ceq ($script:Asked -join '|'))
$r = Menu @($nvme) @('1')
Check 'menu: one disk still asks' (0 -eq $r.Disk.Number -and 1 -eq $script:Asked.Count)
$r = Menu @($nvme, $sata) @("  2`t")
Check 'menu: the answer is trimmed' (1 -eq $r.Disk.Number)

# What it shows. Disk 0 is the USB one, so the menu numbers differ.
$mixed = @(
    (Disk 0 30784094208 'USB' '' 'USBID'), (Disk 1 (8 * $G) 'MMC'), (Disk 2 (8 * $G) 'SD' 'D1')
    (Disk 3 512110190592 'NVMe' ' N1 '), (Disk 4 (100 * $G) '' 'E1')
)
$mixed[3].FriendlyName = "Fast$([char]0x2122) $([char]0x212A)1"
$mixed[4].FriendlyName = ''
$r = Menu $mixed @('1') "W$([char]0xE9) 11"
Check 'menu: the exact screen, internal disks first, then the removable ones' ((@(
            'Choose the disk for image W? 11:'
            '  1) Disk 3  476.9 GiB  Fast? ?1  S/N N1  [NVME]'
            '  2) Disk 4  100.0 GiB    S/N E1  [-]'
            '  3) Disk 0  28.7 GiB  disk0  S/N USBID  [External USB]'
            '  4) Disk 1  8.0 GiB  disk1  S/N -  [Removable]'
            '  5) Disk 2  8.0 GiB  disk2  S/N D1  [Removable]'
            'WARNING: Everything on the selected disk will be erased.'
        ) -join "`n") -ceq ($script:Shown -join "`n"))
Check 'menu: a menu number is not the Windows disk number' (3 -eq $r.Disk.Number)
$culture = [Threading.Thread]::CurrentThread.CurrentCulture
[Threading.Thread]::CurrentThread.CurrentCulture = [Globalization.CultureInfo]::GetCultureInfo('de-DE')
$null = Menu @($nvme) @('1')
[Threading.Thread]::CurrentThread.CurrentCulture = $culture
Check 'menu: the size has a point in every culture' ($script:Shown[1] -clike '*  100.0 GiB  *')

# Who stops it, and what is no answer.
Check 'menu (fails open): a timeout stops' (Stopped (Menu @($nvme, $sata) @($null)) $noTime)
Check 'menu: a timeout after a wrong answer stops' (Stopped (Menu @($nvme, $sata) @('x', $null)) $noTime)
foreach ($c in 'c', 'C', ' c ') {
    Check "menu: '$c' cancels" (Stopped (Menu @($nvme, $sata) @($c)) $canceled)
}
Check 'menu (fails open): no console stops' (Stopped (Menu @($nvme, $sata) @()) $noKeys)
foreach ($wrong in '0', '01', 'x', '', '  ', '3', '1 2', '-1', '1.0', '+1', '1000', '99999999999', 'yes', 'cc', "$([char]0x0661)") {
    $r = Menu @($nvme, $sata) @($wrong, '2')
    Check "menu (edge): '$wrong' is a wrong answer and asks again" (
        1 -eq $r.Disk.Number -and 2 -eq $script:Asked.Count -and "Invalid selection: '$($wrong.Trim())'" -ceq $script:Shown[-1])
}
$r = Menu @($nvme, $sata) @('0', 'x', '2')
Check 'menu: the third answer may be right' (1 -eq $r.Disk.Number)
$r = Menu @($nvme, $sata) @('0', 'x', '3', '2')
Check 'menu: the third wrong answer stops, with two messages before it' (
    (Stopped $r $three) -and 3 -eq $script:Asked.Count -and 2 -eq @($script:Shown -clike 'Invalid selection:*').Count)

# A removable disk needs a yes.
foreach ($bus in 'USB', 'SD', 'MMC') {
    $r = Menu @($nvme, (Disk 2 (32 * $G) $bus 'U1')) @('2', ' yes ')
    Check "menu: a $bus disk is used after yes" (2 -eq $r.Disk.Number -and "$number|$confirm" -ceq ($script:Asked -join '|'))
}
foreach ($no in 'YES', 'y', 'Yes', 'no', '', 'yes please', $null) {
    $r = Menu @($nvme, $usb) @('2', $no, 'yes')
    Check "menu (edge): '$no' does not confirm a removable disk, and it is not asked twice" ((Stopped $r $notYes) -and 2 -eq $script:Asked.Count)
}
Check 'menu (fails open): no console at the confirmation stops' (Stopped (Menu @($nvme, $usb) @('2')) $noKeys)

# An empty pool.
$r = Menu @((Disk 0 0 'SATA')) @('1')
Check 'menu (edge): an empty pool shows no menu and gives the error of Select-FogDisk' (
    (Stopped $r (Select-FogDisk @() '').Error) -and 0 -eq $script:Asked.Count -and 0 -eq $script:Shown.Count)
Remove-Item -LiteralPath Function:Write-Host

# ----- size guard

$img = @{ WimBytes = 5 * $G; AppliedBytes = 12 * $G }
$uefiNeed = (260 + 16) * 1048576 + 12 * $G + (5 * $G + $G) + $G
$r = Get-FogDeployPlan 'UEFI' $uefiNeed $img
Check 'size (edge): a UEFI disk of exactly the needed size fits' ('' -eq $r.Error -and 6144 -eq $r.StagingMiB)
$r = Get-FogDeployPlan 'UEFI' ($uefiNeed - 1) $img
Check 'size: one byte less stops, with both numbers' ($r.Error -like "*$($uefiNeed - 1) bytes*$uefiNeed*")
$biosNeed = 100 * 1048576 + 12 * $G + (5 * $G + $G) + $G
Check 'size (edge): a BIOS disk of exactly the needed size fits' ('' -eq (Get-FogDeployPlan 'BIOS' $biosNeed $img).Error)
Check 'size: BIOS needs less than UEFI' ('' -ne (Get-FogDeployPlan 'BIOS' ($biosNeed - 1) $img).Error)
Check 'size (edge): applied size 0 stops' ('' -ne (Get-FogDeployPlan 'UEFI' (999 * $G) @{ WimBytes = $G; AppliedBytes = 0 }).Error)
Check 'size (fails open): no image.json stops' ('' -ne (Get-FogDeployPlan 'UEFI' (999 * $G) $null).Error)
Check 'size (fails open): an unknown firmware stops' ('' -ne (Get-FogDeployPlan 'ARM' (999 * $G) $img).Error)
$r = Get-FogDeployPlan 'UEFI' (999 * $G) @{ WimBytes = 1; AppliedBytes = 1 }
Check 'size: the staging partition rounds up to whole MiB' (1025 -eq $r.StagingMiB)

# With the recovery partition option (#3578) the staging partition has a
# minimum, and the disk check counts it.
$small = @{ WimBytes = 1; AppliedBytes = 1 }
$r = Get-FogDeployPlan 'UEFI' (999 * $G) $small -Recovery
Check 'size, recovery: a small image gets 2048 MiB of staging' (2048 -eq $r.StagingMiB)
$need = (260 + 16) * 1048576 + 1 + 2 * $G + $G
Check 'size, recovery (edge): the minimum is part of the needed bytes' (
    $need -eq $r.NeedBytes -and '' -eq (Get-FogDeployPlan 'UEFI' $need $small -Recovery).Error -and '' -ne (Get-FogDeployPlan 'UEFI' ($need - 1) $small -Recovery).Error)
$r = Get-FogDeployPlan 'BIOS' $biosNeed $img -Recovery
Check 'size, recovery: a larger staging partition does not change' ('' -eq $r.Error -and 6144 -eq $r.StagingMiB -and $biosNeed -eq $r.NeedBytes)
$r = Get-FogDeployPlan 'UEFI' (999 * $G) $small -Recovery:$false
Check 'size, recovery: with the option off the plan is as before' (1025 -eq $r.StagingMiB)
foreach ($case in @(@(0, 990), @(700, 990), @(720, 990), @(721, 991), @(900, 1170))) {
    Check "recovery size: a winre.wim of $($case[0]) MiB gives $($case[1]) MiB" ($case[1] -eq (Get-FogRecoveryMiB ($case[0] * 1048576)))
}
Check 'recovery size (edge): one byte over 720 MiB rounds up' (991 -eq (Get-FogRecoveryMiB (720 * 1048576 + 1)))

$r = ConvertFrom-FogImageJson '{"format":1,"wim_bytes":5368709120,"applied_bytes":12884901888,"edition":"Pro"}'
Check 'image.json: a good file is read' ('' -eq $r.Error -and 5368709120 -eq $r.Image.WimBytes -and 12884901888 -eq $r.Image.AppliedBytes)
foreach ($bad in @('', 'not json', '[1,2]', '{"format":2,"wim_bytes":1,"applied_bytes":1}', '{"format":1,"wim_bytes":1,"applied_bytes":0}',
        '{"format":1,"wim_bytes":"5","applied_bytes":1}', '{"format":1,"wim_bytes":1.5,"applied_bytes":1}', '{"format":1,"applied_bytes":1}',
        '{"format":1,"wim_bytes":-1,"applied_bytes":1}', '{"format":true,"wim_bytes":1,"applied_bytes":1}')) {
    $r = ConvertFrom-FogImageJson $bad
    Check "image.json (fails open): $bad stops before the disk is changed" ($null -eq $r.Image -and $r.Error -like '*disk was not changed*')
}
$j = New-FogImageJson 100 200 300 'UEFI' 'Professional' '10.0.26100'
$r = ConvertFrom-FogImageJson $j
Check 'image.json: what a capture writes, a deploy reads' ('' -eq $r.Error -and 100 -eq $r.Image.WimBytes -and 200 -eq $r.Image.AppliedBytes)
$o = $j | ConvertFrom-Json
Check 'image.json: it records the used bytes, firmware, edition, version and protocol' (
    300 -eq $o.used_bytes -and 'UEFI' -eq $o.source_firmware -and 'Professional' -eq $o.edition -and '10.0.26100' -eq $o.version -and 1 -eq $o.script_protocol)

# ----- diskpart

$want = @('select disk 2', 'clean', 'convert gpt', 'create partition efi size=260', 'format quick fs=fat32 label="System"', 'assign letter=S',
    'create partition msr size=16', 'create partition primary', 'shrink minimum=6144', 'format quick fs=ntfs label="Windows"', 'assign letter=W',
    'create partition primary', 'format quick fs=ntfs label="FOG staging"', 'assign letter=T', 'exit') -join "`r`n"
Check 'diskpart: the UEFI layout (ESP, MSR, Windows, staging at the end)' (($want + "`r`n") -ceq (New-FogDiskpartScript 2 'UEFI' 6144))
$want = @('select disk 0', 'clean', 'convert mbr', 'create partition primary size=100', 'format quick fs=ntfs label="System"', 'assign letter=S', 'active',
    'create partition primary', 'shrink minimum=1025', 'format quick fs=ntfs label="Windows"', 'assign letter=W',
    'create partition primary', 'format quick fs=ntfs label="FOG staging"', 'assign letter=T', 'exit') -join "`r`n"
Check 'diskpart: the BIOS layout (active system, Windows, staging at the end)' (($want + "`r`n") -ceq (New-FogDiskpartScript 0 'BIOS' 1025))
foreach ($case in @(@(0, 'ARM', 10), @(0, 'UEFI', 0), @(-1, 'UEFI', 10))) {
    $threw = $false
    try { [void](New-FogDiskpartScript $case[0] $case[1] $case[2]) } catch { $threw = $true }
    Check "diskpart (fails open): disk $($case[0]), $($case[1]), staging $($case[2]) MiB throws" $threw
}
Check 'diskpart: the finish removes the staging volume and extends Windows' (
    "select volume=T`r`ndelete volume`r`nselect volume=W`r`nextend`r`nexit`r`n" -ceq (New-FogDiskpartFinish))

# ----- diskpart, the recovery partition (#3578)

$want = @('select volume=T', 'delete volume', 'select volume=W', 'extend size=4974', 'select disk 2', 'create partition primary',
    'format quick fs=ntfs label="Recovery"', 'assign letter=R', 'exit') -join "`r`n"
Check 'recovery: the create script grows Windows and puts the partition after it' (($want + "`r`n") -ceq (New-FogRecoveryCreate 2 6144 1170))
foreach ($case in @(@(-1, 6144, 1170), @(0, 990, 990), @(0, 989, 990), @(0, 6144, 0))) {
    $threw = $false
    try { [void](New-FogRecoveryCreate $case[0] $case[1] $case[2]) } catch { $threw = $true }
    Check "recovery (fails open): create with disk $($case[0]), staging $($case[1]), recovery $($case[2]) throws" $threw
}
Check 'recovery: the UEFI mark has the type ID and the attributes of Microsoft' (
    "select volume=R`r`nset id=de94bba4-06d1-4d40-a16a-bfd50179d6ac`r`ngpt attributes=0x8000000000000001`r`nremove`r`nexit`r`n" -ceq (New-FogRecoveryMark 'UEFI'))
Check 'recovery: the BIOS mark has type 27' ("select volume=R`r`nset id=27`r`nremove`r`nexit`r`n" -ceq (New-FogRecoveryMark 'BIOS'))
$threw = $false
try { [void](New-FogRecoveryMark 'ARM') } catch { $threw = $true }
Check 'recovery (fails open): the mark of another firmware throws' $threw
$undo = @(New-FogRecoveryUndo)
Check 'recovery: the undo is three scripts, one volume in each' (
    3 -eq $undo.Count -and
    "select volume=T`r`ndelete volume`r`nexit`r`n" -ceq $undo[0] -and
    "select volume=R`r`ndelete partition override`r`nexit`r`n" -ceq $undo[1] -and
    "select volume=W`r`nextend`r`nexit`r`n" -ceq $undo[2])
foreach ($text in '\\?\GLOBALROOT\device\harddisk0\partition4\Recovery\WindowsRE', '<WinreLocation path="\recovery\windowsre" id="0"/>', "a`nb \RECOVERY\WINDOWSRE`nc") {
    Check "recovery: the folder is found in $($text | ConvertTo-Json)" (Test-FogRecoveryPath $text)
}
foreach ($text in '', $null, 'Windows RE location:', '\Windows\System32\Recovery', '/Recovery/WindowsRE') {
    Check "recovery (edge): the folder is not in $($text | ConvertTo-Json)" (-not (Test-FogRecoveryPath $text))
}
$sized = Join-Path ([IO.Path]::GetTempPath()) ('fogwinpe-' + [Guid]::NewGuid())
[IO.File]::WriteAllText($sized, 'abc')
Check 'recovery: the size of a file, and 0 for a missing file and for a folder' (
    3 -eq (Get-FogFileSize $sized) -and 0 -eq (Get-FogFileSize "$sized.none") -and 0 -eq (Get-FogFileSize ([IO.Path]::GetTempPath())))
Remove-Item -LiteralPath $sized
Check 'recovery: a letter that no drive has is free' (-not (Test-FogDriveLetter 'R'))

# ----- DISM

Check 'dism: a progress bar gives its percent' (45.0 -eq (ConvertFrom-FogDismProgress '[==========================45.0%                          ]'))
Check 'dism: 100 %' (100 -eq (ConvertFrom-FogDismProgress '[==========================100.0%==========================] '))
Check 'dism: a decimal comma' (45.5 -eq (ConvertFrom-FogDismProgress '[===== 45,5% =====]'))
Check 'dism: a line with no bar gives nothing' ($null -eq (ConvertFrom-FogDismProgress 'Image Version: 10.0.26100.1'))
Check 'dism: 101 % gives nothing' ($null -eq (ConvertFrom-FogDismProgress '[=== 101.0% ===]'))
$info = ConvertFrom-FogWimInfo @('Details for image : T:\image.wim', '', 'Index : 1', 'Name : FOG image', 'Size : 12,884,901,888 bytes',
    'WIM Bootable : No', 'Architecture : x64', 'Version : 10.0.26100', 'Edition : Professional', 'The operation completed successfully.')
Check 'dism: Get-WimInfo gives the size, version and edition' (12884901888 -eq $info.Bytes -and '10.0.26100' -eq $info.Version -and 'Professional' -eq $info.Edition)
Check 'dism: a size with dots as group marks' (1234567 -eq (ConvertFrom-FogWimInfo @('Size : 1.234.567 bytes')).Bytes)
Check 'dism: no size gives 0' (0 -eq (ConvertFrom-FogWimInfo @('Error: 87')).Bytes)

$info = ConvertFrom-FogWimInfo @('Size : 5 bytes', 'Version : <undefined>', 'Edition : <undefined>')
Check 'dism: the edition and version <undefined> are empty (#3676)' (5 -eq $info.Bytes -and '' -ceq $info.Edition -and '' -ceq $info.Version)

# ----- capture safety guard

function Bytes([string]$s) { , [Text.Encoding]::ASCII.GetBytes($s) }
foreach ($sig in 'hibr', 'HIBR', 'wake', 'WAKE') {
    Check "hibernation: $sig is a hibernation image" (Test-FogHibernated (Bytes ($sig + 'xxxx')))
}
foreach ($sig in 'RSTR', 'Hibr', "`0`0`0`0") {
    Check "hibernation: $(ConvertTo-Json $sig) is not" (-not (Test-FogHibernated (Bytes ($sig + 'xxxx'))))
}
Check 'hibernation: 3 bytes are not' (-not (Test-FogHibernated (Bytes 'hib')))
Check 'hibernation: nothing is not' (-not (Test-FogHibernated $null))
$ntfs = New-Object byte[] 512
[Array]::Copy(([byte[]](0xEB, 0x52, 0x90) + (Bytes 'NTFS    ')), $ntfs, 11)
$fve = New-Object byte[] 512
[Array]::Copy(([byte[]](0xEB, 0x58, 0x90) + (Bytes '-FVE-FS-')), $fve, 11)
Check 'BitLocker: -FVE-FS- in the first sector' (Test-FogBitLocker $fve)
$low = New-Object byte[] 512
[Array]::Copy((Bytes '-fve-fs-'), 0, $low, 100, 8)
Check 'BitLocker: any case, anywhere in the sector (FOS greps -ie)' (Test-FogBitLocker $low)
Check 'BitLocker: an NTFS boot sector is not' (-not (Test-FogBitLocker $ntfs))
Check 'BitLocker: nothing is not' (-not (Test-FogBitLocker $null))

$vols = @(@{ Name = 'p1'; Head = $ntfs }, @{ Name = 'p2'; Head = $ntfs })
$clean = @{ Exists = $true; Head = (Bytes "`0`0`0`0") }
$r = Get-FogCaptureRefusal $vols $clean $false $false
Check 'capture safety (who asks): a clean disk captures' ('' -eq $r.Error -and -not $r.DeleteHiberfil)
$r = Get-FogCaptureRefusal $vols @{ Exists = $false; Head = $null } $false $false
Check 'capture safety: no hiberfil.sys captures' ('' -eq $r.Error)
$r = Get-FogCaptureRefusal @(@{ Name = 'p1'; Head = $ntfs }, @{ Name = 'disk 0 partition 4'; Head = $fve }) $clean $false $false
Check 'capture safety (edge): BitLocker on a volume that is not the Windows volume stops' ($r.Error -like '*BitLocker*partition 4*' -or $r.Error -like '*partition 4*BitLocker*')
$r = Get-FogCaptureRefusal @(@{ Name = 'p1'; Head = $fve }) $clean $true $false
Check 'capture safety: bitlockerbypass=1 skips the BitLocker test, as for FOS' ('' -eq $r.Error)
$r = Get-FogCaptureRefusal @(@{ Name = 'p2'; Head = $null }) $clean $false $false
Check 'capture safety (fails open): an unreadable first sector stops' ($r.Error -like '*Could not read the first sector of p2*')
$r = Get-FogCaptureRefusal $vols @{ Exists = $true; Head = $null } $false $false
Check 'capture safety (fails open): a hiberfil.sys that cannot be read stops' ($r.Error -like '*hiberfil.sys exists but could not be read*')
$r = Get-FogCaptureRefusal $vols $null $false $false
Check 'capture safety (fails open): no hiberfil.sys answer stops' ('' -ne $r.Error)
$r = Get-FogCaptureRefusal $vols @{ Exists = $true; Head = (Bytes 'HIBR') } $false $false
Check 'capture safety: a Fast Startup shutdown stops with the fix' ($r.Error -like '*Fast Startup*shutdown /s /t 0*')
$r = Get-FogCaptureRefusal $vols @{ Exists = $true; Head = (Bytes 'hibr') } $false $true
Check 'capture safety: ignorepg=1 deletes the hibernation file instead (FOS parity)' ('' -eq $r.Error -and $r.DeleteHiberfil)
$r = Get-FogCaptureRefusal $vols @{ Exists = $true; Head = (Bytes 'wake') } $true $true
Check 'capture safety: bitlockerbypass does not skip the hibernation test' ($r.DeleteHiberfil)
Check 'capture space: 70 % of the used bytes free captures' ('' -eq (Get-FogCaptureSpaceRefusal 70 100))
Check 'capture space: one byte less stops' ('' -ne (Get-FogCaptureSpaceRefusal 69 100))
Check 'capture space: the text has the numbers in GiB and what to do' ((Get-FogCaptureSpaceRefusal 8353711227 59163174502) -ceq 'The Windows volume has 7.7 GiB free, and the capture needs 38.6 GiB (70 % of the 55.1 GiB used) for a temporary copy. Free some space in Windows and capture again, or use an image with the Partclone engine, which needs no local copy.')
Check 'capture safety (who asks): no offline files captures' ('' -eq (Get-FogOfflineRefusal @()))
Check 'capture safety (fails open): dir printing nothing but blank lines captures' ('' -eq (Get-FogOfflineRefusal @('', '  ')))
$r = Get-FogOfflineRefusal @('C:\Users\a\OneDrive\Documents\x.pptx', 'C:\Users\b\OneDrive\y.docx')
Check 'capture safety (edge): OneDrive placeholders stop, with the count and a path' ($r -like '2 files*only in the cloud*C:\Users\a\OneDrive\Documents\x.pptx*capture again.')
Check 'capture safety (two at once): a text line from dir is not counted as a file' ((Get-FogOfflineRefusal @('File Not Found', 'C:\x')) -like '1 files*')
Check 'capture: the exclusion list leaves out the capture folders and the staged WinPE' ("[ExclusionList]`r`n\`$ntfs.log`r`n\hiberfil.sys`r`n\pagefile.sys`r`n\swapfile.sys`r`n\System Volume Information`r`n\RECYCLER`r`n\Windows\CSC`r`n\fog-capture`r`n\fog-scratch`r`n\Program Files\FOG\agent\winpe`r`n" -ceq (New-FogDismExclusion))
Check 'capture: with -ReAgent the exclusion list has ReAgent.xml too (#3676)' (((New-FogDismExclusion) + "\Windows\System32\Recovery\ReAgent.xml`r`n") -ceq (New-FogDismExclusion -ReAgent))

# ----- integrity guard: the manifest

function Manifest([object[]]$Files) {
    , [Text.Encoding]::UTF8.GetBytes((@{ generation = 3; files = $Files } | ConvertTo-Json -Compress -Depth 4))
}
$hexA = 'a' * 64
$okFiles = @(@{ path = 'image.json'; size = 120; sha256 = $hexA }, @{ path = 'image.wim'; size = 5368709120; sha256 = $hexA })
$body = Manifest $okFiles
$sha = Get-FogSha256Hex $body
$r = Test-FogManifest $body $sha
Check 'manifest: a manifest with its hash gives its files' ('' -eq $r.Error -and 5368709120 -eq $r.Files['image.wim'].Size -and $hexA -eq $r.Files['image.json'].Sha256)
Check 'manifest: the hash from hostinfo may be uppercase' ('' -eq (Test-FogManifest $body $sha.ToUpperInvariant()).Error)
$r = Test-FogManifest $body ('0' * 64)
Check 'integrity (fails open): a manifest whose SHA-256 differs from fogcontentmanifest stops' ($r.Error -like '*does not match the hash*' -and $null -eq $r.Files)
Check 'integrity (fails open): no fogcontentmanifest stops' ('' -ne (Test-FogManifest $body '').Error)
Check 'integrity (fails open): no body stops' ('' -ne (Test-FogManifest $null $sha).Error)
foreach ($bad in '../image.wim', 'a/b', '.hidden', 'image.wim.part', '', ('x' * 129)) {
    $f = @(@{ path = 'image.json'; size = 1; sha256 = $hexA }, @{ path = 'image.wim'; size = 1; sha256 = $hexA }, @{ path = $bad; size = 1; sha256 = $hexA })
    $b = Manifest $f
    $r = Test-FogManifest $b (Get-FogSha256Hex $b)
    Check "integrity (edge): the name $(ConvertTo-Json $bad) stops (NAME_PATTERN)" ($r.Error -like '*does not read*')
}
$b = Manifest @(@{ path = 'image.wim'; size = 1; sha256 = $hexA })
Check 'integrity: a manifest with no image.json stops (not a WIM image)' ((Test-FogManifest $b (Get-FogSha256Hex $b)).Error -like '*no image.json*')
$b = Manifest @(@{ path = 'image.json'; size = 1; sha256 = $hexA }, @{ path = 'image.wim'; size = 1; sha256 = ('A' * 64) })
Check 'integrity: an uppercase file hash stops (the server writes lowercase)' ('' -ne (Test-FogManifest $b (Get-FogSha256Hex $b)).Error)
$b = Manifest @(@{ path = 'image.json'; size = 1; sha256 = $hexA }, @{ path = 'image.wim'; size = -1; sha256 = $hexA })
Check 'integrity: a negative size stops' ('' -ne (Test-FogManifest $b (Get-FogSha256Hex $b)).Error)
$b = Manifest @(@{ path = 'image.json'; size = 1; sha256 = $hexA }, @{ path = 'image.json'; size = 1; sha256 = $hexA }, @{ path = 'image.wim'; size = 1; sha256 = $hexA })
Check 'integrity: a name listed twice stops' ((Test-FogManifest $b (Get-FogSha256Hex $b)).Error -like '*twice*')
$b = [Text.Encoding]::UTF8.GetBytes('{"generation":1}')
Check 'integrity: a manifest with no files stops' ('' -ne (Test-FogManifest $b (Get-FogSha256Hex $b)).Error)
$b = [Text.Encoding]::UTF8.GetBytes('not json')
Check 'integrity: a body that is not JSON stops' ('' -ne (Test-FogManifest $b (Get-FogSha256Hex $b)).Error)
$w = @{ Size = 3; Sha256 = $hexA }
Check 'integrity: a file of the manifest size and hash is used' ('' -eq (Get-FogFileRefusal 'image.wim' $w 3 $hexA))
Check 'integrity (fails open): a file whose hash differs stops before dism' ((Get-FogFileRefusal 'image.wim' $w 3 ('b' * 64)) -like '*does not match the manifest hash*')
Check 'integrity (edge): an uppercase copy of the right hash stops' ('' -ne (Get-FogFileRefusal 'image.wim' $w 3 $hexA.ToUpperInvariant()))
Check 'integrity (fails open): a short file stops' ((Get-FogFileRefusal 'image.wim' $w 2 $hexA) -like '*2 bytes*')
Check 'integrity (fails open): a file the manifest does not list stops' ('' -ne (Get-FogFileRefusal 'image.wim' $null 3 $hexA))
Check 'sha256: the empty string' ('e3b0c44298fc1c149afbf4c8996fb92427ae41e4649b934ca495991b7852b855' -eq (Get-FogSha256Hex ([byte[]]@())))

# ----- an imported WIM file (#3574)

$b = Manifest @(@{ path = 'image.wim'; size = 7; sha256 = $hexA })
$r = Test-FogManifest $b (Get-FogSha256Hex $b) $true
Check 'imported: a manifest with image.wim only is used' ('' -eq $r.Error -and 7 -eq $r.Files['image.wim'].Size)
$b = Manifest @(@{ path = 'image.json'; size = 7; sha256 = $hexA })
Check 'imported: a manifest with no image.wim stops' ((Test-FogManifest $b (Get-FogSha256Hex $b) $true).Error -like '*no image.wim*')
Check 'index: a missing hostinfo key (an older server) is 1' (1 -eq (Get-FogWimIndex (@{})['wimindex']))
Check 'index: 1, 3 and 9999 are used' (1 -eq (Get-FogWimIndex '1') -and 3 -eq (Get-FogWimIndex '3') -and 9999 -eq (Get-FogWimIndex '9999'))
foreach ($bad in '0', '01', '-1', '1;x', '10000', ' 1', "1`n", '1.0', 'x') {
    Check "index (edge): $(ConvertTo-Json $bad) is refused" (0 -eq (Get-FogWimIndex $bad))
}
Check 'imported: a missing hostinfo key, or 0, is a capture' (0 -eq (Get-FogImportedBytes (@{})['wimappliedbytes']) -and 0 -eq (Get-FogImportedBytes '0'))
Check 'imported: 18 digits are used' (999999999999999999 -eq (Get-FogImportedBytes '999999999999999999'))
foreach ($bad in '01', '-1', '1;x', '1000000000000000000', "5`n", '1.5', 'x') {
    Check "imported (edge): $(ConvertTo-Json $bad) is refused" (-1 -eq (Get-FogImportedBytes $bad))
}

# ----- the capture's compression level (#3384)

foreach ($level in 'none', 'fast', 'max') {
    Check "compress: $level is used" ($level -ceq (Get-FogWimCompress $level))
}
Check 'compress: an empty value is max' ('max' -ceq (Get-FogWimCompress ''))
Check 'compress: a missing hostinfo key (an older server) is max' ('max' -ceq (Get-FogWimCompress (@{})['wimcompress']))
foreach ($bad in 'lzms', 'recovery', 'FAST', 'fast /Verify') {
    Check "compress: $bad is max" ('max' -ceq (Get-FogWimCompress $bad))
}
$captureText = (Get-Command Invoke-FogCapture).Definition
Check 'compress: the capture passes the hostinfo value to dism' ($captureText.Contains('"/Compress:$(Get-FogWimCompress $script:FogInfo[''wimcompress''])"'))

# ----- a commit that timed out

Check 'commit: a whole, unlocked .part means commit again' ('recommit' -eq (Get-FogCommitVerdict 200 0))
Check 'commit: .part gone means upload again (a rename and a mismatch look alike)' ('gone' -eq (Get-FogCommitVerdict 409 200))
Check 'commit: .part present and locked means wait' ('wait' -eq (Get-FogCommitVerdict 409 409))
Check 'commit (fails open): a 500 is unknown' ('unknown' -eq (Get-FogCommitVerdict 500 0))
Check 'commit (fails open): a probe that did not answer is unknown' ('unknown' -eq (Get-FogCommitVerdict 409 0))

# ----- progress, end action, form

$o = (New-FogProgressBody 'aa:bb:cc:dd:ee:ff' 'tok' 50 200 10 0) | ConvertFrom-Json
Check 'progress: the numbers' (50 -eq $o.bytes_done -and 200 -eq $o.bytes_total -and 5 -eq $o.rate_bps -and 30 -eq $o.remaining_s -and 25 -eq $o.percent)
Check 'progress: no partition_bytes on a deploy' ($null -eq $o.PSObject.Properties['partition_bytes'])
$o = (New-FogProgressBody 'm' 't' 300 200 0 999) | ConvertFrom-Json
Check 'progress: done is held to total, no rate at 0 s, partition_bytes on a capture' (200 -eq $o.bytes_done -and 0 -eq $o.rate_bps -and 999 -eq $o.partition_bytes)
$status = '60.00MiB@00:08:32@00:42:40@512.00 MiB@3.00 GiB@16.67'
Check 'status text: rate in MiB for each minute, times, sizes, percent' ($status -ceq (New-FogProgressStatus 536870912 3221225472 512))
Check 'status text: hours above 99, and no rate at 0 bytes' ('0.00MiB@100:00:01@00:00:00@0.00 B@1.00 KiB@0.00' -ceq (New-FogProgressStatus 0 1024 360001))
$culture = [Threading.Thread]::CurrentThread.CurrentCulture
try {
    [Threading.Thread]::CurrentThread.CurrentCulture = [Globalization.CultureInfo]::GetCultureInfo('de-DE')
    Check 'status text: a point and no comma on a German Windows' ($status -ceq (New-FogProgressStatus 536870912 3221225472 512))
} finally {
    [Threading.Thread]::CurrentThread.CurrentCulture = $culture
}
Check 'end: X-FOG-Shutdown 1 shuts down' ('shutdown' -eq (Get-FogEndAction '1' ''))
Check 'end: X-FOG-Shutdown 0 reboots, whatever the task said' ('reboot' -eq (Get-FogEndAction '0' '1'))
Check 'end: no header follows the task shutdown=1' ('shutdown' -eq (Get-FogEndAction '' '1'))
Check 'end: no header and no shutdown reboots' ('reboot' -eq (Get-FogEndAction '' ''))
$f = [ordered]@{ mac = 'aa:bb|cc:dd'; text = 'a=b&c d' }
Check 'form: values are URL-encoded' ('mac=aa%3Abb%7Ccc%3Add&text=a%3Db%26c%20d' -eq (ConvertTo-FogForm $f))

# ----- the hostinfo.php request: who chose the storage node (#3388)

$menu = 'mac=m&hosttoken=k&taskinfo=1&report=1&content=1&contentup=1&engine=wim&winpever=1'
$local = 'mac=m&hosttoken=k&report=1&content=1&contentup=1&engine=wim&winpever=1'
Check 'task info: no boot key sends taskinfo=1' ($menu -ceq (ConvertTo-FogForm (New-FogTaskInfoFields 'm' 'k' '')))
Check 'task info: boot=local leaves taskinfo out' ($local -ceq (ConvertTo-FogForm (New-FogTaskInfoFields 'm' 'k' 'local')))
foreach ($boot in 'LOCAL', 'Local', 'local2', 'pxe') {
    Check "task info (edge): boot=$boot sends taskinfo=1" ($menu -ceq (ConvertTo-FogForm (New-FogTaskInfoFields 'm' 'k' $boot)))
}
$i = ConvertFrom-FogIni "[fog]`nboot=local`n"
Check 'task info: fog.ini gives the boot value' ('local' -ceq [string]$i['boot'])

# ----- a failed task: restart or stay (#3388)

Check 'failure: local boot before the check-in reboots' ('reboot' -ceq (Get-FogFailAction 'local' $false))
Check 'failure: local boot after the check-in stays' ('stay' -ceq (Get-FogFailAction 'local' $true))
foreach ($boot in '', 'pxe', 'LOCAL') {
    Check "failure (edge): boot='$boot' stays before the check-in" ('stay' -ceq (Get-FogFailAction $boot $false))
    Check "failure (edge): boot='$boot' stays after the check-in" ('stay' -ceq (Get-FogFailAction $boot $true))
}

# ----- the real Invoke-FogMain and Stop-FogTask, with Windows stubbed (#3388)

$pwsh = (Get-Process -Id $PID).Path
$runner = Join-Path $PSScriptRoot 'fogwinpe.Run.ps1'
function Invoke-Run {
    param([string[]]$Arguments, [string]$File = $runner)
    $root = Join-Path ([IO.Path]::GetTempPath()) ('fogwinpe-' + [Guid]::NewGuid())
    $null = New-Item -ItemType Directory -Path $root
    $out = Join-Path $root 'calls.txt'
    try {
        # The pipe gives the run a stdin that is no console.
        $script:RunShown = ('' | & $pwsh -NoProfile -NonInteractive -File $File -Out $out -Root $root @Arguments 2>&1 | Out-String)
        $script:RunLog = ''
        $log = Join-Path $root 'fogwinpe.log'
        if (Test-Path -LiteralPath $log) { $script:RunLog = [IO.File]::ReadAllText($log) }
        if (-not (Test-Path -LiteralPath $out)) { return '' }
        return (@(Get-Content -LiteralPath $out) -join '; ')
    } finally {
        Remove-Item -LiteralPath $root -Recurse -Force -ErrorAction SilentlyContinue
    }
}
function CheckRun {
    param([string]$Label, [string]$Want, [string[]]$Arguments)
    $got = Invoke-Run $Arguments
    Check "$Label [$got]" ($Want -ceq $got)
}

CheckRun 'local boot, no storage cmdlets: restarts' 'wpeutil reboot' @('-Boot', 'local', '-NoDisk')
CheckRun 'PXE boot, no storage cmdlets: command prompt' 'cmd.exe' @('-NoDisk')
foreach ($type in 'down', 'up') {
    CheckRun "local boot, no HTTPS transfer ($type): warning, restart, no check-in" `
        'report warning; wpeutil reboot' @('-Boot', 'local', '-Type', $type, '-NoContent')
    CheckRun "PXE boot, no HTTPS transfer ($type): error, prompt, no check-in" `
        'report error; cmd.exe' @('-Type', $type, '-NoContent')
}
CheckRun 'local boot: hostinfo.php is asked to choose the node (no taskinfo)' `
    'hostinfo taskinfo=; report warning; wpeutil reboot' @('-Boot', 'local', '-NoContent', '-ShowInfo')
CheckRun 'PXE boot: hostinfo.php keeps the boot menu node (taskinfo=1)' `
    'hostinfo taskinfo=1; report error; cmd.exe' @('-NoContent', '-ShowInfo')
$rootUpdate = 'registry SOFTWARE\Policies\Microsoft\SystemCertificates\AuthRoot DisableRootAutoUpdate=1; request getversion.php; report error; cmd.exe'
CheckRun 'the root certificate update is off before the first request' $rootUpdate @('-NoContent', '-ShowStart')
CheckRun 'a registry write that fails does not stop the script' $rootUpdate @('-NoContent', '-ShowStart', '-NoRegistry')
CheckRun 'local boot, task canceled before the check-in: the loop ends, warning, restart' `
    'post service/Pre_Stage1.php taskid=9; post service/Pre_Stage1.php taskid=9; report warning; wpeutil reboot' `
    @('-Boot', 'local', '-CheckIn', 'none,none')
CheckRun 'local boot, one no-task answer between others: keeps waiting' `
    'post service/Pre_Stage1.php taskid=9; post service/Pre_Stage1.php taskid=9; post service/Pre_Stage1.php taskid=9; post service/Pre_Stage1.php taskid=9; deploy checkedin=True; report error; cmd.exe' `
    @('-Boot', 'local', '-CheckIn', 'none,wait,none,go')
CheckRun 'local boot, a refusal with no header: keeps waiting' `
    'post service/Pre_Stage1.php taskid=9; post service/Pre_Stage1.php taskid=9; deploy checkedin=True; report error; cmd.exe' `
    @('-Boot', 'local', '-CheckIn', 'wait,go')
CheckRun 'PXE boot, no active task: two answers stop it, with no report' `
    'post service/Pre_Stage1.php taskid=9; post service/Pre_Stage1.php taskid=9; cmd.exe' `
    @('-CheckIn', 'none,none,go')
CheckRun 'PXE boot, one no-task answer between others: keeps waiting' `
    'post service/Pre_Stage1.php taskid=9; post service/Pre_Stage1.php taskid=9; post service/Pre_Stage1.php taskid=9; post service/Pre_Stage1.php taskid=9; deploy checkedin=True; report error; cmd.exe' `
    @('-CheckIn', 'none,wait,none,go')
foreach ($boot in 'local', '') {
    CheckRun "boot='$boot', the header with an error status is no answer about the task: keeps waiting (#4563)" `
        ('post service/Pre_Stage1.php taskid=9; ' * 5 + 'deploy checkedin=True; report error; cmd.exe') `
        @('-Boot', $boot, '-CheckIn', 'fail,fail,none,fail,go')
}
CheckRun 'local boot, failure after the check-in: error, prompt' `
    'post service/Pre_Stage1.php taskid=9; deploy checkedin=True; report error; cmd.exe' @('-Boot', 'local')
CheckRun 'local boot, capture failure after the check-in: error, prompt' `
    'post service/Pre_Stage1.php taskid=9; capture checkedin=True; report error; cmd.exe' @('-Boot', 'local', '-Type', 'up')

# ----- a task that is gone at the checkout (#4083)

$ended = 'FAILED: This task is no longer active. FOG may not have recorded its result.'
$diskGone = ' The disk was changed; its old content is gone.'
function CheckOutRun {
    param([string]$Label, [string[]]$Before, [string]$Post, [int]$Posts, [string]$After, [string]$Line, [string[]]$Arguments)
    CheckRun $Label ((@($Before) + @($Post) * $Posts + @($After)) -join '; ') (@('-Finish') + $Arguments)
    Check "${Label}: the log has the line '$Line'" (@($script:RunLog -split '\r?\n' -replace '\A\d\d:\d\d:\d\d ', '') -ccontains $Line)
}
$six = (@('none') * 6) -join ','
$five = (@('none') * 5) -join ','
$checkedIn = 'post service/Pre_Stage1.php taskid=9'
$downDone = @('deploy checkedin=True', 'report warning')
CheckOutRun 'local boot, task gone at the checkout: six answers stop a deploy, with no report' `
    (@($checkedIn) + $downDone) 'post service/Post_Stage3.php taskid=9' 6 'cmd.exe' ($ended + $diskGone) @('-Boot', 'local', '-CheckOut', "$six,done")
CheckOutRun 'local boot, task gone at the checkout: six answers stop a capture, with no report' `
    @($checkedIn, 'capture checkedin=True') 'post service/Post_Stage2.php taskid=9' 6 'cmd.exe' $ended @('-Boot', 'local', '-Type', 'up', '-CheckOut', "$six,done")
CheckOutRun 'PXE boot, task gone at the checkout: six answers stop it' `
    (@($checkedIn) + $downDone) 'post service/Post_Stage3.php taskid=9' 6 'cmd.exe' ($ended + $diskGone) @('-CheckOut', "$six,done")
CheckOutRun 'five no-task answers and then ##: the task completes' `
    (@($checkedIn) + $downDone) 'post service/Post_Stage3.php taskid=9' 6 'wpeutil reboot' 'Task complete.' @('-Boot', 'local', '-CheckOut', "$five,done")
CheckOutRun 'another answer between no-task answers: the count starts again' `
    (@($checkedIn) + $downDone) 'post service/Post_Stage3.php taskid=9' 12 'wpeutil reboot' 'Task complete.' @('-Boot', 'local', '-CheckOut', "$five,wait,$five,done")
CheckOutRun 'the header with an error status at the checkout: no answer about the task (#4563)' `
    (@($checkedIn) + $downDone) 'post service/Post_Stage3.php taskid=9' 13 'wpeutil reboot' 'Task complete.' @('-CheckOut', ('fail,' * 6 + "$five,fail,done"))

# ----- the same run with a boot token, for a computer with no host (#3576)

# Runs the script with a boot token, and checks also what it shows and logs:
# a text to find, and never the token.
function CheckTokenRun {
    param([string]$Label, [string]$Want, [string[]]$Arguments, [string]$Text, [string]$Token = $bootToken)
    $got = Invoke-Run (@('-ShowFields', '-BootToken', $Token) + $Arguments)
    Check "$Label [$got]" ($Want -ceq $got)
    Check "${Label}: the screen and the log say '$Text'" (
        $script:RunShown.Contains($Text) -and $script:RunLog.Contains($Text))
    Check "${Label}: neither the screen nor the log has the token" (
        '' -ne $script:RunLog -and
        -not $script:RunShown.Contains($Token) -and -not $script:RunLog.Contains($Token))
}
$bootToken = '0123456789abcdef' * 4
$mac = 'mac=02:00:00:00:00:01'
$with = 'fogtoken=<boot token>'
$askInfo = "form service/winpe/taskinfo.php $mac&$with"
$tokenIn = "form service/Pre_Stage1.php $mac&type=down&engine=wim&winpever=1&$with&taskid=9"

CheckTokenRun 'boot token: each request of a deploy has it, and none asks for a host' (@(
        $askInfo
        $tokenIn
        'deploy checkedin=True'
        "form service/progress.php $mac&status=rate@time@time@512.00 MiB@1.00 GiB@50.00&$with"
        "form service/taskerror.php $mac&type=warning&script=fogwinpe&text=a warning&$with&taskid=9"
        "form service/Post_Stage3.php $mac&type=down&engine=wim&winpever=1&$with&taskid=9"
        'wpeutil reboot'
    ) -join '; ') @('-Finish') 'Task: deploy of image i for an unregistered computer'
CheckTokenRun 'boot token, failure after the check-in: the report has it' (@(
        $askInfo
        $tokenIn
        'deploy checkedin=True'
        "form service/taskerror.php $mac&type=error&script=fogwinpe&text=stopped in the deploy&$with&taskid=9"
        'cmd.exe'
    ) -join '; ') @() 'FAILED: stopped in the deploy'
CheckTokenRun 'boot token, task gone at the check-in: two answers stop it, with no report' `
    "$askInfo; $tokenIn; $tokenIn; cmd.exe" @('-CheckIn', 'none,none,go') `
    'FAILED: This task is no longer active; nothing was written to a disk.'
CheckTokenRun 'boot token, one no-task answer between others: keeps waiting' `
    "$askInfo; $tokenIn; $tokenIn; $tokenIn; $tokenIn; deploy checkedin=True; form service/taskerror.php $mac&type=error&script=fogwinpe&text=stopped in the deploy&$with&taskid=9; cmd.exe" `
    @('-CheckIn', 'none,wait,none,go') 'FAILED: stopped in the deploy'
$tokenOut = "form service/Post_Stage3.php $mac&type=down&engine=wim&winpever=1&$with&taskid=9"
CheckTokenRun 'boot token, task gone at the checkout: six answers stop it, with no report' ((@(
            $askInfo
            $tokenIn
            'deploy checkedin=True'
            "form service/progress.php $mac&status=rate@time@time@512.00 MiB@1.00 GiB@50.00&$with"
            "form service/taskerror.php $mac&type=warning&script=fogwinpe&text=a warning&$with&taskid=9"
        ) + @($tokenOut) * 6 + @('cmd.exe')) -join '; ') @('-Finish', '-CheckOut', "$six,done") ($ended + $diskGone)
CheckTokenRun 'boot token refused: the text of the server, with no report' `
    "$askInfo; cmd.exe" @('-TaskInfo', 'refuse') 'FAILED: The server refused this task: The refusal of the server.'
CheckTokenRun 'boot token, an answer with no type: a refusal, with no report' `
    "$askInfo; cmd.exe" @('-TaskInfo', 'notype') 'FAILED: The server refused this task: No type here.'
CheckTokenRun 'boot token, a capture: refused before the check-in' `
    "$askInfo; form service/taskerror.php $mac&type=error&script=fogwinpe&text=This computer can only deploy.&$with&taskid=9; cmd.exe" `
    @('-Type', 'up') 'FAILED: This computer can only deploy.'
$badTokens = [ordered]@{
    '63 characters' = $bootToken.Substring(1)
    '65 characters' = $bootToken + '0'
    'uppercase' = $bootToken.ToUpperInvariant()
    'a letter that is not hex' = $bootToken.Substring(1) + 'g'
    'a space inside' = $bootToken.Substring(0, 31) + ' ' + $bootToken.Substring(32)
    'a line end' = $bootToken + "`n"
    '100,000 characters' = 'a' * 100000
}
foreach ($k in $badTokens.Keys) {
    Check "bad boot token ($k): not a token" ($badTokens[$k] -cnotmatch $script:FogTokenPattern)
}
Check 'a boot token as BootToken issues it: a token' ($bootToken -cmatch $script:FogTokenPattern)
# The whole run for two of them. Only a match that sees the case refuses the first.
foreach ($k in 'uppercase', '65 characters') {
    CheckTokenRun "bad boot token ($k): stops before the first request" `
        'cmd.exe' @('-ShowStart') `
        'FAILED: fog.ini has a task token that the script cannot read; the disk was not changed.' $badTokens[$k]
}
# Without a boot token, the requests are those of a registered host. Each one
# has the MAC of fog.ini, and never the one of the network card (#4563).
$got = Invoke-Run @('-ShowFields', '-Finish')
$mac = 'mac=02:00:00:00:00:0a'
$want = @(
    "form status/hostgetkey.php $mac"
    "form service/hostinfo.php $mac&hosttoken=$('a' * 128)&taskinfo=1&report=1&content=1&contentup=1&engine=wim&winpever=1"
    "form service/Pre_Stage1.php $mac&type=down&engine=wim&winpever=1&taskid=9"
    'deploy checkedin=True'
    'json fos/v1/task/progress mac,fogreporttoken,bytes_done,bytes_total,rate_bps,elapsed_s,remaining_s,percent'
    "form service/taskerror.php $mac&type=warning&script=fogwinpe&text=a warning&fogreporttoken=r&taskid=9"
    "form service/Post_Stage3.php $mac&type=down&engine=wim&winpever=1&taskid=9"
    'wpeutil reboot'
) -join '; '
Check "no boot token: the requests of a registered host [$got]" ($want -ceq $got)
Check 'no boot token: the log names the host' $script:RunLog.Contains('Task: deploy of image i for host h')

& {
    function Get-CimInstance {
        [CmdletBinding()]
        param([string]$ClassName)
        if ($ClassName -eq 'Win32_ComputerSystemProduct') {
            [pscustomobject]@{
                UUID = 'e89fba3d-67fd-4a70-9959-0c577a9f9342'
                IdentifyingNumber = 'WR-VM-SERIAL'
            }
        }
    }
    $script:FogTaskHardware = $null
    $fields = [ordered]@{ mac = '02:00:00:00:00:0a' }
    Add-FogTaskHardware $fields
    Check 'hardware proof: include the available SMBIOS UUID and serial' (
        $fields.waiting_uuid -ceq 'e89fba3d-67fd-4a70-9959-0c577a9f9342' -and
        $fields.waiting_serial -ceq 'WR-VM-SERIAL'
    )
    $script:FogTaskHardware = $null
}

# ----- the task of the host that fog.ini names, and of no other (#4563)

$noHost = 'The FOG server did not say which host this task is for, so no task was started and the disk was not changed.'
$otherTask = 'The server did not confirm the task that this computer started with; the disk was not changed.'
# A local boot restarts to Windows by itself, so its text asks for nothing.
$byHand = ' Restart this computer from the network.'
foreach ($type in 'down', 'up') {
    $does = @{ down = 'deploy'; up = 'capture' }[$type]
    foreach ($owner in 'wim', 'partclone') {
        CheckRun "shared adapter, a $owner task waits for its owner ($type): the task of this host runs" `
            "post service/Pre_Stage1.php taskid=9; $does checkedin=True; report error; cmd.exe" @('-Type', $type, '-Owner', $owner)
    }
}
CheckRun 'the server answers for another task: no check-in, no report' 'cmd.exe' @('-ReplyTask', '8')
Check 'the server answers for another task: the screen says it' $script:RunShown.Contains("FAILED: $otherTask$byHand")
CheckRun 'the server names no task: no check-in, no report' 'cmd.exe' @('-ReplyTask', '')
foreach ($case in @(
        @('no host', 'cmd.exe', @('-NoHost')),
        @('no MAC', 'cmd.exe', @('-HostMac', '')),
        @('no task ID', 'cmd.exe', @('-HostTask', '')),
        @('two MACs', 'cmd.exe', @('-HostMac', '02:00:00:00:00:0a|02:00:00:00:00:01')),
        @('a task ID that is no number', 'cmd.exe', @('-HostTask', '9x')),
        @('another boot value and no host', 'cmd.exe', @('-NoHost', '-Boot', 'LOCAL')),
        @('a local boot with no task ID', 'wpeutil reboot', @('-HostTask', '', '-Boot', 'local')))) {
    CheckRun "fog.ini, $($case[0]): no request at all" $case[1] (@('-ShowStart', '-Owner', 'wim') + $case[2])
    Check "fog.ini, $($case[0]): the screen says it" $script:RunShown.Contains("FAILED: $noHost")
    Check "fog.ini, $($case[0]): the screen asks for a restart only when it must" `
        ($script:RunShown.Contains($byHand) -eq ('wpeutil reboot' -cne $case[1]))
}
CheckRun 'local boot with a host in fog.ini: the server answers for another task, no report, restart' 'wpeutil reboot' `
    @('-Boot', 'local', '-HostMac', '02:00:00:00:00:0a', '-ReplyTask', '8')
Check 'local boot, the server answers for another task: the screen says it, and asks for nothing' `
    ($script:RunShown.Contains("FAILED: $otherTask") -and -not $script:RunShown.Contains($byHand))
CheckRun 'local boot with a host in fog.ini: its task runs' `
    'post service/Pre_Stage1.php taskid=9; deploy checkedin=True; report error; cmd.exe' `
    @('-Boot', 'local', '-HostMac', '02:00:00:00:00:0a', '-Owner', 'wim')

# A report names the task that this WinPE started with, so the server does not
# take it for a newer task of the same host.
$refused = 'script=fogwinpe&text=The server refused this task: The refusal of the server.'
foreach ($case in @(
        @('refused before the server names the task: the one of fog.ini', "mac=02:00:00:00:00:0a&type=error&$refused&taskid=9", @('-TaskInfo', 'refuse')),
        @('refused, a local boot that no one gave a task: no task ID', "mac=02:00:00:00:00:01&type=warning&$refused", @('-Boot', 'local', '-TaskInfo', 'refuse')),
        @('failed after the check-in: the task of the server', 'mac=02:00:00:00:00:0a&type=error&script=fogwinpe&text=stopped in the deploy&fogreporttoken=r&taskid=9', @()),
        @('failed after the check-in, a local boot: the task of the server', 'mac=02:00:00:00:00:01&type=error&script=fogwinpe&text=stopped in the deploy&fogreporttoken=r&taskid=7', @('-Boot', 'local', '-ReplyTask', '7')))) {
    $got = Invoke-Run (@('-ShowFields') + $case[2])
    $sent = @($got -split '; ' -clike 'form service/taskerror.php *') -join '; '
    Check "report, $($case[0]) [$sent]" ("form service/taskerror.php $($case[1])" -ceq $sent)
}

# ----- the real Invoke-FogDeploy up to diskpart, with a target disk menu (#3575)

$menuRunner = Join-Path $PSScriptRoot 'fogwinpe.DiskMenu.ps1'
foreach ($case in @(
        @('second', 'the second disk is chosen: diskpart names that disk only', 'ask 300; diskpart select disk 1, clean; disks named: 1'),
        @('cancel', 'cancel: no diskpart', "ask 300; stop $canceled"),
        @('timeout', 'timeout: no diskpart', "ask 300; stop $noTime"),
        @('wrong3', 'three wrong answers: no diskpart', "ask 300; ask 300; ask 300; stop $three"),
        @('usb-no', 'a USB disk that is not confirmed: no diskpart', "ask 300; ask 300; stop $notYes"),
        @('noconsole', 'the real Read-FogLine with no console: no diskpart', "stop $noKeys"),
        @('swap', 'the disk changed after the choice: no diskpart', 'ask 300; stop Disk 1 changed after it was chosen; the disk was not changed.'),
        @('none', 'no diskselect: nobody is asked, the first disk as before', 'diskpart select disk 0, clean; disks named: 1'),
        @('capture', 'a capture never asks', 'stop Found 0 Windows volumes on disk 0; a capture needs exactly one.')
    )) {
    $got = Invoke-Run @('-Run', $case[0]) $menuRunner
    Check "deploy menu, $($case[1]) [$got]" ($case[2] -ceq $got)
}

# ----- the real Add-FogRecovery and Invoke-FogDeploy (#3578)

$recoveryRunner = Join-Path $PSScriptRoot 'fogwinpe.Recovery.ps1'
function CheckRecovery {
    param([string]$Label, [string[]]$Want, [string[]]$Arguments = @())
    $got = Invoke-Run $Arguments $recoveryRunner
    Check "recovery, $Label [$got]" (($Want -join '; ') -ceq $got)
}
$size = 'size W:\Windows\System32\Recovery\winre.wim'
$letterR = 'letter R'
$finish = 'diskpart select volume=T, delete volume, select volume=W, extend, exit'
$create = 'diskpart select volume=T, delete volume, select volume=W, extend size=4974, select disk {0}, create partition primary, format quick fs=ntfs label="Recovery", assign letter=R, exit'
$make = $create -f 2
# \Recovery is for Administrators and SYSTEM only, before the file goes in (#3749).
$acl = @('folder R:\Recovery', 'icacls.exe R:\Recovery /inheritance:r /grant:r *S-1-5-32-544:(OI)(CI)F *S-1-5-18:(OI)(CI)F')
$copy = $acl + @('folder R:\Recovery\WindowsRE',
    'copy W:\Windows\System32\Recovery\winre.wim to R:\Recovery\WindowsRE\winre.wim', 'size R:\Recovery\WindowsRE\winre.wim')
$set = 'W:\Windows\System32\reagentc.exe /setreimage /path R:\Recovery\WindowsRE /target W:\Windows'
$info = 'W:\Windows\System32\reagentc.exe /info /target W:\Windows'
$entry = 'bcdedit.exe /store S:\EFI\Microsoft\Boot\BCD /enum {default} /v'
$entryBios = 'bcdedit.exe /store S:\Boot\BCD /enum {default} /v'
$enable = 'W:\Windows\System32\reagentc.exe /enable /osguid {11111111-2222-3333-4444-55555555aaaa}'
$notOn = 'warning The recovery partition was made, but Windows RE was not enabled (exit {0}). Run reagentc /enable as administrator in Windows.'
$markUefi = 'diskpart select volume=R, set id=de94bba4-06d1-4d40-a16a-bfd50179d6ac, gpt attributes=0x8000000000000001, remove, exit'
$markBios = 'diskpart select volume=R, set id=27, remove, exit'
$undoT = 'diskpart select volume=T, delete volume, exit'
$undoR = 'diskpart select volume=R, delete partition override, exit'
$undoW = 'diskpart select volume=W, extend, exit'
$none = 'warning No recovery partition was made: '
$is = ' Windows is installed.'
$lost = ' Some disk space was not given back to Windows.'
$unsure = 'warning The recovery partition was made, but FOG could not confirm that Windows uses it. Run reagentc /info in Windows.'

CheckRecovery 'UEFI: every step in order, no warning' (@($size, $letterR, $make) + $copy + @($set, $info, $entry, $enable, $markUefi, 'end'))
CheckRecovery 'BIOS: every step in order, no warning' (@($size, $letterR, $make) + $copy + @($set, $info, $entryBios, $enable, $markBios, 'end')) @('-Firmware', 'BIOS')
CheckRecovery 'the folder is only in ReAgent.xml: no warning' (@($size, $letterR, $make) + $copy + @($set, $info, $entry, $enable, $markUefi, 'end')) @('-Fail', 'xml')

# Each step fails once with a result, and once with an exception. An
# exception has no exit code, so its warning says -1.
foreach ($throw in $false, $true) {
    $how = 'fails'
    $more = @()
    if ($throw) { $how = 'throws'; $more = @('-Throw') }
    $code = { param($n) if ($throw) { -1 } else { $n } }
    CheckRecovery "step 1 ${how}: the plain finish" @(
        $size, $finish, "${none}the image has no winre.wim in \Windows\System32\Recovery.$is", 'end') (@('-Fail', 'size') + $more)
    CheckRecovery "step 2 ${how}: the plain finish" @(
        $size, $letterR, $finish, "${none}drive letter R: is in use in WinPE.$is", 'end') (@('-Fail', 'letter') + $more)
    # R can be another volume here, so no script may select it.
    CheckRecovery "step 4 ${how}: the undo does not select volume R" @(
        $size, $letterR, $make, $undoT, $undoW, "${none}diskpart failed (exit $(& $code 5)).$is", 'end') (@('-Fail', 'create') + $more)
    CheckRecovery "step 5 ${how}: the undo" (@($size, $letterR, $make) + $copy + @(
            $undoT, $undoR, $undoW, "${none}winre.wim could not be copied.$is", 'end')) (@('-Fail', 'copy') + $more)
    CheckRecovery "step 6 ${how}: the undo" (@($size, $letterR, $make) + $copy + @(
            $set, $undoT, $undoR, $undoW, "${none}reagentc failed (exit $(& $code 2)).$is", 'end')) (@('-Fail', 'setreimage') + $more)
    CheckRecovery "step 7 ${how}: the partition stays and is marked" (@($size, $letterR, $make) + $copy + @(
            $set, $info, $unsure, $entry, $enable, $markUefi, 'end')) (@('-Fail', 'info') + $more)
    CheckRecovery "the permissions of \Recovery ${how}: no copy, the undo" (@($size, $letterR, $make) + $acl + @(
            $undoT, $undoR, $undoW, "${none}winre.wim could not be copied.$is", 'end')) (@('-Fail', 'acl') + $more)
    CheckRecovery "the loader entry ${how}: the partition stays, a warning" (@($size, $letterR, $make) + $copy + @(
            $set, $info, $entry, ($notOn -f -1), $markUefi, 'end')) (@('-Fail', 'noguid') + $more)
    CheckRecovery "reagentc /enable ${how}: the partition stays, a warning" (@($size, $letterR, $make) + $copy + @(
            $set, $info, $entry, $enable, ($notOn -f (& $code 4)), $markUefi, 'end')) (@('-Fail', 'enable') + $more)
    CheckRecovery "step 8 ${how}: the partition stays" (@($size, $letterR, $make) + $copy + @(
            $set, $info, $entry, $enable, $markUefi, "warning The recovery partition was made, but it could not be hidden (diskpart exit $(& $code 6)).", 'end')) (@('-Fail', 'mark') + $more)
}
CheckRecovery 'step 7: no text names the folder' (@($size, $letterR, $make) + $copy + @($set, $info, $unsure, $entry, $enable, $markUefi, 'end')) @('-Fail', 'path')
# 1778 MiB + 270 MiB is the 2048 MiB of the staging partition, so nothing is left for Windows.
$tooLarge = "${none}winre.wim is too large for the reserved space.$is"
CheckRecovery 'step 3 (edge): a recovery size equal to the staging size, the plain finish' @(
    $size, $letterR, $finish, $tooLarge, 'end') @('-Bytes', "$(1778 * 1048576)", '-StagingMiB', '2048')
CheckRecovery 'step 3 (edge): 1 MiB less is made' (@($size, $letterR,
        'diskpart select volume=T, delete volume, select volume=W, extend size=1, select disk 2, create partition primary, format quick fs=ntfs label="Recovery", assign letter=R, exit') +
    $copy + @($set, $info, $entry, $enable, $markUefi, 'end')) @('-Bytes', "$(1777 * 1048576)", '-StagingMiB', '2048')
foreach ($case in @(
        @('create', @($undoT, $undoW), 'diskpart failed (exit 5).', @()),
        @('copy', ($copy + @($undoT, $undoR, $undoW)), 'winre.wim could not be copied.', @()),
        @('setreimage', ($copy + @($set, $undoT, $undoR, $undoW)), 'reagentc failed (exit 2).', @())
    )) {
    CheckRecovery "$($case[0]) and the last undo script fail: the warning says so" (@($size, $letterR, $make) + $case[1] + @(
            "$none$($case[2])$is$lost", 'end')) @('-Fail', $case[0], '-UndoFails')
}
# Only the plain finish can stop the task, with the text it has without the option.
CheckRecovery 'the plain finish fails: the task stops, as with the option off' @(
    $size, $finish, 'stop diskpart failed to remove the staging partition (exit 7): one / two') @('-Fail', 'size', '-FinishFails')

$layout = @{
    UEFI = 'diskpart select disk 0, clean, convert gpt, create partition efi size=260, format quick fs=fat32 label="System", assign letter=S, create partition msr size=16, create partition primary, shrink minimum=6144, format quick fs=ntfs label="Windows", assign letter=W, create partition primary, format quick fs=ntfs label="FOG staging", assign letter=T, exit'
    BIOS = 'diskpart select disk 0, clean, convert mbr, create partition primary size=100, format quick fs=ntfs label="System", assign letter=S, active, create partition primary, shrink minimum=6144, format quick fs=ntfs label="Windows", assign letter=W, create partition primary, format quick fs=ntfs label="FOG staging", assign letter=T, exit'
}
$load = 'reg.exe load HKLM\FOGSRC {0}:\Windows\System32\config\SYSTEM'
$unload = 'reg.exe unload HKLM\FOGSRC'
$off = 'set FOGSRC\ControlSet00{0}\Control\Session Manager\Power HiberbootEnabled=0'
$starts = @{}
foreach ($firmware in 'UEFI', 'BIOS') {
    $start = @('manifest', 'save X:\fog-image.json', 'first byte image.wim', $layout[$firmware], 'save T:\image.wim',
        'dism /Apply-Image /ImageFile:T:\image.wim /Index:1 /ApplyDir:W:\', "bcdboot.exe W:\Windows /s S: /f $firmware")
    foreach ($value in 'missing', '0', 'yes') {
        CheckRecovery "deploy $firmware, wimrecovery ${value}: the commands of a deploy without the option" ($start + @($finish, 'end')) @('-Deploy', $value, '-Firmware', $firmware)
    }
    $last = if ('UEFI' -eq $firmware) { @($entry, $enable, $markUefi) } else { @($entryBios, $enable, $markBios) }
    CheckRecovery "deploy $firmware, wimrecovery 1: the recovery steps after bcdboot" (
        $start + @($size, $letterR, ($create -f 0)) + $copy + @($set, $info) + $last + @('end')) @('-Deploy', '1', '-Firmware', $firmware)
    $starts[$firmware] = $start
    # Fast Startup (#3790) is the last step of either finish.
    CheckRecovery "deploy $firmware, wimfaststartupoff 1: Fast Startup is turned off after the plain finish" (
        $start + @($finish, ($load -f 'W'), ($off -f 1), $unload, 'end')) @('-Deploy', '0', '-FastStartup', '1', '-Firmware', $firmware)
    CheckRecovery "deploy $firmware, both options: Fast Startup is turned off after the recovery steps" (
        $start + @($size, $letterR, ($create -f 0)) + $copy + @($set, $info) + $last + @(($load -f 'W'), ($off -f 1), $unload, 'end')) @(
        '-Deploy', '1', '-FastStartup', '1', '-Firmware', $firmware)
}

# ----- the Fast Startup option of a deploy (#3790)

function CheckFastStartup {
    param([string]$Label, [string[]]$Want, [string[]]$Arguments)
    CheckRecovery "Fast Startup, $Label" ($starts['UEFI'] + @($finish) + $Want + @('end')) (@('-Deploy', '0') + $Arguments)
}
foreach ($value in 'missing', '0', 'yes', '01') {
    CheckFastStartup "wimfaststartupoff ${value}: the registry is not opened" @() @('-FastStartup', $value)
}
CheckFastStartup 'the current control set is 2: that one is changed' @(($load -f 'W'), ($off -f 2), $unload) @('-FastStartup', '1', '-ControlSet', '2')
CheckFastStartup 'it is off already: the same steps' @(($load -f 'W'), ($off -f 1), $unload) @('-FastStartup', '1', '-Hiberboot', '0')
CheckFastStartup 'no Power key: it is made' @(($load -f 'W'), "$($off -f 1), a new key", $unload) @('-FastStartup', '1', '-Hiberboot', 'nokey')
$notOff = 'warning Fast Startup was not turned off in the deployed Windows: {0}'
CheckFastStartup 'the hive does not load: nothing to unload, a warning, and the deploy goes on' @(
    ($load -f 'W'), ($notOff -f 'reg load failed (exit 1): ERROR: Access is denied.')) @('-FastStartup', '1', '-Fail', 'load')
CheckFastStartup 'Select has no Current: the hive is unloaded, a warning, and the deploy goes on' @(
    ($load -f 'W'), $unload, ($notOff -f 'stub: no value Current')) @('-FastStartup', '1', '-Fail', 'select')
CheckFastStartup 'Current is 0: the hive is unloaded, a warning, and the deploy goes on' @(
    ($load -f 'W'), $unload, ($notOff -f 'the registry names no current control set')) @('-FastStartup', '1', '-ControlSet', '0')
CheckFastStartup 'the write fails: the hive is unloaded, a warning, and the deploy goes on' @(
    ($load -f 'W'), $unload, ($notOff -f 'stub: the write failed')) @('-FastStartup', '1', '-Fail', 'write')
CheckFastStartup 'the hive does not unload: a warning, and the deploy goes on' @(
    ($load -f 'W'), ($off -f 1), $unload, ($notOff -f 'reg unload failed (exit 1): ERROR: Access is denied.')) @('-FastStartup', '1', '-Fail', 'unload')
Check 'Fast Startup: the write uses the call that makes a missing key, with a DWORD' (
    (Get-Command Set-FogRegistryDword).Definition -like '*`[Microsoft.Win32.Registry`]::SetValue("HKEY_LOCAL_MACHINE\$Key", $Name, $Value, `[Microsoft.Win32.RegistryValueKind`]::DWord)*')

# ----- the real Invoke-FogCapture: winre.wim from the recovery partition (#3676)

$captureRunner = Join-Path $PSScriptRoot 'fogwinpe.Capture.ps1'
function CheckCapture {
    param([string]$Label, [string[]]$Want, [string[]]$Arguments = @())
    $got = Invoke-Run $Arguments $captureRunner
    Check "capture, $Label [$got]" (($Want -join '; ') -ceq $got)
}
# The capture removes what is its own before it starts and when it ends.
$clean = 'remove C:\fog-capture, C:\fog-scratch, C:\Windows\System32\Recovery\winre.wim.fog'
$taking = 'log Taking winre.wim from the recovery partition (partition {0}).'
$with = 'dism /Capture-Image of 11000, no ReAgent.xml, winre.wim: 1000 bytes of the source'
$without = 'dism /Capture-Image of 10000, winre.wim: none'
$gone = 'after: winre.wim: none, ReAgent.xml: True'
$noWinre = 'warning This Windows volume has no winre.wim, so a deploy of this image makes no recovery partition.'
$taken = @($clean, ($taking -f 4), $with, 'json 11000 used', $clean, 'end', $gone)
$asBefore = @($without, 'json 10000 used', $clean, 'end', $gone)
CheckCapture 'one recovery partition: its winre.wim is captured, and the copy is removed' $taken
CheckCapture 'one recovery partition on an MBR disk' $taken @('-Parts', 'mbr')
CheckCapture 'a winre.wim on the Windows volume: it is used, and it stays' @(
    $clean, 'dism /Capture-Image of 10000, winre.wim: 700 bytes', 'json 10000 used', $clean, 'end', 'after: winre.wim: 700 bytes, ReAgent.xml: True') @('-Windows', '700')
foreach ($value in 'missing', '0', 'yes') {
    CheckCapture "wimrecovery ${value}: nothing is taken, no warning" (@($clean) + $asBefore) @('-Recovery', $value)
}
CheckCapture 'no recovery partition: the warning' (@($noWinre, $clean) + $asBefore) @('-Parts', '')
$log = 'log   No winre.wim from recovery partition {0}: {1}'
$locked = 'CreateFile: This drive is locked by BitLocker Drive Encryption.'
foreach ($case in @(@('locked', $locked), @('nopath', 'it has no volume path'), @('empty', 'winre.wim is empty'))) {
    CheckCapture "a recovery partition that is $($case[0]) does not count: the warning" (@(($log -f 4, $case[1]), $noWinre, $clean) + $asBefore) @('-Parts', $case[0])
}
$got = Invoke-Run @('-Parts', 'nofile') $captureRunner
Check "capture, a recovery partition with no winre.wim does not count: the warning [$got]" (
    $got -clike 'log   No winre.wim from recovery partition 4: *' -and $got.EndsWith((@('', $noWinre, $clean) + $asBefore) -join '; '))
CheckCapture 'a locked one and a good one: the good one counts' (
    @(($log -f 4, $locked), $clean, ($taking -f 5)) + $taken[2..6]) @('-Parts', 'locked,gpt')
CheckCapture 'two: the warning says so, and nothing is taken' (
    @("$noWinre 2 recovery partitions of the disk have one, and FOG cannot tell which one is right.", $clean) + $asBefore) @('-Parts', 'gpt,gpt')
# 70 % of 11000 is 7700, and the copy itself needs 1000: 8700.
CheckCapture 'space (edge): exactly enough for the copy' $taken @('-Free', '8700')
CheckCapture 'space: one byte less captures without the copy, with a warning' (@($clean,
        'warning The Windows volume has no room for a copy of winre.wim (1000 bytes) from the recovery partition, so a deploy of this image makes no recovery partition.') +
    $asBefore) @('-Free', '8699')
CheckCapture 'space: too little for the capture itself still stops' @(
    $clean, 'stop The Windows volume has 0.0 GiB free, and the capture needs 0.1 GiB (70 % of the 0.0 GiB used) for a temporary copy. Free some space in Windows and capture again, or use an image with the Partclone engine, which needs no local copy.', $gone) @('-Free', '6999')
$failed = 'warning winre.wim could not be copied from the recovery partition ({0}), so a deploy of this image makes no recovery partition.'
CheckCapture 'the copy has another size: a warning, no copy stays, and the capture goes on' (
    @($clean, ($taking -f 4), ($failed -f 'the copy has 999 of 1000 bytes')) + $asBefore) @('-Fail', 'short')
CheckCapture 'the source does not open for the copy: a warning, and the capture goes on' (
    @($clean, ($taking -f 4), ($failed -f $locked)) + $asBefore) @('-Parts', 'gone')
$got = Invoke-Run @('-Fail', 'move') $captureRunner
Check "capture, a file that is not the copy of this capture is not replaced and not removed [$got]" (
    $got -clike "*; $($failed -f '*'); dism /Capture-Image of 10000, winre.wim: 1 bytes; *; after: winre.wim: 1 bytes, ReAgent.xml: True")
CheckCapture 'dism fails and the task stops: the copy is removed' @($clean, ($taking -f 4), $with, 'stop dism failed', $clean, $gone) @('-Fail', 'dism')
CheckCapture 'the upload throws: the copy is removed' @($clean, ($taking -f 4), $with, $clean, 'threw the upload failed', $gone) @('-Fail', 'upload')

# ----- the messages of dir in the check for cloud-only files (#4083)

$looking = 'log Source: disk 0 disk0, Windows on C:; log Looking for files that are only in the cloud on C:.'
$dir = 'cmd.exe /c dir /s /b /a:o C:\'
function CheckCaptureDir {
    param([string]$Label, [string]$Lines, [string[]]$Logged)
    $got = Invoke-Run @('-Recovery', '0', '-Dir', $Lines) $captureRunner
    $want = (@($looking, $dir) + @($Logged | ForEach-Object { "log   dir: $_" }) + @($clean)) -join '; '
    Check "capture, dir prints ${Label} [$got]" ($got.StartsWith($want, [StringComparison]::Ordinal) -and $got.Contains("; $without; ") -and $got.EndsWith("; end; $gone"))
}
CheckCaptureDir 'an error: the log has it, and the capture goes on' 'Access is denied.' @('Access is denied.')
CheckCaptureDir 'that nothing matches: the log does not have it' 'File Not Found' @()
CheckCaptureDir 'blank lines and an error: the log has the error only' '|  |Access is denied.|File Not Found' @('Access is denied.')
CheckCaptureDir '25 errors: the log has 20' ((1..25 | ForEach-Object { "error $_" }) -join '|') @(1..20 | ForEach-Object { "error $_" })
$got = Invoke-Run @('-Recovery', '0', '-Dir', 'Access is denied.|C:\a.docx') $captureRunner
Check "capture, dir prints an error and a file: the log has the error, and the file still stops [$got]" (
    $got.StartsWith("$looking; $dir; log   dir: Access is denied.; stop 1 files on the Windows volume are only in the cloud ", [StringComparison]::Ordinal))

# ----- the Fast Startup warning of a capture (#3790)

function CheckCaptureWarning {
    param([string]$Label, [string[]]$Want, [string[]]$Arguments)
    CheckCapture "Fast Startup, $Label" ($Want + @($clean) + $asBefore) (@('-Recovery', '0', '-ShowHive') + $Arguments)
}
$loadC = $load -f 'C'
$carried = 'log Warning: Fast Startup (HiberbootEnabled) is on in this Windows; the deployed copies carry it.'
$checkFailed = 'log   The Fast Startup check failed: {0}'
foreach ($value in 'missing', '0', 'yes') {
    CheckCaptureWarning "on in Windows, wimfaststartupoff ${value}: the warning, and the hive is unloaded" @($loadC, $carried, $unload) @(
        '-FastStartup', $value, '-Hiberboot', '1')
}
CheckCaptureWarning 'on in Windows, wimfaststartupoff 1: no warning, and the source is not opened' @() @('-FastStartup', '1', '-Hiberboot', '1')
foreach ($value in '0', 'nokey') {
    CheckCaptureWarning "HiberbootEnabled ${value}: no warning" @($loadC, $unload) @('-Hiberboot', $value)
}
CheckCaptureWarning 'the current control set is 2: that one is read' @($loadC, $carried, $unload) @('-ControlSet', '2', '-Hiberboot', '1')
CheckCaptureWarning 'the hive does not load: the log says so, and the capture goes on' @(
    $loadC, ($checkFailed -f 'reg load failed (exit 1): ERROR: Access is denied.')) @('-Fail', 'load', '-Hiberboot', '1')
CheckCaptureWarning 'Select has no Current: the hive is unloaded, and the capture goes on' @(
    $loadC, $unload, ($checkFailed -f 'stub: no value Current')) @('-Fail', 'select', '-Hiberboot', '1')
$stuck = 'reg unload failed (exit 1): ERROR: Access is denied.'
CheckCaptureWarning 'the hive does not unload: the warning stays, the log says so, and the capture goes on' @(
    $loadC, $carried, $unload, "log   $stuck", ($checkFailed -f $stuck)) @('-Fail', 'unload', '-Hiberboot', '1')

# The header, read by the real Get-FogAnswer from a real response.
foreach ($value in 'none', '') {
    $listener = New-Object Net.Sockets.TcpListener([Net.IPAddress]::Loopback, 0)
    $listener.Start()
    $header = ''
    if ('' -ne $value) { $header = "X-FOG-Task: $value`r`n" }
    $reply = "HTTP/1.1 200 OK`r`n${header}Content-Length: 2`r`nConnection: close`r`n`r`nno"
    $server = Start-ThreadJob -ArgumentList $listener, $reply -ScriptBlock {
        param($listener, $reply)
        $client = $listener.AcceptTcpClient()
        $stream = $client.GetStream()
        $null = $stream.Read((New-Object byte[] 4096), 0, 4096)
        $bytes = [Text.Encoding]::ASCII.GetBytes($reply)
        $stream.Write($bytes, 0, $bytes.Length)
        $client.Close()
    }
    $request = [Net.WebRequest]::Create("http://127.0.0.1:$($listener.LocalEndpoint.Port)/")
    $request.Timeout = 10000
    $answer = Get-FogAnswer $request
    $null = Wait-Job $server -Timeout 10
    Remove-Job $server -Force
    $listener.Stop()
    Check "Get-FogAnswer: X-FOG-Task '$value'" ('no' -ceq $answer.Body -and $value -ceq $answer.Task)
}

# ----- one byte of image.wim before the disk is cleared (#3574)

# From here on, the script's own functions are replaced. Keep this part last.
function Stop-FogTask { param([string]$Message) throw "STOP $Message" }
$script:Logged = ''
function Write-FogLog { param([string]$Message) $script:Logged += $Message }
function Start-Sleep { param([int]$Seconds) }
function New-FogRequest {
    param([string]$Url, [string]$Method, [string]$Pin, [int]$TimeoutSec)
    $script:AskedUrl = $Url
    $request = [Net.WebRequest]::Create($script:FakeNode)
    $request.Timeout = 10000
    return $request
}
$script:FogInfo = @{ fogcontenturl = 'https://node/content.php'; imgid = '14'; fogcontentpin = 'p'; fogcontenttoken = 'tok' }
# The manifest says 6000000000 bytes, unless the case has a Size.
$range = "206 Partial Content`r`nContent-Length: 1`r`nContent-Range: "
$otherSize = 'STOP image.wim on the storage node has {0} bytes, and the manifest says 6000000000. The disk was not changed.'
$cases = @(
    @{ Name = 'a 206 with the size of the manifest passes, over 4 GB'; Reply = "${range}bytes 0-0/6000000000`r`n`r`nM"; Want = ''; Asks = 1 }
    @{ Name = 'a 206 with another size stops at once'; Reply = "${range}bytes 0-0/6000000001`r`n`r`nM"; Want = ($otherSize -f 6000000001); Asks = 1 }
    # 6000000000 less 2^32: the same number in 32 bits.
    @{ Name = 'a 206 with a size that is equal in 32 bits stops'; Reply = "${range}bytes 0-0/1705032704`r`n`r`nM"; Want = ($otherSize -f 1705032704); Asks = 1 }
    @{ Name = 'a 200 with another size stops at once'; Reply = "200 OK`r`nContent-Length: 99999999`r`n`r`nM"; Want = ($otherSize -f 99999999); Asks = 1 }
    @{ Name = 'a 206 with no total passes'; Reply = "${range}bytes 0-0/*`r`n`r`nM"; Want = ''; Asks = 1; Unknown = $true }
    @{ Name = 'a 206 with a Content-Range that is no range passes'; Reply = "${range}x`r`n`r`nM"; Want = ''; Asks = 1; Unknown = $true }
    @{ Name = 'a 200 with no Content-Length passes'; Reply = "200 OK`r`nConnection: close`r`n`r`nM"; Want = ''; Asks = 1; Unknown = $true }
    @{ Name = 'a 206 with no Content-Range passes'; Reply = "206 Partial Content`r`nContent-Length: 1`r`n`r`nM"; Want = ''; Asks = 1; Unknown = $true }
    @{ Name = 'a 200 passes, and the rest is not read'; Reply = "200 OK`r`nContent-Length: 99999999`r`n`r`nM"; Want = ''; Asks = 1; Size = 99999999 }
    @{ Name = 'a 403 stops at once'; Reply = "403 Forbidden`r`nContent-Length: 0`r`n`r`n"; Want = 'STOP The storage node cannot send image.wim (HTTP 403). The disk was not changed.'; Asks = 1 }
    @{ Name = 'a 500 stops at once'; Reply = "500 Error`r`nContent-Length: 0`r`n`r`n"; Want = 'STOP The storage node cannot send image.wim (HTTP 500). The disk was not changed.'; Asks = 1 }
    @{ Name = 'an empty 200 is tried 3 times'; Reply = "200 OK`r`nContent-Length: 0`r`n`r`n"; Want = 'STOP Could not read image.wim from the storage node. The disk was not changed.'; Asks = 3 }
    @{ Name = 'a dropped connection is tried 3 times'; Reply = ''; Want = 'STOP Could not read image.wim from the storage node. The disk was not changed.'; Asks = 3 }
)
foreach ($case in $cases) {
    $listener = New-Object Net.Sockets.TcpListener([Net.IPAddress]::Loopback, 0)
    $listener.Start()
    $script:FakeNode = "http://127.0.0.1:$($listener.LocalEndpoint.Port)/"
    $server = Start-ThreadJob -ArgumentList $listener, $case.Reply, $case.Asks -ScriptBlock {
        param($listener, $reply, $asks)
        for ($i = 0; $i -lt $asks; $i++) {
            $client = $listener.AcceptTcpClient()
            $stream = $client.GetStream()
            $buffer = New-Object byte[] 4096
            [Text.Encoding]::ASCII.GetString($buffer, 0, $stream.Read($buffer, 0, 4096))
            if ('' -ne $reply) {
                $bytes = [Text.Encoding]::ASCII.GetBytes("HTTP/1.1 $reply")
                $stream.Write($bytes, 0, $bytes.Length)
            }
            $client.Close()
        }
    }
    $got = ''
    $script:Logged = ''
    $size = if ($case.ContainsKey('Size')) { $case.Size } else { 6000000000 }
    try { Assert-FogContentFile 'image.wim' $size } catch { $got = $_.Exception.Message }
    $null = Wait-Job $server -Timeout 10
    $asked = @(Receive-Job $server)
    Remove-Job $server -Force
    $listener.Stop()
    Check "first byte: $($case.Name) ($got)" ($case.Want -ceq $got -and $case.Asks -eq $asked.Count)
    Check "first byte: $($case.Name): the log says it when the size is not known" ($case.ContainsKey('Unknown') -eq ($script:Logged -like '*did not say the size of image.wim*'))
    Check 'first byte: it asks for byte 0 only, with the token' ($asked[0] -match '(?m)^Range: bytes=0-0' -and $asked[0] -match '(?m)^Authorization: Bearer tok')
}
Check 'first byte: the URL is the one of the download' ('https://node/content.php?op=file&imageid=14&path=image.wim' -ceq $script:AskedUrl)

# ----- a warning, and the diskpart calls, with only the outside replaced (#3578)

$script:FogMacs = '02:00:00:00:00:01'
$script:Posted = @()
$script:Answer = { return @{ Status = 200; Body = ''; Task = '' } }
function Invoke-FogForm {
    param([string]$Path, [System.Collections.IDictionary]$Fields)
    $script:Posted += "$Path $(ConvertTo-FogForm $Fields)"
    return (& $script:Answer)
}
$script:Logged = ''
Send-FogWarning 'a & b'
Check "warning: it posts type=warning to taskerror.php ($($script:Posted -join ' | '))" (
    'service/taskerror.php mac=02%3A00%3A00%3A00%3A00%3A01&type=warning&script=fogwinpe&text=a%20%26%20b' -ceq ($script:Posted -join ' | ') -and
    'Warning: a & b' -ceq $script:Logged)
foreach ($case in @(@('an exception', { throw 'no network' }, '*no network*'), @('an HTTP 500', { return @{ Status = 500; Body = ''; Task = '' } }, '*HTTP 500*'))) {
    $script:Answer = $case[1]
    $script:Logged = ''
    $threw = $false
    try { Send-FogWarning 'x' } catch { $threw = $true }
    Check "warning (fails open): $($case[0]) is logged and does not stop the task" (-not $threw -and $script:Logged -like $case[2])
}
$threw = $false
$global:LASTEXITCODE = 0
try { [void](Invoke-FogNative 'fogwinpe-no-such-program.exe' @('/x')) } catch { $threw = $true }
Check 'native: a program that cannot start throws, so its step fails' $threw

$work = Join-Path ([IO.Path]::GetTempPath()) ([Guid]::NewGuid().ToString('N'))
[void][IO.Directory]::CreateDirectory($work)
$before = [Environment]::CurrentDirectory
[Environment]::CurrentDirectory = $work
$logBefore = $script:FogLog
$script:FogLog = Join-Path $work 'log.txt'
${function:diskpart.exe} = {
    $script:DiskpartGot = "$($args -join ' ') $([IO.File]::ReadAllText($args[1]))"
    $global:LASTEXITCODE = $script:DiskpartExit
    1..7 | ForEach-Object { "line $_" }
}
foreach ($exit in 0, 9) {
    $script:DiskpartExit = $exit
    $run = Invoke-FogDiskpartRun "a`r`n"
    Check "diskpart run: exit $exit and the output come back, the script and the log are written" (
        $exit -eq $run.Exit -and 'line 1,line 7' -ceq "$($run.Out[0]),$($run.Out[6])" -and "/s X:\fog-diskpart.txt a`r`n" -ceq $script:DiskpartGot -and
        7 -eq @(Get-Content -LiteralPath $script:FogLog | Where-Object { $_ -like '  diskpart: line *' }).Count)
    Remove-Item -LiteralPath $script:FogLog
    $got = ''
    try { Invoke-FogDiskpart "a`r`n" 'do it' } catch { $got = $_.Exception.Message }
    $want = if (0 -eq $exit) { '' } else { 'STOP diskpart failed to do it (exit 9): line 3 / line 4 / line 5 / line 6 / line 7' }
    Check "diskpart: exit $exit gives '$want'" ($want -ceq $got)
    Remove-Item -LiteralPath $script:FogLog
}
Remove-Item -LiteralPath Function:diskpart.exe
$script:FogLog = $logBefore
[Environment]::CurrentDirectory = $before
Remove-Item -LiteralPath $work -Recurse -Force

# ----- the read of hiberfil.sys: a normal open, then the backup open

# -langversion:5 and warnings as errors: the csc.exe of .NET Framework reads
# C# 5, and Add-Type of PowerShell 5.1 stops on a warning.
$got = 'there is no C# text'
if ($script:FogBackupSource) {
    try {
        Add-Type -TypeDefinition $script:FogBackupSource -CompilerOptions '-langversion:5', '-warnaserror+'
        $got = if ('FogBackupFile' -as [type]) { '' } else { 'the type is missing' }
    } catch {
        $got = $_.Exception.Message
    }
}
Check "backup open: the C# text compiles as C# 5 with no warning [$got]" ('' -ceq $got)

$work = Join-Path ([IO.Path]::GetTempPath()) ([Guid]::NewGuid().ToString('N'))
[void][IO.Directory]::CreateDirectory($work)
$closed = Join-Path $work 'closed'
$script:BackupFile = Join-Path $work 'head'
$script:BackupAsked = @()
$script:BackupError = ''
function Open-FogBackupFile {
    param([string]$Path)
    $script:BackupAsked += $Path
    if ('' -ne $script:BackupError) { throw [IO.IOException]$script:BackupError }
    return [IO.File]::OpenRead($script:BackupFile)
}
# $closed does not exist, so the normal open of it fails.
[IO.File]::WriteAllBytes($script:BackupFile, (Bytes 'RSTRxxxx'))
$direct = Read-FogFileHead $script:BackupFile 4
$askedDirect = $script:BackupAsked.Count
$head = Read-FogFileHead $closed 4
Check 'backup open: only a normal open that fails calls it, and its bytes come back' (
    0 -eq $askedDirect -and 'RSTR' -ceq [Text.Encoding]::ASCII.GetString($direct) -and
    $closed -ceq ($script:BackupAsked -join '|') -and $null -ne $head -and 'RSTR' -ceq [Text.Encoding]::ASCII.GetString($head))
foreach ($case in @{ Bytes = 'hibrxxxx'; Want = '*Fast Startup*' }, @{ Bytes = "`0`0`0`0`0`0`0`0"; Want = '' }) {
    [IO.File]::WriteAllBytes($script:BackupFile, (Bytes $case.Bytes))
    $head = Read-FogFileHead $closed 4
    $r = Get-FogCaptureRefusal $vols @{ Exists = $true; Head = $head } $false $false
    Check "backup open: a head of $(ConvertTo-Json $case.Bytes) gives the refusal '$($case.Want)'" ($r.Error -clike $case.Want)
}
foreach ($bytes in '', 'hib') {
    [IO.File]::WriteAllBytes($script:BackupFile, (Bytes $bytes))
    $r = Get-FogCaptureRefusal $vols @{ Exists = $true; Head = (Read-FogFileHead $closed 4) } $false $false
    Check "a head of $($bytes.Length) bytes (fails open) stops the capture" ($r.Error -like '*could not be read*')
}
$script:Logged = ''
$script:BackupError = 'CreateFile: Access is denied. (error 5)'
$head = Read-FogFileHead $closed 4
$r = Get-FogCaptureRefusal $vols @{ Exists = $true; Head = $head } $false $false
Check 'backup open (fails open): one that fails gives nothing, the capture stops, and the log has the Windows error' (
    $null -eq $head -and $r.Error -like '*hiberfil.sys exists but could not be read*' -and
    $script:Logged -clike "*Could not read ${closed}: CreateFile: Access is denied. (error 5)*")
Remove-Item -LiteralPath $work -Recurse -Force

# ----- the whole deploy, with every outside call replaced (#3574)

$script:Calls = @()
$script:ManifestFiles = @{}
function Get-FogManifestFiles { param([bool]$Imported) $script:Calls += "manifest $Imported"; return $script:ManifestFiles }
function Save-FogContentFile { param([string]$Name, [hashtable]$Want, [string]$Path, [switch]$Progress) $script:Calls += "save $Name" }
function Get-FogFirmware { return 'UEFI' }
function Get-Disk { param([int]$Number) return @{ Number = 0; Size = 1TB } }
function Select-FogDisk { param($Disks, [string]$Wanted) return @{ Error = ''; Disk = @{ Number = 0; Size = 1TB; FriendlyName = 'd'; BusType = 'NVMe' } } }
function Wait-FogDebug { }
function Assert-FogContentFile { param([string]$Name, [long]$Size) $script:Calls += "first byte $Name of $Size $script:FogDiskChanged" }
function Test-FogSameDisk { param($A, $B) return $true }
function Invoke-FogDiskpart { param($Text, [string]$What) $script:Calls += $What }
function Send-FogProgress { param([long]$Done, [long]$Total, [long]$Partition, [switch]$Force) }
function Invoke-FogDism { param([string[]]$Arguments, [long]$Total, [long]$PartitionBytes, [string]$What) $script:Calls += "dism $($Arguments -join ' ') of $Total" }
function Invoke-FogNative { param([string]$File, [string[]]$Arguments) $global:LASTEXITCODE = 0 }

function Deploy {
    param([hashtable]$Info)
    $script:FogInfo = $Info
    $script:FogDiskChanged = $false
    $script:Calls = @()
    try { Invoke-FogDeploy } catch { $script:Calls += $_.Exception.Message }
}
$script:ManifestFiles = @{ 'image.wim' = @{ Size = 500; Sha256 = $hexA } }
Deploy @{ wimindex = '3'; wimappliedbytes = '9000' }
Check "deploy: an imported file needs no image.json, and dism gets its index and size ($($script:Calls -join ' | '))" (
    'manifest True | first byte image.wim of 500 False | partition the disk | save image.wim | dism /Apply-Image /ImageFile:T:\image.wim /Index:3 /ApplyDir:W:\ of 9000 | remove the staging partition' -ceq ($script:Calls -join ' | '))
# The option works for an imported file too (#3790).
function Disable-FogFastStartup { param([string]$Letter) $script:Calls += "Fast Startup off on $Letter" }
Deploy @{ wimindex = '3'; wimappliedbytes = '9000'; wimfaststartupoff = '1' }
Check "deploy: an imported file, with Fast Startup turned off at the end ($($script:Calls -join ' | '))" (
    ($script:Calls -join ' | ').EndsWith('/Index:3 /ApplyDir:W:\ of 9000 | remove the staging partition | Fast Startup off on W'))
# On this system X:\fog-image.json is the name of a file in the current folder.
$work = Join-Path ([IO.Path]::GetTempPath()) ([Guid]::NewGuid().ToString('N'))
[void][IO.Directory]::CreateDirectory($work)
$before = [Environment]::CurrentDirectory
[Environment]::CurrentDirectory = $work
[IO.File]::WriteAllText('X:\fog-image.json', '{"format":1,"wim_bytes":500,"applied_bytes":7000}')
$script:ManifestFiles['image.json'] = @{ Size = 1; Sha256 = $hexA }
$captured = 'manifest False | save image.json | first byte image.wim of 500 False | partition the disk | save image.wim | dism /Apply-Image /ImageFile:T:\image.wim /Index:1 /ApplyDir:W:\ of 7000 | remove the staging partition'
Deploy @{}
Check "deploy: a captured image from an older server reads image.json and has index 1 ($($script:Calls -join ' | '))" ($captured -ceq ($script:Calls -join ' | '))
Deploy @{ wimindex = '1' }
Check 'deploy: a captured image is as before' ($captured -ceq ($script:Calls -join ' | '))
Deploy @{ wimindex = '3' }
Check 'deploy: with no applied size, the index is 1' ($captured -ceq ($script:Calls -join ' | '))
[Environment]::CurrentDirectory = $before
Remove-Item -LiteralPath $work -Recurse -Force
foreach ($bad in @{ wimindex = '0'; wimappliedbytes = '9000' }, @{ wimindex = '3'; wimappliedbytes = '-1' }, @{ wimindex = '1;x' }) {
    Deploy $bad
    Check "deploy: $($bad | ConvertTo-Json -Compress) stops before anything" (
        'STOP The server sent WIM values that the script does not read; the disk was not changed.' -ceq ($script:Calls -join ' | '))
}
$deployText = (Get-Command Invoke-FogDeploy).Definition
$asserted = $deployText.IndexOf("Assert-FogContentFile 'image.wim'")
Check 'deploy: the first byte is read before the disk is marked as changed' (
    $asserted -gt 0 -and $asserted -lt $deployText.IndexOf('$script:FogDiskChanged = $true'))

Write-Output ''
if ($script:Fails -gt 0) {
    Write-Output "FAIL ($script:Fails of $script:Count)"
    exit 1
}
Write-Output "ok  $script:Count checks passed"
exit 0
