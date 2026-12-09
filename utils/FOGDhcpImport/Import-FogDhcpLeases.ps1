<#
.SYNOPSIS
    Sends the leases of this Windows Server DHCP server to FOG.

.DESCRIPTION
    FOG shows the leases of its own DHCP server on Network > DHCP Leases. A
    site whose addresses come from Windows Server DHCP sees an empty page.
    This script runs on the Windows DHCP server, reads its IPv4 leases (and
    its IPv6 leases with -IncludeV6), and POSTs them to FOG. FOG never
    connects to this server and stores no credential for it.

    Each run replaces the leases that FOG holds for -Source, and no others.
    The leases show on the Leases page with the source name and an "imported"
    badge. A source that stops sending is not removed: its leases keep their
    own expiry time and show as expired.

    Needs the DhcpServer PowerShell module (it is on a Windows DHCP server)
    and an API token pair of a FOG account that holds the permission
    network.leaseimport and no other. Create the account and its tokens in
    the FOG web UI. The permission is on the role's Network node.

    The token file is JSON that only the account that runs the script may
    read. Write the two tokens exactly as the FOG web UI shows them. The
    tokens are never taken from the command line, where any process list
    shows them:

        {"apiToken":"<FOG API token>","userToken":"<FOG user token>"}

    Save it, then remove every other account from its ACL:

        icacls C:\ProgramData\FOGDhcpImport\fog-tokens.json /inheritance:r `
            /grant:r "DOMAIN\svc-fogimport:(R)"

    Run it as a scheduled task every 5 minutes, as the account that owns the
    token file (run this once, in an elevated PowerShell):

        $action = New-ScheduledTaskAction -Execute 'pwsh.exe' -Argument `
            '-NoProfile -File C:\FOGDhcpImport\Import-FogDhcpLeases.ps1 -FogUrl https://fog.example.local'
        $trigger = New-ScheduledTaskTrigger -Once -At (Get-Date) `
            -RepetitionInterval (New-TimeSpan -Minutes 5)
        Register-ScheduledTask -TaskName 'FOG DHCP lease import' `
            -Action $action -Trigger $trigger `
            -User 'DOMAIN\svc-fogimport' -Password '<password>'

    (Use powershell.exe in place of pwsh.exe on Windows PowerShell 5.1.)

.PARAMETER FogUrl
    The address of the FOG server, without /fog. For example
    https://fog.example.local

.PARAMETER Source
    The name FOG keeps these leases under. It is 1 to 64 characters of
    letters, digits, dot, underscore and hyphen, and it must not be the name
    of the FOG server. The default is the FQDN of this server.

.PARAMETER TokenFile
    The JSON file with the API tokens.

.PARAMETER IncludeV6
    Send the IPv6 leases too.

.EXAMPLE
    .\Import-FogDhcpLeases.ps1 -FogUrl https://fog.example.local -IncludeV6
#>
[CmdletBinding()]
param(
    [Parameter(Mandatory = $true)]
    [string]$FogUrl,

    [string]$Source = ([System.Net.Dns]::GetHostEntry('').HostName),

    [string]$TokenFile = (Join-Path $env:ProgramData 'FOGDhcpImport\fog-tokens.json'),

    [switch]$IncludeV6
)

$ErrorActionPreference = 'Stop'

# LeaseExpiryTime is local time with no offset. FOG wants ISO 8601 with Z.
function ConvertTo-FogTime {
    param($Time)
    if ($null -eq $Time) { return $null }
    return ([datetime]$Time).ToUniversalTime().ToString('yyyy-MM-ddTHH:mm:ssZ')
}

$tokens = Get-Content -LiteralPath $TokenFile -Raw | ConvertFrom-Json
$headers = @{
    'fog-api-token'  = [string]$tokens.apiToken
    'fog-user-token' = [string]$tokens.userToken
}

$leases = New-Object System.Collections.Generic.List[object]

foreach ($l in @(Get-DhcpServerv4Scope | Get-DhcpServerv4Lease)) {
    # A client with no MAC is not a lease FOG can use.
    if (-not $l.ClientId) { continue }
    $leases.Add([ordered]@{
        family   = 'v4'
        address  = [string]$l.IPAddress
        mac      = [string]$l.ClientId
        hostname = [string]$l.HostName
        # A reservation or a lease that never expires has no expiry time.
        expires  = (ConvertTo-FogTime $l.LeaseExpiryTime)
    })
}

if ($IncludeV6) {
    foreach ($l in @(Get-DhcpServerv6Scope | Get-DhcpServerv6Lease)) {
        $leases.Add([ordered]@{
            family   = 'v6'
            address  = [string]$l.IPAddress
            duid     = [string]$l.ClientDuid
            hostname = [string]$l.HostName
            expires  = (ConvertTo-FogTime $l.ExpiryTime)
        })
    }
}

$body = [ordered]@{
    source = $Source
    leases = $leases.ToArray()
} | ConvertTo-Json -Depth 5 -Compress

$uri = $FogUrl.TrimEnd('/') + '/fog/network/leases/import'
$result = Invoke-RestMethod -Method Post -Uri $uri -Headers $headers `
    -ContentType 'application/json' -Body ([System.Text.Encoding]::UTF8.GetBytes($body))

Write-Output ("FOG stored {0} leases and skipped {1} for {2}." -f $result.stored, $result.skipped, $result.source)
