# fogwinpe.Hive.ps1 - the SYSTEM hive of a Windows volume, stubbed for
# fogwinpe.Recovery.ps1 (a deploy) and fogwinpe.Capture.ps1 (#3790).
#
# Dot-sourced after the FOG WinPE script. It replaces the three outside calls of
# Invoke-FogSystemHive and its callers: reg.exe, Get-ItemProperty and
# Set-FogRegistryDword. The runner has these parameters, and a function Note:
#
#   -ControlSet  the value of Select\Current
#   -Hiberboot   the value of HiberbootEnabled, or nokey: no Power key
#   -Fail        load (reg load fails), select (Select has no Current), write
#                (the value cannot be written), unload (reg unload fails)
#
# A key opens only while the hive is loaded, as in Windows.

$script:Hive = $null

function Open-FakeKey {
    param([string]$Key)
    if ($null -eq $script:Hive) { throw "stub: $Key is not loaded" }
    return $script:Hive[$Key]
}
function Invoke-FakeReg {
    param([string[]]$Arguments)
    Note "reg.exe $($Arguments -join ' ')"
    if ($Arguments[0] -ceq $script:Fail) {
        $global:LASTEXITCODE = 1
        return 'ERROR: Access is denied.'
    }
    $global:LASTEXITCODE = 0
    $script:Hive = $null
    if ('load' -ceq $Arguments[0]) {
        $script:Hive = @{ 'HKLM\FOGSRC\Select' = @{ Current = $script:ControlSet } }
        if ('select' -ceq $script:Fail) { $script:Hive['HKLM\FOGSRC\Select'] = @{} }
        # Another control set holds another value, so a read of it shows.
        foreach ($set in 1..3) { $script:Hive["HKLM\FOGSRC\ControlSet00$set\Control\Session Manager\Power"] = @{ HiberbootEnabled = 0 } }
        $power = 'HKLM\FOGSRC\ControlSet{0:d3}\Control\Session Manager\Power' -f $script:ControlSet
        if ('nokey' -eq $script:Hiberboot) { $script:Hive.Remove($power) } else { $script:Hive[$power] = @{ HiberbootEnabled = [int]$script:Hiberboot } }
    }
    return 'The operation completed successfully.'
}
function Get-ItemProperty {
    [CmdletBinding()]
    param([string]$Path, [string]$Name)
    $values = Open-FakeKey ($Path -replace '\AHKLM:', 'HKLM')
    if ($null -eq $values -or -not $values.ContainsKey($Name)) {
        # Not the text of Windows: the script passes any text on.
        Write-Error "stub: no value $Name"
        return
    }
    return [pscustomobject]$values
}
# As the real one: [Microsoft.Win32.Registry]::SetValue makes a missing key.
function Set-FogRegistryDword {
    param([string]$Key, [string]$Name, [int]$Value)
    $made = ''
    if ($null -eq (Open-FakeKey "HKLM\$Key")) { $made = ', a new key' }
    if ('write' -ceq $script:Fail) { throw 'stub: the write failed' }
    $script:Hive["HKLM\$Key"] = @{ $Name = $Value }
    Note "set $Key $Name=$Value$made"
}
